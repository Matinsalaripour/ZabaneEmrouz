<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/student_avatar.php';
require_once __DIR__ . '/../includes/ClassSchedule.php';
require_role(['admin', 'secretary']);

// آیا ستون‌های برنامه‌ی چرخشی روی دیتابیس هست؟ (پس از اجرای migration شماره‌ی ۷)
// تا آن زمان، صفحه دقیقاً مثل قبل (فقط برنامه‌ی ثابت) کار می‌کند.
$rotationReady = ClassSchedule::isReady($pdo);

// منشی فقط اجازه مدیریت اعضای کلاس (افزودن/حذف دانش‌آموز) را دارد؛
// نمی‌تواند کلاس جدید بسازد، ویرایش کند یا حذف کند.
$canManageClasses = !is_secretary();

$settings = get_settings();
$appName  = $settings['app_name'] ?? 'آموزشگاه زبان';

$weekdays = [0=>'یکشنبه',1=>'دوشنبه',2=>'سه‌شنبه',3=>'چهارشنبه',4=>'پنجشنبه',5=>'جمعه',6=>'شنبه'];

// ترم فعال (برای پیش‌فرض فرم)
$activeTerm = $pdo->query("SELECT t.* FROM terms t WHERE t.is_active=1 LIMIT 1")->fetch();

$errors = [];
$flash  = '';

// =====================================================
// ایجاد / ویرایش کلاس
// =====================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_class') {
    if (!$canManageClasses) {
        redirect('admin/classes.php');
    }
    $id          = (int)($_POST['id'] ?? 0);
    $name        = trim($_POST['name'] ?? '');
    $level       = trim($_POST['level'] ?? '');
    $teacherId   = (int)($_POST['teacher_id'] ?? 0) ?: null;
    $capacity    = (int)($_POST['capacity'] ?? 15);
    $termId      = (int)($_POST['term_id'] ?? 0);
    $bookId      = (int)($_POST['book_id'] ?? 0) ?: null;

    // days[] حالا آرایه‌ای از weekday هست و start_time[]/end_time[] هم‌ایندکس با آن
    $days       = $_POST['days'] ?? [];       // ['1','3']
    $dayStarts  = $_POST['day_start'] ?? [];  // ['1'=>'09:00', '3'=>'10:00']
    $dayEnds    = $_POST['day_end'] ?? [];

    // ---------- برنامه‌ی چرخشی ----------
    // scheduleType: fixed (ثابت، رفتار قبلی) | rotating (هفته‌ی صبح / هفته‌ی بعدازظهر)
    // در حالت چرخشی هر روزِ انتخاب‌شده دو بازه دارد: day_start_a/day_end_a (هفته‌ی A)
    // و day_start_b/day_end_b (هفته‌ی B).
    $scheduleType = ($rotationReady && ($_POST['schedule_type'] ?? 'fixed') === 'rotating') ? 'rotating' : 'fixed';
    $dayStartsA = $_POST['day_start_a'] ?? [];
    $dayEndsA   = $_POST['day_end_a'] ?? [];
    $dayStartsB = $_POST['day_start_b'] ?? [];
    $dayEndsB   = $_POST['day_end_b'] ?? [];
    $anchorDate = null;
    $anchorWeek = null;
    if ($scheduleType === 'rotating') {
        // «هفته‌ی جاری کدام است؟» مدیر می‌گوید این هفته صبح است یا بعدازظهر؛
        // امروز به‌عنوان تاریخ مرجع ذخیره می‌شود و سیستم بقیه‌ی هفته‌ها را خودش حساب می‌کند.
        $currentWeekChoice = ($_POST['current_week'] ?? 'A') === 'B' ? 'B' : 'A';
        $anchorWeek = $currentWeekChoice;
        $anchorDate = date('Y-m-d');

        // هنگام «ویرایش» اگر مدیر گزینه‌ی «هفته‌ی جاری» را دست نزده باشد و کلاس قبلاً
        // تاریخ مرجع داشته باشد، همان مرجع قبلی حفظ می‌شود (تا چرخش بی‌دلیل جابه‌جا نشود).
        if (($_POST['keep_anchor'] ?? '') === '1' && !empty($_POST['old_anchor_date']) && in_array($_POST['old_anchor_week'] ?? '', ['A','B'], true)
            && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_POST['old_anchor_date'])) {
            $anchorDate = $_POST['old_anchor_date'];
            $anchorWeek = $_POST['old_anchor_week'];
        }
    }

    if ($name === '' || $level === '' || $termId <= 0) {
        $errors[] = 'پر کردن نام، سطح و ترم الزامی است.';
    }

    if (!$errors && $days) {
        foreach ($days as $d) {
            if ($scheduleType === 'rotating') {
                $sa = $dayStartsA[$d] ?? ''; $ea = $dayEndsA[$d] ?? '';
                $sb = $dayStartsB[$d] ?? ''; $eb = $dayEndsB[$d] ?? '';
                if ($sa === '' || $ea === '' || $sb === '' || $eb === '') {
                    $errors[] = 'در برنامه‌ی چرخشی، برای هر روز انتخاب‌شده باید ساعت شروع و پایان «هفته‌ی صبح» و «هفته‌ی بعدازظهر» هر دو مشخص شود.';
                    break;
                }
                if ($ea <= $sa || $eb <= $sb) {
                    $errors[] = 'ساعت پایان هر بازه باید بعد از ساعت شروع آن باشد.';
                    break;
                }
            } else {
                $st = $dayStarts[$d] ?? '';
                $en = $dayEnds[$d] ?? '';
                if ($st === '' || $en === '') {
                    $errors[] = 'برای هر روز انتخاب‌شده باید ساعت شروع و پایان مشخص شود.';
                    break;
                }
            }
        }
    }

    if (!$errors) {
        if ($id > 0) {
            // اگر مدیر کتاب یا ترم این کلاس را عوض کند، یعنی به هشدارِ «منتظر
            // تعیین کتاب/ترم جدید» (بخش ۱ داشبورد) رسیدگی کرده — پرچم پاک می‌شود
            $prevStmt = $pdo->prepare("SELECT term_id, book_id FROM classes WHERE id=?");
            $prevStmt->execute([$id]);
            $prevRow = $prevStmt->fetch();
            $bookChanged = $prevRow && ((int)($prevRow['book_id'] ?? 0) !== (int)($bookId ?? 0));
            $bookOrTermChanged = $prevRow && ((int)$prevRow['term_id'] !== $termId || $bookChanged);

            if ($bookChanged) {
                // با تغییر کتاب کلاس، جلسات/حضور‌وغیاب/ارزشیابی‌های جدید از
                // این تاریخ به بعد به کتاب جدید تعلق می‌گیرند (چون هر جلسه
                // book_id را از کلاس در لحظه‌ی ساخت خودش می‌گیرد) و آمار
                // پنل اولیا (صفحه‌ی اول) هم از همین تاریخ دوباره شمارش می‌شود.
                $stmt = $pdo->prepare("UPDATE classes SET name=?, level=?, teacher_id=?, capacity=?, term_id=?, book_id=?, book_assigned_at=NOW() WHERE id=?");
                $stmt->execute([$name, $level, $teacherId, $capacity, $termId, $bookId, $id]);
            } else {
                $stmt = $pdo->prepare("UPDATE classes SET name=?, level=?, teacher_id=?, capacity=?, term_id=?, book_id=? WHERE id=?");
                $stmt->execute([$name, $level, $teacherId, $capacity, $termId, $bookId, $id]);
            }
            $classId = $id;

            if ($bookOrTermChanged) {
                $pdo->prepare("UPDATE classes SET pending_term_rollover = 0 WHERE id = ?")->execute([$id]);
            }
        } else {
            $stmt = $pdo->prepare("INSERT INTO classes (name, level, teacher_id, capacity, term_id, book_id, book_assigned_at) VALUES (?,?,?,?,?,?, IF(? IS NOT NULL, NOW(), NULL))");
            $stmt->execute([$name, $level, $teacherId, $capacity, $termId, $bookId, $bookId]);
            $classId = (int)$pdo->lastInsertId();
        }

        // نوع برنامه (ثابت/چرخشی) + تاریخ مرجع — فقط اگر migration اجرا شده باشد
        if ($rotationReady) {
            $pdo->prepare("UPDATE classes SET schedule_type=?, rotation_anchor_date=?, rotation_anchor_week=? WHERE id=?")
                ->execute([$scheduleType, $anchorDate, $anchorWeek, $classId]);
        }

        // روزهای برگزاری + بازه زمانی هر روز - حذف و درج مجدد
        $pdo->prepare("DELETE FROM class_days WHERE class_id=?")->execute([$classId]);
        if ($days) {
            if ($rotationReady) {
                $stmtDay = $pdo->prepare("INSERT INTO class_days (class_id, weekday, week_type, start_time, end_time) VALUES (?,?,?,?,?)");
            } else {
                $stmtDay = $pdo->prepare("INSERT INTO class_days (class_id, weekday, start_time, end_time) VALUES (?,?,?,?)");
            }
            foreach ($days as $d) {
                $d = (int)$d;
                if ($d < 0 || $d > 6) continue;
                if ($scheduleType === 'rotating') {
                    // دو ردیف برای هر روز: یکی برای هفته‌ی A و یکی برای هفته‌ی B
                    $stmtDay->execute([$classId, $d, 'A', $dayStartsA[$d], $dayEndsA[$d]]);
                    $stmtDay->execute([$classId, $d, 'B', $dayStartsB[$d], $dayEndsB[$d]]);
                } else {
                    $st = $dayStarts[$d] ?? '00:00';
                    $en = $dayEnds[$d] ?? '00:00';
                    if ($rotationReady) {
                        $stmtDay->execute([$classId, $d, 'all', $st, $en]);
                    } else {
                        $stmtDay->execute([$classId, $d, $st, $en]);
                    }
                }
            }
        }
        $flash = 'کلاس با موفقیت ذخیره شد.';
    }
}

