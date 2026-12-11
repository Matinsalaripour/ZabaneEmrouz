<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/class_score.php';
require_role(['teacher']);

$settings = get_settings();
$appName  = $settings['app_name'] ?? 'آموزشگاه زبان';
$user     = current_user();

$stmt = $pdo->prepare("SELECT id FROM teachers WHERE user_id=?");
$stmt->execute([$user['id']]);
$teacherId = $stmt->fetch()['id'] ?? 0;

$classId = (int)($_GET['class_id'] ?? 0);

$stmt = $pdo->prepare("SELECT * FROM classes WHERE id=? AND teacher_id=?");
$stmt->execute([$classId, $teacherId]);
$class = $stmt->fetch();
if (!$class) {
    redirect('teacher/dashboard.php');
}

$termId       = (int)($_GET['term_id'] ?? $class['term_id']);
$currentBookId = $class['book_id']; // کتاب فعلی کلاس - ملاک snapshot
$flash = '';

// =====================================================
// ذخیره نمرات
// =====================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postTermId = (int)$_POST['term_id'];

    // اسنپ‌شات اطلاعات همین لحظه (ترم، کتاب، کلاس، استاد)
    $stmt = $pdo->prepare("SELECT title FROM terms WHERE id=?");
    $stmt->execute([$postTermId]);
    $termTitleSnapshot = $stmt->fetchColumn() ?: null;

    $bookTitleSnapshot = null;
    if (!empty($currentBookId)) {
        $stmt = $pdo->prepare("SELECT title FROM books WHERE id=?");
        $stmt->execute([$currentBookId]);
        $bookTitleSnapshot = $stmt->fetchColumn() ?: null;
    }

    $classNameSnapshot = $class['name'];

    $stmt = $pdo->prepare("SELECT full_name FROM users WHERE id=?");
    $stmt->execute([$user['id']]);
    $teacherNameSnapshot = $stmt->fetchColumn() ?: null;

    foreach (($_POST['midterm'] ?? []) as $studentId => $val) {
        $studentId = (int)$studentId;
        $midterm = $val !== '' ? min(40, max(0, (float)$val)) : null;
        $final   = ($_POST['final'][$studentId] ?? '') !== '' ? min(40, max(0, (float)$_POST['final'][$studentId])) : null;
        $classAct= ($_POST['class_activity'][$studentId] ?? '') !== '' ? min(20, max(0, (float)$_POST['class_activity'][$studentId])) : null;

        // مهم: جستجوی رکورد موجود بر اساس دانش‌آموز + کلاس + ترم + کتابِ فعلیِ کلاس
        $stmt = $pdo->prepare("
            SELECT id FROM term_scores
            WHERE student_id=? AND class_id=? AND term_id=? AND book_id <=> ?
        ");
        $stmt->execute([$studentId, $classId, $postTermId, $currentBookId]);
        $existing = $stmt->fetch();

        if ($existing) {
            // توجه: class_id و book_id عمداً در UPDATE دست نمی‌خورند
            // چون خودِ همین دو فیلد کلید تشخیص رکورد بودند
            $pdo->prepare("
                UPDATE term_scores
                SET midterm_score=?, final_score=?, class_activity_score=?, updated_by=?,
                    class_name_snapshot=?, book_title_snapshot=?, term_title_snapshot=?, teacher_name_snapshot=?
                WHERE id=?
            ")->execute([
                $midterm, $final, $classAct, $user['id'],
                $classNameSnapshot, $bookTitleSnapshot, $termTitleSnapshot, $teacherNameSnapshot,
                $existing['id']
            ]);
        } else {
            $pdo->prepare("
                INSERT INTO term_scores
                    (student_id, class_id, term_id, book_id, midterm_score, final_score, class_activity_score, updated_by,
                     class_name_snapshot, book_title_snapshot, term_title_snapshot, teacher_name_snapshot)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?)
            ")->execute([
                $studentId, $classId, $postTermId, $currentBookId, $midterm, $final, $classAct, $user['id'],
                $classNameSnapshot, $bookTitleSnapshot, $termTitleSnapshot, $teacherNameSnapshot
            ]);
        }
    }
    $flash = 'نمرات با موفقیت ذخیره شد.';
    $termId = $postTermId;

    // =====================================================
    // «پایان‌دهی نمرات این ترم» — دکمه‌ی جدا در فرم، اکشن صریح معلم.
    // فقط وقتی همه‌ی دانش‌آموزان فعالِ این کلاس نمره‌ی پایان‌ترم داشته
    // باشند فعال می‌شود؛ پس از نهایی‌سازی، پیامک یادآوری برای مدیر
    // ارسال و پرچمِ «منتظر کتاب/ترم جدید» روی کلاس روشن می‌شود.
    // =====================================================
    if (!empty($_POST['finalize'])) {
        $missingStmt = $pdo->prepare("
            SELECT COUNT(*) c
            FROM class_students cs
            JOIN students s ON s.id = cs.student_id
            LEFT JOIN term_scores ts ON ts.student_id = cs.student_id AND ts.class_id = cs.class_id
                AND ts.term_id = ? AND ts.book_id <=> ?
            WHERE cs.class_id = ? AND cs.is_active = 1 AND ts.final_score IS NULL
        ");
        $missingStmt->execute([$postTermId, $currentBookId, $classId]);
        $missingCount = (int)$missingStmt->fetchColumn();

        if ($missingCount > 0) {
            $flash = 'نمرات ذخیره شد، اما هنوز ' . $missingCount . ' دانش‌آموز نمره‌ی پایان‌ترم ندارند؛ برای نهایی‌سازی، ابتدا نمره‌ی همه را کامل کنید.';
        } else {
            $pdo->prepare("UPDATE classes SET pending_term_rollover = 1, pending_term_rollover_at = NOW() WHERE id = ?")
                ->execute([$classId]);
            $class['pending_term_rollover'] = 1;
            require_once __DIR__ . '/../includes/SmsProvider.php';
            $sms = new SmsProvider($pdo, $settings);
            $smsSent = $sms->sendFinalGradesAdminAlert($classNameSnapshot, $teacherNameSnapshot ?: '');

            if ($smsSent) {
                $flash = 'نمرات پایان‌ترم نهایی شد و پیامک یادآوری برای مدیر ارسال شد.';
            } else {
                // شماره موبایل مدیر در تنظیمات ثبت نشده — پیامکی ارسال نشد، اما
                // هشدار «بخش ۱» در داشبورد مدیر مستقل از پیامک است و همچنان نمایش داده می‌شود
                $flash = 'نمرات پایان‌ترم نهایی شد، اما چون شماره موبایل مدیر در تنظیمات ثبت نشده، پیامکی ارسال نشد (هشدار در داشبورد مدیر همچنان نمایش داده می‌شود).';
            }
        }
    }
}

