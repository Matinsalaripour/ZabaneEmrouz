<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/student_avatar.php';
require_role(['admin']);

$settings = get_settings();
$appName  = $settings['app_name'] ?? 'آموزشگاه زبان';

$q = trim($_GET['q'] ?? '');

$studentResults = [];
$classResults = [];

if ($q !== '') {
    $stmt = $pdo->prepare("
        SELECT s.*, GROUP_CONCAT(c.name SEPARATOR '، ') AS class_names
        FROM students s
        LEFT JOIN class_students cs ON cs.student_id = s.id AND cs.is_active = 1
        LEFT JOIN classes c ON c.id = cs.class_id
        WHERE s.is_active = 1 AND (s.full_name LIKE ? OR s.national_code LIKE ?)
        GROUP BY s.id
        ORDER BY s.full_name LIMIT 20
    ");
    $stmt->execute(["%$q%", "%$q%"]);
    $studentResults = $stmt->fetchAll();

    $stmt = $pdo->prepare("
        SELECT c.*, u.full_name AS teacher_name
        FROM classes c
        LEFT JOIN teachers t ON t.id = c.teacher_id
        LEFT JOIN users u ON u.id = t.user_id
        WHERE c.name LIKE ? OR c.level LIKE ?
        ORDER BY c.name LIMIT 20
    ");
    $stmt->execute(["%$q%", "%$q%"]);
    $classResults = $stmt->fetchAll();
}
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" class="<?= html_theme_class() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>جستجو | <?= e($appName) ?></title>
    <link rel="manifest" href="<?= BASE_URL ?>/manifest.php">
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
            <h1 class="text-white text-base font-medium flex-1">جستجو</h1>
        </header>

        <div class="px-5 pt-5">
            <form method="GET" class="relative">
                <input type="text" name="q" value="<?= e($q) ?>" autofocus placeholder="نام دانش‌آموز، کد ملی یا نام کلاس..."
                    class="w-full bg-zinc-100 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl pr-10 pl-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                <svg class="w-4 h-4 text-zinc-400 absolute right-3 top-1/2 -translate-y-1/2" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/></svg>
            </form>
        </div>

        <?php if ($q !== ''): ?>
        <div class="px-5 py-5">
            <?php if ($studentResults): ?>
            <h2 class="text-xs font-medium text-zinc-500 dark:text-zinc-400 mb-3">دانش‌آموزان (<?= count($studentResults) ?>)</h2>
            <div class="space-y-2 mb-6">
                <?php foreach ($studentResults as $s): ?>
                <a href="reports.php?student_id=<?= $s['id'] ?>" class="block bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-3">
                    <p class="text-sm text-zinc-800 dark:text-zinc-200"><?= student_identity_html($s['avatar'] ?? null, $s['full_name'], 'sm') ?></p>
                    <p class="text-[11px] text-zinc-400 mt-0.5"><?= e($s['class_names'] ?: 'بدون کلاس') ?></p>
                </a>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>

            <?php if ($classResults): ?>
            <h2 class="text-xs font-medium text-zinc-500 dark:text-zinc-400 mb-3">کلاس‌ها (<?= count($classResults) ?>)</h2>
            <div class="space-y-2">
                <?php foreach ($classResults as $c): ?>
                <a href="classes.php?manage=<?= $c['id'] ?>" class="block bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-3">
                    <p class="text-sm text-zinc-800 dark:text-zinc-200"><?= e($c['name']) ?> <span class="text-[10px] text-zinc-400">(<?= e($c['level']) ?>)</span></p>
                    <p class="text-[11px] text-zinc-400 mt-0.5">استاد: <?= e($c['teacher_name'] ?? 'تعیین‌نشده') ?></p>
                </a>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>

            <?php if (!$studentResults && !$classResults): ?>
                <p class="text-sm text-zinc-400 text-center py-10">نتیجه‌ای یافت نشد.</p>
            <?php endif; ?>
        </div>
        <?php endif; ?>
    </div>
    <?= theme_toggle_script() ?>
    <script src="../assets/js/date-picker.js?v=1.4"></script>

</body>
</html>