// =====================================================
// حذف کلاس
// =====================================================
if (isset($_GET['delete'])) {
    if (!$canManageClasses) {
        redirect('admin/classes.php');
    }
    $delId = (int)$_GET['delete'];
    $pdo->prepare("DELETE FROM classes WHERE id=?")->execute([$delId]);
    redirect('admin/classes.php');
}

// =====================================================
// افزودن/حذف دانش‌آموز به کلاس (از پاپ‌آپ مدیریت اعضا)
//
// طبق الزام کسب‌وکار: یک دانش‌آموز نباید هم‌زمان در چند کلاس «فعال» باشد
// (چون محاسبه‌ی شهریه فقط باید بر اساس آخرین/جدیدترین کلاسش انجام شود).
// پس وقتی دانش‌آموزی به یک کلاس جدید اضافه می‌شود، عضویتش در کلاس‌های
// فعال دیگر خودکار غیرفعال می‌شود — اما ردیف class_students حذف نمی‌شود
// (فقط is_active=0 و left_at ثبت می‌شود) تا تاریخچه/حضور و غیاب/نمرات آن
// کلاس قدیمی برای همیشه در سیستم باقی بماند. پیش از این کار، در پنل به
// مدیر نمایش داده می‌شود که این دانش‌آموز در چه کلاس‌های دیگری است و
// تایید صریح او گرفته می‌شود (confirm در سمت کاربر، پیش از ارسال فرم).
// =====================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'add_student_to_class') {
    $classId   = (int)$_POST['class_id'];
    $studentId = (int)($_POST['student_id'] ?? 0);
    if ($classId > 0 && $studentId > 0) {
        $stmt = $pdo->prepare("SELECT id FROM class_students WHERE class_id=? AND student_id=? AND is_active=1");
        $stmt->execute([$classId, $studentId]);
        if (!$stmt->fetch()) {
            $pdo->prepare("INSERT INTO class_students (class_id, student_id) VALUES (?,?)")->execute([$classId, $studentId]);
        }

        // خروج خودکار از هر کلاس فعال دیگری که این دانش‌آموز در آن بود
        // (بدون حذف تاریخچه — فقط غیرفعال‌سازی عضویت قدیمی)
        $pdo->prepare("
            UPDATE class_students SET is_active=0, left_at=CURRENT_DATE
            WHERE student_id = ? AND class_id != ? AND is_active = 1
        ")->execute([$studentId, $classId]);
    }
    redirect('admin/classes.php?manage=' . $classId);
}
if (isset($_GET['remove_student'], $_GET['from_class'])) {
    $pdo->prepare("UPDATE class_students SET is_active=0, left_at=CURRENT_DATE WHERE class_id=? AND student_id=? AND is_active=1")
        ->execute([(int)$_GET['from_class'], (int)$_GET['remove_student']]);
    redirect('admin/classes.php?manage=' . (int)$_GET['from_class']);
}

// =====================================================
// واکشی لیست‌ها
// =====================================================
// فیلترهای اختیاری روی لیست کلاس‌ها:
//  - pending=1  → فقط کلاس‌هایی که منتظر تعیین کتاب/ترم جدید هستند
//                 (از هشدار «بخش ۱» بالای داشبورد باز می‌شود)
//  - teacher_id → فقط کلاس‌های یک معلم مشخص (میان‌بر از صفحه‌ی معلمان)
$filterPending   = isset($_GET['pending']) && $_GET['pending'] == '1';
$filterTeacherId = (int)($_GET['teacher_id'] ?? 0);

