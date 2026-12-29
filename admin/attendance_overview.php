<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/SmsProvider.php';
require_once __DIR__ . '/../includes/student_avatar.php';
require_role(['admin', 'secretary']);

$settings = get_settings();
$appName  = $settings['app_name'] ?? 'آموزشگاه زبان';
$user     = current_user();

$classes = $pdo->query("
    SELECT c.id, c.name, bk.title AS book_title
    FROM classes c
    LEFT JOIN books bk ON bk.id = c.book_id
    WHERE c.is_active=1 ORDER BY c.name
")->fetchAll();
$selectedClass = (int)($_GET['class_id'] ?? ($classes[0]['id'] ?? 0));
$selectedDate  = $_GET['date'] ?? date('Y-m-d');

$selectedClassBookTitle = null;
foreach ($classes as $c) {
    if ((int)$c['id'] === $selectedClass) { $selectedClassBookTitle = $c['book_title']; break; }
}

$flash = '';

//=====================================================
// ذخیره‌ی حضور و غیاب توسط مدیر
// =====================================================
if($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postDate= $_POST['session_date'] ?? $selectedDate;
    $postClass = (int)($_POST['class_id'] ?? $selectedClass);

    $stmt = $pdo->prepare("SELECT * FROM class_sessions WHERE class_id=? AND session_date=?");
    $stmt->execute([$postClass, $postDate]);
    $session = $stmt->fetch();
    if (!$session) {
        $stmtClassBook = $pdo->prepare("SELECT book_id FROM classes WHERE id=?");
        $stmtClassBook->execute([$postClass]);
        $sessionBookId = $stmtClassBook->fetch()['book_id'] ?? null;
        $pdo->prepare("INSERT INTO class_sessions (class_id, session_date, book_id) VALUES (?,?,?)")->execute([$postClass, $postDate, $sessionBookId]);
        $sessionId = (int)$pdo->lastInsertId();
    } else {
        $sessionId = $session['id'];
    }

    $sms = new SmsProvider($pdo, $settings);
    $statuses= $_POST['status'] ?? [];
    $lateMinutes = $_POST['late_minutes'] ?? [];

    // نام کلاس برای پیامک
    $stmtClass = $pdo->prepare("SELECT name FROM classes WHERE id=?");
    $stmtClass->execute([$postClass]);
    $classRow = $stmtClass->fetch();
    $className = $classRow['name'] ?? '';

    // خواندن وضعیت‌های قبلی این جلسه در یک کوئری واحد، قبل از هر نوشتنی —
    // تا مقایسه‌ی "وضعیت قبلی در برابر جدید" (برای تصمیم ارسال پیامک) به کوئری‌های
    // پی‌درپی SELECT/UPDATE داخل حلقه وابسته نباشد (که در این هاست باعث خواندن
    // نتایج قدیمی/کش‌شده می‌شد و به نظر می‌رسید ذخیره اثر نکرده است).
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

    // پیامک فقط برای وضعیت‌هایی که واقعاً تغییر کرده‌اند (بر اساس مقادیر خوانده‌شده قبل از ذخیره)
    foreach ($statuses as $studentId => $status) {
        $studentId = (int)$studentId;
        $previousStatus = $previousStatuses[$studentId] ?? null;

        if (in_array($status, ['absent', 'late'], true) && $previousStatus !== $status) {
            // شناسه ردیف attendance برای این دانش‌آموز (برای لاگ پیامک)
            $idStmt = $pdo->prepare("SELECT id FROM attendance WHERE session_id=? AND student_id=?");
            $idStmt->execute([$sessionId, $studentId]);
            $attendanceRow = $idStmt->fetch();
            $attendanceId = $attendanceRow ? (int)$attendanceRow['id'] : null;

            $stmtStudent = $pdo->prepare("SELECT full_name, phone FROM students WHERE id=?");
            $stmtStudent->execute([$studentId]);
            $studentData= $stmtStudent->fetch();
            $studentName  = $studentData['full_name'];

            if ($status === 'absent' && $attendanceId) {
                $sms->sendAbsenceSms($studentId, $attendanceId, $studentName, $className, $postDate);
            }
        }
    }

    $flash = 'حضور و غیاب با موفقیت ثبت شد.';
    $selectedDate= $postDate;
    $selectedClass = $postClass;
}

// =====================================================
// واکشی دانش‌آموزان + وضعیت ثبت‌شده
// =====================================================
$students = [];
if ($selectedClass) {
    $stmt = $pdo->prepare("
        SELECT s.* FROM class_students cs JOIN students s ON s.id = cs.student_id
        WHERE cs.class_id=? AND cs.is_active=1 ORDER BY s.full_name
    ");
    $stmt->execute([$selectedClass]);
    $students = $stmt->fetchAll();
}

$existingStatus = [];
$session = null;
if ($selectedClass) {
    $stmt = $pdo->prepare("SELECT * FROM class_sessions WHERE class_id=? AND session_date=?");
    $stmt->execute([$selectedClass, $selectedDate]);
    $session = $stmt->fetch();
    if ($session) {
        $stmt = $pdo->prepare("SELECT * FROM attendance WHERE session_id=?");
        $stmt->execute([$session['id']]);
        foreach ($stmt->fetchAll() as $row) {
            $existingStatus[$row['student_id']] = $row;
        }
    }
}

// جلسات اخیر
$recentSessions = [];
if ($selectedClass) {
    $stmt = $pdo->prepare("SELECT session_date FROM class_sessions WHERE class_id=? ORDER BY session_date DESC LIMIT 10");
    $stmt->execute([$selectedClass]);
    $recentSessions = $stmt->fetchAll();
}

// آمار
$counts = ['present' => 0, 'absent' => 0, 'excused' => 0, 'late' => 0];
foreach ($existingStatus as $r) { $counts[$r['status']]++; }
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" class="<?= html_theme_class() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>حضور و غیاب | <?= e($appName) ?></title>
    <link rel="manifest" href="<?= BASE_URL ?>/manifest.php">
    <link href="../assets/css/style.css" rel="stylesheet">
    <link href="../assets/css/admin-desktop-scale.css?v=<?= (int)filemtime(__DIR__ . '/../assets/css/admin-desktop-scale.css') ?>" rel="stylesheet">
    <script src="../assets/js/tailwind.js"></script>
    <script>tailwind.config = { darkMode: 'class' };</script>
</head>
<body class="bg-zinc-100 dark:bg-zinc-950">
    <div class="max-w-md mx-auto min-h-screen bg-white dark:bg-zinc-900 pb-10">

        <header class="bg-zinc-900 dark:bg-zinc-950 px-5 pt-12 pb-5 flex items-center gap-3 sticky top-0 z-10">
            <a href="<?= is_secretary() ? '../secretary/dashboard.php' : 'dashboard.php' ?>" class="text-zinc-400">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
            </a>
            <h1 class="text-white text-base font-medium flex-1">حضور و غیاب</h1>
        </header>

        <?php if ($flash): ?>
        <div class="mx-5 mt-4 bg-green-50 dark:bg-green-900/20 text-green-600 dark:text-green-400 text-xs rounded-xl px-4 py-3"><?= e($flash) ?></div>
        <?php endif; ?>

        <!-- فیلتر کلاس و تاریخ -->
        <form method="GET" class="px-5 pt-5 grid grid-cols-2 gap-3">
            <select name="class_id" onchange="this.form.submit()"
                class="bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-3 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                <?php foreach ($classes as $c): ?>
                <option value="<?= $c['id'] ?>" <?= $selectedClass == $c['id'] ? 'selected' : '' ?>><?= e($c['name']) ?></option>
                <?php endforeach; ?>
            </select>
            <input type="date" name="date" value="<?= e($selectedDate) ?>" onchange="this.form.submit()"
                class="bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-3 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
        </form>

        <?php if ($selectedClass): ?>
        <div class="px-5 pt-3">
            <div class="flex items-center gap-2 bg-blue-50 dark:bg-blue-900/20 text-blue-600 dark:text-blue-400 text-xs rounded-xl px-4 py-2.5">
                <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 6.253v13m0-13C10.832 5.477 9.246 5 7.5 5S4.168 5.477 3 6.253v13C4.168 18.477 5.754 18 7.5 18s3.332.477 4.5 1.253m0-13C13.168 5.477 14.754 5 16.5 5c1.746 0 3.332.477 4.5 1.253v13C19.832 18.477 18.246 18 16.5 18c-1.746 0-3.332.477-4.5 1.253"/></svg>
                <span>کتاب: <?= e($selectedClassBookTitle ?? 'تعیین‌نشده') ?></span>
            </div>
        </div>
        <?php endif; ?>

        <!-- جلسات اخیر -->
        <?php if ($recentSessions): ?>
        <div class="px-5 pt-3 flex gap-2 overflow-x-auto">
            <?php foreach ($recentSessions as $rs): ?>
            <a href="?class_id=<?= $selectedClass ?>&date=<?= $rs['session_date'] ?>"
               class="shrink-0 text-[11px] px-3 py-1.5 rounded-full border <?= $rs['session_date'] == $selectedDate ? 'bg-blue-500 text-white border-blue-500' : 'bg-zinc-50 dark:bg-zinc-800 text-zinc-500 dark:text-zinc-400 border-zinc-200 dark:border-zinc-700' ?>">
                <?= e(gregorianToJalali($rs['session_date'])) ?>
            </a>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <!-- آمار (اگر داده وجود داشت) -->
        <?php if ($session && !empty($existingStatus)): ?>
        <div class="px-5 pt-4 grid grid-cols-4 gap-2">
            <?php foreach ([
                ['present','حاضر','green'],['absent','غایب','red'],
                ['excused','موجه','amber'],['late','تأخیر','orange']
            ] as [$key,$lbl,$clr]): ?>
            <div class="text-center bg-<?= $clr ?>-50 dark:bg-<?= $clr ?>-900/20 rounded-xl py-2">
                <div class="text-sm font-bold text-<?= $clr ?>-600 dark:text-<?= $clr ?>-400"><?= $counts[$key] ?></div>
                <div class="text-[10px] text-zinc-500 dark:text-zinc-400"><?= $lbl ?></div>
            </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>

    <!-- فرم ثبت -->
<form method="POST" class="px-5 py-5">
    <input type="hidden" name="session_date" value="<?= e($selectedDate) ?>">
    <input type="hidden" name="class_id" value="<?= $selectedClass ?>">

    <div class="space-y-2">
        <?php foreach ($students as $s):
            $cur = $existingStatus[$s['id']]['status'] ?? 'present';
            $curMin = $existingStatus[$s['id']]['late_minutes'] ?? '';
        ?>
        <div class="bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl p-3">
            <!-- ردیف اصلی: نام و دکمه‌های وضعیت -->
            <div class="flex items-center gap-3">
                <p class="flex-1 text-sm text-zinc-900 dark:text-white"><?= student_identity_html($s['avatar'] ?? null, $s['full_name'], 'sm') ?></p>
                <div class="flex gap-1">
                   <?php foreach ([
    'present' => ['✓', 'حاضر', '#22c55e'],
    'absent'  => ['✗', 'غایب', '#ef4444'],
    'excused' => ['◆', 'موجه', '#f59e0b'],
    'late'    => ['⏱', 'تأخیر', '#f97316']
] as $val => [$icon, $label, $colorHex]): ?>
<label class="cursor-pointer text-center text-xs w-9 h-9 flex items-center justify-center rounded-lg border border-zinc-300 dark:border-zinc-600 text-zinc-500 dark:text-zinc-400 transition-colors has-[:checked]:bg-[var(--active-color)] has-[:checked]:border-[var(--active-color)] has-[:checked]:text-white"
       title="<?= e($label) ?>"
       style="--active-color: <?= $colorHex ?>;">
    <input type="radio" name="status[<?= $s['id'] ?>]" value="<?= $val ?>" class="hidden"
        onchange="toggleLateInput(<?= $s['id'] ?>, this.value)"
        <?= $cur === $val ? 'checked' : '' ?>>
    <span class="font-bold"><?= $icon ?></span>
</label>
<?php endforeach; ?>

                </div>
            </div>

            <!-- بخش ورود زمان تأخیر (خارج از فلکس اصلی برای قرارگیری در خط بعدی) -->
            <div id="late_wrap_<?= $s['id'] ?>" class="<?= $cur === 'late' ? '' : 'hidden' ?> mt-2">
                <input type="number" min="1" name="late_minutes[<?= $s['id'] ?>]" placeholder="دقیقه" value="<?= e((string)$curMin) ?>"
                    <?= $cur !== 'late' ? 'disabled' : '' ?>
                    class="w-full bg-white dark:bg-zinc-700 border border-zinc-300 dark:border-zinc-600 rounded-lg px-3 py-1.5 text-xs text-zinc-900 dark:text-white outline-none">
            </div>
        </div>
        <?php endforeach; ?>

        <?php if (!$students): ?>
        <p class="text-center text-sm text-zinc-400 py-10">دانش‌آموزی در این کلاس ثبت نشده است.</p>
        <?php endif; ?>
    </div>

    <?php if ($students): ?>
    <button type="submit" class="w-full bg-zinc-900 dark:bg-white text-white dark:text-zinc-900 rounded-xl py-3 text-sm font-medium mt-5">ذخیره</button>
    <?php endif; ?>
</form>

    </div>
    <?= theme_toggle_script() ?><script>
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
    <script src="../assets/js/date-picker.js?v=1.4"></script>

</body>
</html>
