<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/student_avatar.php';
require_role(['parent']);

$settings = get_settings();
$appName  = $settings['app_name'] ?? 'آموزشگاه زبان';
$user     = current_user();

$childId = (int)($_GET['child_id'] ?? $_POST['child_id'] ?? 0);
$tab     = $_GET['tab'] ?? 'inbox'; // inbox | sent

$stmt = $pdo->prepare("
    SELECT s.* FROM student_parent sp JOIN students s ON s.id = sp.student_id
    WHERE sp.parent_user_id=? AND sp.student_id=?
");
$stmt->execute([$user['id'], $childId]);
$child = $stmt->fetch();
if (!$child) {
    redirect('parent/dashboard.php');
}

// معلم فعلی این دانش‌آموز
$stmt = $pdo->prepare("
    SELECT t.id AS teacher_id, u.full_name AS teacher_name
    FROM class_students cs
    JOIN classes c ON c.id = cs.class_id
    JOIN teachers t ON t.id = c.teacher_id
    JOIN users u ON u.id = t.user_id
    WHERE cs.student_id=? AND cs.is_active=1 LIMIT 1
");
$stmt->execute([$childId]);
$teacherInfo = $stmt->fetch();

$classId = null;
$stmt = $pdo->prepare("SELECT class_id FROM class_students WHERE student_id=? AND is_active=1 LIMIT 1");
$stmt->execute([$childId]);
$classId = $stmt->fetchColumn();

$flash = ''; $errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $title  = trim($_POST['title'] ?? '');
    $body   = trim($_POST['body'] ?? '');
    $target = $_POST['target'] ?? 'teacher'; // teacher | admin

    if ($title === '' || $body === '') {
        $errors[] = 'عنوان و متن پیام الزامی است.';
    } elseif ($target === 'teacher' && !$teacherInfo) {
        $errors[] = 'معلمی برای این دانش‌آموز یافت نشد.';
    } else {
        if ($target === 'teacher') {
            $pdo->prepare("
                INSERT INTO messages (sender_id, sender_role, recipient_role, recipient_teacher_id, student_id, title, body)
                VALUES (?,'parent','teacher',?,?,?,?)
            ")->execute([$user['id'], $teacherInfo['teacher_id'], $childId, $title, $body]);
        } else {
            $pdo->prepare("
                INSERT INTO messages (sender_id, sender_role, recipient_role, student_id, title, body)
                VALUES (?,'parent','admin',?,?,?)
            ")->execute([$user['id'], $childId, $title, $body]);
        }
        $flash = 'پیام شما ارسال شد.';
        $tab = 'sent';
    }
}

// دریافتی (پیام‌های معلم/مدیر خطاب به این دانش‌آموز یا کلاسش)
// وضعیت خوانده‌شده برای هر والد جداگانه در جدول message_reads نگه‌داری می‌شود
// (چون یک پیامِ کلاسی بین چند والد مشترک است و ستون ساده‌ی is_read روی خودِ
// پیام برای این حالت کافی نیست).
$stmt = $pdo->prepare("
    SELECT m.*, u.full_name AS sender_name, mr.read_at AS my_read_at
    FROM messages m
    JOIN users u ON u.id = m.sender_id
    LEFT JOIN message_reads mr ON mr.message_id = m.id AND mr.parent_user_id = ?
    WHERE m.recipient_role='parent' AND (m.student_id = ? OR m.class_id = ?)
    ORDER BY m.created_at DESC
");
$stmt->execute([$user['id'], $childId, $classId ?: 0]);
$inboxMessages = $stmt->fetchAll();

// همین که والد این تب را باز می‌کند، تمام پیام‌های نمایش‌داده‌شده برایش
// خوانده‌شده علامت بخورند تا شمارنده‌ی «خوانده‌نشده» در داشبورد درست پاک شود.
if ($tab === 'inbox' && $inboxMessages) {
    $markRead = $pdo->prepare("
        INSERT INTO message_reads (message_id, parent_user_id, read_at)
        VALUES (?, ?, NOW())
        ON DUPLICATE KEY UPDATE read_at = VALUES(read_at)
    ");
    foreach ($inboxMessages as &$im) {
        if ($im['my_read_at'] === null) {
            $markRead->execute([$im['id'], $user['id']]);
            $im['my_read_at'] = date('Y-m-d H:i:s');
        }
    }
    unset($im);
}

// ارسالی (پیام‌های این والد برای این فرزند)
$stmt = $pdo->prepare("
    SELECT * FROM messages
    WHERE sender_id=? AND sender_role='parent' AND student_id=?
    ORDER BY created_at DESC
");
$stmt->execute([$user['id'], $childId]);
$sentMessages = $stmt->fetchAll();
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
    <script>tailwind.config = { darkMode: 'class' };</script>
</head>
<body class="bg-zinc-100 dark:bg-zinc-950">
    <div class="max-w-md mx-auto min-h-screen bg-white dark:bg-zinc-900 pb-10">

        <header class="bg-zinc-900 dark:bg-zinc-950 px-5 pt-12 pb-5 flex items-center gap-3 sticky top-0 z-10">
            <a href="dashboard.php?child_id=<?= $childId ?>" class="text-zinc-400">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
            </a>
            <div class="flex-1">
                <h1 class="text-white text-sm font-medium">پیام‌ها</h1>
                <p class="text-zinc-400 text-[11px]"><?= student_identity_html($child['avatar'] ?? null, $child['full_name'], 'sm') ?></p>
            </div>
        </header>

        <?= get_parent_high_debt_banner_html($pdo, $user) ?>

        <div class="flex border-b border-zinc-200 dark:border-zinc-800 sticky top-[68px] bg-white dark:bg-zinc-900 z-10">
            <a href="?tab=inbox&child_id=<?= $childId ?>" class="flex-1 text-center py-3 text-xs font-medium <?= $tab === 'inbox' ? 'text-zinc-900 dark:text-white border-b-2 border-zinc-900 dark:border-white' : 'text-zinc-400' ?>">
                پیام‌های دریافتی
            </a>
            <a href="?tab=sent&child_id=<?= $childId ?>" class="flex-1 text-center py-3 text-xs font-medium <?= $tab === 'sent' ? 'text-zinc-900 dark:text-white border-b-2 border-zinc-900 dark:border-white' : 'text-zinc-400' ?>">
                ارسال پیام
            </a>
        </div>

        <?php if ($flash): ?>
        <div class="mx-5 mt-4 bg-green-50 dark:bg-green-900/20 text-green-600 dark:text-green-400 text-xs rounded-xl px-4 py-3"><?= e($flash) ?></div>
        <?php endif; ?>
        <?php if ($errors): ?>
        <div class="mx-5 mt-4 bg-red-50 dark:bg-red-900/20 text-red-600 dark:text-red-400 text-xs rounded-xl px-4 py-3"><?= e(implode(' ', $errors)) ?></div>
        <?php endif; ?>

        <?php if ($tab === 'inbox'): ?>
        <div class="px-5 py-5 space-y-3">
            <?php foreach ($inboxMessages as $m): ?>
            <div class="bg-white dark:bg-zinc-800 border <?= $m['my_read_at'] ? 'border-zinc-200 dark:border-zinc-700' : 'border-amber-300 dark:border-amber-700' ?> rounded-2xl p-4">
                <div class="flex items-start justify-between mb-2">
                    <h3 class="text-sm font-medium text-zinc-900 dark:text-white"><?= e($m['title']) ?></h3>
                    <span class="text-[10px] text-zinc-400 shrink-0"><?= e(gregorianToJalali(date('Y-m-d', strtotime($m['created_at'])))) ?></span>
                </div>
                <p class="text-xs text-zinc-600 dark:text-zinc-300 leading-6"><?= nl2br(e($m['body'])) ?></p>
                <p class="text-[10px] text-zinc-400 mt-2">
                    از طرف: <?= e($m['sender_name']) ?>
                    <?php if (!$m['my_read_at']): ?><span class="text-amber-500 mr-1">(جدید)</span><?php endif; ?>
                </p>
            </div>
            <?php endforeach; ?>
            <?php if (!$inboxMessages): ?>
                <p class="text-sm text-zinc-400 text-center py-10">پیامی برای نمایش وجود ندارد.</p>
            <?php endif; ?>
        </div>

        <?php else: ?>
        <form method="POST" class="px-5 py-5 space-y-3">
            <input type="hidden" name="child_id" value="<?= $childId ?>">
            <div>
                <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">گیرنده</label>
                <div class="flex items-center gap-3">
                    <label class="flex items-center gap-1.5 text-xs text-zinc-600 dark:text-zinc-300">
                        <input type="radio" name="target" value="teacher" checked>
                        معلم<?= $teacherInfo ? ' (' . e($teacherInfo['teacher_name']) . ')' : '' ?>
                    </label>
                    <label class="flex items-center gap-1.5 text-xs text-zinc-600 dark:text-zinc-300">
                        <input type="radio" name="target" value="admin"> مدیریت آموزشگاه
                    </label>
                </div>
            </div>
            <div>
                <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">عنوان پیام</label>
                <input type="text" name="title" required class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
            </div>
            <div>
                <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">متن پیام</label>
                <textarea name="body" required rows="5" class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none resize-none"></textarea>
            </div>
            <button type="submit" class="w-full bg-zinc-900 dark:bg-white text-white dark:text-zinc-900 rounded-xl py-3 text-sm font-medium">ارسال پیام</button>
        </form>

        <div class="px-5 pb-5">
            <h2 class="text-xs font-medium text-zinc-500 dark:text-zinc-400 mb-3">پیام‌های ارسال‌شده شما</h2>
            <div class="space-y-2">
                <?php foreach ($sentMessages as $m): ?>
                <div class="bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-3">
                    <div class="flex items-center justify-between mb-1">
                        <span class="text-sm text-zinc-800 dark:text-zinc-200"><?= e($m['title']) ?></span>
                        <span class="text-[10px] text-zinc-400"><?= e(gregorianToJalali(date('Y-m-d', strtotime($m['created_at'])))) ?></span>
                    </div>
                    <p class="text-[11px] text-zinc-400">
                        به: <?= $m['recipient_role'] === 'teacher' ? 'معلم' : 'مدیریت' ?>
                        <?= $m['is_read'] ? '· <span class="text-green-500">خوانده‌شده</span>' : '· <span class="text-amber-500">در انتظار مطالعه</span>' ?>
                    </p>
                </div>
                <?php endforeach; ?>
                <?php if (!$sentMessages): ?>
                    <p class="text-xs text-zinc-400 text-center py-6">پیامی ارسال نکرده‌اید.</p>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>
    </div>
    <?= theme_toggle_script() ?>
    <script src="../assets/js/date-picker.js?v=1.4"></script>
</body>
</html>
