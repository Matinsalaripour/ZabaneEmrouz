<?php
// parent/homework.php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/ui.php';
require_once __DIR__ . '/../includes/student_avatar.php';
require_role(['parent']);

$settings = get_settings();
$appName  = $settings['app_name'] ?? 'آموزشگاه زبان';
$user     = current_user();

// فرزندان این ولی
$stmt = $pdo->prepare("
    SELECT s.* FROM student_parent sp JOIN students s ON s.id = sp.student_id
    WHERE sp.parent_user_id = ? AND s.is_active = 1 ORDER BY s.full_name
");
$stmt->execute([$user['id']]);
$children = $stmt->fetchAll();

if (!$children) {
    redirect('parent/dashboard.php');
}

$selectedChildId = (int)($_GET['child_id'] ?? $children[0]['id']);
$selectedChild = null;
foreach ($children as $c) {
    if ($c['id'] == $selectedChildId) { $selectedChild = $c; break; }
}
if (!$selectedChild) { $selectedChild = $children[0]; }

// کلاس دانش‌آموز
$stmt = $pdo->prepare("
    SELECT c.id, c.name
    FROM class_students cs
    JOIN classes c ON c.id = cs.class_id
    WHERE cs.student_id = ? AND cs.is_active = 1
    LIMIT 1
");
$stmt->execute([$selectedChild['id']]);
$classInfo = $stmt->fetch();

$homeworks = [];
if ($classInfo) {
    $stmt = $pdo->prepare("
        SELECT h.*,
            hs.status, hs.note, hs.checked_at,
            u.full_name AS checked_by_name
        FROM homework h
        LEFT JOIN homework_submissions hs ON hs.homework_id = h.id AND hs.student_id = ?
        LEFT JOIN users u ON u.id = hs.checked_by
        WHERE h.class_id = ?
        ORDER BY h.session_date DESC, h.created_at DESC
    ");
    $stmt->execute([$selectedChild['id'], $classInfo['id']]);
    $homeworks = $stmt->fetchAll();
}
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" class="<?= html_theme_class() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>تکالیف | <?= e($appName) ?></title>
    <link rel="manifest" href="<?= BASE_URL ?>/manifest.php">
    <link href="../assets/css/style.css" rel="stylesheet">
    <script src="../assets/js/tailwind.js"></script>
    <script>tailwind.config = { darkMode: 'class' };</script>
</head>
<body class="bg-zinc-100 dark:bg-zinc-950">
    <div class="max-w-md mx-auto min-h-screen bg-white dark:bg-zinc-900 pb-24">

        <header class="bg-zinc-900 dark:bg-zinc-950 px-5 pt-12 pb-5 flex items-center gap-3 sticky top-0 z-10">
            <a href="dashboard.php?child_id=<?= $selectedChild['id'] ?>" class="text-zinc-400">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
            </a>
            <div class="flex-1">
                <h1 class="text-white text-sm font-medium"><?= student_identity_html($selectedChild['avatar'] ?? null, $selectedChild['full_name'], 'sm') ?></h1>
                <p class="text-zinc-400 text-[11px]">تکالیف</p>
            </div>
        </header>

        <?= get_parent_high_debt_banner_html($pdo, $user) ?>

        <?php if (count($children) > 1): ?>
        <div class="px-5 pt-4">
            <form method="GET">
                <select name="child_id" onchange="this.form.submit()" 
                    class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                    <?php foreach ($children as $c): ?>
                    <option value="<?= $c['id'] ?>" <?= $c['id']==$selectedChild['id']?'selected':'' ?>><?= e($c['full_name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </form>
        </div>
        <?php endif; ?>

        <div class="px-5 py-5">
            <?php if (!$classInfo): ?>
            <div class="text-center py-10 text-zinc-400 text-sm">
                <p>دانش‌آموز در کلاسی ثبت نام نشده است.</p>
            </div>
            <?php elseif (!$homeworks): ?>
            <div class="text-center py-10 text-zinc-400 text-sm">
                <p>تکلیفی برای این کلاس ثبت نشده است.</p>
            </div>
            <?php else: ?>
            <div class="space-y-3">
                <?php foreach ($homeworks as $hw):
                    $statusColors = [
                        'pending' => ['bg-amber-50 dark:bg-amber-900/20 text-amber-600 dark:text-amber-400', 'در انتظار'],
                        'done' => ['bg-green-50 dark:bg-green-900/20 text-green-600 dark:text-green-400', 'انجام شده'],
                        'incomplete' => ['bg-amber-50 dark:bg-amber-900/20 text-amber-600 dark:text-amber-400', 'ناقص'],
                        'late' => ['bg-red-50 dark:bg-red-900/20 text-red-600 dark:text-red-400', 'تأخیر']
                    ];
                    $currentStatus = $hw['status'] ?? 'pending';
                    [$statusClass, $statusLabel] = $statusColors[$currentStatus] ?? $statusColors['pending'];
                ?>
                <div class="bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-2xl p-4">
                    <div class="flex items-start justify-between mb-3">
                        <div class="flex-1">
                            <h3 class="text-sm font-medium text-zinc-900 dark:text-white mb-1"><?= e($hw['title']) ?></h3>
                            <p class="text-[11px] text-zinc-500 dark:text-zinc-400">
                                جلسه: <?= e(gregorianToJalali((string)$hw['session_date'])) ?>
                        <?php if (!empty($hw['created_at'])): ?><br>ثبت تکلیف: <?= e(gregorianToJalali(date('Y-m-d', strtotime($hw['created_at'])))) ?> — <?= e(ui_fa_digits(date('H:i', strtotime($hw['created_at'])))) ?><?php endif; ?>
                                <?php if ($hw['due_date']): ?>
                                <br>مهلت: <?= e(gregorianToJalali((string)$hw['due_date'])) ?>
                                <?php endif; ?>
                            </p>
                        </div>
                        <span class="text-[10px] px-2 py-1 rounded-full <?= $statusClass ?>"><?= e($statusLabel) ?></span>
                    </div>
                    
                    <?php if ($hw['description']): ?>
                    <div class="bg-white dark:bg-zinc-900 rounded-xl p-3 mb-3 border border-zinc-200 dark:border-zinc-700">
                        <p class="text-xs text-zinc-700 dark:text-zinc-300 whitespace-pre-wrap"><?= e($hw['description']) ?></p>
                    </div>
                    <?php endif; ?>

                    <?php if ($hw['note']): ?>
                    <div class="bg-blue-50 dark:bg-blue-900/20 rounded-xl p-3 border border-blue-200 dark:border-blue-800">
                        <p class="text-[10px] text-blue-600 dark:text-blue-400 font-medium mb-1">یادداشت معلم:</p>
                        <p class="text-xs text-blue-700 dark:text-blue-300"><?= e($hw['note']) ?></p>
                        <?php if ($hw['checked_at']): ?>
                        <p class="text-[10px] text-blue-500 dark:text-blue-400 mt-1">
                            بررسی شده در <?= e(gregorianToJalali((string)$hw['checked_at'])) ?>
                            <?php if ($hw['checked_by_name']): ?>
                            توسط <?= e($hw['checked_by_name']) ?>
                            <?php endif; ?>
                        </p>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>
                </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- Bottom Nav -->
    <nav class="fixed bottom-0 left-0 right-0 max-w-md mx-auto bg-white dark:bg-zinc-900 border-t border-zinc-200 dark:border-zinc-800 flex items-center justify-around py-3 px-2">
        <a href="dashboard.php?child_id=<?= $selectedChild['id'] ?>" class="flex flex-col items-center gap-1 text-zinc-400">
            <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 12l2-2m0 0l7-7 7 7M5 10v10a1 1 0 001 1h3m10-11l2 2m-2-2v10a1 1 0 01-1 1h-3m-6 0a1 1 0 001-1v-4a1 1 0 011-1h2a1 1 0 011 1v4a1 1 0 001 1m-6 0h6"/></svg>
            <span class="text-[10px]">داشبورد</span>
        </a>
        <a href="homework.php?child_id=<?= $selectedChild['id'] ?>" class="flex flex-col items-center gap-1 text-blue-500">
            <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-3 7h3m-3 4h3m-6-4h.01M9 16h.01"/></svg>
            <span class="text-[10px] font-medium">تکالیف</span>
        </a>
        <a href="../logout.php" class="flex flex-col items-center gap-1 text-zinc-400">
            <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1"/></svg>
            <span class="text-[10px]">خروج</span>
        </a>
    </nav>

    <?= theme_toggle_script() ?>
    <script src="../assets/js/date-picker.js?v=1.4"></script>

</body>
</html>
