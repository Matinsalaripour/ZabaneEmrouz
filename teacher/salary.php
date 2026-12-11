<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/ClassSchedule.php';
require_role(['teacher']);
require_once __DIR__ . '/../includes/Accounting.php';

// =====================================================
// صفحه‌ی «حقوق من» برای معلم — رفع مشکل: پیش از این هیچ صفحه‌ای در پنل
// معلم برای مشاهده‌ی حقوق وجود نداشت (فقط مدیر از admin/salaries.php
// می‌توانست پرداخت ثبت کند). این صفحه به معلم اجازه می‌دهد ریز محاسبه‌ی
// حقوق خودش را ببیند: تعداد جلسات برگزارشده، مجموع ساعت تدریس، مبلغ
// کل محاسبه‌شده (طبق آنچه مدیر تعیین کرده)، پرداخت‌های دریافت‌شده، مانده،
// و تاریخچه‌ی پرداخت.
//
// نکته‌ی مهم: در دیتابیس هیچ ستون «نرخ ساعتی» یا «نرخ هر جلسه» برای معلمان
// وجود ندارد و طبق تصمیم کسب‌وکار قرار نیست فرمول خودکاری برای محاسبه‌ی
// حقوق پیاده‌سازی شود؛ مبلغ حقوق را مدیر به‌صورت دستی در admin/salaries.php
// وارد می‌کند (همان‌طور که از قبل هم بود). این صفحه فقط «زمینه‌ی محاسبه»
// (تعداد جلسات و ساعت تدریس واقعی) را در کنار مبلغ‌های ثبت‌شده توسط مدیر
// نمایش می‌دهد تا شفاف باشد که حقوق بر چه اساسی محاسبه شده، بدون اینکه
// خودش عددی را حدس بزند یا فرمول جدیدی تحمیل کند.
// =====================================================

$settings = get_settings();
$appName  = $settings['app_name'] ?? 'آموزشگاه زبان';
$user     = current_user();

$stmt = $pdo->prepare("SELECT id FROM teachers WHERE user_id=?");
$stmt->execute([$user['id']]);
$teacherId = (int)($stmt->fetch()['id'] ?? 0);

if (!$teacherId) {
    redirect('teacher/dashboard.php');
}

$weekdays = [0=>'یکشنبه',1=>'دوشنبه',2=>'سه‌شنبه',3=>'چهارشنبه',4=>'پنجشنبه',5=>'جمعه',6=>'شنبه'];

// نکته: بخش «فهرست ترم‌ها» (لیست دکمه‌های فیلتر ترم در بالای صفحه) طبق
// درخواست حذف شد. متغیر $termFilter همچنان نگه داشته می‌شود چون منطق
// محاسبه‌ی حقوق (کوئری کلاس‌ها در ادامه) به آن وابسته است؛ چون دیگر هیچ
// لینکی مقدار term_id را در URL ست نمی‌کند، این مقدار همیشه ۰ (یعنی «همه‌ی
// ترم‌ها») خواهد بود و محاسبه‌ی حقوق دقیقاً مثل قبل (بدون فیلتر) کار
// می‌کند — نه چیزی حذف شده و نه تغییر کرده.
$termFilter = (int)($_GET['term_id'] ?? 0);

// =====================================================
// کلاس‌های این معلم + برنامه‌ی هفتگی (روز/ساعت شروع/پایان هر روز) برای
// محاسبه‌ی «مدت هر جلسه» از روی weekday جلسه‌ی برگزارشده
// =====================================================
$classSql = "SELECT c.*, t.title AS term_title FROM classes c LEFT JOIN terms t ON t.id = c.term_id WHERE c.teacher_id = ?";
$classParams = [$teacherId];
if ($termFilter > 0) {
    $classSql .= " AND c.term_id = ?";
    $classParams[] = $termFilter;
}
$classSql .= " ORDER BY c.name";
$stmt = $pdo->prepare($classSql);
$stmt->execute($classParams);
$myClasses = $stmt->fetchAll();
$myClassIds = array_map(fn($c) => (int)$c['id'], $myClasses);

