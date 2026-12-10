<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/usage.php';
require_once __DIR__ . '/../includes/student_avatar.php';
require_role(['parent']);

$settings = get_settings();
$appName  = $settings['app_name'] ?? 'آموزشگاه زبان';
$user     = current_user();

$childId = (int)($_GET['child_id'] ?? 0);

$stmt = $pdo->prepare("
    SELECT s.* FROM student_parent sp JOIN students s ON s.id = sp.student_id
    WHERE sp.parent_user_id=? AND sp.student_id=?
");
$stmt->execute([$user['id'], $childId]);
$child = $stmt->fetch();
if (!$child) {
    redirect('parent/dashboard.php');
}
usage_track($pdo, (int)$user['id'], (int)$child['id'], 'evaluation', 0, true);   // ثبت «دیدن ارزشیابی/نمرات»

$ratingLabels = ['excellent'=>['عالی','green'],'good'=>['خوب','blue'],'average'=>['متوسط','amber'],'weak'=>['ضعیف','red']];

$stmt = $pdo->prepare("
    SELECT ts.*, c.name AS class_name, t.title AS term_title
    FROM term_scores ts
    JOIN classes c ON c.id = ts.class_id
    JOIN terms t ON t.id = ts.term_id
    WHERE ts.student_id = ?
    ORDER BY ts.updated_at DESC
");
$stmt->execute([$childId]);
$scores = $stmt->fetchAll();

$stmt = $pdo->prepare("
    SELECT de.rating, de.note, cs.session_date, c.name AS class_name, bk.title AS book_title
    FROM daily_evaluations de
    JOIN class_sessions cs ON cs.id = de.session_id
    JOIN classes c ON c.id = cs.class_id
    LEFT JOIN books bk ON bk.id = cs.book_id
    WHERE de.student_id = ?
    ORDER BY cs.session_date DESC LIMIT 20
");
$stmt->execute([$childId]);
$evaluations = $stmt->fetchAll();
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" class="<?= html_theme_class() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>نمرات | <?= e($appName) ?></title>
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
            <div class="flex-1">
                <h1 class="text-white text-sm font-medium"><?= student_identity_html($child['avatar'] ?? null, $child['full_name'], 'sm') ?></h1>
                <p class="text-zinc-400 text-[11px]">نمرات</p>
            </div>
        </header>

        <?= get_parent_high_debt_banner_html($pdo, $user) ?>

        <div class="px-5 py-5">
            <h2 class="text-xs font-medium text-zinc-500 dark:text-zinc-400 mb-3">نمرات رسمی</h2>
            <div class="space-y-2 mb-6">
                <?php foreach ($scores as $sc): ?>
                <div class="bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-2xl p-4">
                    <div class="flex items-center justify-between mb-2">
                        <span class="text-sm text-zinc-800 dark:text-zinc-200"><?= e($sc['class_name']) ?></span>
                        <span class="text-[10px] text-zinc-400"><?= e($sc['term_title']) ?></span>
                    </div>
                    <div class="grid grid-cols-4 gap-2 text-center">
                        <div>
                            <div class="text-xs font-bold text-zinc-700 dark:text-zinc-300"><?= $sc['midterm_score'] ?? '—' ?></div>
                            <div class="text-[9px] text-zinc-400">میان‌ترم</div>
                        </div>
                        <div>
                            <div class="text-xs font-bold text-zinc-700 dark:text-zinc-300"><?= $sc['final_score'] ?? '—' ?></div>
                            <div class="text-[9px] text-zinc-400">پایان‌ترم</div>
                        </div>
                        <div>
                            <div class="text-xs font-bold text-zinc-700 dark:text-zinc-300"><?= $sc['class_activity_score'] ?? '—' ?></div>
                            <div class="text-[9px] text-zinc-400">کلاسی</div>
                        </div>
                        <div>
                            <div class="text-xs font-bold text-blue-500"><?= $sc['total_score'] ?? '—' ?></div>
                            <div class="text-[9px] text-zinc-400">نهایی</div>
                        </div>
                    </div>
                </div>
                <?php endforeach; ?>
                <?php if (!$scores): ?>
                    <p class="text-xs text-zinc-400 text-center py-6">هنوز نمره‌ای ثبت نشده است.</p>
                <?php endif; ?>
            </div>

            <h2 class="text-xs font-medium text-zinc-500 dark:text-zinc-400 mb-3">ارزشیابی روزانه</h2>
            <div class="space-y-2">
             <?php foreach ($evaluations as $ev): ?>
<div class="bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-3">
    <div class="flex items-center justify-between">
        <span class="text-[11px] text-zinc-500 dark:text-zinc-400"><?= e($ev['class_name']) ?> · <?= e(gregorianToJalali($ev['session_date'])) ?></span>
        <span class="text-[11px] px-2.5 py-1 rounded-full bg-<?= $ratingLabels[$ev['rating']][1] ?>-50 dark:bg-<?= $ratingLabels[$ev['rating']][1] ?>-900/20 text-<?= $ratingLabels[$ev['rating']][1] ?>-600 dark:text-<?= $ratingLabels[$ev['rating']][1] ?>-400">
            <?= e($ratingLabels[$ev['rating']][0]) ?>
        </span>
    </div>
    <?php if ($ev['book_title']): ?>
    <p class="text-[10px] text-zinc-400 mt-1">کتاب: <?= e($ev['book_title']) ?></p>
    <?php endif; ?>
    <?php if ($ev['note']): ?>
    <p class="text-[11px] text-zinc-400 mt-1.5"><?= e($ev['note']) ?></p>
    <?php endif; ?>
</div>
<?php endforeach; ?>
                <?php if (!$evaluations): ?>
                    <p class="text-xs text-zinc-400 text-center py-6">ارزشیابی‌ای ثبت نشده است.</p>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <?= theme_toggle_script() ?>
    <script src="../assets/js/date-picker.js?v=1.4"></script>

</body>
</html>