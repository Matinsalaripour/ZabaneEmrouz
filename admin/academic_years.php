<?php
require_once __DIR__ . '/../config.php';
require_role(['admin']);

$settings = get_settings();
$appName  = $settings['app_name'] ?? 'آموزشگاه زبان';

$flash = ''; $errors = [];

// =====================================================
// ایجاد سال تحصیلی
// =====================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_year') {
    $title = trim($_POST['title'] ?? '');
    if ($title === '') {
        $errors[] = 'عنوان سال تحصیلی الزامی است.';
    } else {
        $pdo->prepare("INSERT INTO academic_years (title) VALUES (?)")->execute([$title]);
        $flash = 'سال تحصیلی اضافه شد.';
    }
}

// فعال‌سازی سال تحصیلی (فقط یکی می‌تواند فعال باشد)
if (isset($_GET['activate_year'])) {
    $pdo->exec("UPDATE academic_years SET is_active=0");
    $pdo->prepare("UPDATE academic_years SET is_active=1 WHERE id=?")->execute([(int)$_GET['activate_year']]);
    redirect('admin/academic_years.php');
}
if (isset($_GET['delete_year'])) {
    $pdo->prepare("DELETE FROM academic_years WHERE id=?")->execute([(int)$_GET['delete_year']]);
    redirect('admin/academic_years.php');
}

// =====================================================
// ایجاد ترم
// =====================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_term') {
    $yearId = (int)($_POST['academic_year_id'] ?? 0);
    $title  = trim($_POST['title'] ?? '');
    $start  = $_POST['start_date'] ?: null;
    $end    = $_POST['end_date'] ?: null;

    if ($yearId <= 0 || $title === '') {
        $errors[] = 'انتخاب سال تحصیلی و عنوان ترم الزامی است.';
    } else {
        $pdo->prepare("INSERT INTO terms (academic_year_id, title, start_date, end_date) VALUES (?,?,?,?)")
            ->execute([$yearId, $title, $start, $end]);
        $flash = 'ترم اضافه شد.';
    }
}
if (isset($_GET['activate_term'])) {
    $pdo->exec("UPDATE terms SET is_active=0");
    $pdo->prepare("UPDATE terms SET is_active=1 WHERE id=?")->execute([(int)$_GET['activate_term']]);
    redirect('admin/academic_years.php');
}
if (isset($_GET['delete_term'])) {
    $pdo->prepare("DELETE FROM terms WHERE id=?")->execute([(int)$_GET['delete_term']]);
    redirect('admin/academic_years.php');
}

