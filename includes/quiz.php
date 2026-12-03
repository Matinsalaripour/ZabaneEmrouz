<?php
// =====================================================================
// includes/quiz.php — آزمون چهارگزینه‌ای درس‌به‌درس برای هر کتاب (کتاب‌ها = کتاب‌های جعبه‌ی لایتنر)
//   • مدیر/معلمِ انتخاب‌شده سؤال‌ها را با فایل اکسل (یا تک‌به‌تک) وارد می‌کند؛ هر سؤال «درس» و «صفحه» دارد.
//   • دانش‌آموز کتاب و درس (یا همه‌ی درس‌ها / محدوده‌ی صفحه) را انتخاب و تمرین می‌کند.
//   • تصحیح سمت سرور انجام می‌شود (پاسخ درست هیچ‌وقت قبل از جواب دادن به مرورگر نمی‌رسد).
// =====================================================================
require_once __DIR__ . '/leitner.php';

const QUIZ_QUESTIONS_PER_ATTEMPT = 50;

function quiz_ready(PDO $pdo): bool
{
    try { $pdo->query("SELECT 1 FROM quiz_questions LIMIT 1"); $pdo->query("SELECT answers FROM quiz_attempts LIMIT 1"); return true; }
    catch (Throwable $e) { return false; }
}

/** مقدار «پاسخ صحیح» اکسل (۱-۴ ، A-D ، یا خودِ متن گزینه) ← ۱..۴ یا ۰ */
function quiz_parse_correct(string $v, array $opts): int
{
    $x = trim(ui_en_digits($v));
    if (preg_match('/^[1-4]$/', $x)) return (int)$x;
    $u = strtoupper($x);
    if (in_array($u, ['A', 'B', 'C', 'D'], true)) return ord($u) - 64;
    foreach ($opts as $i => $o) if ($x !== '' && mb_strtolower(trim($o)) === mb_strtolower($x)) return $i + 1;
    return 0;
}

/**
 * ستون‌ها: درس، صفحه، سؤال، گزینه ۱..۴، پاسخ صحیح، توضیح (اختیاری). سرستون یا ترتیب بالا.
 * @return array{questions: array, skipped: int, errors: string[]}
 */
