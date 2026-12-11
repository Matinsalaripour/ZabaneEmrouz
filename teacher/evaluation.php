<?php
require_once __DIR__ . '/../config.php';
require_role(['teacher']);

$settings = get_settings();
$appName  = $settings['app_name'] ?? 'آموزشگاه زبان';
$user     = current_user();

$stmt = $pdo->prepare("SELECT id FROM teachers WHERE user_id=?");
$stmt->execute([$user['id']]);
$teacherId = $stmt->fetch()['id'] ?? 0;

$classId = (int)($_GET['class_id'] ?? 0);
$date    = $_GET['date'] ?? date('Y-m-d');

$stmt = $pdo->prepare("
    SELECT c.*, bk.title AS book_title
    FROM classes c
    LEFT JOIN books bk ON bk.id = c.book_id
    WHERE c.id=? AND c.teacher_id=?
");
$stmt->execute([$classId, $teacherId]);
$class = $stmt->fetch();
if (!$class) {
    redirect('teacher/dashboard.php');
}

$flash = '';
$ratingLabels = ['excellent'=>['عالی','green'],'good'=>['خوب','blue'],'average'=>['متوسط','amber'],'weak'=>['ضعیف','red']];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postDate = $_POST['session_date'] ?? $date;

    $stmt = $pdo->prepare("SELECT * FROM class_sessions WHERE class_id=? AND session_date=?");
    $stmt->execute([$classId, $postDate]);
    $session = $stmt->fetch();
    if (!$session) {
    $pdo->prepare("INSERT INTO class_sessions (class_id, session_date, book_id) VALUES (?,?,?)")
        ->execute([$classId, $postDate, $class['book_id']]);
    $sessionId = (int)$pdo->lastInsertId();
} else {
    $sessionId = $session['id'];
}

    // دانش‌آموزانی که در این جلسه «غایب» یا «غیبت موجه» ثبت شده‌اند، اصلاً
    // نباید ارزشیابی روزانه برایشان ثبت شود (چون در کلاس حضور نداشته‌اند).
    // این یک بررسی سمت سرور است؛ حتی اگر کسی فرم را دستکاری کند، رتبه‌ی
    // ارسالی برای این دانش‌آموزان نادیده گرفته می‌شود.
    $absentStudentIds = [];
    $attStmt = $pdo->prepare("SELECT student_id FROM attendance WHERE session_id=? AND status IN ('absent','excused')");
    $attStmt->execute([$sessionId]);
    foreach ($attStmt->fetchAll() as $row) {
        $absentStudentIds[(int)$row['student_id']] = true;
    }

    foreach (($_POST['rating'] ?? []) as $studentId => $rating) {
        $studentId = (int)$studentId;
        if (isset($absentStudentIds[$studentId])) continue; // غایب/موجه — ارزشیابی برای این جلسه ثبت نمی‌شود
        $note = trim($_POST['note'][$studentId] ?? '');

        $stmt = $pdo->prepare("SELECT id FROM daily_evaluations WHERE session_id=? AND student_id=?");
        $stmt->execute([$sessionId, $studentId]);
        $existing = $stmt->fetch();

        if ($existing) {
            $pdo->prepare("UPDATE daily_evaluations SET rating=?, note=?, recorded_by=? WHERE id=?")
                ->execute([$rating, $note ?: null, $user['id'], $existing['id']]);
        } else {
            $pdo->prepare("INSERT INTO daily_evaluations (session_id, student_id, rating, note, recorded_by) VALUES (?,?,?,?,?)")
                ->execute([$sessionId, $studentId, $rating, $note ?: null, $user['id']]);
        }
    }
    $flash = 'ارزشیابی روزانه ثبت شد.';
    $date = $postDate;
}

