<?php
declare(strict_types=1);
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/student_avatar.php';
require_role(['admin', 'secretary']);

$settings = get_settings();
$appName  = $settings['app_name'] ?? 'آموزشگاه زبان';

// برچسب فارسی برای هر دسته‌ی پیامک — طبق کلیدهای واقعی type که در کل
// پروژه استفاده می‌شوند (dispatch/SmsProvider، Accounting، scores_approval)
$typeLabels = [
    'absence'       => 'غیبت',
    'lateness'      => 'تأخیر',
    'birthday'      => 'تولد',
    'new_charge'    => 'شهریه/هزینه‌ی جدید',
    'payment_success' => 'تایید پرداخت',
    'high_debt'     => 'بدهی بالا',
    'midterm_score' => 'نمره میان‌ترم',
    'final_score'   => 'نمره پایان‌ترم',
    'general'       => 'عمومی',
];
$statusLabels = [
    'sent'    => 'ارسال‌شده',
    'failed'  => 'ناموفق',
    'pending' => 'در صف',
];

// ---- فیلترها ----
$filterType   = $_GET['type'] ?? '';
$filterStatus = $_GET['status'] ?? '';
$fromDate     = $_GET['from'] ?? '';
$toDate       = $_GET['to'] ?? '';
$studentQ     = trim($_GET['q'] ?? '');
$page         = max(1, (int)($_GET['page'] ?? 1));
$perPage      = 30;

// ---- دسته‌های موجود در دیتابیس (برای پر کردن فیلتر بدون هاردکد بیش از حد) ----
$existingTypes = $pdo->query("SELECT DISTINCT type FROM sms_logs ORDER BY type")->fetchAll(PDO::FETCH_COLUMN);

// ---- کوئری اصلی ----
$where  = [];
$params = [];

if ($filterType !== '') {
    $where[] = 'sl.type = ?';
    $params[] = $filterType;
}
if ($filterStatus !== '' && in_array($filterStatus, ['sent', 'failed', 'pending'], true)) {
    $where[] = 'sl.status = ?';
    $params[] = $filterStatus;
}
if ($fromDate !== '' && $toDate !== '') {
    $where[] = 'DATE(sl.created_at) BETWEEN ? AND ?';
    $params[] = $fromDate;
    $params[] = $toDate;
}
if ($studentQ !== '') {
    $where[] = '(s.full_name LIKE ? OR sl.recipient_phone LIKE ?)';
    $params[] = "%{$studentQ}%";
    $params[] = "%{$studentQ}%";
}

$whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

