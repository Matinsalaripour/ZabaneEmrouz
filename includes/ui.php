<?php
// =====================================================================
// includes/ui.php — قالب مشترک صفحه‌های جدید (هدر تیره، دکمه‌ی بازگشت، تم)
// برای صفحه‌هایی که داخل پوشه‌ی نقش‌ها (admin/teacher/secretary/parent) هستند.
// =====================================================================

function ui_page_start(string $title, string $backHref = 'dashboard.php', string $base = '../', bool $adminCss = false, string $headExtra = ''): void
{
    $settings = get_settings();
    $appName  = $settings['app_name'] ?? 'آموزشگاه زبان';
    $scriptName = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '');
    $teacherPortal = strpos($scriptName, '/teacher/') !== false;
    $secretaryPortal = strpos($scriptName, '/secretary/') !== false;
    $secretaryPage = $secretaryPortal ? basename($scriptName, '.php') : '';
    $secretaryPageCopy = [
        'cancellations' => 'تغییر برنامه را شفاف و به‌موقع با خانواده‌ها به اشتراک بگذارید.',
        'exams' => 'برنامه و محدودهٔ امتحان‌ها را مرتب و یک‌جا ثبت کنید.',
        'counseling' => 'نکته‌های آموزشی را ثبت کنید تا هیچ پیگیری مهمی از قلم نیفتد.',
    ];
    ?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" class="<?= html_theme_class() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e($title) ?> | <?= e($appName) ?></title>
    <link rel="manifest" href="<?= BASE_URL ?>/manifest.php">
    <link href="<?= $base ?>assets/css/style.css" rel="stylesheet">
    <?php if ($adminCss): ?><link href="<?= $base ?>assets/css/admin-desktop-scale.css?v=<?= (int)filemtime(__DIR__ . '/../assets/css/admin-desktop-scale.css') ?>" rel="stylesheet"><?php endif; ?>
    <script src="<?= $base ?>assets/js/tailwind.js"></script>
    <script>tailwind.config = { darkMode: 'class' };</script>
    <?php if ($teacherPortal): ?><link href="<?= $base ?>assets/css/teacher-portal.css?v=1" rel="stylesheet"><?php endif; ?>
    <?php if ($secretaryPortal): ?><link href="<?= $base ?>assets/css/secretary-portal.css?v=<?= (int)filemtime(__DIR__ . '/../assets/css/secretary-portal.css') ?>" rel="stylesheet"><?php endif; ?>
    <?= $headExtra ?>
</head>
<body class="<?= $teacherPortal ? 'teacher-portal-page' : '' ?><?= $secretaryPortal ? ' secretary-portal-page secretary-page--' . e($secretaryPage) : '' ?> bg-zinc-100 dark:bg-zinc-950">
<div class="<?= $teacherPortal ? 'teacher-portal-shell' : '' ?><?= $secretaryPortal ? ' secretary-portal-shell' : '' ?> max-w-md mx-auto min-h-screen bg-white dark:bg-zinc-900 pb-16">
    <header class="<?= $teacherPortal ? 'teacher-page-header' : '' ?><?= $secretaryPortal ? ' secretary-page-header' : '' ?> bg-zinc-900 dark:bg-zinc-950 px-5 pt-12 pb-5 flex items-center gap-3 sticky top-0 z-10">
        <a href="<?= e($backHref) ?>" class="text-zinc-400">
            <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
        </a>
        <?php if ($secretaryPortal): ?>
        <div class="sec-page-brand"><strong>میز کار منشی</strong><small>همراه شما برای یک روز منظم</small></div>
        <span class="sec-header-gem" aria-hidden="true">✦</span>
        <?php else: ?>
        <h1 class="text-white text-base font-medium flex-1"><?= e($title) ?></h1>
        <?php endif; ?>
    </header>
    <?php if ($secretaryPortal): ?>
    <section class="sec-inner-banner" aria-labelledby="secPageTitle">
        <div class="sec-inner-banner-icon" aria-hidden="true">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3v2m0 14v2M5.64 5.64l1.42 1.42m9.88 9.88 1.42 1.42M3 12h2m14 0h2M5.64 18.36l1.42-1.42m9.88-9.88 1.42-1.42"/><circle cx="12" cy="12" r="5"/></svg>
        </div>
        <div class="sec-inner-banner-copy">
            <span>فضای اختصاصی منشی</span>
            <h2 id="secPageTitle"><?= e($title) ?></h2>
            <p><?= e($secretaryPageCopy[$secretaryPage] ?? 'ابزارهای مورد نیازتان با دسترسی سریع و ساده در اختیار شماست.') ?></p>
        </div>
        <span class="sec-inner-banner-orbit" aria-hidden="true"></span>
    </section>
    <?php endif; ?>
<?php
}

function ui_page_end(string $base = '../'): void
{
    echo "</div>\n" . theme_toggle_script() . "\n";
    echo '<script src="' . $base . 'assets/js/date-picker.js?v=1.4"></script>' . "\n</body>\n</html>\n";
}

