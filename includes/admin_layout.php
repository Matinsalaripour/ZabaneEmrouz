<?php
// Shared, opt-in layout for administrator-facing pages.
require_once __DIR__ . '/../config.php';

function ze_admin_icon(string $name): string
{
    $paths = [
        'dashboard' => '<path d="m3 10 9-7 9 7v10a1 1 0 0 1-1 1h-5v-6H9v6H4a1 1 0 0 1-1-1z"/>',
        'school' => '<path d="M3 21h18M5 21V5a2 2 0 0 1 2-2h10a2 2 0 0 1 2 2v16M9 7h2m2 0h2M9 11h2m2 0h2M9 15h2m2 0h2"/>',
        'people' => '<path d="M16 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2m6-10a4 4 0 1 0 0-8 4 4 0 0 0 0 8zm7-7.5a4 4 0 0 1 0 7.8M20 21v-2a4 4 0 0 0-3-3.87"/>',
        'calendar' => '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 10h18m-13 5 2 2 4-4"/>',
        'check' => '<path d="m5 12 4 4L19 6"/><circle cx="12" cy="12" r="9"/>',
        'clock' => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
        'message' => '<path d="M21 11.5a8.4 8.4 0 0 1-.9 3.8 8.5 8.5 0 0 1-7.6 4.7 8.4 8.4 0 0 1-3.8-.9L3 21l1.9-5.7a8.4 8.4 0 0 1-.9-3.8A8.5 8.5 0 0 1 8.7 3.9a8.4 8.4 0 0 1 3.8-.9h.5a8.5 8.5 0 0 1 8 8z"/>',
        'chat' => '<path d="M21 11.5a8.5 8.5 0 0 1-8.5 8.5H4l1.7-4.1A8.5 8.5 0 1 1 21 11.5z"/><path d="M8 11h.01M12 11h.01M16 11h.01"/>',
        'book' => '<path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"/>',
        'chart' => '<path d="M3 3v18h18M8 16v-4m5 4V7m5 9v-7"/>',
        'wallet' => '<rect x="3" y="5" width="18" height="15" rx="2"/><path d="M3 9h18m-5 5h.01M7 5V3h12"/>',
        'phone' => '<path d="M22 16.9v3a2 2 0 0 1-2.2 2A19.8 19.8 0 0 1 11.2 19a19.4 19.4 0 0 1-6-6 19.8 19.8 0 0 1-2.9-8.7A2 2 0 0 1 4.3 2h3a2 2 0 0 1 2 1.7l.5 2.8a2 2 0 0 1-.6 1.7L8 9.4a16 16 0 0 0 6 6l1.2-1.2a2 2 0 0 1 1.7-.6l2.8.5a2 2 0 0 1 1.7 1.8z"/>',
        'settings' => '<circle cx="12" cy="12" r="3"/><path d="m19.4 15 .1.1a1.7 1.7 0 0 1-2.4 2.4l-.1-.1a1.7 1.7 0 0 0-2.9 1.2v.2a1.7 1.7 0 0 1-3.4 0v-.2a1.7 1.7 0 0 0-2.9-1.2l-.1.1a1.7 1.7 0 0 1-2.4-2.4l.1-.1a1.7 1.7 0 0 0-1.2-2.9H4a1.7 1.7 0 0 1 0-3.4h.2a1.7 1.7 0 0 0 1.2-2.9l-.1-.1a1.7 1.7 0 0 1 2.4-2.4l.1.1a1.7 1.7 0 0 0 2.9-1.2V2a1.7 1.7 0 0 1 3.4 0v.2a1.7 1.7 0 0 0 2.9 1.2l.1-.1a1.7 1.7 0 0 1 2.4 2.4l-.1.1a1.7 1.7 0 0 0 1.2 2.9h.2a1.7 1.7 0 0 1 0 3.4h-.2a1.7 1.7 0 0 0-1.2 2.9z"/>',
        'search' => '<circle cx="11" cy="11" r="7"/><path d="m20 20-4-4"/>',
        'printer' => '<path d="M6 9V2h12v7"/><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><path d="M6 14h12v8H6z"/><path d="M18 12h.01"/>',
        'bell' => '<path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9m-8 13h4"/>',
        'chevron' => '<path d="m9 18 6-6-6-6"/>',
        'menu' => '<path d="M4 6h16M4 12h16M4 18h16"/>',
        'collapse' => '<path d="m15 18-6-6 6-6"/>',
        'logout' => '<path d="M10 17l5-5-5-5m5 5H3m9-9h6a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-6"/>',
        'lock' => '<rect x="4" y="10" width="16" height="11" rx="2"/><path d="M8 10V7a4 4 0 1 1 8 0v3"/>',
        'fingerprint' => '<path d="M12 11a2 2 0 0 0-2 2c0 3-.5 5.5-1.5 7.5M14 13c0 2.5-.3 4.8-.9 7m-6-2A18 18 0 0 0 9 13a3 3 0 0 1 6 0c0 1.3-.1 2.7-.3 4m3.3 1A23 23 0 0 0 19 13a7 7 0 0 0-14 0c0 1-.1 2-.3 3M3 13a9 9 0 0 1 18 0"/>',
        'info' => '<circle cx="12" cy="12" r="9"/><path d="M12 11v5m0-8h.01"/>',
        'close' => '<path d="m18 6-12 12M6 6l12 12"/>',
    ];
    $path = $paths[$name] ?? $paths['info'];
    return '<svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">' . $path . '</svg>';
}

