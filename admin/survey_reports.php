<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/student_avatar.php';
require_once __DIR__ . '/../includes/survey_retention.php';
require_role(['admin']);
survey_purge_old($pdo);   // نتایج بیش از ۳۰ روز پاک می‌شوند

$settings = get_settings();
$appName  = $settings['app_name'] ?? 'آموزشگاه زبان';

$classId = (int)($_GET['class_id'] ?? 0);
$classesList = $pdo->query("SELECT id, name FROM classes ORDER BY id DESC")->fetchAll();
if (!$classId && $classesList) {
    $classId = $classesList[0]['id'];
}

$questions = $pdo->query("SELECT * FROM survey_questions WHERE is_active=1 ORDER BY sort_order ASC, id ASC")->fetchAll();

// تعداد کل تکمیل‌شده‌ها برای این کلاس (از طریق class_students)
$stmt = $pdo->prepare("
    SELECT COUNT(DISTINCT ss.id) c 
    FROM survey_submissions ss
    JOIN class_students cs ON cs.student_id = ss.student_id
    WHERE cs.class_id = ? AND ss.submitted_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
");
$stmt->execute([$classId]);
$submissionCount = (int)$stmt->fetchColumn();

// جمع‌بندی هر سوال
$questionStats = [];
foreach ($questions as $q) {
    $stmt = $pdo->prepare("
        SELECT sa.answer_text, COUNT(*) cnt
        FROM survey_answers sa
        JOIN survey_submissions ss ON ss.id = sa.submission_id
        JOIN class_students cs ON cs.student_id = ss.student_id
        WHERE sa.question_id=? AND cs.class_id=? AND ss.submitted_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
        GROUP BY sa.answer_text
        ORDER BY cnt DESC
    ");
    $stmt->execute([$q['id'], $classId]);
    $rows = $stmt->fetchAll();

    $avg = null;
    if ($q['question_type'] === 'rating' && $rows) {
        $sum = 0; $cnt = 0;
        foreach ($rows as $r) { $sum += ((float)$r['answer_text']) * $r['cnt']; $cnt += $r['cnt']; }
        $avg = $cnt ? round($sum / $cnt, 1) : null;
    }
    $questionStats[$q['id']] = ['rows' => $rows, 'avg' => $avg];
}

// لیست پاسخ‌دهندگان این کلاس
$stmt = $pdo->prepare("
    SELECT ss.*, s.full_name AS student_name, s.avatar AS student_avatar
    FROM survey_submissions ss
    JOIN students s ON s.id = ss.student_id
    JOIN class_students cs ON cs.student_id = ss.student_id
    WHERE cs.class_id = ? AND ss.submitted_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
    ORDER BY ss.submitted_at DESC
");
$stmt->execute([$classId]);
$submissions = $stmt->fetchAll();

// جزئیات یک پاسخ‌دهنده خاص
$viewSubmissionId = isset($_GET['view']) ? (int)$_GET['view'] : null;
$viewAnswers = [];
if ($viewSubmissionId) {
    $stmt = $pdo->prepare("
        SELECT sa.answer_text, sq.question_text, sq.question_type
        FROM survey_answers sa JOIN survey_questions sq ON sq.id = sa.question_id
        JOIN survey_submissions ss ON ss.id = sa.submission_id
        WHERE sa.submission_id = ? AND ss.submitted_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
    ");
    $stmt->execute([$viewSubmissionId]);
    $viewAnswers = $stmt->fetchAll();
}
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" class="<?= html_theme_class() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>گزارش نظرسنجی کلاس | <?= e($appName) ?></title>
    <link rel="manifest" href="<?= BASE_URL ?>/manifest.php">
    <link href="../assets/css/style.css" rel="stylesheet">
    <link href="../assets/css/admin-desktop-scale.css?v=<?= (int)filemtime(__DIR__ . '/../assets/css/admin-desktop-scale.css') ?>" rel="stylesheet">
    <script src="../assets/js/tailwind.js"></script>
    <script>tailwind.config = { darkMode: 'class' };</script>
</head>
<body class="bg-zinc-100 dark:bg-zinc-950">
    <div class="max-w-md mx-auto min-h-screen bg-white dark:bg-zinc-900 pb-10">

        <header class="bg-zinc-900 dark:bg-zinc-950 px-5 pt-12 pb-5 flex items-center gap-3 sticky top-0 z-10">
            <a href="survey_questions.php" class="text-zinc-400">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
            </a>
            <h1 class="text-white text-base font-medium flex-1">گزارش نظرسنجی کلاس‌ها</h1>
        </header>

        <div class="px-5 py-4">
            <form method="GET">
                <select name="class_id" onchange="this.form.submit()"
                    class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                    <?php foreach ($classesList as $c): ?>
                    <option value="<?= $c['id'] ?>" <?= $c['id']==$classId?'selected':'' ?>><?= e($c['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </form>
        </div>

        <div class="px-5">
            <p class="text-xs text-zinc-500 dark:text-zinc-400 mb-4">تعداد پاسخ‌دهندگان این کلاس: <span class="font-medium text-zinc-800 dark:text-zinc-200"><?= $submissionCount ?></span></p>

            <h2 class="text-xs font-medium text-zinc-500 dark:text-zinc-400 mb-2">خلاصه پاسخ‌ها</h2>
            <div class="space-y-3 mb-6">
                <?php foreach ($questions as $q): $stat = $questionStats[$q['id']]; ?>
                <div class="bg-white dark:bg-zinc-800 rounded-2xl border border-zinc-200 dark:border-zinc-700 p-4">
                    <p class="text-sm text-zinc-900 dark:text-white mb-2"><?= e($q['question_text']) ?></p>
                    <?php if ($q['question_type'] === 'rating'): ?>
                        <p class="text-lg font-bold text-blue-500"><?= $stat['avg'] ?? '—' ?> <span class="text-xs text-zinc-400 font-normal">میانگین از ۵</span></p>
                    <?php elseif ($q['question_type'] === 'choice'): ?>
                        <?php foreach ($stat['rows'] as $r): ?>
                        <div class="flex items-center justify-between text-xs text-zinc-600 dark:text-zinc-300 py-1">
                            <span><?= e($r['answer_text']) ?></span>
                            <span class="font-medium"><?= $r['cnt'] ?></span>
                        </div>
                        <?php endforeach; ?>
                        <?php if (!$stat['rows']): ?><p class="text-xs text-zinc-400">پاسخی ثبت نشده</p><?php endif; ?>
                    <?php else: ?>
                        <?php foreach ($stat['rows'] as $r): ?>
                        <p class="text-xs text-zinc-600 dark:text-zinc-300 bg-zinc-50 dark:bg-zinc-900 rounded-lg px-3 py-2 mb-1">«<?= e($r['answer_text']) ?>»</p>
                        <?php endforeach; ?>
                        <?php if (!$stat['rows']): ?><p class="text-xs text-zinc-400">پاسخی ثبت نشده</p><?php endif; ?>
                    <?php endif; ?>
                </div>
                <?php endforeach; ?>
            </div>

            <h2 class="text-xs font-medium text-zinc-500 dark:text-zinc-400 mb-2">پاسخ‌دهندگان</h2>
            <div class="space-y-2">
                <?php foreach ($submissions as $s): ?>
                <a href="?class_id=<?= $classId ?>&view=<?= $s['id'] ?>" class="flex items-center justify-between bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5">
                    <span class="text-sm text-zinc-800 dark:text-zinc-200"><?= student_identity_html($s['student_avatar'] ?? null, $s['student_name'], 'sm') ?></span>
                    <span class="text-[10px] text-zinc-400"><?= e(gregorianToJalali($s['submitted_at'])) ?></span>
                </a>
                <?php endforeach; ?>
                <?php if (!$submissions): ?><p class="text-xs text-zinc-400 text-center py-4">هنوز کسی پاسخ نداده است.</p><?php endif; ?>
            </div>
        </div>
    </div>

    <?php if ($viewSubmissionId): ?>
    <div class="fixed inset-0 bg-black/50 z-50 flex items-end sm:items-center justify-center">
        <div class="bg-white dark:bg-zinc-900 w-full max-w-md rounded-t-3xl sm:rounded-3xl p-5 max-h-[90vh] overflow-y-auto">
            <div class="flex items-center justify-between mb-4">
                <h2 class="text-sm font-medium text-zinc-900 dark:text-white">پاسخ‌های ثبت‌شده</h2>
                <a href="?class_id=<?= $classId ?>" class="text-zinc-400">✕</a>
            </div>
            <div class="space-y-3">
                <?php foreach ($viewAnswers as $a): ?>
                <div>
                    <p class="text-xs text-zinc-500 dark:text-zinc-400 mb-1"><?= e($a['question_text']) ?></p>
                    <p class="text-sm text-zinc-900 dark:text-white bg-zinc-50 dark:bg-zinc-800 rounded-lg px-3 py-2">
                        <?= e($a['question_type']==='rating' ? $a['answer_text'].' / ۵' : $a['answer_text']) ?>
                    </p>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <?= theme_toggle_script() ?>
</body>
</html>
