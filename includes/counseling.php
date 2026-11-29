<?php
// =====================================================================
// includes/counseling.php — «مشاوره اختصاصی» برای مدیر / معلم / منشی
//
// برای یک کلاس کامل یا یک دانش‌آموز مشخص (با جستجو) یک یادداشت ثبت می‌شود:
//   باکس بالا  = مشکل مشاهده‌شده
//   باکس پایین = پیشنهاد / راه‌حل
// هر نفر یادداشت‌های خودش را می‌بیند؛ مدیر همه‌ی یادداشت‌ها را می‌بیند.
//
// گردش کار تأیید:
//   • یادداشتِ معلم/منشی «در انتظار تأیید» ثبت می‌شود و برای مدیر می‌آید.
//   • مدیر می‌تواند آن را ویرایش و سپس تأیید کند؛ فقط بعد از تأیید در صفحه‌ی اولیا
//     (پنل اولیا ← مشاوره) دیده می‌شود. تاریخ شمسی ثبت، خودکار نمایش داده می‌شود.
//   • یادداشتِ خودِ مدیر مستقیم «تأییدشده» ثبت می‌شود.
//   • ویرایشِ یادداشتِ تأییدشده توسط معلم/منشی، آن را دوباره «در انتظار تأیید» می‌کند.
// =====================================================================
require_once __DIR__ . '/ui.php';

/**
 * اعلان به اولیا: وقتی یادداشت مشاوره «تأیید» شد، یک پیام در صندوق پیام‌های اولیا می‌نشیند
 * (همان سیستم پیام‌های برنامه؛ نشانِ «پیام جدید» روی داشبورد اولیا ظاهر می‌شود).
 * برای هر یادداشت فقط یک‌بار ارسال می‌شود (ستون notified_at).
 */
