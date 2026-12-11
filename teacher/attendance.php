<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/SmsProvider.php';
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
    $sms = new SmsProvider($pdo, $settings);
    $statuses = $_POST['status'] ?? [];
    $lateMinutes = $_POST['late_minutes'] ?? [];

    // خواندن وضعیت‌های قبلی این جلسه در یک کوئری واحد، پیش از هرگونه نوشتن —
    // تا تشخیص "تغییر وضعیت" (برای تصمیم ارسال پیامک) به SELECT/UPDATE پی‌درپی
    // داخل حلقه وابسته نباشد.
    $prevStmt = $pdo->prepare("SELECT student_id, status FROM attendance WHERE session_id=?");
    $prevStmt->execute([$sessionId]);
    $previousStatuses = [];
    foreach ($prevStmt->fetchAll() as $row) {
        $previousStatuses[(int)$row['student_id']] = $row['status'];
    }

    $pdo->beginTransaction();
    try {
        $upsert = $pdo->prepare("
            INSERT INTO attendance (session_id, student_id, status, late_minutes, recorded_by)
            VALUES (?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE status = VALUES(status), late_minutes = VALUES(late_minutes), recorded_by = VALUES(recorded_by)
        ");
        foreach ($statuses as $studentId => $status) {
            $studentId = (int)$studentId;
            $minutes = $status === 'late' ? (int)($lateMinutes[$studentId] ?? 0) : 0;
            $upsert->execute([$sessionId, $studentId, $status, $minutes, $user['id']]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }

    foreach ($statuses as $studentId => $status) {
        $studentId = (int)$studentId;
        $previousStatus = $previousStatuses[$studentId] ?? null;

        // ارسال پیامک فقط برای تغییرات جدید (از حاضر به غایب/تأخیر)
        if (in_array($status, ['absent', 'late'], true) && $previousStatus !== $status) {
            $idStmt = $pdo->prepare("SELECT id FROM attendance WHERE session_id=? AND student_id=?");
            $idStmt->execute([$sessionId, $studentId]);
            $attendanceRow = $idStmt->fetch();
            $attendanceId = $attendanceRow ? (int)$attendanceRow['id'] : null;

            $stmtStudent = $pdo->prepare("SELECT full_name, phone FROM students WHERE id=?");
            $stmtStudent->execute([$studentId]);
            $studentData = $stmtStudent->fetch();
            $studentName = $studentData['full_name'];

            if ($status === 'absent' && $attendanceId) {
                $sms->sendAbsenceSms($studentId, $attendanceId, $studentName, $class['name'], $postDate);
            }
        }
    }

    $flash = 'حضور و غیاب با موفقیت ثبت شد.';
    $date = $postDate;
}

$stmt = $pdo->prepare("
    SELECT s.* FROM class_students cs JOIN students s ON s.id = cs.student_id
    WHERE cs.class_id=? AND cs.is_active=1 ORDER BY s.full_name
");
$stmt->execute([$classId]);
$students = $stmt->fetchAll();

$existingStatus = [];
$stmt = $pdo->prepare("SELECT * FROM class_sessions WHERE class_id=? AND session_date=?");
$stmt->execute([$classId, $date]);
$session = $stmt->fetch();
if ($session) {
    $stmt = $pdo->prepare("SELECT * FROM attendance WHERE session_id=?");
    $stmt->execute([$session['id']]);
    foreach ($stmt->fetchAll() as $row) {
        $existingStatus[$row['student_id']] = $row;
    }
}
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" class="<?= html_theme_class() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>حضور و غیاب | <?= e($appName) ?></title>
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
                <p class="text-zinc-400 text-[11px]">حضور و غیاب</p>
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
            <div class="space-y-2">
                <?php foreach ($students as $s):
                    $cur = $existingStatus[$s['id']]['status'] ?? 'present';
                    $curMin = $existingStatus[$s['id']]['late_minutes'] ?? '';
                ?>
                <div class="bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl p-3" data-student="<?= $s['id'] ?>">
                    <div class="flex items-center gap-3">
                        <div class="flex flex-1 min-w-0 items-center gap-2">
                            <div class="w-9 h-9 shrink-0 overflow-hidden rounded-full bg-blue-100 dark:bg-zinc-700 flex items-center justify-center text-xs font-medium text-blue-700 dark:text-zinc-200">
                                <?php if (!empty($s['avatar'])): ?>
                                <img src="../assets/avatars/students/<?= e($s['avatar']) ?>" alt="" class="w-full h-full object-cover">
                                <?php else: ?>
                                <?= e(mb_substr($s['full_name'], 0, 1)) ?>
                                <?php endif; ?>
                            </div>
                            <p class="truncate text-sm text-zinc-900 dark:text-white"><?= e($s['full_name']) ?></p>
                        </div>
                        <div class="flex gap-1">
                            <?php
                            $opts = [
                                'present' => ['✓', 'حاضر', 'green'],
                                'absent' => ['✗', 'غایب', 'red'],
                                'excused' => ['◆', 'موجه', 'amber'],
                                'late' => ['⏱', 'تأخیر', 'orange']
                            ];
                            foreach ($opts as $val => [$icon, $label, $color]):
                            ?>
                            <label class="cursor-pointer text-center text-xs w-9 h-9 flex items-center justify-center rounded-lg border border-zinc-300 dark:border-zinc-600 text-zinc-500 dark:text-zinc-400
                                has-[:checked]:bg-<?= $color ?>-500 has-[:checked]:text-white has-[:checked]:border-<?= $color ?>-500 transition-colors" title="<?= e($label) ?>">
                                <input type="radio" name="status[<?= $s['id'] ?>]" value="<?= $val ?>" class="hidden"
                                    onchange="toggleLateInput(<?= $s['id'] ?>, this.value)"
                                    <?= $cur===$val ? 'checked' : '' ?>>
                                <span class="font-bold"><?= $icon ?></span>
                            </label>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <div id="late_wrap_<?= $s['id'] ?>" class="<?= $cur==='late' ? '' : 'hidden' ?> mt-2">
                        <input type="number" min="1" name="late_minutes[<?= $s['id'] ?>]" placeholder="دقیقه" value="<?= e((string)$curMin) ?>"
                            <?= $cur !== 'late' ? 'disabled' : '' ?>
                            class="w-full bg-white dark:bg-zinc-700 border border-zinc-300 dark:border-zinc-600 rounded-lg px-3 py-1.5 text-xs text-zinc-900 dark:text-white outline-none">
                    </div>
                </div>
                <?php endforeach; ?>
                <?php if (!$students): ?>
                    <p class="text-sm text-zinc-400 text-center py-10">دانش‌آموزی در این کلاس ثبت نشده است.</p>
                <?php endif; ?>
            </div>

            <?php if ($students): ?>
            <button type="submit" class="w-full bg-zinc-900 dark:bg-white text-white dark:text-zinc-900 rounded-xl py-3 text-sm font-medium mt-5">ذخیره</button>
            <?php endif; ?>
        </form>
    </div>
    <?= theme_toggle_script() ?>
    <script>
        function toggleLateInput(studentId, value) {
            const wrap = document.getElementById('late_wrap_' + studentId);
            const isLate = value === 'late';
            wrap.classList.toggle('hidden', !isLate);
            const input = wrap.querySelector('input[name^="late_minutes"]');
            if (input) {
                input.disabled = !isLate;
                if (isLate && !input.value) input.value = 1;
            }
        }
    </script>
    <script src="../assets/js/date-picker.js?v=1.5"></script>

</body>
</html>
