<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/Accounting.php';
require_once __DIR__ . '/../includes/student_avatar.php';

$user = current_user();
$acc  = new Accounting($pdo);

// این صفحه به دو حالت کار می‌کند:
// ۱) والد: صورتحساب فرزندان خودش را می‌بیند (کنترل مالکیت via student_parent)
//    و می‌تواند شهریه‌ی پرداخت‌نشده را آنلاین پرداخت کند.
// ۲) مدیر/منشی: از طریق لینک «مشاهده صورتحساب کامل» در بدهکاران انصرافی/جستجوی
//    حسابداری، صورتحساب هر دانش‌آموزی را می‌تواند مشاهده کند (فقط خواندنی).
$isStaffView = isset($_GET['admin_view_student']) && $user && in_array($user['role'], ['admin', 'secretary'], true);

$payError = '';

if ($isStaffView) {
    require_role(['admin', 'secretary']);
    $selectedChildId = (int)$_GET['admin_view_student'];
    $stmt = $pdo->prepare("SELECT * FROM students WHERE id=?");
    $stmt->execute([$selectedChildId]);
    $selectedChild = $stmt->fetch();
    if (!$selectedChild) { redirect('admin/accounting_search.php'); }
    $childrenList = [$selectedChild];
} else {
    require_role(['parent']);
    $stmt = $pdo->prepare("
        SELECT s.* FROM student_parent sp JOIN students s ON s.id = sp.student_id
        WHERE sp.parent_user_id = ? ORDER BY s.full_name
    ");
    $stmt->execute([$user['id']]);
    $childrenList = $stmt->fetchAll();

    if (!$childrenList) {
        $selectedChild = null;
    } else {
        $selectedChildId = (int)($_GET['child_id'] ?? $childrenList[0]['id']);
        $selectedChild = null;
        foreach ($childrenList as $c) {
            if ((int)$c['id'] === $selectedChildId) { $selectedChild = $c; break; }
        }
        if (!$selectedChild) { $selectedChild = $childrenList[0]; $selectedChildId = (int)$selectedChild['id']; }
    }

    // =====================================================
    // =====================================================
    // شروع پرداخت آنلاین «کل مانده‌حساب» — طبق تصمیم کسب‌وکار، پرداخت
    // آنلاین دیگر فقط برای کل مانده‌حساب مجاز است، نه یک ردیف یا مبلغ
    // دلخواه. برای پرداخت جزئی/قسطی، والدین باید از روش‌های حضوری
    // (نقد، کارت‌خوان، کارت بانکی مدیر) استفاده کنند.
    // =====================================================
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'pay_full_balance') {
        require_once __DIR__ . '/../includes/ZarinpalGateway.php';
        $payStudentId = (int)($_POST['student_id'] ?? 0);

        // تایید مالکیت: آیا این دانش‌آموز واقعاً فرزند همین والد است؟
        $ownStmt = $pdo->prepare("SELECT s.id FROM student_parent sp JOIN students s ON s.id = sp.student_id WHERE s.id=? AND sp.parent_user_id=?");
        $ownStmt->execute([$payStudentId, $user['id']]);
        $ownedStudentId = $ownStmt->fetchColumn();

        $settingsForPay = get_settings();
        $outstanding = $ownedStudentId ? $acc->getOutstandingRowRefs($payStudentId) : null;

        if (!$ownedStudentId) {
            $payError = 'دانش‌آموز مورد نظر یافت نشد.';
        } elseif (!$outstanding || $outstanding['total'] <= 0) {
            $payError = 'در حال حاضر مانده‌حساب بدهکاری برای پرداخت وجود ندارد.';
        } elseif (empty($settingsForPay['zarinpal_merchant_id'])) {
            $payError = 'درگاه پرداخت هنوز توسط مدیریت فعال نشده است. لطفاً با آموزشگاه تماس بگیرید.';
        } else {
            $amountRial = $outstanding['total'] * 10; // تبدیل تومان به ریال
            $gateway = new ZarinpalGateway($settingsForPay['zarinpal_merchant_id'], (bool)$settingsForPay['zarinpal_sandbox']);

            $callbackUrl = 'https://' . $_SERVER['HTTP_HOST'] . BASE_URL . '/parent/tuition_callback.php';
            $payResult = $gateway->requestPayment(
                $amountRial,
                'پرداخت کامل مانده‌حساب — ' . ($settingsForPay['app_name'] ?? 'آموزشگاه زبان'),
                $callbackUrl,
                $user['phone'] ?? ''
            );

            if ($payResult['success']) {
                // این تراکنش را به اولین قسط شهریه‌ی بدهکار «لنگر» می‌کنیم
                // (برای سازگاری با ساختار قبلی جدول tuition_payments که
                // installment_id دارد)؛ اگر هیچ قسط شهریه‌ی بدهکاری وجود
                // نداشت (مثلاً فقط هزینه‌ی کتاب/امتحان جبرانی باقی مانده)،
                // NULL می‌ماند و callback فقط از covered_charge_ids استفاده می‌کند.
                $anchorInstallmentId = $outstanding['installment_ids'][0] ?? null;

                $insTx = $pdo->prepare("
                    INSERT INTO tuition_payments (installment_id, parent_user_id, amount, authority, status, covered_installment_ids, covered_charge_ids)
                    VALUES (?, ?, ?, ?, 'initiated', ?, ?)
                ");
                $insTx->execute([
                    $anchorInstallmentId, $user['id'], $amountRial, $payResult['authority'],
                    json_encode($outstanding['installment_ids']), json_encode($outstanding['charge_ids']),
                ]);

                header('Location: ' . $payResult['pay_url']);
                exit;
            } else {
                $payError = $payResult['error'] ?? 'خطا در اتصال به درگاه پرداخت.';
            }
        }
    }
}

$settings = get_settings();
$appName  = $settings['app_name'] ?? 'آموزشگاه زبان';

$statement = $selectedChild ? $acc->getStudentStatement((int)$selectedChild['id']) : null;
// کارت‌های مالی یکپارچه (یک کارت به‌ازای هر رکورد شهریه، شامل هزینه‌های
// جانبی همان شهریه) — برای نمایش در پنل دانش‌آموز/والد. $statement همچنان
// نگه داشته می‌شود چون پایه‌ی جریان «پرداخت آنلاین کل مانده‌حساب» است.
$tuitionCards = $selectedChild ? $acc->getStudentTuitionCards((int)$selectedChild['id']) : null;
// مانده‌ی اعتباری (بستانکاری) — اگر پرداختی قبلی بیش از بدهی بوده باشد
$creditBalance = $selectedChild ? $acc->getStudentCreditBalance((int)$selectedChild['id']) : 0;

// تاریخچه‌ی پرداخت‌ها (برای دانلود رسید) — ردیف‌های «اصلاح دستی مدیر»
// (method='manual_adjustment') از این لیست حذف می‌شوند چون رسید واقعی
// پرداخت نیستند؛ والد به‌جای آن، پیام اطلاع‌رسانی اصلاح را در «پیام‌ها»
// دریافت می‌کند (نگاه کنید به Accounting::notifyParentMessage).
// همچنین: طبق الزام کسب‌وکار، هر «پرداخت» فقط باید یک رسید داشته باشد —
// حتی اگر پشت‌صحنه روی چند ردیف بدهی (چند قسط/هزینه) اعمال شده باشد.
// پس اینجا از نسخه‌ی گروه‌بندی‌شده استفاده می‌کنیم (نگاه کنید به
// Accounting::getStudentPaymentHistoryGrouped).
$paymentHistory = $selectedChild ? $acc->getStudentPaymentHistoryGrouped((int)$selectedChild['id'], true) : [];

$methodLabels = [
    'online_gateway' => 'پرداخت آنلاین', 'pos' => 'کارت‌خوان (POS)', 'cash' => 'نقدی',
    'manager_bank_card' => 'کارت بانکی مدیر', 'manual_adjustment' => 'اصلاح دستی مدیریت',
];
$statusLabels = ['unpaid' => 'پرداخت‌نشده', 'partial' => 'پرداخت جزئی', 'paid' => 'پرداخت‌شده', 'pending' => 'در انتظار', 'overdue' => 'معوق'];
$statusColors = ['unpaid' => 'text-red-500', 'partial' => 'text-amber-500', 'paid' => 'text-green-500', 'pending' => 'text-zinc-400', 'overdue' => 'text-red-500'];
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" class="<?= html_theme_class() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>شهریه | <?= e($appName) ?></title>
    <link rel="manifest" href="<?= BASE_URL ?>/manifest.php">
    <meta name="theme-color" content="#18181b">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <link rel="apple-touch-icon" href="<?= BASE_URL ?>/assets/images/icon-192.png">
    <link href="../assets/css/style.css" rel="stylesheet">
    <script src="../assets/js/tailwind.js"></script>
    <script>tailwind.config = { darkMode: 'class' };</script>
</head>
<body class="bg-zinc-100 dark:bg-zinc-950">
    <div class="max-w-md mx-auto min-h-screen bg-white dark:bg-zinc-900 pb-10">

        <header class="bg-zinc-900 dark:bg-zinc-950 px-5 pt-12 pb-5 flex items-center gap-3 sticky top-0 z-10">
            <a href="<?= $isStaffView ? '../admin/accounting_search.php' : 'dashboard.php' ?>" class="text-zinc-400">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
            </a>
            <h1 class="text-white text-base font-medium flex-1"><?= $isStaffView ? 'صورتحساب مالی (نمای کارمند)' : 'شهریه' ?></h1>
        </header>

        <?= get_parent_high_debt_banner_html($pdo, $user) ?>

        <?php if ($payError): ?>
        <div class="mx-5 mt-4 bg-red-50 dark:bg-red-900/20 text-red-600 dark:text-red-400 text-xs rounded-xl px-4 py-3"><?= e($payError) ?></div>
        <?php endif; ?>

        <?php if (!$childrenList): ?>
        <div class="mx-5 mt-5 bg-zinc-50 dark:bg-zinc-800 rounded-xl px-4 py-6 text-center text-xs text-zinc-400">
            هیچ دانش‌آموزی به این حساب متصل نیست.
        </div>
        <?php else: ?>

        <?php if (!$isStaffView && count($childrenList) > 1): ?>
        <div class="px-5 pt-4">
            <div class="flex gap-2 overflow-x-auto pb-1">
                <?php foreach ($childrenList as $c): ?>
                <a href="?child_id=<?= (int)$c['id'] ?>"
                    class="shrink-0 px-3.5 py-1.5 rounded-full text-xs <?= (int)$c['id'] === (int)$selectedChild['id'] ? 'bg-zinc-900 dark:bg-white text-white dark:text-zinc-900' : 'bg-zinc-100 dark:bg-zinc-800 text-zinc-600 dark:text-zinc-300' ?>">
                    <?= student_identity_html($c['avatar'] ?? null, $c['full_name'], 'sm') ?>
                </a>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>

        <div class="px-5 pt-4">
            <p class="text-sm font-medium text-zinc-900 dark:text-white mb-3"><?= student_identity_html($selectedChild['avatar'] ?? null, $selectedChild['full_name'], 'sm') ?></p>

            <?php if ($creditBalance > 0): ?>
            <div class="bg-blue-50 dark:bg-blue-900/20 text-blue-600 dark:text-blue-400 text-xs rounded-xl px-4 py-3 mb-4 flex items-center justify-between">
                <span>مانده‌ی اعتباری شما</span>
                <span class="font-bold" dir="ltr"><?= number_format($creditBalance) ?> ت</span>
            </div>
            <?php endif; ?>

            <!-- جعبه‌ی «پرداخت شهریه» — طبق درخواست، این جعبه بالای صفحه
                 قرار گرفته (نه پایین) تا والد بلافاصله آن را ببیند. -->
            <div class="bg-zinc-900 dark:bg-zinc-800 rounded-2xl p-4 mb-5">
                <div class="flex items-center justify-between">
                    <span class="text-zinc-200 font-medium text-xs">مانده نهایی حساب</span>
                    <span class="font-bold text-lg <?= $tuitionCards['total_balance'] > 0 ? 'text-red-400' : 'text-green-400' ?>" dir="ltr">
                        <?= number_format($tuitionCards['total_balance']) ?> ت
                    </span>
                </div>

                <?php if (!$isStaffView && $tuitionCards['total_balance'] > 0): ?>
                <form method="POST" class="mt-4">
                    <input type="hidden" name="action" value="pay_full_balance">
                    <input type="hidden" name="student_id" value="<?= (int)$selectedChild['id'] ?>">
                    <button type="submit" class="w-full bg-white text-zinc-900 rounded-xl py-2.5 text-sm font-medium">
                        پرداخت آنلاین کل مانده‌حساب
                    </button>
                </form>
                <p class="text-[10px] text-zinc-400 mt-2 text-center leading-5">
                    پرداخت آنلاین فقط برای تسویه‌ی کامل مانده‌حساب امکان‌پذیر است.
                    برای پرداخت جزئی یا قسطی، لطفاً به یکی از روش‌های زیر به
                    آموزشگاه مراجعه یا واریز کنید: کارت‌خوان (POS) در محل
                    آموزشگاه، پرداخت نقدی، یا واریز کارت‌به‌کارت به حساب مدیر.
                </p>
                <?php endif; ?>
            </div>

            <?php if ($tuitionCards['cards'] || $tuitionCards['other_charges']['items']): ?>
            <h2 class="text-xs font-medium text-zinc-500 dark:text-zinc-400 mb-3">صورتحساب‌ها</h2>
            <?php else: ?>
            <div class="bg-zinc-50 dark:bg-zinc-800 rounded-xl px-4 py-6 text-center text-xs text-zinc-400 mb-6">هیچ هزینه‌ای ثبت نشده است.</div>
            <?php endif; ?>

            <!-- یک کارت مالی یکپارچه به‌ازای هر رکورد شهریه: شهریه‌ی پایه +
                 هزینه‌های جانبی همان شهریه (کتاب/امتحان جبرانی/...) + جمع کل +
                 پرداختی + مانده، همه در یک کارت واحد -->
            <div class="space-y-3 mb-5">
                <?php foreach ($tuitionCards['cards'] as $card): ?>
                <div class="bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-2xl p-4">
                    <div class="flex items-center justify-between mb-1">
                        <p class="text-sm font-medium text-zinc-900 dark:text-white"><?= e($card['title']) ?></p>
                        <span class="text-[10px] font-medium px-2 py-0.5 rounded-full <?= $card['payment_status'] === 'paid' ? 'bg-green-50 dark:bg-green-900/20 text-green-600 dark:text-green-400' : ($card['payment_status'] === 'partial' ? 'bg-amber-50 dark:bg-amber-900/20 text-amber-600 dark:text-amber-400' : 'bg-red-50 dark:bg-red-900/20 text-red-600 dark:text-red-400') ?>">
                            <?= $card['payment_status'] === 'paid' ? 'تسویه‌شده' : ($card['payment_status'] === 'partial' ? 'پرداخت جزئی' : 'پرداخت‌نشده') ?>
                        </span>
                    </div>
                    <p class="text-[10px] text-zinc-400 mb-3">
                        کلاس: <?= e($card['class_name']) ?>
                        · تاریخ ثبت: <?= $card['created_at'] ? gregorianToJalali($card['created_at']) : '—' ?>
                    </p>

                    <div class="space-y-1.5 text-xs">
                        <div class="flex items-center justify-between text-zinc-600 dark:text-zinc-300">
                            <span>شهریه‌ی پایه</span>
                            <span dir="ltr"><?= number_format($card['base_tuition']['net']) ?> ت</span>
                        </div>
                        <?php foreach ($card['fees'] as $fee): ?>
                        <div class="flex items-center justify-between text-zinc-600 dark:text-zinc-300">
                            <span><?= e($fee['title']) ?></span>
                            <span dir="ltr"><?= number_format($fee['net']) ?> ت</span>
                        </div>
                        <?php endforeach; ?>
                        <div class="border-t border-zinc-100 dark:border-zinc-700 pt-1.5 flex items-center justify-between font-medium text-zinc-900 dark:text-white">
                            <span>جمع کل</span>
                            <span dir="ltr"><?= number_format($card['total_net']) ?> ت</span>
                        </div>
                        <div class="flex items-center justify-between text-green-600 dark:text-green-400">
                            <span>پرداخت‌شده</span>
                            <span dir="ltr"><?= number_format($card['total_paid']) ?> ت</span>
                        </div>
                        <div class="flex items-center justify-between">
                            <span class="font-medium text-zinc-900 dark:text-white">مانده</span>
                            <span class="font-bold <?= $card['total_remaining'] > 0 ? 'text-red-500' : 'text-green-600 dark:text-green-400' ?>" dir="ltr">
                                <?= number_format($card['total_remaining']) ?> ت
                            </span>
                        </div>
                    </div>
                </div>
                <?php endforeach; ?>

                <?php if ($tuitionCards['other_charges']['items']): ?>
                <!-- هزینه‌های مستقل (متصل به هیچ شهریه‌ای نیستند) — مثلاً
                     هزینه‌های ثبت‌شده پیش از این قابلیت یا هزینه‌های مستقل -->
                <div class="bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-2xl p-4">
                    <p class="text-sm font-medium text-zinc-900 dark:text-white mb-3">سایر هزینه‌ها</p>
                    <div class="space-y-1.5 text-xs">
                        <?php foreach ($tuitionCards['other_charges']['items'] as $fee): ?>
                        <div class="flex items-center justify-between text-zinc-600 dark:text-zinc-300">
                            <span><?= e($fee['title']) ?></span>
                            <span dir="ltr"><?= number_format($fee['net']) ?> ت</span>
                        </div>
                        <?php endforeach; ?>
                        <div class="border-t border-zinc-100 dark:border-zinc-700 pt-1.5 flex items-center justify-between font-medium text-zinc-900 dark:text-white">
                            <span>جمع کل</span>
                            <span dir="ltr"><?= number_format($tuitionCards['other_charges']['net']) ?> ت</span>
                        </div>
                        <div class="flex items-center justify-between text-green-600 dark:text-green-400">
                            <span>پرداخت‌شده</span>
                            <span dir="ltr"><?= number_format($tuitionCards['other_charges']['paid']) ?> ت</span>
                        </div>
                        <div class="flex items-center justify-between">
                            <span class="font-medium text-zinc-900 dark:text-white">مانده</span>
                            <span class="font-bold <?= $tuitionCards['other_charges']['remaining'] > 0 ? 'text-red-500' : 'text-green-600 dark:text-green-400' ?>" dir="ltr">
                                <?= number_format($tuitionCards['other_charges']['remaining']) ?> ت
                            </span>
                        </div>
                    </div>
                </div>
                <?php endif; ?>
            </div>

            <h2 class="text-xs font-medium text-zinc-500 dark:text-zinc-400 mb-3">تاریخچه پرداخت‌ها</h2>
            <?php if (!$paymentHistory): ?>
            <div class="bg-zinc-50 dark:bg-zinc-800 rounded-xl px-4 py-6 text-center text-xs text-zinc-400">پرداختی ثبت نشده است.</div>
            <?php endif; ?>
            <div class="space-y-2">
                <?php foreach ($paymentHistory as $p): ?>
                <div class="bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl p-3.5 flex items-center justify-between">
                    <div>
                        <p class="text-xs text-zinc-900 dark:text-white">
                            <?= e($methodLabels[$p['method']] ?? $p['method']) ?>
                            <?php if ((int)($p['item_count'] ?? 1) > 1): ?>
                            <span class="text-[10px] text-blue-500 font-normal">(<?= (int)$p['item_count'] ?> ردیف)</span>
                            <?php endif; ?>
                        </p>
                        <p class="text-[10px] text-zinc-400"><?= gregorianToJalali(date('Y-m-d', strtotime($p['paid_at'])), true) ?></p>
                    </div>
                    <div class="flex items-center gap-3">
                        <p class="text-xs font-bold text-green-600 dark:text-green-400" dir="ltr"><?= number_format((int)$p['amount']) ?> ت</p>
                        <a href="receipt.php?payment_id=<?= (int)$p['id'] ?><?= $isStaffView ? '&admin_view_student=' . (int)$selectedChild['id'] : '' ?>" class="text-blue-500 text-[11px] underline">رسید</a>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>
    </div>
    <?= theme_toggle_script() ?>
</body>
</html>