$terms = $pdo->query("SELECT * FROM terms ORDER BY id DESC")->fetchAll();

$stmt = $pdo->prepare("
    SELECT s.* FROM class_students cs JOIN students s ON s.id = cs.student_id
    WHERE cs.class_id=? AND cs.is_active=1 ORDER BY s.full_name
");
$stmt->execute([$classId]);
$students = $stmt->fetchAll();

// مهم: فقط نمرات مربوط به کتابِ فعلیِ کلاس نمایش داده شود
// (نمرات کتاب‌های قبلی همین ترم دیده نمی‌شوند، اما حذف هم نمی‌شوند)
$existingScores = [];
$stmt = $pdo->prepare("
    SELECT * FROM term_scores WHERE class_id=? AND term_id=? AND book_id <=> ?
");
$stmt->execute([$classId, $termId, $currentBookId]);
foreach ($stmt->fetchAll() as $row) {
    $existingScores[$row['student_id']] = $row;
}

// نمره‌ی کلاسی خودکار (پیشنهاد سیستم؛ قابل ویرایش توسط معلم)
$autoScores = auto_class_activity($pdo, $classId, $termId, $currentBookId ? (int)$currentBookId : null,
    array_map(fn($s) => (int)$s['id'], $students));

$currentBookTitle = null;
if ($currentBookId) {
    $stmt = $pdo->prepare("SELECT title FROM books WHERE id=?");
    $stmt->execute([$currentBookId]);
    $currentBookTitle = $stmt->fetchColumn();
}
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" class="<?= html_theme_class() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>نمرات | <?= e($appName) ?></title>
    <link rel="manifest" href="<?= BASE_URL ?>/manifest.php">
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
            <div class="flex-1">
                <h1 class="text-white text-sm font-medium"><?= e($class['name']) ?></h1>
                <p class="text-zinc-400 text-[11px]">ثبت نمرات<?= $currentBookTitle ? ' · ' . e($currentBookTitle) : '' ?></p>
            </div>
        </header>

        <?php if ($flash): ?>
        <div class="mx-5 mt-4 bg-green-50 dark:bg-green-900/20 text-green-600 dark:text-green-400 text-xs rounded-xl px-4 py-3"><?= e($flash) ?></div>
        <?php endif; ?>

        <?php if (!$currentBookId): ?>
        <div class="mx-5 mt-4 bg-amber-50 dark:bg-amber-900/20 text-amber-600 dark:text-amber-400 text-xs rounded-xl px-4 py-3">
            کتابی برای این کلاس ثبت نشده است. نمرات بدون کتاب ذخیره می‌شوند.
        </div>
        <?php endif; ?>

        <form method="GET" class="px-5 pt-5">
            <input type="hidden" name="class_id" value="<?= $classId ?>">
            <select name="term_id" onchange="this.form.submit()" class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                <?php foreach ($terms as $t): ?>
                <option value="<?= $t['id'] ?>" <?= $termId==$t['id']?'selected':'' ?>><?= e($t['title']) ?></option>
                <?php endforeach; ?>
            </select>
        </form>

        <form method="POST" class="px-5 py-5">
            <input type="hidden" name="term_id" value="<?= $termId ?>">
            <div class="space-y-3">
                <?php foreach ($students as $s):
                    $sc = $existingScores[$s['id']] ?? null;
                ?>
                <div class="bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-2xl p-4">
                    <div class="flex items-center justify-between mb-3">
                        <div class="flex min-w-0 items-center gap-2">
                            <div class="w-9 h-9 shrink-0 overflow-hidden rounded-full bg-blue-100 dark:bg-zinc-700 flex items-center justify-center text-xs font-medium text-blue-700 dark:text-zinc-200">
                                <?php if (!empty($s['avatar'])): ?>
                                <img src="../assets/avatars/students/<?= e($s['avatar']) ?>" alt="" class="w-full h-full object-cover">
                                <?php else: ?>
                                <?= e(mb_substr($s['full_name'], 0, 1)) ?>
                                <?php endif; ?>
                            </div>
                            <p class="truncate text-sm font-medium text-zinc-900 dark:text-white"><?= e($s['full_name']) ?></p>
                        </div>
                        <span class="text-xs font-bold text-blue-500"><?= $sc['total_score'] ?? '—' ?> / 100</span>
                    </div>
                    <div class="grid grid-cols-3 gap-2">
                        <div>
                            <label class="block text-[10px] text-zinc-400 mb-1">میان‌ترم (۰-۴۰)</label>
                            <input type="number" step="0.5" min="0" max="40" name="midterm[<?= $s['id'] ?>]" value="<?= e((string)($sc['midterm_score'] ?? '')) ?>"
                                class="w-full bg-zinc-50 dark:bg-zinc-700 border border-zinc-200 dark:border-zinc-600 rounded-xl px-2 py-2 text-sm text-zinc-900 dark:text-white outline-none text-center">
                        </div>
                        <div>
                            <label class="block text-[10px] text-zinc-400 mb-1">پایان‌ترم (۰-۴۰)</label>
                            <input type="number" step="0.5" min="0" max="40" name="final[<?= $s['id'] ?>]" value="<?= e((string)($sc['final_score'] ?? '')) ?>"
                                class="w-full bg-zinc-50 dark:bg-zinc-700 border border-zinc-200 dark:border-zinc-600 rounded-xl px-2 py-2 text-sm text-zinc-900 dark:text-white outline-none text-center">
                        </div>
                        <div>
                            <label class="block text-[10px] text-zinc-400 mb-1">کلاسی (۰-۲۰)</label>
                            <?php $au = $autoScores[$s['id']] ?? ['total'=>0,'eval'=>0,'visits'=>0,'days'=>0,'rated'=>0];
                                  $shown = $sc['class_activity_score'] ?? $au['total']; ?>
                            <input type="number" step="0.1" min="0" max="20" name="class_activity[<?= $s['id'] ?>]" data-auto="<?= e((string)$au['total']) ?>" value="<?= e((string)$shown) ?>"
                                class="w-full bg-zinc-50 dark:bg-zinc-700 border border-zinc-200 dark:border-zinc-600 rounded-xl px-2 py-2 text-sm text-zinc-900 dark:text-white outline-none text-center">
                        </div>
                    </div>
                    <p class="text-[10px] text-zinc-400 mt-2 leading-5">
                        محاسبه‌ی خودکار کلاسی: ارزشیابی <?= e(rtrim(rtrim(number_format($au['eval'], 2), '0'), '.')) ?> از ۱۶ (<?= (int)$au['rated'] ?> جلسه)
                        + ورود به برنامه <?= e(rtrim(rtrim(number_format($au['visits'], 2), '0'), '.')) ?> از ۴ (<?= (int)$au['days'] ?> روز)
                        = <b><?= e((string)$au['total']) ?></b>
                    </p>
                </div>
                <?php endforeach; ?>
                <?php if (!$students): ?>
                    <p class="text-sm text-zinc-400 text-center py-10">دانش‌آموزی در این کلاس ثبت نشده است.</p>
                <?php endif; ?>
            </div>

            <?php if ($students): ?>
            <button type="button" onclick="document.querySelectorAll('input[data-auto]').forEach(i => i.value = i.dataset.auto)"
                class="w-full border border-zinc-300 dark:border-zinc-600 text-zinc-700 dark:text-zinc-200 rounded-xl py-2.5 text-xs font-medium mt-5">
                محاسبه‌ی مجدد خودکار نمره‌ی کلاسی همه‌ی دانش‌آموزان
            </button>
            <button type="submit" class="w-full bg-zinc-900 dark:bg-white text-white dark:text-zinc-900 rounded-xl py-3 text-sm font-medium mt-5">ذخیره نمرات</button>
            <p class="text-[10px] text-zinc-400 text-center mt-2">نمره نهایی به‌صورت خودکار (میان‌ترم + پایان‌ترم + کلاسی) محاسبه می‌شود.</p>

            <?php if (!empty($class['pending_term_rollover'])): ?>
            <div class="mt-4 bg-amber-50 dark:bg-amber-900/20 text-amber-600 dark:text-amber-400 text-xs rounded-xl px-4 py-3 text-center">
                نمرات پایان‌ترم این کلاس قبلاً نهایی شده و مدیر اطلاع پیدا کرده است.
            </div>
            <?php else: ?>
            <button type="submit" name="finalize" value="1"
                onclick="return confirm('با این کار نمرات ذخیره و به‌عنوان «پایان‌ترم نهایی» علامت می‌خورد و پیامکی برای مدیر ارسال می‌شود تا کتاب و ترم جدید را تعیین کند. مطمئنید نمرات همه‌ی دانش‌آموزان کامل است؟');"
                class="w-full border-2 border-amber-500 text-amber-600 dark:text-amber-400 rounded-xl py-3 text-sm font-medium mt-3">
                پایان‌دهی نمرات این ترم و اطلاع به مدیر
            </button>
            <p class="text-[10px] text-zinc-400 text-center mt-2">وقتی نمره‌ی پایان‌ترم همه‌ی دانش‌آموزان را وارد کردید، این دکمه را بزنید تا مدیر برای تعیین کتاب و ترم جدید مطلع شود.</p>
            <?php endif; ?>
            <?php endif; ?>
        </form>
    </div>
    <?= theme_toggle_script() ?>
    <script src="../assets/js/date-picker.js?v=1.4"></script>

</body>
</html>