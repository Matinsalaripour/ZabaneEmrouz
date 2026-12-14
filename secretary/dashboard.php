<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/cancellations.php';
require_once __DIR__ . '/../includes/educational_features.php';
require_role(['secretary']);

$settings = get_settings();
$appName  = $settings['app_name'] ?? 'آموزشگاه زبان';
$appLogo  = $settings['app_logo'] ?? null;
$user     = current_user();
$virtualClassUnlocked = virtual_class_user_has_unlocked($pdo, 'secretary', (int)$user['id']);

$totalStudents = (int)$pdo->query("SELECT COUNT(*) c FROM students WHERE is_active = 1")->fetch()['c'];
$totalClasses  = (int)$pdo->query("SELECT COUNT(*) c FROM classes WHERE is_active = 1")->fetch()['c'];
$cancellationNoticesHtml = cancel_staff_notices_html($pdo);
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" class="<?= html_theme_class() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>داشبورد منشی | <?= e($appName) ?></title>
    <link rel="manifest" href="<?= BASE_URL ?>/manifest.php">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <link rel="apple-touch-icon" href="<?= BASE_URL ?>/assets/images/icon-192.png">
    <meta name="theme-color" content="#18181b">
    <link href="../assets/css/style.css" rel="stylesheet">
    <script src="../assets/js/tailwind.js"></script>
    <script>tailwind.config = { darkMode: 'class' };</script>
</head>
<body class="bg-zinc-100 dark:bg-zinc-950">
    <div class="max-w-md mx-auto min-h-screen bg-white dark:bg-zinc-900 pb-24">

        <!-- Header -->
        <header class="bg-gradient-to-b from-zinc-900 to-zinc-800 dark:from-zinc-950 dark:to-zinc-900 px-5 pt-12 pb-8">
            <div class="flex items-center justify-between mb-6">
                <div class="flex items-center gap-3">
                    <?php if ($appLogo): ?>
                        <img src="<?= '../'.e($appLogo) ?>" class="w-11 h-11 rounded-full object-cover" alt="logo">
                    <?php else: ?>
                        <div class="w-11 h-11 rounded-full bg-gradient-to-br from-blue-500 to-violet-600 flex items-center justify-center text-white text-sm font-medium">
                            <?= e(mb_substr($appName, 0, 2)) ?>
                        </div>
                    <?php endif; ?>
                    <div>
                        <p class="text-white text-sm font-medium"><?= e($user['full_name']) ?></p>
                        <p class="text-zinc-400 text-[11px]">منشی</p>
                    </div>
                </div>
                <a href="../logout.php" class="text-zinc-400">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1"/></svg>
                </a>
            </div>

            <div class="grid grid-cols-2 gap-3">
                <div class="bg-white/10 rounded-2xl p-3 text-center">
                    <p class="text-white text-lg font-bold"><?= $totalStudents ?></p>
                    <p class="text-zinc-400 text-[10px] mt-0.5">دانش‌آموز فعال</p>
                </div>
                <div class="bg-white/10 rounded-2xl p-3 text-center">
                    <p class="text-white text-lg font-bold"><?= $totalClasses ?></p>
                    <p class="text-zinc-400 text-[10px] mt-0.5">کلاس فعال</p>
                </div>
            </div>
        </header>

        <?= $cancellationNoticesHtml ?>

        <!-- منوی دسترسی‌ها -->
        <div class="px-5 pt-6 grid grid-cols-2 gap-3">

            <a href="../admin/students.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-blue-500 transition-all active:scale-95">
                <div class="w-12 h-12 rounded-xl bg-blue-500 flex items-center justify-center">
                    <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4.354a4 4 0 110 5.292M15 21H3v-1a6 6 0 0112 0v1zm0 0h6v-1a6 6 0 00-9-5.197M13 7a4 4 0 11-8 0 4 4 0 018 0z"/></svg>
                </div>
                <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">دانش‌آموزان</span>
            </a>

            <a href="../admin/classes.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-violet-500 transition-all active:scale-95">
                <div class="w-12 h-12 rounded-xl bg-violet-500 flex items-center justify-center">
                    <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 21V5a2 2 0 00-2-2H7a2 2 0 00-2 2v16m14 0h2M5 21H3m16 0h-5m-4 0H5m6-14h2m-2 4h2m-6-4h.01M9 11h.01"/></svg>
                </div>
                <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">اعضای کلاس‌ها</span>
            </a>

            <a href="../admin/attendance_overview.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-orange-500 transition-all active:scale-95">
                <div class="w-12 h-12 rounded-xl bg-orange-500 flex items-center justify-center">
                    <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                </div>
                <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">حضور و غیاب</span>
            </a>

            <a href="../admin/teacher_attendance.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-cyan-500 transition-all active:scale-95">
                <div class="w-12 h-12 rounded-xl bg-cyan-500 flex items-center justify-center">
                    <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z"/></svg>
                </div>
                <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">حضور و غیاب معلمان</span>
            </a>

            <a href="../admin/contacts.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-emerald-500 transition-all active:scale-95">
                <div class="w-12 h-12 rounded-xl bg-emerald-500 flex items-center justify-center">
                    <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 5a2 2 0 012-2h3.28a1 1 0 01.948.684l1.498 4.493a1 1 0 01-.502 1.21l-2.257 1.13a11.042 11.042 0 005.516 5.516l1.13-2.257a1 1 0 011.21-.502l4.493 1.498a1 1 0 01.684.949V19a2 2 0 01-2 2h-1C9.716 21 3 14.284 3 6V5z"/></svg>
                </div>
                <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">دفترچه تماس</span>
            </a>

            <a href="../admin/teacher_contacts.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-emerald-600 transition-all active:scale-95">
                <div class="w-12 h-12 rounded-xl bg-emerald-600 flex items-center justify-center">
                    <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 14l9-5-9-5-9 5 9 5z"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 14l6.16-3.422A12.083 12.083 0 0121 15.5v.5a12.083 12.083 0 01-2.84 4.922L12 14z"/></svg>
                </div>
                <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">دفترچه تلفن معلمان</span>
            </a>

            <a href="../admin/tuitions.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-lime-500 transition-all active:scale-95">
                <div class="w-12 h-12 rounded-xl bg-lime-600 flex items-center justify-center">
                    <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 9V7a4 4 0 00-8 0v2M5 9h14l1 11H4L5 9z"/></svg>
                </div>
                <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">حسابداری و شهریه</span>
            </a>

            <a href="exams.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-blue-500 transition-all active:scale-95">
    <div class="w-12 h-12 rounded-xl bg-blue-500 flex items-center justify-center">
        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/></svg>
    </div>
    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">اعلام امتحان</span>
