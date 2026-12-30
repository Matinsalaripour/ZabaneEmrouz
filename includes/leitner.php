<?php
// =====================================================================
// includes/leitner.php — موتور «جعبه‌ی لایتنر»
//
//   گروه  = leitner_groups  (مثلاً Elementary)      ← مستقل، توسط مدیر ساخته می‌شود
//   کتاب  = leitner_books   (مثلاً Family 2)
//   کلمه  = leitner_words   (کلمه، فونتیک، معنی، جمله، معنی جمله، درس)
//
// قانون مرور برای هر دانش‌آموز و هر کتاب:
//   • «بلد بودم»  ← کلمه بایگانی می‌شود (status=known) و دیگر نمایش داده نمی‌شود.
//   • «بلد نبودم» ← کلمه بعد از ۱۰ کلمه‌ی بعدی دوباره نمایش داده می‌شود.
//   • کلمه‌های جدید به‌صورت تصادفی انتخاب می‌شوند.
// =====================================================================

const LEITNER_GAP = 10;   // بعد از چند کلمه‌ی دیگر، کلمه‌ی «بلد نبودم» برگردد

/** آیا ستون‌های مترادف/متضاد/تعریف (migration 11) وجود دارند؟ */
function leitner_has_extras(PDO $pdo): bool
{
    static $has = null;
    if ($has === null) {
        try { $pdo->query("SELECT synonym, antonym, definition FROM leitner_words LIMIT 1"); $has = true; }
        catch (Throwable $e) { $has = false; }
    }
    return $has;
}

function leitner_ready(PDO $pdo): bool
{
    try { $pdo->query("SELECT 1 FROM leitner_words LIMIT 1"); return true; }
    catch (Throwable $e) { return false; }
}

function leitner_personal_ready(PDO $pdo): bool
{
    static $ready = null;
    if ($ready !== null) return $ready;
    try {
        $st = $pdo->query(
            "SELECT COUNT(*) FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'leitner_personal_words'"
        );
        $ready = (int)$st->fetchColumn() === 1;
    } catch (Throwable $e) {
        $ready = false;
    }
    return $ready;
}

function leitner_personal_count(PDO $pdo, int $studentId): int
{
    if ($studentId <= 0 || !leitner_personal_ready($pdo)) return 0;
    $st = $pdo->prepare("SELECT COUNT(*) FROM leitner_personal_words WHERE student_id=?");
    $st->execute([$studentId]);
    return (int)$st->fetchColumn();
}

/** آیا این کاربرِ معلم همان معلمی است که مدیر برای جعبه‌ی لایتنر انتخاب کرده؟ */
function teacher_has_leitner_access(PDO $pdo, int $userId): bool
{
    try {
        $st = $pdo->prepare("
            SELECT COUNT(*) FROM app_settings a
            JOIN teachers t ON t.id = a.leitner_teacher_id
            WHERE t.user_id = ?
        ");
        $st->execute([$userId]);
        return (int)$st->fetchColumn() > 0;
    } catch (Throwable $e) { return false; }
}

// ---------------------------------------------------------------------
// خواندن فایل اکسل (.xlsx) یا CSV — بدون کتابخانه‌ی خارجی
// ---------------------------------------------------------------------

function leitner_col_index(string $ref): int
{
    preg_match('/^([A-Z]+)/', strtoupper($ref), $m);
    $n = 0;
    foreach (str_split($m[1] ?? 'A') as $ch) $n = $n * 26 + (ord($ch) - 64);
    return $n - 1;
}

/** @return string[][] ردیف‌ها (هر ردیف آرایه‌ای از متن سلول‌ها) */
function leitner_read_xlsx(string $path): array
{
    $zip = new ZipArchive();
    if ($zip->open($path) !== true) throw new RuntimeException('فایل اکسل معتبر نیست.');
    $read = function (string $name) use ($zip): ?string {
        $idx = $zip->locateName($name);
        if ($idx === false) return null;
        $stat = $zip->statIndex($idx);
        if (($stat['size'] ?? 0) > 20 * 1024 * 1024) throw new RuntimeException('فایل اکسل بیش از حد بزرگ است.');
        return $zip->getFromIndex($idx);
    };

    $shared = [];
    if (($xml = $read('xl/sharedStrings.xml')) !== null) {
        $sx = simplexml_load_string($xml, 'SimpleXMLElement', LIBXML_NONET);
        foreach ($sx->si ?? [] as $si) {
            $txt = '';
            if (isset($si->t)) $txt = (string)$si->t;
            else foreach ($si->r ?? [] as $r) $txt .= (string)$r->t;
            $shared[] = $txt;
        }
    }

    // اولین شیت
    $sheetName = null;
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $n = $zip->getNameIndex($i);
        if (preg_match('#^xl/worksheets/sheet\d+\.xml$#', $n) && ($sheetName === null || strnatcmp($n, $sheetName) < 0)) $sheetName = $n;
    }
    if ($sheetName === null) throw new RuntimeException('شیتی در فایل پیدا نشد.');
    $sx = simplexml_load_string($read($sheetName), 'SimpleXMLElement', LIBXML_NONET);

    $rows = [];
    foreach ($sx->sheetData->row ?? [] as $row) {
        $cells = [];
        foreach ($row->c as $c) {
            $i = leitner_col_index((string)$c['r']);
            $t = (string)$c['t'];
            if ($t === 's')            $val = $shared[(int)$c->v] ?? '';
            elseif ($t === 'inlineStr') { $val = isset($c->is->t) ? (string)$c->is->t : ''; if ($val === '' && isset($c->is->r)) foreach ($c->is->r as $r) $val .= (string)$r->t; }
            else                        $val = (string)$c->v;
            $cells[$i] = trim($val);
        }
        if ($cells) {
            $max = max(array_keys($cells));
            $line = [];
            for ($i = 0; $i <= $max; $i++) $line[] = $cells[$i] ?? '';
            $rows[] = $line;
        }
    }
    $zip->close();
    return $rows;
}

