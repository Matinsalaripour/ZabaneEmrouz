<?php
require_once __DIR__ . '/../config.php';
require_role(['admin']);
require_once __DIR__ . '/../includes/ui.php';
require_once __DIR__ . '/../includes/admin_icons.php';
$__tileIcons = admin_icons_load($pdo);
if ($__tileIcons) ob_start(fn($html) => admin_icons_filter($html, $__tileIcons));   // اعمال آیکون‌های سفارشی کاشی‌ها

// «نادیده گرفتن» هشدار نبودنِ شهریه برای یک کلاس
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'ack_tuition_warning') {
    try {
        $pdo->prepare("UPDATE classes SET tuition_warning_ack_at = pending_term_rollover_at WHERE id = ?")->execute([(int)($_POST['class_id'] ?? 0)]);
    } catch (Throwable $e) {}
    redirect('admin/dashboard.php');
}

$settings = get_settings();
$appName  = $settings['app_name'] ?? 'آموزشگاه زبان';
$appLogo  = $settings['app_logo'] ?? null;
$user     = current_user();

// ---- آمار کلی داشبورد ----
$totalClasses  = (int)$pdo->query("SELECT COUNT(*) c FROM classes WHERE is_active = 1")->fetch()['c'];
$totalStudents = (int)$pdo->query("SELECT COUNT(*) c FROM students WHERE is_active = 1")->fetch()['c'];
$totalTeachers = (int)$pdo->query("SELECT COUNT(*) c FROM teachers t JOIN users u ON u.id = t.user_id WHERE u.is_active = 1")->fetch()['c'];
// بالای فایل، کنار بقیه query‌ها:
$pendingScores = (int)$pdo->query("SELECT COUNT(*) c FROM term_scores WHERE admin_approved = 0")->fetch()['c'];

