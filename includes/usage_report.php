<?php
// =====================================================================
// includes/usage_report.php — «فعالیت دانش‌آموزان»
//   لیست: برای هر دانش‌آموز مجموع دقیقه‌ی پادکست، ویدیو و لایتنر، آزمون‌های تکمیل‌شده و آخرین فعالیت
//         مرتب‌سازی بر اساس تاریخ (جدیدترین اول = پیش‌فرض ، یا قدیمی‌ترین/بدون فعالیت اول)
//   جزئیات: با کلیک روی نام دانش‌آموز؛ هر تاریخ و مدت تمرین در همان روز
//   فقط عملکرد ۶۰ روز اخیر نگه داشته می‌شود؛ قدیمی‌ترها پاک می‌شوند.
//   مدیر: همه‌ی کلاس‌ها ؛ معلم: فقط دانش‌آموزان کلاس‌های خودش
// =====================================================================
require_once __DIR__ . '/ui.php';
require_once __DIR__ . '/usage.php';

/** «۱۴۰۵/۰۸/۱۸ — ۱۱:۰۹» از یک زمان میلادی */
function usage_fmt_datetime(?string $dt): string
{
    if (!$dt) return '';
    return ui_fa_digits(gregorianToJalali(date('Y-m-d', strtotime($dt)))) . ' — ' . ui_fa_digits(date('H:i', strtotime($dt)));
}

/** کلاس‌های مجاز برای این نقش */
function usage_allowed_classes(PDO $pdo, string $role, int $userId): array
{
    if ($role === 'teacher') {
        $st = $pdo->prepare("SELECT id, name FROM classes WHERE teacher_id=? AND is_active=1 ORDER BY name");
        $st->execute([ui_teacher_id($pdo, $userId)]);
        return $st->fetchAll();
    }
    return $pdo->query("SELECT id, name FROM classes WHERE is_active=1 ORDER BY name")->fetchAll();
}

