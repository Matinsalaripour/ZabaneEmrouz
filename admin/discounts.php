<?php
require_once __DIR__ . '/../config.php';
require_role(['admin']); // فقط مدیر — طبق الزام کسب‌وکار، تخفیف فقط توسط مدیر
require_once __DIR__ . '/../includes/Accounting.php';
require_once __DIR__ . '/../includes/student_avatar.php';

$settings = get_settings();
$appName  = $settings['app_name'] ?? 'آموزشگاه زبان';
$user     = current_user();
$acc      = new Accounting($pdo);
$flash = ''; $errors = [];

// =====================================================
// اعمال تخفیف جدید
// =====================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'apply_discount') {
    $targetType   = $_POST['target_type'] ?? '';
    $targetId     = (int)($_POST['target_id'] ?? 0);
    $discountType = $_POST['discount_type'] ?? '';
    $value        = (float)($_POST['value'] ?? 0);
    $reason       = trim($_POST['reason'] ?? '');

    if (!in_array($targetType, ['installment', 'charge'], true)) $errors[] = 'نوع هدف نامعتبر است.';
    if ($targetId <= 0) $errors[] = 'مورد هدف را انتخاب کنید.';
    if (!in_array($discountType, ['percent', 'fixed'], true)) $errors[] = 'نوع تخفیف نامعتبر است.';
    if ($value <= 0) $errors[] = 'مقدار تخفیف باید بزرگ‌تر از صفر باشد.';
    if ($discountType === 'percent' && $value > 100) $errors[] = 'درصد تخفیف نمی‌تواند بیش از ۱۰۰ باشد.';
    if ($reason === '') $errors[] = 'دلیل تخفیف الزامی است.';

    if (!$errors) {
        try {
            $acc->applyDiscount($targetType, $targetId, $discountType, $value, $reason, $user['id']);
            $flash = 'تخفیف با موفقیت اعمال شد.';
        } catch (Throwable $e) {
            $errors[] = 'خطا در اعمال تخفیف: ' . $e->getMessage();
        }
    }
}

// =====================================================
// حذف تخفیف (مبلغ به بدهی برمی‌گردد)
// =====================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'remove_discount') {
    $discountId = (int)($_POST['discount_id'] ?? 0);
    try {
        $acc->removeDiscount($discountId, $user['id']);
        $flash = 'تخفیف حذف شد و مبلغ آن به بدهی بازگشت.';
    } catch (Throwable $e) {
        $errors[] = 'خطا: ' . $e->getMessage();
    }
}