$classesSql = "
    SELECT c.*, t.title AS term_title, u.full_name AS teacher_name, bk.title AS book_title,
        (SELECT COUNT(*) FROM class_students cs WHERE cs.class_id = c.id AND cs.is_active=1) AS student_count
    FROM classes c
    LEFT JOIN terms t ON t.id = c.term_id
    LEFT JOIN teachers tc ON tc.id = c.teacher_id
    LEFT JOIN users u ON u.id = tc.user_id
    LEFT JOIN books bk ON bk.id = c.book_id
    WHERE 1=1
";
$classesParams = [];
if ($filterPending) {
    $classesSql .= " AND c.pending_term_rollover = 1";
}
if ($filterTeacherId > 0) {
    $classesSql .= " AND c.teacher_id = ?";
    $classesParams[] = $filterTeacherId;
}
$classesSql .= " ORDER BY c.created_at DESC";
$classesStmt = $pdo->prepare($classesSql);
$classesStmt->execute($classesParams);
$classes = $classesStmt->fetchAll();

$filterTeacherName = null;
if ($filterTeacherId > 0) {
    $tn = $pdo->prepare("SELECT u.full_name FROM teachers t JOIN users u ON u.id = t.user_id WHERE t.id = ?");
    $tn->execute([$filterTeacherId]);
    $filterTeacherName = $tn->fetchColumn() ?: null;
}