function ui_flash(string $flash, array $errors = []): void
{
    if ($flash !== '') {
        echo '<div class="mx-5 mt-4 bg-green-50 dark:bg-green-900/20 text-green-600 dark:text-green-400 text-xs rounded-xl px-4 py-3">' . e($flash) . '</div>';
    }
    foreach ($errors as $er) {
        echo '<div class="mx-5 mt-4 bg-red-50 dark:bg-red-900/20 text-red-600 dark:text-red-400 text-xs rounded-xl px-4 py-3">' . e($er) . '</div>';
    }
}

// کلاس‌های ورودی فرم‌ها (یکدست با بقیه‌ی پروژه)
const UI_INPUT = 'w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none';
const UI_BTN   = 'w-full bg-zinc-900 dark:bg-white text-white dark:text-zinc-900 rounded-xl py-3 text-sm font-medium';

/** شناسه‌ی رکورد teachers برای کاربر معلم فعلی (۰ اگر معلم نباشد) */
function ui_teacher_id(PDO $pdo, int $userId): int
{
    $st = $pdo->prepare("SELECT id FROM teachers WHERE user_id=?");
    $st->execute([$userId]);
    return (int)($st->fetchColumn() ?: 0);
}

/** اعداد لاتین ← فارسی */
function ui_fa_digits(string $s): string
{
    return strtr($s, ['0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹']);
}
/** اعداد فارسی/عربی ← لاتین */
function ui_en_digits(string $s): string
{
    return strtr($s, ['۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9',
                      '٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9']);
}
/** تاریخ شمسی به‌شکل «روز/ماه/سال» مثل ۳/۰۸/۱۴۰۵ برای تاریخ میلادی Y-m-d */
function ui_jalali_dmy(string $ymd): string
{
    $parts = explode('/', ui_en_digits(gregorianToJalali($ymd)));
    if (count($parts) !== 3) return '';
    // هر عدد با علامت راست‌به‌چپ (RLM) جدا می‌شود تا مرورگر/گوشی کل تاریخ را یک «عدد چپ‌به‌راست» حساب نکند.
    // نتیجه: وقتی از راست می‌خوانیم اول روز، بعد ماه، بعد سال (روی صفحه: ۱۴۰۵/۰۸/۱۸ مثل بقیه‌ی تاریخ‌های سایت).
    $rlm = "\u{200F}";
    return ui_fa_digits((int)$parts[2] . $rlm . '/' . $rlm . $parts[1] . $rlm . '/' . $rlm . $parts[0]);
}
/** شماره‌ی کلاس از نام: «کلاس 109 زبان امروز» ← «۱۰۹» */
function ui_class_number(string $name): string
{
    $n = trim(str_replace(['زبان امروز', 'کلاس'], '', $name));
    $n = trim(preg_replace('/\s+/u', ' ', $n));
    return ui_fa_digits($n !== '' ? $n : $name);
}

/**
 * شماره را همان‌طور که می‌خوانیم گروه‌بندی می‌کند:
 *   موبایل  ۰۹۱۹ ۳۶۰ ۱۴ ۷۰   ثابت با کد شهر  ۰۲۱ ۶۵۴۴ ۹۰ ۹۲   ثابت بدون کد  ۶۵۴۴ ۹۰ ۹۲
 */
function ui_fmt_phone(?string $v): string
{
    $d = preg_replace('/\D+/', '', ui_en_digits((string)$v));
    if ($d === '') return '';
    if (strlen($d) === 10 && $d[0] === '9') $d = '0' . $d;
    if (strlen($d) === 11 && str_starts_with($d, '09')) $out = substr($d, 0, 4) . ' ' . substr($d, 4, 3) . ' ' . substr($d, 7, 2) . ' ' . substr($d, 9, 2);
    elseif (strlen($d) === 11 && $d[0] === '0')          $out = substr($d, 0, 3) . ' ' . substr($d, 3, 4) . ' ' . substr($d, 7, 2) . ' ' . substr($d, 9, 2);
    elseif (strlen($d) === 8)                            $out = substr($d, 0, 4) . ' ' . substr($d, 4, 2) . ' ' . substr($d, 6, 2);
    else                                                 $out = $d;
    return ui_fa_digits($out);
}

/** اطلاعات آموزشگاه از جدول about_us (آدرس، تلفن، سایت، اینستاگرام، نام مدیر ...) */
function ui_school_info(PDO $pdo): array
{
    try { return $pdo->query("SELECT * FROM about_us ORDER BY id LIMIT 1")->fetch() ?: []; }
    catch (Throwable $e) { return []; }
}

/** «instagram.com/zabane_emrouz» از آدرس کامل برای نمایش */
function ui_short_url(?string $url): string
{
    return trim(preg_replace('#^https?://(www\.)?#i', '', trim((string)$url)), '/');
}

/** نام روز هفته‌ی فارسی برای تاریخ میلادی Y-m-d */
function ui_weekday_fa(string $ymd): string
{
    $map = [0 => 'یکشنبه', 1 => 'دوشنبه', 2 => 'سه‌شنبه', 3 => 'چهارشنبه', 4 => 'پنجشنبه', 5 => 'جمعه', 6 => 'شنبه'];
    return $map[(int)date('w', strtotime($ymd))] ?? '';
}
