<?php
require_once __DIR__ . '/../config.php';
require_role(['parent']);
require_once __DIR__ . '/../includes/ZarinpalGateway.php';
require_once __DIR__ . '/../includes/Accounting.php';
$acc = new Accounting($pdo);

$settings = get_settings();
$appName  = $settings['app_name'] ?? 'آموزشگاه زبان';

$authority = $_GET['Authority'] ?? '';
$status    = $_GET['Status'] ?? '';

$resultTitle   = '';
$resultMessage = '';
$resultOk      = false;

if (!$authority) {
    $resultTitle   = 'خطا';
    $resultMessage = 'اطلاعات بازگشتی از درگاه پرداخت ناقص است.';
} else {
    // پیدا کردن تراکنش مربوط به این authority
    // توجه: از LEFT JOIN استفاده می‌شود (نه JOIN) چون ممکن است دانش‌آموزی
    // هیچ قسط شهریه‌ی بدهکاری نداشته باشد و فقط هزینه‌های جانبی (مثل
    // شهریه‌ی کتاب) مانده‌حساب او را تشکیل داده باشند؛ در آن صورت
    // installment_id می‌تواند NULL باشد و تسویه فقط از طریق
    // covered_charge_ids انجام می‌شود.
    $stmt = $pdo->prepare("
        SELECT tp.*, ti.id AS installment_id, t.student_id AS installment_student_id
        FROM tuition_payments tp
        LEFT JOIN tuition_installments ti ON ti.id = tp.installment_id
        LEFT JOIN tuitions t ON t.id = ti.tuition_id
        WHERE tp.authority = ?
        LIMIT 1
    ");
    $stmt->execute([$authority]);
    $payment = $stmt->fetch();

    if (!$payment) {
        $resultTitle   = 'خطا';
        $resultMessage = 'تراکنش مورد نظر یافت نشد.';
    } elseif ($payment['status'] === 'success') {
        // قبلا verify شده — از دوبار verify کردن جلوگیری می‌کنیم
        $resultTitle   = 'پرداخت موفق';
        $resultMessage = 'این مبلغ قبلاً با موفقیت پرداخت شده است.';
        $resultOk      = true;
    } elseif ($status !== 'OK') {
        $pdo->prepare("UPDATE tuition_payments SET status='canceled' WHERE id=?")->execute([$payment['id']]);
        $resultTitle   = 'پرداخت لغو شد';
        $resultMessage = 'پرداخت توسط شما لغو شد یا ناموفق بود.';
    } else {
        $gateway = new ZarinpalGateway($settings['zarinpal_merchant_id'], (bool)$settings['zarinpal_sandbox']);
        $verify  = $gateway->verifyPayment((int)$payment['amount'], $authority);

        if ($verify['success']) {
            try {
                $pdo->prepare("UPDATE tuition_payments SET status='success', ref_id=?, gateway_response=? WHERE id=?")
                    ->execute([$verify['ref_id'], json_encode($verify['raw'] ?? [], JSON_UNESCAPED_UNICODE), $payment['id']]);

                // شناسه‌ی دانش‌آموز: یا از طریق قسط لنگرشده، یا از طریق
                // اولین هزینه‌ی جانبی پوشش‌داده‌شده (اگر اصلاً قسط شهریه‌ای در کار نبود)
                $studentId = (int)($payment['installment_student_id'] ?? 0);
                $installmentIds = json_decode($payment['covered_installment_ids'] ?? '[]', true) ?: [];
                $chargeIds      = json_decode($payment['covered_charge_ids'] ?? '[]', true) ?: [];

                if (!$studentId && $chargeIds) {
                    $stStmt = $pdo->prepare("SELECT student_id FROM student_charges WHERE id=? LIMIT 1");
                    $stStmt->execute([$chargeIds[0]]);
                    $studentId = (int)$stStmt->fetchColumn();
                }

                if (!$studentId) {
                    throw new RuntimeException('دانش‌آموز مرتبط با این تراکنش یافت نشد.');
                }

                $amountToman = (int)round(((int)$payment['amount']) / 10);
                $acc->settleFullBalancePayment(
                    $studentId,
                    $installmentIds,
                    $chargeIds,
                    null,
                    'کد پیگیری زرین‌پال: ' . $verify['ref_id'],
                    date('Y-m-d H:i:s'),
                    $amountToman
                );

                $resultTitle   = 'پرداخت موفق';
                $resultMessage = 'کد پیگیری: ' . $verify['ref_id'];
                $resultOk      = true;
            } catch (Throwable $e) {
                $resultTitle   = 'خطا';
                $resultMessage = 'پرداخت تایید شد اما در ثبت آن خطایی رخ داد. لطفاً با پشتیبانی تماس بگیرید.';
            }
        } else {
            $pdo->prepare("UPDATE tuition_payments SET status='failed', gateway_response=? WHERE id=?")
                ->execute([json_encode($verify['raw'] ?? [], JSON_UNESCAPED_UNICODE), $payment['id']]);
            $resultTitle   = 'پرداخت ناموفق';
            $resultMessage = $verify['error'] ?? 'تراکنش تایید نشد.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" class="<?= html_theme_class() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e($resultTitle) ?> | <?= e($appName) ?></title>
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
<body class="bg-zinc-100 dark:bg-zinc-950 min-h-screen flex items-center justify-center px-4">
    <div class="w-full max-w-sm bg-white dark:bg-zinc-900 rounded-2xl shadow-lg dark:shadow-none border border-zinc-200 dark:border-zinc-800 p-6 text-center">
        <div class="w-16 h-16 mx-auto rounded-full flex items-center justify-center mb-4 <?= $resultOk ? 'bg-green-50 dark:bg-green-900/20' : 'bg-red-50 dark:bg-red-900/20' ?>">
            <?php if ($resultOk): ?>
            <svg class="w-8 h-8 text-green-500" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>
            <?php else: ?>
            <svg class="w-8 h-8 text-red-500" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
            <?php endif; ?>
        </div>
        <h1 class="text-zinc-900 dark:text-white text-base font-medium mb-2"><?= e($resultTitle) ?></h1>
        <p class="text-zinc-500 dark:text-zinc-400 text-xs mb-6" dir="<?= $resultOk ? 'ltr' : 'rtl' ?>"><?= e($resultMessage) ?></p>
        <a href="statement.php" class="block w-full bg-zinc-900 dark:bg-white text-white dark:text-zinc-900 rounded-xl py-2.5 text-sm font-medium">
            بازگشت به صفحه شهریه
        </a>
    </div>
    <?= theme_toggle_script() ?>
</body>
</html>
