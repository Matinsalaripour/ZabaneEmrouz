<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/ClassSchedule.php';
require_once __DIR__ . '/../includes/cancellations.php';
require_once __DIR__ . '/../includes/exams.php';
require_role(['parent']);

$settings = get_settings();
$appName  = $settings['app_name'] ?? 'آموزشگاه زبان';
$appLogo  = $settings['app_logo'] ?? null;
$user     = current_user();

// =====================================================================
// اطلاعیه‌ی قانون پرداخت شهریه — فقط ۵ بار اول «ورود» ولی نمایش داده شود
// =====================================================================
// شمارنده روی ردیف خودِ کاربر (users.tuition_notice_shown_count) نگه
// داشته می‌شود تا مستقل از مرورگر/دستگاه باشد. نمایش پیام فقط یک‌بار در
// هر «نشستِ ورود» اتفاق می‌افتد (نه در هر رفرش/بارگذاری داشبورد در همان
// نشست) — با کمک پرچم سشن tuition_notice_shown_this_session. تا وقتی
// این پرچم ست است، پیام دوباره نمایش داده نمی‌شود، حتی اگر رفرش شود؛
// با خروج و ورود دوباره (logout_user سشن را کامل پاک می‌کند)، پرچم از
// بین می‌رود و اگر شمارنده هنوز به ۵ نرسیده باشد، پیام دوباره (یک‌بار)
// نمایش داده می‌شود.
$showTuitionNotice = false;
if (empty($_SESSION['tuition_notice_shown_this_session'])) {
    $stmt = $pdo->prepare("SELECT tuition_notice_shown_count FROM users WHERE id = ?");
    $stmt->execute([$user['id']]);
    $tuitionNoticeCount = (int)($stmt->fetchColumn() ?: 0);
    if ($tuitionNoticeCount < 5) {
        $showTuitionNotice = true;
        $_SESSION['tuition_notice_shown_this_session'] = true;
        $stmt = $pdo->prepare("UPDATE users SET tuition_notice_shown_count = tuition_notice_shown_count + 1 WHERE id = ?");
        $stmt->execute([$user['id']]);
    }
}