function ze_admin_navigation(): array
{
    $secretary = is_secretary();
    $groups = [
        'عمومی' => [
            ['title' => 'داشبورد', 'href' => $secretary ? '../secretary/dashboard.php' : 'dashboard.php', 'icon' => 'dashboard', 'roles' => ['admin', 'secretary']],
        ],
        'آموزشگاه' => [
            ['title' => 'کلاس‌ها', 'href' => 'classes.php', 'icon' => 'school', 'roles' => ['admin', 'secretary']],
            ['title' => 'کلاس مجازی', 'href' => 'virtual_classes.php', 'icon' => 'check'],
            ['title' => 'ویدیوهای آموزشی', 'href' => 'educational_videos.php', 'icon' => 'message'],
            ['title' => 'دانش‌آموزان', 'href' => 'students.php', 'icon' => 'people', 'roles' => ['admin', 'secretary']],
            ['title' => 'معلمان', 'href' => 'teachers.php', 'icon' => 'people'],
            ['title' => 'سال و ترم', 'href' => 'academic_years.php', 'icon' => 'calendar'],
            ['title' => 'حضور و غیاب', 'href' => 'attendance_overview.php', 'icon' => 'check', 'roles' => ['admin', 'secretary']],
            ['title' => 'غیبت و تأخیر امروز', 'href' => 'attendance_today.php', 'icon' => 'clock', 'roles' => ['admin', 'secretary']],
            ['title' => 'حضور و غیاب معلمان', 'href' => 'teacher_attendance.php', 'icon' => 'clock', 'roles' => ['admin', 'secretary']],
            ['title' => 'تأیید نمرات', 'href' => 'scores_approval.php', 'icon' => 'check'],
            ['title' => 'مدیریت منشی‌ها', 'href' => 'secretaries.php', 'icon' => 'people'],
        ],
        'ارتباطات' => [
            ['title' => 'پیام‌ها', 'href' => 'messages.php', 'icon' => 'chat'],
            ['title' => 'تاریخچه پیامک', 'href' => 'sms_history.php', 'icon' => 'message', 'roles' => ['admin', 'secretary']],
            ['title' => 'ارسال پیامک به اولیا', 'href' => 'sms_parents.php', 'icon' => 'phone'],
            ['title' => 'ارسال پیامک به معلمان', 'href' => 'sms_teacher.php', 'icon' => 'phone'],
            ['title' => 'قالب‌های پیامک', 'href' => 'sms_templates.php', 'icon' => 'message'],
            ['title' => 'گیرندگان پیامک امتحان', 'href' => 'exam_sms_recipients.php', 'icon' => 'phone'],
            ['title' => 'مشاوره اختصاصی', 'href' => 'counseling.php', 'icon' => 'chat'],
            ['title' => 'دفترچه تماس', 'href' => 'contacts.php', 'icon' => 'phone', 'roles' => ['admin', 'secretary']],
            ['title' => 'دفترچه معلمان', 'href' => 'teacher_contacts.php', 'icon' => 'phone', 'roles' => ['admin', 'secretary']],
            ['title' => 'اعلام امتحان', 'href' => 'exams.php', 'icon' => 'calendar'],
            ['title' => 'کنسلی کلاس', 'href' => 'cancellations.php', 'icon' => 'calendar'],
            ['title' => 'لینک گروه‌های شاد', 'href' => 'shad_links.php', 'icon' => 'chat'],
        ],
        'امور مالی' => [
            ['title' => 'شهریه و حسابداری', 'href' => 'tuitions.php', 'icon' => 'wallet', 'roles' => ['admin', 'secretary']],
            ['title' => 'ثبت هزینه', 'href' => 'charges.php', 'icon' => 'wallet', 'roles' => ['admin', 'secretary']],
            ['title' => 'انواع هزینه', 'href' => 'fee_types.php', 'icon' => 'wallet', 'roles' => ['admin', 'secretary']],
            ['title' => 'هزینه‌های آموزشگاه', 'href' => 'expenses.php', 'icon' => 'wallet'],
            ['title' => 'حقوق معلمان', 'href' => 'salaries.php', 'icon' => 'wallet'],
            ['title' => 'تخفیف‌های دانش‌آموزان', 'href' => 'student_discounts.php', 'icon' => 'info'],
            ['title' => 'تخفیف‌های کتاب', 'href' => 'book_discounts.php', 'icon' => 'book'],
            ['title' => 'تخفیف‌ها', 'href' => 'discounts.php', 'icon' => 'info'],
            ['title' => 'گزارش صندوق', 'href' => 'cash_register.php', 'icon' => 'chart', 'roles' => ['admin', 'secretary']],
            ['title' => 'جستجوی حسابداری', 'href' => 'accounting_search.php', 'icon' => 'search', 'roles' => ['admin', 'secretary']],
            ['title' => 'بدهکاران', 'href' => 'high_balance_debtors.php', 'icon' => 'info', 'roles' => ['admin', 'secretary']],
            ['title' => 'بدهکاران انصرافی', 'href' => 'withdrawn_debtors.php', 'icon' => 'people', 'roles' => ['admin', 'secretary']],
            ['title' => 'گزارش‌های مالی', 'href' => 'financial_reports.php', 'icon' => 'chart'],
            ['title' => 'بک‌آپ حسابداری', 'href' => 'backup.php', 'icon' => 'info'],
        ],
        'امکانات آموزشی' => [
            ['title' => 'کتاب‌ها', 'href' => 'books.php', 'icon' => 'book'],
            ['title' => 'آزمون تستی', 'href' => 'quiz.php', 'icon' => 'check'],
            ['title' => 'جعبه لایتنر', 'href' => 'leitner.php', 'icon' => 'book'],
            ['title' => 'پادکست', 'href' => 'podcast.php', 'icon' => 'message'],
            ['title' => 'پادکست پلاس', 'href' => 'podcast_plus.php', 'icon' => 'message'],
            ['title' => 'رتبه‌بندی کاربران', 'href' => 'class_ranking.php', 'icon' => 'chart'],
            ['title' => 'برترین‌های کلاس', 'href' => 'class_toppers.php', 'icon' => 'chart'],
            ['title' => 'فعالیت دانش‌آموزان', 'href' => 'student_activity.php', 'icon' => 'people'],
            ['title' => 'سوالات نظرسنجی', 'href' => 'survey_questions.php', 'icon' => 'info'],
            ['title' => 'گزارش نظرسنجی', 'href' => 'survey_reports.php', 'icon' => 'chart'],
            ['title' => 'گزارش‌ها', 'href' => 'reports.php', 'icon' => 'chart'],
            ['title' => 'گزارشات پیشرفته', 'href' => 'advanced_reports.php', 'icon' => 'chart'],
            ['title' => 'درباره ما', 'href' => 'about.php', 'icon' => 'info'],
            ['title' => 'چیدمان پنل اولیا', 'href' => 'icons.php', 'icon' => 'settings'],
        ],
    ];

    $role = current_user()['role'] ?? '';
    foreach ($groups as $groupTitle => $items) {
        $groups[$groupTitle] = array_values(array_filter($items, static function (array $item) use ($role): bool {
            return in_array($role, $item['roles'] ?? ['admin'], true);
        }));
    }

    return $groups;
}

