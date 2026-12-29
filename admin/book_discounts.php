<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/student_avatar.php';
require_role(['admin']); // تخفیف دائمی فقط توسط مدیر تعریف می‌شود
require_once __DIR__ . '/../includes/Accounting.php';

$settings = get_settings();
$appName  = $settings['app_name'] ?? 'آموزشگاه زبان';
$user     = current_user();
$acc      = new Accounting($pdo);
$flash = ''; $errors = [];

// =====================================================
// تنظیم/به‌روزرسانی تخفیف دائمی «شهریه کتاب» یک دانش‌آموز
// =====================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_discount') {
    $studentId    = (int)($_POST['student_id'] ?? 0);
    $discountType = $_POST['discount_type'] ?? '';
    $value        = (float)($_POST['value'] ?? 0);
    $note         = trim($_POST['note'] ?? '');

    if ($studentId <= 0) $errors[] = 'دانش‌آموز را انتخاب کنید.';
    if (!in_array($discountType, ['percent', 'fixed'], true)) $errors[] = 'نوع تخفیف نامعتبر است.';
    if ($value <= 0) $errors[] = 'مقدار تخفیف باید بزرگ‌تر از صفر باشد.';
    if ($discountType === 'percent' && $value > 100) $errors[] = 'درصد تخفیف نمی‌تواند بیش از ۱۰۰ باشد.';

    if (!$errors) {
        $acc->setStandingBookDiscount($studentId, $discountType, $value, $note ?: null, $user['id']);
        $flash = 'تخفیف دائمی شهریه کتاب این دانش‌آموز ذخیره شد. از این پس، هر هزینه‌ی کتابی که برای او ثبت شود، این تخفیف به‌طور خودکار روی آن اعمال می‌شود.';
    }
}

// =====================================================
// حذف تخفیف دائمی کتاب (این کار تخفیف‌های قبلاً اعمال‌شده را برنمی‌گرداند،
// فقط باعث می‌شود هزینه‌های کتاب بعدی دیگر تخفیف خودکار نگیرند)
// =====================================================
if (isset($_GET['remove'])) {
    $studentId = (int)$_GET['remove'];
    $acc->setStandingBookDiscount($studentId, null, null, null, $user['id']);
    redirect('admin/book_discounts.php');
}

$q = trim($_GET['q'] ?? '');
$students = [];
if ($q !== '') {
    $stmt = $pdo->prepare("SELECT * FROM students WHERE is_active=1 AND full_name LIKE ? ORDER BY full_name LIMIT 20");
    $stmt->execute(["%$q%"]);
    $students = $stmt->fetchAll();
}

