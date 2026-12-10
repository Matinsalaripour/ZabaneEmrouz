<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/student_avatar.php';
require_role(['admin', 'secretary']);

$settings = get_settings();
$appName  = $settings['app_name'] ?? 'آموزشگاه زبان';
$appLogo  = $settings['app_logo'] ?? null;

// =====================================================
// تبدیل میلادی به شمسی، مستقل از افزونه‌ی intl سرور
// -----------------------------------------------------
// نکته (رفع اشکال تاریخ میلادی در PDF): تابع gregorianToJalali() در
// config.php برای تبدیل تاریخ از IntlDateFormatter با calendar=persian
// استفاده می‌کند. این تابع در بقیه‌ی صفحات اپ درست کار می‌کند، اما ممکن
// است روی برخی هاست‌ها (بسته به نسخه‌ی داده‌های ICU نصب‌شده) به‌جای
// تقویم شمسی، بی‌سروصدا به تقویم میلادی سقوط کند. برای اینکه تاریخِ این
// برگه‌ی چاپی همیشه — صرف‌نظر از تنظیمات سرور — شمسی نمایش داده شود، از
// یک الگوریتم مستقل و بدون وابستگی به هیچ افزونه‌ای استفاده می‌کنیم
// (الگوریتم استاندارد و شناخته‌شده‌ی تبدیل میلادی به جلالی).
// =====================================================
function printPageGregorianToJalali(string $gregorianDate): string {
    $ts = strtotime($gregorianDate);
    if ($ts === false) return '';
    $gy = (int)date('Y', $ts);
    $gm = (int)date('n', $ts);
    $gd = (int)date('j', $ts);

    $g_d_m = [0, 31, 59, 90, 120, 151, 181, 212, 243, 273, 304, 334];
    $gy2 = ($gm > 2) ? ($gy + 1) : $gy;
    $days = 355666 + (365 * $gy) + intdiv($gy2 + 3, 4) - intdiv($gy2 + 99, 100) + intdiv($gy2 + 399, 400) + $gd + $g_d_m[$gm - 1];
    $jy = -1595 + (33 * intdiv($days, 12053));
    $days %= 12053;
    $jy += 4 * intdiv($days, 1461);
    $days %= 1461;
    if ($days > 365) {
        $jy += intdiv($days - 1, 365);
        $days = ($days - 1) % 365;
    }
    if ($days < 186) {
        $jm = 1 + intdiv($days, 31);
        $jd = 1 + ($days % 31);
    } else {
        $jm = 7 + intdiv($days - 186, 30);
        $jd = 1 + (($days - 186) % 30);
    }
    return sprintf('%04d/%02d/%02d', $jy, $jm, $jd);
}

$classId = (int)($_GET['class_id'] ?? 0);
if ($classId <= 0) {
    redirect('admin/classes.php');
}

