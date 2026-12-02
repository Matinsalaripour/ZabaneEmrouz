<?php
require_once __DIR__ . '/../config.php';
require_role(['teacher']);
require_once __DIR__ . '/../includes/quiz.php';
require_once __DIR__ . '/../includes/quiz_manage.php';

$user = current_user();
if (isset($_GET['manage'])) {
    quiz_manage_page('teacher');
    exit;
}

$ready = quiz_ready($pdo) && leitner_ready($pdo);
$groups = $books = $lessons = $questions = [];
$group = $book = null;
$lesson = trim((string)($_GET['lesson'] ?? ''));
$page = max(1, (int)($_GET['page'] ?? 1));
$pageSize = 50;
$totalQuestions = 0;

if ($ready) {
    $groups = $pdo->query("
        SELECT g.id, g.name
        FROM leitner_groups g
        WHERE EXISTS (
            SELECT 1 FROM leitner_books b
            JOIN quiz_questions q ON q.book_id = b.id
            WHERE b.group_id = g.id
        )
        ORDER BY g.sort_order, g.id
    ")->fetchAll();

    $groupId = (int)($_GET['group'] ?? 0);
    foreach ($groups as $candidate) {
        if ((int)$candidate['id'] === $groupId) {
            $group = $candidate;
            break;
        }
    }

    if ($group) {
        $stmt = $pdo->prepare("
            SELECT b.id, b.title, COUNT(q.id) AS question_count
            FROM leitner_books b
            JOIN quiz_questions q ON q.book_id = b.id
            WHERE b.group_id = ?
            GROUP BY b.id, b.title, b.sort_order
            ORDER BY b.sort_order, b.title
        ");
        $stmt->execute([(int)$group['id']]);
        $books = $stmt->fetchAll();
        $bookId = (int)($_GET['book_id'] ?? 0);
        foreach ($books as $candidate) {
            if ((int)$candidate['id'] === $bookId) {
                $book = $candidate;
                break;
            }
        }
    }

    if ($book) {
        $lessons = quiz_lessons($pdo, (int)$book['id']);
        $lessonIsValid = $lesson === '';
        foreach ($lessons as $candidate) {
            if ((string)$candidate['lesson'] === $lesson) {
                $lessonIsValid = true;
                break;
            }
        }
        if (!$lessonIsValid) {
            $lesson = '';
        }

        $countSql = 'SELECT COUNT(*) FROM quiz_questions WHERE book_id = ?' . ($lesson !== '' ? ' AND lesson = ?' : '');
        $stmt = $pdo->prepare($countSql);
        $stmt->execute($lesson !== '' ? [(int)$book['id'], $lesson] : [(int)$book['id']]);
        $totalQuestions = (int)$stmt->fetchColumn();
        $pageCount = max(1, (int)ceil($totalQuestions / $pageSize));
        $page = min($page, $pageCount);
        $offset = ($page - 1) * $pageSize;

        $questionSql = "SELECT lesson, page, question, opt1, opt2, opt3, opt4
            FROM quiz_questions WHERE book_id = ?" . ($lesson !== '' ? ' AND lesson = ?' : '')
            . " ORDER BY lesson, page, id LIMIT $pageSize OFFSET $offset";
        $stmt = $pdo->prepare($questionSql);
        $stmt->execute($lesson !== '' ? [(int)$book['id'], $lesson] : [(int)$book['id']]);
        $questions = $stmt->fetchAll();
    }
}

$canManage = teacher_has_leitner_access($pdo, (int)$user['id']);
$query = static function (array $changes = []) use ($group, $book, $lesson, $page): string {
    $params = [
        'group' => $group ? (int)$group['id'] : null,
        'book_id' => $book ? (int)$book['id'] : null,
        'lesson' => $lesson !== '' ? $lesson : null,
        'page' => $page > 1 ? $page : null,
    ];
    foreach ($changes as $key => $value) {
        $params[$key] = $value;
    }
    return '?' . http_build_query(array_filter($params, static fn($value): bool => $value !== null && $value !== ''));
};

require_once __DIR__ . '/../includes/ui.php';
ui_page_start('آزمون تستی', 'dashboard.php', '../');
?>
<div class="px-5 py-5 space-y-4">
    <?php if (!$ready): ?>
        <p class="text-sm text-zinc-400 text-center py-10">آزمون تستی هنوز فعال نشده است.</p>
    <?php else: ?>
        <p class="text-xs text-zinc-500 dark:text-zinc-400">در این بخش فقط سؤال‌ها و گزینه‌ها نمایش داده می‌شوند و هیچ آزمون یا نمره‌ای برای شما ثبت نمی‌شود.</p>
        <?php if ($canManage): ?>
            <a href="quiz.php?manage=1" class="block text-center rounded-xl bg-blue-50 dark:bg-blue-900/20 text-blue-700 dark:text-blue-300 px-4 py-3 text-xs">مدیریت سؤال‌های آزمون</a>
        <?php endif; ?>
        <form method="GET" class="space-y-2">
            <select name="group" onchange="this.form.submit()" class="<?= UI_INPUT ?>">
                <option value="">انتخاب گروه...</option>
                <?php foreach ($groups as $item): ?>
                    <option value="<?= (int)$item['id'] ?>" <?= $group && (int)$group['id'] === (int)$item['id'] ? 'selected' : '' ?>><?= e($item['name']) ?></option>
                <?php endforeach; ?>
            </select>
            <?php if ($group): ?>
                <select name="book_id" onchange="this.form.submit()" class="<?= UI_INPUT ?>">
                    <option value="">انتخاب کتاب...</option>
                    <?php foreach ($books as $item): ?>
                        <option value="<?= (int)$item['id'] ?>" <?= $book && (int)$book['id'] === (int)$item['id'] ? 'selected' : '' ?>><?= e($item['title']) ?> (<?= ui_fa_digits((string)(int)$item['question_count']) ?> سؤال)</option>
                    <?php endforeach; ?>
                </select>
            <?php endif; ?>
            <?php if ($book && $lessons): ?>
                <select name="lesson" onchange="this.form.submit()" class="<?= UI_INPUT ?>">
                    <option value="">همه‌ی درس‌ها</option>
                    <?php foreach ($lessons as $item): ?>
                        <option value="<?= e($item['lesson']) ?>" <?= $lesson === (string)$item['lesson'] ? 'selected' : '' ?>><?= e($item['lesson']) ?></option>
                    <?php endforeach; ?>
                </select>
            <?php endif; ?>
        </form>

        <?php if (!$group): ?>
            <p class="text-sm text-zinc-400 text-center py-8">برای دیدن سؤال‌ها، یک گروه را انتخاب کنید.</p>
        <?php elseif (!$book): ?>
            <p class="text-sm text-zinc-400 text-center py-8">برای دیدن سؤال‌ها، یک کتاب را انتخاب کنید.</p>
        <?php else: ?>
            <h2 class="text-sm font-bold text-zinc-800 dark:text-zinc-100"><?= e($book['title']) ?><?= $lesson !== '' ? ' · ' . e($lesson) : '' ?></h2>
            <p class="text-[11px] text-zinc-500"><?= ui_fa_digits((string)$totalQuestions) ?> سؤال<?= $totalQuestions > $pageSize ? ' · صفحه ' . ui_fa_digits((string)$page) . ' از ' . ui_fa_digits((string)ceil($totalQuestions / $pageSize)) : '' ?></p>
            <?php foreach ($questions as $index => $question): ?>
                <article class="rounded-2xl border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-800 p-4 space-y-2">
                    <p class="text-sm font-medium leading-7 text-zinc-900 dark:text-white" dir="auto">
                        <?= ui_fa_digits((string)($offset + $index + 1)) ?>. <?= e($question['question']) ?>
                    </p>
                    <?php if ($question['lesson'] || $question['page']): ?>
                        <p class="text-[10px] text-zinc-400"><?= e((string)$question['lesson']) ?><?= $question['page'] ? ' · صفحه ' . ui_fa_digits((string)(int)$question['page']) : '' ?></p>
                    <?php endif; ?>
                    <ol class="space-y-1 text-xs text-zinc-700 dark:text-zinc-300" dir="auto">
                        <?php for ($option = 1; $option <= 4; $option++): ?>
                            <li><?= ui_fa_digits((string)$option) ?>) <?= e((string)$question['opt' . $option]) ?></li>
                        <?php endfor; ?>
                    </ol>
                </article>
            <?php endforeach; ?>
            <?php if (!$questions): ?><p class="text-sm text-zinc-400 text-center py-8">سؤالی برای این انتخاب وجود ندارد.</p><?php endif; ?>
            <?php if ($totalQuestions > $pageSize): ?>
                <nav class="flex items-center justify-between text-xs">
                    <?php if ($page > 1): ?><a class="text-blue-600" href="<?= e($query(['page' => $page - 1])) ?>">سؤال‌های قبلی</a><?php else: ?><span></span><?php endif; ?>
                    <?php if ($page < (int)ceil($totalQuestions / $pageSize)): ?><a class="text-blue-600" href="<?= e($query(['page' => $page + 1])) ?>">سؤال‌های بعدی</a><?php endif; ?>
                </nav>
            <?php endif; ?>
        <?php endif; ?>
    <?php endif; ?>
</div>
<?php ui_page_end(); ?>