function leitner_read_csv(string $path): array
{
    $raw = file_get_contents($path);
    if (str_starts_with($raw, "\xEF\xBB\xBF")) $raw = substr($raw, 3);
    if (!mb_check_encoding($raw, 'UTF-8')) $raw = mb_convert_encoding($raw, 'UTF-8', 'Windows-1256');
    $firstLine = strtok($raw, "\n");
    $delim = substr_count($firstLine, ';') > substr_count($firstLine, ',') ? ';' : (substr_count($firstLine, "\t") > substr_count($firstLine, ',') ? "\t" : ',');
    $rows = [];
    $fh = fopen('php://temp', 'w+'); fwrite($fh, $raw); rewind($fh);
    while (($r = fgetcsv($fh, 0, $delim)) !== false) $rows[] = array_map('trim', $r);
    fclose($fh);
    return $rows;
}

/**
 * تبدیل ردیف‌های خام به کلمه‌ها. ستون‌ها از روی سرستون شناخته می‌شوند:
 *   word/کلمه ، phonetic/فونتیک ، meaning/معنی ، sentence/جمله ،
 *   sentence_fa/معنی جمله ، lesson/درس
 * اگر سرستون نبود ترتیب: کلمه، فونتیک، معنی، جمله، معنی جمله، درس.
 * @return array{words: array, skipped: int}
 */