function ze_admin_page_header(string $title, string $description = ''): void
{
    echo '<header class="ze-page-heading"><div>';
    echo '<h1>' . e($title) . '</h1>';
    if ($description !== '') {
        echo '<p>' . e($description) . '</p>';
    }
    echo '</div></header>';
}

function ze_admin_card_start(string $title = '', string $description = ''): void
{
    echo '<section class="ze-card">';
    if ($title !== '' || $description !== '') {
        echo '<div class="ze-card-heading">';
        if ($title !== '') {
            echo '<h2>' . e($title) . '</h2>';
        }
        if ($description !== '') {
            echo '<p>' . e($description) . '</p>';
        }
        echo '</div>';
    }
    echo '<div class="ze-card-body">';
}

function ze_admin_card_end(): void
{
    echo '</div></section>';
}

function ze_admin_badge(string $label, string $variant = 'info'): string
{
    $allowed = ['success', 'warning', 'danger', 'info', 'neutral'];
    if (!in_array($variant, $allowed, true)) {
        $variant = 'info';
    }
    return '<span class="ze-badge ze-badge--' . $variant . '">' . e($label) . '</span>';
}

function ze_admin_alert(string $message, string $variant = 'info'): string
{
    $allowed = ['success', 'warning', 'danger', 'info'];
    if (!in_array($variant, $allowed, true)) {
        $variant = 'info';
    }
    return '<div class="ze-alert ze-alert--' . $variant . '" role="status">' . ze_admin_icon('info') . '<span>' . e($message) . '</span></div>';
}