$stmt = $pdo->prepare("
    SELECT s.* FROM class_students cs JOIN students s ON s.id = cs.student_id
    WHERE cs.class_id=? AND cs.is_active=1 ORDER BY s.full_name
");
$stmt->execute([$classId]);
$students = $stmt->fetchAll();

$existingEval = [];
// وضعیت حضور و غیاب دانش‌آموزان در همین جلسه — برای غیرفعال کردن ارزشیابی
// روزانه‌ی دانش‌آموزانی که «غایب» یا «غیبت موجه» ثبت شده‌اند
$attendanceStatus = [];
$stmt = $pdo->prepare("SELECT * FROM class_sessions WHERE class_id=? AND session_date=?");
$stmt->execute([$classId, $date]);
$session = $stmt->fetch();
if ($session) {
    $stmt = $pdo->prepare("SELECT * FROM daily_evaluations WHERE session_id=?");
    $stmt->execute([$session['id']]);
    foreach ($stmt->fetchAll() as $row) {
        $existingEval[$row['student_id']] = $row;
    }

    $attStmt = $pdo->prepare("SELECT student_id, status FROM attendance WHERE session_id=?");
    $attStmt->execute([$session['id']]);
    foreach ($attStmt->fetchAll() as $row) {
        $attendanceStatus[$row['student_id']] = $row['status'];
    }
}
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" class="<?= html_theme_class() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>ارزشیابی روزانه | <?= e($appName) ?></title>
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
                <p class="text-zinc-400 text-[11px]">ارزشیابی روزانه</p>
            </div>
        </header>

        <div class="px-5 pt-4">
            <div class="flex items-center gap-2 bg-blue-50 dark:bg-blue-900/20 text-blue-600 dark:text-blue-400 text-xs rounded-xl px-4 py-2.5">
                <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 6.253v13m0-13C10.832 5.477 9.246 5 7.5 5S4.168 5.477 3 6.253v13C4.168 18.477 5.754 18 7.5 18s3.332.477 4.5 1.253m0-13C13.168 5.477 14.754 5 16.5 5c1.746 0 3.332.477 4.5 1.253v13C19.832 18.477 18.246 18 16.5 18c-1.746 0-3.332.477-4.5 1.253"/></svg>
                <span>کتاب: <?= e($class['book_title'] ?? 'تعیین‌نشده') ?></span>
            </div>
        </div>

        <?php if ($flash): ?>
        <div class="mx-5 mt-4 bg-green-50 dark:bg-green-900/20 text-green-600 dark:text-green-400 text-xs rounded-xl px-4 py-3"><?= e($flash) ?></div>
        <?php endif; ?>

        <form method="GET" class="px-5 pt-5">
            <input type="hidden" name="class_id" value="<?= $classId ?>">
            <input type="date" name="date" value="<?= e($date) ?>" onchange="this.form.submit()"
                class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
        </form>

        <form method="POST" class="px-5 py-5">
            <input type="hidden" name="session_date" value="<?= e($date) ?>">
            <div class="space-y-3">
                <?php foreach ($students as $s):
                    $cur = $existingEval[$s['id']]['rating'] ?? '';
                    $curNote = $existingEval[$s['id']]['note'] ?? '';
                    // اگر دانش‌آموز در این جلسه «غایب» یا «غیبت موجه» ثبت شده،
                    // ارزشیابی روزانه برایش غیرفعال می‌شود (چه در ظاهر، چه در
                    // پردازش سمت سرور بالاتر).
                    $absStatus = $attendanceStatus[$s['id']] ?? null;
                    $isAbsentOrExcused = in_array($absStatus, ['absent', 'excused'], true);
                    $absLabel = $absStatus === 'absent' ? 'غیبت غیرموجه' : ($absStatus === 'excused' ? 'غیبت موجه' : '');
                ?>
                <div class="bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-2xl p-4 <?= $isAbsentOrExcused ? 'opacity-60' : '' ?>">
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
                        <?php if ($isAbsentOrExcused): ?>
                        <span class="text-[10px] font-medium px-2 py-0.5 rounded-full bg-red-50 dark:bg-red-900/20 text-red-600 dark:text-red-400"><?= e($absLabel) ?></span>
                        <?php endif; ?>
                    </div>
                    <?php if ($isAbsentOrExcused): ?>
                    <p class="text-[11px] text-zinc-400 mb-2">دانش‌آموز در این جلسه غایب بوده و ارزشیابی روزانه برای او ثبت نمی‌شود.</p>
                    <?php endif; ?>
                    <div class="grid grid-cols-4 gap-1.5 mb-2">
                        <?php foreach ($ratingLabels as $val => [$label, $color]): ?>
                        <label class="<?= $isAbsentOrExcused ? 'cursor-not-allowed opacity-50' : 'cursor-pointer' ?> text-center text-[11px] py-2 rounded-lg border border-zinc-200 dark:border-zinc-700 text-zinc-500 dark:text-zinc-400
                            has-[:checked]:bg-<?= $color ?>-500 has-[:checked]:text-white has-[:checked]:border-<?= $color ?>-500">
                            <input type="radio" name="rating[<?= $s['id'] ?>]" value="<?= $val ?>" class="hidden" <?= $cur===$val?'checked':'' ?> <?= $isAbsentOrExcused ? 'disabled' : '' ?>>
                            <?= e($label) ?>
                        </label>
                        <?php endforeach; ?>
                    </div>
                    <input type="text" name="note[<?= $s['id'] ?>]" value="<?= e($curNote) ?>" placeholder="یادداشت اختیاری..." <?= $isAbsentOrExcused ? 'disabled' : '' ?>
                        class="w-full bg-zinc-50 dark:bg-zinc-700 border border-zinc-200 dark:border-zinc-600 rounded-xl px-4 py-2 text-xs text-zinc-900 dark:text-white outline-none <?= $isAbsentOrExcused ? 'cursor-not-allowed' : '' ?>">
                </div>
                <?php endforeach; ?>
                <?php if (!$students): ?>
                    <p class="text-sm text-zinc-400 text-center py-10">دانش‌آموزی در این کلاس ثبت نشده است.</p>
                <?php endif; ?>
            </div>

            <?php if ($students): ?>
            <button type="submit" class="w-full bg-zinc-900 dark:bg-white text-white dark:text-zinc-900 rounded-xl py-3 text-sm font-medium mt-5">ذخیره ارزشیابی</button>
            <?php endif; ?>
        </form>
    </div>
    <?= theme_toggle_script() ?>
    <script src="../assets/js/date-picker.js?v=1.4"></script>

</body>
</html>