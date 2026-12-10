<?php
require_once __DIR__ . '/ui.php';
require_once __DIR__ . '/student_avatar.php';

const CLASS_TOPPERS_MEDALS = [1 => '🥇', 2 => '🥈', 3 => '🥉'];

function class_toppers_csrf_token(): string
{
    if (empty($_SESSION['_class_toppers_csrf'])) {
        $_SESSION['_class_toppers_csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['_class_toppers_csrf'];
}

function class_toppers_check_csrf(): void
{
    if (!isset($_POST['csrf_token']) || !hash_equals($_SESSION['_class_toppers_csrf'] ?? '', (string)$_POST['csrf_token'])) {
        http_response_code(400);
        exit('درخواست نامعتبر است.');
    }
}

function class_toppers_rank_rows(array $rows): array
{
    usort($rows, static function (array $a, array $b): int {
        $scoreOrder = ((int)round((float)$b['score'] * 10)) <=> ((int)round((float)$a['score'] * 10));
        return $scoreOrder ?: strcmp((string)$a['name'], (string)$b['name']);
    });

    $rank = 0;
    $previousScore = null;
    foreach ($rows as &$row) {
        $scoreKey = (int)round((float)$row['score'] * 10);
        if ($previousScore === null || $scoreKey !== $previousScore) {
            $rank++;
        }
        $row['rank'] = $rank;
        $row['medal'] = CLASS_TOPPERS_MEDALS[$rank] ?? null;
        $previousScore = $scoreKey;
    }
    unset($row);

    return $rows;
}

function class_toppers_load_live(PDO $pdo, int $classId, int $termId, string $stage, bool $forUpdate = false): array
{
    if (!in_array($stage, ['midterm', 'final'], true)) {
        return ['ok' => false, 'message' => 'مرحله رتبه‌بندی معتبر نیست.', 'context' => null, 'rows' => []];
    }

    $stmt = $pdo->prepare("
        SELECT c.id AS class_id, c.name AS class_name, t.id AS term_id, t.title AS term_title,
               t.is_active AS term_is_active, y.id AS academic_year_id, y.title AS academic_year_title
        FROM classes c
        JOIN terms t ON t.id = ?
        JOIN academic_years y ON y.id = t.academic_year_id
        WHERE c.id = ?
    ");
    $stmt->execute([$termId, $classId]);
    $context = $stmt->fetch();
    if (!$context) {
        return ['ok' => false, 'message' => 'کلاس یا ترم انتخاب‌شده معتبر نیست.', 'context' => null, 'rows' => []];
    }
    $scoreSql = "
        SELECT ts.id, ts.student_id, s.full_name, s.avatar, ts.book_id, ts.midterm_score, ts.final_score,
               ts.class_activity_score, ts.total_score, ts.midterm_sms_sent, ts.midterm_sms_sent_at,
               ts.final_sms_sent, ts.final_sms_sent_at, ts.admin_approved, ts.approved_at
        FROM term_scores ts
        JOIN students s ON s.id = ts.student_id
        WHERE ts.class_id = ? AND ts.term_id = ?
        ORDER BY s.full_name, ts.id
    ";
    if ($forUpdate) {
        $scoreSql .= ' FOR UPDATE';
    }
    $stmt = $pdo->prepare($scoreSql);
    $stmt->execute([$classId, $termId]);
    $scoreRows = $stmt->fetchAll();

    if (!$scoreRows) {
        return ['ok' => false, 'message' => 'برای این کلاس و ترم هنوز نمره‌ای ثبت نشده است.', 'context' => $context, 'rows' => []];
    }

    $bookKeys = [];
    $byStudent = [];
    foreach ($scoreRows as $row) {
        $bookKeys[$row['book_id'] === null ? 'null' : 'book:' . (int)$row['book_id']] = true;
        $studentId = (int)$row['student_id'];
        if (isset($byStudent[$studentId])) {
            return ['ok' => false, 'message' => 'برای یک دانش‌آموز در این کلاس و ترم چند رکورد نمره وجود دارد؛ رتبه‌بندی متوقف شد.', 'context' => $context, 'rows' => []];
        }
        $byStudent[$studentId] = $row;
    }
    if (count($bookKeys) !== 1) {
        return ['ok' => false, 'message' => 'برای این کلاس و ترم بیش از یک شناسه کتاب در نمره‌ها ثبت شده است؛ برای جلوگیری از رتبه‌بندی نادرست، انتشار متوقف شد.', 'context' => $context, 'rows' => []];
    }

    $rankRows = [];
    foreach ($byStudent as $row) {
        if ($stage === 'midterm') {
            if ($row['midterm_score'] === null) {
                continue;
            }
            $score = (float)$row['midterm_score'];
            if ($score < 0 || $score > 40) {
                return ['ok' => false, 'message' => 'نمره میان‌ترم خارج از بازه مجاز است؛ رتبه‌بندی متوقف شد.', 'context' => $context, 'rows' => []];
            }
        } else {
            if ($row['midterm_score'] === null || $row['final_score'] === null || $row['class_activity_score'] === null) {
                continue;
            }
            $midterm = (float)$row['midterm_score'];
            $final = (float)$row['final_score'];
            $activity = (float)$row['class_activity_score'];
            if ($midterm < 0 || $midterm > 40 || $final < 0 || $final > 40 || $activity < 0 || $activity > 20) {
                return ['ok' => false, 'message' => 'یکی از اجزای نمره نهایی خارج از بازه مجاز است؛ رتبه‌بندی متوقف شد.', 'context' => $context, 'rows' => []];
            }
            $score = (float)$row['total_score'];
            if ($score < 0 || $score > 100) {
                return ['ok' => false, 'message' => 'نمره نهایی خارج از بازه ۰ تا ۱۰۰ است؛ رتبه‌بندی متوقف شد.', 'context' => $context, 'rows' => []];
            }
        }

        $rankRows[] = [
            'student_id' => (int)$row['student_id'],
            'name' => (string)$row['full_name'],
            'avatar' => $row['avatar'],
            'score' => $score,
        ];
    }

    if (!$rankRows) {
        return [
            'ok' => false,
            'message' => $stage === 'midterm'
                ? 'هنوز نمره میان‌ترم ثبت نشده است.'
                : 'هنوز نمره نهایی کامل ثبت نشده است.',
            'context' => $context,
            'rows' => [],
        ];
    }

    return [
        'ok' => true,
        'message' => '',
        'context' => $context,
        'rows' => class_toppers_rank_rows($rankRows),
    ];
}

function class_toppers_latest_publication(PDO $pdo, int $classId, int $termId): ?array
{
    $stmt = $pdo->prepare("
        SELECT * FROM class_toppers_publications
        WHERE class_id = ? AND term_id = ?
        ORDER BY version DESC
        LIMIT 1
    ");
    $stmt->execute([$classId, $termId]);
    return $stmt->fetch() ?: null;
}

function class_toppers_publication_rows(PDO $pdo, int $publicationId): array
{
    $stmt = $pdo->prepare("
        SELECT e.student_id, e.student_name_snapshot AS name, s.avatar, e.score, e.`rank`
        FROM class_toppers_publication_entries e
        LEFT JOIN students s ON s.id = e.student_id
        WHERE e.publication_id = ?
        ORDER BY `rank`, student_name_snapshot
    ");
    $stmt->execute([$publicationId]);
    $rows = $stmt->fetchAll();
    foreach ($rows as &$row) {
        $row['student_id'] = (int)$row['student_id'];
        $row['score'] = (float)$row['score'];
        $row['rank'] = (int)$row['rank'];
        $row['medal'] = CLASS_TOPPERS_MEDALS[$row['rank']] ?? null;
    }
    unset($row);
    return $rows;
}

function class_toppers_parent_snapshot_view(PDO $pdo, int $publicationId, int $studentId): array
{
    $stmt = $pdo->prepare("
        SELECT e.student_id, e.student_name_snapshot AS name, s.avatar, e.`rank`
        FROM class_toppers_publication_entries e
        LEFT JOIN students s ON s.id = e.student_id
        WHERE e.publication_id = ? AND e.`rank` <= 3
        ORDER BY e.`rank`, e.student_name_snapshot
    ");
    $stmt->execute([$publicationId]);
    $top = $stmt->fetchAll();
    $stmt = $pdo->prepare("
        SELECT e.student_id, e.student_name_snapshot AS name, s.avatar, e.score, e.`rank`
        FROM class_toppers_publication_entries e
        LEFT JOIN students s ON s.id = e.student_id
        WHERE e.publication_id = ? AND e.student_id = ?
        LIMIT 1
    ");
    $stmt->execute([$publicationId, $studentId]);
    $child = $stmt->fetch() ?: null;
    foreach ($top as &$row) {
        $row['student_id'] = (int)$row['student_id'];
        $row['rank'] = (int)$row['rank'];
        $row['medal'] = CLASS_TOPPERS_MEDALS[$row['rank']] ?? null;
    }
    unset($row);
    if ($child) {
        $child['student_id'] = (int)$child['student_id'];
        $child['score'] = (float)$child['score'];
        $child['rank'] = (int)$child['rank'];
    }
    return ['top' => $top, 'child' => $child];
}

function class_toppers_parent_options(PDO $pdo, int $studentId): array
{
    $stmt = $pdo->prepare("
        SELECT p.academic_year_id, p.academic_year_title_snapshot AS academic_year_title,
               p.term_id, p.term_title_snapshot AS term_title,
               p.class_id, p.class_name_snapshot AS class_name
        FROM class_toppers_publications p
        JOIN (
            SELECT class_id, term_id, MAX(version) AS version
            FROM class_toppers_publications
            GROUP BY class_id, term_id
        ) latest ON latest.class_id = p.class_id AND latest.term_id = p.term_id AND latest.version = p.version
        JOIN class_toppers_publication_entries e ON e.publication_id = p.id
        WHERE e.student_id = ?
        UNION
        SELECT y.id AS academic_year_id, y.title AS academic_year_title,
               t.id AS term_id, t.title AS term_title,
               c.id AS class_id, c.name AS class_name
        FROM term_scores ts
        JOIN terms t ON t.id = ts.term_id
        JOIN academic_years y ON y.id = t.academic_year_id
        JOIN classes c ON c.id = ts.class_id
        WHERE ts.student_id = ?
          AND (ts.midterm_score IS NOT NULL OR ts.final_score IS NOT NULL)
    ");
    $stmt->execute([$studentId, $studentId]);
    return $stmt->fetchAll();
}

function class_toppers_final_started(PDO $pdo, int $classId, int $termId): bool
{
    $stmt = $pdo->prepare("
        SELECT EXISTS(
            SELECT 1 FROM term_scores
            WHERE class_id = ? AND term_id = ?
              AND final_score IS NOT NULL
        )
    ");
    $stmt->execute([$classId, $termId]);
    return (bool)$stmt->fetchColumn();
}

function class_toppers_year_options(PDO $pdo): array
{
    $stmt = $pdo->query("
        SELECT y.id, y.title
        FROM academic_years y
        WHERE EXISTS (
            SELECT 1 FROM terms t
            WHERE t.academic_year_id = y.id
              AND (EXISTS (SELECT 1 FROM term_scores ts WHERE ts.term_id = t.id)
                   OR EXISTS (SELECT 1 FROM class_toppers_publications p WHERE p.term_id = t.id))
        )
        UNION
        SELECT p.academic_year_id AS id, p.academic_year_title_snapshot AS title
        FROM class_toppers_publications p
        ORDER BY id DESC
    ");
    return $stmt->fetchAll();
}

function class_toppers_term_options(PDO $pdo, int $academicYearId): array
{
    $stmt = $pdo->prepare("
        SELECT t.id, t.title
        FROM terms t
        WHERE t.academic_year_id = ?
          AND (EXISTS (SELECT 1 FROM term_scores ts WHERE ts.term_id = t.id)
               OR EXISTS (SELECT 1 FROM class_toppers_publications p WHERE p.term_id = t.id))
        UNION
        SELECT p.term_id AS id, p.term_title_snapshot AS title
        FROM class_toppers_publications p
        WHERE p.academic_year_id = ?
        ORDER BY id DESC
    ");
    $stmt->execute([$academicYearId, $academicYearId]);
    return $stmt->fetchAll();
}

function class_toppers_class_options(PDO $pdo, int $termId, ?int $teacherId = null): array
{
    if ($teacherId !== null) {
        $stmt = $pdo->prepare("
            SELECT DISTINCT c.id, c.name
            FROM classes c
            WHERE c.teacher_id = ?
              AND (EXISTS (SELECT 1 FROM term_scores ts WHERE ts.class_id = c.id AND ts.term_id = ?)
                   OR EXISTS (SELECT 1 FROM class_toppers_publications p WHERE p.class_id = c.id AND p.term_id = ?))
            ORDER BY c.name
        ");
        $stmt->execute([$teacherId, $termId, $termId]);
        return $stmt->fetchAll();
    }

    $stmt = $pdo->prepare("
        SELECT id, MAX(name) AS name
        FROM (
            SELECT c.id, c.name
            FROM classes c
            WHERE EXISTS (SELECT 1 FROM term_scores ts WHERE ts.class_id = c.id AND ts.term_id = ?)
            UNION ALL
            SELECT p.class_id AS id, p.class_name_snapshot AS name
            FROM class_toppers_publications p
            WHERE p.term_id = ?
        ) class_options
        GROUP BY id
        ORDER BY name
    ");
    $stmt->execute([$termId, $termId]);
    return $stmt->fetchAll();
}

function class_toppers_same_rows(array $current, array $latest): bool
{
    if (count($current) !== count($latest)) {
        return false;
    }
    $latestByStudent = [];
    foreach ($latest as $row) {
        $latestByStudent[(int)$row['student_id']] = [
            'name' => (string)$row['name'],
            'score' => (int)round((float)$row['score'] * 10),
            'rank' => (int)$row['rank'],
        ];
    }
    foreach ($current as $row) {
        $studentId = (int)$row['student_id'];
        if (!isset($latestByStudent[$studentId])
            || $latestByStudent[$studentId]['name'] !== (string)$row['name']
            || $latestByStudent[$studentId]['score'] !== (int)round((float)$row['score'] * 10)
            || $latestByStudent[$studentId]['rank'] !== (int)$row['rank']) {
            return false;
        }
    }
    return true;
}

function class_toppers_publish_final(PDO $pdo, int $classId, int $termId, int $userId, bool $correction, string $reason = ''): array
{
    $reason = trim($reason);
    if ($classId <= 0 || $termId <= 0) {
        throw new ClassToppersPublicationException('کلاس و ترم معتبر انتخاب نشده‌اند.');
    }
    if ($userId <= 0) {
        throw new ClassToppersPublicationException('کاربر منتشرکننده معتبر نیست.');
    }
    $reasonLength = preg_match_all('/./us', $reason);
    if ($correction && ($reason === '' || $reasonLength === false || $reasonLength > 500)) {
        throw new ClassToppersPublicationException('برای اصلاح آرشیو، دلیل معتبر (حداکثر ۵۰۰ نویسه) الزامی است.');
    }

    $pdo->beginTransaction();
    try {
        $lock = $pdo->prepare('SELECT id FROM classes WHERE id = ? FOR UPDATE');
        $lock->execute([$classId]);
        if (!$lock->fetchColumn()) {
            throw new ClassToppersPublicationException('کلاس انتخاب‌شده دیگر در دسترس نیست.');
        }

        $live = class_toppers_load_live($pdo, $classId, $termId, 'final', true);
        if (!$live['ok']) {
            throw new ClassToppersPublicationException($live['message']);
        }

        $latest = class_toppers_latest_publication($pdo, $classId, $termId);
        if ($correction && !$latest) {
            throw new ClassToppersPublicationException('برای این کلاس و ترم هنوز آرشیوی وجود ندارد که اصلاح شود.');
        }
        if (!$correction && $latest) {
            throw new ClassToppersPublicationException('رتبه‌بندی این ترم قبلاً منتشر شده است؛ برای اصلاح، اقدام اصلاح آرشیو را انتخاب کنید.');
        }
        if ($latest && class_toppers_same_rows($live['rows'], class_toppers_publication_rows($pdo, (int)$latest['id']))) {
            throw new ClassToppersPublicationException('نتیجه جدیدی برای ثبت وجود ندارد؛ نسخه تکراری ساخته نشد.');
        }

        $version = $latest ? (int)$latest['version'] + 1 : 1;
        $stmt = $pdo->prepare("
            INSERT INTO class_toppers_publications
                (class_id, term_id, academic_year_id, class_name_snapshot, academic_year_title_snapshot,
                 term_title_snapshot, version, published_by, published_by_name_snapshot,
                 corrects_publication_id, correction_reason)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([
            $classId,
            $termId,
            (int)$live['context']['academic_year_id'],
            $live['context']['class_name'],
            $live['context']['academic_year_title'],
            $live['context']['term_title'],
            $version,
            $userId,
            (string)(current_user()['full_name'] ?? ''),
            $latest ? (int)$latest['id'] : null,
            $correction ? $reason : null,
        ]);
        $publicationId = (int)$pdo->lastInsertId();

        $insertEntry = $pdo->prepare("
            INSERT INTO class_toppers_publication_entries
                (publication_id, student_id, student_name_snapshot, score, `rank`)
            VALUES (?, ?, ?, ?, ?)
        ");
        foreach ($live['rows'] as $row) {
            $insertEntry->execute([
                $publicationId,
                (int)$row['student_id'],
                (string)$row['name'],
                (float)$row['score'],
                (int)$row['rank'],
            ]);
        }

        $pdo->commit();
        return ['id' => $publicationId, 'version' => $version, 'context' => $live['context']];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function class_toppers_format_score(float $score): string
{
    $formatted = rtrim(rtrim(number_format($score, 1, '.', ''), '0'), '.');
    return ui_fa_digits($formatted);
}

function class_toppers_render_staff_table(array $rows, string $scoreHeading = 'نمره'): void
{
    if (!$rows) {
        echo '<p class="text-sm text-zinc-400 text-center py-8">رتبه‌ای برای نمایش وجود ندارد.</p>';
        return;
    }

    echo '<div class="overflow-x-auto"><table class="w-full text-sm text-right border-collapse">';
    echo '<thead><tr class="bg-zinc-50 dark:bg-zinc-800 text-zinc-500"><th class="p-3">رتبه</th><th class="p-3">نام دانش‌آموز</th><th class="p-3">' . e($scoreHeading) . '</th></tr></thead><tbody>';
    foreach ($rows as $row) {
        $rank = (int)$row['rank'];
        $medal = $row['medal'] ?? (CLASS_TOPPERS_MEDALS[$rank] ?? null);
        $rankLabel = $medal ? $medal . ' ' . ui_fa_digits((string)$rank) : ui_fa_digits((string)$rank);
        echo '<tr class="border-t border-zinc-200 dark:border-zinc-700">';
        echo '<td class="p-3 font-bold">' . e($rankLabel) . '</td>';
        echo '<td class="p-3" dir="auto"><span class="inline-flex items-center gap-2">' . student_avatar_badge_html($row['avatar'] ?? null, (string)$row['name'], 'sm') . e((string)$row['name']) . '</span></td>';
        echo '<td class="p-3 font-bold">' . e(class_toppers_format_score((float)$row['score'])) . '</td>';
        echo '</tr>';
    }
    echo '</tbody></table></div>';
}

class ClassToppersPublicationException extends RuntimeException
{
}