// جستجوی قسط/هزینه برای اعمال تخفیف (یک‌بار مصرف، روی یک ردیف مشخص)
$q = trim($_GET['q'] ?? '');
$installmentResults = []; $chargeResults = [];
if ($q !== '') {
    $stmt = $pdo->prepare("
        SELECT ti.id, ti.amount, ti.discount_amount, t.title AS tuition_title, s.full_name AS student_name, s.avatar AS student_avatar, c.name AS class_name
        FROM tuition_installments ti
        JOIN tuitions t ON t.id = ti.tuition_id
        JOIN students s ON s.id = t.student_id
        JOIN classes c ON c.id = t.class_id
        WHERE ti.status != 'paid' AND s.full_name LIKE ?
        ORDER BY s.full_name LIMIT 15
    ");
    $stmt->execute(["%$q%"]);
    $installmentResults = $stmt->fetchAll();

    $stmt = $pdo->prepare("
        SELECT sc.id, sc.amount, sc.discount_amount, s.full_name AS student_name, s.avatar AS student_avatar, ft.name AS fee_name
        FROM student_charges sc
        JOIN students s ON s.id = sc.student_id
        JOIN fee_types ft ON ft.id = sc.fee_type_id
        WHERE sc.status != 'paid' AND s.full_name LIKE ?
        ORDER BY s.full_name LIMIT 15
    ");
    $stmt->execute(["%$q%"]);
    $chargeResults = $stmt->fetchAll();
}

// لیست تخفیف‌های فعال اخیر
$recentDiscounts = $pdo->query("
    SELECT d.*,
        CASE WHEN d.target_type='installment'
            THEN (SELECT s.full_name FROM tuition_installments ti JOIN tuitions t ON t.id=ti.tuition_id JOIN students s ON s.id=t.student_id WHERE ti.id = d.target_id)
            ELSE (SELECT s.full_name FROM student_charges sc JOIN students s ON s.id=sc.student_id WHERE sc.id = d.target_id)
        END AS student_name,
        CASE WHEN d.target_type='installment'
            THEN (SELECT s.avatar FROM tuition_installments ti JOIN tuitions t ON t.id=ti.tuition_id JOIN students s ON s.id=t.student_id WHERE ti.id = d.target_id)
            ELSE (SELECT s.avatar FROM student_charges sc JOIN students s ON s.id=sc.student_id WHERE sc.id = d.target_id)
        END AS student_avatar,
        u.full_name AS applied_by_name
    FROM discounts d
    JOIN users u ON u.id = d.applied_by
    WHERE d.removed_at IS NULL
    ORDER BY d.created_at DESC LIMIT 20
")->fetchAll();
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" class="<?= html_theme_class() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>تخفیف‌ها | <?= e($appName) ?></title>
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
            <h1 class="text-white text-base font-medium flex-1">تخفیف‌ها</h1>
        </header>

        <?php if ($flash): ?>
        <div class="mx-5 mt-4 bg-green-50 dark:bg-green-900/20 text-green-600 dark:text-green-400 text-xs rounded-xl px-4 py-3"><?= e($flash) ?></div>
        <?php endif; ?>
        <?php if ($errors): ?>
        <div class="mx-5 mt-4 bg-red-50 dark:bg-red-900/20 text-red-600 dark:text-red-400 text-xs rounded-xl px-4 py-3"><?= e(implode(' ', $errors)) ?></div>
        <?php endif; ?>

        <div class="px-5 pt-5">
            <h2 class="text-xs font-medium text-zinc-500 dark:text-zinc-400 mb-3">جستجوی دانش‌آموز برای اعمال تخفیف</h2>

            <form method="GET" class="relative mb-3">
                <input type="text" name="q" value="<?= e($q) ?>" placeholder="نام دانش‌آموز..."
                    class="w-full bg-zinc-100 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl pr-10 pl-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                <svg class="w-4 h-4 text-zinc-400 absolute right-3 top-1/2 -translate-y-1/2" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/></svg>
            </form>

            <?php if ($q && ($installmentResults || $chargeResults)): ?>
            <div class="space-y-2">
                <?php foreach ($installmentResults as $ins): ?>
                <div class="bg-white dark:bg-zinc-800 rounded-xl border border-zinc-200 dark:border-zinc-700 p-3">
                    <p class="text-xs text-zinc-900 dark:text-white"><?= student_identity_html($ins['student_avatar'] ?? null, $ins['student_name'], 'sm') ?> — <?= e($ins['tuition_title'] ?: ('شهریه ' . $ins['class_name'])) ?></p>
                    <p class="text-[11px] text-zinc-500 dark:text-zinc-400 mb-2" dir="ltr">مبلغ: <?= number_format((int)$ins['amount']) ?> ت — تخفیف فعلی: <?= number_format((int)$ins['discount_amount']) ?> ت</p>
                    <form method="POST" class="flex items-center gap-1.5">
                        <input type="hidden" name="action" value="apply_discount">
                        <input type="hidden" name="target_type" value="installment">
                        <input type="hidden" name="target_id" value="<?= (int)$ins['id'] ?>">
                        <select name="discount_type" class="bg-zinc-50 dark:bg-zinc-900 border border-zinc-200 dark:border-zinc-700 rounded-lg px-2 py-1.5 text-[11px] outline-none">
                            <option value="percent">درصدی</option>
                            <option value="fixed">مبلغ ثابت</option>
                        </select>
                        <input type="number" name="value" min="1" step="0.01" placeholder="مقدار" required dir="ltr"
                            class="w-20 bg-zinc-50 dark:bg-zinc-900 border border-zinc-200 dark:border-zinc-700 rounded-lg px-2 py-1.5 text-[11px] outline-none">
                        <input type="text" name="reason" placeholder="دلیل" required
                            class="flex-1 bg-zinc-50 dark:bg-zinc-900 border border-zinc-200 dark:border-zinc-700 rounded-lg px-2 py-1.5 text-[11px] outline-none">
                        <button type="submit" class="text-[11px] bg-zinc-900 dark:bg-white text-white dark:text-zinc-900 rounded-lg px-2.5 py-1.5 shrink-0">اعمال</button>
                    </form>
                </div>
                <?php endforeach; ?>

                <?php foreach ($chargeResults as $ch): ?>
                <div class="bg-white dark:bg-zinc-800 rounded-xl border border-zinc-200 dark:border-zinc-700 p-3">
                    <p class="text-xs text-zinc-900 dark:text-white"><?= student_identity_html($ch['student_avatar'] ?? null, $ch['student_name'], 'sm') ?> — <?= e($ch['fee_name']) ?></p>
                    <p class="text-[11px] text-zinc-500 dark:text-zinc-400 mb-2" dir="ltr">مبلغ: <?= number_format((int)$ch['amount']) ?> ت — تخفیف فعلی: <?= number_format((int)$ch['discount_amount']) ?> ت</p>
                    <form method="POST" class="flex items-center gap-1.5">
                        <input type="hidden" name="action" value="apply_discount">
                        <input type="hidden" name="target_type" value="charge">
                        <input type="hidden" name="target_id" value="<?= (int)$ch['id'] ?>">
                        <select name="discount_type" class="bg-zinc-50 dark:bg-zinc-900 border border-zinc-200 dark:border-zinc-700 rounded-lg px-2 py-1.5 text-[11px] outline-none">
                            <option value="percent">درصدی</option>
                            <option value="fixed">مبلغ ثابت</option>
                        </select>
                        <input type="number" name="value" min="1" step="0.01" placeholder="مقدار" required dir="ltr"
                            class="w-20 bg-zinc-50 dark:bg-zinc-900 border border-zinc-200 dark:border-zinc-700 rounded-lg px-2 py-1.5 text-[11px] outline-none">
                        <input type="text" name="reason" placeholder="دلیل" required
                            class="flex-1 bg-zinc-50 dark:bg-zinc-900 border border-zinc-200 dark:border-zinc-700 rounded-lg px-2 py-1.5 text-[11px] outline-none">
                        <button type="submit" class="text-[11px] bg-zinc-900 dark:bg-white text-white dark:text-zinc-900 rounded-lg px-2.5 py-1.5 shrink-0">اعمال</button>
                    </form>
                </div>
                <?php endforeach; ?>
            </div>
            <?php elseif ($q): ?>
            <div class="bg-zinc-50 dark:bg-zinc-800 rounded-xl px-4 py-5 text-center text-xs text-zinc-400">موردی یافت نشد.</div>
            <?php endif; ?>
        </div>

        <div class="px-5 pt-6">
            <h2 class="text-xs font-medium text-zinc-500 dark:text-zinc-400 mb-3">تخفیف‌های اخیر</h2>
            <?php if (!$recentDiscounts): ?>
            <div class="bg-zinc-50 dark:bg-zinc-800 rounded-xl px-4 py-6 text-center text-xs text-zinc-400">هنوز تخفیفی ثبت نشده است.</div>
            <?php endif; ?>
            <div class="space-y-2">
                <?php foreach ($recentDiscounts as $d): ?>
                <div class="bg-white dark:bg-zinc-800 rounded-xl border border-zinc-200 dark:border-zinc-700 p-3">
                    <div class="flex items-center justify-between">
                        <div>
                            <p class="text-xs text-zinc-900 dark:text-white"><?= student_identity_html($d['student_avatar'] ?? null, $d['student_name'] ?? '—', 'sm') ?></p>
                            <p class="text-[11px] text-zinc-500 dark:text-zinc-400"><?= e($d['reason']) ?> — توسط <?= e($d['applied_by_name']) ?></p>
                        </div>
                        <div class="text-left">
                            <p class="text-xs font-bold text-green-600 dark:text-green-400" dir="ltr">- <?= number_format((int)$d['computed_amount']) ?> ت</p>
                            <p class="text-[10px] text-zinc-400"><?= gregorianToJalali($d['created_at']) ?></p>
                        </div>
                    </div>
                    <form method="POST" class="mt-2" onsubmit="return confirm('این تخفیف حذف و مبلغ آن به بدهی برگردانده شود؟');">
                        <input type="hidden" name="action" value="remove_discount">
                        <input type="hidden" name="discount_id" value="<?= (int)$d['id'] ?>">
                        <button type="submit" class="text-red-500 text-[11px]">حذف تخفیف</button>
                    </form>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
    <?= theme_toggle_script() ?>
</body>
</html>