function quiz_rows_to_questions(array $rows): array
{
    $norm = fn($s) => mb_strtolower(trim(preg_replace('/\s+/u', ' ', str_replace(['ي', 'ك', "\u{200c}", 'ؤ'], ['ی', 'ک', ' ', 'و'], ui_en_digits((string)$s)))));
    $alias = [
        'lesson'      => ['lesson', 'unit', 'درس', 'شماره درس'],
        'page'        => ['page', 'صفحه', 'شماره صفحه'],
        'question'    => ['question', 'سوال', 'متن سوال', 'سوال تستی'],
        'opt1'        => ['option1', 'option 1', 'a', 'گزینه 1', 'گزینه1', 'گزینه اول'],
        'opt2'        => ['option2', 'option 2', 'b', 'گزینه 2', 'گزینه2', 'گزینه دوم'],
        'opt3'        => ['option3', 'option 3', 'c', 'گزینه 3', 'گزینه3', 'گزینه سوم'],
        'opt4'        => ['option4', 'option 4', 'd', 'گزینه 4', 'گزینه4', 'گزینه چهارم'],
        'correct'     => ['answer', 'correct', 'correct answer', 'پاسخ', 'پاسخ صحیح', 'گزینه صحیح', 'جواب'],
        'explanation' => ['explanation', 'توضیح', 'پاسخ تشریحی', 'توضیحات'],
    ];
    $map = ['lesson' => 0, 'page' => 1, 'question' => 2, 'opt1' => 3, 'opt2' => 4, 'opt3' => 5, 'opt4' => 6, 'correct' => 7, 'explanation' => 8];
    if ($rows) {
        $found = [];
        foreach ($rows[0] as $i => $cell) {
            $c = $norm($cell);
            foreach ($alias as $k => $names) foreach ($names as $nm) if ($c === $norm($nm)) $found[$k] = $i;
        }
        if (isset($found['question'])) {
            $map = $found + array_fill_keys(array_keys($map), -1);
            array_shift($rows);
        }
    }
    $out = []; $skipped = 0; $errors = [];
    foreach ($rows as $n => $r) {
        $get = fn($k) => ($map[$k] ?? -1) >= 0 ? trim((string)($r[$map[$k]] ?? '')) : '';
        $q = $get('question');
        if ($q === '') { if (implode('', $r) !== '') $skipped++; continue; }
        $opts = [$get('opt1'), $get('opt2'), $get('opt3'), $get('opt4')];
        $cor  = quiz_parse_correct($get('correct'), $opts);
        if (in_array('', $opts, true) || !$cor) {
            $skipped++; if (count($errors) < 5) $errors[] = 'ردیف ' . ($n + 2) . ': گزینه‌ها یا پاسخ صحیح ناقص/نامعتبر است.'; continue;
        }
        $lesson = $get('lesson'); if (preg_match('/^\d+\.0$/', $lesson)) $lesson = substr($lesson, 0, -2);
        $page = (int)ui_en_digits($get('page'));
        $out[] = ['lesson' => mb_substr($lesson, 0, 100), 'page' => $page > 0 ? $page : null, 'question' => mb_substr($q, 0, 2000),
                  'opts' => array_map(fn($o) => mb_substr($o, 0, 500), $opts), 'correct' => $cor, 'explanation' => mb_substr($get('explanation'), 0, 500)];
        if (count($out) >= 3000) break;
    }
    return ['questions' => $out, 'skipped' => $skipped, 'errors' => $errors];
}

/** افزودن/به‌روزرسانی سؤال‌ها (تکراری = همان متن سؤال در همان کتاب). خروجی: [added, updated] */
function quiz_import(PDO $pdo, int $bookId, array $questions, bool $replaceAll = false): array
{
    $added = $updated = 0;
    $pdo->beginTransaction();
    try {
        if ($replaceAll) $pdo->prepare("DELETE FROM quiz_questions WHERE book_id = ?")->execute([$bookId]);
        $find = $pdo->prepare("SELECT id FROM quiz_questions WHERE book_id = ? AND question = ? LIMIT 1");
        $ins  = $pdo->prepare("INSERT INTO quiz_questions (book_id, lesson, page, question, opt1, opt2, opt3, opt4, correct, explanation, sort_order) VALUES (?,?,?,?,?,?,?,?,?,?,?)");
        $upd  = $pdo->prepare("UPDATE quiz_questions SET lesson=?, page=?, opt1=?, opt2=?, opt3=?, opt4=?, correct=?, explanation=? WHERE id=?");
        foreach ($questions as $i => $q) {
            $find->execute([$bookId, $q['question']]);
            if ($id = $find->fetchColumn()) {
                $upd->execute([$q['lesson'] ?: null, $q['page'], ...$q['opts'], $q['correct'], $q['explanation'] ?: null, $id]); $updated++;
            } else {
                $ins->execute([$bookId, $q['lesson'] ?: null, $q['page'], $q['question'], ...$q['opts'], $q['correct'], $q['explanation'] ?: null, $i]); $added++;
            }
        }
        $pdo->commit();
    } catch (Throwable $e) { $pdo->rollBack(); throw $e; }
    return [$added, $updated];
}

/** درس‌های یک کتاب همراه با تعداد سؤال (ترتیب طبیعی). سؤال بدون درس زیر «بدون درس» نمی‌آید. */
function quiz_lessons(PDO $pdo, int $bookId): array
{
    $st = $pdo->prepare("SELECT lesson, COUNT(*) c, MIN(page) p1, MAX(page) p2 FROM quiz_questions WHERE book_id=? AND lesson IS NOT NULL AND lesson<>'' GROUP BY lesson");
    $st->execute([$bookId]);
    $rows = $st->fetchAll();
    usort($rows, fn($a, $b) => strnatcasecmp($a['lesson'], $b['lesson']));
    return $rows;
}