// فرزندان این ولی
$stmt = $pdo->prepare("
    SELECT s.* FROM student_parent sp JOIN students s ON s.id = sp.student_id
    WHERE sp.parent_user_id = ? AND s.is_active = 1 ORDER BY s.full_name
");
$stmt->execute([$user['id']]);
$children = $stmt->fetchAll();

if (!$children) {
    // هیچ فرزندی متصل نیست
    $selectedChild = null;
} else {
    $selectedChildId = (int)($_GET['child_id'] ?? $children[0]['id']);
    $selectedChild = null;
    foreach ($children as $c) {
        if ($c['id'] == $selectedChildId) { $selectedChild = $c; break; }
    }
    if (!$selectedChild) { $selectedChild = $children[0]; }
}

$classInfo = null; $attendancePercent = null; $sessionCount = 0; $avgScore = null;

if ($selectedChild) {
    $stmt = $pdo->prepare("
        SELECT c.*, u.full_name AS teacher_name, bk.title AS book_title
        FROM class_students cs
        JOIN classes c ON c.id = cs.class_id
        LEFT JOIN teachers t ON t.id = c.teacher_id
        LEFT JOIN users u ON u.id = t.user_id
        LEFT JOIN books bk ON bk.id = c.book_id
        WHERE cs.student_id = ? AND cs.is_active = 1
        LIMIT 1
    ");
    $stmt->execute([$selectedChild['id']]);
    $classInfo = $stmt->fetch();

    // برنامه‌ی هفتگی کلاس فرزند (ثابت یا چرخشی صبح/بعدازظهر)
    $classScheduleRows = [];
    if ($classInfo) {
        $classScheduleRows = ClassSchedule::loadDaysMap($pdo, [(int)$classInfo['id']])[(int)$classInfo['id']] ?? [];
    }

    // آمار «حضور» و «جلسات» فقط برای جلساتِ کتابِ فعلیِ کلاس محاسبه می‌شود:
    // اگر مدیر کتاب کلاس را عوض کند، این آمار از تاریخ تغییر کتاب دوباره
    // از صفر شمارش می‌شود (چون هر جلسه در لحظه‌ی ساخت، book_id فعلی کلاس
    // را می‌گیرد و book_assigned_at دقیقاً همان تاریخ تغییر کتاب است).
    $counts = ['present'=>0,'absent'=>0,'excused'=>0,'late'=>0];
    if ($classInfo && $classInfo['book_id']) {
        $stmt = $pdo->prepare("
            SELECT a.status, COUNT(*) c
            FROM attendance a
            JOIN class_sessions cs ON cs.id = a.session_id
            WHERE a.student_id = ?
              AND cs.book_id = ?
              AND (? IS NULL OR cs.session_date >= DATE(?))
            GROUP BY a.status
        ");
        $stmt->execute([$selectedChild['id'], $classInfo['book_id'], $classInfo['book_assigned_at'], $classInfo['book_assigned_at']]);
        foreach ($stmt->fetchAll() as $row) { $counts[$row['status']] = (int)$row['c']; }
    }
    $sessionCount = array_sum($counts);
    $attendancePercent = $sessionCount > 0 ? round(($counts['present'] / $sessionCount) * 100) : null;

    // میانگین نمرات هم به همین شکل: فقط نمرات ثبت‌شده برای کتاب فعلی کلاس
    $avgScore = null;
    if ($classInfo && $classInfo['book_id']) {
        $stmt = $pdo->prepare("SELECT AVG(total_score) a FROM term_scores WHERE student_id=? AND book_id=? AND total_score IS NOT NULL");
        $stmt->execute([$selectedChild['id'], $classInfo['book_id']]);
        $avgRow = $stmt->fetch();
        $avgScore = $avgRow['a'] !== null ? round((float)$avgRow['a'], 1) : null;
    }

    // پیام‌های خوانده‌نشده — بر اساس message_reads مخصوص همین والد
    // (ستون is_read روی خود پیام اینجا بی‌ربط است چون آن برای پیام‌های
    // خطاب به معلم/مدیر استفاده می‌شود، نه پیام‌هایی که والد دریافت می‌کند)
    $stmt = $pdo->prepare("
        SELECT COUNT(*) c FROM messages m
        LEFT JOIN message_reads mr ON mr.message_id = m.id AND mr.parent_user_id = ?
        WHERE m.recipient_role = 'parent'
        AND (m.student_id = ? OR m.class_id = (SELECT class_id FROM class_students WHERE student_id=? AND is_active=1 LIMIT 1))
        AND mr.read_at IS NULL
    ");
    $stmt->execute([$user['id'], $selectedChild['id'], $selectedChild['id']]);
    $unreadMessages = (int)$stmt->fetchColumn();
}
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" class="<?= html_theme_class() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>پنل اولیا | <?= e($appName) ?></title>
    <link rel="manifest" href="<?= BASE_URL ?>/manifest.php">
    <meta name="theme-color" content="#18181b">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <link rel="apple-touch-icon" href="<?= BASE_URL ?>/assets/images/icon-192.png">
    <link href="../assets/css/style.css" rel="stylesheet">
    <script src="../assets/js/tailwind.js"></script>
    <script>tailwind.config = { darkMode: 'class' };</script>
</head>
<body class="bg-zinc-100 dark:bg-zinc-950">
    <div class="max-w-md mx-auto min-h-screen bg-white dark:bg-zinc-900 pb-24">

        <!-- Header -->
        <header class="bg-gradient-to-b from-zinc-900 to-zinc-800 dark:from-zinc-950 dark:to-zinc-900 px-5 pt-12 pb-8">
            <div class="flex items-center justify-between mb-8">
                <div class="flex items-center gap-3">
                    <div class="w-11 h-11 rounded-full bg-gradient-to-br from-blue-500 to-violet-600 flex items-center justify-center text-white text-sm font-medium">
                        <?= e(mb_substr($user['full_name'],0,2)) ?>
                    </div>
                    <div>
                        <h1 class="text-white text-sm font-medium"><?= e($user['full_name']) ?></h1>
                        <p class="text-zinc-400 text-xs mt-0.5">ولی دانش‌آموز</p>
                    </div>
                </div>
                <button onclick="toggleTheme()" class="w-9 h-9 rounded-full bg-zinc-800 flex items-center justify-center text-zinc-400">
                    <svg class="w-4 h-4 hidden dark:block" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 3v1m0 16v1m9-9h-1M4 12H3m15.364 6.364l-.707-.707M6.343 6.343l-.707-.707m12.728 0l-.707.707M6.343 17.657l-.707.707M16 12a4 4 0 11-8 0 4 4 0 018 0z"/></svg>
                    <svg class="w-4 h-4 block dark:hidden" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20.354 15.354A9 9 0 018.646 3.646 9.003 9.003 0 0012 21a9.003 9.003 0 008.354-5.646z"/></svg>
                </button>
            </div>

          <?php if ($selectedChild): ?>
    <div class="bg-zinc-800/50 dark:bg-zinc-800/30 rounded-2xl p-4 backdrop-blur-sm border border-zinc-700/50">
        <div class="flex items-center gap-3 mb-3">
            <!-- Avatar Section -->
            <div class="w-10 h-10 rounded-full overflow-hidden bg-zinc-700 border border-zinc-600 flex-shrink-0">
                <img src="<?= !empty($selectedChild['avatar']) ? '/assets/avatars/students/'.e($selectedChild['avatar']) : 'https://ui-avatars.com/api/?name=' . urlencode($selectedChild['full_name']) . '&background=random' ?>" 
                     alt="<?= e($selectedChild['full_name']) ?>" 
                     class="w-full h-full object-cover">
            </div>

            <div class="flex-1">
                <div class="flex items-center justify-between">
                    <h2 class="text-white font-medium"><?= e($selectedChild['full_name']) ?></h2>
                    <?php if (count($children) > 1): ?>
                    <form method="GET">
                        <select name="child_id" onchange="this.form.submit()" class="bg-zinc-700/50 text-white text-xs rounded-full px-3 py-1 outline-none">
                            <?php foreach ($children as $c): ?>
                            <option value="<?= $c['id'] ?>" <?= $c['id']==$selectedChild['id']?'selected':'' ?>><?= e($c['full_name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </form>
                    <?php else: ?>
                    <span class="text-xs text-zinc-400 bg-zinc-700/50 px-2 py-1 rounded-full">دانش‌آموز</span>
                    <?php endif; ?>
                </div>
                <div class="flex items-center gap-4 text-xs text-zinc-400 mt-1">
                    <span><?= e($classInfo['name'] ?? 'بدون کلاس') ?></span>
                    <?php if ($classInfo): ?>
                    <span>•</span>
                    <span>مدرس: <?= e($classInfo['teacher_name'] ?? 'تعیین‌نشده') ?></span>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
<?php else: ?>
    <div class="bg-zinc-800/50 rounded-2xl p-4 text-center text-zinc-400 text-xs">
        هنوز دانش‌آموزی به حساب شما متصل نشده است.
    </div>
<?php endif; ?>

        </header>

        <?= get_parent_high_debt_banner_html($pdo, $user) ?>

        <?php $cancelBanner = cancel_parent_banner_html($pdo, $children) . exam_parent_banner_html($pdo, $children); if ($cancelBanner): ?>
        <div class="relative z-10 pb-8"><?= $cancelBanner ?></div>
        <?php endif; ?>

        <?php if ($selectedChild): ?>
        <!-- Stats -->
        <div class="px-5 -mt-6">
            <div class="bg-white dark:bg-zinc-800 rounded-2xl shadow-lg dark:shadow-none p-5 grid grid-cols-3 gap-4 border border-zinc-200 dark:border-zinc-700">
                <div class="text-center">
                    <div class="text-2xl font-bold text-zinc-900 dark:text-white mb-1"><?= $attendancePercent !== null ? $attendancePercent.'%' : '—' ?></div>
                    <div class="text-xs text-zinc-500 dark:text-zinc-400">حضور</div>
                </div>
                <div class="text-center border-r border-l border-zinc-200 dark:border-zinc-700">
                    <div class="text-2xl font-bold text-zinc-900 dark:text-white mb-1"><?= $sessionCount ?></div>
                    <div class="text-xs text-zinc-500 dark:text-zinc-400">جلسات</div>
                </div>
                <div class="text-center">
                    <div class="text-2xl font-bold text-zinc-900 dark:text-white mb-1"><?= $avgScore !== null ? $avgScore : '—' ?></div>
                    <div class="text-xs text-zinc-500 dark:text-zinc-400">میانگین</div>
                </div>
            </div>
        </div>

        <!-- برنامه‌ی هفتگی کلاس -->
        <?php if (!empty($classScheduleRows)): ?>
        <?php
        $weekdaysFa = ClassSchedule::WEEKDAYS;
        $isRotP   = ($classInfo['schedule_type'] ?? 'fixed') === 'rotating';
        $curWeekP = $isRotP ? ClassSchedule::currentWeekType($classInfo) : null;
        $sortDays = function (array $rows) {
            $order = array_flip(ClassSchedule::DISPLAY_ORDER);
            usort($rows, fn($a, $b) => ($order[$a['weekday']] ?? 9) <=> ($order[$b['weekday']] ?? 9));
            return $rows;
        };
        ?>
        <div class="px-5 pt-5">
            <div class="bg-white dark:bg-zinc-800 rounded-2xl border border-zinc-200 dark:border-zinc-700 p-4">
                <div class="flex items-center justify-between mb-3">
                    <h3 class="text-xs font-medium text-zinc-500 dark:text-zinc-400">برنامه‌ی کلاس</h3>
                    <?php if ($isRotP): ?>
                    <span class="text-[10px] bg-violet-50 dark:bg-violet-900/30 text-violet-600 dark:text-violet-400 px-2 py-0.5 rounded-full">چرخشی</span>
                    <?php endif; ?>
                </div>
                <?php if ($isRotP): ?>
                    <?php if ($curWeekP): ?>
                    <p class="text-[11px] text-zinc-500 dark:text-zinc-400 mb-2">این هفته: <b class="text-zinc-800 dark:text-zinc-200"><?= e(ClassSchedule::WEEK_LABELS[$curWeekP]) ?></b> — هفته‌ها یک‌درمیان جابه‌جا می‌شوند.</p>
                    <?php endif; ?>
                    <div class="space-y-2">
                    <?php foreach (['A' => 'هفته‌ی صبح', 'B' => 'هفته‌ی بعدازظهر'] as $wk => $wkLabel):
                        $wkRows = $sortDays(array_values(array_filter($classScheduleRows, fn($d) => ($d['week_type'] ?? 'all') === $wk)));
                        if (!$wkRows) continue;
                        $isNowP = ($curWeekP === $wk);
                    ?>
                        <div class="rounded-xl px-3 py-2 <?= $isNowP ? 'bg-violet-50 dark:bg-violet-900/20 border border-violet-200 dark:border-violet-800' : 'bg-zinc-50 dark:bg-zinc-900/40' ?>">
                            <p class="text-[10px] font-medium mb-1 <?= $isNowP ? 'text-violet-600 dark:text-violet-400' : 'text-zinc-400' ?>"><?= e($wkLabel) ?><?= $isNowP ? ' (این هفته)' : '' ?></p>
                            <?php foreach ($wkRows as $d): ?>
                            <div class="flex items-center justify-between text-xs text-zinc-700 dark:text-zinc-300 py-0.5">
                                <span><?= e($weekdaysFa[$d['weekday']]) ?></span>
                                <span dir="ltr"><?= e(ClassSchedule::hm($d['start_time'])) ?> - <?= e(ClassSchedule::hm($d['end_time'])) ?></span>
                            </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endforeach; ?>
                    </div>
                <?php else: ?>
                    <div class="space-y-1">
                    <?php foreach ($sortDays($classScheduleRows) as $d): ?>
                        <div class="flex items-center justify-between text-xs text-zinc-700 dark:text-zinc-300 py-0.5">
                            <span><?= e($weekdaysFa[$d['weekday']]) ?></span>
                            <span dir="ltr"><?= e(ClassSchedule::hm($d['start_time'])) ?> - <?= e(ClassSchedule::hm($d['end_time'])) ?></span>
                        </div>
                    <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>

        <!-- Navigation Grid -->
        <div class="px-5 py-6">
            <div class="grid grid-cols-3 gap-3">
                <a href="attendance.php?child_id=<?= $selectedChild['id'] ?>" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-blue-500 transition-all active:scale-95">
                    <div class="w-12 h-12 rounded-xl bg-blue-500 flex items-center justify-center">
                        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
                    </div>
                    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">حضور و غیاب</span>
                </a>
                  <a href="homework.php?child_id=<?= $selectedChild['id'] ?>" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-teal-500 transition-all active:scale-95">
                    <div class="w-12 h-12 rounded-xl bg-teal-500 flex items-center justify-center">
                        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-3 7h3m-3 4h3m-6-4h.01M9 16h.01"/></svg>
                    </div>
                    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">تکالیف</span>
                </a>
                <a href="scores.php?child_id=<?= $selectedChild['id'] ?>" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-green-500 transition-all active:scale-95">
                    <div class="w-12 h-12 rounded-xl bg-green-500 flex items-center justify-center">
                        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z"/></svg>
                    </div>
                    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">نمرات</span>
                </a>
                <a href="messages.php?child_id=<?= $selectedChild['id'] ?>" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-purple-500 transition-all active:scale-95 relative">
                    <?php if ($unreadMessages > 0): ?>
                    <div class="absolute -top-1.5 -left-1.5 w-5 h-5 bg-red-500 rounded-full flex items-center justify-center">
                        <span class="text-white text-xs font-bold"><?= $unreadMessages ?></span>
                    </div>
                    <?php endif; ?>
                    <div class="w-12 h-12 rounded-xl bg-purple-500 flex items-center justify-center">
                        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 10h.01M12 10h.01M16 10h.01M9 16H5a2 2 0 01-2-2V6a2 2 0 012-2h14a2 2 0 012 2v8a2 2 0 01-2 2h-5l-5 5v-5z"/></svg>
                    </div>
                    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">پیام‌ها</span>
                </a>
                <a href="report_card.php?child_id=<?= $selectedChild['id'] ?>" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-amber-500 transition-all active:scale-95">
                    <div class="w-12 h-12 rounded-xl bg-amber-500 flex items-center justify-center">
                        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/></svg>
                    </div>
                    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">کارنامه</span>
                </a>
                <a href="statement.php?child_id=<?= $selectedChild['id'] ?>" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-lime-500 transition-all active:scale-95">
                    <div class="w-12 h-12 rounded-xl bg-lime-600 flex items-center justify-center">
                        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 9V7a4 4 0 00-8 0v2M5 9h14l1 11H4L5 9z"/>
                        </svg>
                    </div>
                    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">شهریه</span>
                </a>
                <a href="about.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-sky-500 transition-all active:scale-95">
    <div class="w-12 h-12 rounded-xl bg-sky-500 flex items-center justify-center">
        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/>
        </svg>
    </div>
    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">درباره ما</span>
</a>
<a href="podcast.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-fuchsia-500 transition-all active:scale-95">
    <div class="w-12 h-12 rounded-xl bg-fuchsia-500 flex items-center justify-center">
        <svg class="w-6 h-6 text-white" fill="currentColor" viewBox="0 0 24 24"><path d="M12 3c-4.97 0-9 4.03-9 9a9 9 0 0018 0c0-4.97-4.03-9-9-9zm0 3a1 1 0 011 1v5a1 1 0 01-.293.707l-3 3a1 1 0 01-1.414-1.414L11 11.586V7a1 1 0 011-1z"/></svg>
    </div>
    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">پادکست</span>
</a>
<?php
// تعداد مشاوره‌های تأییدشده‌ی دیده‌نشده برای فرزند انتخاب‌شده (نشانگر روی آیکون مشاوره)
$counselUnseen = 0;
try {
    $st = $pdo->prepare("SELECT COUNT(*) FROM counseling_notes n
        WHERE n.status = 'approved'
          AND ( n.student_id = ? OR (n.student_id IS NULL AND n.class_id IN (SELECT class_id FROM class_students WHERE student_id = ? AND is_active = 1)) )
          AND NOT EXISTS (SELECT 1 FROM counseling_seen cs WHERE cs.user_id = ? AND cs.note_id = n.id)");
    $st->execute([(int)$selectedChild['id'], (int)$selectedChild['id'], (int)$user['id']]);
    $counselUnseen = (int)$st->fetchColumn();
} catch (Throwable $e) { /* migration 10 هنوز اجرا نشده */ }
?>
<a href="counseling.php?child_id=<?= (int)$selectedChild['id'] ?>" class="relative bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-pink-500 transition-all active:scale-95">
    <?php if ($counselUnseen > 0): ?><span class="absolute top-2 left-2 min-w-[20px] h-5 px-1.5 rounded-full bg-red-500 text-white text-[10px] font-bold flex items-center justify-center"><?= $counselUnseen ?></span><?php endif; ?>
    <div class="w-12 h-12 rounded-xl bg-pink-500 flex items-center justify-center">
        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 10h.01M12 10h.01M16 10h.01M9 16H5a2 2 0 01-2-2V6a2 2 0 012-2h14a2 2 0 012 2v8a2 2 0 01-2 2h-5l-5 5v-5z"/></svg>
    </div>
    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">مشاوره</span>
</a>
<a href="../fingerprint.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-indigo-500 transition-all active:scale-95">
    <div class="w-12 h-12 rounded-xl bg-indigo-500 flex items-center justify-center">
        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 11c0 3.517-1.009 6.799-2.753 9.571m-3.44-2.04l.054-.09A13.916 13.916 0 008 11a4 4 0 118 0c0 1.017-.07 2.019-.203 3m-2.118 6.844A21.88 21.88 0 0015.171 17m3.839 1.132c.645-2.266.99-4.659.99-7.132A8 8 0 008 4.07M3 15.364c.64-1.319 1-2.8 1-4.364 0-1.457.39-2.823 1.07-4"/></svg>
    </div>
    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">ورود با اثر انگشت</span>
</a>
<a href="ranking.php?child_id=<?= (int)$selectedChild['id'] ?>" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-amber-500 transition-all active:scale-95">
    <div class="w-12 h-12 rounded-xl bg-amber-500 flex items-center justify-center">
        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 3v4M3 5h4M6 17v4m-2-2h4m5-16l2.286 6.857L21 12l-5.714 2.143L13 21l-2.286-6.857L5 12l5.714-2.143L13 3z"/></svg>
    </div>
    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">فعال‌ترین‌ها</span>
</a>
<a href="class_toppers.php?child_id=<?= (int)$selectedChild['id'] ?>" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-violet-500 transition-all active:scale-95">
    <div class="w-12 h-12 rounded-xl bg-violet-500 flex items-center justify-center">
        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 3l2.2 5.2L20 9l-4.3 3.8 1.2 5.7L12 15.6l-4.9 2.9 1.2-5.7L4 9l5.8-.8L12 3z"/></svg>
    </div>
    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">برترین‌های کلاس</span>
</a>
<a href="quiz.php?child_id=<?= (int)$selectedChild['id'] ?>" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-blue-500 transition-all active:scale-95">
    <div class="w-12 h-12 rounded-xl bg-blue-500 flex items-center justify-center">
        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4M7.835 4.697a3.42 3.42 0 001.946-.806 3.42 3.42 0 014.438 0 3.42 3.42 0 001.946.806 3.42 3.42 0 013.138 3.138 3.42 3.42 0 00.806 1.946 3.42 3.42 0 010 4.438 3.42 3.42 0 00-.806 1.946 3.42 3.42 0 01-3.138 3.138 3.42 3.42 0 00-1.946.806 3.42 3.42 0 01-4.438 0 3.42 3.42 0 00-1.946-.806 3.42 3.42 0 01-3.138-3.138 3.42 3.42 0 00-.806-1.946 3.42 3.42 0 010-4.438 3.42 3.42 0 00.806-1.946 3.42 3.42 0 013.138-3.138z"/></svg>
    </div>
    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">آزمون تستی</span>
</a>
<a href="leitner.php?child_id=<?= (int)$selectedChild['id'] ?>" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-orange-500 transition-all active:scale-95">
    <div class="w-12 h-12 rounded-xl bg-orange-500 flex items-center justify-center">
        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4"/></svg>
    </div>
    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">جعبه لایتنر</span>
</a>


            </div>
        </div>
        <?php endif; ?>
    </div>

    <!-- Bottom Nav -->
    <nav class="fixed bottom-0 left-0 right-0 max-w-md mx-auto bg-white dark:bg-zinc-900 border-t border-zinc-200 dark:border-zinc-800 flex items-center justify-around py-3 px-2">
        <a href="dashboard.php" class="flex flex-col items-center gap-1 text-blue-500">
            <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 12l2-2m0 0l7-7 7 7M5 10v10a1 1 0 001 1h3m10-11l2 2m-2-2v10a1 1 0 01-1 1h-3m-6 0a1 1 0 001-1v-4a1 1 0 011-1h2a1 1 0 011 1v4a1 1 0 001 1m-6 0h6"/></svg>
            <span class="text-[10px] font-medium">داشبورد</span>
        </a>
        <a href="shad.php?child_id=<?= (int)$selectedChild['id'] ?>" class="flex flex-col items-center gap-1 text-zinc-400">
           <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 8h2a2 2 0 012 2v6a2 2 0 01-2 2h-2v4l-4-4H9a1.994 1.994 0 01-1.414-.586m0 0L11 14h4a2 2 0 002-2V6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h1v4l3.586-3.586z"/></svg>
            <span class="text-[10px]">گروه شاد</span>
        </a>
        <a href="change_password.php" class="flex flex-col items-center gap-1 text-zinc-400">
    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z"/></svg>
    <span class="text-[10px]">رمز عبور</span>
</a>

        <a href="../logout.php" class="flex flex-col items-center gap-1 text-zinc-400">
            <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1"/></svg>
            <span class="text-[10px]">خروج</span>
        </a>
        
    </nav>

    <?php if ($showTuitionNotice): ?>
    <!-- اطلاعیه‌ی قانون پرداخت شهریه (فقط ۵ بار اول ورود ولی) -->
    <div id="tuitionNoticeModal" class="fixed inset-0 bg-black/50 z-[60] flex items-end sm:items-center justify-center px-4">
        <div class="bg-white dark:bg-zinc-900 w-full max-w-sm rounded-t-3xl sm:rounded-3xl p-6 max-h-[90vh] overflow-y-auto text-center shadow-2xl">
            <div class="w-14 h-14 mx-auto mb-4 rounded-full bg-amber-100 dark:bg-amber-500/10 flex items-center justify-center">
                <svg class="w-7 h-7 text-amber-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v3.75m0 3.75h.007v.008H12v-.008zM21 12a9 9 0 11-18 0 9 9 0 0118 0z"/>
                </svg>
            </div>
            <h2 class="text-base font-semibold text-zinc-900 dark:text-white mb-3">توجه: قانون پرداخت شهریه</h2>
            <p class="text-sm leading-7 text-zinc-600 dark:text-zinc-300 mb-6">
                طبق قانون مراکز غیر دولتی، شهریه باید در ابتدای هر ترم پرداخت شود و اگر حتی ۱ جلسه در کلاس شرکت کنید، موظف به پرداخت شهریه کامل آن ترم می‌باشید.
            </p>
            <button onclick="document.getElementById('tuitionNoticeModal').remove()"
                class="w-full py-3 rounded-xl bg-zinc-900 dark:bg-white text-white dark:text-zinc-900 text-sm font-medium">
                متوجه شدم
            </button>
        </div>
    </div>
    <?php endif; ?>

    <?= theme_toggle_script() ?>
    <script src="../assets/js/date-picker.js?v=1.4"></script>

</body>
</html>