function leitner_rows_to_words(array $rows): array
{
    $alias = [
        'word'        => ['word', 'words', 'کلمه', 'لغت', 'واژه'],
        'phonetic'    => ['phonetic', 'phonetics', 'pronunciation', 'فونتیک', 'تلفظ', 'آوا'],
        'meaning'     => ['meaning', 'translation', 'معنی', 'معنا', 'ترجمه', 'فارسی', 'معنی کلمه'],
        'sentence'    => ['sentence', 'example', 'جمله', 'مثال'],
        'sentence_fa' => ['sentence meaning', 'sentence translation', 'sentence fa', 'معنی جمله', 'ترجمه جمله', 'معنی فارسی جمله', 'ترجمه‌ی جمله', 'معنی مثال'],
        'lesson'      => ['lesson', 'unit', 'درس', 'شماره درس', 'یونیت'],
        'synonym'     => ['synonym', 'synonyms', 'مترادف', 'مترادف‌ها'],
        'antonym'     => ['antonym', 'antonyms', 'متضاد', 'متضادها'],
        'definition'  => ['definition', 'definitions', 'تعریف', 'تعریف کلمه', 'معنی انگلیسی'],
    ];
    $norm = fn($s) => mb_strtolower(trim(preg_replace('/\s+/u', ' ', str_replace(['ي', 'ك', "\u{200c}"], ['ی', 'ک', ' '], (string)$s))));
    $map = ['word' => 0, 'phonetic' => 1, 'meaning' => 2, 'sentence' => 3, 'sentence_fa' => 4, 'lesson' => 5, 'synonym' => 6, 'antonym' => 7, 'definition' => 8];
    if ($rows) {
        $found = [];
        foreach ($rows[0] as $i => $cell) {
            $c = $norm($cell);
            foreach ($alias as $key => $names) {
                foreach ($names as $nm) if ($c === $norm($nm)) $found[$key] = $i;
            }
        }
        if (isset($found['word']) || isset($found['meaning'])) {
            $map = $found + ['word' => 0, 'phonetic' => -1, 'meaning' => -1, 'sentence' => -1, 'sentence_fa' => -1, 'lesson' => -1, 'synonym' => -1, 'antonym' => -1, 'definition' => -1];
            array_shift($rows);
        }
    }
    $words = []; $skipped = 0; $seen = [];
    foreach ($rows as $r) {
        $get = fn($k) => ($map[$k] ?? -1) >= 0 ? trim((string)($r[$map[$k]] ?? '')) : '';
        $w = $get('word'); $m = $get('meaning');
        if ($w === '' || $m === '') { if (implode('', $r) !== '') $skipped++; continue; }
        $key = mb_strtolower($w);
        if (isset($seen[$key])) { $skipped++; continue; }
        $seen[$key] = true;
        $lesson = $get('lesson');
        if (preg_match('/^\d+\.0$/', $lesson)) $lesson = substr($lesson, 0, -2);   // 3.0 ← اکسل عدد را اعشاری می‌دهد
        $words[] = [
            'word'        => mb_substr($w, 0, 190),
            'phonetic'    => mb_substr($get('phonetic'), 0, 190),
            'meaning'     => mb_substr($m, 0, 500),
            'sentence'    => mb_substr($get('sentence'), 0, 500),
            'sentence_fa' => mb_substr($get('sentence_fa'), 0, 500),
            'lesson'      => mb_substr($lesson, 0, 100),
            'synonym'     => mb_substr($get('synonym'), 0, 500),
            'antonym'     => mb_substr($get('antonym'), 0, 500),
            'definition'  => mb_substr($get('definition'), 0, 2000),
        ];
        if (count($words) >= 5000) break;
    }
    return ['words' => $words, 'skipped' => $skipped];
}

/**
 * همگام‌سازی کلمه‌های یک کتاب با فایل: کلمه‌های موجود به‌روز می‌شوند، جدیدها اضافه و
 * کلمه‌هایی که در فایل نیستند حذف می‌شوند (به‌همراه پیشرفت دانش‌آموزان روی آن‌ها).
 * @return array{added:int, updated:int, removed:int}
 */
