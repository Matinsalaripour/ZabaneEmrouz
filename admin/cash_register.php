<?php
require_once __DIR__ . '/../config.php';
require_role(['admin', 'secretary']);
require_once __DIR__ . '/../includes/Accounting.php';
require_once __DIR__ . '/../includes/student_avatar.php';

$settings = get_settings();
$appName  = $settings['app_name'] ?? 'آموزشگاه زبان';
$acc      = new Accounting($pdo);

// دوره‌ی گزارش: روزانه / ماهانه / سالانه
$period = $_GET['period'] ?? 'daily';
if (!in_array($period, ['daily', 'monthly', 'yearly'], true)) $period = 'daily';

$selectedDate = $_GET['date'] ?? date('Y-m-d');
if (!strtotime($selectedDate)) $selectedDate = date('Y-m-d');

// بازه‌ی دلخواه (شمسی) — فقط برای گزارش ماهانه/سالانه قابل استفاده است.
// اگر مدیر هر دو تاریخ شروع/پایان را مشخص کند، به‌جای محاسبه‌ی خودکار
// «از اول تا آخر همان ماه/سال»، دقیقاً همین بازه استفاده می‌شود.
$rangeStart = trim($_GET['start_date'] ?? '');
$rangeEnd   = trim($_GET['end_date'] ?? '');
$useCustomRange = false;
if ($period !== 'daily' && $rangeStart !== '' && $rangeEnd !== '') {
    if (strtotime($rangeStart) && strtotime($rangeEnd) && strtotime($rangeStart) <= strtotime($rangeEnd)) {
        $useCustomRange = true;
    }
}

// محاسبه‌ی بازه‌ی زمانی بر اساس دوره‌ی انتخاب‌شده
if ($period === 'daily') {
    $fromDate = $toDate = $selectedDate;
    $periodLabel = gregorianToJalali($selectedDate);
} elseif ($useCustomRange) {
    $fromDate = $rangeStart;
    $toDate   = $rangeEnd;
    $periodLabel = 'از ' . gregorianToJalali($fromDate) . ' تا ' . gregorianToJalali($toDate);
} elseif ($period === 'monthly') {
    $fromDate = date('Y-m-01', strtotime($selectedDate));
    $toDate   = date('Y-m-t', strtotime($selectedDate));
    $periodLabel = 'از ' . gregorianToJalali($fromDate) . ' تا ' . gregorianToJalali($toDate);
} else { // yearly
    $fromDate = date('Y-01-01', strtotime($selectedDate));
    $toDate   = date('Y-12-31', strtotime($selectedDate));
    $periodLabel = 'از ' . gregorianToJalali($fromDate) . ' تا ' . gregorianToJalali($toDate);
}

