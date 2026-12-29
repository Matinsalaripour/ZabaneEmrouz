<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/cancellations.php';
require_once __DIR__ . '/../includes/educational_features.php';
require_role(['secretary']);

$settings = get_settings();
$appName  = $settings['app_name'] ?? 'آموزشگاه زبان';
$appLogo  = $settings['app_logo'] ?? null;
$appLogoPath = is_string($appLogo) && $appLogo !== '' && is_file(__DIR__ . '/../' . $appLogo)
    ? $appLogo
    : 'assets/images/icon-192.png';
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
    <link href="../assets/css/secretary-portal.css?v=<?= (int)filemtime(__DIR__ . '/../assets/css/secretary-portal.css') ?>" rel="stylesheet">
</head>
<body class="secretary-portal-page secretary-home-page bg-zinc-100 dark:bg-zinc-950">
    <div class="secretary-home-shell max-w-md mx-auto min-h-screen bg-white dark:bg-zinc-900 pb-24">

        <header class="secretary-home-hero">
            <div class="sec-hero-top">
                <div class="sec-profile">
                    <img src="<?= '../'.e($appLogoPath) ?>" class="sec-profile-logo" alt="لوگوی <?= e($appName) ?>">
                    <div class="sec-profile-copy">
                        <span class="secretary-home-eyebrow"><?= e($appName) ?></span>
                        <h1>سلام، <?= e($user['full_name']) ?></h1>
                        <p>خوش آمدید به میز کار امروزتان</p>
                    </div>
                </div>
                <a href="../logout.php" class="secretary-logout" aria-label="خروج از حساب">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M10 17l5-5-5-5"/><path d="M15 12H3"/><path d="M12 3h5a2 2 0 012 2v14a2 2 0 01-2 2h-5"/></svg>
                </a>
            </div>

            <div class="sec-hero-message">
                <span class="sec-hero-spark" aria-hidden="true">✦</span>
                <p>همه‌چیز برای یک روز منظم و پربار آماده است.</p>
            </div>

            <div class="secretary-home-stats">
                <div class="secretary-home-stat secretary-stat--students">
                    <span class="sec-stat-icon" aria-hidden="true">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 00-4-4H8a4 4 0 00-4 4v2"/><circle cx="10" cy="7" r="4"/><path d="M20 21v-2a4 4 0 00-3-3.87M16 3.13a4 4 0 010 7.75"/></svg>
                    </span>
                    <span class="sec-stat-copy"><strong><?= ui_fa_digits((string)$totalStudents) ?></strong><small>دانش‌آموز فعال</small></span>
                    <span class="sec-stat-decoration" aria-hidden="true">+</span>
                </div>
                <div class="secretary-home-stat secretary-stat--classes">
                    <span class="sec-stat-icon" aria-hidden="true">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M4 19.5A2.5 2.5 0 016.5 17H20"/><path d="M6.5 2H20v20H6.5A2.5 2.5 0 014 19.5v-15A2.5 2.5 0 016.5 2z"/><path d="M8 7h8m-8 4h5"/></svg>
                    </span>
                    <span class="sec-stat-copy"><strong><?= ui_fa_digits((string)$totalClasses) ?></strong><small>کلاس فعال</small></span>
                    <span class="sec-stat-decoration" aria-hidden="true">✦</span>
                </div>
            </div>
        </header>

        <?= $cancellationNoticesHtml ?>

        <main class="sec-dashboard-main">
            <div class="sec-dashboard-heading">
                <div>
                    <span class="sec-section-kicker">همه‌چیز دم دست شماست</span>
                    <h2>از کجا شروع کنیم؟</h2>
                    <p>یک میان‌بر انتخاب کنید و سریع به کارتان برسید.</p>
                </div>
                <span class="sec-dashboard-count"><b>۱۳</b><small>میان‌بر</small></span>
            </div>

            <section class="secretary-shortcuts" aria-label="دسترسی‌های منشی">
                <a href="../admin/students.php" class="sec-tile sec-tile--students sec-tile--featured">
                    <span class="sec-tile-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 00-4-4H8a4 4 0 00-4 4v2"/><circle cx="10" cy="7" r="4"/><path d="M20 21v-2a4 4 0 00-3-3.87M16 3.13a4 4 0 010 7.75"/></svg></span>
                    <span class="sec-tile-copy"><strong>دانش‌آموزان</strong><small>پرونده‌ها و وضعیت آموزشی را ببینید</small></span>
                    <span class="sec-tile-arrow" aria-hidden="true">←</span>
                    <span class="sec-tile-number"><?= ui_fa_digits((string)$totalStudents) ?> نفر</span>
                </a>
                <a href="../admin/classes.php" class="sec-tile sec-tile--classes">
                    <span class="sec-tile-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M4 19.5A2.5 2.5 0 016.5 17H20"/><path d="M6.5 2H20v20H6.5A2.5 2.5 0 014 19.5v-15A2.5 2.5 0 016.5 2z"/><path d="M8 7h8m-8 4h5"/></svg></span>
                    <span class="sec-tile-copy"><strong>اعضای کلاس‌ها</strong><small>فهرست و ترکیب کلاس‌ها</small></span><span class="sec-tile-arrow" aria-hidden="true">←</span>
                </a>
                <a href="../admin/attendance_overview.php" class="sec-tile sec-tile--attendance">
                    <span class="sec-tile-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"/><path d="m8 12 2.5 2.5L16 9"/></svg></span>
                    <span class="sec-tile-copy"><strong>حضور و غیاب</strong><small>پیگیری وضعیت کلاس‌ها</small></span><span class="sec-tile-arrow" aria-hidden="true">←</span>
                </a>
                <a href="../admin/teacher_attendance.php" class="sec-tile sec-tile--teacher-attendance">
                    <span class="sec-tile-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="8" r="4"/><path d="M5 21a7 7 0 0114 0m-2-17 2 2 3-3"/></svg></span>
                    <span class="sec-tile-copy"><strong>حضور معلمان</strong><small>بررسی ورود و خروج همکاران</small></span><span class="sec-tile-arrow" aria-hidden="true">←</span>
                </a>
                <a href="exams.php" class="sec-tile sec-tile--exams">
                    <span class="sec-tile-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 00-2 2v16a2 2 0 002 2h12a2 2 0 002-2V8z"/><path d="M14 2v6h6M8 13h8m-8 4h8"/></svg></span>
                    <span class="sec-tile-copy"><strong>اعلام امتحان</strong><small>ثبت برنامه و محدودهٔ امتحان</small></span><span class="sec-tile-arrow" aria-hidden="true">←</span>
                </a>
                <a href="cancellations.php" class="sec-tile sec-tile--cancellations">
                    <span class="sec-tile-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M10.3 3.9 1.8 18a2 2 0 001.7 3h17a2 2 0 001.7-3L13.7 3.9a2 2 0 00-3.4 0z"/><path d="M12 9v4m0 4h.01"/></svg></span>
                    <span class="sec-tile-copy"><strong>کنسلی کلاس</strong><small>اطلاع‌رسانی تغییر برنامه</small></span><span class="sec-tile-arrow" aria-hidden="true">←</span>
                </a>
                <a href="counseling.php" class="sec-tile sec-tile--counseling">
                    <span class="sec-tile-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M21 11.5a8.4 8.4 0 01-.9 3.8 8.5 8.5 0 01-7.6 4.7 8.4 8.4 0 01-3.8-.9L3 21l1.9-5.7a8.4 8.4 0 01-.9-3.8 8.5 8.5 0 014.7-7.6 8.4 8.4 0 013.8-.9h.5a8.5 8.5 0 018 8v.5z"/></svg></span>
                    <span class="sec-tile-copy"><strong>مشاوره اختصاصی</strong><small>یادداشت و پیگیری آموزشی</small></span><span class="sec-tile-arrow" aria-hidden="true">←</span>
                </a>
                <a href="../admin/contacts.php" class="sec-tile sec-tile--contacts">
                    <span class="sec-tile-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M22 16.9v3a2 2 0 01-2.2 2 19.8 19.8 0 01-8.6-3.1 19.4 19.4 0 01-6-6 19.8 19.8 0 01-3.1-8.7A2 2 0 014.1 2h3a2 2 0 012 1.7l.5 3a2 2 0 01-.6 1.8L7.7 9.8a16 16 0 006 6l1.3-1.3a2 2 0 011.8-.6l3 .5a2 2 0 012.2 2.5z"/></svg></span>
                    <span class="sec-tile-copy"><strong>دفترچه تماس</strong><small>راه ارتباط با خانواده‌ها</small></span><span class="sec-tile-arrow" aria-hidden="true">←</span>
                </a>
                <a href="../admin/teacher_contacts.php" class="sec-tile sec-tile--teacher-contacts">
                    <span class="sec-tile-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M22 10v6M2 10l10-5 10 5-10 5z"/><path d="M6 12v5c3.3 3 8.7 3 12 0v-5"/></svg></span>
                    <span class="sec-tile-copy"><strong>دفتر معلمان</strong><small>شماره‌ها و اطلاعات همکاران</small></span><span class="sec-tile-arrow" aria-hidden="true">←</span>
                </a>
                <a href="../admin/tuitions.php" class="sec-tile sec-tile--tuition">
                    <span class="sec-tile-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="M3 10h18m-13 5h4"/></svg></span>
                    <span class="sec-tile-copy"><strong>شهریه و حسابداری</strong><small>دسترسی به امور مالی</small></span><span class="sec-tile-arrow" aria-hidden="true">←</span>
                </a>
                <a data-virtual-class-entry data-virtual-locked="<?= $virtualClassUnlocked ? '0' : '1' ?>" href="../parent/virtual_class.php" class="sec-tile sec-tile--virtual">
                    <span class="sec-tile-icon sec-tile-icon--virtual"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="5" width="13" height="14" rx="2"/><path d="m16 10 5-3v10l-5-3"/></svg><?= virtual_class_lock_badge(!$virtualClassUnlocked) ?></span>
                    <span class="sec-tile-copy"><strong>کلاس مجازی</strong><small>ورود به فضای کلاس آنلاین</small></span><span class="sec-tile-arrow" aria-hidden="true">←</span>
                </a>
                <a href="../fingerprint.php" class="sec-tile sec-tile--fingerprint">
                    <span class="sec-tile-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 11a2 2 0 00-2 2c0 2.2-.3 4.4-1 6.5M14 13c0 3-.3 5.2-1 7M6 13a6 6 0 0112 0c0 3.5-.4 6.1-1.3 8M4 13a8 8 0 0116 0M12 3a10 10 0 00-10 10"/></svg></span>
                    <span class="sec-tile-copy"><strong>ورود با اثر انگشت</strong><small>تنظیم ورود سریع و امن</small></span><span class="sec-tile-arrow" aria-hidden="true">←</span>
                </a>
                <a href="../admin/password.php" class="sec-tile sec-tile--password">
                    <span class="sec-tile-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0110 0v4m-5 5v2"/></svg></span>
                    <span class="sec-tile-copy"><strong>تغییر رمز عبور</strong><small>مدیریت امنیت حساب</small></span><span class="sec-tile-arrow" aria-hidden="true">←</span>
                </a>
            </section>

            <aside class="sec-dashboard-note">
                <span class="sec-note-icon" aria-hidden="true">✦</span>
                <div><strong>با خیال راحت پیش بروید</strong><p>ابزارهای پرکاربردتان همیشه همین‌جا در دسترس هستند.</p></div>
                <span class="sec-note-orbit" aria-hidden="true"></span>
            </aside>
        </main>
    </div>
    <?= theme_toggle_script() ?>
    <?= virtual_class_ui_assets() ?>
</body>
</html>