$years = $pdo->query("SELECT * FROM academic_years ORDER BY id DESC")->fetchAll();
$terms = $pdo->query("
    SELECT t.*, y.title AS year_title FROM terms t JOIN academic_years y ON y.id = t.academic_year_id ORDER BY t.id DESC
")->fetchAll();
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" class="<?= html_theme_class() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>سال تحصیلی و ترم | <?= e($appName) ?></title>
    <link rel="manifest" href="<?= BASE_URL ?>/manifest.php">
    <link href="../assets/css/style.css" rel="stylesheet">
    <link href="../assets/css/admin-desktop-scale.css?v=<?= (int)filemtime(__DIR__ . '/../assets/css/admin-desktop-scale.css') ?>" rel="stylesheet">
    <script src="../assets/js/tailwind.js"></script>
    <script>tailwind.config = { darkMode: 'class' };</script>
</head>
<body class="bg-zinc-100 dark:bg-zinc-950">
    <div class="max-w-md mx-auto min-h-screen bg-white dark:bg-zinc-900 pb-10">

        <header class="bg-zinc-900 dark:bg-zinc-950 px-5 pt-12 pb-5 flex items-center gap-3 sticky top-0 z-10">
            <a href="dashboard.php" class="text-zinc-400">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
            </a>
            <h1 class="text-white text-base font-medium flex-1">سال تحصیلی و ترم</h1>
        </header>

        <?php if ($flash): ?>
        <div class="mx-5 mt-4 bg-green-50 dark:bg-green-900/20 text-green-600 dark:text-green-400 text-xs rounded-xl px-4 py-3"><?= e($flash) ?></div>
        <?php endif; ?>
        <?php if ($errors): ?>
        <div class="mx-5 mt-4 bg-red-50 dark:bg-red-900/20 text-red-600 dark:text-red-400 text-xs rounded-xl px-4 py-3"><?= e(implode(' ', $errors)) ?></div>
        <?php endif; ?>

        <!-- سال‌های تحصیلی -->
        <div class="px-5 pt-5">
            <h2 class="text-xs font-medium text-zinc-500 dark:text-zinc-400 mb-3">سال‌های تحصیلی</h2>
            <div class="space-y-2 mb-4">
                <?php foreach ($years as $y): ?>
                <div class="flex items-center justify-between bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-3">
                    <div class="flex items-center gap-2">
                        <span class="text-sm text-zinc-800 dark:text-zinc-200"><?= e($y['title']) ?></span>
                        <?php if ($y['is_active']): ?>
                        <span class="text-[10px] bg-green-50 dark:bg-green-900/30 text-green-600 dark:text-green-400 px-2 py-0.5 rounded-full">فعال</span>
                        <?php endif; ?>
                    </div>
                    <div class="flex items-center gap-3">
                        <?php if (!$y['is_active']): ?>
                        <a href="?activate_year=<?= $y['id'] ?>" class="text-[11px] text-blue-500">فعال‌سازی</a>
                        <?php endif; ?>
                        <a href="?delete_year=<?= $y['id'] ?>" onclick="return confirm('حذف شود؟')" class="text-[11px] text-red-500">حذف</a>
                    </div>
                </div>
                <?php endforeach; ?>
                <?php if (!$years): ?>
                    <p class="text-xs text-zinc-400 text-center py-3">سال تحصیلی ثبت نشده.</p>
                <?php endif; ?>
            </div>

            <form method="POST" class="flex items-center gap-2 mb-8">
                <input type="hidden" name="action" value="save_year">
                <input type="text" name="title" required placeholder="مثلا 1404-1405"
                    class="flex-1 bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                <button type="submit" class="bg-zinc-900 dark:bg-white text-white dark:text-zinc-900 rounded-xl px-4 py-2.5 text-sm">افزودن</button>
            </form>

            <!-- ترم‌ها -->
            <h2 class="text-xs font-medium text-zinc-500 dark:text-zinc-400 mb-3">ترم‌ها</h2>
            <div class="space-y-2 mb-4">
                <?php foreach ($terms as $t): ?>
                <div class="bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-3">
                    <div class="flex items-center justify-between">
                        <div class="flex items-center gap-2">
                            <span class="text-sm text-zinc-800 dark:text-zinc-200"><?= e($t['title']) ?></span>
                            <?php if ($t['is_active']): ?>
                            <span class="text-[10px] bg-green-50 dark:bg-green-900/30 text-green-600 dark:text-green-400 px-2 py-0.5 rounded-full">فعال</span>
                            <?php endif; ?>
                        </div>
                        <div class="flex items-center gap-3">
                            <?php if (!$t['is_active']): ?>
                            <a href="?activate_term=<?= $t['id'] ?>" class="text-[11px] text-blue-500">فعال‌سازی</a>
                            <?php endif; ?>
                            <a href="?delete_term=<?= $t['id'] ?>" onclick="return confirm('حذف شود؟')" class="text-[11px] text-red-500">حذف</a>
                        </div>
                    </div>
                    <p class="text-[11px] text-zinc-400 mt-1"><?= e(gregorianToJalali($t['year_title'])) ?><?= $t['start_date'] ? ' · ' . e(gregorianToJalali($t['start_date'])) . ' تا ' . e(gregorianToJalali($t['end_date'])) : '' ?></p>
                </div>
                <?php endforeach; ?>
                <?php if (!$terms): ?>
                    <p class="text-xs text-zinc-400 text-center py-3">ترمی ثبت نشده.</p>
                <?php endif; ?>
            </div>

            <form method="POST" class="space-y-3">
                <input type="hidden" name="action" value="save_term">
                <select name="academic_year_id" required class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                    <option value="">انتخاب سال تحصیلی...</option>
                    <?php foreach ($years as $y): ?>
                    <option value="<?= $y['id'] ?>"><?= e($y['title']) ?></option>
                    <?php endforeach; ?>
                </select>
                <input type="text" name="title" required placeholder="عنوان ترم (مثلا ترم اول)"
                    class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                <div class="grid grid-cols-2 gap-3">
                    <input type="date" name="start_date"
                        class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                    <input type="date" name="end_date"
                        class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                </div>
                <button type="submit" class="w-full bg-zinc-900 dark:bg-white text-white dark:text-zinc-900 rounded-xl py-3 text-sm font-medium">افزودن ترم</button>
            </form>
        </div>
    </div>
    <?= theme_toggle_script() ?>
    <script src="../assets/js/date-picker.js?v=1.4"></script>

</body>
</html>