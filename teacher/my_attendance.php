<?php
require_once __DIR__ . '/../config.php';
require_role(['teacher']);

$settings = get_settings();
$appName  = $settings['app_name'] ?? 'آموزشگاه زبان';
$user     = current_user();

// پیدا کردن teacher_id از روی user_id
$stmt = $pdo->prepare("SELECT id FROM teachers WHERE user_id=?");
$stmt->execute([$user['id']]);
$teacherId = $stmt->fetch()['id'] ?? 0;

// فقط رکوردهای حضور و غیاب خودِ همین معلم — هیچ معلمی نمی‌تواند حضور و
// غیاب معلم دیگری را ببیند، و این صفحه کاملاً فقط‌خواندنی است (بدون
// امکان ویرایش، طبق درخواست)
$fromDate = $_GET['from'] ?? date('Y-m-01');
$toDate   = $_GET['to'] ?? date('Y-m-d');

$stmt = $pdo->prepare("
    SELECT * FROM teacher_attendance
    WHERE teacher_id = ? AND attendance_date BETWEEN ? AND ?
    ORDER BY attendance_date DESC, shift ASC
");
$stmt->execute([$teacherId, $fromDate, $toDate]);
$records = $stmt->fetchAll();

$counts = ['present' => 0, 'absent' => 0, 'late' => 0];
foreach ($records as $r) {
    // اگر رکوردی از قبل با وضعیت «بدون کلاس» ثبت شده باشد (از زمانی که آن
    // گزینه وجود داشت)، در آمار خلاصه شمارش نمی‌شود، ولی خودِ رکورد در
    // لیست جزئیات پایین صفحه هنوز درست نمایش داده می‌شود.
    if (isset($counts[$r['status']])) $counts[$r['status']]++;
}
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" class="<?= html_theme_class() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>حضور و غیاب من | <?= e($appName) ?></title>
    <link rel="manifest" href="<?= BASE_URL ?>/manifest.php">
    <link href="../assets/css/style.css" rel="stylesheet">
    <script src="../assets/js/tailwind.js"></script>
    <link href="../assets/css/teacher-portal.css?v=1" rel="stylesheet">
    <script>tailwind.config = { darkMode: 'class' };</script>
</head>
<body class="teacher-portal-page bg-zinc-100 dark:bg-zinc-950">
    <div class="teacher-portal-shell max-w-md mx-auto min-h-screen bg-white dark:bg-zinc-900 pb-10">

        <header class="teacher-page-header bg-zinc-900 dark:bg-zinc-950 px-5 pt-12 pb-5 flex items-center gap-3 sticky top-0 z-10">
            <a href="dashboard.php" class="text-zinc-400">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
            </a>
            <h1 class="text-white text-base font-medium flex-1">حضور و غیاب من</h1>
        </header>

        <!-- فیلتر بازه‌ی تاریخ -->
        <form method="GET" class="px-5 pt-5 grid grid-cols-2 gap-2">
            <div>
                <label class="block text-[11px] text-zinc-500 dark:text-zinc-400 mb-1">از تاریخ</label>
                <input type="date" name="from" value="<?= e($fromDate) ?>" dir="ltr"
                    class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-3 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
            </div>
            <div>
                <label class="block text-[11px] text-zinc-500 dark:text-zinc-400 mb-1">تا تاریخ</label>
                <input type="date" name="to" value="<?= e($toDate) ?>" dir="ltr"
                    class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-3 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
            </div>
            <button type="submit" class="col-span-2 bg-zinc-900 dark:bg-white text-white dark:text-zinc-900 rounded-xl py-2.5 text-sm font-medium mt-1">اعمال بازه</button>
        </form>

        <!-- آمار خلاصه -->
        <div class="px-5 pt-5 grid grid-cols-3 gap-2">
            <?php foreach ([
                ['present','حاضر','green'],['absent','غایب','red'],['late','تأخیر','orange']
            ] as [$key,$lbl,$clr]): ?>
            <div class="text-center bg-<?= $clr ?>-50 dark:bg-<?= $clr ?>-900/20 rounded-xl py-3">
                <div class="text-lg font-bold text-<?= $clr ?>-600 dark:text-<?= $clr ?>-400"><?= $counts[$key] ?></div>
                <div class="text-[10px] text-zinc-500 dark:text-zinc-400"><?= $lbl ?></div>
            </div>
            <?php endforeach; ?>
        </div>

        <!-- لیست روزها -->
        <div class="px-5 pt-6">
            <h2 class="text-xs font-medium text-zinc-500 dark:text-zinc-400 mb-3">جزئیات روزانه (<?= count($records) ?>)</h2>
            <?php if (!$records): ?>
            <div class="bg-zinc-50 dark:bg-zinc-800 rounded-xl px-4 py-8 text-center text-xs text-zinc-400">در این بازه رکوردی برای شما ثبت نشده است.</div>
            <?php endif; ?>
            <div class="space-y-2">
                <?php foreach ($records as $r):
                    $statusLabel = ['present' => 'حاضر', 'absent' => 'غایب', 'late' => 'تأخیر', 'no_class' => 'بدون کلاس'][$r['status']];
                    $statusPillClass = [
                        'present'  => 'bg-green-50 dark:bg-green-900/20 text-green-600 dark:text-green-400',
                        'absent'   => 'bg-red-50 dark:bg-red-900/20 text-red-600 dark:text-red-400',
                        'late'     => 'bg-orange-50 dark:bg-orange-900/20 text-orange-600 dark:text-orange-400',
                        'no_class' => 'bg-zinc-100 dark:bg-zinc-700 text-zinc-500 dark:text-zinc-400',
                    ][$r['status']];
                ?>
                <div class="bg-white dark:bg-zinc-800 rounded-xl border border-zinc-200 dark:border-zinc-700 p-3.5">
                    <div class="flex items-center justify-between">
                        <div>
                            <p class="text-sm text-zinc-900 dark:text-white"><?= e(gregorianToJalali($r['attendance_date'])) ?></p>
                            <p class="text-[10px] text-zinc-400"><?= $r['shift'] === 'morning' ? 'شیفت صبح' : 'شیفت بعدازظهر' ?></p>
                        </div>
                        <span class="text-[10px] font-medium px-2 py-0.5 rounded-full <?= $statusPillClass ?>">
                            <?= $statusLabel ?><?= $r['status'] === 'late' && $r['late_minutes'] ? ' (' . (int)$r['late_minutes'] . ' دقیقه)' : '' ?>
                        </span>
                    </div>
                    <?php if ($r['note']): ?>
                    <p class="text-[11px] text-zinc-400 mt-1"><?= e($r['note']) ?></p>
                    <?php endif; ?>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
    <?= theme_toggle_script() ?>
    <script src="../assets/js/date-picker.js?v=1.4"></script>
</body>
</html>
