<?php
require_once __DIR__ . '/../config.php';
require_role(['admin']);

$settings = get_settings();
$appName  = $settings['app_name'] ?? 'آموزشگاه زبان';

$flash = ''; $errors = [];

// =====================================================
// ایجاد / ویرایش منشی
// =====================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_secretary') {
    $userId    = (int)($_POST['user_id'] ?? 0);
    $fullName  = trim($_POST['full_name'] ?? '');
    $username  = trim($_POST['username'] ?? '');
    $phone     = trim($_POST['phone'] ?? '');
    $password  = $_POST['password'] ?? '';

    if ($fullName === '' || $username === '') {
        $errors[] = 'نام و نام کاربری الزامی است.';
    }

    // بررسی تکراری نبودن نام کاربری
    if (!$errors) {
        $chk = $pdo->prepare("SELECT id FROM users WHERE username=? AND id != ?");
        $chk->execute([$username, $userId]);
        if ($chk->fetch()) {
            $errors[] = 'این نام کاربری قبلاً استفاده شده است.';
        }
    }

    if (!$errors) {
        if ($userId > 0) {
            if ($password !== '') {
                $pdo->prepare("UPDATE users SET full_name=?, username=?, phone=?, password_hash=? WHERE id=? AND role='secretary'")
                    ->execute([$fullName, $username, $phone, hash_password($password), $userId]);
            } else {
                $pdo->prepare("UPDATE users SET full_name=?, username=?, phone=? WHERE id=? AND role='secretary'")
                    ->execute([$fullName, $username, $phone, $userId]);
            }
        } else {
            $pass = $password !== '' ? $password : '123456';
            $pdo->prepare("INSERT INTO users (role, full_name, username, password_hash, phone) VALUES ('secretary', ?, ?, ?, ?)")
                ->execute([$fullName, $username, hash_password($pass), $phone]);
        }
        $flash = 'اطلاعات منشی با موفقیت ذخیره شد.';
    }
}

// غیرفعال/فعال‌سازی
if (isset($_GET['toggle'])) {
    $id = (int)$_GET['toggle'];
    $pdo->prepare("UPDATE users SET is_active = 1 - is_active WHERE id=? AND role='secretary'")->execute([$id]);
    redirect('admin/secretaries.php');
}

$secretaries = $pdo->query("SELECT * FROM users WHERE role='secretary' ORDER BY full_name")->fetchAll();
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" class="<?= html_theme_class() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>مدیریت منشی‌ها | <?= e($appName) ?></title>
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
            <h1 class="text-white text-base font-medium flex-1">مدیریت منشی‌ها</h1>
        </header>

        <?php if ($flash): ?>
        <div class="mx-5 mt-4 bg-green-50 dark:bg-green-900/20 text-green-600 dark:text-green-400 text-xs rounded-xl px-4 py-3"><?= e($flash) ?></div>
        <?php endif; ?>
        <?php if ($errors): ?>
        <div class="mx-5 mt-4 bg-red-50 dark:bg-red-900/20 text-red-600 dark:text-red-400 text-xs rounded-xl px-4 py-3"><?= e(implode(' ', $errors)) ?></div>
        <?php endif; ?>

        <!-- فرم ثبت منشی جدید -->
        <div class="px-5 pt-5">
            <h2 class="text-xs font-medium text-zinc-500 dark:text-zinc-400 mb-3">افزودن منشی جدید</h2>
            <form method="POST" class="bg-white dark:bg-zinc-800 rounded-2xl border border-zinc-200 dark:border-zinc-700 p-4 space-y-3">
                <input type="hidden" name="action" value="save_secretary">
                <input type="hidden" name="user_id" value="0">

                <div>
                    <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">نام کامل</label>
                    <input type="text" name="full_name" required
                        class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                </div>
                <div>
                    <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">نام کاربری</label>
                    <input type="text" name="username" required dir="ltr"
                        class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                </div>
                <div>
                    <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">شماره تماس</label>
                    <input type="text" name="phone" dir="ltr"
                        class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                </div>
                <div>
                    <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">رمز عبور</label>
                    <input type="text" name="password" placeholder="در صورت خالی گذاشتن: 123456" dir="ltr"
                        class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                </div>
                <button type="submit" class="w-full bg-zinc-900 dark:bg-white text-white dark:text-zinc-900 rounded-xl py-2.5 text-sm font-medium">ثبت منشی</button>
            </form>
        </div>

        <!-- لیست منشی‌ها -->
        <div class="px-5 pt-6">
            <h2 class="text-xs font-medium text-zinc-500 dark:text-zinc-400 mb-3">منشی‌های ثبت‌شده (<?= count($secretaries) ?>)</h2>
            <?php if (!$secretaries): ?>
            <div class="bg-zinc-50 dark:bg-zinc-800 rounded-xl px-4 py-6 text-center text-xs text-zinc-400">
                هنوز منشی‌ای ثبت نشده است.
            </div>
            <?php endif; ?>
            <div class="space-y-2">
                <?php foreach ($secretaries as $sec): ?>
                <div class="bg-white dark:bg-zinc-800 rounded-2xl border border-zinc-200 dark:border-zinc-700 p-4 flex items-center justify-between gap-3">
                    <div>
                        <p class="text-sm font-medium text-zinc-900 dark:text-white"><?= e($sec['full_name']) ?></p>
                        <p class="text-[11px] text-zinc-500 dark:text-zinc-400" dir="ltr">@<?= e($sec['username']) ?><?= $sec['phone'] ? ' · ' . e($sec['phone']) : '' ?></p>
                    </div>
                    <div class="flex items-center gap-2 shrink-0">
                        <?php if ($sec['is_active']): ?>
                        <a href="impersonate_secretary.php?secretary_user_id=<?= (int)$sec['id'] ?>"
                            class="text-[11px] px-3 py-1.5 rounded-lg bg-violet-50 dark:bg-violet-900/20 text-violet-600 dark:text-violet-400">
                            ورود به پنل منشی
                        </a>
                        <?php endif; ?>
                        <a href="?toggle=<?= (int)$sec['id'] ?>" onclick="return confirm('وضعیت فعال/غیرفعال این منشی تغییر کند؟')"
                            class="text-[11px] px-3 py-1.5 rounded-lg <?= $sec['is_active'] ? 'bg-red-50 dark:bg-red-900/20 text-red-500' : 'bg-green-50 dark:bg-green-900/20 text-green-500' ?>">
                            <?= $sec['is_active'] ? 'غیرفعال کردن' : 'فعال کردن' ?>
                        </a>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
    <?= theme_toggle_script() ?>
</body>
</html>