/** شروع یک نوبت آزمون: سؤال‌های تصادفی (بدون پاسخ درست) */
function quiz_start(PDO $pdo, int $userId, int $studentId, int $bookId, ?string $lesson, ?int $pageFrom, ?int $pageTo, int $count = QUIZ_QUESTIONS_PER_ATTEMPT): ?array
{
    $sql = "SELECT id, lesson, page, question, opt1, opt2, opt3, opt4 FROM quiz_questions WHERE book_id = ?";
    $args = [$bookId];
    if ($lesson !== null && $lesson !== '') { $sql .= " AND lesson = ?"; $args[] = $lesson; }
    if ($pageFrom) { $sql .= " AND page >= ?"; $args[] = $pageFrom; }
    if ($pageTo)   { $sql .= " AND page <= ?"; $args[] = $pageTo; }
    $sql .= " ORDER BY RAND() LIMIT " . max(1, min(50, $count));
    $st = $pdo->prepare($sql); $st->execute($args);
    $qs = $st->fetchAll();
    if (!$qs) return null;
    $ids = array_map(fn($q) => (int)$q['id'], $qs);
    $pdo->prepare("INSERT INTO quiz_attempts (user_id, student_id, book_id, lesson, question_ids, answers, total, correct, started_at) VALUES (?,?,?,?,?,?,?,0,?)")
        ->execute([$userId, $studentId, $bookId, $lesson ?: null, json_encode($ids), '{}', count($ids), date('Y-m-d H:i:s')]);
    return ['attempt_id' => (int)$pdo->lastInsertId(), 'questions' => array_map(fn($q) => [
        'id' => (int)$q['id'], 'lesson' => $q['lesson'], 'page' => $q['page'] ? (int)$q['page'] : null, 'question' => $q['question'],
        'options' => [$q['opt1'], $q['opt2'], $q['opt3'], $q['opt4']],
    ], $qs)];
}

/** ثبت یک پاسخ و تصحیح سمت سرور. فقط صاحب نوبت؛ هر سؤال فقط یک‌بار. */
function quiz_answer(PDO $pdo, int $userId, int $attemptId, int $questionId, int $choice): ?array
{
    $st = $pdo->prepare("SELECT * FROM quiz_attempts WHERE id = ? AND user_id = ?");
    $st->execute([$attemptId, $userId]);
    $a = $st->fetch();
    if (!$a || $a['finished_at'] !== null || $choice < 1 || $choice > 4) return null;
    $ids = json_decode($a['question_ids'], true) ?: [];
    if (!in_array($questionId, $ids, true)) return null;
    $answers = json_decode($a['answers'] ?: '{}', true) ?: [];
    if (isset($answers[$questionId])) return null;

    $q = $pdo->prepare("SELECT correct, explanation FROM quiz_questions WHERE id = ?");
    $q->execute([$questionId]);
    $row = $q->fetch();
    if (!$row) return null;
    $right = (int)$row['correct'] === $choice;
    $answers[$questionId] = $choice;
    $correctCount = (int)$a['correct'] + ($right ? 1 : 0);
    $done = count($answers) >= count($ids);
    $pdo->prepare("UPDATE quiz_attempts SET answers = ?, correct = ?, finished_at = ? WHERE id = ?")
        ->execute([json_encode($answers), $correctCount, $done ? date('Y-m-d H:i:s') : null, $attemptId]);
    return ['is_right' => $right, 'correct_choice' => (int)$row['correct'], 'explanation' => $row['explanation'],
            'done' => $done, 'score' => $correctCount, 'total' => count($ids)];
}
