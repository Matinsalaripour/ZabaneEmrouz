<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/message_reply.php';
require_once __DIR__ . '/../includes/student_avatar.php';
require_role(['teacher']);

$settings = get_settings();
$appName  = $settings['app_name'] ?? 'آموزشگاه زبان';
$user     = current_user();

$stmt = $pdo->prepare("SELECT id FROM teachers WHERE user_id=?");
$stmt->execute([$user['id']]);
$teacherId = $stmt->fetch()['id'] ?? 0;

$flash = ''; $errors = [];
$tab = $_GET['tab'] ?? 'sent'; // sent | inbox

// پاسخ یک‌باره / پایان گفتگو در صندوق دریافتی
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['msg_action'])) {
    [$flash, $errors] = msg_handle_post($pdo, $user, 'teacher', (int)$teacherId);
    $tab = 'inbox';
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $title    = trim($_POST['title'] ?? '');
    $body     = trim($_POST['body'] ?? '');
    $target   = $_POST['target'] ?? 'class'; // class | student
    $classId  = (int)($_POST['class_id'] ?? 0);
    $studentId= (int)($_POST['student_id'] ?? 0);

    $stmt = $pdo->prepare("SELECT id FROM classes WHERE id=? AND teacher_id=?");
    $stmt->execute([$classId, $teacherId]);
    if (!$stmt->fetch()) {
        $errors[] = 'کلاس انتخاب‌شده معتبر نیست.';
    } elseif ($title === '' || $body === '') {
        $errors[] = 'عنوان و متن پیام الزامی است.';
    } else {
        if ($target === 'student' && $studentId > 0) {
            $pdo->prepare("INSERT INTO messages (sender_id, sender_role, recipient_role, student_id, title, body) VALUES (?,'teacher','parent',?,?,?)")
                ->execute([$user['id'], $studentId, $title, $body]);
        } else {
            $pdo->prepare("INSERT INTO messages (sender_id, sender_role, recipient_role, class_id, title, body) VALUES (?,'teacher','parent',?,?,?)")
                ->execute([$user['id'], $classId, $title, $body]);
        }
        $flash = 'پیام با موفقیت ارسال شد.';
        $tab = 'sent';
    }
}

$stmt = $pdo->prepare("SELECT * FROM classes WHERE teacher_id=? AND is_active=1 ORDER BY name");
$stmt->execute([$teacherId]);
$myClasses = $stmt->fetchAll();

