<?php
require_once __DIR__ . '/../config.php';
require_role(['admin', 'secretary']);

$settings = get_settings();
$appName  = $settings['app_name'] ?? 'آموزشگاه زبان';
$user     = current_user();

$error   = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $currentPassword = $_POST['current_password'] ?? '';
    $newPassword     = $_POST['new_password'] ?? '';
    $confirmPassword = $_POST['confirm_password'] ?? '';

    $stmt = $pdo->prepare("SELECT id, password_hash FROM users WHERE id = ? LIMIT 1");
    $stmt->execute([$user['id']]);
    $dbUser = $stmt->fetch();

    if (!$dbUser) {
        $error = 'کاربر یافت نشد.';
    } elseif ($currentPassword === '' || $newPassword === '' || $confirmPassword === '') {
        $error = 'همه فیلدها الزامی هستند.';
    } elseif ($newPassword !== $confirmPassword) {
        $error = 'تکرار رمز جدید با رمز جدید مطابقت ندارد.';
    } else {
        $storedHash = $dbUser['password_hash'];
        $currentOk  = verify_password($currentPassword, $storedHash);

        if (!$currentOk) {
            $error = 'رمز عبور فعلی اشتباه است.';
        } elseif (verify_password($newPassword, $storedHash)) {
            $error = 'رمز جدید نباید با رمز فعلی یکسان باشد.';
        } else {
            $newHash = hash_password($newPassword);
            $upd = $pdo->prepare("UPDATE users SET password_hash = ? WHERE id = ?");
            $upd->execute([$newHash, $user['id']]);
            $success = 'رمز عبور با موفقیت تغییر کرد.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" class="<?= html_theme_class() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>تغییر رمز عبور | <?= e($appName) ?></title>
    <link href="../assets/css/style.css" rel="stylesheet">
    <link href="../assets/css/admin-desktop-scale.css?v=<?= (int)filemtime(__DIR__ . '/../assets/css/admin-desktop-scale.css') ?>" rel="stylesheet">
    <script src="../assets/js/tailwind.js"></script>
    <script>tailwind.config = { darkMode: 'class' };</script>
</head>
<body class="bg-zinc-100 dark:bg-zinc-950 min-h-screen">
    <div class="max-w-md mx-auto min-h-screen bg-white dark:bg-zinc-900">

        <header class="bg-gradient-to-b from-zinc-900 to-zinc-800 dark:from-zinc-950 dark:to-zinc-900 px-5 pt-12 pb-8 flex items-center gap-3">
            <a href="<?= is_secretary() ? '../secretary/dashboard.php' : 'dashboard.php' ?>" class="w-9 h-9 rounded-full bg-zinc-800 flex items-center justify-center text-zinc-300">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 17l-5-5m0 0l5-5m-5 5h12"/></svg>
            </a>
            <h1 class="text-white text-sm font-medium">تغییر رمز عبور مدیر</h1>
        </header>

        <div class="px-5 -mt-6">
            <form method="POST" class="bg-white dark:bg-zinc-800 rounded-2xl shadow-lg dark:shadow-none border border-zinc-200 dark:border-zinc-700 p-6 space-y-4">

                <?php if ($error): ?>
                <div class="bg-red-50 dark:bg-red-900/20 text-red-600 dark:text-red-400 text-xs rounded-xl px-4 py-3">
                    <?= e($error) ?>
                </div>
                <?php endif; ?>

                <?php if ($success): ?>
                <div class="bg-green-50 dark:bg-green-900/20 text-green-600 dark:text-green-400 text-xs rounded-xl px-4 py-3">
                    <?= e($success) ?>
                </div>
                <?php endif; ?>

                <div>
                    <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">رمز عبور فعلی</label>
                    <input type="password" name="current_password" required
                        class="w-full bg-zinc-50 dark:bg-zinc-700 border border-zinc-200 dark:border-zinc-600 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none focus:border-blue-500 transition-colors">
                </div>

                <div>
                    <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">رمز عبور جدید</label>
                    <input type="password" name="new_password" required 
                        class="w-full bg-zinc-50 dark:bg-zinc-700 border border-zinc-200 dark:border-zinc-600 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none focus:border-blue-500 transition-colors">
                </div>

                <div>
                    <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">تکرار رمز عبور جدید</label>
                    <input type="password" name="confirm_password" required 
                        class="w-full bg-zinc-50 dark:bg-zinc-700 border border-zinc-200 dark:border-zinc-600 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none focus:border-blue-500 transition-colors">
                </div>

                <button type="submit"
                    class="w-full bg-zinc-900 dark:bg-white text-white dark:text-zinc-900 rounded-xl py-2.5 text-sm font-medium hover:opacity-90 active:scale-95 transition-all">
                    ذخیره رمز جدید
                </button>
            </form>
        </div>
    </div>
    <?= theme_toggle_script() ?>
</body>
</html>