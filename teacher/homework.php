<?php
// teacher/homework.php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/ui.php';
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

$flash = '';
$error = '';

// ثبت/ویرایش تکلیف
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if ($_POST['action'] === 'save_homework') {
        $homeworkId = (int)($_POST['homework_id'] ?? 0);
        $sessionDate = $_POST['session_date'] ?? '';
        $title = trim($_POST['title'] ?? '');
        $description = trim($_POST['description'] ?? '');
        $dueDate = $_POST['due_date'] ?? null;

        if (!$sessionDate || !$title) {
            $error = 'تاریخ جلسه و عنوان تکلیف الزامی است.';
        } else {
            if ($homeworkId) {
                $pdo->prepare("UPDATE homework SET title=?, description=?, due_date=?, session_date=? WHERE id=? AND class_id=?")
                    ->execute([$title, $description, $dueDate, $sessionDate, $homeworkId, $classId]);
                $flash = 'تکلیف ویرایش شد.';
            } else {
                $pdo->prepare("INSERT INTO homework (class_id, session_date, title, description, due_date, created_by) VALUES (?,?,?,?,?,?)")
                    ->execute([$classId, $sessionDate, $title, $description, $dueDate, $user['id']]);
                $newId = (int)$pdo->lastInsertId();
                
                // ایجاد رکورد انجام برای همه دانش‌آموزان
                $stmt = $pdo->prepare("SELECT student_id FROM class_students WHERE class_id=? AND is_active=1");
                $stmt->execute([$classId]);
                foreach ($stmt->fetchAll() as $row) {
                    $pdo->prepare("INSERT IGNORE INTO homework_submissions (homework_id, student_id) VALUES (?,?)")
                        ->execute([$newId, $row['student_id']]);
                }
                $flash = 'تکلیف ثبت شد.';
            }
        }
    } elseif ($_POST['action'] === 'delete_homework') {
        $homeworkId = (int)($_POST['homework_id'] ?? 0);
        $pdo->prepare("DELETE FROM homework WHERE id=? AND class_id=?")->execute([$homeworkId, $classId]);
        $flash = 'تکلیف حذف شد.';
    } elseif ($_POST['action'] === 'check_submissions') {
        $homeworkId = (int)($_POST['homework_id'] ?? 0);
        $statuses = $_POST['status'] ?? [];
        $notes = $_POST['note'] ?? [];
        
        foreach ($statuses as $studentId => $status) {
            $studentId = (int)$studentId;
            if (!in_array($status, ['pending', 'done', 'incomplete', 'late'], true)) continue;   // فقط وضعیت‌های مجاز
            $note = trim($notes[$studentId] ?? '');
            $pdo->prepare("UPDATE homework_submissions SET status=?, note=?, checked_by=?, checked_at=NOW() WHERE homework_id=? AND student_id=?")
                ->execute([$status, $note, $user['id'], $homeworkId, $studentId]);
        }
        $flash = 'وضعیت تکالیف ثبت شد.';
    }
}

// حذف از GET
if (isset($_GET['delete'])) {
    $homeworkId = (int)$_GET['delete'];
    $pdo->prepare("DELETE FROM homework WHERE id=? AND class_id=?")->execute([$homeworkId, $classId]);
    redirect("teacher/homework.php?class_id=$classId&flash=deleted");
}

if (isset($_GET['flash']) && $_GET['flash'] === 'deleted') {
    $flash = 'تکلیف حذف شد.';
}

// ویرایش
$editHomework = null;
if (isset($_GET['edit'])) {
    $editId = (int)$_GET['edit'];
    $stmt = $pdo->prepare("SELECT * FROM homework WHERE id=? AND class_id=?");
    $stmt->execute([$editId, $classId]);
    $editHomework = $stmt->fetch();
}