$countStmt = $pdo->prepare("
    SELECT COUNT(*) FROM sms_logs sl LEFT JOIN students s ON s.id = sl.student_id
    {$whereSql}
");
$countStmt->execute($params);
$totalCount = (int)$countStmt->fetchColumn();
$totalPages = max(1, (int)ceil($totalCount / $perPage));
$page = min($page, $totalPages);
$offset = ($page - 1) * $perPage;

$listStmt = $pdo->prepare("
    SELECT sl.*, s.full_name AS student_name, s.avatar AS student_avatar
    FROM sms_logs sl LEFT JOIN students s ON s.id = sl.student_id
    {$whereSql}
    ORDER BY sl.created_at DESC
    LIMIT {$perPage} OFFSET {$offset}
");
$listStmt->execute($params);
$logs = $listStmt->fetchAll();

// ---- شمارش خلاصه بر اساس دسته (برای نمایش تعداد کنار هر گزینه‌ی فیلتر) ----
$typeCounts = $pdo->query("SELECT type, COUNT(*) AS cnt FROM sms_logs GROUP BY type")
    ->fetchAll(PDO::FETCH_KEY_PAIR);

function sms_history_qs(array $overrides = []): string
{
    $params = array_merge($_GET, $overrides);
    foreach ($params as $k => $v) {
        if ($v === '' || $v === null) unset($params[$k]);
    }
    return http_build_query($params);
}
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" class="<?= html_theme_class() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>تاریخچه پیامک‌ها | <?= e($appName) ?></title>
    <link rel="manifest" href="<?= BASE_URL ?>/manifest.php">
    <meta name="theme-color" content="#18181b">
    <link href="../assets/css/style.css" rel="stylesheet">
    <link href="../assets/css/admin-desktop-scale.css?v=<?= (int)filemtime(__DIR__ . '/../assets/css/admin-desktop-scale.css') ?>" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@majidh1/jalalidatepicker/dist/jalalidatepicker.min.css">
    <script src="../assets/js/tailwind.js"></script>
    <script>tailwind.config = { darkMode: 'class' };</script>
</head>
<body class="bg-zinc-100 dark:bg-zinc-950">
    <div class="max-w-md mx-auto min-h-screen bg-white dark:bg-zinc-900 pb-10">

        <header class="bg-zinc-900 dark:bg-zinc-950 px-5 pt-12 pb-5 flex items-center gap-3 sticky top-0 z-10">
            <a href="dashboard.php" class="text-zinc-400">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
            </a>
            <h1 class="text-white text-base font-medium flex-1">تاریخچه پیامک‌ها</h1>
        </header>

        <!-- فیلترها -->
        <form method="GET" class="px-5 pt-5 space-y-3">
            <div class="grid grid-cols-2 gap-3">
                <select name="type" onchange="this.form.submit()"
                    class="bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-3 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                    <option value="">همه‌ی دسته‌ها</option>
                    <?php foreach ($existingTypes as $t): ?>
                    <option value="<?= e($t) ?>" <?= $filterType === $t ? 'selected' : '' ?>>
                        <?= e($typeLabels[$t] ?? $t) ?> (<?= (int)($typeCounts[$t] ?? 0) ?>)
                    </option>
                    <?php endforeach; ?>
                </select>
                <select name="status" onchange="this.form.submit()"
                    class="bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-3 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                    <option value="">همه‌ی وضعیت‌ها</option>
                    <?php foreach ($statusLabels as $val => $lbl): ?>
                    <option value="<?= e($val) ?>" <?= $filterStatus === $val ? 'selected' : '' ?>><?= e($lbl) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="grid grid-cols-2 gap-3">
                <input type="text" id="from_display" readonly placeholder="از تاریخ"
                    value="<?= e($fromDate !== '' ? gregorianToJalali($fromDate) : '') ?>"
                    data-jdp
                    data-jdp-target-value-input="#from_gregorian"
                    data-jdp-target-value-type="gregorian"
                    class="bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-3 py-2.5 text-sm text-zinc-900 dark:text-white outline-none cursor-pointer">
                <input type="hidden" name="from" id="from_gregorian" value="<?= e($fromDate) ?>">

                <input type="text" id="to_display" readonly placeholder="تا تاریخ"
                    value="<?= e($toDate !== '' ? gregorianToJalali($toDate) : '') ?>"
                    data-jdp
                    data-jdp-target-value-input="#to_gregorian"
                    data-jdp-target-value-type="gregorian"
                    class="bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-3 py-2.5 text-sm text-zinc-900 dark:text-white outline-none cursor-pointer">
                <input type="hidden" name="to" id="to_gregorian" value="<?= e($toDate) ?>">
            </div>
            <div class="flex gap-2">
                <input type="text" name="q" value="<?= e($studentQ) ?>" placeholder="جستجوی نام دانش‌آموز یا شماره..."
                    class="flex-1 bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                <button type="submit" class="bg-zinc-900 dark:bg-white text-white dark:text-zinc-900 rounded-xl px-4 py-2.5 text-sm font-medium shrink-0">جستجو</button>
            </div>
            <?php if ($filterType || $filterStatus || $fromDate || $toDate || $studentQ): ?>
            <a href="sms_history.php" class="block text-center text-xs text-zinc-400 underline">پاک کردن فیلترها</a>
            <?php endif; ?>
        </form>

        <!-- خلاصه -->
        <div class="px-5 pt-5">
            <p class="text-xs text-zinc-500 dark:text-zinc-400">
                <?= number_format($totalCount) ?> پیامک یافت شد
                <?= $totalPages > 1 ? '(صفحه ' . $page . ' از ' . $totalPages . ')' : '' ?>
            </p>
        </div>

        <!-- لیست -->
        <div class="px-5 pt-3 space-y-2">
            <?php if (!$logs): ?>
            <div class="bg-zinc-50 dark:bg-zinc-800 rounded-xl px-4 py-10 text-center text-xs text-zinc-400">
                هیچ پیامکی با این فیلترها یافت نشد.
            </div>
            <?php endif; ?>

            <?php foreach ($logs as $log):
                $statusColor = ['sent' => 'green', 'failed' => 'red', 'pending' => 'amber'][$log['status']] ?? 'zinc';
            ?>
            <div class="bg-white dark:bg-zinc-800 rounded-2xl border border-zinc-200 dark:border-zinc-700 p-4">
                <div class="flex items-center justify-between mb-1.5">
                    <span class="text-xs font-medium text-zinc-900 dark:text-white">
                        <?= $log['student_name'] ? student_identity_html($log['student_avatar'] ?? null, $log['student_name'], 'sm') : 'نامشخص' ?>
                    </span>
                    <span class="text-[10px] px-2 py-0.5 rounded-full bg-<?= $statusColor ?>-50 dark:bg-<?= $statusColor ?>-900/20 text-<?= $statusColor ?>-600 dark:text-<?= $statusColor ?>-400">
                        <?= e($statusLabels[$log['status']] ?? $log['status']) ?>
                    </span>
                </div>
                <div class="flex items-center gap-2 text-[10px] text-zinc-400 mb-2">
                    <span><?= e($typeLabels[$log['type']] ?? $log['type']) ?></span>
                    <span>·</span>
                    <span dir="ltr"><?= e($log['recipient_phone']) ?></span>
                    <span>·</span>
                    <span><?= e(gregorianToJalali($log['created_at'], true)) ?></span>
                </div>
                <p class="text-xs text-zinc-600 dark:text-zinc-300 leading-6 bg-zinc-50 dark:bg-zinc-900 rounded-xl p-3">
                    <?= e($log['message_text']) ?>
                </p>
                <?php if ($log['status'] === 'failed' && $log['provider_response']): ?>
                <details class="mt-2">
                    <summary class="text-[10px] text-red-500 cursor-pointer">جزئیات خطا</summary>
                    <p class="text-[10px] text-zinc-400 mt-1 break-all" dir="ltr"><?= e($log['provider_response']) ?></p>
                </details>
                <?php endif; ?>
            </div>
            <?php endforeach; ?>
        </div>

        <!-- صفحه‌بندی -->
        <?php if ($totalPages > 1): ?>
        <div class="px-5 pt-5 flex items-center justify-between">
            <a href="?<?= sms_history_qs(['page' => max(1, $page - 1)]) ?>"
                class="text-xs px-4 py-2 rounded-xl border border-zinc-200 dark:border-zinc-700 <?= $page <= 1 ? 'pointer-events-none opacity-40' : '' ?>">قبلی</a>
            <span class="text-xs text-zinc-400">صفحه <?= $page ?> از <?= $totalPages ?></span>
            <a href="?<?= sms_history_qs(['page' => min($totalPages, $page + 1)]) ?>"
                class="text-xs px-4 py-2 rounded-xl border border-zinc-200 dark:border-zinc-700 <?= $page >= $totalPages ? 'pointer-events-none opacity-40' : '' ?>">بعدی</a>
        </div>
        <?php endif; ?>

    </div>
    <?= theme_toggle_script() ?>
    <script src="https://cdn.jsdelivr.net/npm/@majidh1/jalalidatepicker/dist/jalalidatepicker.min.js"></script>
    <script>
        // فقط تاریخ (بدون زمان)، اعداد فارسی برای هماهنگی با بقیه‌ی رابط کاربری
        jalaliDatepicker.startWatch({
            persianDigits: true,
            autoShow: true,
            hideAfterChange: true,
            time: false
        });
    </script>
</body>
</html>