$classStmt = $pdo->prepare("
    SELECT c.*, t.title AS term_title, u.full_name AS teacher_name, b.title AS book_title
    FROM classes c
    LEFT JOIN terms t ON t.id = c.term_id
    LEFT JOIN teachers tc ON tc.id = c.teacher_id
    LEFT JOIN users u ON u.id = tc.user_id
    LEFT JOIN books b ON b.id = c.book_id
    WHERE c.id = ?
");
$classStmt->execute([$classId]);
$class = $classStmt->fetch();
if (!$class) {
    redirect('admin/classes.php');
}

// دانش‌آموزان فعالِ این کلاس، به همراه نام انگلیسی
$studentsStmt = $pdo->prepare("
    SELECT s.id, s.full_name, s.avatar, s.first_name_en, s.last_name_en
    FROM class_students cs
    JOIN students s ON s.id = cs.student_id
    WHERE cs.class_id = ? AND cs.is_active = 1
    ORDER BY s.full_name
");
$studentsStmt->execute([$classId]);
$students = $studentsStmt->fetchAll();

$missingEnCount = 0;
foreach ($students as $s) {
    if (!$s['first_name_en'] && !$s['last_name_en']) $missingEnCount++;
}

// همیشه حداقل ۱۶ ردیف نمایش داده می‌شود (مثل نمونه‌ی شما) تا برای
// دانش‌آموزانی که بعداً وارد کلاس می‌شوند هم جا باشد.
$totalRows = max(16, count($students));
// تعداد ستون‌های خالی برای علامت‌گذاری جلسات (یک ستون بیشتر از قبل، طبق درخواست)
$blankColumns = 18;
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" class="<?= html_theme_class() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>لیست کلاسی <?= e($class['name']) ?> | <?= e($appName) ?></title>
    <link href="../assets/css/style.css" rel="stylesheet">
    <script src="../assets/js/tailwind.js"></script>
    <script>tailwind.config = { darkMode: 'class' };</script>
    <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:ital@1&display=swap" rel="stylesheet">
    <style>
        @page { size: A4 landscape; margin: 10mm; }
        @media print {
            .no-print { display: none !important; }
            body { background: #fff !important; }
            .print-sheet { box-shadow: none !important; margin: 0 !important; max-width: 100% !important; }
        }
        .roster-title { font-family: 'Playfair Display', serif; font-style: italic; }
        .roster-table th, .roster-table td { border: 1px solid #444; }
        /* ردیف‌های زوج رنگی می‌شوند تا معلم‌ها ردیف‌ها را بهتر از هم تشخیص دهند */
        .roster-table tr:nth-child(even) td { background: #e5e5e5; }
        .roster-table td.blank-col { width: 24px; }
        .roster-table td.name-col, .roster-table th.name-col { width: 170px; max-width: 170px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        /* بدون table-layout: fixed، مرورگر عرض ستون‌ها را از روی محتوا
           حدس می‌زند و عرض‌های بالا را نادیده می‌گیرد */
        .roster-table { table-layout: fixed; }
        /* بدون این، خیلی از مرورگرها هنگام چاپ/Save as PDF رنگ پس‌زمینه‌ی
           ردیف‌های زوج را نادیده می‌گیرند و جدول یک‌رنگ چاپ می‌شود */
        .roster-table, .roster-table * {
            -webkit-print-color-adjust: exact;
            print-color-adjust: exact;
            color-adjust: exact;
        }
    </style>
</head>
<body class="bg-zinc-100 dark:bg-zinc-950">
    <div class="max-w-md mx-auto min-h-screen bg-white dark:bg-zinc-900 pb-10 no-print">
        <header class="bg-zinc-900 dark:bg-zinc-950 px-5 pt-12 pb-5 flex items-center gap-3 sticky top-0 z-10">
            <a href="classes.php" class="text-zinc-400">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
            </a>
            <h1 class="text-white text-base font-medium flex-1">چاپ لیست انگلیسی</h1>
            <button onclick="window.print()" class="bg-blue-500 text-white text-xs rounded-lg px-3 py-2">چاپ / ذخیره PDF</button>
        </header>
        <?php if ($missingEnCount > 0): ?>
        <div class="mx-5 mt-4 bg-amber-50 dark:bg-amber-900/20 text-amber-700 dark:text-amber-400 text-xs rounded-xl px-4 py-3">
            <?= $missingEnCount ?> دانش‌آموز از این کلاس هنوز نام انگلیسی ثبت‌شده ندارند و در لیست خالی نمایش داده می‌شوند.
            برای تکمیل، به پروفایل هر دانش‌آموز در صفحه‌ی «دانش‌آموزان» مراجعه کنید.
        </div>
        <?php endif; ?>
        <p class="text-center text-[11px] text-zinc-400 px-5 mt-3">برای دریافت PDF، دکمه‌ی «چاپ» را بزنید و در پنجره‌ی چاپ مرورگر، گزینه‌ی «Save as PDF» و جهت کاغذ «Landscape» را انتخاب کنید.</p>
        <p class="text-center text-[11px] text-amber-600 dark:text-amber-400 px-5 mt-2">در همان پنجره، بخش «Options» را باز کنید و تیک «Headers and footers» را <strong>بردارید</strong>؛ در غیر این صورت خودِ مرورگر یک تاریخ میلادی و آدرس لینک را بالا/پایین برگه اضافه می‌کند (این خط از خود مرورگر است، نه از این صفحه).</p>
    </div>

    <!-- برگه‌ی چاپ: کمی به سمت بالا (margin-top کمتر از قبل) -->
    <div class="print-sheet max-w-5xl mx-auto bg-white mt-0 mb-6 p-5 shadow" dir="ltr">
        <div class="flex items-start justify-between mb-2">
            <div style="width:120px;"></div>
            <div class="text-center flex-1">
                <h1 class="roster-title text-3xl text-zinc-800">Class List</h1>
            </div>
            <div style="width:120px;" class="flex justify-end">
                <?php if ($appLogo): ?>
                <img src="../<?= e($appLogo) ?>" alt="<?= e($appName) ?>" style="max-height:55px;">
                <?php endif; ?>
            </div>
        </div>

        <div class="flex items-center justify-between text-sm text-zinc-700 mb-3 px-2">
            <span>Book: <?= e($class['book_title']) ?: '……………………….' ?></span>
            <span class="text-xs text-zinc-500">Date: <?= e(printPageGregorianToJalali(date('Y-m-d'))) ?> — Students: <?= count($students) ?></span>
            <span>Teacher: <?= e($class['teacher_name'] ?: '……………………….') ?></span>
        </div>

        <table class="w-full roster-table border-collapse text-sm" style="border:1px solid #444;">
            <thead>
                <tr>
                    <th class="px-2 py-1.5 text-center" style="width:40px;">NO</th>
                    <th class="px-2 py-1.5 text-left name-col" style="background:#d4d4d4;">Name</th>
                    <?php for ($i = 0; $i < $blankColumns; $i++): ?>
                    <th class="blank-col" style="background:#d4d4d4;"></th>
                    <?php endfor; ?>
                </tr>
            </thead>
            <tbody>
                <?php for ($i = 0; $i < $totalRows; $i++):
                    $s = $students[$i] ?? null;
                    $displayName = $s ? trim(($s['first_name_en'] ?: '') . ' ' . ($s['last_name_en'] ?: '')) : '';
                ?>
                <tr>
                    <td class="px-2 py-1.5 text-center"><?= $i + 1 ?></td>
                    <td class="px-2 py-1.5 name-col"><?= $s ? student_avatar_badge_html($s['avatar'] ?? null, $s['full_name'], 'sm') . ' ' . e($displayName) : '' ?></td>
                    <?php for ($c = 0; $c < $blankColumns; $c++): ?>
                    <td class="blank-col">&nbsp;</td>
                    <?php endfor; ?>
                </tr>
                <?php endfor; ?>
            </tbody>
        </table>
    </div>
</body>
</html>