function ze_admin_button(string $label, string $variant = 'primary', string $type = 'button'): string
{
    $allowedVariants = ['primary', 'secondary', 'ghost', 'danger'];
    $allowedTypes = ['button', 'submit', 'reset'];
    if (!in_array($variant, $allowedVariants, true)) {
        $variant = 'primary';
    }
    if (!in_array($type, $allowedTypes, true)) {
        $type = 'button';
    }
    return '<button type="' . $type . '" class="ze-button ze-button--' . $variant . '">' . e($label) . '</button>';
}

function ze_admin_layout_start(string $title, string $activePage = '', array $breadcrumbs = [], string $description = ''): void
{
    $settings = get_settings();
    $appName = $settings['app_name'] ?? 'زبان امروز';
    $logo = $settings['app_logo'] ?? '';
    $user = current_user() ?? [];
    $role = $user['role'] ?? '';
    $userName = $user['full_name'] ?? 'کاربر';
    $isSecretary = $role === 'secretary';
    $searchTarget = $isSecretary ? 'students.php' : 'search.php';
    $navigation = ze_admin_navigation();
    $dashboardHref = $isSecretary ? '../secretary/dashboard.php' : 'dashboard.php';
    preg_match('/^./u', (string)$userName, $initialMatch);
    $initials = $initialMatch[0] ?? '؟';
    ?>
<!doctype html>
<html lang="fa" dir="rtl" class="<?= e(html_theme_class()) ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="theme-color" content="#f5f6fb">
    <title><?= e($title) ?> | <?= e($appName) ?></title>
    <link rel="manifest" href="<?= BASE_URL ?>/manifest.php">
    <link rel="stylesheet" href="../assets/css/style.css">
    <link rel="stylesheet" href="../assets/css/admin-design-system.css?v=<?= (int)filemtime(__DIR__ . '/../assets/css/admin-design-system.css') ?>">
</head>
<body class="ze-admin-page">
<div class="ze-admin" data-ze-admin>
    <button class="ze-drawer-backdrop" type="button" data-drawer-close aria-label="بستن منو"></button>
    <aside class="ze-sidebar" id="admin-sidebar" aria-label="ناوبری مدیریت">
        <a class="ze-brand" href="<?= e($dashboardHref) ?>">
            <?php if ($logo !== ''): ?>
                <img class="ze-brand-logo" src="../<?= e(ltrim($logo, '/')) ?>" alt="">
            <?php else: ?>
                <span class="ze-brand-mark" aria-hidden="true">ز</span>
            <?php endif; ?>
            <span class="ze-brand-copy"><strong><?= e($appName) ?></strong><small>مدیریت آموزشگاه</small></span>
        </a>
        <form class="ze-drawer-search" action="<?= e($searchTarget) ?>" method="get" role="search">
            <?= ze_admin_icon('search') ?>
            <input type="search" name="q" placeholder="جستجوی دانش‌آموز یا کلاس…" aria-label="جستجوی دانش‌آموز یا کلاس">
        </form>
        <nav class="ze-side-nav">
            <?php foreach ($navigation as $groupTitle => $items): ?>
                <?php if (!$items) { continue; } ?>
                <section class="ze-nav-group" aria-label="<?= e($groupTitle) ?>">
                    <h2><?= e($groupTitle) ?></h2>
                    <?php foreach ($items as $item): ?>
                        <?php $route = basename((string)parse_url($item['href'], PHP_URL_PATH)); ?>
                        <a class="ze-nav-link<?= $activePage === $route ? ' is-active' : '' ?>"
                           href="<?= e($item['href']) ?>"
                           <?= $activePage === $route ? 'aria-current="page"' : '' ?>
                           title="<?= e($item['title']) ?>">
                            <?= ze_admin_icon($item['icon']) ?>
                            <span><?= e($item['title']) ?></span>
                            <span class="ze-nav-active-mark" aria-hidden="true"></span>
                        </a>
                    <?php endforeach; ?>
                </section>
            <?php endforeach; ?>
            <section class="ze-nav-group ze-nav-group--footer" aria-label="حساب کاربری">
                <h2>حساب کاربری</h2>
                <?php if (!$isSecretary): ?>
                    <a class="ze-nav-link<?= $activePage === 'settings.php' ? ' is-active' : '' ?>" href="settings.php" <?= $activePage === 'settings.php' ? 'aria-current="page"' : '' ?>>
                        <?= ze_admin_icon('settings') ?><span>تنظیمات پنل</span><span class="ze-nav-active-mark" aria-hidden="true"></span>
                    </a>
                <?php endif; ?>
                <a class="ze-nav-link<?= $activePage === 'password.php' ? ' is-active' : '' ?>" href="password.php" <?= $activePage === 'password.php' ? 'aria-current="page"' : '' ?>>
                    <?= ze_admin_icon('lock') ?><span>تغییر رمز عبور</span><span class="ze-nav-active-mark" aria-hidden="true"></span>
                </a>
                <a class="ze-nav-link" href="../fingerprint.php">
                    <?= ze_admin_icon('fingerprint') ?><span>ورود با اثر انگشت</span><span class="ze-nav-active-mark" aria-hidden="true"></span>
                </a>
                <a class="ze-nav-link ze-nav-link--logout" href="../logout.php">
                    <?= ze_admin_icon('logout') ?><span>خروج از حساب</span><span class="ze-nav-active-mark" aria-hidden="true"></span>
                </a>
            </section>
        </nav>
        <div class="ze-sidebar-foot"><span class="ze-online-dot"></span><span>سامانه فعال است</span></div>
    </aside>

    <div class="ze-main">
        <header class="ze-topbar">
            <div class="ze-topbar-leading">
                <button class="ze-icon-button ze-mobile-menu-button" type="button" data-drawer-open aria-controls="admin-sidebar" aria-expanded="false" aria-label="باز کردن منو">
                    <?= ze_admin_icon('menu') ?>
                </button>
                <button class="ze-icon-button ze-collapse-button" type="button" data-sidebar-toggle aria-label="جمع کردن منو" aria-pressed="false">
                    <?= ze_admin_icon('collapse') ?>
                </button>
                <a class="ze-mobile-brand" href="<?= e($dashboardHref) ?>">
                    <span class="ze-brand-mark" aria-hidden="true">ز</span><strong><?= e($appName) ?></strong>
                </a>
                <form class="ze-global-search" action="<?= e($searchTarget) ?>" method="get" role="search">
                    <?= ze_admin_icon('search') ?>
                    <input type="search" name="q" placeholder="جستجوی دانش‌آموز یا کلاس…" aria-label="جستجوی دانش‌آموز یا کلاس">
                    <kbd>/</kbd>
                </form>
            </div>
            <div class="ze-topbar-actions">
                <button class="ze-icon-button" type="button" onclick="toggleTheme()" aria-label="تغییر پوسته روشن یا تاریک" title="تغییر پوسته">
                    <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                        <circle cx="12" cy="12" r="4"></circle><path d="M12 2v2m0 16v2M4.93 4.93l1.42 1.42m11.3 11.3 1.42 1.42M2 12h2m16 0h2M4.93 19.07l1.42-1.42m11.3-11.3 1.42-1.42"></path>
                    </svg>
                </button>
                <details class="ze-dropdown">
                    <summary class="ze-icon-button" aria-label="اعلان‌ها"><?= ze_admin_icon('bell') ?><span class="ze-notification-indicator"></span></summary>
                    <div class="ze-dropdown-panel ze-notification-panel">
                        <strong>دسترسی‌های سریع</strong>
                        <a href="attendance_today.php"><?= ze_admin_icon('clock') ?><span>غیبت و تأخیر امروز</span></a>
                        <?php if (!$isSecretary): ?><a href="counseling.php"><?= ze_admin_icon('chat') ?><span>پیام‌های مشاوره</span></a><?php endif; ?>
                        <a href="sms_history.php"><?= ze_admin_icon('message') ?><span>تاریخچه پیامک</span></a>
                    </div>
                </details>
                <details class="ze-dropdown ze-profile-dropdown">
                    <summary class="ze-profile-trigger">
                        <span class="ze-avatar"><?= e($initials) ?></span>
                        <span class="ze-profile-copy"><strong><?= e($userName) ?></strong><small><?= $isSecretary ? 'منشی آموزشگاه' : 'مدیر سیستم' ?></small></span>
                        <?= ze_admin_icon('chevron') ?>
                    </summary>
                    <div class="ze-dropdown-panel ze-profile-panel">
                        <a href="password.php"><?= ze_admin_icon('lock') ?><span>تغییر رمز عبور</span></a>
                        <a href="../fingerprint.php"><?= ze_admin_icon('fingerprint') ?><span>تنظیم اثر انگشت</span></a>
                        <a href="../logout.php"><?= ze_admin_icon('logout') ?><span>خروج از حساب</span></a>
                    </div>
                </details>
            </div>
        </header>
        <main class="ze-content" id="main-content">
            <nav class="ze-breadcrumbs" aria-label="مسیر صفحه">
                <a href="<?= e($dashboardHref) ?>">مدیریت</a>
                <?php foreach ($breadcrumbs as $crumb): ?>
                    <span aria-hidden="true">/</span>
                    <?php if (!empty($crumb['href'])): ?>
                        <a href="<?= e((string)$crumb['href']) ?>"><?= e((string)($crumb['label'] ?? '')) ?></a>
                    <?php else: ?>
                        <span aria-current="page"><?= e((string)($crumb['label'] ?? '')) ?></span>
                    <?php endif; ?>
                <?php endforeach; ?>
                <?php if (!$breadcrumbs): ?><span aria-hidden="true">/</span><span aria-current="page"><?= e($title) ?></span><?php endif; ?>
            </nav>
            <?php ze_admin_page_header($title, $description); ?>
<?php
}

function ze_admin_layout_end(): void
{
    ?>
        </main>
        <nav class="ze-mobile-bottom-nav" aria-label="میانبرهای موبایل">
            <a href="<?= e(is_secretary() ? '../secretary/dashboard.php' : 'dashboard.php') ?>"><?= ze_admin_icon('dashboard') ?><span>خانه</span></a>
            <a href="classes.php"><?= ze_admin_icon('school') ?><span>کلاس‌ها</span></a>
            <a href="students.php"><?= ze_admin_icon('people') ?><span>دانش‌آموزان</span></a>
            <button type="button" data-drawer-open aria-controls="admin-sidebar" aria-expanded="false"><?= ze_admin_icon('menu') ?><span>همه بخش‌ها</span></button>
        </nav>
    </div>
    <div class="ze-toast-region" aria-live="polite" aria-atomic="false"></div>
    <script src="../assets/js/admin-layout.js" defer></script>
    <?= theme_toggle_script() ?>
</body>
</html>
<?php
}