// غایبین امروز: غیرموجه (absent) + موجه (excused)
$totalAbsences = (int)$pdo->query("
    SELECT COUNT(*) c FROM attendance a
    JOIN class_sessions cs ON cs.id = a.session_id
    WHERE a.status IN ('absent','excused') AND cs.session_date = CURDATE()
")->fetch()['c'];
$totalExcused = (int)$pdo->query("
    SELECT COUNT(*) c FROM attendance a
    JOIN class_sessions cs ON cs.id = a.session_id
    WHERE a.status = 'excused' AND cs.session_date = CURDATE()
")->fetch()['c'];
$totalLate     = (int)$pdo->query("
    SELECT COUNT(*) c FROM attendance a
    JOIN class_sessions cs ON cs.id = a.session_id
    WHERE a.status = 'late' AND cs.session_date = CURDATE()
")->fetch()['c'];

// ---- کلاس‌هایی که معلم نمرات پایان‌ترم را نهایی کرده و منتظر تعیین
// کتاب/ترم جدید توسط مدیر هستند (جایگزین «میانگین نمرات» در بالای داشبورد) ----
$pendingRolloverClasses = $pdo->query("
    SELECT c.id, c.name, u.full_name AS teacher_name
    FROM classes c
    LEFT JOIN teachers tc ON tc.id = c.teacher_id
    LEFT JOIN users u ON u.id = tc.user_id
    WHERE c.pending_term_rollover = 1
    ORDER BY c.pending_term_rollover_at DESC
")->fetchAll();
$pendingRolloverCount = count($pendingRolloverClasses);

// ---- هشدار: معلم پایان ترم را اعلام کرده، ۳ روز گذشته و برای آن کلاس هنوز شهریه‌ای ثبت نشده ----
// (اعلام = نهایی‌کردن نمرات پایان‌ترم توسط معلم؛ فقط اعلام‌های ۶۰ روز اخیر)
try {
    $tuitionWarnings = $pdo->query("
        SELECT c.id, c.name, c.pending_term_rollover_at
        FROM classes c
        WHERE c.is_active = 1
          AND c.pending_term_rollover_at IS NOT NULL
          AND c.pending_term_rollover_at <= DATE_SUB(NOW(), INTERVAL 3 DAY)
          AND c.pending_term_rollover_at >= DATE_SUB(NOW(), INTERVAL 60 DAY)
          AND c.pending_term_rollover_at >= COALESCE((SELECT tuition_warning_since FROM app_settings ORDER BY id DESC LIMIT 1), '2000-01-01')
          AND (c.tuition_warning_ack_at IS NULL OR c.tuition_warning_ack_at < c.pending_term_rollover_at)
          AND NOT EXISTS (SELECT 1 FROM tuitions t WHERE t.class_id = c.id AND t.created_at >= c.pending_term_rollover_at)
        ORDER BY c.pending_term_rollover_at ASC
    ")->fetchAll();
} catch (Throwable $e) { $tuitionWarnings = []; }   // قبل از migration 9

// ---- بدهکاران با بدهی بالا (بر اساس آستانه‌ی تنظیم‌شده در تنظیمات) ----
require_once __DIR__ . '/../includes/Accounting.php';
$acc = new Accounting($pdo);
$highBalanceThreshold = isset($settings['high_balance_threshold']) && $settings['high_balance_threshold'] !== null
    ? (int)$settings['high_balance_threshold'] : null;
$highBalanceDebtorsCount = $highBalanceThreshold ? count($acc->getHighBalanceDebtors($highBalanceThreshold)) : 0;

// ---- آخرین غیبت‌ها (برای نمایش سریع) ----
// همه‌ی غایبین امروز (موجه و غیرموجه)؛ اگر امروز غایبی نبود، آخرین غیبت‌ها نمایش داده می‌شود
$absenceSql = "
    SELECT s.full_name, cs.session_date, c.name AS class_name, a.status
    FROM attendance a
    JOIN students s ON s.id = a.student_id
    JOIN class_sessions cs ON cs.id = a.session_id
    JOIN classes c ON c.id = cs.class_id
    WHERE a.status IN ('absent','excused')";
$recentAbsences = $pdo->query($absenceSql . " AND cs.session_date = CURDATE() ORDER BY c.name, s.full_name")->fetchAll();
$absencesAreToday = (bool)$recentAbsences;
if (!$recentAbsences) {
    $recentAbsences = $pdo->query($absenceSql . " ORDER BY cs.session_date DESC, a.id DESC LIMIT 15")->fetchAll();
}
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" class="<?= html_theme_class() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>داشبورد مدیر | <?= e($appName) ?></title>
    <link rel="manifest" href="<?= BASE_URL ?>/manifest.php">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <link rel="apple-touch-icon" href="<?= BASE_URL ?>/assets/images/icon-192.png">
    <meta name="theme-color" content="#18181b">
    <link href="../assets/css/style.css" rel="stylesheet">
    <link href="../assets/css/admin-desktop-scale.css" rel="stylesheet">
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
                        <h1 class="text-white text-sm font-medium"><?= e($user['full_name']) ?></h1>
                        <p class="text-zinc-400 text-xs mt-0.5">مدیر سیستم</p>
                    </div>
                </div>
                <button onclick="toggleTheme()" class="w-9 h-9 rounded-full bg-zinc-800 flex items-center justify-center text-zinc-400 hover:text-white transition-colors">
                    <svg class="w-4 h-4 hidden dark:block" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 3v1m0 16v1m9-9h-1M4 12H3m15.364 6.364l-.707-.707M6.343 6.343l-.707-.707m12.728 0l-.707.707M6.343 17.657l-.707.707M16 12a4 4 0 11-8 0 4 4 0 018 0z"/></svg>
                    <svg class="w-4 h-4 block dark:hidden" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20.354 15.354A9 9 0 018.646 3.646 9.003 9.003 0 0012 21a9.003 9.003 0 008.354-5.646z"/></svg>
                </button>
            </div>
            <p class="text-zinc-300 text-sm"><?= e($appName) ?></p>
        </header>

        <!-- Stats -->
        <div class="px-5 -mt-6">
            <div class="bg-white dark:bg-zinc-800 rounded-2xl shadow-lg dark:shadow-none p-5 grid grid-cols-3 gap-y-4 border border-zinc-200 dark:border-zinc-700">
                <div class="text-center">
                    <div class="text-xl font-bold text-zinc-900 dark:text-white mb-1"><?= $totalClasses ?></div>
                    <div class="text-[11px] text-zinc-500 dark:text-zinc-400">کلاس‌ها</div>
                </div>
                <div class="text-center border-r border-l border-zinc-200 dark:border-zinc-700">
                    <div class="text-xl font-bold text-zinc-900 dark:text-white mb-1"><?= $totalStudents ?></div>
                    <div class="text-[11px] text-zinc-500 dark:text-zinc-400">دانش‌آموزان</div>
                </div>
                <div class="text-center">
                    <div class="text-xl font-bold text-zinc-900 dark:text-white mb-1"><?= $totalTeachers ?></div>
                    <div class="text-[11px] text-zinc-500 dark:text-zinc-400">معلمان</div>
                </div>
                <a href="attendance_today.php" class="text-center block">
                    <div class="text-xl font-bold text-red-500 mb-1"><?= $totalAbsences ?></div>
                    <div class="text-[11px] text-zinc-500 dark:text-zinc-400">غیبت‌های امروز</div>
                    <?php if ($totalAbsences > 0): ?><div class="text-[9px] text-zinc-400 mt-0.5"><?= $totalAbsences - $totalExcused ?> غیرموجه · <?= $totalExcused ?> موجه</div><?php endif; ?>
                </a>
                <a href="attendance_today.php" class="text-center border-r border-l border-zinc-200 dark:border-zinc-700 block">
                    <div class="text-xl font-bold text-amber-500 mb-1"><?= $totalLate ?></div>
                    <div class="text-[11px] text-zinc-500 dark:text-zinc-400">تأخیرهای امروز</div>
                </a>
                <div class="text-center">
                    <div class="text-xl font-bold text-zinc-900 dark:text-white mb-1"><?= date('H:i') ?></div>
                    <div class="text-[11px] text-zinc-500 dark:text-zinc-400">به‌روزرسانی</div>
                </div>
            </div>
        </div>

        <!-- هشدار: کلاس‌هایی که نمرات پایان‌ترم‌شان نهایی شده و منتظر تعیین کتاب/ترم جدید هستند -->
        <?php foreach ($tuitionWarnings as $tw): ?>
        <div class="mx-5 mb-3 bg-red-50 dark:bg-red-900/20 border border-red-300 dark:border-red-800 rounded-2xl px-4 py-3 flex items-center gap-3">
            <svg class="w-5 h-5 text-red-500 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z"/></svg>
            <a href="tuitions.php" class="flex-1 min-w-0">
                <p class="text-sm font-medium text-red-700 dark:text-red-300">مدیر جان برای کلاس <?= e(ui_class_number((string)$tw['name'])) ?> شهریه ثبت نکردی</p>
                <p class="text-[10px] text-red-500/80">پایان ترم این کلاس <?= e(ui_fa_digits((string)max(3, (int)floor((time() - strtotime($tw['pending_term_rollover_at'])) / 86400)))) ?> روز پیش اعلام شده است.</p>
            </a>
            <form method="POST" class="shrink-0" onsubmit="return confirm('این هشدار برای این کلاس نادیده گرفته شود؟')">
                <input type="hidden" name="action" value="ack_tuition_warning"><input type="hidden" name="class_id" value="<?= (int)$tw['id'] ?>">
                <button type="submit" class="text-[10px] text-red-500 border border-red-300 dark:border-red-700 rounded-lg px-2 py-1">نادیده گرفتن</button>
            </form>
        </div>
        <?php endforeach; ?>

        <?php if ($pendingRolloverCount > 0): ?>
        <div class="px-5 mt-4">
            <a href="classes.php?pending=1" class="flex items-center justify-between bg-amber-50 dark:bg-amber-900/20 rounded-2xl border border-amber-200 dark:border-amber-900/40 px-4 py-3.5">
                <div class="flex items-center gap-3">
                    <div class="w-9 h-9 rounded-full bg-amber-500 flex items-center justify-center shrink-0">
                        <svg class="w-4.5 h-4.5 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                    </div>
                    <div>
                        <p class="text-sm font-medium text-amber-700 dark:text-amber-400">بخش ۱: نمرات پایان‌ترم این کلاس‌ها توسط معلمان ثبت شده و نیاز به تعیین کتاب و ترم جدید دارند.</p>
                        <p class="text-[11px] text-amber-600/80 dark:text-amber-400/70 mt-0.5"><?= number_format($pendingRolloverCount) ?> کلاس — <?= e(implode('، ', array_column(array_slice($pendingRolloverClasses, 0, 3), 'name'))) ?><?= $pendingRolloverCount > 3 ? ' و ...' : '' ?></p>
                    </div>
                </div>
                <svg class="w-4 h-4 text-amber-500 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7"/></svg>
            </a>
        </div>
        <?php endif; ?>

        <!-- بدهکاران با بدهی بالا (فقط وقتی آستانه تنظیم شده و بدهکاری وجود دارد نمایش داده می‌شود) -->
        <?php if ($highBalanceThreshold && $highBalanceDebtorsCount > 0): ?>
        <div class="px-5 mt-4">
            <a href="high_balance_debtors.php" class="flex items-center justify-between bg-red-50 dark:bg-red-900/20 rounded-2xl border border-red-200 dark:border-red-900/40 px-4 py-3.5">
                <div class="flex items-center gap-3">
                    <div class="w-9 h-9 rounded-full bg-red-500 flex items-center justify-center shrink-0">
                        <svg class="w-4.5 h-4.5 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/></svg>
                    </div>
                    <div>
                        <p class="text-sm font-medium text-red-600 dark:text-red-400">بدهکاران با بدهی بالا</p>
                        <p class="text-[11px] text-red-500/80 dark:text-red-400/70"><?= number_format($highBalanceDebtorsCount) ?> دانش‌آموز از آستانه‌ی تعیین‌شده بیشتر بدهکارند</p>
                    </div>
                </div>
                <svg class="w-4 h-4 text-red-400 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7"/></svg>
            </a>
        </div>
        <?php endif; ?>

        <!-- جستجوی سریع -->
        <div class="px-5 mt-6">
            <form action="search.php" method="GET" class="relative">
                <input type="text" name="q" placeholder="جستجوی دانش‌آموز یا کلاس..."
                    class="w-full bg-zinc-100 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl pr-10 pl-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none focus:border-blue-500 transition-colors">
                <svg class="w-4 h-4 text-zinc-400 absolute right-3 top-1/2 -translate-y-1/2" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/></svg>
            </form>
        </div>

        <!-- Navigation Grid -->
        <div class="px-5 py-6">
            <h2 class="text-xs font-medium text-zinc-500 dark:text-zinc-400 mb-3">مدیریت</h2>
            <div class="grid grid-cols-3 gap-3">
                <a href="classes.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-blue-500 transition-all active:scale-95">
                    <div class="w-12 h-12 rounded-xl bg-blue-500 flex items-center justify-center">
                        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 21V5a2 2 0 00-2-2H7a2 2 0 00-2 2v16m14 0h2M19 21H5m0 0H3m4-14h2m-2 4h2m4-4h2m-2 4h2"/></svg>
                    </div>
                    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">کلاس‌ها</span>
                </a>
                <a href="students.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-green-500 transition-all active:scale-95">
                    <div class="w-12 h-12 rounded-xl bg-green-500 flex items-center justify-center">
                        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 20h5v-2a4 4 0 00-3-3.87M9 20H4v-2a4 4 0 013-3.87m6-1.13a4 4 0 10-4-4 4 4 0 004 4zm6 0a4 4 0 10-4-4"/></svg>
                    </div>
                    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">دانش‌آموزان</span>
                </a>
                <a href="teachers.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-purple-500 transition-all active:scale-95">
                    <div class="w-12 h-12 rounded-xl bg-purple-500 flex items-center justify-center">
                        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 14l9-5-9-5-9 5 9 5zm0 0l6.16-3.42A12.083 12.083 0 0118 18.165M12 14l-6.16-3.42A12.083 12.083 0 006 18.165"/></svg>
                    </div>
                    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">معلمان</span>
                </a>
                <a href="academic_years.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-orange-500 transition-all active:scale-95">
                    <div class="w-12 h-12 rounded-xl bg-orange-500 flex items-center justify-center">
                        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
                    </div>
                    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">سال/ترم</span>
                </a>
                <a href="attendance_overview.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-amber-500 transition-all active:scale-95">
                    <div class="w-12 h-12 rounded-xl bg-amber-500 flex items-center justify-center">
                        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                    </div>
                    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">حضور و غیاب</span>
                </a>
                <a href="teacher_attendance.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-cyan-500 transition-all active:scale-95">
                    <div class="w-12 h-12 rounded-xl bg-cyan-500 flex items-center justify-center">
                        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z"/></svg>
                    </div>
                    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">حضور و غیاب معلمان</span>
                </a>
                <a href="messages.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-purple-500 transition-all active:scale-95 relative">
                    
                    <div class="w-12 h-12 rounded-xl bg-purple-500 flex items-center justify-center">
                        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 10h.01M12 10h.01M16 10h.01M9 16H5a2 2 0 01-2-2V6a2 2 0 012-2h14a2 2 0 012 2v8a2 2 0 01-2 2h-5l-5 5v-5z"/></svg>
                    </div>
                    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">پیام‌ها</span>
                </a>
                <a href="sms_parents.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-pink-500 transition-all active:scale-95">
                    <div class="w-12 h-12 rounded-xl bg-pink-500 flex items-center justify-center">
                        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 8l7.89 5.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"/></svg>
                    </div>
                    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">پیامک به همه اولیا</span>
                </a>
                <a href="sms_teacher.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-violet-500 transition-all active:scale-95">
                    <div class="w-12 h-12 rounded-xl bg-violet-500 flex items-center justify-center">
                        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 8l7.89 5.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"/></svg>
                    </div>
                    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">پیامک به معلمان</span>
                </a>
                <a href="shad_links.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-indigo-500 transition-all active:scale-95">
                    <div class="w-12 h-12 rounded-xl bg-indigo-500 flex items-center justify-center">
                        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 8h2a2 2 0 012 2v6a2 2 0 01-2 2h-2v4l-4-4H9a1.994 1.994 0 01-1.414-.586m0 0L11 14h4a2 2 0 002-2V6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h1v4l3.586-3.586z"/></svg>
                    </div>
                    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">لینک گروه‌های شاد</span>
                </a>
                <a href="reports.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-rose-500 transition-all active:scale-95">
                    <div class="w-12 h-12 rounded-xl bg-rose-500 flex items-center justify-center">
                        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2"/></svg>
                    </div>
                    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">گزارش‌ها</span>
                </a>
                <a href="advanced_reports.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-indigo-500 transition-all active:scale-95">
                    <div class="w-12 h-12 rounded-xl bg-indigo-500 flex items-center justify-center">
                        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 3.055A9.001 9.001 0 1020.945 13H11V3.055z"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20.488 9H15V3.512A9.025 9.025 0 0120.488 9z"/></svg>
                    </div>
                    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">گزارشات پیشرفته</span>
                </a>
                 <a href="scores_approval.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-teal-500 transition-all active:scale-95">
    <div class="w-12 h-12 rounded-xl bg-teal-500 flex items-center justify-center">
        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                d="M9 12l2 2 4-4M7 4H4a1 1 0 00-1 1v14a1 1 0 001 1h16a1 1 0 001-1V5a1 1 0 00-1-1h-3M9 4h6a1 1 0 011 1v0a1 1 0 01-1 1H9a1 1 0 01-1-1v0a1 1 0 011-1z"/>
        </svg>
    </div>
    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">تایید نمرات</span>
</a>
<a href="books.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-emerald-500 transition-all active:scale-95">
    <div class="w-12 h-12 rounded-xl bg-emerald-500 flex items-center justify-center">
        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 6.253v13m0-13C10.832 5.477 9.246 5 7.5 5S4.168 5.477 3 6.253v13C4.168 18.477 5.754 18 7.5 18s3.332.477 4.5 1.253m0-13C13.168 5.477 14.754 5 16.5 5c1.747 0 3.332.477 4.5 1.253v13C19.832 18.477 18.247 18 16.5 18c-1.746 0-3.332.477-4.5 1.253"/>
        </svg>
    </div>
    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">کتاب‌ها</span>
</a>
<a href="podcast.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-fuchsia-500 transition-all active:scale-95">
    <div class="w-12 h-12 rounded-xl bg-fuchsia-500 flex items-center justify-center">
        <svg class="w-6 h-6 text-white" fill="currentColor" viewBox="0 0 24 24"><path d="M12 3c-4.97 0-9 4.03-9 9a9 9 0 0018 0c0-4.97-4.03-9-9-9zm0 3a1 1 0 011 1v5a1 1 0 01-.293.707l-3 3a1 1 0 01-1.414-1.414L11 11.586V7a1 1 0 011-1z"/></svg>
    </div>
    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">پادکست</span>
</a>
<a href="tuitions.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-lime-500 transition-all active:scale-95">
    <div class="w-12 h-12 rounded-xl bg-lime-600 flex items-center justify-center">
        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 9V7a4 4 0 00-8 0v2M5 9h14l1 11H4L5 9z"/>
        </svg>
    </div>
    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">حسابداری و شهریه</span>
</a>
<a href="high_balance_debtors.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-red-500 transition-all active:scale-95">
    <div class="w-12 h-12 rounded-xl bg-red-500 flex items-center justify-center">
        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/></svg>
    </div>
    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">بدهکاران بدهی بالا</span>
</a>
<a href="withdrawn_debtors.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-amber-600 transition-all active:scale-95">
    <div class="w-12 h-12 rounded-xl bg-amber-600 flex items-center justify-center">
        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1"/></svg>
    </div>
    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">بدهکاران انصرافی</span>
</a>
<a href="contacts.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-emerald-500 transition-all active:scale-95">
    <div class="w-12 h-12 rounded-xl bg-emerald-500 flex items-center justify-center">
        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 5a2 2 0 012-2h3.28a1 1 0 01.948.684l1.498 4.493a1 1 0 01-.502 1.21l-2.257 1.13a11.042 11.042 0 005.516 5.516l1.13-2.257a1 1 0 011.21-.502l4.493 1.498a1 1 0 01.684.949V19a2 2 0 01-2 2h-1C9.716 21 3 14.284 3 6V5z"/></svg>
    </div>
    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">دفترچه تماس</span>
</a>
<a href="teacher_contacts.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-emerald-600 transition-all active:scale-95">
    <div class="w-12 h-12 rounded-xl bg-emerald-600 flex items-center justify-center">
        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 14l9-5-9-5-9 5 9 5z"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 14l6.16-3.422A12.083 12.083 0 0121 15.5v.5a12.083 12.083 0 01-2.84 4.922L12 14z"/></svg>
    </div>
    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">دفترچه تلفن معلمان</span>
</a>
<a href="secretaries.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-fuchsia-500 transition-all active:scale-95">
    <div class="w-12 h-12 rounded-xl bg-fuchsia-500 flex items-center justify-center">
        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z"/></svg>
    </div>
    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">مدیریت منشی‌ها</span>
</a>
<a href="survey_questions.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-violet-500 transition-all active:scale-95">
    <div class="w-12 h-12 rounded-xl bg-violet-500 flex items-center justify-center">
        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8.228 9c.549-1.165 2.03-2 3.772-2 2.21 0 4 1.343 4 3 0 1.4-1.278 2.575-3.006 2.907-.542.104-.994.54-.994 1.093m0 3h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
    </div>
    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">سوالات نظرسنجی</span>
</a>

<a href="survey_reports.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-orange-500 transition-all active:scale-95">
    <div class="w-12 h-12 rounded-xl bg-orange-500 flex items-center justify-center">
        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z"/></svg>
    </div>
    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">گزارش نظرسنجی</span>
</a>
<a href="sms_templates.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-sky-500 transition-all active:scale-95">
    <div class="w-12 h-12 rounded-xl bg-sky-500 flex items-center justify-center">
        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 10h.01M12 10h.01M16 10h.01M9 16H5a2 2 0 01-2-2V6a2 2 0 012-2h14a2 2 0 012 2v8a2 2 0 01-2 2h-5l-5 5v-5z"/>
        </svg>
    </div>
    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">قالب‌های پیامک</span>
</a>
<a href="sms_history.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-teal-500 transition-all active:scale-95">
    <div class="w-12 h-12 rounded-xl bg-teal-500 flex items-center justify-center">
        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/>
        </svg>
    </div>
    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">تاریخچه پیامک‌ها</span>
</a>

<a href="about.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-sky-500 transition-all active:scale-95">
    <div class="w-12 h-12 rounded-xl bg-sky-500 flex items-center justify-center">
        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/>
        </svg>
    </div>
    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">درباره ما</span>
</a>
<a href="exam_sms_recipients.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-teal-500 transition-all active:scale-95">
    <div class="w-12 h-12 rounded-xl bg-teal-500 flex items-center justify-center">
        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 5a2 2 0 012-2h3.28a1 1 0 01.948.684l1.498 4.493a1 1 0 01-.502 1.21l-2.257 1.13a11.042 11.042 0 005.516 5.516l1.13-2.257a1 1 0 011.21-.502l4.493 1.498a1 1 0 01.684.949V19a2 2 0 01-2 2h-1C9.716 21 3 14.284 3 6V5z"/></svg>
    </div>
    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">گیرنده‌ی پیامک امتحان</span>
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
<?php try { $pendingCounsel = (int)$pdo->query("SELECT COUNT(*) FROM counseling_notes WHERE status='pending'")->fetchColumn(); } catch (Throwable $e) { $pendingCounsel = 0; } ?>
<a href="counseling.php" class="relative bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-pink-500 transition-all active:scale-95">
    <?php if ($pendingCounsel > 0): ?><span class="absolute top-2 left-2 min-w-[20px] h-5 px-1.5 rounded-full bg-red-500 text-white text-[10px] font-bold flex items-center justify-center"><?= $pendingCounsel ?></span><?php endif; ?>
    <div class="w-12 h-12 rounded-xl bg-pink-500 flex items-center justify-center">
        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 10h.01M12 10h.01M16 10h.01M9 16H5a2 2 0 01-2-2V6a2 2 0 012-2h14a2 2 0 012 2v8a2 2 0 01-2 2h-5l-5 5v-5z"/></svg>
    </div>
    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">مشاوره اختصاصی</span>
</a>
<a href="class_ranking.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-amber-500 transition-all active:scale-95">
    <div class="w-12 h-12 rounded-xl bg-amber-500 flex items-center justify-center">
        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 3v4M3 5h4M6 17v4m-2-2h4m5-16l2.286 6.857L21 12l-5.714 2.143L13 21l-2.286-6.857L5 12l5.714-2.143L13 3z"/></svg>
    </div>
    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">رتبه‌بندی فعال‌ترین‌ها</span>
</a>
<a href="quiz.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-blue-500 transition-all active:scale-95">
    <div class="w-12 h-12 rounded-xl bg-blue-500 flex items-center justify-center">
        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4M7.835 4.697a3.42 3.42 0 001.946-.806 3.42 3.42 0 014.438 0 3.42 3.42 0 001.946.806 3.42 3.42 0 013.138 3.138 3.42 3.42 0 00.806 1.946 3.42 3.42 0 010 4.438 3.42 3.42 0 00-.806 1.946 3.42 3.42 0 01-3.138 3.138 3.42 3.42 0 00-1.946.806 3.42 3.42 0 01-4.438 0 3.42 3.42 0 00-1.946-.806 3.42 3.42 0 01-3.138-3.138 3.42 3.42 0 00-.806-1.946 3.42 3.42 0 010-4.438 3.42 3.42 0 00.806-1.946 3.42 3.42 0 013.138-3.138z"/></svg>
    </div>
    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">آزمون تستی</span>
</a>
<a href="leitner.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-orange-500 transition-all active:scale-95">
    <div class="w-12 h-12 rounded-xl bg-orange-500 flex items-center justify-center">
        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4"/></svg>
    </div>
    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">جعبه لایتنر</span>
</a>
<a href="../fingerprint.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-indigo-500 transition-all active:scale-95">
    <div class="w-12 h-12 rounded-xl bg-indigo-500 flex items-center justify-center">
        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 11c0 3.517-1.009 6.799-2.753 9.571m-3.44-2.04l.054-.09A13.916 13.916 0 008 11a4 4 0 118 0c0 1.017-.07 2.019-.203 3m-2.118 6.844A21.88 21.88 0 0015.171 17m3.839 1.132c.645-2.266.99-4.659.99-7.132A8 8 0 008 4.07M3 15.364c.64-1.319 1-2.8 1-4.364 0-1.457.39-2.823 1.07-4"/></svg>
    </div>
    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">ورود با اثر انگشت</span>
</a>
<a href="icons.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-lime-500 transition-all active:scale-95">
    <div class="w-12 h-12 rounded-xl bg-lime-500 flex items-center justify-center">
        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M7 21a4 4 0 01-4-4V5a2 2 0 012-2h4a2 2 0 012 2v12a4 4 0 01-4 4zm0 0h12a2 2 0 002-2v-4a2 2 0 00-2-2h-2.343M11 7.343l1.657-1.657a2 2 0 012.828 0l2.829 2.829a2 2 0 010 2.828l-8.486 8.485M7 17h.01"/></svg>
    </div>
    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">ویرایش آیکون‌ها</span>
</a>
<a href="password.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-sky-500 transition-all active:scale-95">
    <div class="w-12 h-12 rounded-xl bg-sky-500 flex items-center justify-center">
        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z"/>
        </svg>
    </div>
    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">تغییر رمز عبور</span>
</a>


            </div>
        </div>
   
        <!-- آخرین غیبت‌ها -->
        <?php if ($recentAbsences): ?>
        <div class="px-5 pb-4">
            <h2 class="text-xs font-medium text-zinc-500 dark:text-zinc-400 mb-3"><?= $absencesAreToday ? 'غایبین امروز (' . count($recentAbsences) . ' نفر)' : 'آخرین غیبت‌ها' ?></h2>
            <div class="bg-white dark:bg-zinc-800 rounded-2xl border border-zinc-200 dark:border-zinc-700 divide-y divide-zinc-100 dark:divide-zinc-700">
                <?php foreach ($recentAbsences as $row): ?>
                <div class="flex items-center justify-between px-4 py-3">
                    <div>
                        <p class="text-sm text-zinc-800 dark:text-zinc-200"><?= e($row['full_name']) ?></p>
                        <p class="text-[11px] text-zinc-500 dark:text-zinc-400"><?= e($row['class_name']) ?></p>
                    </div>
                    <span class="flex items-center gap-2 shrink-0">
                        <?php if (!$absencesAreToday): ?><span class="text-[11px] text-zinc-400"><?= e(gregorianToJalali($row['session_date'])) ?></span><?php endif; ?>
                        <?php if ($row['status'] === 'excused'): ?>
                        <span class="text-[11px] font-medium px-2 py-0.5 rounded-full bg-green-50 dark:bg-green-900/20 text-green-600 dark:text-green-400">موجه</span>
                        <?php else: ?>
                        <span class="text-[11px] font-medium px-2 py-0.5 rounded-full bg-red-50 dark:bg-red-900/20 text-red-600 dark:text-red-400">غیرموجه</span>
                        <?php endif; ?>
                    </span>
                </div>
                <?php endforeach; ?>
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
        <a href="classes.php" class="flex flex-col items-center gap-1 text-zinc-400">
            <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 21V5a2 2 0 00-2-2H7a2 2 0 00-2 2v16"/></svg>
            <span class="text-[10px]">کلاس‌ها</span>
        </a>
        <a href="students.php" class="flex flex-col items-center gap-1 text-zinc-400">
            <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 20h5v-2a4 4 0 00-3-3.87M9 20H4v-2a4 4 0 013-3.87m6-1.13a4 4 0 10-4-4 4 4 0 004 4z"/></svg>
            <span class="text-[10px]">دانش‌آموزان</span>
        </a>
        <a href="settings.php" class="flex flex-col items-center gap-1 text-zinc-400">
            <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/></svg>
            <span class="text-[10px]">تنظیمات</span>
        </a>
    

        <a href="../logout.php" class="flex flex-col items-center gap-1 text-zinc-400">
            <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1"/></svg>
            <span class="text-[10px]">خروج</span>
        </a>
    </nav>

    <?= theme_toggle_script() ?>
    <script>
        if ('serviceWorker' in navigator) {
            navigator.serviceWorker.register('<?= BASE_URL ?>/sw.js?v=1.2');
        }
    </script>
    <script src="../assets/js/date-picker.js?v=1.4"></script>

</body>
</html>