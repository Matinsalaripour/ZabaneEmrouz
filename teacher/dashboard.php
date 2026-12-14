<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/ClassSchedule.php';
require_once __DIR__ . '/../includes/leitner.php';
require_once __DIR__ . '/../includes/educational_features.php';
require_role(['teacher']);

$settings = get_settings();
$appName  = $settings['app_name'] ?? 'آموزشگاه زبان';
$user     = current_user();

// پیدا کردن teacher_id از روی user_id
$stmt = $pdo->prepare("SELECT id FROM teachers WHERE user_id=?");
$stmt->execute([$user['id']]);
$teacherRow = $stmt->fetch();
$teacherId = $teacherRow['id'] ?? 0;

$weekdays = [0=>'یکشنبه',1=>'دوشنبه',2=>'سه‌شنبه',3=>'چهارشنبه',4=>'پنجشنبه',5=>'جمعه',6=>'شنبه'];
$todayWeekday = (int)date('w'); // 0=یکشنبه

// کلاس‌های این معلم
$stmt = $pdo->prepare("
    SELECT c.*, (SELECT COUNT(*) FROM class_students cs WHERE cs.class_id=c.id AND cs.is_active=1) AS student_count
    FROM classes c WHERE c.teacher_id = ? AND c.is_active = 1
    ORDER BY c.name
");
$stmt->execute([$teacherId]);
$myClasses = $stmt->fetchAll();

// روزها و ساعت‌های هر کلاس (شامل هر دو هفته‌ی A/B برای کلاس‌های چرخشی)
$classDaysMap = ClassSchedule::loadDaysMap($pdo, array_map(fn($c) => (int)$c['id'], $myClasses));
$todayDate = date('Y-m-d');

// فیلتر کلاس‌های امروز: فقط کلاس‌هایی که «امروز» (روز هفته‌ی امروز، و در کلاس‌های
// چرخشی: در «هفته‌ی جاریِ» صبح/بعدازظهر) جلسه دارند، با ساعتِ همان روز.
$todayClasses = [];
foreach ($myClasses as $c) {
    $rows = $classDaysMap[$c['id']] ?? [];
    $rowsToday = ClassSchedule::daysForDate($c, $rows, $todayDate);
    foreach ($rowsToday as $day) {
        if ((int)$day['weekday'] === $todayWeekday) {
            $c['today_start'] = $day['start_time'];
            $c['today_end']   = $day['end_time'];
            $todayClasses[] = $c;
            break;
        }
    }
}

// مرتب‌سازی کلاس‌های امروز بر اساس ساعت شروع
usort($todayClasses, function($a, $b) {
    return strcmp($a['today_start'], $b['today_start']);
});

// آمار سریع
$totalStudents = 0;
foreach ($myClasses as $c) { $totalStudents += (int)$c['student_count']; }

// تعداد پیام‌های خوانده‌نشده برای نمایش نشان روی آیکون پیام‌ها
$stmt = $pdo->prepare("SELECT COUNT(*) FROM messages WHERE recipient_role='teacher' AND recipient_teacher_id=? AND is_read=0");
$stmt->execute([$teacherId]);
$unreadMessageCount = (int)$stmt->fetchColumn();
$canManageQuiz = teacher_has_leitner_access($pdo, (int)$user['id']);
$virtualClassUnlocked = virtual_class_user_has_unlocked($pdo, 'teacher', (int)$user['id']);
$teacherShortcutGroups = [
    [
        'class' => 'activity',
        'title' => 'محتوای آموزشی',
        'description' => 'ابزارهای تمرین و یادگیری',
        'count' => '۶ بخش',
        'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M3 5.5A2.5 2.5 0 0 1 5.5 3H20v17H5.5A2.5 2.5 0 0 1 3 17.5z"/><path d="M3 17.5A2.5 2.5 0 0 1 5.5 15H20M8 7h8m-8 4h5"/></svg>',
        'links' => [
            ['href' => 'leitner_box.php', 'label' => 'جعبه لایتنر'],
            ['href' => 'podcast.php', 'label' => 'پادکست'],
            ['href' => 'podcast_plus.php', 'label' => 'پادکست پلاس'],
            ['href' => 'quiz.php', 'label' => 'مرور سؤال'],
            ['href' => '../parent/virtual_class.php', 'label' => 'کلاس مجازی'],
            ['href' => '../parent/educational_videos.php', 'label' => 'ویدیوهای آموزشی'],
        ],
    ],
    [
        'class' => 'content',
        'title' => 'فعالیت آموزشی',
        'description' => 'پیگیری پیشرفت دانش‌آموزان',
        'count' => '۳ بخش',
        'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M4 5.5A2.5 2.5 0 0 1 6.5 3H20v15H6.5A2.5 2.5 0 0 0 4 20.5z"/><path d="M4 5.5v15M8 7h8m-8 4h5"/><path d="m18 3 .7 1.8L20.5 5.5l-1.8.7L18 8l-.7-1.8-1.8-.7 1.8-.7z"/></svg>',
        'links' => [
            ['href' => 'class_ranking.php', 'label' => 'فعال‌ترین دانش‌آموزان'],
            ['href' => 'class_toppers.php', 'label' => 'برترین‌های کلاس'],
            ['href' => 'student_activity.php', 'label' => 'فعالیت دانش‌آموزان'],
        ],
    ],
    [
        'class' => 'personal',
        'title' => 'پنل شخصی',
        'description' => 'اطلاعات و تنظیمات معلم',
        'count' => '۴ بخش',
        'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="16" rx="3"/><circle cx="9" cy="10" r="2.5"/><path d="M5.5 17a3.5 3.5 0 0 1 7 0m2-7h3m-3 4h3"/></svg>',
        'links' => [
            ['href' => 'salary.php', 'label' => 'حقوق من'],
            ['href' => 'my_attendance.php', 'label' => 'حضور و غیاب من'],
            ['href' => '../fingerprint.php', 'label' => 'ورود با اثر انگشت'],
            ['href' => 'survey_results.php', 'label' => 'نتایج نظرسنجی کلاس‌های من'],
        ],
    ],
    [
        'class' => 'notices',
        'title' => 'اعلانات',
        'description' => 'خبرها و ارتباط با آموزشگاه',
        'count' => '۳ بخش',
        'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9"/><path d="M10 21h4"/></svg>',
        'links' => [
            ['href' => 'exams.php', 'label' => 'اعلام امتحان'],
            ['href' => 'cancellations.php', 'label' => 'اعلام کنسلی کلاس'],
            ['href' => 'counseling.php', 'label' => 'مشاوره اختصاصی'],
        ],
    ],
];
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" class="<?= html_theme_class() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>داشبورد معلم | <?= e($appName) ?></title>
    <link rel="manifest" href="<?= BASE_URL ?>/manifest.php">
    <link href="../assets/css/style.css" rel="stylesheet">
    <script src="../assets/js/tailwind.js"></script>
    <link href="../assets/css/teacher-dashboard.css?v=3" rel="stylesheet">
    <script>tailwind.config = { darkMode: 'class' };</script>
</head>
<body class="teacher-dashboard-page bg-zinc-100 dark:bg-zinc-950">
    <div class="teacher-dashboard max-w-md mx-auto min-h-screen bg-white dark:bg-zinc-900 pb-24">

        <header class="teacher-hero bg-gradient-to-b from-zinc-900 to-zinc-800 dark:from-zinc-950 dark:to-zinc-900 px-5 pt-12 pb-8">
            <div class="flex items-center justify-between mb-6">
                <div class="flex items-center gap-3">
                    <div class="teacher-avatar w-11 h-11 rounded-full bg-gradient-to-br from-purple-500 to-violet-600 flex items-center justify-center text-white text-sm font-medium">
                        <?= e(mb_substr($user['full_name'],0,2)) ?>
                    </div>
                    <div>
                        <h1 class="text-white text-base font-bold"><?= e($user['full_name']) ?></h1>
                        <p class="text-zinc-300 text-xs mt-0.5">پنل اختصاصی مدرس</p>
                    </div>
                </div>
                <button aria-label="تغییر پوسته" onclick="toggleTheme()" class="teacher-theme-toggle w-9 h-9 rounded-full bg-zinc-800 flex items-center justify-center text-zinc-400">
                    <svg class="w-4 h-4 hidden dark:block" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 3v1m0 16v1m9-9h-1M4 12H3m15.364 6.364l-.707-.707M6.343 6.343l-.707-.707m12.728 0l-.707.707M6.343 17.657l-.707.707M16 12a4 4 0 11-8 0 4 4 0 018 0z"/></svg>
                    <svg class="w-4 h-4 block dark:hidden" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20.354 15.354A9 9 0 018.646 3.646 9.003 9.003 0 0012 21a9.003 9.003 0 008.354-5.646z"/></svg>
                </button>
            </div>
            <div class="teacher-hero-copy">
                <span class="teacher-hero-label"><?= e($appName) ?></span>
                <p>همه‌چیز برای یک روز آموزشی پربار، همین‌جاست.</p>
            </div>
        </header>

        <!-- Stats -->
        <div class="px-5 -mt-6">
            <div class="teacher-stats bg-white dark:bg-zinc-800 rounded-2xl shadow-lg dark:shadow-none p-5 grid grid-cols-2 gap-4 border border-zinc-200 dark:border-zinc-700">
                <div class="teacher-stat text-center">
                    <div class="text-2xl font-bold text-zinc-900 dark:text-white mb-1"><?= count($myClasses) ?></div>
                    <div class="text-xs text-zinc-500 dark:text-zinc-400">کلاس‌های من</div>
                </div>
                <div class="teacher-stat text-center border-r border-zinc-200 dark:border-zinc-700">
                    <div class="text-2xl font-bold text-zinc-900 dark:text-white mb-1"><?= $totalStudents ?></div>
                    <div class="text-xs text-zinc-500 dark:text-zinc-400">دانش‌آموزان</div>
                </div>
            </div>
            <section class="teacher-shortcuts" aria-labelledby="teacher-shortcuts-title">
                <div class="teacher-section-title">
                    <div>
                        <h2 id="teacher-shortcuts-title">دسترسی‌های سریع</h2>
                        <p>امکانات پنل در چهار دسته‌ی اصلی</p>
                    </div>
                    <span><?= count($myClasses) ?> کلاس فعال</span>
                </div>
                <?php foreach ($teacherShortcutGroups as $group): ?>
                <details class="teacher-menu-group teacher-menu-group--<?= e($group['class']) ?>">
                    <summary>
                        <span class="teacher-group-icon"><?= $group['icon'] ?></span>
                        <span class="teacher-group-copy">
                            <strong><?= e($group['title']) ?></strong>
                            <small><?= e($group['description']) ?></small>
                        </span>
                        <span class="teacher-group-count"><?= e($group['count']) ?></span>
                        <svg class="teacher-group-chevron" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m9 18 6-6-6-6"/></svg>
                    </summary>
                    <div class="teacher-shortcut-links">
                        <?php foreach ($group['links'] as $link): ?>
                        <a href="<?= e($link['href']) ?>" class="<?= $link['label'] === 'کلاس مجازی' ? 'teacher-feature-tile teacher-feature-tile--virtual' : ($link['label'] === 'ویدیوهای آموزشی' ? 'teacher-feature-tile teacher-feature-tile--videos' : '') ?>"<?= $link['label'] === 'کلاس مجازی' ? ' data-virtual-class-entry data-virtual-locked="' . ($virtualClassUnlocked ? '0' : '1') . '"' : '' ?>>
                            <span><?= e($link['label']) ?></span>
                            <?php if ($link['label'] === 'کلاس مجازی'): ?><?= virtual_class_lock_badge(!$virtualClassUnlocked) ?><?php endif; ?>
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m9 18 6-6-6-6"/></svg>
                        </a>
                        <?php endforeach; ?>
                        <?php if ($group['class'] === 'activity' && $canManageQuiz): ?>
                        <a class="teacher-shortcut-management" href="quiz.php?manage=1">
                            <span>مدیریت سؤال‌های آزمون</span>
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 5v14m-7-7h14"/></svg>
                        </a>
                        <a class="teacher-shortcut-management" href="leitner.php">
                            <span>مدیریت محتوای لایتنر</span>
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 5v14m-7-7h14"/></svg>
                        </a>
                        <?php endif; ?>
                    </div>
                </details>
                <?php endforeach; ?>
            </section>
        </div>

        <!-- کلاس‌های امروز -->
        <div class="px-5 py-6">
            <div class="teacher-section-title teacher-schedule-title">
                <div>
                    <h2>برنامه‌ی امروز</h2>
                    <p>کلاس‌های <?= e($weekdays[$todayWeekday]) ?></p>
                </div>
                <span><?= count($todayClasses) ?> جلسه</span>
            </div>
            <?php if (!$todayClasses): ?>
                <p class="teacher-empty-state text-sm text-zinc-400 text-center py-6 bg-zinc-50 dark:bg-zinc-800 rounded-2xl">امروز کلاسی ندارید؛ می‌توانید از این فرصت برای برنامه‌ریزی استفاده کنید.</p>
            <?php else: ?>
                <div class="space-y-3">
                    <?php foreach ($todayClasses as $c): ?>
                    <div class="teacher-today-card bg-white dark:bg-zinc-800 rounded-2xl border border-zinc-200 dark:border-zinc-700 p-4">
                        <div class="flex items-center justify-between mb-3">
                            <h3 class="text-sm font-medium text-zinc-900 dark:text-white"><?= e($c['name']) ?></h3>
                            <span class="text-[11px] text-zinc-400"><?= e(substr($c['today_start'],0,5)) ?> - <?= e(substr($c['today_end'],0,5)) ?></span>
                        </div>
                        <div class="grid grid-cols-3 gap-2">
                            <a href="attendance.php?class_id=<?= $c['id'] ?>" class="text-center bg-amber-50 dark:bg-amber-900/20 text-amber-600 dark:text-amber-400 rounded-xl py-2 text-[11px] font-medium">حضور غیاب</a>
                            <a href="evaluation.php?class_id=<?= $c['id'] ?>" class="text-center bg-blue-50 dark:bg-blue-900/20 text-blue-600 dark:text-blue-400 rounded-xl py-2 text-[11px] font-medium">ارزشیابی</a>
                            <a href="scores.php?class_id=<?= $c['id'] ?>" class="text-center bg-green-50 dark:bg-green-900/20 text-green-600 dark:text-green-400 rounded-xl py-2 text-[11px] font-medium">نمرات</a>
                        </div>
                        <div class="mt-2">
                            <a href="homework.php?class_id=<?= $c['id'] ?>" class="block text-center bg-teal-50 dark:bg-teal-900/20 text-teal-600 dark:text-teal-400 rounded-xl py-2 text-[11px] font-medium">تکالیف</a>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>

        <!-- همه‌ی کلاس‌های من -->
        <div class="px-5 pb-6">
            <div class="teacher-section-title teacher-classes-title">
                <div>
                    <h2>کلاس‌های من</h2>
                    <p>مدیریت سریع کلاس‌ها و برنامه‌ی هفتگی</p>
                </div>
                <span><?= count($myClasses) ?> کلاس</span>
            </div>
            <div class="teacher-classes space-y-2">
                <?php foreach ($myClasses as $c): ?>
                <div class="teacher-class-card bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-3">
                    <div class="flex items-center justify-between mb-2">
                        <p class="text-sm font-medium text-zinc-800 dark:text-zinc-200"><?= e($c['name']) ?></p>
                    </div>
                    <!-- دسترسی همیشگی به مدیریت کلاس (نه فقط در روزهای کلاس) -->
                    <div class="grid grid-cols-4 gap-1.5 mb-2">
                        <a href="attendance.php?class_id=<?= $c['id'] ?>" class="text-center bg-amber-50 dark:bg-amber-900/20 text-amber-600 dark:text-amber-400 rounded-lg py-1.5 text-[10px] font-medium">حضور غیاب</a>
                        <a href="evaluation.php?class_id=<?= $c['id'] ?>" class="text-center bg-blue-50 dark:bg-blue-900/20 text-blue-600 dark:text-blue-400 rounded-lg py-1.5 text-[10px] font-medium">ارزشیابی</a>
                        <a href="scores.php?class_id=<?= $c['id'] ?>" class="text-center bg-green-50 dark:bg-green-900/20 text-green-600 dark:text-green-400 rounded-lg py-1.5 text-[10px] font-medium">نمرات</a>
                        <a href="homework.php?class_id=<?= $c['id'] ?>" class="text-center bg-teal-50 dark:bg-teal-900/20 text-teal-600 dark:text-teal-400 rounded-lg py-1.5 text-[10px] font-medium">تکالیف</a>
                    </div>
                    
                    <?php if (isset($classDaysMap[$c['id']])): ?>
                        <?php
                        $isRot   = ($c['schedule_type'] ?? 'fixed') === 'rotating';
                        $curWeek = $isRot ? ClassSchedule::currentWeekType($c) : null;
                        ?>
                        <?php if ($isRot): ?>
                        <div class="space-y-1.5">
                            <div class="flex items-center gap-1.5 text-[10px]">
                                <span class="bg-violet-50 dark:bg-violet-900/30 text-violet-600 dark:text-violet-400 px-2 py-0.5 rounded-full">برنامه‌ی چرخشی</span>
                                <?php if ($curWeek): ?>
                                <span class="text-zinc-400">این هفته: <b class="text-zinc-600 dark:text-zinc-300"><?= e(ClassSchedule::WEEK_LABELS[$curWeek]) ?></b></span>
                                <?php endif; ?>
                            </div>
                            <?php foreach (['A' => 'هفته‌ی صبح', 'B' => 'هفته‌ی بعدازظهر'] as $wk => $wkLabel): ?>
                                <?php
                                $wkRows = array_values(array_filter($classDaysMap[$c['id']], fn($d) => ($d['week_type'] ?? 'all') === $wk));
                                if (!$wkRows) continue;
                                $isNow = ($curWeek === $wk);
                                ?>
                                <div class="rounded-lg px-2 py-1.5 <?= $isNow ? 'bg-violet-50 dark:bg-violet-900/20 border border-violet-200 dark:border-violet-800' : 'bg-zinc-50 dark:bg-zinc-800/60' ?>">
                                    <p class="text-[10px] font-medium mb-0.5 <?= $isNow ? 'text-violet-600 dark:text-violet-400' : 'text-zinc-400' ?>"><?= e($wkLabel) ?><?= $isNow ? ' (این هفته)' : '' ?></p>
                                    <?php foreach ($wkRows as $day): ?>
                                    <p class="text-[11px] text-zinc-500 dark:text-zinc-400">
                                        <?= e($weekdays[$day['weekday']]) ?>:
                                        <span class="text-zinc-600 dark:text-zinc-300"><?= e(substr($day['start_time'],0,5)) ?> - <?= e(substr($day['end_time'],0,5)) ?></span>
                                    </p>
                                    <?php endforeach; ?>
                                </div>
                            <?php endforeach; ?>
                        </div>
                        <?php else: ?>
                        <div class="space-y-1">
                            <?php foreach ($classDaysMap[$c['id']] as $day): ?>
                                <p class="text-[11px] text-zinc-500 dark:text-zinc-400">
                                    <?= e($weekdays[$day['weekday']]) ?>: 
                                    <span class="text-zinc-600 dark:text-zinc-300"><?= e(substr($day['start_time'],0,5)) ?> - <?= e(substr($day['end_time'],0,5)) ?></span>
                                </p>
                            <?php endforeach; ?>
                        </div>
                        <?php endif; ?>
                        <p class="text-[11px] text-zinc-400 mt-1"><?= (int)$c['student_count'] ?> دانش‌آموز</p>
                    <?php else: ?>
                        <p class="text-[11px] text-zinc-400">برنامه زمانی تعریف نشده · <?= (int)$c['student_count'] ?> دانش‌آموز</p>
                    <?php endif; ?>
                </div>
                <?php endforeach; ?>
                <?php if (!$myClasses): ?>
                    <p class="teacher-empty-state text-xs text-zinc-400 text-center py-6">کلاسی به شما تخصیص داده نشده است.</p>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- Bottom Nav -->
    <nav class="teacher-bottom-nav fixed bottom-0 left-0 right-0 max-w-md mx-auto bg-white dark:bg-zinc-900 border-t border-zinc-200 dark:border-zinc-800 flex items-center justify-around py-3 px-2" aria-label="ناوبری اصلی">
        <a href="dashboard.php" class="flex flex-col items-center gap-1 text-blue-500">
            <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 12l2-2m0 0l7-7 7 7M5 10v10a1 1 0 001 1h3m10-11l2 2m-2-2v10a1 1 0 01-1 1h-3m-6 0a1 1 0 001-1v-4a1 1 0 011-1h2a1 1 0 011 1v4a1 1 0 001 1m-6 0h6"/></svg>
            <span class="text-[10px] font-medium">داشبورد</span>
        </a>
        <a href="messages.php" class="flex flex-col items-center gap-1 text-blue-500 relative">
           <span class="relative inline-block">
               <svg class="w-6 h-6 text-blue-500" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 10h.01M12 10h.01M16 10h.01M9 16H5a2 2 0 01-2-2V6a2 2 0 012-2h14a2 2 0 012 2v8a2 2 0 01-2 2h-5l-5 5v-5z"/></svg>
               <?php if ($unreadMessageCount > 0): ?>
               <span class="absolute -top-1.5 -right-2 bg-red-500 text-white text-[9px] min-w-[16px] h-4 px-1 rounded-full flex items-center justify-center"><?= $unreadMessageCount > 9 ? '۹+' : $unreadMessageCount ?></span>
               <?php endif; ?>
           </span>
            <span class="text-[10px] font-medium">پیام ها</span>
        </a>
        <a href="shad.php" class="flex flex-col items-center gap-1 text-zinc-400">
           <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 8h2a2 2 0 012 2v6a2 2 0 01-2 2h-2v4l-4-4H9a1.994 1.994 0 01-1.414-.586m0 0L11 14h4a2 2 0 002-2V6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h1v4l3.586-3.586z"/></svg>
            <span class="text-[10px]">گروه شاد</span>
        </a>
        <a href="../logout.php" class="flex flex-col items-center gap-1 text-zinc-400">
            <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1"/></svg>
            <span class="text-[10px]">خروج</span>
        </a>
    </nav>

    <?= theme_toggle_script() ?>
    <?= virtual_class_ui_assets() ?>
    <script src="../assets/js/date-picker.js?v=1.4"></script>

</body>
</html>
