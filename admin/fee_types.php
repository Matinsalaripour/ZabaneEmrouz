<?php
require_once __DIR__ . '/../config.php';
require_role(['admin', 'secretary']);
require_once __DIR__ . '/../includes/Accounting.php';

// فقط مدیر مجاز به تعریف/ویرایش انواع هزینه است؛ منشی فقط می‌تواند مشاهده کند.
$canManage = !is_secretary();

$settings = get_settings();
$appName  = $settings['app_name'] ?? 'آموزشگاه زبان';
$user     = current_user();
$acc      = new Accounting($pdo);

$flash = ''; $errors = [];

$categoryLabels = [
    'book' => 'شهریه کتاب', 'handout' => 'جزوه', 'makeup_exam' => 'امتحان جبرانی',
    'registration' => 'ثبت‌نام', 'other' => 'سایر',
];

// =====================================================
// ایجاد / ویرایش نوع هزینه
// =====================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_fee_type') {
    if (!$canManage) { redirect('admin/fee_types.php'); }

    $id            = (int)($_POST['id'] ?? 0);
    $name          = trim($_POST['name'] ?? '');
    $category      = $_POST['category'] ?? 'other';
    $defaultAmount = $_POST['default_amount'] !== '' ? (int)$_POST['default_amount'] : null;

    if ($name === '') {
        $errors[] = 'عنوان هزینه الزامی است.';
    }
    if (!array_key_exists($category, $categoryLabels)) {
        $errors[] = 'دسته‌بندی نامعتبر است.';
    }

    if (!$errors) {
        if ($id > 0) {
            $pdo->prepare("UPDATE fee_types SET name=?, category=?, default_amount=? WHERE id=?")
                ->execute([$name, $category, $defaultAmount, $id]);
            $acc->log('fee_type', $id, 'update', $user['id'], ['name' => $name]);
        } else {
            $pdo->prepare("INSERT INTO fee_types (name, category, default_amount, created_by) VALUES (?,?,?,?)")
                ->execute([$name, $category, $defaultAmount, $user['id']]);
            $newId = (int)$pdo->lastInsertId();
            $acc->log('fee_type', $newId, 'create', $user['id'], ['name' => $name]);
        }
        $flash = 'نوع هزینه با موفقیت ذخیره شد.';
    }
}

// غیرفعال/فعال‌سازی (به‌جای حذف — رکورد مالی مرتبط نباید مرجعش گم شود)
if (isset($_GET['toggle']) && $canManage) {
    $id = (int)$_GET['toggle'];
    $pdo->prepare("UPDATE fee_types SET is_active = 1 - is_active WHERE id=?")->execute([$id]);
    $acc->log('fee_type', $id, 'update', $user['id'], ['toggled' => true]);
    redirect('admin/fee_types.php');
}

$feeTypes = $pdo->query("SELECT * FROM fee_types ORDER BY is_active DESC, created_at DESC")->fetchAll();
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" class="<?= html_theme_class() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>انواع هزینه | <?= e($appName) ?></title>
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
            <a href="<?= is_secretary() ? '../secretary/dashboard.php' : 'tuitions.php' ?>" class="text-zinc-400">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
            </a>
            <h1 class="text-white text-base font-medium flex-1">انواع هزینه (کتاب، جزوه، ...)</h1>
        </header>

        <?php if ($flash): ?>
        <div class="mx-5 mt-4 bg-green-50 dark:bg-green-900/20 text-green-600 dark:text-green-400 text-xs rounded-xl px-4 py-3"><?= e($flash) ?></div>
        <?php endif; ?>
        <?php if ($errors): ?>
        <div class="mx-5 mt-4 bg-red-50 dark:bg-red-900/20 text-red-600 dark:text-red-400 text-xs rounded-xl px-4 py-3"><?= e(implode(' ', $errors)) ?></div>
        <?php endif; ?>

        <?php if (!$canManage): ?>
        <div class="mx-5 mt-4 bg-amber-50 dark:bg-amber-900/20 text-amber-600 dark:text-amber-400 text-xs rounded-xl px-4 py-3">
            شما فقط اجازه‌ی مشاهده دارید. تغییر انواع هزینه فقط توسط مدیر مجاز است.
        </div>
        <?php endif; ?>

        <?php if ($canManage): ?>
        <div class="px-5 pt-5">
            <h2 class="text-xs font-medium text-zinc-500 dark:text-zinc-400 mb-3">تعریف نوع هزینه‌ی جدید</h2>
            <form method="POST" class="bg-white dark:bg-zinc-800 rounded-2xl border border-zinc-200 dark:border-zinc-700 p-4 space-y-3">
                <input type="hidden" name="action" value="save_fee_type">
                <div>
                    <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">عنوان</label>
                    <input type="text" name="name" required placeholder="مثلاً کتاب ترم بهار"
                        class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                </div>
                <div>
                    <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">دسته‌بندی</label>
                    <select name="category" class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                        <?php foreach ($categoryLabels as $key => $label): ?>
                        <option value="<?= e($key) ?>"><?= e($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">مبلغ پیش‌فرض (تومان — اختیاری)</label>
                    <input type="number" name="default_amount" min="0" dir="ltr"
                        class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                </div>
                <button type="submit" class="w-full bg-zinc-900 dark:bg-white text-white dark:text-zinc-900 rounded-xl py-2.5 text-sm font-medium">ذخیره</button>
            </form>
        </div>
        <?php endif; ?>

        <div class="px-5 pt-6">
            <h2 class="text-xs font-medium text-zinc-500 dark:text-zinc-400 mb-3">انواع هزینه‌ی ثبت‌شده (<?= count($feeTypes) ?>)</h2>
            <div class="space-y-2">
                <?php foreach ($feeTypes as $ft): ?>
                <div class="bg-white dark:bg-zinc-800 rounded-xl border border-zinc-200 dark:border-zinc-700 p-3.5 flex items-center justify-between <?= !$ft['is_active'] ? 'opacity-50' : '' ?>">
                    <div>
                        <p class="text-sm text-zinc-900 dark:text-white"><?= e($ft['name']) ?></p>
                        <p class="text-[11px] text-zinc-500 dark:text-zinc-400">
                            <?= e($categoryLabels[$ft['category']] ?? $ft['category']) ?>
                            <?php if ($ft['default_amount']): ?>
                                · <span dir="ltr"><?= number_format((int)$ft['default_amount']) ?> ت</span>
                            <?php endif; ?>
                        </p>
                    </div>
                    <?php if ($canManage): ?>
                    <a href="?toggle=<?= (int)$ft['id'] ?>" class="text-xs <?= $ft['is_active'] ? 'text-red-500' : 'text-green-500' ?>">
                        <?= $ft['is_active'] ? 'غیرفعال کردن' : 'فعال کردن' ?>
                    </a>
                    <?php endif; ?>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
    <?= theme_toggle_script() ?>
</body>
</html>