function leitner_sync_book(PDO $pdo, int $bookId, array $words): array
{
    $st = $pdo->prepare("SELECT id, word FROM leitner_words WHERE book_id=?");
    $st->execute([$bookId]);
    $existing = [];
    foreach ($st->fetchAll() as $r) $existing[mb_strtolower($r['word'])] = (int)$r['id'];

    $added = $updated = 0; $keep = []; $removeIds = [];
    $pdo->beginTransaction();
    try {
        $extras = leitner_has_extras($pdo);
        $ins = $pdo->prepare("INSERT INTO leitner_words (book_id, word, phonetic, meaning, sentence, sentence_fa, lesson, sort_order" . ($extras ? ', synonym, antonym, definition' : '') . ") VALUES (?,?,?,?,?,?,?,?" . ($extras ? ',?,?,?' : '') . ")");
        $upd = $pdo->prepare("UPDATE leitner_words SET word=?, phonetic=?, meaning=?, sentence=?, sentence_fa=?, lesson=?, sort_order=?" . ($extras ? ', synonym=?, antonym=?, definition=?' : '') . " WHERE id=?");
        foreach ($words as $i => $w) {
            $key = mb_strtolower($w['word']);
            $vals = [$w['phonetic'] ?: null, $w['meaning'], $w['sentence'] ?: null, $w['sentence_fa'] ?: null, $w['lesson'] ?: null];
            $ext  = $extras ? [($w['synonym'] ?? '') ?: null, ($w['antonym'] ?? '') ?: null, ($w['definition'] ?? '') ?: null] : [];
            if (isset($existing[$key])) {
                $upd->execute([$w['word'], ...$vals, $i, ...$ext, $existing[$key]]);
                $keep[] = $existing[$key]; $updated++;
            } else {
                $ins->execute([$bookId, $w['word'], ...$vals, $i, ...$ext]);
                $keep[] = (int)$pdo->lastInsertId(); $added++;
            }
        }
        $removeIds = array_values(array_diff($existing, $keep));
        foreach (array_chunk($removeIds, 500) as $chunk) {
            $in = implode(',', array_map('intval', $chunk));
            $pdo->exec("DELETE FROM leitner_progress WHERE word_id IN ($in)");
            $pdo->exec("DELETE FROM leitner_words WHERE id IN ($in)");
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    return ['added' => $added, 'updated' => $updated, 'removed' => count($removeIds)];
}

/** حذف یک کتاب/گروه همراه با کلمه‌ها و پیشرفت دانش‌آموزان */
function leitner_delete_books(PDO $pdo, array $bookIds): void
{
    $ids = array_values(array_filter(array_map('intval', $bookIds)));
    if (!$ids) return;
    $in = implode(',', $ids);
    $pdo->beginTransaction();
    try {
        $pdo->exec("DELETE FROM leitner_progress WHERE book_id IN ($in)");
        $pdo->exec("DELETE FROM leitner_state WHERE book_id IN ($in)");
        $pdo->exec("DELETE FROM leitner_words WHERE book_id IN ($in)");
        $pdo->exec("DELETE FROM leitner_books WHERE id IN ($in)");
        $pdo->commit();
    } catch (Throwable $e) { $pdo->rollBack(); throw $e; }
}

// ---------------------------------------------------------------------
// منطق مرور برای دانش‌آموز
// ---------------------------------------------------------------------

/** درس‌های یک کتاب به‌ترتیب طبیعی (درس ۲ قبل از درس ۱۰) همراه با تعداد کلمه */
function leitner_lessons(PDO $pdo, int $bookId): array
{
    $st = $pdo->prepare("SELECT lesson, COUNT(*) c FROM leitner_words WHERE book_id=? AND lesson IS NOT NULL AND lesson<>'' GROUP BY lesson");
    $st->execute([$bookId]);
    $rows = $st->fetchAll();
    usort($rows, fn($a, $b) => strnatcasecmp($a['lesson'], $b['lesson']));
    return $rows;
}

function leitner_state(PDO $pdo, int $studentId, int $bookId): array
{
    $st = $pdo->prepare("SELECT answered_count, last_word_id FROM leitner_state WHERE student_id=? AND book_id=?");
    $st->execute([$studentId, $bookId]);
    return $st->fetch() ?: ['answered_count' => 0, 'last_word_id' => null];
}

/** @param ?string $lesson null = همه‌ی درس‌ها */
function leitner_stats(PDO $pdo, int $studentId, int $bookId, ?string $lesson = null): array
{
    $lw = $lesson !== null ? ' AND w.lesson = ?' : '';
    $args = $lesson !== null ? [$bookId, $lesson] : [$bookId];
    $st = $pdo->prepare("SELECT COUNT(*) FROM leitner_words w WHERE w.book_id=?" . $lw);
    $st->execute($args);
    $total = (int)$st->fetchColumn();
    $st = $pdo->prepare("SELECT p.status, COUNT(*) c FROM leitner_progress p JOIN leitner_words w ON w.id=p.word_id
                         WHERE p.student_id=? AND w.book_id=?" . $lw . " GROUP BY p.status");
    $st->execute($lesson !== null ? [$studentId, $bookId, $lesson] : [$studentId, $bookId]);
    $c = ['known' => 0, 'learning' => 0];
    foreach ($st->fetchAll() as $r) $c[$r['status']] = (int)$r['c'];
    return ['total' => $total, 'known' => $c['known'], 'learning' => $c['learning'], 'new' => max(0, $total - $c['known'] - $c['learning'])];
}

/** کلمه‌ی بعدی یا null اگر همه‌ی کلمه‌های این بخش بایگانی شده‌اند */
function leitner_next_word(PDO $pdo, int $studentId, int $bookId, ?string $lesson = null): ?array
{
    $state = leitner_state($pdo, $studentId, $bookId);
    $n = (int)$state['answered_count'];
    $last = (int)($state['last_word_id'] ?? 0);
    $lw = $lesson !== null ? ' AND w.lesson = ?' : '';
    $le = $lesson !== null ? [$lesson] : [];

    // ۱) کلمه‌ی «بلد نبودم» که زمانش رسیده (۱۰ کلمه‌ی بعدی گذشته)
    $st = $pdo->prepare("
        SELECT w.* FROM leitner_progress p JOIN leitner_words w ON w.id = p.word_id
        WHERE p.student_id=? AND p.book_id=? AND p.status='learning' AND p.due_at <= ? AND w.id <> ?" . $lw . "
        ORDER BY p.due_at ASC LIMIT 1
    ");
    $st->execute([$studentId, $bookId, $n, $last, ...$le]);
    if ($w = $st->fetch()) return $w;

    // ۲) کلمه‌ی جدید تصادفی
    $st = $pdo->prepare("
        SELECT w.* FROM leitner_words w
        LEFT JOIN leitner_progress p ON p.word_id = w.id AND p.student_id = ?
        WHERE w.book_id = ? AND p.word_id IS NULL AND w.id <> ?" . $lw . "
        ORDER BY RAND() LIMIT 1
    ");
    $st->execute([$studentId, $bookId, $last, ...$le]);
    if ($w = $st->fetch()) return $w;

    // ۳) کلمه‌ی جدیدی نمانده: «بلد نبودم»ها را جلو بینداز تا دانش‌آموز بیکار نماند
    $st = $pdo->prepare("
        SELECT w.* FROM leitner_progress p JOIN leitner_words w ON w.id = p.word_id
        WHERE p.student_id=? AND p.book_id=? AND p.status='learning'" . $lw . "
        ORDER BY (w.id = ?) ASC, p.due_at ASC LIMIT 1
    ");
    $st->execute([$studentId, $bookId, ...$le, $last]);
    return $st->fetch() ?: null;
}

function leitner_answer(PDO $pdo, int $studentId, int $bookId, int $wordId, bool $known): bool
{
    $st = $pdo->prepare("SELECT id FROM leitner_words WHERE id=? AND book_id=?");
    $st->execute([$wordId, $bookId]);
    if (!$st->fetchColumn()) return false;

    $pdo->beginTransaction();
    try {
        $pdo->prepare("INSERT IGNORE INTO leitner_state (student_id, book_id, answered_count) VALUES (?,?,0)")->execute([$studentId, $bookId]);
        $st = $pdo->prepare("SELECT answered_count FROM leitner_state WHERE student_id=? AND book_id=? FOR UPDATE");
        $st->execute([$studentId, $bookId]);
        $n = (int)$st->fetchColumn();

        if ($known) {
            $pdo->prepare("INSERT INTO leitner_progress (student_id, word_id, book_id, status, due_at) VALUES (?,?,?,'known',0)
                           ON DUPLICATE KEY UPDATE status='known', due_at=0")->execute([$studentId, $wordId, $bookId]);
        } else {
            if ($studentId > 0 && leitner_personal_ready($pdo)) {
                $extraColumns = leitner_has_extras($pdo) ? 'synonym, antonym, definition' : 'NULL, NULL, NULL';
                $pdo->prepare("
                    INSERT IGNORE INTO leitner_personal_words
                        (student_id, source_word_id, word, phonetic, meaning, sentence, sentence_fa, lesson, synonym, antonym, definition)
                    SELECT ?, id, word, phonetic, meaning, sentence, sentence_fa, lesson, $extraColumns
                    FROM leitner_words WHERE id=? AND book_id=?
                ")->execute([$studentId, $wordId, $bookId]);
            }
            // بعد از ۱۰ کلمه‌ی دیگر: اکنون n پاسخ داده شده، این پاسخ n+1 می‌شود و ۱۰ پاسخ بعدی تا n+11
            $pdo->prepare("INSERT INTO leitner_progress (student_id, word_id, book_id, status, due_at, wrong_count) VALUES (?,?,?,'learning',?,1)
                           ON DUPLICATE KEY UPDATE status='learning', due_at=VALUES(due_at), wrong_count=wrong_count+1")
                ->execute([$studentId, $wordId, $bookId, $n + 1 + LEITNER_GAP]);
        }
        $pdo->prepare("UPDATE leitner_state SET answered_count=answered_count+1, last_word_id=? WHERE student_id=? AND book_id=?")
            ->execute([$wordId, $studentId, $bookId]);
        $pdo->commit();
        return true;
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

/**
 * «مرور از ابتدا»: پیشرفت دانش‌آموز در این کتاب (یا فقط یک درس) پاک می‌شود
 * تا همه‌ی کلمه‌ها دوباره نمایش داده شوند. پیشرفت کتاب‌ها/درس‌های دیگر دست نمی‌خورد.
 */
function leitner_reset(PDO $pdo, int $studentId, int $bookId, ?string $lesson = null): void
{
    if ($lesson === null) {
        $pdo->prepare("DELETE FROM leitner_progress WHERE student_id=? AND book_id=?")->execute([$studentId, $bookId]);
        $pdo->prepare("UPDATE leitner_state SET answered_count=0, last_word_id=NULL WHERE student_id=? AND book_id=?")->execute([$studentId, $bookId]);
    } else {
        $pdo->prepare("DELETE p FROM leitner_progress p JOIN leitner_words w ON w.id=p.word_id
                       WHERE p.student_id=? AND w.book_id=? AND w.lesson=?")->execute([$studentId, $bookId, $lesson]);
    }
}