$teachersList = $pdo->query("
    SELECT t.id, u.full_name FROM teachers t JOIN users u ON u.id = t.user_id WHERE u.is_active=1 ORDER BY u.full_name
")->fetchAll();

$termsList = $pdo->query("SELECT id, title FROM terms ORDER BY id DESC")->fetchAll();
$booksList = $pdo->query("SELECT id, title FROM books ORDER BY title")->fetchAll();

// روزها و بازه زمانی هر کلاس (برای نمایش و ویرایش)
// classId => [ ['weekday'=>0,'week_type'=>'all|A|B','start_time'=>'09:00:00','end_time'=>'10:30:00'], ... ]
$classDaysMap = ClassSchedule::loadDaysMap($pdo);

// در حال مدیریت اعضای کدام کلاس هستیم؟
$manageClassId = isset($_GET['manage']) ? (int)$_GET['manage'] : null;
$manageClass = null;
$manageMembers = [];
$availableStudents = [];
if ($manageClassId) {
    $stmt = $pdo->prepare("SELECT * FROM classes WHERE id=?");
    $stmt->execute([$manageClassId]);
    $manageClass = $stmt->fetch();

    $stmt = $pdo->prepare("
        SELECT s.* FROM class_students cs JOIN students s ON s.id = cs.student_id
        WHERE cs.class_id=? AND cs.is_active=1 ORDER BY s.full_name
    ");
    $stmt->execute([$manageClassId]);
    $manageMembers = $stmt->fetchAll();

    $stmt = $pdo->prepare("
        SELECT * FROM students WHERE is_active=1 AND id NOT IN (
            SELECT student_id FROM class_students WHERE class_id=? AND is_active=1
        ) ORDER BY full_name
    ");
    $stmt->execute([$manageClassId]);
    $availableStudents = $stmt->fetchAll();
}

// نگاشت studentId => [ نام کلاس‌های فعالی که همین الان در آن‌هاست ] —
// برای هشدار پیش از افزودن (طبق الزام: نمایش کلاس‌های دیگرش و تایید
// همیشگی پیش از انتقال). فقط برای دانش‌آموزان قابل‌افزودن این صفحه.
$otherClassesByStudent = [];
if ($manageClassId && $availableStudents) {
    $availableIds = array_column($availableStudents, 'id');
    $placeholders = implode(',', array_fill(0, count($availableIds), '?'));
    $stmt = $pdo->prepare("
        SELECT cs.student_id, c.name FROM class_students cs
        JOIN classes c ON c.id = cs.class_id
        WHERE cs.is_active = 1 AND cs.student_id IN ({$placeholders})
        ORDER BY c.name
    ");
    $stmt->execute($availableIds);
    foreach ($stmt->fetchAll() as $row) {
        $otherClassesByStudent[(int)$row['student_id']][] = $row['name'];
    }
}

?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" class="<?= html_theme_class() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>مدیریت کلاس‌ها | <?= e($appName) ?></title>
    <link rel="manifest" href="<?= BASE_URL ?>/manifest.php">
    <link href="../assets/css/style.css" rel="stylesheet">
    <link href="../assets/css/admin-desktop-scale.css" rel="stylesheet">
    <script src="../assets/js/tailwind.js"></script>
    <script>tailwind.config = { darkMode: 'class' };</script>
</head>
<body class="bg-zinc-100 dark:bg-zinc-950">
    <div class="max-w-md mx-auto min-h-screen bg-white dark:bg-zinc-900 pb-24">

        <!-- Header -->
        <header class="bg-zinc-900 dark:bg-zinc-950 px-5 pt-12 pb-5 flex items-center gap-3 sticky top-0 z-10">
            <a href="<?= is_secretary() ? '../secretary/dashboard.php' : 'dashboard.php' ?>" class="text-zinc-400">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
            </a>
            <h1 class="text-white text-base font-medium flex-1">مدیریت کلاس‌ها</h1>
            <?php if ($canManageClasses): ?>
            <button onclick="openCreate()" class="w-9 h-9 rounded-full bg-blue-500 flex items-center justify-center text-white">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"/></svg>
            </button>
            <?php endif; ?>
        </header>

        <?php if ($flash): ?>
        <div class="mx-5 mt-4 bg-green-50 dark:bg-green-900/20 text-green-600 dark:text-green-400 text-xs rounded-xl px-4 py-3"><?= e($flash) ?></div>
        <?php endif; ?>
        <?php if ($errors): ?>
        <div class="mx-5 mt-4 bg-red-50 dark:bg-red-900/20 text-red-600 dark:text-red-400 text-xs rounded-xl px-4 py-3"><?= e(implode(' ', $errors)) ?></div>
        <?php endif; ?>

        <?php if ($filterPending): ?>
        <div class="mx-5 mt-4 bg-amber-50 dark:bg-amber-900/20 text-amber-700 dark:text-amber-400 text-xs rounded-xl px-4 py-3 flex items-center justify-between">
            <span>فقط کلاس‌های منتظرِ تعیین کتاب/ترم جدید نمایش داده می‌شوند.</span>
            <a href="classes.php" class="underline shrink-0 mr-2">نمایش همه</a>
        </div>
        <?php elseif ($filterTeacherId > 0): ?>
        <div class="mx-5 mt-4 bg-blue-50 dark:bg-blue-900/20 text-blue-700 dark:text-blue-400 text-xs rounded-xl px-4 py-3 flex items-center justify-between">
            <span>فقط کلاس‌های <?= e($filterTeacherName ?: 'این معلم') ?> نمایش داده می‌شوند.</span>
            <a href="classes.php" class="underline shrink-0 mr-2">نمایش همه</a>
        </div>
        <?php endif; ?>

        <!-- لیست کلاس‌ها -->
        <div class="px-5 py-5 space-y-3">
            <?php if (!$classes): ?>
                <p class="text-center text-sm text-zinc-400 py-10">هنوز کلاسی ثبت نشده است.</p>
            <?php endif; ?>

            <?php foreach ($classes as $c): ?>
            <div class="bg-white dark:bg-zinc-800 rounded-2xl border <?= $c['pending_term_rollover'] ? 'border-amber-300 dark:border-amber-800' : 'border-zinc-200 dark:border-zinc-700' ?> p-4">
                <?php if ($c['pending_term_rollover']): ?>
                <div class="flex items-center gap-1.5 mb-2 text-[10px] text-amber-600 dark:text-amber-400">
                    <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                    منتظر تعیین کتاب و ترم جدید
                </div>
                <?php endif; ?>
                <div class="flex items-start justify-between mb-2">
                    <div>
                        <h3 class="text-sm font-medium text-zinc-900 dark:text-white"><?= e($c['name']) ?></h3>
                        <span class="inline-block mt-1 text-[10px] bg-blue-50 dark:bg-blue-900/30 text-blue-600 dark:text-blue-400 px-2 py-0.5 rounded-full"><?= e($c['level']) ?></span>
                    </div>
                    <div class="flex items-center gap-1">
                        <a href="class_print_secretary.php?class_id=<?= (int)$c['id'] ?>" title="لیست منشی" class="h-7 px-2 rounded-lg bg-blue-50 dark:bg-blue-900/30 flex items-center justify-center text-[10px] font-medium text-blue-600 dark:text-blue-400">لیست منشی</a>
                        <a href="class_print_en.php?class_id=<?= (int)$c['id'] ?>" title="چاپ لیست انگلیسی" class="w-7 h-7 rounded-lg bg-zinc-100 dark:bg-zinc-700 flex items-center justify-center text-zinc-500">
                            <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a1 1 0 001-1v-6H8v6a1 1 0 001 1zM8 7V3h8v4"/></svg>
                        </a>
                        <?php if ($canManageClasses): ?>
                        <button onclick='openEdit(<?= json_encode($c + ['current_week_type' => ClassSchedule::currentWeekType($c)], JSON_UNESCAPED_UNICODE | JSON_HEX_APOS | JSON_HEX_QUOT) ?>, <?= json_encode($classDaysMap[$c['id']] ?? [], JSON_HEX_APOS | JSON_HEX_QUOT) ?>)' class="w-7 h-7 rounded-lg bg-zinc-100 dark:bg-zinc-700 flex items-center justify-center text-zinc-500">
                            <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"/></svg>
                        </button>
                        <a href="?delete=<?= $c['id'] ?>" onclick="return confirm('حذف این کلاس و تمام اطلاعات وابسته به آن قطعی است. ادامه می‌دهید؟')" class="w-7 h-7 rounded-lg bg-red-50 dark:bg-red-900/20 flex items-center justify-center text-red-500">
                            <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/></svg>
                        </a>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="flex items-center gap-3 text-[11px] text-zinc-500 dark:text-zinc-400 mb-3">
                    <span>استاد: <?= e($c['teacher_name'] ?? 'تعیین‌نشده') ?></span>
                    <span>•</span>
                    <span>کتاب: <?= e($c['book_title'] ?? 'تعیین‌نشده') ?></span>
                </div>
                <div class="space-y-1 mb-3">
                    <?php if (!empty($classDaysMap[$c['id']])): ?>
                        <?php
                        $isRotating = $rotationReady && ($c['schedule_type'] ?? 'fixed') === 'rotating';
                        $curWeek    = $isRotating ? ClassSchedule::currentWeekType($c) : null;
                        ?>
                        <?php if ($isRotating): ?>
                        <div class="flex items-center gap-1.5 mb-1">
                            <span class="inline-flex items-center gap-1 text-[10px] bg-violet-50 dark:bg-violet-900/30 text-violet-600 dark:text-violet-400 px-2 py-0.5 rounded-full">
                                <svg class="w-3 h-3" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"/></svg>
                                برنامه‌ی چرخشی
                            </span>
                            <?php if ($curWeek): ?>
                            <span class="text-[10px] text-zinc-400">این هفته: <b class="text-zinc-600 dark:text-zinc-300"><?= e(ClassSchedule::WEEK_LABELS[$curWeek]) ?></b></span>
                            <?php endif; ?>
                        </div>
                        <?php foreach ([['A','هفته‌ی صبح'],['B','هفته‌ی بعدازظهر']] as [$wk, $wkLabel]): ?>
                            <?php
                            $rowsForWeek = array_values(array_filter($classDaysMap[$c['id']], fn($cd) => ($cd['week_type'] ?? 'all') === $wk));
                            if (!$rowsForWeek) continue;
                            $isNow = ($curWeek === $wk);
                            ?>
                            <div class="rounded-lg px-2 py-1.5 <?= $isNow ? 'bg-violet-50 dark:bg-violet-900/20 border border-violet-200 dark:border-violet-800' : 'bg-zinc-50 dark:bg-zinc-800/60' ?>">
                                <div class="text-[10px] font-medium mb-0.5 <?= $isNow ? 'text-violet-600 dark:text-violet-400' : 'text-zinc-400' ?>">
                                    <?= e($wkLabel) ?><?= $isNow ? ' (این هفته)' : '' ?>
                                </div>
                                <?php foreach ($rowsForWeek as $cd): ?>
                                <div class="flex items-center gap-2 text-[11px] text-zinc-500 dark:text-zinc-400">
                                    <span class="w-14"><?= e($weekdays[$cd['weekday']]) ?></span>
                                    <span><?= e(ClassSchedule::hm($cd['start_time'])) ?> تا <?= e(ClassSchedule::hm($cd['end_time'])) ?></span>
                                </div>
                                <?php endforeach; ?>
                            </div>
                        <?php endforeach; ?>
                        <?php else: ?>
                        <?php foreach ($classDaysMap[$c['id']] as $cd): ?>
                        <div class="flex items-center gap-2 text-[11px] text-zinc-500 dark:text-zinc-400">
                            <span class="w-14"><?= e($weekdays[$cd['weekday']]) ?></span>
                            <span><?= e(substr($cd['start_time'],0,5)) ?> تا <?= e(substr($cd['end_time'],0,5)) ?></span>
                        </div>
                        <?php endforeach; ?>
                        <?php endif; ?>
                    <?php else: ?>
                        <span class="text-[11px] text-zinc-400">بدون روز ثبت‌شده</span>
                    <?php endif; ?>
                </div>
                <div class="flex items-center justify-between">
                    <span class="text-[11px] text-zinc-400"><?= (int)$c['student_count'] ?> / <?= (int)$c['capacity'] ?> دانش‌آموز</span>
                    <a href="?manage=<?= $c['id'] ?>" class="text-[11px] text-blue-500 font-medium">مدیریت اعضا ←</a>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
    </div>

    <!-- مودال ایجاد/ویرایش کلاس -->
    <?php if ($canManageClasses): ?>
    <div id="newClassModal" class="hidden fixed inset-0 bg-black/50 z-50 flex items-end sm:items-center justify-center">
        <div class="bg-white dark:bg-zinc-900 w-full max-w-md rounded-t-3xl sm:rounded-3xl p-5 max-h-[90vh] overflow-y-auto">
            <div class="flex items-center justify-between mb-4">
                <h2 id="modalTitle" class="text-sm font-medium text-zinc-900 dark:text-white">کلاس جدید</h2>
                <button onclick="closeModal()" class="text-zinc-400">✕</button>
            </div>
            <form method="POST" class="space-y-3">
                <input type="hidden" name="action" value="save_class">
                <input type="hidden" name="id" id="f_id" value="">

                <div>
                    <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">نام کلاس</label>
                    <input type="text" name="name" id="f_name" required placeholder="مثلا English Kids A1"
                        class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                </div>
                <div>
                    <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">سطح زبان</label>
                    <input type="text" name="level" id="f_level" required placeholder="A1, A2, B1..."
                        class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                </div>
                <div>
                    <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">استاد</label>
                    <select name="teacher_id" id="f_teacher" class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                        <option value="">— تعیین نشده —</option>
                        <?php foreach ($teachersList as $t): ?>
                        <option value="<?= $t['id'] ?>"><?= e($t['full_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">ترم</label>
                    <select name="term_id" id="f_term" required class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                        <?php foreach ($termsList as $t): ?>
                        <option value="<?= $t['id'] ?>" <?= $activeTerm && $activeTerm['id']==$t['id'] ? 'selected' : '' ?>><?= e($t['title']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">کتاب فعلی</label>
                    <select name="book_id" id="f_book" class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                        <option value="">— تعیین نشده —</option>
                        <?php foreach ($booksList as $bk): ?>
                        <option value="<?= $bk['id'] ?>"><?= e($bk['title']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div>
                    <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">ظرفیت</label>
                    <input type="number" name="capacity" id="f_capacity" value="15" min="1"
                        class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                </div>

                <!-- نوع برنامه: ثابت یا چرخشی -->
                <?php if ($rotationReady): ?>
                <div>
                    <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">نوع برنامه‌ی زمانی</label>
                    <div class="grid grid-cols-2 gap-2">
                        <label class="cursor-pointer">
                            <input type="radio" name="schedule_type" value="fixed" id="st_fixed" class="peer hidden" checked onchange="onScheduleTypeChange()">
                            <div class="text-center border border-zinc-200 dark:border-zinc-700 rounded-xl py-2.5 text-xs text-zinc-600 dark:text-zinc-300 peer-checked:bg-zinc-900 peer-checked:text-white peer-checked:border-zinc-900 dark:peer-checked:bg-white dark:peer-checked:text-zinc-900">ثابت (هر هفته)</div>
                        </label>
                        <label class="cursor-pointer">
                            <input type="radio" name="schedule_type" value="rotating" id="st_rotating" class="peer hidden" onchange="onScheduleTypeChange()">
                            <div class="text-center border border-zinc-200 dark:border-zinc-700 rounded-xl py-2.5 text-xs text-zinc-600 dark:text-zinc-300 peer-checked:bg-violet-600 peer-checked:text-white peer-checked:border-violet-600">چرخشی (صبح / بعدازظهر)</div>
                        </label>
                    </div>
                </div>

                <!-- فقط در حالت چرخشی: این هفته کدام هفته است؟ -->
                <div id="rotationBox" class="hidden bg-violet-50 dark:bg-violet-900/20 border border-violet-200 dark:border-violet-800 rounded-xl p-3 space-y-2">
                    <p class="text-[11px] leading-5 text-violet-700 dark:text-violet-300">
                        در برنامه‌ی چرخشی هفته‌ها یک‌درمیان جابه‌جا می‌شوند. برای هر روز، هم ساعت «هفته‌ی صبح» و هم ساعت «هفته‌ی بعدازظهر» را وارد کنید. سیستم خودش هر هفته را حساب می‌کند.
                    </p>
                    <div id="currentWeekWrap">
                        <label class="block text-[11px] text-violet-700 dark:text-violet-300 mb-1.5 font-medium">همین هفته‌ی جاری (شنبه تا جمعه) کدام است؟</label>
                        <div class="grid grid-cols-2 gap-2">
                            <label class="cursor-pointer">
                                <input type="radio" name="current_week" value="A" id="cw_a" class="peer hidden" checked onchange="markAnchorChanged()">
                                <div class="text-center border border-violet-200 dark:border-violet-800 rounded-lg py-2 text-xs text-violet-700 dark:text-violet-300 peer-checked:bg-violet-600 peer-checked:text-white peer-checked:border-violet-600">هفته‌ی صبح</div>
                            </label>
                            <label class="cursor-pointer">
                                <input type="radio" name="current_week" value="B" id="cw_b" class="peer hidden" onchange="markAnchorChanged()">
                                <div class="text-center border border-violet-200 dark:border-violet-800 rounded-lg py-2 text-xs text-violet-700 dark:text-violet-300 peer-checked:bg-violet-600 peer-checked:text-white peer-checked:border-violet-600">هفته‌ی بعدازظهر</div>
                            </label>
                        </div>
                        <p id="anchorInfo" class="hidden text-[10px] text-violet-600/80 dark:text-violet-300/80 mt-1.5"></p>
                    </div>
                    <!-- در ویرایش، اگر مدیر گزینه‌ی بالا را دست نزند مرجع قبلی حفظ می‌شود -->
                    <input type="hidden" name="keep_anchor" id="keep_anchor" value="0">
                    <input type="hidden" name="old_anchor_date" id="old_anchor_date" value="">
                    <input type="hidden" name="old_anchor_week" id="old_anchor_week" value="">
                </div>
                <?php endif; ?>

                <!-- روزهای برگزاری + بازه زمانی هرکدام -->
                <div>
                    <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-2">روزهای برگزاری و ساعت هرکدام</label>
                    <div id="daysWrapper" class="space-y-2">
                        <?php foreach ($weekdays as $num => $label): ?>
                        <div class="border border-zinc-200 dark:border-zinc-700 rounded-xl p-3">
                            <label class="flex items-center gap-2 mb-2 cursor-pointer">
                                <input type="checkbox" name="days[]" value="<?= $num ?>" class="day-check" onchange="toggleDayTimes(this, <?= $num ?>)">
                                <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium"><?= e($label) ?></span>
                            </label>
                            <div class="day-times hidden" id="dayTimes_<?= $num ?>">
                                <!-- حالت ثابت -->
                                <div class="fixed-times grid grid-cols-2 gap-2">
                                    <div>
                                        <label class="block text-[10px] text-zinc-400 mb-1">ساعت شروع</label>
                                        <input type="time" name="day_start[<?= $num ?>]" id="day_start_<?= $num ?>"
                                            class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-lg px-3 py-2 text-xs text-zinc-900 dark:text-white outline-none">
                                    </div>
                                    <div>
                                        <label class="block text-[10px] text-zinc-400 mb-1">ساعت پایان</label>
                                        <input type="time" name="day_end[<?= $num ?>]" id="day_end_<?= $num ?>"
                                            class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-lg px-3 py-2 text-xs text-zinc-900 dark:text-white outline-none">
                                    </div>
                                </div>
                                <?php if ($rotationReady): ?>
                                <!-- حالت چرخشی: دو بازه -->
                                <div class="rot-times hidden space-y-2">
                                    <div class="rounded-lg bg-amber-50 dark:bg-amber-900/10 border border-amber-200 dark:border-amber-900/40 p-2">
                                        <p class="text-[10px] font-medium text-amber-700 dark:text-amber-400 mb-1.5">هفته‌ی صبح</p>
                                        <div class="grid grid-cols-2 gap-2">
                                            <div>
                                                <label class="block text-[10px] text-zinc-400 mb-1">شروع</label>
                                                <input type="time" name="day_start_a[<?= $num ?>]" id="day_start_a_<?= $num ?>"
                                                    class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-lg px-3 py-2 text-xs text-zinc-900 dark:text-white outline-none">
                                            </div>
                                            <div>
                                                <label class="block text-[10px] text-zinc-400 mb-1">پایان</label>
                                                <input type="time" name="day_end_a[<?= $num ?>]" id="day_end_a_<?= $num ?>"
                                                    class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-lg px-3 py-2 text-xs text-zinc-900 dark:text-white outline-none">
                                            </div>
                                        </div>
                                    </div>
                                    <div class="rounded-lg bg-indigo-50 dark:bg-indigo-900/10 border border-indigo-200 dark:border-indigo-900/40 p-2">
                                        <p class="text-[10px] font-medium text-indigo-700 dark:text-indigo-400 mb-1.5">هفته‌ی بعدازظهر</p>
                                        <div class="grid grid-cols-2 gap-2">
                                            <div>
                                                <label class="block text-[10px] text-zinc-400 mb-1">شروع</label>
                                                <input type="time" name="day_start_b[<?= $num ?>]" id="day_start_b_<?= $num ?>"
                                                    class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-lg px-3 py-2 text-xs text-zinc-900 dark:text-white outline-none">
                                            </div>
                                            <div>
                                                <label class="block text-[10px] text-zinc-400 mb-1">پایان</label>
                                                <input type="time" name="day_end_b[<?= $num ?>]" id="day_end_b_<?= $num ?>"
                                                    class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-lg px-3 py-2 text-xs text-zinc-900 dark:text-white outline-none">
                                            </div>
                                        </div>
                                    </div>
                                </div>
                                <?php endif; ?>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>

                <button type="submit" class="w-full bg-zinc-900 dark:bg-white text-white dark:text-zinc-900 rounded-xl py-3 text-sm font-medium mt-2">ذخیره کلاس</button>
            </form>
        </div>
    </div>
    <?php endif; ?>

    <!-- مودال مدیریت اعضای کلاس -->
    <?php if ($manageClass): ?>
    <div class="fixed inset-0 bg-black/50 z-50 flex items-end sm:items-center justify-center">
        <div class="bg-white dark:bg-zinc-900 w-full max-w-md rounded-t-3xl sm:rounded-3xl p-5 max-h-[90vh] overflow-y-auto">
            <div class="flex items-center justify-between mb-4">
                <h2 class="text-sm font-medium text-zinc-900 dark:text-white">اعضای «<?= e($manageClass['name']) ?>»</h2>
                <a href="classes.php" class="text-zinc-400">✕</a>
            </div>

            <h3 class="text-xs text-zinc-500 dark:text-zinc-400 mb-2">دانش‌آموزان فعلی (<?= count($manageMembers) ?>)</h3>
            <div class="space-y-2 mb-5 max-h-40 overflow-y-auto">
                <?php foreach ($manageMembers as $m): ?>
                <div class="flex items-center justify-between bg-zinc-50 dark:bg-zinc-800 rounded-xl px-4 py-2.5">
                    <span class="text-sm text-zinc-800 dark:text-zinc-200"><?= student_identity_html($m['avatar'] ?? null, $m['full_name'], 'sm') ?></span>
                    <a href="?manage=<?= $manageClass['id'] ?>&remove_student=<?= $m['id'] ?>&from_class=<?= $manageClass['id'] ?>" class="text-red-500 text-xs" onclick="return confirm('حذف از کلاس؟')">حذف</a>
                </div>
                <?php endforeach; ?>
                <?php if (!$manageMembers): ?>
                    <p class="text-xs text-zinc-400 text-center py-3">دانش‌آموزی در این کلاس نیست.</p>
                <?php endif; ?>
            </div>

            <h3 class="text-xs text-zinc-500 dark:text-zinc-400 mb-2">افزودن دانش‌آموز</h3>

            <!-- فیلد جستجو -->
            <div class="mb-3 relative">
                <input type="text" id="studentSearch" placeholder="جستجوی نام دانش‌آموز..."
                    autocomplete="off"
                    oninput="filterStudents()"
                    onfocus="showStudentList()"
                    class="w-full bg-zinc-100 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl pr-10 pl-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                <svg class="w-4 h-4 text-zinc-400 absolute right-3 top-1/2 -translate-y-1/2" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/></svg>
            </div>

            <form method="POST" id="addStudentForm" onsubmit="return confirmAddStudent(event)">
                <input type="hidden" name="action" value="add_student_to_class">
                <input type="hidden" name="class_id" value="<?= $manageClass['id'] ?>">
                <input type="hidden" name="student_id" id="studentSelectedId">

                <!-- لیست قابل‌کلیک دانش‌آموزان (به‌جای <option>های مخفی که در بعضی مرورگرها درست کار نمی‌کند) -->
                <div id="studentList" class="space-y-1.5 max-h-56 overflow-y-auto border border-zinc-200 dark:border-zinc-700 rounded-xl p-2">
                    <?php foreach ($availableStudents as $s):
                        $otherNames = $otherClassesByStudent[(int)$s['id']] ?? [];
                    ?>
                    <button type="button"
                        class="student-option w-full text-right px-3 py-2 rounded-lg text-sm text-zinc-800 dark:text-zinc-200 hover:bg-blue-50 dark:hover:bg-blue-900/20 transition-colors"
                        data-id="<?= $s['id'] ?>"
                        data-name="<?= e($s['full_name']) ?>"
                        data-other-classes="<?= e(implode('، ', $otherNames)) ?>"
                        onclick="selectStudent(this)">
                        <?= student_identity_html($s['avatar'] ?? null, $s['full_name'], 'sm') ?>
                        <?php if ($otherNames): ?>
                        <span class="block text-[10px] text-amber-500 mt-0.5">هم‌اکنون در: <?= e(implode('، ', $otherNames)) ?></span>
                        <?php endif; ?>
                    </button>
                    <?php endforeach; ?>
                    <?php if (!$availableStudents): ?>
                        <p class="text-xs text-zinc-400 text-center py-3">دانش‌آموز دیگری برای افزودن وجود ندارد.</p>
                    <?php endif; ?>
                    <p id="noStudentMatch" class="hidden text-xs text-zinc-400 text-center py-3">دانش‌آموزی با این نام یافت نشد.</p>
                </div>

                <div class="flex items-center gap-2 mt-3">
                    <div id="selectedStudentLabel" class="flex-1 text-xs text-zinc-500 dark:text-zinc-400">دانش‌آموزی انتخاب نشده</div>
                    <button type="submit" id="addStudentBtn" disabled
                        class="bg-blue-500 text-white rounded-xl px-4 py-2.5 text-sm disabled:opacity-40 disabled:cursor-not-allowed">افزودن</button>
                </div>
            </form>
        </div>
    </div>
    <?php endif; ?>

    <?= theme_toggle_script() ?>
    <script>
        // نوع برنامه‌ی فعلی فرم: 'fixed' یا 'rotating'
        function currentScheduleType() {
            const r = document.getElementById('st_rotating');
            return (r && r.checked) ? 'rotating' : 'fixed';
        }

        // برای یک روز، فقط ورودی‌های مربوط به حالت فعلی «required» و قابل‌ارسال می‌شوند
        // (ورودی‌های مخفی نباید جلوی ارسال فرم را بگیرند)
        function applyDayMode(num, checked) {
            const box = document.getElementById('dayTimes_' + num);
            if (!box) return;
            const rot = currentScheduleType() === 'rotating';
            const fixedBox = box.querySelector('.fixed-times');
            const rotBox = box.querySelector('.rot-times');

            box.classList.toggle('hidden', !checked);
            if (fixedBox) fixedBox.classList.toggle('hidden', rot);
            if (rotBox) rotBox.classList.toggle('hidden', !rot);

            const fixedIds = ['day_start_' + num, 'day_end_' + num];
            const rotIds = ['day_start_a_' + num, 'day_end_a_' + num, 'day_start_b_' + num, 'day_end_b_' + num];
            fixedIds.forEach(id => {
                const el = document.getElementById(id);
                if (!el) return;
                el.required = checked && !rot;
                el.disabled = !(checked && !rot);
            });
            rotIds.forEach(id => {
                const el = document.getElementById(id);
                if (!el) return;
                el.required = checked && rot;
                el.disabled = !(checked && rot);
            });
        }

        function toggleDayTimes(checkbox, num) {
            applyDayMode(num, checkbox.checked);
            if (!checkbox.checked) {
                ['day_start_', 'day_end_', 'day_start_a_', 'day_end_a_', 'day_start_b_', 'day_end_b_'].forEach(pref => {
                    const el = document.getElementById(pref + num);
                    if (el) el.value = '';
                });
            }
        }

        function onScheduleTypeChange() {
            const rot = currentScheduleType() === 'rotating';
            const box = document.getElementById('rotationBox');
            if (box) box.classList.toggle('hidden', !rot);

            // اگر مدیر از ثابت به چرخشی (یا برعکس) رفت، ساعت‌های وارد‌شده‌ی روزها منتقل شود
            // تا دوباره‌نویسی لازم نباشد: ثابت → هر دو هفته‌ی چرخشی؛ چرخشی → ساعت هفته‌ی صبح
            document.querySelectorAll('.day-check').forEach(cb => {
                const n = cb.value;
                const g = id => document.getElementById(id);
                if (rot) {
                    const s = g('day_start_' + n), e = g('day_end_' + n);
                    ['a', 'b'].forEach(w => {
                        const ws = g('day_start_' + w + '_' + n), we = g('day_end_' + w + '_' + n);
                        if (ws && s && !ws.value) ws.value = s.value;
                        if (we && e && !we.value) we.value = e.value;
                    });
                } else {
                    const s = g('day_start_' + n), e = g('day_end_' + n);
                    const sa = g('day_start_a_' + n), ea = g('day_end_a_' + n);
                    if (s && sa && !s.value) s.value = sa.value;
                    if (e && ea && !e.value) e.value = ea.value;
                }
                applyDayMode(n, cb.checked);
            });
        }

        // اگر مدیر در ویرایش، گزینه‌ی «هفته‌ی جاری» را عوض کرد، مرجع جدید ثبت شود
        function markAnchorChanged() {
            const k = document.getElementById('keep_anchor');
            if (k) k.value = '0';
        }

        function resetFormState() {
            document.querySelectorAll('.day-check').forEach(cb => {
                cb.checked = false;
                applyDayMode(cb.value, false);
            });
            const fx = document.getElementById('st_fixed'); if (fx) fx.checked = true;
            const rb = document.getElementById('rotationBox'); if (rb) rb.classList.add('hidden');
            const cwA = document.getElementById('cw_a'); if (cwA) cwA.checked = true;
            ['keep_anchor', 'old_anchor_date', 'old_anchor_week'].forEach(id => {
                const el = document.getElementById(id); if (el) el.value = id === 'keep_anchor' ? '0' : '';
            });
            const info = document.getElementById('anchorInfo');
            if (info) { info.classList.add('hidden'); info.textContent = ''; }
        }

        function openCreate() {
            document.getElementById('modalTitle').textContent = 'کلاس جدید';
            document.querySelector('#newClassModal form').reset();
            document.getElementById('f_id').value = '';
            resetFormState();
            document.getElementById('newClassModal').classList.remove('hidden');
        }

        function closeModal() {
            document.getElementById('newClassModal').classList.add('hidden');
        }

        function openEdit(c, daysData) {
            document.getElementById('modalTitle').textContent = 'ویرایش کلاس';
            document.querySelector('#newClassModal form').reset();
            document.getElementById('f_id').value = c.id;
            document.getElementById('f_name').value = c.name;
            document.getElementById('f_level').value = c.level;
            document.getElementById('f_teacher').value = c.teacher_id || '';
            document.getElementById('f_term').value = c.term_id;
            document.getElementById('f_capacity').value = c.capacity;
            document.getElementById('f_book').value = c.book_id || '';

            resetFormState();

            const isRotating = (c.schedule_type === 'rotating');
            const rotRadio = document.getElementById('st_rotating');
            const fixRadio = document.getElementById('st_fixed');
            if (rotRadio && fixRadio) {
                rotRadio.checked = isRotating;
                fixRadio.checked = !isRotating;
            }
            const rb = document.getElementById('rotationBox');
            if (rb) rb.classList.toggle('hidden', !isRotating);

            // مرجع فعلی چرخش: در ویرایش، اگر دست نخورد همان حفظ می‌شود
            if (isRotating && c.rotation_anchor_date && c.rotation_anchor_week) {
                document.getElementById('old_anchor_date').value = c.rotation_anchor_date;
                document.getElementById('old_anchor_week').value = c.rotation_anchor_week;
                document.getElementById('keep_anchor').value = '1';
                // نمایش وضعیت واقعیِ «همین هفته» بر اساس مرجع ذخیره‌شده
                const cur = c.current_week_type;
                if (cur === 'B') { document.getElementById('cw_b').checked = true; }
                else { document.getElementById('cw_a').checked = true; }
                const info = document.getElementById('anchorInfo');
                if (info) {
                    info.textContent = 'مقدار فعلی از روی برنامه‌ی ذخیره‌شده محاسبه شده است. فقط اگر می‌خواهید چرخش را جابه‌جا کنید، تغییرش دهید.';
                    info.classList.remove('hidden');
                }
            }

            // پرکردن روزهای انتخاب‌شده با ساعت مربوطه
            daysData.forEach(d => {
                const cb = document.querySelector(`.day-check[value="${d.weekday}"]`);
                if (!cb) return;
                cb.checked = true;
                applyDayMode(d.weekday, true);
                const wt = d.week_type || 'all';
                const set = (id, v) => { const el = document.getElementById(id); if (el) el.value = v.slice(0, 5); };
                if (isRotating && wt === 'A') {
                    set('day_start_a_' + d.weekday, d.start_time);
                    set('day_end_a_' + d.weekday, d.end_time);
                } else if (isRotating && wt === 'B') {
                    set('day_start_b_' + d.weekday, d.start_time);
                    set('day_end_b_' + d.weekday, d.end_time);
                } else if (!isRotating) {
                    set('day_start_' + d.weekday, d.start_time);
                    set('day_end_' + d.weekday, d.end_time);
                }
            });

            document.getElementById('newClassModal').classList.remove('hidden');
        }

        // جستجوی دانش‌آموز برای افزودن به کلاس — روی دکمه‌های واقعی فیلتر می‌کند
        // (نه <option> مخفی که در بسیاری از مرورگرها درست نمایش داده نمی‌شود)
        function filterStudents() {
            const searchValue = document.getElementById('studentSearch').value.trim().toLowerCase();
            const options = document.querySelectorAll('#studentList .student-option');
            let anyVisible = false;

            options.forEach(option => {
                const studentName = (option.getAttribute('data-name') || option.textContent).toLowerCase();
                const matches = studentName.includes(searchValue);
                option.classList.toggle('hidden', !matches);
                if (matches) anyVisible = true;
            });

            const noMatch = document.getElementById('noStudentMatch');
            if (noMatch) noMatch.classList.toggle('hidden', anyVisible || options.length === 0);
        }

        function showStudentList() {
            document.getElementById('studentList')?.classList.remove('hidden');
        }

        function selectStudent(button) {
            document.querySelectorAll('#studentList .student-option').forEach(el => {
                el.classList.remove('bg-blue-500', 'text-white');
                el.classList.add('text-zinc-800', 'dark:text-zinc-200');
            });
            button.classList.add('bg-blue-500', 'text-white');
            button.classList.remove('text-zinc-800', 'dark:text-zinc-200');

            document.getElementById('studentSelectedId').value = button.dataset.id;
            document.getElementById('studentSelectedId').dataset.otherClasses = button.dataset.otherClasses || '';
            document.getElementById('selectedStudentLabel').textContent = 'انتخاب‌شده: ' + button.dataset.name;
            document.getElementById('addStudentBtn').disabled = false;
        }

        // پیش از افزودن دانش‌آموز به این کلاس، اگر همین الان در کلاس‌های
        // فعال دیگری هم هست، حتماً از مدیر تایید می‌گیریم — چون افزودن به
        // این کلاس خودکار او را از آن کلاس‌های دیگر خارج می‌کند (تاریخچه‌اش
        // حفظ می‌شود، فقط دیگر «فعال» نیست).
        function confirmAddStudent(evt) {
            const otherClasses = document.getElementById('studentSelectedId').dataset.otherClasses || '';
            if (!otherClasses) return true; // در کلاس دیگری نیست، نیازی به تایید نیست
            const studentName = document.getElementById('selectedStudentLabel').textContent.replace('انتخاب‌شده: ', '');
            const ok = confirm(
                'این دانش‌آموز (' + studentName + ') هم‌اکنون در کلاس‌های زیر فعال است:\n' +
                otherClasses +
                '\n\nبا افزودن به این کلاس، عضویت او در کلاس(های) بالا غیرفعال می‌شود (تاریخچه‌اش حذف نمی‌شود، فقط دیگر دانش‌آموز فعال آن کلاس‌ها محسوب نمی‌شود و شهریه‌ی بعدی فقط بر اساس همین کلاس جدید محاسبه خواهد شد).\n\nآیا ادامه می‌دهید؟'
            );
            if (!ok) { evt.preventDefault(); return false; }
            return true;
        }
    </script>
</body>
</html>
