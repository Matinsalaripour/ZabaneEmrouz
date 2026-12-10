<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/student_avatar.php';
require_role(['parent']);

$settings = get_settings();
$appName  = $settings['app_name'] ?? 'آموزشگاه زبان';
$user     = current_user();

$childId = (int)($_GET['child_id'] ?? 0);
$termId  = (int)($_GET['term_id'] ?? 0);

$stmt = $pdo->prepare("
    SELECT s.* FROM student_parent sp JOIN students s ON s.id = sp.student_id
    WHERE sp.parent_user_id=? AND sp.student_id=?
");
$stmt->execute([$user['id'], $childId]);
$child = $stmt->fetch();
if (!$child || !$termId) {
    redirect('parent/dashboard.php');
}

// اگر قبلاً پاسخ داده، مستقیم به کارنامه برو
$stmt = $pdo->prepare("SELECT id FROM survey_submissions WHERE student_id=? AND term_id=?");
$stmt->execute([$childId, $termId]);
if ($stmt->fetch()) {
    redirect('parent/report_card.php?child_id=' . $childId . '&term_id=' . $termId);
}

$stmt = $pdo->prepare("SELECT title FROM terms WHERE id=?");
$stmt->execute([$termId]);
$termTitle = $stmt->fetchColumn();

$errors = [];
$questions = $pdo->query("SELECT * FROM survey_questions WHERE is_active=1 ORDER BY sort_order ASC, id ASC")->fetchAll();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $answers = $_POST['answers'] ?? [];
    foreach ($questions as $q) {
        if (!isset($answers[$q['id']]) || trim($answers[$q['id']]) === '') {
            $errors[] = 'لطفاً به همه سوالات پاسخ دهید.';
            break;
        }
    }

    if (!$errors) {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare("INSERT INTO survey_submissions (student_id, term_id, parent_user_id) VALUES (?,?,?)");
        $stmt->execute([$childId, $termId, $user['id']]);
        $submissionId = (int)$pdo->lastInsertId();

        $stmtA = $pdo->prepare("INSERT INTO survey_answers (submission_id, question_id, answer_text) VALUES (?,?,?)");
        foreach ($questions as $q) {
            $stmtA->execute([$submissionId, $q['id'], trim($answers[$q['id']])]);
        }
        $pdo->commit();
        redirect('parent/report_card.php?child_id=' . $childId . '&term_id=' . $termId);
    }
}
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" class="<?= html_theme_class() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>نظرسنجی | <?= e($appName) ?></title>
    <link rel="manifest" href="<?= BASE_URL ?>/manifest.php">
    <link href="../assets/css/style.css" rel="stylesheet">
    <script src="../assets/js/tailwind.js"></script>
    <script>tailwind.config = { darkMode: 'class' };</script>
</head>
<body class="bg-zinc-100 dark:bg-zinc-950">
    <div class="max-w-md mx-auto min-h-screen bg-white dark:bg-zinc-900 pb-10">

        <header class="bg-zinc-900 dark:bg-zinc-950 px-5 pt-12 pb-5 flex items-center gap-3 sticky top-0 z-10">
            <a href="dashboard.php?child_id=<?= $childId ?>" class="text-zinc-400">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
            </a>
            <h1 class="text-white text-base font-medium flex-1">نظرسنجی ترم <?= e($termTitle) ?></h1>
        </header>

        <?= get_parent_high_debt_banner_html($pdo, $user) ?>

        <p class="px-5 pt-4 text-xs text-zinc-500 dark:text-zinc-400">
            لطفاً قبل از مشاهده کارنامه <?= student_identity_html($child['avatar'] ?? null, $child['full_name'], 'sm') ?>، به چند سوال کوتاه پاسخ دهید.
        </p>

        <?php if ($errors): ?>
        <div class="mx-5 mt-4 bg-red-50 dark:bg-red-900/20 text-red-600 dark:text-red-400 text-xs rounded-xl px-4 py-3"><?= e(implode(' ', $errors)) ?></div>
        <?php endif; ?>

        <?php if (!$questions): ?>
        <div class="px-5 py-10 text-center text-sm text-zinc-400">
            سوالی برای نظرسنجی تعریف نشده است.
            <a href="report_card.php?child_id=<?= $childId ?>&term_id=<?= $termId ?>&skip_survey=1" class="block mt-4 text-blue-500">ادامه به کارنامه ←</a>
        </div>
        <?php else: ?>
        <form method="POST" class="px-5 py-5 space-y-5">
            <?php foreach ($questions as $q):
                $opts = $q['options'] ? array_map('trim', explode(',', $q['options'])) : [];
            ?>
            <div>
                <label class="block text-sm text-zinc-800 dark:text-zinc-200 mb-2"><?= e($q['question_text']) ?></label>

                <?php if ($q['question_type'] === 'rating'): ?>
                <div class="flex items-center gap-2">
                    <?php for ($i = 1; $i <= 5; $i++): ?>
                    <label class="flex-1 text-center bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl py-2.5 text-sm cursor-pointer has-[:checked]:bg-blue-500 has-[:checked]:text-white has-[:checked]:border-blue-500">
                        <input type="radio" name="answers[<?= $q['id'] ?>]" value="<?= $i ?>" class="hidden" required><?= $i ?>
                    </label>
                    <?php endfor; ?>
                </div>

                <?php elseif ($q['question_type'] === 'choice'): ?>
                <div class="space-y-2">
                    <?php foreach ($opts as $opt): ?>
                    <label class="flex items-center gap-2 bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm cursor-pointer has-[:checked]:border-blue-500">
                        <input type="radio" name="answers[<?= $q['id'] ?>]" value="<?= e($opt) ?>" required> <?= e($opt) ?>
                    </label>
                    <?php endforeach; ?>
                </div>

                <?php else: ?>
                <textarea name="answers[<?= $q['id'] ?>]" rows="3" required
                    class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none resize-none"></textarea>
                <?php endif; ?>
            </div>
            <?php endforeach; ?>

            <button type="submit" class="w-full bg-zinc-900 dark:bg-white text-white dark:text-zinc-900 rounded-xl py-3 text-sm font-medium">ثبت و مشاهده کارنامه</button>
        </form>
        <?php endif; ?>
    </div>
    <?= theme_toggle_script() ?>
</body>
</html>