function usage_report_page(string $role): void
{
    global $pdo;
    $user    = current_user();
    $classes = usage_allowed_classes($pdo, $role, (int)$user['id']);
    $classIds = array_map(fn($c) => (int)$c['id'], $classes);

    $classId  = (int)($_GET['class_id'] ?? 0);
    if ($classId && !in_array($classId, $classIds, true)) $classId = 0;     // معلم فقط کلاس خودش
    $sort     = in_array($_GET['sort'] ?? '', ['recent', 'oldest', 'name'], true) ? $_GET['sort'] : 'recent';
    $q        = trim($_GET['q'] ?? '');
    $onlyIdle = !empty($_GET['idle']);

    $ready = true;
    try { $pdo->query("SELECT 1 FROM user_feature_usage LIMIT 1"); }
    catch (Throwable $e) {
        $ready = false;
        error_log('Student usage report table check failed (SQLSTATE ' . $e->getCode() . '): ' . $e->getMessage());
    }
    if ($ready) usage_purge_old($pdo);
    $from = date('Y-m-d', strtotime('-' . USAGE_KEEP_DAYS . ' days'));

    // دانش‌آموزان
    $students = [];
    $scopeIds = $classId ? [$classId] : $classIds;
    if ($scopeIds) {
        $in = implode(',', $scopeIds);
        $sql = "SELECT s.id, s.full_name, GROUP_CONCAT(DISTINCT c.name ORDER BY c.name SEPARATOR '، ') AS class_names
                FROM class_students cs JOIN students s ON s.id=cs.student_id JOIN classes c ON c.id=cs.class_id
                WHERE cs.class_id IN ($in) AND cs.is_active=1 AND s.is_active=1";
        $args = [];
        if ($q !== '') { $sql .= " AND s.full_name LIKE ?"; $args[] = '%' . $q . '%'; }
        $sql .= " GROUP BY s.id, s.full_name ORDER BY s.full_name LIMIT 500";
        $st = $pdo->prepare($sql); $st->execute($args);
        $students = $st->fetchAll();
    }
    $sids = array_map(fn($s) => (int)$s['id'], $students);

    $podcast = $video = $leitner = $evalLast = $quizActivity = [];
    $quizReady = true;
    try { $pdo->query("SELECT 1 FROM quiz_attempts LIMIT 1"); } catch (Throwable $e) { $quizReady = false; }
    if ($ready && $sids) {
        $in = implode(',', $sids);
        $st = $pdo->prepare("SELECT t.sid, COUNT(DISTINCT t.usage_date) days, SUM(t.seconds) secs, MAX(t.last_at) last_at
            FROM (" . usage_podcast_union_sql($in) . ") t
            WHERE t.usage_date >= ? GROUP BY t.sid");
        $st->execute([$from]);
        foreach ($st->fetchAll() as $r) $podcast[(int)$r['sid']] = $r;
        $st = $pdo->prepare("SELECT t.sid, COUNT(DISTINCT t.usage_date) days, SUM(t.seconds) secs, MAX(t.last_at) last_at
            FROM (" . usage_video_union_sql($in) . ") t
            WHERE t.usage_date >= ? GROUP BY t.sid");
        $st->execute([$from]);
        foreach ($st->fetchAll() as $r) $video[(int)$r['sid']] = $r;
        $st = $pdo->prepare("SELECT u.student_id sid, COUNT(DISTINCT u.usage_date) days, SUM(u.seconds) secs, MAX(u.last_at) last_at
            FROM user_feature_usage u WHERE u.feature='leitner' AND u.student_id IN ($in) AND u.usage_date >= ? GROUP BY u.student_id");
        $st->execute([$from]);
        foreach ($st->fetchAll() as $r) $leitner[(int)$r['sid']] = $r;
        foreach ($pdo->query("SELECT student_id sid, MAX(last_at) last_at FROM user_feature_usage
                              WHERE feature='evaluation' AND student_id IN ($in) GROUP BY student_id")->fetchAll() as $r) {
            $evalLast[(int)$r['sid']] = $r['last_at'];
        }
    }
    if ($quizReady && $sids) {
        $in = implode(',', $sids);
        $st = $pdo->prepare("SELECT student_id sid, COUNT(*) attempts, COUNT(DISTINCT DATE(finished_at)) days, MAX(finished_at) last_at
            FROM quiz_attempts
            WHERE student_id IN ($in) AND finished_at IS NOT NULL AND finished_at >= ?
            GROUP BY student_id");
        $st->execute([$from . ' 00:00:00']);
        foreach ($st->fetchAll() as $r) $quizActivity[(int)$r['sid']] = $r;
    }

    // آخرین فعالیت برای مرتب‌سازی
    foreach ($students as &$s) {
        $sid = (int)$s['id'];
        $times = array_filter([$podcast[$sid]['last_at'] ?? null, $video[$sid]['last_at'] ?? null, $leitner[$sid]['last_at'] ?? null, $quizActivity[$sid]['last_at'] ?? null]);
        $s['last_activity'] = $times ? max($times) : null;
    }
    unset($s);
    usort($students, function ($a, $b) use ($sort) {
        if ($sort === 'name') return strcmp($a['full_name'], $b['full_name']);
        $x = $a['last_activity']; $y = $b['last_activity'];
        if ($x === $y) return strcmp($a['full_name'], $b['full_name']);
        if ($sort === 'recent') { if ($x === null) return 1; if ($y === null) return -1; return strcmp($y, $x); }   // جدیدترین اول
        if ($x === null) return -1; if ($y === null) return 1; return strcmp($x, $y);                                  // قدیمی‌ترین / بدون فعالیت اول
    });
    if ($onlyIdle) $students = array_values(array_filter($students, fn($s) => $s['last_activity'] === null));
    $active = count(array_filter($students, fn($s) => $s['last_activity'] !== null));

    ui_page_start('فعالیت دانش‌آموزان', $role === 'admin' ? 'advanced_reports.php' : 'dashboard.php', '../', $role === 'admin');
    ?>
    <form method="GET" class="px-5 pt-5 space-y-2">
        <select name="class_id" onchange="this.form.submit()" class="<?= UI_INPUT ?>">
            <option value="0"><?= $role === 'teacher' ? 'همه‌ی کلاس‌های من' : 'همه‌ی کلاس‌ها' ?></option>
            <?php foreach ($classes as $c): ?><option value="<?= (int)$c['id'] ?>" <?= $classId === (int)$c['id'] ? 'selected' : '' ?>><?= e($c['name']) ?></option><?php endforeach; ?>
        </select>
        <div class="flex gap-2">
            <select name="sort" onchange="this.form.submit()" class="<?= UI_INPUT ?>">
                <option value="recent" <?= $sort === 'recent' ? 'selected' : '' ?>>جدیدترین تمرین اول (نزولی)</option>
                <option value="oldest" <?= $sort === 'oldest' ? 'selected' : '' ?>>قدیمی‌ترین / بدون تمرین اول (صعودی)</option>
                <option value="name"   <?= $sort === 'name' ? 'selected' : '' ?>>بر اساس نام</option>
            </select>
        </div>
        <input type="text" name="q" value="<?= e($q) ?>" placeholder="جستجوی نام..." dir="auto" class="<?= UI_INPUT ?>">
        <label class="flex items-center gap-2 text-xs text-zinc-600 dark:text-zinc-300">
            <input type="checkbox" name="idle" value="1" <?= $onlyIdle ? 'checked' : '' ?> onchange="this.form.submit()"> فقط دانش‌آموزان بدون تمرین
        </label>
    </form>

    <?php if (!$ready): ?>
    <p class="mx-5 mt-4 bg-red-50 dark:bg-red-900/20 text-red-600 text-xs rounded-xl px-4 py-3">داده‌های فعالیت در دسترس نیستند. اتصال برنامه به دیتابیس را بررسی کنید؛ اگر جدول user_feature_usage وجود ندارد، فایل sql_migrations/11_student_feature_usage.sql را روی همان دیتابیس اجرا کنید.</p>
    <?php endif; ?>
    <?php if (!$quizReady): ?>
    <p class="mx-5 mt-2 bg-amber-50 dark:bg-amber-900/20 text-amber-700 dark:text-amber-300 text-xs rounded-xl px-4 py-3">برای نمایش جزئیات آزمون، جدول‌های آزمون را با migrationهای مربوطه فعال کنید.</p>
    <?php endif; ?>

    <p class="px-5 mt-4 text-[11px] text-zinc-500 dark:text-zinc-400 leading-5">
        <?= ui_fa_digits((string)count($students)) ?> دانش‌آموز — <?= ui_fa_digits((string)$active) ?> نفر در ۲ ماه اخیر تمرین داشته‌اند.
        مدت پادکست و ویدیو فقط هنگام پخش ثبت می‌شود. روی نام هر دانش‌آموز بزنید تا جزئیات روزانه و آزمون‌های تکمیل‌شده را ببینید.
    </p>

    <div class="px-5 py-3 space-y-3">
    <?php
    $detailQ = $classId ? '&class_id=' . $classId : '';
    foreach ($students as $s):
        $sid = (int)$s['id'];
        $feat = [
            ['پادکست', 'fuchsia', $podcast[$sid] ?? null, 'time'],
            ['ویدیوهای آموزشی', 'violet', $video[$sid] ?? null, 'time'],
            ['جعبه لایتنر', 'orange', $leitner[$sid] ?? null, 'time'],
            ['آزمون تستی', 'blue', $quizActivity[$sid] ?? null, 'quiz'],
        ]; ?>
        <div class="bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-2xl p-4">
            <a href="student_activity_detail.php?student_id=<?= $sid ?>" class="block mb-3">
                <p class="text-sm font-medium text-zinc-900 dark:text-white"><?= e($s['full_name']) ?> <span class="text-[11px] text-blue-500">← جزئیات</span></p>
                <p class="text-[10px] text-zinc-400"><?= e($s['class_names']) ?></p>
                <p class="text-[11px] mt-1 <?= $s['last_activity'] ? 'text-green-600 dark:text-green-400' : 'text-zinc-400' ?>">
                    آخرین تمرین: <?= $s['last_activity'] ? e(usage_fmt_datetime($s['last_activity'])) : 'تمرینی در ۲ ماه اخیر ثبت نشده' ?>
                </p>
            </a>
            <?php foreach ($feat as [$label, $color, $row, $kind]): ?>
            <div class="mb-2 rounded-xl bg-<?= $color ?>-50 dark:bg-<?= $color ?>-900/10 px-3 py-2 flex items-center justify-between text-xs">
                <span class="font-medium text-<?= $color ?>-700 dark:text-<?= $color ?>-300"><?= $label ?></span>
                <span class="text-zinc-700 dark:text-zinc-200">
                    <?php if ($kind === 'quiz'): ?>
                        <?= $row ? ui_fa_digits((string)(int)$row['attempts']) . ' آزمون · ' . ui_fa_digits((string)(int)$row['days']) . ' روز' : 'شرکت نکرده' ?>
                    <?php else: ?>
                        <?= $row ? e(usage_fmt_duration((int)$row['secs'])) . ' · ' . ui_fa_digits((string)(int)$row['days']) . ' روز' : 'تمرین نکرده' ?>
                    <?php endif; ?>
                </span>
            </div>
            <?php endforeach; ?>
            <div class="rounded-xl bg-blue-50 dark:bg-blue-900/10 px-3 py-2 flex items-center justify-between text-xs">
                <span class="font-medium text-blue-700 dark:text-blue-300">آخرین دیدن ارزشیابی روزانه</span>
                <span class="text-zinc-700 dark:text-zinc-200"><?= !empty($evalLast[$sid]) ? e(usage_fmt_datetime($evalLast[$sid])) : 'هنوز ندیده' ?></span>
            </div>
        </div>
    <?php endforeach; ?>
    <?php if (!$students): ?><p class="text-xs text-zinc-400 text-center py-10">دانش‌آموزی پیدا نشد.</p><?php endif; ?>
    </div>
    <?php
    ui_page_end();
}

/** صفحه‌ی جزئیات یک دانش‌آموز: روزهای تمرین و آزمون‌های تکمیل‌شده (۶۰ روز اخیر) */
function usage_detail_page(string $role): void
{
    global $pdo;
    $user    = current_user();
    $classes = usage_allowed_classes($pdo, $role, (int)$user['id']);
    $classIds = array_map(fn($c) => (int)$c['id'], $classes);
    $sid = (int)($_GET['student_id'] ?? 0);

    $student = null;
    if ($sid && $classIds) {
        $in = implode(',', $classIds);
        $st = $pdo->prepare("SELECT s.id, s.full_name, GROUP_CONCAT(DISTINCT c.name ORDER BY c.name SEPARATOR '، ') AS class_names
            FROM students s JOIN class_students cs ON cs.student_id=s.id AND cs.is_active=1 AND cs.class_id IN ($in)
            JOIN classes c ON c.id=cs.class_id WHERE s.id=? GROUP BY s.id, s.full_name");
        $st->execute([$sid]);
        $student = $st->fetch() ?: null;      // معلم فقط دانش‌آموزان کلاس خودش را می‌بیند
    }
    if (!$student) redirect($role . '/student_activity.php');

    $ready = true; $podcast = $video = $leitner = $quizzes = []; $evalLast = null;
    $from = date('Y-m-d', strtotime('-' . USAGE_KEEP_DAYS . ' days'));
    try {
        usage_purge_old($pdo);
        $st = $pdo->prepare("SELECT t.usage_date d, SUM(t.opens) opens, SUM(t.seconds) secs, MAX(t.last_at) last_at
            FROM (" . usage_podcast_union_sql((string)$sid) . ") t
            WHERE t.usage_date >= ? GROUP BY t.usage_date ORDER BY t.usage_date DESC");
        $st->execute([$from]); $podcast = $st->fetchAll();
        $st = $pdo->prepare("SELECT t.usage_date d, SUM(t.opens) opens, SUM(t.seconds) secs, MAX(t.last_at) last_at
            FROM (" . usage_video_union_sql((string)$sid) . ") t
            WHERE t.usage_date >= ? GROUP BY t.usage_date ORDER BY t.usage_date DESC");
        $st->execute([$from]); $video = $st->fetchAll();
        $st = $pdo->prepare("SELECT u.usage_date d, SUM(u.opens) opens, SUM(u.seconds) secs, MAX(u.last_at) last_at
            FROM user_feature_usage u WHERE u.feature='leitner' AND u.student_id=? AND u.usage_date >= ? GROUP BY u.usage_date ORDER BY u.usage_date DESC");
        $st->execute([$sid, $from]); $leitner = $st->fetchAll();
        $st = $pdo->prepare("SELECT MAX(last_at) FROM user_feature_usage WHERE feature='evaluation' AND student_id=?");
        $st->execute([$sid]); $evalLast = $st->fetchColumn() ?: null;
    } catch (Throwable $e) {
        $ready = false;
        error_log('Student activity detail query failed (SQLSTATE ' . $e->getCode() . '): ' . $e->getMessage());
    }
    $quizReady = true;
    try {
        $st = $pdo->prepare("SELECT qa.lesson, qa.total, qa.correct, qa.finished_at, b.title AS book_title
            FROM quiz_attempts qa
            LEFT JOIN leitner_books b ON b.id = qa.book_id
            WHERE qa.student_id = ? AND qa.finished_at IS NOT NULL AND qa.finished_at >= ?
            ORDER BY qa.finished_at DESC
            LIMIT 200");
        $st->execute([$sid, $from . ' 00:00:00']);
        $quizzes = $st->fetchAll();
    } catch (Throwable $e) { $quizReady = false; }

    ui_page_start('جزئیات فعالیت', 'student_activity.php', '../', $role === 'admin');
    ?>
    <div class="px-5 py-5 space-y-4">
        <div>
            <p class="text-base font-bold text-zinc-900 dark:text-white"><?= e($student['full_name']) ?></p>
            <p class="text-[11px] text-zinc-400"><?= e($student['class_names']) ?></p>
            <p class="text-[10px] text-zinc-400 mt-1">فقط عملکرد ۲ ماه اخیر نگه داشته می‌شود.</p>
        </div>
        <?php if (!$ready): ?><p class="bg-red-50 text-red-600 text-xs rounded-xl px-4 py-3">داده‌های فعالیت در دسترس نیستند. اتصال برنامه به دیتابیس را بررسی کنید؛ اگر جدول user_feature_usage وجود ندارد، فایل sql_migrations/11_student_feature_usage.sql را روی همان دیتابیس اجرا کنید.</p><?php endif; ?>
        <?php if (!$quizReady): ?><p class="bg-amber-50 text-amber-700 text-xs rounded-xl px-4 py-3">جزئیات آزمون در دسترس نیست؛ migrationهای آزمون را بررسی کنید.</p><?php endif; ?>

        <?php foreach ([['پادکست', 'fuchsia', $podcast], ['ویدیوهای آموزشی', 'violet', $video], ['جعبه لایتنر', 'orange', $leitner]] as [$label, $color, $rows]):
            $tot = array_sum(array_column($rows, 'secs')); ?>
        <section class="bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-2xl p-4">
            <div class="flex items-center justify-between mb-3">
                <h2 class="text-sm font-medium text-<?= $color ?>-700 dark:text-<?= $color ?>-300"><?= $label ?></h2>
                <span class="text-[11px] text-zinc-500"><?= $rows ? ui_fa_digits((string)count($rows)) . ' روز · جمعاً ' . e(usage_fmt_duration((int)$tot)) : '' ?></span>
            </div>
            <?php if (!$rows): ?>
            <p class="text-xs text-zinc-400 text-center py-3">در ۲ ماه اخیر تمرین نکرده است.</p>
            <?php else: ?>
            <div class="divide-y divide-zinc-100 dark:divide-zinc-700">
                <?php foreach ($rows as $r): ?>
                <div class="flex items-center justify-between py-2 text-xs">
                    <span class="text-zinc-800 dark:text-zinc-100"><?= e(ui_weekday_fa($r['d'])) ?> <?= e(ui_fa_digits(gregorianToJalali($r['d']))) ?></span>
                    <span class="text-zinc-600 dark:text-zinc-300"><b><?= e(usage_fmt_duration((int)$r['secs'])) ?></b> · ساعت <?= e(ui_fa_digits(date('H:i', strtotime($r['last_at'])))) ?></span>
                </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </section>
        <?php endforeach; ?>

        <section class="bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-2xl p-4">
            <div class="flex items-center justify-between mb-3">
                <h2 class="text-sm font-medium text-blue-700 dark:text-blue-300">شرکت در آزمون تستی</h2>
                <span class="text-[11px] text-zinc-500"><?= $quizzes ? ui_fa_digits((string)count($quizzes)) . ' آزمون در ۲ ماه اخیر' : '' ?></span>
            </div>
            <?php if (!$quizzes): ?>
                <p class="text-xs text-zinc-400 text-center py-3">در ۲ ماه اخیر آزمون تکمیل‌شده‌ای ثبت نشده است.</p>
            <?php else: ?>
                <div class="divide-y divide-zinc-100 dark:divide-zinc-700">
                    <?php foreach ($quizzes as $quiz): ?>
                        <div class="py-2 text-xs">
                            <div class="flex items-center justify-between gap-3">
                                <span class="text-zinc-800 dark:text-zinc-100" dir="auto"><?= e((string)($quiz['book_title'] ?? 'کتاب حذف‌شده')) ?><?= !empty($quiz['lesson']) ? ' · ' . e((string)$quiz['lesson']) : '' ?></span>
                                <b class="shrink-0 text-zinc-700 dark:text-zinc-200"><?= ui_fa_digits((string)(int)$quiz['correct']) ?> از <?= ui_fa_digits((string)(int)$quiz['total']) ?></b>
                            </div>
                            <p class="mt-1 text-[10px] text-zinc-500"><?= e(ui_weekday_fa(date('Y-m-d', strtotime($quiz['finished_at'])))) ?> <?= e(ui_fa_digits(gregorianToJalali(date('Y-m-d', strtotime($quiz['finished_at']))))) ?> · ساعت <?= e(ui_fa_digits(date('H:i', strtotime($quiz['finished_at'])))) ?></p>
                        </div>
                    <?php endforeach; ?>
                </div>
                <?php if (count($quizzes) === 200): ?><p class="mt-2 text-[10px] text-zinc-400">جدیدترین ۲۰۰ آزمون نمایش داده شده‌اند.</p><?php endif; ?>
            <?php endif; ?>
        </section>

        <div class="rounded-xl bg-blue-50 dark:bg-blue-900/10 px-4 py-3 flex items-center justify-between text-xs">
            <span class="font-medium text-blue-700 dark:text-blue-300">آخرین دیدن ارزشیابی روزانه</span>
            <span class="text-zinc-700 dark:text-zinc-200"><?= $evalLast ? e(usage_fmt_datetime($evalLast)) : 'هنوز ندیده' ?></span>
        </div>
    </div>
    <?php
    ui_page_end();
}