</a>
<a href="cancellations.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-red-500 transition-all active:scale-95">
    <div class="w-12 h-12 rounded-xl bg-red-500 flex items-center justify-center">
        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z"/></svg>
    </div>
    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">اعلام کنسلی کلاس</span>
</a>
<a href="counseling.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-pink-500 transition-all active:scale-95">
    <div class="w-12 h-12 rounded-xl bg-pink-500 flex items-center justify-center">
        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 10h.01M12 10h.01M16 10h.01M9 16H5a2 2 0 01-2-2V6a2 2 0 012-2h14a2 2 0 012 2v8a2 2 0 01-2 2h-5l-5 5v-5z"/></svg>
    </div>
    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">مشاوره اختصاصی</span>
</a>
<a href="../fingerprint.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-indigo-500 transition-all active:scale-95">
    <div class="w-12 h-12 rounded-xl bg-indigo-500 flex items-center justify-center">
        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 11c0 3.517-1.009 6.799-2.753 9.571m-3.44-2.04l.054-.09A13.916 13.916 0 008 11a4 4 0 118 0c0 1.017-.07 2.019-.203 3m-2.118 6.844A21.88 21.88 0 0015.171 17m3.839 1.132c.645-2.266.99-4.659.99-7.132A8 8 0 008 4.07M3 15.364c.64-1.319 1-2.8 1-4.364 0-1.457.39-2.823 1.07-4"/></svg>
    </div>
    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">ورود با اثر انگشت</span>
</a>
<a data-virtual-class-entry data-virtual-locked="<?= $virtualClassUnlocked ? '0' : '1' ?>" href="../parent/virtual_class.php" class="bg-gradient-to-br from-emerald-100 via-green-50 to-teal-100 dark:from-emerald-900/60 dark:via-zinc-900 dark:to-teal-900/50 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-emerald-200 dark:border-emerald-800 hover:border-green-500 transition-all active:scale-95 shadow-sm shadow-emerald-500/10">
    <div class="relative w-12 h-12 rounded-xl bg-gradient-to-br from-emerald-400 to-teal-600 flex items-center justify-center shadow-md shadow-emerald-500/20">
        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 10l4.5 2.25L15 14.5v-4.5zm-11 8V6m0 12h7m-7-6h7m0-6h7a2 2 0 012 2v8a2 2 0 01-2 2h-7V6z"/></svg>
        <?= virtual_class_lock_badge(!$virtualClassUnlocked) ?>
    </div>
    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">کلاس مجازی</span>
</a>
<a href="../parent/educational_videos.php" class="bg-gradient-to-br from-fuchsia-100 via-pink-50 to-violet-100 dark:from-fuchsia-900/50 dark:via-zinc-900 dark:to-violet-900/50 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-fuchsia-200 dark:border-fuchsia-800 hover:border-fuchsia-500 transition-all active:scale-95 shadow-sm shadow-fuchsia-500/10">
    <div class="w-12 h-12 rounded-xl bg-fuchsia-500 flex items-center justify-center">
        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><rect x="3" y="5" width="18" height="14" rx="3"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 9l5 3-5 3V9z"/></svg>
    </div>
    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">ویدیوهای آموزشی</span>
</a>
<a href="../admin/password.php" class="col-span-2 bg-white dark:bg-zinc-800 rounded-2xl p-4 flex items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-sky-500 transition-all active:scale-95">
                <div class="w-9 h-9 rounded-xl bg-sky-500 flex items-center justify-center shrink-0">
                    <svg class="w-4.5 h-4.5 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z"/></svg>
                </div>
                <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">تغییر رمز عبور</span>
            </a>
        </div>
    </div>
    <?= theme_toggle_script() ?>
    <?= virtual_class_ui_assets() ?>
</body>
</html>
