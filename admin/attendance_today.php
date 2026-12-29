<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/student_avatar.php';
require_role(['admin', 'secretary']);

$settings = get_settings();
$appName  = $settings['app_name'] ?? 'آموزشگاه زبان';
$user     = current_user();

// =====================================================
// غیبت‌ها و تأخیرهای «امروز» — همان اطلاعاتی که بالای داشبورد خلاصه‌اش
// نشان داده می‌شود. این صفحه با کلیک روی آن دو کارت باز می‌شود.
// =====================================================
$today = date('Y-m-d');

$rows = $pdo->prepare("
    SELECT a.id, a.status, s.full_name AS student_name, s.avatar AS student_avatar, s.id AS student_id,
           c.id AS class_id, c.name AS class_name, cs.session_date
    FROM attendance a
    JOIN students s ON s.id = a.student_id
    JOIN class_sessions cs ON cs.id = a.session_id
    JOIN classes c ON c.id = cs.class_id
    WHERE cs.session_date = ? AND a.status IN ('absent','excused','late')
    ORDER BY a.status ASC, c.name ASC, s.full_name ASC
");
$rows->execute([$today]);
$all = $rows->fetchAll();

// غایبین = غیرموجه (absent) + موجه (excused)
$absences = array_values(array_filter($all, fn($r) => in_array($r['status'], ['absent', 'excused'], true)));
$excusedCount = count(array_filter($absences, fn($r) => $r['status'] === 'excused'));
$lates    = array_values(array_filter($all, fn($r) => $r['status'] === 'late'));
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" class="<?= html_theme_class() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>غیبت و تأخیر امروز | <?= e($appName) ?></title>
    <link rel="manifest" href="<?= BASE_URL ?>/manifest.php">
    <meta name="theme-color" content="#18181b">
    <link href="../assets/css/style.css" rel="stylesheet">
    <link href="../assets/css/admin-desktop-scale.css?v=<?= (int)filemtime(__DIR__ . '/../assets/css/admin-desktop-scale.css') ?>" rel="stylesheet">
    <script src="../assets/js/tailwind.js"></script>
    <script>tailwind.config = { darkMode: 'class' };</script>
</head>
<body class="bg-zinc-100 dark:bg-zinc-950">
    <div class="max-w-md mx-auto min-h-screen bg-white dark:bg-zinc-900 pb-10">

        <header class="bg-zinc-900 dark:bg-zinc-950 px-5 pt-12 pb-5 flex items-center gap-3 sticky top-0 z-10">
            <a href="dashboard.php" class="text-zinc-400">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
            </a>
            <div class="flex-1">
                <h1 class="text-white text-base font-medium">غیبت و تأخیر امروز</h1>
                <p class="text-zinc-400 text-[11px] mt-0.5" dir="ltr"><?= e(gregorianToJalali($today)) ?></p>
            </div>
        </header>

        <div class="px-5 pt-5">
            <h2 class="text-xs font-medium text-red-500 mb-2">غیبت‌های امروز (<?= count($absences) ?>)
                <?php if ($absences): ?><span class="text-[10px] font-normal text-zinc-400"> — <?= count($absences) - $excusedCount ?> غیرموجه · <?= $excusedCount ?> موجه</span><?php endif; ?></h2>
            <?php if (!$absences): ?>
            <div class="bg-zinc-50 dark:bg-zinc-800 rounded-xl px-4 py-6 text-center text-xs text-zinc-400 mb-5">امروز غیبتی ثبت نشده است.</div>
            <?php else: ?>
            <div class="space-y-2 mb-5">
                <?php foreach ($absences as $r): ?>
                <a href="../admin/students.php?q=<?= urlencode($r['student_name']) ?>" class="flex items-center justify-between bg-red-50 dark:bg-red-900/20 rounded-xl border border-red-200 dark:border-red-900/40 px-4 py-2.5">
                    <span class="text-sm text-zinc-900 dark:text-white"><?= student_identity_html($r['student_avatar'] ?? null, $r['student_name'], 'sm') ?></span>
                    <span class="flex items-center gap-2 shrink-0">
                        <span class="text-[11px] text-red-500"><?= e($r['class_name']) ?></span>
                        <?php if ($r['status'] === 'excused'): ?>
                        <span class="text-[11px] font-medium px-2 py-0.5 rounded-full bg-green-100 dark:bg-green-900/30 text-green-700 dark:text-green-400">موجه</span>
                        <?php else: ?>
                        <span class="text-[11px] font-medium px-2 py-0.5 rounded-full bg-red-100 dark:bg-red-900/30 text-red-700 dark:text-red-400">غیرموجه</span>
                        <?php endif; ?>
                    </span>
                </a>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>

            <h2 class="text-xs font-medium text-amber-500 mb-2">تأخیرهای امروز (<?= count($lates) ?>)</h2>
            <?php if (!$lates): ?>
            <div class="bg-zinc-50 dark:bg-zinc-800 rounded-xl px-4 py-6 text-center text-xs text-zinc-400">امروز تأخیری ثبت نشده است.</div>
            <?php else: ?>
            <div class="space-y-2">
                <?php foreach ($lates as $r): ?>
                <a href="../admin/students.php?q=<?= urlencode($r['student_name']) ?>" class="flex items-center justify-between bg-amber-50 dark:bg-amber-900/20 rounded-xl border border-amber-200 dark:border-amber-900/40 px-4 py-2.5">
                    <span class="text-sm text-zinc-900 dark:text-white"><?= student_identity_html($r['student_avatar'] ?? null, $r['student_name'], 'sm') ?></span>
                    <span class="text-[11px] text-amber-500"><?= e($r['class_name']) ?></span>
                </a>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </div>

    </div>
</body>
</html>