// لیست دانش‌آموزانی که هم‌اکنون تخفیف دائمی کتاب فعال دارند
$activeDiscounts = $pdo->query("
    SELECT id, full_name, avatar, standing_book_discount_type, standing_book_discount_value, standing_book_discount_note
    FROM students
    WHERE is_active=1 AND standing_book_discount_type IS NOT NULL
    ORDER BY full_name
")->fetchAll();
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" class="<?= html_theme_class() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>تخفیف‌های دائمی شهریه کتاب | <?= e($appName) ?></title>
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
            <h1 class="text-white text-base font-medium flex-1">تخفیف‌های دائمی شهریه کتاب</h1>
        </header>

        <?php if ($flash): ?>
        <div class="mx-5 mt-4 bg-green-50 dark:bg-green-900/20 text-green-600 dark:text-green-400 text-xs rounded-xl px-4 py-3"><?= e($flash) ?></div>
        <?php endif; ?>
        <?php if ($errors): ?>
        <div class="mx-5 mt-4 bg-red-50 dark:bg-red-900/20 text-red-600 dark:text-red-400 text-xs rounded-xl px-4 py-3"><?= e(implode(' ', $errors)) ?></div>
        <?php endif; ?>

        <div class="mx-5 mt-4 bg-amber-50 dark:bg-amber-900/20 text-amber-600 dark:text-amber-400 text-xs rounded-xl px-4 py-3">
            این تخفیف یک‌بار برای همیشه تنظیم می‌شود و از این پس، هر هزینه‌ی
            کتاب جدیدی که برای این دانش‌آموز ثبت شود، به‌طور خودکار این
            تخفیف روی آن اعمال می‌شود — دیگر نیازی به وارد کردن دوباره‌ی
            تخفیف نیست. این تخفیف فقط روی هزینه‌های نوع «شهریه کتاب» اعمال
            می‌شود، نه شهریه‌ی اصلی یا سایر هزینه‌های جانبی.
        </div>

        <div class="px-5 pt-5">
            <h2 class="text-xs font-medium text-zinc-500 dark:text-zinc-400 mb-3">جستجوی دانش‌آموز</h2>
            <form method="GET" class="relative mb-4">
                <input type="text" name="q" value="<?= e($q) ?>" placeholder="نام دانش‌آموز..."
                    class="w-full bg-zinc-100 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl pr-10 pl-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                <svg class="w-4 h-4 text-zinc-400 absolute right-3 top-1/2 -translate-y-1/2" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/></svg>
            </form>

            <?php if ($q && !$students): ?>
            <div class="bg-zinc-50 dark:bg-zinc-800 rounded-xl px-4 py-6 text-center text-xs text-zinc-400 mb-6">موردی یافت نشد.</div>
            <?php endif; ?>

            <?php foreach ($students as $s):
                $existing = $s['standing_book_discount_type'] ? [
                    'type' => $s['standing_book_discount_type'], 'value' => (float)$s['standing_book_discount_value'], 'note' => $s['standing_book_discount_note'],
                ] : null;
            ?>
            <div class="bg-white dark:bg-zinc-800 rounded-xl border border-zinc-200 dark:border-zinc-700 p-3.5 mb-3">
                <p class="text-xs font-medium text-zinc-900 dark:text-white mb-2"><?= student_identity_html($s['avatar'] ?? null, $s['full_name'], 'sm') ?></p>
                <?php if ($existing): ?>
                <div class="bg-green-50 dark:bg-green-900/20 rounded-lg px-3 py-2 text-[11px] text-green-700 dark:text-green-400 mb-2">
                    تخفیف دائمی کتاب فعال: <?= $existing['type'] === 'percent' ? number_format($existing['value']) . '٪' : number_format($existing['value']) . ' تومان' ?>
                    <?php if ($existing['note']): ?><br><span class="text-zinc-500 dark:text-zinc-400"><?= e($existing['note']) ?></span><?php endif; ?>
                </div>
                <?php endif; ?>
                <form method="POST" class="flex items-center gap-1.5">
                    <input type="hidden" name="action" value="save_discount">
                    <input type="hidden" name="student_id" value="<?= (int)$s['id'] ?>">
                    <select name="discount_type" class="bg-zinc-50 dark:bg-zinc-900 border border-zinc-200 dark:border-zinc-700 rounded-lg px-2 py-1.5 text-[11px] outline-none">
                        <option value="percent" <?= ($existing && $existing['type'] === 'percent') ? 'selected' : '' ?>>درصدی</option>
                        <option value="fixed" <?= ($existing && $existing['type'] === 'fixed') ? 'selected' : '' ?>>مبلغ ثابت</option>
                    </select>
                    <input type="number" name="value" min="1" step="0.01" placeholder="مقدار" required dir="ltr"
                        value="<?= $existing ? e((string)$existing['value']) : '' ?>"
                        class="w-20 bg-zinc-50 dark:bg-zinc-900 border border-zinc-200 dark:border-zinc-700 rounded-lg px-2 py-1.5 text-[11px] outline-none">
                    <input type="text" name="note" placeholder="یادداشت (اختیاری)" value="<?= $existing ? e($existing['note'] ?? '') : '' ?>"
                        class="flex-1 bg-zinc-50 dark:bg-zinc-900 border border-zinc-200 dark:border-zinc-700 rounded-lg px-2 py-1.5 text-[11px] outline-none">
                    <button type="submit" class="text-[11px] bg-zinc-900 dark:bg-white text-white dark:text-zinc-900 rounded-lg px-2.5 py-1.5 shrink-0">ذخیره</button>
                </form>
                <?php if ($existing): ?>
                <a href="?remove=<?= (int)$s['id'] ?>" onclick="return confirm('تخفیف دائمی شهریه کتاب این دانش‌آموز حذف شود؟ (هزینه‌های کتاب قبلی تغییری نمی‌کنند، فقط هزینه‌های کتاب بعدی دیگر تخفیف نمی‌گیرند)');" class="text-red-500 text-[11px] mt-2 inline-block">حذف تخفیف دائمی</a>
                <?php endif; ?>
            </div>
            <?php endforeach; ?>
        </div>

        <div class="px-5 pt-2">
            <h2 class="text-xs font-medium text-zinc-500 dark:text-zinc-400 mb-3">دانش‌آموزان دارای تخفیف دائمی کتاب فعال (<?= count($activeDiscounts) ?>)</h2>
            <?php if (!$activeDiscounts): ?>
            <div class="bg-zinc-50 dark:bg-zinc-800 rounded-xl px-4 py-6 text-center text-xs text-zinc-400">هیچ دانش‌آموزی تخفیف دائمی کتاب فعال ندارد.</div>
            <?php endif; ?>
            <div class="space-y-2">
                <?php foreach ($activeDiscounts as $ad): ?>
                <div class="bg-white dark:bg-zinc-800 rounded-xl border border-zinc-200 dark:border-zinc-700 p-3 flex items-center justify-between">
                    <div>
                        <p class="text-xs text-zinc-900 dark:text-white"><?= student_identity_html($ad['avatar'] ?? null, $ad['full_name'], 'sm') ?></p>
                        <?php if ($ad['standing_book_discount_note']): ?>
                        <p class="text-[10px] text-zinc-400"><?= e($ad['standing_book_discount_note']) ?></p>
                        <?php endif; ?>
                    </div>
                    <span class="text-xs font-bold text-green-600 dark:text-green-400" dir="ltr">
                        <?= $ad['standing_book_discount_type'] === 'percent' ? number_format((float)$ad['standing_book_discount_value']) . '٪' : number_format((float)$ad['standing_book_discount_value']) . ' ت' ?>
                    </span>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
    <?= theme_toggle_script() ?>
</body>
</html>
