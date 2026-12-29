<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/student_avatar.php';
require_once __DIR__ . '/../includes/message_reply.php';
require_role(['admin']);

$settings = get_settings();
$appName  = $settings['app_name'] ?? 'آموزشگاه زبان';
$user     = current_user();

$flash = ''; $errors = [];
$tab = $_GET['tab'] ?? 'sent'; // sent | inbox

// پاسخ یک‌باره / پایان گفتگو در صندوق دریافتی
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['msg_action'])) {
    [$flash, $errors] = msg_handle_post($pdo, $user, 'admin', 0);
    $tab = 'inbox';
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $title     = trim($_POST['title'] ?? '');
    $body      = trim($_POST['body'] ?? '');
    $target    = $_POST['target'] ?? 'class'; // class | student | all_students | all_teachers
    $classId   = (int)($_POST['class_id'] ?? 0);
    $studentId = (int)($_POST['student_id'] ?? 0);

    if ($title === '' || $body === '') {
        $errors[] = 'عنوان و متن پیام الزامی است.';
    } elseif ($target === 'student' && $studentId <= 0) {
        $errors[] = 'دانش‌آموز انتخاب‌شده معتبر نیست.';
    } elseif ($target === 'class') {
        $stmt = $pdo->prepare("SELECT id FROM classes WHERE id=?");
        $stmt->execute([$classId]);
        if (!$stmt->fetch()) {
            $errors[] = 'کلاس انتخاب‌شده معتبر نیست.';
        }
    }

    if (!$errors) {
        if ($target === 'student') {
            $pdo->prepare("
                INSERT INTO messages (sender_id, sender_role, recipient_role, student_id, title, body)
                VALUES (?,'admin','parent',?,?,?)
            ")->execute([$user['id'], $studentId, $title, $body]);
            $flash = 'پیام با موفقیت ارسال شد.';

        } elseif ($target === 'all_students') {
            // یک پیام برای هر دانش‌آموز فعال (تا هر والدی پیام مربوط به فرزند خودش را ببیند)
            $ids = $pdo->query("SELECT id FROM students WHERE is_active = 1")->fetchAll(PDO::FETCH_COLUMN);
            $insert = $pdo->prepare("
                INSERT INTO messages (sender_id, sender_role, recipient_role, student_id, title, body)
                VALUES (?,'admin','parent',?,?,?)
            ");
            $pdo->beginTransaction();
            try {
                foreach ($ids as $sid) {
                    $insert->execute([$user['id'], $sid, $title, $body]);
                }
                $pdo->commit();
            } catch (Throwable $e) {
                $pdo->rollBack();
                throw $e;
            }
            $flash = 'پیام برای ' . count($ids) . ' دانش‌آموز ارسال شد.';

        } elseif ($target === 'all_teachers') {
            // یک پیام برای هر معلمِ فعال؛ هرکدام با recipient_teacher_id خودش
            // تا در همان صندوق دریافتی معلم (که از قبل بر اساس recipient_teacher_id فیلتر می‌شود) نمایش داده شود.
            $teacherIds = $pdo->query("
                SELECT t.id FROM teachers t
                JOIN users u ON u.id = t.user_id
                WHERE u.is_active = 1
            ")->fetchAll(PDO::FETCH_COLUMN);
            $insert = $pdo->prepare("
                INSERT INTO messages (sender_id, sender_role, recipient_role, recipient_teacher_id, title, body)
                VALUES (?,'admin','teacher',?,?,?)
            ");
            $pdo->beginTransaction();
            try {
                foreach ($teacherIds as $tid) {
                    $insert->execute([$user['id'], $tid, $title, $body]);
                }
                $pdo->commit();
            } catch (Throwable $e) {
                $pdo->rollBack();
                throw $e;
            }
            $flash = 'پیام برای ' . count($teacherIds) . ' معلم ارسال شد.';

        } else {
            $pdo->prepare("
                INSERT INTO messages (sender_id, sender_role, recipient_role, class_id, title, body)
                VALUES (?,'admin','parent',?,?,?)
            ")->execute([$user['id'], $classId, $title, $body]);
            $flash = 'پیام با موفقیت ارسال شد.';
        }
        $tab = 'sent';
    }
}

$stmt = $pdo->query("
    SELECT c.*, u.full_name AS teacher_name
    FROM classes c
    JOIN teachers t ON t.id = c.teacher_id
    JOIN users u ON u.id = t.user_id
    WHERE c.is_active = 1
    ORDER BY c.name
");
$allClasses = $stmt->fetchAll();

$totalActiveStudents = (int)$pdo->query("SELECT COUNT(*) c FROM students WHERE is_active = 1")->fetch()['c'];
$totalActiveTeachers = (int)$pdo->query("
    SELECT COUNT(*) c FROM teachers t JOIN users u ON u.id = t.user_id WHERE u.is_active = 1
")->fetch()['c'];

// پیام‌های ارسال‌شده توسط مدیر
// چون ارسال «به همه‌ی دانش‌آموزان» یا «به همه‌ی معلمان» برای هر گیرنده یک
// ردیف جداگانه در دیتابیس ذخیره می‌کند، این ردیف‌ها را بر اساس عنوان+متن+زمان
// یکسان، برای نمایش در یک آیتم خلاصه می‌کنیم تا فهرست شلوغ نشود.
$stmt = $pdo->prepare("
    SELECT m.*, c.name AS class_name, s.full_name AS student_name, s.avatar AS student_avatar, ut.full_name AS teacher_name
    FROM messages m
    LEFT JOIN classes c ON c.id = m.class_id
    LEFT JOIN students s ON s.id = m.student_id
    LEFT JOIN teachers t ON t.id = m.recipient_teacher_id
    LEFT JOIN users ut ON ut.id = t.user_id
    WHERE m.sender_id = ? AND m.sender_role = 'admin'
    ORDER BY m.created_at DESC LIMIT 300
");
$stmt->execute([$user['id']]);
$rawSentMessages = $stmt->fetchAll();

$sentMessages = [];
foreach ($rawSentMessages as $m) {
    $groupKey = $m['title'] . '|' . $m['body'] . '|' . $m['created_at'];
    if (!isset($sentMessages[$groupKey])) {
        $sentMessages[$groupKey] = $m;
        $sentMessages[$groupKey]['_recipient_count'] = 1;
        $sentMessages[$groupKey]['_is_broadcast_students'] = ($m['recipient_role'] === 'parent' && $m['class_id'] === null && $m['student_id'] !== null);
        $sentMessages[$groupKey]['_is_broadcast_teachers'] = ($m['recipient_role'] === 'teacher');
    } else {
        $sentMessages[$groupKey]['_recipient_count']++;
    }
}
// فقط واقعاً broadcast (بیش از یک گیرنده) را به‌صورت گروهی نشان بده؛
// پیام تکی به یک دانش‌آموز که تصادفاً هم‌زمان با چیز دیگری نیست هم همینجا با شمارش ۱ درست نمایش داده می‌شود.
$sentMessages = array_slice(array_values($sentMessages), 0, 30);

// پیام‌های دریافتی از والدین خطاب به مدیریت
$stmt = $pdo->prepare("
    SELECT m.*, s.full_name AS student_name, s.avatar AS student_avatar, u.full_name AS sender_name
    FROM messages m
    LEFT JOIN students s ON s.id = m.student_id
    JOIN users u ON u.id = m.sender_id
    WHERE m.recipient_role = 'admin'
    ORDER BY m.created_at DESC LIMIT 30
");
$stmt->execute();
$inboxMessages = $stmt->fetchAll();
$myReplies = msg_load_replies($pdo, array_column($inboxMessages, 'id'), (int)$user['id'], 'admin');

$unreadCount = 0;
foreach ($inboxMessages as $im) if (!$im['is_read']) $unreadCount++;

if ($tab === 'inbox' && $unreadCount > 0) {
    $pdo->prepare("UPDATE messages SET is_read=1, read_at=NOW() WHERE recipient_role='admin' AND is_read=0")->execute();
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
    <link href="../assets/css/admin-desktop-scale.css?v=<?= (int)filemtime(__DIR__ . '/../assets/css/admin-desktop-scale.css') ?>" rel="stylesheet">
    <script src="../assets/js/tailwind.js"></script>
    <script>tailwind.config = { darkMode: 'class' };</script>
</head>
<body class="bg-zinc-100 dark:bg-zinc-950">
    <div class="max-w-md mx-auto min-h-screen bg-white dark:bg-zinc-900 pb-10">

        <header class="bg-zinc-900 dark:bg-zinc-950 px-5 pt-12 pb-5 flex items-center gap-3 sticky top-0 z-10">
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
                <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">گیرنده</label>
                <div class="grid grid-cols-2 gap-2">
                    <label class="flex items-center gap-1.5 text-xs text-zinc-600 dark:text-zinc-300">
                        <input type="radio" name="target" value="class" checked onchange="onTargetChange()"> کل یک کلاس
                    </label>
                    <label class="flex items-center gap-1.5 text-xs text-zinc-600 dark:text-zinc-300">
                        <input type="radio" name="target" value="student" onchange="onTargetChange()"> یک دانش‌آموز خاص
                    </label>
                    <label class="flex items-center gap-1.5 text-xs text-zinc-600 dark:text-zinc-300">
                        <input type="radio" name="target" value="all_students" onchange="onTargetChange()"> همه‌ی دانش‌آموزان
                    </label>
                    <label class="flex items-center gap-1.5 text-xs text-zinc-600 dark:text-zinc-300">
                        <input type="radio" name="target" value="all_teachers" onchange="onTargetChange()"> همه‌ی معلمان
                    </label>
                </div>
            </div>

            <div id="classWrap">
                <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">کلاس</label>
                <select name="class_id" id="classSelect" onchange="loadStudents()"
                    class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                    <?php foreach ($allClasses as $c): ?>
                    <option value="<?= $c['id'] ?>"><?= e($c['name']) ?> — <?= e($c['teacher_name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div id="studentWrap" class="hidden">
                <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">دانش‌آموز</label>
                <select name="student_id" id="studentSelect" class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none"></select>
            </div>

            <div id="broadcastNotice" class="hidden bg-amber-50 dark:bg-amber-900/20 text-amber-600 dark:text-amber-400 text-[11px] rounded-xl px-3 py-2"></div>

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
            <?php if ($sentMessages): ?>
            <div class="relative mb-3">
                <input type="text" id="sentMsgSearchBox" placeholder="جستجو در عنوان یا گیرنده..." autocomplete="off"
                    class="w-full bg-zinc-100 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl pr-10 pl-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                <svg class="w-4 h-4 text-zinc-400 absolute right-3 top-1/2 -translate-y-1/2" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/></svg>
            </div>
            <p id="sentMsgNoResults" class="hidden text-xs text-zinc-400 text-center py-6">موردی با این جستجو یافت نشد.</p>
            <?php endif; ?>
            <div class="space-y-2" id="sentMsgList">
                <?php foreach ($sentMessages as $m):
                    $recipientLabel = '';
                    if ($m['_is_broadcast_teachers'] && $m['_recipient_count'] > 1) {
                        $recipientLabel = 'همه‌ی معلمان';
                    } elseif ($m['_is_broadcast_students'] && $m['_recipient_count'] > 1) {
                        $recipientLabel = 'همه‌ی دانش‌آموزان';
                    } elseif ($m['recipient_role'] === 'teacher') {
                        $recipientLabel = $m['teacher_name'] ?: 'یک معلم';
                    } elseif ($m['student_name']) {
                        $recipientLabel = $m['student_name'];
                    } else {
                        $recipientLabel = $m['class_name'] ?? '';
                    }
                ?>
                <div class="bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-3 sent-msg-card" data-search="<?= e(mb_strtolower($m['title'] . ' ' . $recipientLabel)) ?>">
                    <div class="flex items-center justify-between mb-1">
                        <span class="text-sm text-zinc-800 dark:text-zinc-200"><?= e($m['title']) ?></span>
                        <span class="text-[10px] text-zinc-400"><?= e(gregorianToJalali(date('Y-m-d', strtotime($m['created_at'])))) ?></span>
                    </div>
                    <p class="text-[11px] text-zinc-400">
                        <?php if ($m['_is_broadcast_teachers'] && $m['_recipient_count'] > 1): ?>
                            به: همه‌ی معلمان (<?= $m['_recipient_count'] ?> نفر)
                        <?php elseif ($m['_is_broadcast_students'] && $m['_recipient_count'] > 1): ?>
                            به: همه‌ی دانش‌آموزان (<?= $m['_recipient_count'] ?> نفر)
                        <?php elseif ($m['recipient_role'] === 'teacher'): ?>
                            به معلم: <?= e($m['teacher_name'] ?: 'یک معلم') ?>
                        <?php elseif ($m['student_name']): ?>
                            به: <?= student_identity_html($m['student_avatar'] ?? null, $m['student_name'], 'sm') ?>
                        <?php else: ?>
                            به کل کلاس: <?= e($m['class_name']) ?>
                        <?php endif; ?>
                    </p>
                </div>
                <?php endforeach; ?>
                <?php if (!$sentMessages): ?>
                    <p class="text-xs text-zinc-400 text-center py-6">پیامی ارسال نشده است.</p>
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
            <?php foreach ($allClasses as $c):
                $stmt2 = $pdo->prepare("SELECT s.id, s.full_name FROM class_students cs JOIN students s ON s.id=cs.student_id WHERE cs.class_id=? AND cs.is_active=1");
                $stmt2->execute([$c['id']]);
                $list = $stmt2->fetchAll();
            ?>
            "<?= $c['id'] ?>": <?= json_encode($list, JSON_UNESCAPED_UNICODE) ?>,
            <?php endforeach; ?>
        };
        function onTargetChange() {
            const target = document.querySelector('input[name=target]:checked').value;
            const classWrap = document.getElementById('classWrap');
            const classSelect = document.getElementById('classSelect');
            const studentWrap = document.getElementById('studentWrap');
            const studentSelect = document.getElementById('studentSelect');
            const notice = document.getElementById('broadcastNotice');

            const showClass = (target === 'class' || target === 'student');
            classWrap.classList.toggle('hidden', !showClass);
            classSelect.disabled = !showClass;

            const showStudent = (target === 'student');
            studentWrap.classList.toggle('hidden', !showStudent);
            studentSelect.disabled = !showStudent;
            if (showStudent) loadStudents();

            if (target === 'all_students') {
                notice.textContent = 'این پیام برای <?= $totalActiveStudents ?> دانش‌آموز فعال (والدین آن‌ها) ارسال خواهد شد.';
                notice.classList.remove('hidden');
            } else if (target === 'all_teachers') {
                notice.textContent = 'این پیام برای <?= $totalActiveTeachers ?> معلم فعال ارسال خواهد شد.';
                notice.classList.remove('hidden');
            } else {
                notice.classList.add('hidden');
            }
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

        // فیلتر لحظه‌ای پیام‌های ارسال‌شده بر اساس عنوان یا گیرنده
        var sentMsgSearchBox = document.getElementById('sentMsgSearchBox');
        if (sentMsgSearchBox) {
            sentMsgSearchBox.addEventListener('input', function () {
                var q = this.value.trim().toLowerCase();
                var cards = document.querySelectorAll('#sentMsgList .sent-msg-card');
                var visibleCount = 0;
                cards.forEach(function (card) {
                    var match = card.getAttribute('data-search').indexOf(q) !== -1;
                    card.classList.toggle('hidden', !match);
                    if (match) visibleCount++;
                });
                var noResults = document.getElementById('sentMsgNoResults');
                if (noResults) noResults.classList.toggle('hidden', visibleCount !== 0 || cards.length === 0);
            });
        }
    </script>
    <script src="../assets/js/date-picker.js?v=1.4"></script>
</body>
</html>