// classId => [ ['weekday'=>, 'week_type'=>'all|A|B', 'start_time'=>, 'end_time'=>], ... ]
// (برای کلاس‌های چرخشی، مدت هر جلسه از روی «هفته‌ی همان تاریخ جلسه» حساب می‌شود)
$classDaysMap = $myClassIds ? ClassSchedule::loadDaysMap($pdo, $myClassIds) : [];
$classById = [];
foreach ($myClasses as $c) { $classById[(int)$c['id']] = $c; }

// =====================================================
// جلسات واقعاً برگزارشده (is_held=1) برای هر کلاس این معلم — این عدد
// «تعداد جلسات تدریس» است که در ریز حقوق نمایش داده می‌شود
// =====================================================
$sessionsByClass = []; // classId => [ ['date'=>, 'minutes'=>], ... ]
$totalSessions = 0;
$totalMinutes  = 0;
if ($myClassIds) {
    $in = implode(',', array_fill(0, count($myClassIds), '?'));
    $stmt = $pdo->prepare("
        SELECT class_id, session_date FROM class_sessions
        WHERE class_id IN ($in) AND is_held = 1
        ORDER BY session_date
    ");
    $stmt->execute($myClassIds);
    foreach ($stmt->fetchAll() as $s) {
        $classId = (int)$s['class_id'];
        $minutes = ClassSchedule::sessionMinutes(
            $classById[$classId] ?? [],
            $classDaysMap[$classId] ?? [],
            $s['session_date']
        );
        $sessionsByClass[$classId][] = ['date' => $s['session_date'], 'minutes' => $minutes];
        $totalSessions++;
        $totalMinutes += $minutes;
    }
}
$totalHours = round($totalMinutes / 60, 1);

// =====================================================
// پرداخت‌های حقوقی که مدیر برای این معلم ثبت کرده (مبلغ کل حقوق و
// تاریخچه‌ی پرداخت را از همین جدول می‌خوانیم — این تنها منبع مبلغ ریالی
// است؛ این صفحه خودش عددی محاسبه نمی‌کند)
// =====================================================
$stmt = $pdo->prepare("
    SELECT * FROM teacher_salary_payments
    WHERE teacher_id = ? AND deleted_at IS NULL
    ORDER BY pay_date DESC
");
$stmt->execute([$teacherId]);
$payments = $stmt->fetchAll();
$totalPaid = 0;
foreach ($payments as $p) { $totalPaid += (int)$p['amount']; }
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" class="<?= html_theme_class() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>حقوق من | <?= e($appName) ?></title>
    <link rel="manifest" href="<?= BASE_URL ?>/manifest.php">
    <meta name="theme-color" content="#18181b">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <link rel="apple-touch-icon" href="<?= BASE_URL ?>/assets/images/icon-192.png">
    <link href="../assets/css/style.css" rel="stylesheet">
    <script src="../assets/js/tailwind.js"></script>
    <link href="../assets/css/teacher-portal.css?v=1" rel="stylesheet">
    <script>tailwind.config = { darkMode: 'class' };</script>
</head>
<body class="teacher-portal-page bg-zinc-100 dark:bg-zinc-950">
    <div class="teacher-portal-shell max-w-md mx-auto min-h-screen bg-white dark:bg-zinc-900 pb-10">

        <header class="teacher-page-header bg-zinc-900 dark:bg-zinc-950 px-5 pt-12 pb-5 flex items-center gap-3 sticky top-0 z-10">
            <a href="dashboard.php" class="text-zinc-400">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
            </a>
            <h1 class="text-white text-base font-medium flex-1">حقوق من</h1>
        </header>

        <!-- خلاصه‌ی کلی: تعداد جلسات، ساعت تدریس، حقوق پرداخت‌شده، مانده -->
        <div class="px-5 pt-4">
            <div class="bg-zinc-900 dark:bg-zinc-800 rounded-2xl p-4">
                <p class="text-center text-xs text-zinc-400 mb-3">خلاصه‌ی حقوق</p>
                <div class="grid grid-cols-2 gap-3 mb-3">
                    <div class="text-center">
                        <p class="text-xl font-bold text-white"><?= $totalSessions ?></p>
                        <p class="text-[10px] text-zinc-400 mt-0.5">جلسه‌ی برگزارشده</p>
                    </div>
                    <div class="text-center border-r border-zinc-700">
                        <p class="text-xl font-bold text-white" dir="ltr"><?= $totalHours ?></p>
                        <p class="text-[10px] text-zinc-400 mt-0.5">ساعت تدریس</p>
                    </div>
                </div>
                <div class="border-t border-zinc-700 pt-3 space-y-2 text-xs">
                    <div class="flex items-center justify-between text-zinc-300">
                        <span>حقوق دریافت‌شده (طبق ثبت مدیریت)</span>
                        <span class="font-bold text-green-400" dir="ltr"><?= number_format($totalPaid) ?> ت</span>
                    </div>
                </div>
            </div>
            <p class="text-[10px] text-zinc-400 mt-2 leading-5">
                مبلغ حقوق و نحوه‌ی محاسبه‌ی آن (بر اساس ساعت، جلسه، یا توافق
                جداگانه) توسط مدیریت آموزشگاه تعیین و ثبت می‌شود. تعداد
                جلسات و ساعت تدریس بالا، فقط برای اطلاع و شفافیت شماست و
                لزوماً مبنای مستقیم مبلغ ثبت‌شده نیست.
            </p>
        </div>

        <!-- ریز جلسات به تفکیک کلاس -->
        <div class="px-5 pt-6">
            <h2 class="text-xs font-medium text-zinc-500 dark:text-zinc-400 mb-3">ریز جلسات به تفکیک کلاس</h2>
            <?php if (!$myClasses): ?>
            <div class="bg-zinc-50 dark:bg-zinc-800 rounded-xl px-4 py-6 text-center text-xs text-zinc-400">کلاسی به شما تخصیص داده نشده است.</div>
            <?php endif; ?>
            <div class="space-y-2">
                <?php foreach ($myClasses as $c):
                    $classId = (int)$c['id'];
                    $sessions = $sessionsByClass[$classId] ?? [];
                    $classMinutes = array_sum(array_column($sessions, 'minutes'));
                    $classHours = round($classMinutes / 60, 1);
                ?>
                <div class="bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl p-3.5">
                    <div class="flex items-center justify-between">
                        <div>
                            <p class="text-sm text-zinc-900 dark:text-white"><?= e($c['name']) ?></p>
                            <p class="text-[11px] text-zinc-400"><?= e($c['term_title'] ?? '—') ?></p>
                        </div>
                        <div class="text-left">
                            <p class="text-xs font-bold text-zinc-900 dark:text-white"><?= count($sessions) ?> جلسه</p>
                            <p class="text-[10px] text-zinc-400" dir="ltr"><?= $classHours ?> ساعت</p>
                        </div>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        </div>

        <!-- تاریخچه‌ی پرداخت حقوق -->
        <div class="px-5 pt-6">
            <h2 class="text-xs font-medium text-zinc-500 dark:text-zinc-400 mb-3">تاریخچه‌ی پرداخت حقوق (<?= count($payments) ?>)</h2>
            <?php if (!$payments): ?>
            <div class="bg-zinc-50 dark:bg-zinc-800 rounded-xl px-4 py-6 text-center text-xs text-zinc-400">هنوز پرداختی برای شما ثبت نشده است.</div>
            <?php endif; ?>
            <div class="space-y-2">
                <?php foreach ($payments as $p): ?>
                <div class="bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl p-3.5">
                    <div class="flex items-center justify-between">
                        <div>
                            <p class="text-xs text-zinc-900 dark:text-white"><?= e($p['period_label']) ?></p>
                            <p class="text-[10px] text-zinc-400 mt-0.5"><?= gregorianToJalali($p['pay_date']) ?></p>
                        </div>
                        <p class="text-sm font-bold text-green-600 dark:text-green-400" dir="ltr"><?= number_format((int)$p['amount']) ?> ت</p>
                    </div>
                    <?php if ($p['notes']): ?><p class="text-[11px] text-zinc-400 mt-1.5"><?= e($p['notes']) ?></p><?php endif; ?>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
    <?= theme_toggle_script() ?>
</body>
</html>