function counseling_notify_parents(PDO $pdo, int $noteId, int $senderUserId): void
{
    try {
        $st = $pdo->prepare("SELECT n.*, s.full_name AS student_name, c.name AS class_name
                             FROM counseling_notes n
                             LEFT JOIN students s ON s.id = n.student_id
                             LEFT JOIN classes c ON c.id = n.class_id
                             WHERE n.id = ? AND n.status = 'approved' AND n.notified_at IS NULL");
        $st->execute([$noteId]);
        $n = $st->fetch();
        if (!$n) return;
        $title = 'مشاوره‌ی جدید برای فرزند شما';
        $body  = $n['student_id']
            ? 'یک مشاوره‌ی جدید برای «' . $n['student_name'] . '» ثبت شد.'
            : 'یک مشاوره‌ی جدید برای کلاس «' . ui_class_number((string)$n['class_name']) . '» ثبت شد.';
        $body .= "\nبرای مشاهده، از صفحه‌ی اصلی وارد بخش «مشاوره» شوید.";
        if ($n['student_id']) {
            $pdo->prepare("INSERT INTO messages (sender_id, sender_role, recipient_role, student_id, title, body) VALUES (?,'admin','parent',?,?,?)")
                ->execute([$senderUserId, $n['student_id'], $title, $body]);
        } elseif ($n['class_id']) {
            $pdo->prepare("INSERT INTO messages (sender_id, sender_role, recipient_role, class_id, title, body) VALUES (?,'admin','parent',?,?,?)")
                ->execute([$senderUserId, $n['class_id'], $title, $body]);
        }
        $pdo->prepare("UPDATE counseling_notes SET notified_at = NOW() WHERE id = ?")->execute([$noteId]);
    } catch (Throwable $e) { /* ستون notified_at هنوز ساخته نشده (migration 9) — ثبت مشاوره را خراب نکند */ }
}

function counseling_page(string $role): void
{
    global $pdo;
    $user      = current_user();
    $teacherId = $role === 'teacher' ? ui_teacher_id($pdo, (int)$user['id']) : 0;

    // کلاس‌ها و دانش‌آموزان مجاز
    if ($role === 'teacher') {
        $st = $pdo->prepare("SELECT id, name FROM classes WHERE teacher_id=? AND is_active=1 ORDER BY name");
        $st->execute([$teacherId]);
        $classes = $st->fetchAll();
    } else {
        $classes = $pdo->query("SELECT id, name FROM classes WHERE is_active=1 ORDER BY name")->fetchAll();
    }
    $classIds = array_map(fn($c) => (int)$c['id'], $classes);
    $students = [];
    if ($classIds) {
        $in = implode(',', $classIds);
        $students = $pdo->query("
            SELECT s.id, s.full_name, GROUP_CONCAT(DISTINCT c.name SEPARATOR '، ') AS class_names
            FROM class_students cs
            JOIN students s ON s.id = cs.student_id
            JOIN classes c ON c.id = cs.class_id
            WHERE cs.class_id IN ($in) AND cs.is_active = 1
            GROUP BY s.id, s.full_name
            ORDER BY s.full_name
        ")->fetchAll();
    }
    $studentIds = array_map(fn($s) => (int)$s['id'], $students);

    $flash = ''; $errors = [];

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $action = $_POST['action'] ?? '';
        if ($action === 'save') {
            $id         = (int)($_POST['id'] ?? 0);
            $targetType = $_POST['target_type'] ?? 'class';
            $classId    = (int)($_POST['class_id'] ?? 0);
            $studentId  = (int)($_POST['student_id'] ?? 0);
            $problem    = trim($_POST['problem'] ?? '');
            $suggestion = trim($_POST['suggestion'] ?? '');

            if ($problem === '') $errors[] = 'مشکل مشاهده‌شده را بنویسید.';
            if (mb_strlen($problem) > 5000 || mb_strlen($suggestion) > 5000) $errors[] = 'متن‌ها حداکثر ۵۰۰۰ حرف می‌توانند باشند.';
            if ($targetType === 'student') {
                if (!in_array($studentId, $studentIds, true)) $errors[] = 'دانش‌آموز انتخاب‌شده معتبر نیست.';
                $classId = 0;
            } else {
                if (!in_array($classId, $classIds, true)) $errors[] = 'کلاس انتخاب‌شده معتبر نیست.';
                $studentId = 0;
            }

            if (!$errors) {
                if ($id) {
                    // فقط نویسنده (یا مدیر) می‌تواند ویرایش کند
                    $st = $pdo->prepare("SELECT author_user_id FROM counseling_notes WHERE id=?");
                    $st->execute([$id]);
                    $owner = $st->fetchColumn();
                    if ($owner !== false && ($role === 'admin' || (int)$owner === (int)$user['id'])) {
                        $pdo->prepare("UPDATE counseling_notes SET class_id=?, student_id=?, problem=?, suggestion=? WHERE id=?")
                            ->execute([$classId ?: null, $studentId ?: null, $problem, $suggestion ?: null, $id]);
                        if ($role !== 'admin') {
                            // ویرایش توسط نویسنده ← دوباره باید مدیر تأیید کند
                            $pdo->prepare("UPDATE counseling_notes SET status='pending', approved_by=NULL, approved_at=NULL WHERE id=?")->execute([$id]);
                            $flash = 'یادداشت ویرایش شد و برای تأیید دوباره به مدیر ارسال شد.';
                        } elseif (!empty($_POST['approve'])) {
                            $pdo->prepare("UPDATE counseling_notes SET status='approved', approved_by=?, approved_at=NOW() WHERE id=?")->execute([$user['id'], $id]);
                            counseling_notify_parents($pdo, $id, (int)$user['id']);
                            $flash = 'یادداشت ویرایش و تأیید شد؛ اولیا می‌توانند آن را ببینند و برایشان اعلان ارسال شد.';
                        } else {
                            $flash = 'یادداشت ویرایش شد.';
                        }
                    } else {
                        $errors[] = 'اجازه‌ی ویرایش این یادداشت را ندارید.';
                    }
                } else {
                    $isAdmin = $role === 'admin';
                    $pdo->prepare("INSERT INTO counseling_notes (author_user_id, author_role, class_id, student_id, problem, suggestion, status, approved_by, approved_at)
                                   VALUES (?,?,?,?,?,?,?,?,?)")
                        ->execute([$user['id'], $role, $classId ?: null, $studentId ?: null, $problem, $suggestion ?: null,
                                   $isAdmin ? 'approved' : 'pending', $isAdmin ? $user['id'] : null, $isAdmin ? date('Y-m-d H:i:s') : null]);
                    if ($isAdmin) counseling_notify_parents($pdo, (int)$pdo->lastInsertId(), (int)$user['id']);
                    $flash = $isAdmin ? 'یادداشت مشاوره ثبت شد و برای اولیا اعلان ارسال شد.' : 'یادداشت ثبت شد و برای تأیید به مدیر ارسال شد. بعد از تأیید مدیر، اولیا آن را می‌بینند.';
                }
            }
        } elseif (in_array($action, ['approve', 'unapprove'], true) && $role === 'admin') {
            $id = (int)($_POST['id'] ?? 0);
            if ($action === 'approve') {
                $pdo->prepare("UPDATE counseling_notes SET status='approved', approved_by=?, approved_at=NOW() WHERE id=?")->execute([$user['id'], $id]);
                counseling_notify_parents($pdo, $id, (int)$user['id']);
                $flash = 'یادداشت تأیید شد، برای اولیا نمایش داده می‌شود و اعلان ارسال شد.';
            } else {
                $pdo->prepare("UPDATE counseling_notes SET status='pending', approved_by=NULL, approved_at=NULL WHERE id=?")->execute([$id]);
                $flash = 'تأیید یادداشت لغو شد؛ دیگر برای اولیا نمایش داده نمی‌شود.';
            }
        } elseif ($action === 'delete') {
            $id = (int)($_POST['id'] ?? 0);
            $st = $pdo->prepare("SELECT author_user_id FROM counseling_notes WHERE id=?");
            $st->execute([$id]);
            $owner = $st->fetchColumn();
            if ($owner !== false && ($role === 'admin' || (int)$owner === (int)$user['id'])) {
                $pdo->prepare("DELETE FROM counseling_notes WHERE id=?")->execute([$id]);
                $flash = 'یادداشت حذف شد.';
            }
        }
    }

    // یادداشت‌ها
    $sql = "SELECT n.*, c.name AS class_name, s.full_name AS student_name, u.full_name AS author_name
            FROM counseling_notes n
            LEFT JOIN classes c ON c.id = n.class_id
            LEFT JOIN students s ON s.id = n.student_id
            LEFT JOIN users u ON u.id = n.author_user_id";
    if ($role === 'admin') {
        $notes = $pdo->query($sql . " ORDER BY (n.status = 'pending') DESC, n.id DESC LIMIT 150")->fetchAll();
    } else {
        $st = $pdo->prepare($sql . " WHERE n.author_user_id = ? ORDER BY n.id DESC LIMIT 100");
        $st->execute([$user['id']]);
        $notes = $st->fetchAll();
    }

    // حالت ویرایش
    $edit = null;
    if (isset($_GET['edit'])) {
        foreach ($notes as $n) {
            if ((int)$n['id'] === (int)$_GET['edit'] && ($role === 'admin' || (int)$n['author_user_id'] === (int)$user['id'])) { $edit = $n; break; }
        }
    }
    $roleLabels = ['admin' => 'مدیر', 'teacher' => 'معلم', 'secretary' => 'منشی'];
    $studentsJson = json_encode(array_map(fn($s) => ['id' => (int)$s['id'], 'name' => $s['full_name'], 'cls' => $s['class_names']], $students),
        JSON_UNESCAPED_UNICODE | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP);
    $editType = $edit && $edit['student_id'] ? 'student' : 'class';

    ui_page_start('مشاوره اختصاصی', 'dashboard.php', '../', $role === 'admin');
    ui_flash($flash, $errors);
    ?>
    <form method="POST" class="px-5 py-5 space-y-4" id="counselForm">
        <input type="hidden" name="action" value="save">
        <input type="hidden" name="id" value="<?= $edit ? (int)$edit['id'] : 0 ?>">
        <input type="hidden" name="student_id" id="studentIdInput" value="<?= $edit ? (int)($edit['student_id'] ?? 0) : 0 ?>">

        <div class="flex gap-2">
            <label class="flex-1 text-center text-xs py-2.5 rounded-xl border border-zinc-300 dark:border-zinc-600 text-zinc-600 dark:text-zinc-300 cursor-pointer has-[:checked]:bg-zinc-900 has-[:checked]:text-white dark:has-[:checked]:bg-white dark:has-[:checked]:text-zinc-900">
                <input type="radio" name="target_type" value="class" class="hidden" <?= $editType === 'class' ? 'checked' : '' ?> onchange="toggleTarget()"> کل یک کلاس
            </label>
            <label class="flex-1 text-center text-xs py-2.5 rounded-xl border border-zinc-300 dark:border-zinc-600 text-zinc-600 dark:text-zinc-300 cursor-pointer has-[:checked]:bg-zinc-900 has-[:checked]:text-white dark:has-[:checked]:bg-white dark:has-[:checked]:text-zinc-900">
                <input type="radio" name="target_type" value="student" class="hidden" <?= $editType === 'student' ? 'checked' : '' ?> onchange="toggleTarget()"> یک دانش‌آموز
            </label>
        </div>

        <div id="classBox">
            <select name="class_id" class="<?= UI_INPUT ?>">
                <option value="">انتخاب کلاس...</option>
                <?php foreach ($classes as $c): ?>
                <option value="<?= (int)$c['id'] ?>" <?= $edit && (int)$edit['class_id'] === (int)$c['id'] ? 'selected' : '' ?>><?= e($c['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>

        <div id="studentBox" class="hidden relative">
            <input type="text" id="studentSearch" autocomplete="off" dir="auto" placeholder="جستجوی نام دانش‌آموز..."
                   value="<?= $edit && $edit['student_name'] ? e($edit['student_name']) : '' ?>" class="<?= UI_INPUT ?>">
            <div id="studentResults" class="hidden absolute z-20 right-0 left-0 mt-1 max-h-56 overflow-y-auto bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl shadow-lg"></div>
            <p id="studentPicked" class="text-[11px] text-green-600 dark:text-green-400 mt-1 <?= $edit && $edit['student_name'] ? '' : 'hidden' ?>">
                دانش‌آموز انتخاب‌شده: <b id="studentPickedName"><?= $edit ? e($edit['student_name'] ?? '') : '' ?></b>
            </p>
        </div>

        <div>
            <label class="block text-xs font-medium text-red-600 dark:text-red-400 mb-1.5">مشکل مشاهده‌شده</label>
            <textarea name="problem" rows="5" required dir="auto" maxlength="5000" placeholder="مشکلی که مشاهده کرده‌اید را شرح دهید..." class="<?= UI_INPUT ?>"><?= $edit ? e($edit['problem']) : '' ?></textarea>
        </div>
        <div>
            <label class="block text-xs font-medium text-green-600 dark:text-green-400 mb-1.5">ارائه‌ی پیشنهاد / راه‌حل</label>
            <textarea name="suggestion" rows="5" dir="auto" maxlength="5000" placeholder="راه‌حل پیشنهادی برای این مشکل..." class="<?= UI_INPUT ?>"><?= $edit ? e($edit['suggestion'] ?? '') : '' ?></textarea>
        </div>
        <?php if ($role !== 'admin'): ?>
        <p class="text-[10px] text-amber-600 dark:text-amber-400 leading-5">این یادداشت ابتدا برای مدیر ارسال می‌شود؛ بعد از ویرایش/تأیید مدیر، برای اولیا نمایش داده خواهد شد.</p>
        <?php endif; ?>
        <button type="submit" class="<?= UI_BTN ?>"><?= $edit ? 'ذخیره‌ی ویرایش' : ($role === 'admin' ? 'ثبت یادداشت مشاوره' : 'ارسال برای تأیید مدیر') ?></button>
        <?php if ($edit && $role === 'admin' && $edit['status'] === 'pending'): ?>
        <button type="submit" name="approve" value="1" class="w-full bg-green-600 text-white rounded-xl py-3 text-sm font-medium">ذخیره و تأیید برای نمایش به اولیا</button>
        <?php endif; ?>
        <?php if ($edit): ?><a href="counseling.php" class="block text-center text-xs text-zinc-500">انصراف از ویرایش</a><?php endif; ?>
    </form>

    <div class="px-5 space-y-3">
        <h2 class="text-xs font-medium text-zinc-500 dark:text-zinc-400"><?= $role === 'admin' ? 'همه‌ی یادداشت‌های مشاوره' : 'یادداشت‌های من' ?></h2>
        <?php foreach ($notes as $n): ?>
        <div class="bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-2xl p-4">
            <div class="flex items-start justify-between gap-2 mb-2">
                <div>
                    <p class="text-sm font-medium text-zinc-900 dark:text-white">
                        <?= $n['student_name'] ? 'دانش‌آموز: ' . e($n['student_name']) : 'کلاس: ' . e($n['class_name'] ?? '—') ?>
                    </p>
                    <p class="text-[10px] text-zinc-400">
                        ثبت: <?= e(gregorianToJalali(date('Y-m-d', strtotime($n['created_at'])))) ?>
                        · <?= e($roleLabels[$n['author_role']] ?? '') ?> <?= e($n['author_name'] ?? '') ?>
                    </p>
                    <?php if ($n['status'] === 'approved'): ?>
                    <span class="inline-block mt-1 text-[10px] bg-green-50 dark:bg-green-900/20 text-green-600 dark:text-green-400 px-2 py-0.5 rounded-full">تأییدشده — برای اولیا قابل مشاهده</span>
                    <?php else: ?>
                    <span class="inline-block mt-1 text-[10px] bg-amber-50 dark:bg-amber-900/20 text-amber-600 dark:text-amber-400 px-2 py-0.5 rounded-full">در انتظار تأیید مدیر</span>
                    <?php endif; ?>
                </div>
                <?php if ($role === 'admin' || (int)$n['author_user_id'] === (int)$user['id']): ?>
                <div class="flex items-center gap-3 shrink-0">
                    <a href="?edit=<?= (int)$n['id'] ?>" class="text-[11px] text-blue-500">ویرایش</a>
                    <form method="POST" onsubmit="return confirm('این یادداشت حذف شود؟')">
                        <input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int)$n['id'] ?>">
                        <button type="submit" class="text-[11px] text-red-500">حذف</button>
                    </form>
                </div>
                <?php endif; ?>
            </div>
            <p class="text-[10px] font-medium text-red-500 mb-0.5">مشکل</p>
            <p class="text-xs text-zinc-700 dark:text-zinc-300 leading-6 mb-2"><?= nl2br(e($n['problem'])) ?></p>
            <?php if (!empty($n['suggestion'])): ?>
            <p class="text-[10px] font-medium text-green-600 mb-0.5">پیشنهاد / راه‌حل</p>
            <p class="text-xs text-zinc-700 dark:text-zinc-300 leading-6"><?= nl2br(e($n['suggestion'])) ?></p>
            <?php endif; ?>
            <?php if ($role === 'admin'): ?>
            <form method="POST" class="mt-3">
                <input type="hidden" name="id" value="<?= (int)$n['id'] ?>">
                <?php if ($n['status'] === 'pending'): ?>
                <button type="submit" name="action" value="approve" class="bg-green-600 text-white rounded-lg px-4 py-2 text-xs font-medium">تأیید و نمایش به اولیا</button>
                <?php else: ?>
                <button type="submit" name="action" value="unapprove" class="border border-zinc-300 dark:border-zinc-600 text-zinc-600 dark:text-zinc-300 rounded-lg px-4 py-2 text-xs">لغو تأیید</button>
                <?php endif; ?>
            </form>
            <?php endif; ?>
        </div>
        <?php endforeach; ?>
        <?php if (!$notes): ?><p class="text-xs text-zinc-400 text-center py-6">هنوز یادداشتی ثبت نشده است.</p><?php endif; ?>
    </div>

    <script>
    const STUDENTS = <?= $studentsJson ?: '[]' ?>;
    const $ = id => document.getElementById(id);
    function toggleTarget() {
        const isStudent = document.querySelector('input[name=target_type]:checked').value === 'student';
        $('studentBox').classList.toggle('hidden', !isStudent);
        $('classBox').classList.toggle('hidden', isStudent);
    }
    const norm = s => (s || '').toLowerCase().replace(/ي/g, 'ی').replace(/ك/g, 'ک');
    $('studentSearch').addEventListener('input', function () {
        $('studentIdInput').value = 0;
        $('studentPicked').classList.add('hidden');
        const q = norm(this.value.trim());
        const box = $('studentResults');
        box.innerHTML = '';
        if (!q) { box.classList.add('hidden'); return; }
        const hits = STUDENTS.filter(s => norm(s.name).includes(q)).slice(0, 30);
        hits.forEach(s => {
            const b = document.createElement('button');
            b.type = 'button';
            b.className = 'w-full text-right px-4 py-2.5 text-xs border-b border-zinc-100 dark:border-zinc-700 text-zinc-800 dark:text-zinc-100';
            b.textContent = s.name + (s.cls ? '  (' + s.cls + ')' : '');
            b.onclick = () => {
                $('studentIdInput').value = s.id;
                $('studentSearch').value = s.name;
                $('studentPickedName').textContent = s.name;
                $('studentPicked').classList.remove('hidden');
                box.classList.add('hidden');
            };
            box.appendChild(b);
        });
        if (!hits.length) box.innerHTML = '<p class="px-4 py-3 text-xs text-zinc-400">دانش‌آموزی پیدا نشد.</p>';
        box.classList.remove('hidden');
    });
    $('counselForm').addEventListener('submit', e => {
        const isStudent = document.querySelector('input[name=target_type]:checked').value === 'student';
        if (isStudent && !Number($('studentIdInput').value)) { e.preventDefault(); alert('دانش‌آموز را از لیست جستجو انتخاب کنید.'); }
    });
    toggleTarget();
    </script>
    <?php
    ui_page_end();
}