// خلاصه‌ی صندوق بازه‌ی انتخاب‌شده به تفکیک روش پرداخت
$stmt = $pdo->prepare("
    SELECT method, COALESCE(SUM(amount),0) AS total, COUNT(*) AS cnt
    FROM payments
    WHERE DATE(paid_at) BETWEEN ? AND ?
    GROUP BY method
");
$stmt->execute([$fromDate, $toDate]);
$byMethod = [];
foreach ($stmt->fetchAll() as $row) {
    $byMethod[$row['method']] = ['total' => (int)$row['total'], 'cnt' => (int)$row['cnt']];
}

$cashTotal      = $byMethod['cash']['total'] ?? 0;
$posTotal       = $byMethod['pos']['total'] ?? 0;
$bankCardTotal  = $byMethod['manager_bank_card']['total'] ?? 0;
$onlineTotal    = $byMethod['online_gateway']['total'] ?? 0;
$periodTotal    = $cashTotal + $posTotal + $bankCardTotal + $onlineTotal;

// مجموع هزینه‌های ثبت‌شده در همین بازه (شهریه + هزینه‌های جانبی) — «کل مطالبات این بازه»
$stmt = $pdo->prepare("
    SELECT COALESCE(SUM(t.total_amount), 0) AS s FROM tuitions t WHERE DATE(t.created_at) BETWEEN ? AND ?
");
$stmt->execute([$fromDate, $toDate]);
$tuitionChargesTotal = (int)$stmt->fetch()['s'];

$stmt = $pdo->prepare("
    SELECT COALESCE(SUM(sc.amount), 0) AS s FROM student_charges sc WHERE DATE(sc.created_at) BETWEEN ? AND ?
");
$stmt->execute([$fromDate, $toDate]);
$otherChargesTotal = (int)$stmt->fetch()['s'];

$totalChargesThisPeriod = $tuitionChargesTotal + $otherChargesTotal;

// مانده‌ی کل بدهی باز در کل آموزشگاه (در لحظه‌ی مشاهده‌ی گزارش؛ این عدد
// مستقل از بازه‌ی زمانی گزارش است چون بدهی معوق می‌تواند از دوره‌های قبل باقی مانده باشد)
$stmt = $pdo->query("SELECT id FROM students WHERE is_active = 1");
$activeStudentIds = array_column($stmt->fetchAll(), 'id');
$totalOutstanding = 0;
foreach ($activeStudentIds as $sid) {
    $totalOutstanding += $acc->getStudentBalance((int)$sid);
}

// لیست تراکنش‌های این بازه
$stmt = $pdo->prepare("
    SELECT p.*, s.full_name AS student_name, s.avatar AS student_avatar, u.full_name AS operator_name
    FROM payments p
    JOIN students s ON s.id = p.student_id
    LEFT JOIN users u ON u.id = p.operator_user_id
    WHERE DATE(p.paid_at) BETWEEN ? AND ?
    ORDER BY p.paid_at DESC
");
$stmt->execute([$fromDate, $toDate]);
$transactions = $stmt->fetchAll();

$methodLabels = [
    'online_gateway' => 'درگاه آنلاین', 'pos' => 'کارت‌خوان (POS)', 'cash' => 'نقدی', 'manager_bank_card' => 'کارت بانکی مدیر',
];
$periodLabels = ['daily' => 'روزانه', 'monthly' => 'ماهانه', 'yearly' => 'سالانه'];
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" class="<?= html_theme_class() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>گزارش صندوق | <?= e($appName) ?></title>
    <link rel="manifest" href="<?= BASE_URL ?>/manifest.php">
    <meta name="theme-color" content="#18181b">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <link rel="apple-touch-icon" href="<?= BASE_URL ?>/assets/images/icon-192.png">
    <link href="../assets/css/style.css" rel="stylesheet">
    <link href="../assets/css/admin-desktop-scale.css?v=<?= (int)filemtime(__DIR__ . '/../assets/css/admin-desktop-scale.css') ?>" rel="stylesheet">
    <script src="../assets/js/tailwind.js"></script>
    <script>tailwind.config = { darkMode: 'class' };</script>
</head>
<body class="bg-zinc-100 dark:bg-zinc-950">
    <div class="max-w-md mx-auto min-h-screen bg-white dark:bg-zinc-900 pb-10">

        <header class="bg-zinc-900 dark:bg-zinc-950 px-5 pt-12 pb-5 flex items-center gap-3 sticky top-0 z-10">
            <a href="tuitions.php" class="text-zinc-400">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
            </a>
            <h1 class="text-white text-base font-medium flex-1">گزارش صندوق</h1>
        </header>

        <div class="px-5 pt-5">
            <form method="GET" class="mb-4">
                <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">نوع گزارش</label>
                <div class="flex gap-2 bg-zinc-100 dark:bg-zinc-900 rounded-xl p-1 mb-3">
                    <?php foreach ($periodLabels as $pk => $pl): ?>
                    <label class="flex-1 text-center text-xs rounded-lg py-2 cursor-pointer has-[:checked]:bg-white dark:has-[:checked]:bg-zinc-700 has-[:checked]:font-medium">
                        <input type="radio" name="period" value="<?= e($pk) ?>" <?= $period === $pk ? 'checked' : '' ?> class="hidden" onchange="this.form.submit()"> <?= e($pl) ?>
                    </label>
                    <?php endforeach; ?>
                </div>
                <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">
                    <?= $period === 'daily' ? 'تاریخ' : ($period === 'monthly' ? 'یک روز از ماه مورد نظر' : 'یک روز از سال مورد نظر') ?>
                </label>
                <div class="flex gap-2">
                    <input type="date" name="date" value="<?= e($selectedDate) ?>" dir="ltr"
                        class="flex-1 bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                    <button type="submit" class="bg-zinc-900 dark:bg-white text-white dark:text-zinc-900 rounded-xl px-4 text-sm">نمایش</button>
                </div>

                <?php if ($period !== 'daily'): ?>
                <div class="mt-3 bg-zinc-50 dark:bg-zinc-900 rounded-xl p-3">
                    <p class="text-[11px] text-zinc-500 dark:text-zinc-400 mb-2">یا به‌جای گزینه‌ی بالا، یک بازه‌ی دلخواه (تاریخ شمسی) مشخص کنید:</p>
                    <div class="flex gap-2">
                        <div class="flex-1">
                            <label class="block text-[10px] text-zinc-400 mb-1">از تاریخ</label>
                            <input type="date" name="start_date" value="<?= e($rangeStart) ?>" dir="ltr"
                                class="w-full bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                        </div>
                        <div class="flex-1">
                            <label class="block text-[10px] text-zinc-400 mb-1">تا تاریخ</label>
                            <input type="date" name="end_date" value="<?= e($rangeEnd) ?>" dir="ltr"
                                class="w-full bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                        </div>
                    </div>
                    <p class="text-[10px] text-zinc-400 mt-2">اگر «از تاریخ» و «تا تاریخ» هر دو پر شوند، گزارش دقیقاً همین بازه را نشان می‌دهد (به‌جای کل ماه/سال).</p>
                </div>
                <?php endif; ?>
                <p class="text-[10px] text-zinc-400 mt-1" dir="ltr"><?= e($periodLabel) ?></p>
            </form>

            <div class="bg-zinc-900 dark:bg-zinc-800 rounded-2xl p-4 mb-4 text-center">
                <p class="text-zinc-400 text-[11px] mb-1">مجموع دریافتی این بازه</p>
                <p class="text-white text-xl font-bold" dir="ltr"><?= number_format($periodTotal) ?> ت</p>
            </div>

            <div class="grid grid-cols-2 gap-3 mb-3">
                <div class="bg-white dark:bg-zinc-800 rounded-xl border border-zinc-200 dark:border-zinc-700 p-3 text-center">
                    <p class="text-[11px] text-zinc-500 dark:text-zinc-400 mb-1">نقدی</p>
                    <p class="text-sm font-bold text-zinc-900 dark:text-white" dir="ltr"><?= number_format($cashTotal) ?> ت</p>
                </div>
                <div class="bg-white dark:bg-zinc-800 rounded-xl border border-zinc-200 dark:border-zinc-700 p-3 text-center">
                    <p class="text-[11px] text-zinc-500 dark:text-zinc-400 mb-1">کارت‌خوان (POS)</p>
                    <p class="text-sm font-bold text-zinc-900 dark:text-white" dir="ltr"><?= number_format($posTotal) ?> ت</p>
                </div>
                <div class="bg-white dark:bg-zinc-800 rounded-xl border border-zinc-200 dark:border-zinc-700 p-3 text-center">
                    <p class="text-[11px] text-zinc-500 dark:text-zinc-400 mb-1">کارت بانکی مدیر</p>
                    <p class="text-sm font-bold text-zinc-900 dark:text-white" dir="ltr"><?= number_format($bankCardTotal) ?> ت</p>
                </div>
                <div class="bg-white dark:bg-zinc-800 rounded-xl border border-zinc-200 dark:border-zinc-700 p-3 text-center">
                    <p class="text-[11px] text-zinc-500 dark:text-zinc-400 mb-1">درگاه آنلاین</p>
                    <p class="text-sm font-bold text-zinc-900 dark:text-white" dir="ltr"><?= number_format($onlineTotal) ?> ت</p>
                </div>
            </div>

            <div class="space-y-2 mb-5">
                <div class="bg-white dark:bg-zinc-800 rounded-xl border border-zinc-200 dark:border-zinc-700 p-3 flex items-center justify-between">
                    <span class="text-xs text-zinc-600 dark:text-zinc-300">کل هزینه‌های ثبت‌شده در این بازه</span>
                    <span class="text-sm font-bold text-zinc-900 dark:text-white" dir="ltr"><?= number_format($totalChargesThisPeriod) ?> ت</span>
                </div>
                <div class="bg-white dark:bg-zinc-800 rounded-xl border border-zinc-200 dark:border-zinc-700 p-3 flex items-center justify-between">
                    <span class="text-xs text-zinc-600 dark:text-zinc-300">مانده‌ی کل بدهی باز آموزشگاه (لحظه‌ی فعلی)</span>
                    <span class="text-sm font-bold text-red-500" dir="ltr"><?= number_format($totalOutstanding) ?> ت</span>
                </div>
                <div class="bg-zinc-50 dark:bg-zinc-900 rounded-xl p-3 flex items-center justify-between opacity-60">
                    <span class="text-xs text-zinc-500 dark:text-zinc-400">استرداد وجه (بازپرداخت)</span>
                    <span class="text-xs text-zinc-400">هنوز پیاده‌سازی نشده</span>
                </div>
            </div>

            <h2 class="text-xs font-medium text-zinc-500 dark:text-zinc-400 mb-3">تراکنش‌های این بازه (<?= count($transactions) ?>)</h2>
            <?php if (!$transactions): ?>
            <div class="bg-zinc-50 dark:bg-zinc-800 rounded-xl px-4 py-6 text-center text-xs text-zinc-400">تراکنشی در این بازه ثبت نشده است.</div>
            <?php endif; ?>
            <div class="space-y-2">
                <?php foreach ($transactions as $tx): ?>
                <div class="bg-white dark:bg-zinc-800 rounded-xl border border-zinc-200 dark:border-zinc-700 p-3 flex items-center justify-between">
                    <div>
                        <p class="text-xs text-zinc-900 dark:text-white"><?= student_identity_html($tx['student_avatar'] ?? null, $tx['student_name'], 'sm') ?></p>
                        <p class="text-[10px] text-zinc-500 dark:text-zinc-400">
                            <?= e($methodLabels[$tx['method']] ?? $tx['method']) ?>
                            <?php if ($tx['operator_name']): ?> · <?= e($tx['operator_name']) ?><?php endif; ?>
                            · <span dir="ltr"><?= gregorianToJalali(date('Y-m-d', strtotime($tx['paid_at']))) ?> <?= date('H:i', strtotime($tx['paid_at'])) ?></span>
                        </p>
                    </div>
                    <p class="text-xs font-bold text-green-600 dark:text-green-400" dir="ltr"><?= number_format((int)$tx['amount']) ?> ت</p>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
    <?= theme_toggle_script() ?>
    <script src="../assets/js/date-picker.js?v=1.5"></script>
</body>
</html>