// پیام‌های ارسالی این معلم (به والدین)
$stmt = $pdo->prepare("
    SELECT m.*, c.name AS class_name, s.full_name AS student_name, s.avatar AS student_avatar
    FROM messages m
    LEFT JOIN classes c ON c.id = m.class_id
    LEFT JOIN students s ON s.id = m.student_id
    WHERE m.sender_id = ? AND m.sender_role = 'teacher'
    ORDER BY m.created_at DESC LIMIT 20
");
$stmt->execute([$user['id']]);
$sentMessages = $stmt->fetchAll();

// پیام‌های دریافتی خطاب به این معلم — از والدین (مربوط به یک دانش‌آموز)
// یا از مدیریت (پیام عمومی بدون دانش‌آموز خاص)؛ به همین دلیل JOIN با
// students باید LEFT باشد وگرنه پیام‌های عمومی مدیر حذف می‌شوند.
$stmt = $pdo->prepare("
    SELECT m.*, s.full_name AS student_name, s.avatar AS student_avatar, u.full_name AS sender_name
    FROM messages m
    LEFT JOIN students s ON s.id = m.student_id
    JOIN users u ON u.id = m.sender_id
    WHERE m.recipient_role = 'teacher' AND m.recipient_teacher_id = ?
    ORDER BY m.created_at DESC LIMIT 20
");
$stmt->execute([$teacherId]);
$inboxMessages = $stmt->fetchAll();
$myReplies = msg_load_replies($pdo, array_column($inboxMessages, 'id'), (int)$user['id'], 'teacher');

$unreadCount = 0;
foreach ($inboxMessages as $im) if (!$im['is_read']) $unreadCount++;

// علامت‌گذاری خوانده‌شده هنگام باز کردن تب دریافتی
if ($tab === 'inbox' && $unreadCount > 0) {
    $pdo->prepare("UPDATE messages SET is_read=1, read_at=NOW() WHERE recipient_role='teacher' AND recipient_teacher_id=? AND is_read=0")
        ->execute([$teacherId]);
}
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" class="<?= html_theme_class() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>پیام‌ها | <?= e($appName) ?></title>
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
            <h1 class="text-white text-base font-medium flex-1">پیام‌ها</h1>
        </header>

        <div class="flex border-b border-zinc-200 dark:border-zinc-800 sticky top-[68px] bg-white dark:bg-zinc-900 z-10">
            <a href="?tab=sent" class="flex-1 text-center py-3 text-xs font-medium <?= $tab === 'sent' ? 'text-zinc-900 dark:text-white border-b-2 border-zinc-900 dark:border-white' : 'text-zinc-400' ?>">
                ارسال پیام
            </a>
            <a href="?tab=inbox" class="flex-1 text-center py-3 text-xs font-medium relative <?= $tab === 'inbox' ? 'text-zinc-900 dark:text-white border-b-2 border-zinc-900 dark:border-white' : 'text-zinc-400' ?>">
                پیام‌های دریافتی
                <?php if ($unreadCount > 0): ?>
                <span class="absolute top-1.5 left-1/2 translate-x-4 bg-red-500 text-white text-[9px] w-4 h-4 rounded-full flex items-center justify-center"><?= $unreadCount ?></span>
                <?php endif; ?>
            </a>
        </div>

        <?php if ($flash): ?>
        <div class="mx-5 mt-4 bg-green-50 dark:bg-green-900/20 text-green-600 dark:text-green-400 text-xs rounded-xl px-4 py-3"><?= e($flash) ?></div>
        <?php endif; ?>
        <?php if ($errors): ?>
        <div class="mx-5 mt-4 bg-red-50 dark:bg-red-900/20 text-red-600 dark:text-red-400 text-xs rounded-xl px-4 py-3"><?= e(implode(' ', $errors)) ?></div>
        <?php endif; ?>

        <?php if ($tab === 'sent'): ?>
        <form method="POST" class="px-5 py-5 space-y-3">
            <div>
                <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">کلاس</label>
                <select name="class_id" id="classSelect" required onchange="loadStudents()"
                    class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                    <?php foreach ($myClasses as $c): ?>
                    <option value="<?= $c['id'] ?>"><?= e($c['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="flex items-center gap-3">
                <label class="flex items-center gap-1.5 text-xs text-zinc-600 dark:text-zinc-300">
                    <input type="radio" name="target" value="class" checked onchange="toggleStudentSelect()"> کل کلاس
                </label>
                <label class="flex items-center gap-1.5 text-xs text-zinc-600 dark:text-zinc-300">
                    <input type="radio" name="target" value="student" onchange="toggleStudentSelect()"> یک دانش‌آموز خاص
                </label>
            </div>

            <div id="studentWrap" class="hidden">
                <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">دانش‌آموز</label>
                <select name="student_id" id="studentSelect" class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none"></select>
            </div>

            <div>
                <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">عنوان پیام</label>
                <input type="text" name="title" required class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
            </div>
            <div>
                <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">متن پیام</label>
                <textarea name="body" required rows="4" class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none resize-none"></textarea>
            </div>
            <button type="submit" class="w-full bg-zinc-900 dark:bg-white text-white dark:text-zinc-900 rounded-xl py-3 text-sm font-medium">ارسال پیام</button>
        </form>

        <div class="px-5 pb-5">
            <h2 class="text-xs font-medium text-zinc-500 dark:text-zinc-400 mb-3">پیام‌های ارسال‌شده</h2>
            <div class="space-y-2">
                <?php foreach ($sentMessages as $m): ?>
                <div class="bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-3">
                    <div class="flex items-center justify-between mb-1">
                        <span class="text-sm text-zinc-800 dark:text-zinc-200"><?= e($m['title']) ?></span>
                        <span class="text-[10px] text-zinc-400"><?= e(gregorianToJalali(date('Y-m-d', strtotime($m['created_at'])))) ?></span>
                    </div>
                    <p class="text-[11px] text-zinc-400">
                        <?= $m['student_name'] ? 'به: ' . student_identity_html($m['student_avatar'] ?? null, $m['student_name'], 'sm') : ($m['class_name'] ? 'به کل کلاس: ' . e($m['class_name']) : 'پاسخ به پیام دریافتی') ?>
                    </p>
                </div>
                <?php endforeach; ?>
                <?php if (!$sentMessages): ?>
                    <p class="text-xs text-zinc-400 text-center py-6">پیامی ارسال نکرده‌اید.</p>
                <?php endif; ?>
            </div>
        </div>

        <?php else: ?>
        <div class="px-5 py-5 space-y-2">
            <?php foreach ($inboxMessages as $m): ?>
            <div class="bg-white dark:bg-zinc-800 border <?= $m['is_read'] ? 'border-zinc-200 dark:border-zinc-700' : 'border-amber-300 dark:border-amber-700' ?> rounded-2xl p-4">
                <div class="flex items-start justify-between mb-1">
                    <h3 class="text-sm font-medium text-zinc-900 dark:text-white"><?= e($m['title']) ?></h3>
                    <span class="text-[10px] text-zinc-400 shrink-0"><?= e(gregorianToJalali(date('Y-m-d', strtotime($m['created_at'])))) ?></span>
                </div>
                <p class="text-xs text-zinc-600 dark:text-zinc-300 leading-6"><?= nl2br(e($m['body'])) ?></p>
                <p class="text-[10px] text-zinc-400 mt-2">
                    از طرف: <?= e($m['sender_name']) ?><?php if ($m['student_name']): ?> — دانش‌آموز: <?= student_identity_html($m['student_avatar'] ?? null, $m['student_name'], 'sm') ?><?php endif; ?>
                    <?php if (!$m['is_read']): ?><span class="text-amber-500 mr-1">(جدید)</span><?php endif; ?>
                </p>
                <?php msg_reply_box($m, $myReplies[(int)$m['id']] ?? null); ?>
            </div>
            <?php endforeach; ?>
            <?php if (!$inboxMessages): ?>
                <p class="text-sm text-zinc-400 text-center py-10">پیامی از والدین دریافت نشده است.</p>
            <?php endif; ?>
        </div>
        <?php endif; ?>
    </div>

    <?= theme_toggle_script() ?>
    <script>
        const classStudents = {
            <?php foreach ($myClasses as $c):
                $stmt2 = $pdo->prepare("SELECT s.id, s.full_name FROM class_students cs JOIN students s ON s.id=cs.student_id WHERE cs.class_id=? AND cs.is_active=1");
                $stmt2->execute([$c['id']]);
                $list = $stmt2->fetchAll();
            ?>
            "<?= $c['id'] ?>": <?= json_encode($list, JSON_UNESCAPED_UNICODE) ?>,
            <?php endforeach; ?>
        };
        function toggleStudentSelect() {
            const isStudent = document.querySelector('input[name=target]:checked').value === 'student';
            document.getElementById('studentWrap').classList.toggle('hidden', !isStudent);
            if (isStudent) loadStudents();
        }
        function loadStudents() {
            const classId = document.getElementById('classSelect').value;
            const sel = document.getElementById('studentSelect');
            sel.innerHTML = '';
            (classStudents[classId] || []).forEach(s => {
                const opt = document.createElement('option');
                opt.value = s.id;
                opt.textContent = s.full_name;
                sel.appendChild(opt);
            });
        }
    </script>
    <script src="../assets/js/date-picker.js?v=1.4"></script>
</body>
</html>
