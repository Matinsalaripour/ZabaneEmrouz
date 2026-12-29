<?php
require_once __DIR__ . '/../config.php';
require_role(['admin']); // فقط مدیر می‌تواند شهریه را ویرایش کند (همان محدودیت ثبت/حذف شهریه)
require_once __DIR__ . '/../includes/Accounting.php';
require_once __DIR__ . '/../includes/student_avatar.php';

$settings = get_settings();
$appName  = $settings['app_name'] ?? 'آموزشگاه زبان';
$user     = current_user();
$acc      = new Accounting($pdo);
$flash = ''; $errors = [];

$tuitionId = (int)($_GET['tuition_id'] ?? $_POST['tuition_id'] ?? 0);
if ($tuitionId <= 0) {
    redirect('admin/tuitions.php');
}

$stmt = $pdo->prepare("
    SELECT t.*, s.full_name AS student_name, s.avatar AS student_avatar, c.name AS class_name
    FROM tuitions t
    JOIN students s ON s.id = t.student_id
    JOIN classes c ON c.id = t.class_id
    WHERE t.id = ?
");
$stmt->execute([$tuitionId]);
$tuition = $stmt->fetch();
if (!$tuition) {
    redirect('admin/tuitions.php');
}

// =====================================================
// همه‌ی شهریه‌های «هم‌گروه» (یعنی همان رویداد صدور شهریه برای کل کلاس):
// همان class_id + همان title + همان created_at (تا ثانیه). این دقیقاً
// همان گروهی است که admin/tuitions.php هنگام «ثبت برای کل کلاس» یک‌جا
// می‌سازد. اگر مدیر «ویرایش برای کل کلاس» را انتخاب کند، تغییرات روی همه‌ی
// این ردیف‌ها اعمال می‌شود؛ در غیر این صورت فقط همین یک ردیف ویرایش می‌شود.
// =====================================================
$groupStmt = $pdo->prepare("
    SELECT t.id, s.full_name AS student_name
    FROM tuitions t
    JOIN students s ON s.id = t.student_id
    WHERE t.class_id = ? AND t.title <=> ? AND t.created_at = ?
    ORDER BY s.full_name
");
$groupStmt->execute([$tuition['class_id'], $tuition['title'], $tuition['created_at']]);
$groupMembers = $groupStmt->fetchAll();
$isGroupTuition = count($groupMembers) > 1;

// قسط (تک) این شهریه — برای نمایش مانده‌ی فعلی و پرداختی
$insStmt = $pdo->prepare("SELECT * FROM tuition_installments WHERE tuition_id=? ORDER BY installment_number LIMIT 1");
$insStmt->execute([$tuitionId]);
$installment = $insStmt->fetch();

// =====================================================
// اصلاح دستی مبلغ «پرداخت‌شده»ی این شهریه — برای رفع اشتباهات ثبتی، بدون
// ثبت یک تراکنش پرداخت جدید. طبق الزام کسب‌وکار: «شهریه پرداخت‌شده باید
// قابل ویرایش باشد و روی بدهی کل هم اثر بگذارد» — که خودکار اتفاق می‌افتد
// چون مانده همیشه از amount_paid محاسبه می‌شود.
// =====================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'adjust_paid') {
    $installmentId = (int)($_POST['installment_id'] ?? 0);
    $newPaidAmount  = (int)($_POST['new_paid_amount'] ?? -1);
    $reason         = trim($_POST['reason'] ?? '');

    if ($newPaidAmount < 0) {
        $errors[] = 'مبلغ پرداختی نامعتبر است.';
    } else {
        try {
            $acc->adjustInstallmentPaidAmount($installmentId, $newPaidAmount, $reason ?: null, $user['id']);
            $flash = 'مبلغ پرداخت‌شده اصلاح شد.';
            $insStmt->execute([$tuitionId]);
            $installment = $insStmt->fetch();
        } catch (Throwable $e) {
            $errors[] = 'خطا در اصلاح مبلغ پرداختی: ' . $e->getMessage();
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'update_tuition') {
    $applyToWholeClass = $isGroupTuition && isset($_POST['apply_to_class']);
    $newTitle      = trim($_POST['title'] ?? '');
    $newAmount     = (int)($_POST['total_amount'] ?? 0);
    $newStartDate  = $_POST['start_date'] ?? '';
    $newNotes      = trim($_POST['notes'] ?? '');
    $reason        = trim($_POST['reason'] ?? '');

    if ($newAmount <= 0) {
        $errors[] = 'مبلغ شهریه باید بزرگ‌تر از صفر باشد.';
    }
    if (!$newStartDate || !strtotime($newStartDate)) {
        $errors[] = 'تاریخ شهریه معتبر نیست.';
    }

    if (!$errors) {
        $changes = [
            'title'       => $newTitle ?: null,
            'total_amount' => $newAmount,
            'start_date'  => $newStartDate,
            'notes'       => $newNotes ?: null,
        ];

        $targetIds = $applyToWholeClass ? array_column($groupMembers, 'id') : [$tuitionId];
        $updatedCount = 0;
        try {
            $lastResult = null; $overpaidTotal = 0;
            foreach ($targetIds as $tid) {
                $lastResult = $acc->updateTuition((int)$tid, $changes, $reason ?: null, $user['id']);
                $overpaidTotal += (int)($lastResult['overpaid'] ?? 0);
                $updatedCount++;
            }
            $flash = $applyToWholeClass
                ? "شهریه برای {$updatedCount} دانش‌آموز این کلاس ویرایش شد."
                : 'شهریه با موفقیت ویرایش شد.';
            if (!$applyToWholeClass && $lastResult) {
                // مانده و پرداختی بعد از ویرایش (با احتساب تخفیف) همان لحظه نمایش داده می‌شود
                $flash .= ' مبلغ خالص: ' . number_format((int)$lastResult['net_amount']) . ' — پرداخت‌شده: ' . number_format((int)$lastResult['amount_paid'])
                        . ' — مانده‌ی بدهی: ' . number_format((int)$lastResult['new_remaining']) . ' تومان.';
            }
            if ($overpaidTotal > 0) {
                $flash .= ' ⚠ مبلغ ' . number_format($overpaidTotal) . ' تومان بیشتر از شهریه‌ی جدید پرداخت شده و از سایر بدهی‌های دانش‌آموز کم می‌شود.';
            }

            // بعد از ویرایش موفق، اطلاعات صفحه را دوباره از دیتابیس بخوان
            $stmt->execute([$tuitionId]);
            $tuition = $stmt->fetch();
        } catch (Throwable $e) {
            $errors[] = 'خطا در ویرایش شهریه: ' . $e->getMessage();
        }
    }
}

// قسط (تک) این شهریه — برای نمایش مانده‌ی فعلی و پرداختی
$alreadyPaid = (int)($installment['amount_paid'] ?? 0);

// تاریخچه‌ی ویرایش‌های قبلی این شهریه (اگر وجود داشته باشد)
$logStmt = $pdo->prepare("
    SELECT l.*, u.full_name AS editor_name
    FROM tuition_edit_log l
    LEFT JOIN users u ON u.id = l.edited_by
    WHERE l.tuition_id = ?
    ORDER BY l.edited_at DESC
");
$logStmt->execute([$tuitionId]);
$editLog = $logStmt->fetchAll();

$fieldLabels = [
    'title' => 'عنوان', 'total_amount' => 'مبلغ کل', 'start_date' => 'تاریخ',
    'notes' => 'یادداشت', 'installment_amount' => 'مبلغ قسط',
    'amount_paid_manual_adjust' => 'اصلاح دستی مبلغ پرداختی',
];
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" class="<?= html_theme_class() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>ویرایش شهریه | <?= e($appName) ?></title>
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
            <h1 class="text-white text-base font-medium flex-1">ویرایش شهریه</h1>
        </header>

        <?php if ($flash): ?>
        <div class="mx-5 mt-4 bg-green-50 dark:bg-green-900/20 text-green-600 dark:text-green-400 text-xs rounded-xl px-4 py-3"><?= e($flash) ?></div>
        <?php endif; ?>
        <?php if ($errors): ?>
        <div class="mx-5 mt-4 bg-red-50 dark:bg-red-900/20 text-red-600 dark:text-red-400 text-xs rounded-xl px-4 py-3"><?= e(implode(' ', $errors)) ?></div>
        <?php endif; ?>

        <div class="px-5 pt-5">
            <p class="text-xs text-zinc-500 dark:text-zinc-400 mb-1">دانش‌آموز</p>
            <p class="text-sm font-medium text-zinc-900 dark:text-white mb-4"><?= student_identity_html($tuition['student_avatar'] ?? null, $tuition['student_name'], 'sm') ?> · <?= e($tuition['class_name']) ?></p>

            <?php if ($alreadyPaid > 0): ?>
            <div class="bg-amber-50 dark:bg-amber-900/20 text-amber-700 dark:text-amber-400 text-xs rounded-xl px-4 py-3 mb-4 leading-6">
                این شهریه <span dir="ltr"><?= number_format($alreadyPaid) ?></span> تومان پرداختی دارد. ویرایش مبلغ کل، این
                پرداختی را حذف نمی‌کند — فقط مانده‌ی باقی‌مانده بر اساس مبلغ جدید دوباره محاسبه می‌شود.
                اگر مبلغ جدید از پرداختی کمتر باشد، مانده به‌صورت اعتبار (بستانکاری) نمایش داده خواهد شد.
            </div>
            <?php endif; ?>

            <form method="POST" class="space-y-4">
                <input type="hidden" name="action" value="update_tuition">
                <input type="hidden" name="tuition_id" value="<?= (int)$tuitionId ?>">

                <div>
                    <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">عنوان شهریه (مثلاً «ترم پاییز»)</label>
                    <input type="text" name="title" value="<?= e($tuition['title'] ?? '') ?>"
                        class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                </div>

                <div>
                    <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">مبلغ کل شهریه (تومان)</label>
                    <input type="number" name="total_amount" min="1" required dir="ltr" value="<?= (int)$tuition['total_amount'] ?>"
                        class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                </div>

                <div>
                    <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">تاریخ شروع / سررسید</label>
                    <input type="date" name="start_date" required dir="ltr" value="<?= e($tuition['start_date']) ?>"
                        class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                </div>

                <div>
                    <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">یادداشت (اختیاری)</label>
                    <input type="text" name="notes" value="<?= e($tuition['notes'] ?? '') ?>"
                        class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                </div>

                <div>
                    <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">دلیل ویرایش (اختیاری، برای تاریخچه ثبت می‌شود)</label>
                    <input type="text" name="reason" placeholder="مثلاً: اصلاح مبلغ اشتباه"
                        class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                </div>

                <?php if ($isGroupTuition): ?>
                <label class="flex items-start gap-2.5 bg-zinc-50 dark:bg-zinc-800 rounded-xl px-4 py-3 cursor-pointer">
                    <input type="checkbox" name="apply_to_class" value="1" class="mt-0.5">
                    <span class="text-xs text-zinc-700 dark:text-zinc-300 leading-5">
                        این تغییرات برای همه‌ی <?= count($groupMembers) ?> دانش‌آموزی که این شهریه («<?= e($tuition['title'] ?: 'بدون عنوان') ?>» برای کلاس <?= e($tuition['class_name']) ?>) به‌صورت گروهی برایشان ثبت شده، اعمال شود.
                        <br><span class="text-zinc-400">در غیر این صورت، فقط شهریه‌ی همین دانش‌آموز ویرایش می‌شود.</span>
                    </span>
                </label>
                <?php endif; ?>

                <button type="submit" class="w-full bg-zinc-900 dark:bg-white text-white dark:text-zinc-900 rounded-xl py-2.5 text-sm font-medium">
                    ذخیره‌ی تغییرات
                </button>
            </form>

            <?php if ($installment): ?>
            <h2 class="text-xs font-medium text-zinc-500 dark:text-zinc-400 mb-3 mt-8">اصلاح مبلغ پرداخت‌شده</h2>
            <div class="bg-amber-50 dark:bg-amber-900/20 text-amber-700 dark:text-amber-400 text-xs rounded-xl px-4 py-3 mb-3 leading-6">
                این عملیات مستقیماً مبلغ پرداخت‌شده را روی مقدار جدید تنظیم می‌کند (بدون ثبت یک تراکنش پرداخت عادی) و روی بدهی کل دانش‌آموز نیز اثر می‌گذارد. فقط برای رفع اشتباهات ثبتی استفاده کنید.
            </div>
            <form method="POST" class="space-y-3">
                <input type="hidden" name="action" value="adjust_paid">
                <input type="hidden" name="installment_id" value="<?= (int)$installment['id'] ?>">
                <div>
                    <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">مبلغ پرداخت‌شده‌ی فعلی: <span dir="ltr"><?= number_format($alreadyPaid) ?></span> تومان</label>
                    <input type="number" name="new_paid_amount" min="0" required dir="ltr" value="<?= (int)$alreadyPaid ?>"
                        class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                </div>
                <div>
                    <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">دلیل اصلاح (اختیاری)</label>
                    <input type="text" name="reason" placeholder="مثلاً: اصلاح اشتباه ثبتی"
                        class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                </div>
                <button type="submit" class="w-full bg-amber-500 text-white rounded-xl py-2.5 text-sm font-medium">اصلاح مبلغ پرداختی</button>
            </form>
            <?php endif; ?>

            <?php if ($editLog): ?>
            <h2 class="text-xs font-medium text-zinc-500 dark:text-zinc-400 mb-3 mt-8">تاریخچه‌ی ویرایش‌های این شهریه</h2>
            <div class="space-y-2">
                <?php foreach ($editLog as $log): ?>
                <div class="bg-zinc-50 dark:bg-zinc-800 rounded-xl px-4 py-3 text-xs">
                    <div class="flex items-center justify-between mb-1">
                        <span class="font-medium text-zinc-700 dark:text-zinc-300"><?= e($fieldLabels[$log['field_name']] ?? $log['field_name']) ?></span>
                        <span class="text-[10px] text-zinc-400"><?= gregorianToJalali($log['edited_at'], true) ?></span>
                    </div>
                    <p class="text-zinc-500 dark:text-zinc-400">
                        از «<?= e($log['old_value'] ?? '—') ?>» به «<?= e($log['new_value'] ?? '—') ?>»
                        <?php if ($log['editor_name']): ?> · توسط <?= e($log['editor_name']) ?><?php endif; ?>
                    </p>
                    <?php if ($log['reason']): ?><p class="text-zinc-400 mt-1">دلیل: <?= e($log['reason']) ?></p><?php endif; ?>
                </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </div>
    </div>
    <?= theme_toggle_script() ?>
    <script src="../assets/js/date-picker.js?v=1.5"></script>
</body>
</html>
