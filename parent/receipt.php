<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/Accounting.php';
require_once __DIR__ . '/../includes/student_avatar.php';

$user = current_user();
$isStaffView = isset($_GET['admin_view_student']) && $user && in_array($user['role'], ['admin', 'secretary'], true);

if ($isStaffView) {
    require_role(['admin', 'secretary']);
} else {
    require_role(['parent']);
}

$paymentId = (int)($_GET['payment_id'] ?? 0);
$acc = new Accounting($pdo);

// =====================================================
// تایید مالکیت/دسترسی روی همین ردیف پرداخت (anchor). طبق الزام کسب‌وکار:
// برای هر «پرداخت» فقط یک رسید صادر می‌شود — حتی اگر پشت‌صحنه (مثلاً
// «پرداخت روی کل بدهی» یا «پرداخت آنلاین کل مانده‌حساب») روی چند ردیف
// بدهی هم‌زمان اعمال شده باشد. بعد از تایید دسترسی، جزئیات کامل همه‌ی
// ردیف‌های هم‌گروه با این پرداخت را یک‌جا می‌گیریم و یک رسید واحد می‌سازیم.
// =====================================================
if ($isStaffView) {
    $stmt = $pdo->prepare("SELECT id, student_id FROM payments WHERE id = ?");
    $stmt->execute([$paymentId]);
} else {
    // تایید مالکیت: این رسید باید متعلق به فرزند همین والد باشد
    $stmt = $pdo->prepare("
        SELECT p.id, p.student_id
        FROM payments p
        JOIN student_parent sp ON sp.student_id = p.student_id
        WHERE p.id = ? AND sp.parent_user_id = ?
    ");
    $stmt->execute([$paymentId, $user['id']]);
}
$anchor = $stmt->fetch();

if (!$anchor) {
    http_response_code(404);
    die('رسید یافت نشد.');
}

$batch = $acc->getPaymentBatchDetails((int)$anchor['id']);
if (!$batch) {
    http_response_code(404);
    die('رسید یافت نشد.');
}

$methodLabels = [
    'online_gateway' => 'پرداخت آنلاین', 'pos' => 'کارت‌خوان (POS)', 'cash' => 'نقدی',
    'manager_bank_card' => 'کارت بانکی مدیر', 'manual_adjustment' => 'اصلاح دستی مدیریت',
];

// =====================================================
// مانده‌ی کل شهریه (باقیمانده‌ی کل حساب دانش‌آموز، نه فقط همین پرداخت) —
// طبق الزام کسب‌وکار: «در پنل والد، رسید باید باقیمانده‌ی شهریه را هم
// نشان دهد».
// =====================================================
$totalRemainingBalance = $acc->getStudentBalance($batch['student_id']);
$avatarStmt = $pdo->prepare("SELECT avatar FROM students WHERE id=?");
$avatarStmt->execute([(int)$batch['student_id']]);
$studentAvatar = $avatarStmt->fetchColumn() ?: null;

$settings = get_settings();
$appName  = $settings['app_name'] ?? 'آموزشگاه زبان';

// برای سازگاری با کلاس/ترم تک‌آیتمی قدیم: اگر این پرداخت فقط یک ردیف
// داشت، کلاس/ترم همان ردیف را هم زیر عنوان نشان می‌دهیم.
$singleItem = count($batch['items']) === 1 ? $batch['items'][0] : null;
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>رسید پرداخت | <?= e($appName) ?></title>
    <link href="../assets/css/style.css" rel="stylesheet">
    <script src="../assets/js/tailwind.js"></script>
    <style>
        @media print { .no-print { display: none !important; } }
    </style>
</head>
<body class="bg-zinc-100">
    <div class="max-w-sm mx-auto min-h-screen bg-white p-6">
        <div class="text-center mb-6 pb-6 border-b-2 border-dashed border-zinc-300">
            <h1 class="text-lg font-bold text-zinc-900"><?= e($appName) ?></h1>
            <p class="text-xs text-zinc-500 mt-1">رسید رسمی پرداخت</p>
        </div>

        <div class="space-y-3 text-sm mb-6">
            <div class="flex justify-between"><span class="text-zinc-500">شماره رسید</span><span class="font-medium" dir="ltr"><?= e($batch['receipt_no']) ?></span></div>
            <div class="flex justify-between"><span class="text-zinc-500">دانش‌آموز</span><span class="font-medium"><?= student_identity_html($studentAvatar, $batch['student_name'], 'sm') ?></span></div>
            <?php if ($singleItem && $singleItem['class_name']): ?>
            <div class="flex justify-between"><span class="text-zinc-500">کلاس</span><span class="font-medium"><?= e($singleItem['class_name']) ?></span></div>
            <?php endif; ?>
            <?php if ($singleItem && $singleItem['term_title']): ?>
            <div class="flex justify-between"><span class="text-zinc-500">ترم / سمستر</span><span class="font-medium"><?= e($singleItem['term_title']) ?></span></div>
            <?php endif; ?>
            <div class="flex justify-between"><span class="text-zinc-500">روش پرداخت</span><span class="font-medium"><?= e($methodLabels[$batch['method']] ?? $batch['method']) ?></span></div>
            <div class="flex justify-between"><span class="text-zinc-500">تاریخ و ساعت</span><span class="font-medium" dir="ltr"><?= gregorianToJalali(date('Y-m-d', strtotime($batch['paid_at'])), true) ?> - <?= date('H:i', strtotime($batch['paid_at'])) ?></span></div>
            <?php if ($batch['operator_name']): ?>
            <div class="flex justify-between"><span class="text-zinc-500">ثبت‌شده توسط</span><span class="font-medium"><?= e($batch['operator_name']) ?></span></div>
            <?php endif; ?>
            <?php if ($batch['notes']): ?>
            <div class="flex justify-between"><span class="text-zinc-500">یادداشت</span><span class="font-medium"><?= e($batch['notes']) ?></span></div>
            <?php endif; ?>
        </div>

        <?php if (!$singleItem): ?>
        <!-- این پرداخت یک‌جا روی چند ردیف بدهی اعمال شده؛ طبق الزام کسب‌وکار
             فقط یک رسید صادر می‌شود، اما ریز آیتم‌های پوشش‌داده‌شده اینجا
             فهرست می‌شوند تا شفافیت کامل حفظ شود. -->
        <div class="mb-6">
            <p class="text-xs text-zinc-500 mb-2">بابت</p>
            <div class="space-y-2">
                <?php foreach ($batch['items'] as $item): ?>
                <div class="flex justify-between items-center bg-zinc-50 rounded-xl px-3 py-2 text-xs">
                    <div>
                        <p class="font-medium text-zinc-800"><?= e($item['title']) ?></p>
                        <?php if ($item['class_name']): ?><p class="text-[10px] text-zinc-400"><?= e($item['class_name']) ?></p><?php endif; ?>
                    </div>
                    <span class="font-medium text-zinc-700" dir="ltr"><?= number_format($item['amount']) ?> ت</span>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php else: ?>
        <div class="flex justify-between text-sm mb-6"><span class="text-zinc-500">بابت</span><span class="font-medium"><?= e($singleItem['title']) ?></span></div>
        <?php endif; ?>

        <div class="bg-zinc-900 rounded-2xl p-4 text-center mb-4">
            <p class="text-zinc-400 text-[11px] mb-1">مبلغ پرداختی<?= !$singleItem ? ' (مجموع)' : '' ?></p>
            <p class="text-white text-2xl font-bold" dir="ltr"><?= number_format($batch['total_amount']) ?> تومان</p>
        </div>

        <!-- باقیمانده‌ی کل شهریه (مجموع همه‌ی بدهی‌های باز دانش‌آموز، نه فقط
             همین پرداخت) — طبق الزام کسب‌وکار همیشه در رسید نمایش داده می‌شود -->
        <div class="flex justify-between items-center rounded-2xl px-4 py-3 mb-6 <?= $totalRemainingBalance > 0 ? 'bg-red-50' : 'bg-green-50' ?>">
            <span class="text-xs <?= $totalRemainingBalance > 0 ? 'text-red-600' : 'text-green-600' ?>">باقیمانده‌ی کل شهریه (کل حساب)</span>
            <span class="font-bold <?= $totalRemainingBalance > 0 ? 'text-red-600' : 'text-green-600' ?>" dir="ltr"><?= number_format($totalRemainingBalance) ?> ت</span>
        </div>

        <p class="text-center text-[10px] text-zinc-400 mb-6">این رسید به‌صورت خودکار توسط سامانه صادر شده است.</p>

        <button onclick="window.print()" class="no-print w-full bg-zinc-900 text-white rounded-xl py-3 text-sm font-medium">
            چاپ / ذخیره PDF
        </button>
    </div>
</body>
</html>