// مشاهده جزئیات و بررسی انجام
$viewHomework = null;
$submissions = [];
if (isset($_GET['view'])) {
    $viewId = (int)$_GET['view'];
    $stmt = $pdo->prepare("SELECT * FROM homework WHERE id=? AND class_id=?");
    $stmt->execute([$viewId, $classId]);
    $viewHomework = $stmt->fetch();
    
    if ($viewHomework) {
        $stmt = $pdo->prepare("
            SELECT hs.*, s.full_name, s.avatar
            FROM homework_submissions hs
            JOIN students s ON s.id = hs.student_id
            WHERE hs.homework_id=?
            ORDER BY s.full_name
        ");
        $stmt->execute([$viewId]);
        $submissions = $stmt->fetchAll();
    }
}

// لیست تکالیف
$stmt = $pdo->prepare("
    SELECT h.*,
        (SELECT COUNT(*) FROM homework_submissions WHERE homework_id=h.id AND status='done') AS done_count,
        (SELECT COUNT(*) FROM homework_submissions WHERE homework_id=h.id) AS total_count
    FROM homework h
    WHERE h.class_id=?
    ORDER BY h.session_date DESC, h.created_at DESC
");
$stmt->execute([$classId]);
$homeworks = $stmt->fetchAll();
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" class="<?= html_theme_class() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>تکالیف | <?= e($appName) ?></title>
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
                <p class="text-zinc-400 text-[11px]">مدیریت تکالیف</p>
            </div>
        </header>

        <?php if ($flash): ?>
        <div class="mx-5 mt-4 bg-green-50 dark:bg-green-900/20 text-green-600 dark:text-green-400 text-xs rounded-xl px-4 py-3"><?= e($flash) ?></div>
        <?php endif; ?>
        
        <?php if ($error): ?>
        <div class="mx-5 mt-4 bg-red-50 dark:bg-red-900/20 text-red-600 dark:text-red-400 text-xs rounded-xl px-4 py-3"><?= e($error) ?></div>
        <?php endif; ?>

        <?php if ($viewHomework): ?>
        <!-- نمایش جزئیات و بررسی انجام -->
        <div class="px-5 py-5">
            <div class="bg-zinc-50 dark:bg-zinc-800 rounded-2xl p-4 mb-4 border border-zinc-200 dark:border-zinc-700">
                <div class="flex items-start justify-between mb-3">
                    <div class="flex-1">
                        <h3 class="text-sm font-medium text-zinc-900 dark:text-white mb-1"><?= e($viewHomework['title']) ?></h3>
                        <p class="text-xs text-zinc-500 dark:text-zinc-400">جلسه: <?= e(gregorianToJalali((string)$viewHomework['session_date'])) ?></p>
                    <?php if (!empty($viewHomework['created_at'])): ?><p class="text-xs text-zinc-500 dark:text-zinc-400">ثبت تکلیف: <?= e(gregorianToJalali(date('Y-m-d', strtotime($viewHomework['created_at'])))) ?> — <?= e(ui_fa_digits(date('H:i', strtotime($viewHomework['created_at'])))) ?></p><?php endif; ?>
                        <?php if ($viewHomework['due_date']): ?>
                        <p class="text-xs text-zinc-500 dark:text-zinc-400">مهلت: <?= e(gregorianToJalali((string)$viewHomework['due_date'])) ?></p>
                        <?php endif; ?>
                    </div>
                    <a href="homework.php?class_id=<?= $classId ?>" class="text-xs text-blue-500">بازگشت</a>
                </div>
                <?php if ($viewHomework['description']): ?>
                <p class="text-xs text-zinc-600 dark:text-zinc-300 whitespace-pre-wrap"><?= e($viewHomework['description']) ?></p>
                <?php endif; ?>
            </div>

            <form method="POST">
                <input type="hidden" name="action" value="check_submissions">
                <input type="hidden" name="homework_id" value="<?= $viewHomework['id'] ?>">
                
                <div class="space-y-2">
                    <?php foreach ($submissions as $sub): ?>
                    <div class="bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl p-3">
                        <div class="flex items-center gap-2 mb-2">
                            <div class="w-9 h-9 shrink-0 overflow-hidden rounded-full bg-blue-100 dark:bg-zinc-700 flex items-center justify-center text-xs font-medium text-blue-700 dark:text-zinc-200">
                                <?php if (!empty($sub['avatar'])): ?>
                                <img src="../assets/avatars/students/<?= e($sub['avatar']) ?>" alt="" class="w-full h-full object-cover">
                                <?php else: ?>
                                <?= e(mb_substr($sub['full_name'], 0, 1)) ?>
                                <?php endif; ?>
                            </div>
                            <p class="text-sm text-zinc-900 dark:text-white"><?= e($sub['full_name']) ?></p>
                        </div>
                        <div class="flex gap-2 mb-2">
                            <?php
                            $opts = [
                                'pending' => ['در انتظار', 'zinc'],
                                'done' => ['انجام شده', 'green'],
                                'incomplete' => ['ناقص', 'amber'],
                                'late' => ['تأخیر', 'red']
                            ];
                            foreach ($opts as $val => [$label, $color]):
                            ?>
                            <label class="cursor-pointer flex-1 text-center text-xs py-2 rounded-lg border border-zinc-300 dark:border-zinc-600 text-zinc-600 dark:text-zinc-400
                                has-[:checked]:bg-<?= $color ?>-500 has-[:checked]:text-white has-[:checked]:border-<?= $color ?>-500 transition-colors">
                                <input type="radio" name="status[<?= $sub['student_id'] ?>]" value="<?= $val ?>" class="hidden"
                                    <?= $sub['status']===$val ? 'checked' : '' ?>>
                                <?= e($label) ?>
                            </label>
                            <?php endforeach; ?>
                        </div>
                        <textarea name="note[<?= $sub['student_id'] ?>]" placeholder="یادداشت (اختیاری)"
                            class="w-full bg-white dark:bg-zinc-700 border border-zinc-300 dark:border-zinc-600 rounded-lg px-3 py-2 text-xs text-zinc-900 dark:text-white outline-none"
                            rows="2"><?= e($sub['note'] ?? '') ?></textarea>
                    </div>
                    <?php endforeach; ?>
                </div>

                <button type="submit" class="w-full bg-zinc-900 dark:bg-white text-white dark:text-zinc-900 rounded-xl py-3 text-sm font-medium mt-4">ذخیره وضعیت‌ها</button>
            </form>
        </div>
        <?php else: ?>
        <!-- فرم ثبت/ویرایش -->
        <div class="px-5 py-5">
            <form method="POST" class="bg-zinc-50 dark:bg-zinc-800 rounded-2xl p-4 border border-zinc-200 dark:border-zinc-700">
                <input type="hidden" name="action" value="save_homework">
                <?php if ($editHomework): ?>
                <input type="hidden" name="homework_id" value="<?= $editHomework['id'] ?>">
                <?php endif; ?>

                <div class="space-y-3">
                    <div>
                        <label class="text-xs text-zinc-600 dark:text-zinc-400 block mb-1">تاریخ جلسه *</label>
                        <input type="date" name="session_date" required
                            value="<?= e($editHomework['session_date'] ?? date('Y-m-d')) ?>"
                            class="w-full bg-white dark:bg-zinc-700 border border-zinc-300 dark:border-zinc-600 rounded-xl px-3 py-2 text-sm text-zinc-900 dark:text-white outline-none">
                    </div>

                    <div>
                        <label class="text-xs text-zinc-600 dark:text-zinc-400 block mb-1">عنوان تکلیف *</label>
                        <input type="text" name="title" required
                            value="<?= e($editHomework['title'] ?? '') ?>" placeholder="مثلاً: تمرین صفحه ۲۰ تا ۲۵"
                            class="w-full bg-white dark:bg-zinc-700 border border-zinc-300 dark:border-zinc-600 rounded-xl px-3 py-2 text-sm text-zinc-900 dark:text-white outline-none">
                    </div>

                    <div>
                        <label class="text-xs text-zinc-600 dark:text-zinc-400 block mb-1">توضیحات</label>
                        <textarea name="description" rows="3" placeholder="جزئیات تکلیف..."
                            class="w-full bg-white dark:bg-zinc-700 border border-zinc-300 dark:border-zinc-600 rounded-xl px-3 py-2 text-sm text-zinc-900 dark:text-white outline-none"><?= e($editHomework['description'] ?? '') ?></textarea>
                    </div>

                    <div>
                        <label class="text-xs text-zinc-600 dark:text-zinc-400 block mb-1">مهلت انجام (اختیاری)</label>
                        <input type="date" name="due_date"
                            value="<?= e($editHomework['due_date'] ?? '') ?>"
                            class="w-full bg-white dark:bg-zinc-700 border border-zinc-300 dark:border-zinc-600 rounded-xl px-3 py-2 text-sm text-zinc-900 dark:text-white outline-none">
                    </div>
                </div>

                <div class="flex gap-2 mt-4">
                    <button type="submit" class="flex-1 bg-zinc-900 dark:bg-white text-white dark:text-zinc-900 rounded-xl py-2.5 text-sm font-medium">
                        <?= $editHomework ? 'ویرایش' : 'ثبت' ?> تکلیف
                    </button>
                    <?php if ($editHomework): ?>
                    <a href="homework.php?class_id=<?= $classId ?>" class="px-4 bg-zinc-200 dark:bg-zinc-700 text-zinc-700 dark:text-zinc-300 rounded-xl py-2.5 text-sm font-medium flex items-center justify-center">انصراف</a>
                    <?php endif; ?>
                </div>
            </form>
        </div>

        <!-- لیست تکالیف -->
        <div class="px-5 pb-6">
            <h2 class="text-xs font-medium text-zinc-500 dark:text-zinc-400 mb-3">تکالیف ثبت شده</h2>
            <div class="space-y-2">
                <?php foreach ($homeworks as $hw): ?>
                <div class="bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl p-4">
                    <div class="flex items-start justify-between mb-2">
                        <div class="flex-1">
                            <h3 class="text-sm font-medium text-zinc-900 dark:text-white mb-1"><?= e($hw['title']) ?></h3>
                            <p class="text-[11px] text-zinc-500 dark:text-zinc-400">
                                جلسه: <?= e(gregorianToJalali((string)$hw['session_date'])) ?><?php if (!empty($hw['created_at'])): ?> · ثبت: <?= e(gregorianToJalali(date('Y-m-d', strtotime($hw['created_at'])))) ?><?php endif; ?>
                                <?php if ($hw['due_date']): ?>
                                · مهلت: <?= e(gregorianToJalali((string)$hw['due_date'])) ?>
                                <?php endif; ?>
                            </p>
                        </div>
                        <div class="flex gap-1">
                            <a href="homework.php?class_id=<?= $classId ?>&edit=<?= $hw['id'] ?>" 
                                class="w-7 h-7 flex items-center justify-center rounded-lg bg-blue-50 dark:bg-blue-900/20 text-blue-600 dark:text-blue-400">
                                <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"/></svg>
                            </a>
                            <a href="homework.php?class_id=<?= $classId ?>&delete=<?= $hw['id'] ?>" 
                                onclick="return confirm('حذف شود?')"
                                class="w-7 h-7 flex items-center justify-center rounded-lg bg-red-50 dark:bg-red-900/20 text-red-600 dark:text-red-400">
                                <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/></svg>
                            </a>
                        </div>
                    </div>
                    <?php if ($hw['description']): ?>
                    <p class="text-xs text-zinc-600 dark:text-zinc-400 mb-2 line-clamp-2"><?= e($hw['description']) ?></p>
                    <?php endif; ?>
                    <div class="flex items-center justify-between pt-2 border-t border-zinc-200 dark:border-zinc-700">
                        <span class="text-xs text-zinc-500 dark:text-zinc-400">
                            <?= (int)$hw['done_count'] ?> از <?= (int)$hw['total_count'] ?> انجام داده
                        </span>
                        <a href="homework.php?class_id=<?= $classId ?>&view=<?= $hw['id'] ?>" 
                            class="text-xs text-blue-500 font-medium">بررسی ←</a>
                    </div>
                </div>
                <?php endforeach; ?>
                <?php if (!$homeworks): ?>
                <p class="text-sm text-zinc-400 text-center py-10">هنوز تکلیفی ثبت نشده است.</p>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>
    </div>
    <?= theme_toggle_script() ?>
</body>
<script src="../assets/js/date-picker.js?v=1.4"></script>
</html>
