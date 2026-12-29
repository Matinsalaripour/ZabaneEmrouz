<?php
require_once __DIR__ . '/../config.php';
require_role(['admin']);

$settings = get_settings();
$appName  = $settings['app_name'] ?? 'آموزشگاه زبان';

$flash = ''; $errors = [];

// =====================================================
// ایجاد / ویرایش معلم
// =====================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_teacher') {
    $teacherId = (int)($_POST['teacher_id'] ?? 0);
    $userId    = (int)($_POST['user_id'] ?? 0);
    $fullName  = trim($_POST['full_name'] ?? '');
    $username  = trim($_POST['username'] ?? '');
    $phone     = trim($_POST['phone'] ?? '');
    $specialty = trim($_POST['specialty'] ?? '');
    $password  = $_POST['password'] ?? '';
    // شماره‌های دفترچه تلفن معلمان: پدر، مادر، و دو شماره تماس دیگر برای این معلم
    $fatherPhone = trim($_POST['father_phone'] ?? '') ?: null;
    $motherPhone = trim($_POST['mother_phone'] ?? '') ?: null;
    $phone2      = trim($_POST['phone2'] ?? '') ?: null;
    $phone3      = trim($_POST['phone3'] ?? '') ?: null;

    if ($fullName === '' || $username === '') {
        $errors[] = 'نام و نام کاربری الزامی است.';
    }

    if (!$errors) {
        if ($userId > 0) {
            // ویرایش کاربر موجود
            if ($password !== '') {
                $pdo->prepare("UPDATE users SET full_name=?, username=?, phone=?, password_hash=? WHERE id=?")
                    ->execute([$fullName, $username, $phone, hash_password($password), $userId]);
            } else {
                $pdo->prepare("UPDATE users SET full_name=?, username=?, phone=? WHERE id=?")
                    ->execute([$fullName, $username, $phone, $userId]);
            }
            $pdo->prepare("UPDATE teachers SET specialty=?, father_phone=?, mother_phone=?, phone2=?, phone3=? WHERE id=?")
                ->execute([$specialty, $fatherPhone, $motherPhone, $phone2, $phone3, $teacherId]);
        } else {
            // معلم جدید: ساخت user + teacher
            $pass = $password !== '' ? $password : '123456';
            $pdo->prepare("INSERT INTO users (role, full_name, username, password_hash, phone) VALUES ('teacher', ?, ?, ?, ?)")
                ->execute([$fullName, $username, hash_password($pass), $phone]);
            $newUserId = (int)$pdo->lastInsertId();
            $pdo->prepare("INSERT INTO teachers (user_id, specialty, father_phone, mother_phone, phone2, phone3) VALUES (?, ?, ?, ?, ?, ?)")
                ->execute([$newUserId, $specialty, $fatherPhone, $motherPhone, $phone2, $phone3]);
        }
        $flash = 'اطلاعات معلم با موفقیت ذخیره شد.';
    }
}

// =====================================================
// ریست «میزان فعالیت» معلمان (یک دکمه برای همه‌ی معلمان)
// ارزشیابی‌های ثبت‌شده حذف نمی‌شوند؛ فقط شمارش فعالیت از «همین لحظه» از نو
// شروع می‌شود (برای این کار زمان ریست در app_settings ذخیره می‌شود).
// =====================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'reset_activity') {
    try {
        $pdo->exec("UPDATE app_settings SET teacher_activity_reset_at = NOW() ORDER BY id DESC LIMIT 1");
        clear_settings_cache();
        $flash = 'فعالیت همه‌ی معلمان ریست شد؛ شمارش از همین لحظه از نو شروع می‌شود.';
    } catch (Throwable $e) {
        $errors[] = 'ریست انجام نشد؛ ابتدا فایل sql_migrations/7_school_features.sql را روی دیتابیس اجرا کنید.';
    }
}

// زمان آخرین ریست (اگر قبلاً هیچ‌وقت ریست نشده باشد، همه‌ی ارزشیابی‌ها شمرده می‌شوند)
$activityResetAt = null;
try {
    $v = $pdo->query("SELECT teacher_activity_reset_at FROM app_settings ORDER BY id DESC LIMIT 1")->fetchColumn();
    if ($v && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', (string)$v)) {
        $activityResetAt = (string)$v;
    }
} catch (Throwable $e) { /* ستون هنوز ساخته نشده */ }
$resetClause = $activityResetAt ? " AND de.created_at >= '" . $activityResetAt . "'" : '';

// غیرفعال‌سازی معلم
if (isset($_GET['delete'])) {
    $stmt = $pdo->prepare("SELECT user_id FROM teachers WHERE id=?");
    $stmt->execute([(int)$_GET['delete']]);
    if ($row = $stmt->fetch()) {
        $pdo->prepare("UPDATE users SET is_active=0 WHERE id=?")->execute([$row['user_id']]);
    }
    redirect('admin/teachers.php');
}

// جستجو: بر اساس نام، نام کاربری، یا تخصص
$teachersQ = trim($_GET['q'] ?? '');

// مرتب‌سازی: نام، آخرین بازدید، یا میزان فعالیت
$sortBy  = $_GET['sort'] ?? 'name';
if (!in_array($sortBy, ['name', 'last_seen', 'activity'], true)) $sortBy = 'name';
$sortDir = ($_GET['dir'] ?? 'asc') === 'desc' ? 'desc' : 'asc';

switch ($sortBy) {
    case 'last_seen':
        // معلمانی که هیچ‌وقت وارد نشده‌اند (last_seen خالی) همیشه ته لیست می‌مانند
        $orderClause = "u.last_seen IS NULL, u.last_seen " . ($sortDir === 'desc' ? 'DESC' : 'ASC') . ", u.full_name";
        break;
    case 'activity':
        // میانگین فعالیت (نه مجموع خام) تا معلمی که کلاس بیشتری دارد به‌صرفِ
        // همین، رتبه‌ی بالاتری نگیرد
        $orderClause = "avg_eval_per_class " . ($sortDir === 'desc' ? 'DESC' : 'ASC') . ", u.full_name";
        break;
    default:
        $orderClause = "u.full_name " . ($sortDir === 'desc' ? 'DESC' : 'ASC');
}

// ==============================================================================
// معیار «میزان فعالیت» معلم — رفع سوگیری تعداد کلاس
// ------------------------------------------------------------------------------
// قبلاً رتبه‌بندی معلمان بر اساس «تعداد کل ارزشیابی‌های ثبت‌شده» بود. این معیار
// ناعادلانه است: معلمی که ۵ کلاس دارد طبیعتاً چند برابر معلمی که ۱ کلاس دارد
// ارزشیابی ثبت می‌کند، حتی اگر به‌ازای هر کلاس کم‌کارتر باشد.
// راه‌حل: «میانگین تعداد ارزشیابی به ازای هر کلاسِ فعالِ آن معلم» را حساب
// می‌کنیم (eval_count / class_count) تا معلمانی با کلاس کمتر هم منصفانه با
// معلمان پرکلاس مقایسه شوند. برای معلمی که اصلاً کلاس فعالی ندارد (class_count=0)
// این میانگین صفر در نظر گرفته می‌شود (نه تقسیم بر صفر) چون چیزی برای سنجش
// فعالیتش وجود ندارد.
// ==============================================================================
$evalCountSelect = "(SELECT COUNT(*) FROM daily_evaluations de WHERE de.recorded_by = u.id{$resetClause}) AS eval_count";
$classCountSelect = "(SELECT COUNT(*) FROM classes c WHERE c.teacher_id = t.id AND c.is_active=1) AS class_count";
$avgEvalSelect = "CASE WHEN (SELECT COUNT(*) FROM classes c WHERE c.teacher_id = t.id AND c.is_active=1) > 0
    THEN (SELECT COUNT(*) FROM daily_evaluations de WHERE de.recorded_by = u.id{$resetClause}) / (SELECT COUNT(*) FROM classes c WHERE c.teacher_id = t.id AND c.is_active=1)
    ELSE 0 END AS avg_eval_per_class";

if ($teachersQ !== '') {
    $stmt = $pdo->prepare("
        SELECT t.id AS teacher_id, u.id AS user_id, u.full_name, u.username, u.phone, t.specialty, u.last_seen,
            t.father_phone, t.mother_phone, t.phone2, t.phone3,
            $classCountSelect, $evalCountSelect, $avgEvalSelect
        FROM teachers t
        JOIN users u ON u.id = t.user_id
        WHERE u.is_active = 1 AND (u.full_name LIKE ? OR u.username LIKE ? OR t.specialty LIKE ?)
        ORDER BY $orderClause
    ");
    $qLike = "%$teachersQ%";
    $stmt->execute([$qLike, $qLike, $qLike]);
    $teachers = $stmt->fetchAll();
} else {
    $teachers = $pdo->query("
        SELECT t.id AS teacher_id, u.id AS user_id, u.full_name, u.username, u.phone, t.specialty, u.last_seen,
            t.father_phone, t.mother_phone, t.phone2, t.phone3,
            $classCountSelect, $evalCountSelect, $avgEvalSelect
        FROM teachers t
        JOIN users u ON u.id = t.user_id
        WHERE u.is_active = 1
        ORDER BY $orderClause
    ")->fetchAll();
}
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" class="<?= html_theme_class() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>مدیریت معلمان | <?= e($appName) ?></title>
    <link rel="manifest" href="<?= BASE_URL ?>/manifest.php">
    <link href="../assets/css/style.css" rel="stylesheet">
    <link href="../assets/css/admin-desktop-scale.css?v=<?= (int)filemtime(__DIR__ . '/../assets/css/admin-desktop-scale.css') ?>" rel="stylesheet">
    <script src="../assets/js/tailwind.js"></script>
    <script>tailwind.config = { darkMode: 'class' };</script>
</head>
<body class="bg-zinc-100 dark:bg-zinc-950">
    <div class="max-w-md mx-auto min-h-screen bg-white dark:bg-zinc-900 pb-24">

        <header class="bg-zinc-900 dark:bg-zinc-950 px-5 pt-12 pb-5 flex items-center gap-3 sticky top-0 z-10">
            <a href="dashboard.php" class="text-zinc-400">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
            </a>
            <h1 class="text-white text-base font-medium flex-1">معلمان</h1>
            <button onclick="document.getElementById('teacherModal').classList.remove('hidden')" class="w-9 h-9 rounded-full bg-purple-500 flex items-center justify-center text-white">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"/></svg>
            </button>
        </header>

        <?php if ($flash): ?>
        <div class="mx-5 mt-4 bg-green-50 dark:bg-green-900/20 text-green-600 dark:text-green-400 text-xs rounded-xl px-4 py-3"><?= e($flash) ?></div>
        <?php endif; ?>
        <?php if ($errors): ?>
        <div class="mx-5 mt-4 bg-red-50 dark:bg-red-900/20 text-red-600 dark:text-red-400 text-xs rounded-xl px-4 py-3"><?= e(implode(' ', $errors)) ?></div>
        <?php endif; ?>

        <div class="px-5 pt-4">
            <form method="GET" class="relative">
                <input type="text" name="q" value="<?= e($teachersQ) ?>" placeholder="جستجوی نام، نام کاربری یا تخصص..."
                    class="w-full bg-zinc-100 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl pr-10 pl-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                <svg class="w-4 h-4 text-zinc-400 absolute right-3 top-1/2 -translate-y-1/2" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/></svg>
            </form>
            <!-- مرتب‌سازی: نام، آخرین بازدید، یا میزان فعالیت (میانگین ارزشیابی به ازای هر کلاس) -->
            <form method="GET" class="flex items-center gap-2 mt-2">
                <input type="hidden" name="q" value="<?= e($teachersQ) ?>">
                <select name="sort" onchange="this.form.submit()" class="flex-1 bg-zinc-100 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-3 py-2 text-xs text-zinc-700 dark:text-zinc-300 outline-none">
                    <option value="name" <?= $sortBy === 'name' ? 'selected' : '' ?>>مرتب‌سازی بر اساس نام</option>
                    <option value="last_seen" <?= $sortBy === 'last_seen' ? 'selected' : '' ?>>مرتب‌سازی بر اساس آخرین بازدید</option>
                    <option value="activity" <?= $sortBy === 'activity' ? 'selected' : '' ?>>مرتب‌سازی بر اساس میزان فعالیت (میانگین به ازای هر کلاس)</option>
                </select>
                <select name="dir" onchange="this.form.submit()" class="bg-zinc-100 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-3 py-2 text-xs text-zinc-700 dark:text-zinc-300 outline-none">
                    <option value="asc" <?= $sortDir === 'asc' ? 'selected' : '' ?>>صعودی</option>
                    <option value="desc" <?= $sortDir === 'desc' ? 'selected' : '' ?>>نزولی</option>
                </select>
            </form>
            <!-- ریست فعالیت معلمان -->
            <form method="POST" class="mt-2 flex items-center gap-2"
                  onsubmit="return confirm('فعالیت همه‌ی معلمان ریست شود؟ ارزشیابی‌های ثبت‌شده حذف نمی‌شوند، فقط شمارش «میزان فعالیت» از همین لحظه از صفر شروع می‌شود.');">
                <input type="hidden" name="action" value="reset_activity">
                <button type="submit" class="shrink-0 bg-red-50 dark:bg-red-900/20 text-red-600 dark:text-red-400 border border-red-200 dark:border-red-800 rounded-xl px-3 py-2 text-xs font-medium">
                    ریست فعالیت معلمان
                </button>
                <span class="text-[10px] text-zinc-400">
                    <?= $activityResetAt ? 'شمارش از ' . e(gregorianToJalali($activityResetAt, true)) : 'هنوز ریست نشده' ?>
                </span>
            </form>
        </div>

        <div class="px-5 py-5 space-y-3">
            <?php if (!$teachers): ?>
                <p class="text-center text-sm text-zinc-400 py-10"><?= $teachersQ !== '' ? 'موردی با این جستجو یافت نشد.' : 'معلمی ثبت نشده است.' ?></p>
            <?php endif; ?>

            <?php foreach ($teachers as $t): ?>
            <div class="bg-white dark:bg-zinc-800 rounded-2xl border border-zinc-200 dark:border-zinc-700 p-4">
                <div class="flex items-start justify-between">
                    <div class="flex items-center gap-3">
                        <div class="w-10 h-10 rounded-full bg-gradient-to-br from-purple-400 to-violet-600 flex items-center justify-center text-white text-xs font-medium">
                            <?= e(mb_substr($t['full_name'],0,1)) ?>
                        </div>
                        <div>
                            <h3 class="text-sm font-medium text-zinc-900 dark:text-white"><?= e($t['full_name']) ?></h3>
                            <p class="text-[11px] text-zinc-500 dark:text-zinc-400"><?= e($t['specialty'] ?: 'بدون تخصص ثبت‌شده') ?> · <?= (int)$t['class_count'] ?> کلاس</p>
                        </div>
                    </div>
                    <div class="flex items-center gap-1">
                        <button onclick='openEdit(<?= json_encode($t, JSON_UNESCAPED_UNICODE) ?>)' class="w-7 h-7 rounded-lg bg-zinc-100 dark:bg-zinc-700 flex items-center justify-center text-zinc-500">
                            <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"/></svg>
                        </button>
                        <a href="?delete=<?= $t['teacher_id'] ?>" onclick="return confirm('غیرفعال کردن این معلم؟')" class="w-7 h-7 rounded-lg bg-red-50 dark:bg-red-900/20 flex items-center justify-center text-red-500">
                            <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/></svg>
                        </a>
                    </div>
                </div>
                <p class="text-[11px] text-zinc-400 mt-2">نام کاربری: <?= e($t['username']) ?><?= $t['phone'] ? ' · ' . e($t['phone']) : '' ?></p>
                <div class="flex items-center gap-3 mt-2">
                    <a href="classes.php?teacher_id=<?= (int)$t['teacher_id'] ?>" class="inline-flex items-center gap-1 text-[11px] text-blue-500">
                        کارتابل این معلم (کلاس‌ها) ←
                    </a>
                    <a href="impersonate_teacher.php?teacher_id=<?= (int)$t['teacher_id'] ?>" class="inline-flex items-center gap-1 text-[11px] text-violet-500">
                        ورود به پنل معلم ←
                    </a>
                </div>
                <?php if ($sortBy === 'last_seen'): ?>
                <p class="text-[10px] text-zinc-400 mt-1">آخرین بازدید: <?= !empty($t['last_seen']) ? gregorianToJalali($t['last_seen'], true) : 'بدون بازدید' ?></p>
                <?php elseif ($sortBy === 'activity'): ?>
                <p class="text-[10px] text-zinc-400 mt-1">
                    میانگین فعالیت: <span class="font-medium text-zinc-600 dark:text-zinc-300"><?= number_format((float)$t['avg_eval_per_class'], 1) ?></span> ارزشیابی به ازای هر کلاس
                    <span class="text-zinc-300 dark:text-zinc-600">·</span>
                    مجموع <?= (int)$t['eval_count'] ?> ارزشیابی در <?= (int)$t['class_count'] ?> کلاس
                </p>
                <?php endif; ?>
            </div>
            <?php endforeach; ?>
        </div>
    </div>

    <!-- مودال ایجاد/ویرایش معلم -->
    <div id="teacherModal" class="hidden fixed inset-0 bg-black/50 z-50 flex items-end sm:items-center justify-center">
        <div class="bg-white dark:bg-zinc-900 w-full max-w-md rounded-t-3xl sm:rounded-3xl p-5 max-h-[90vh] overflow-y-auto">
            <div class="flex items-center justify-between mb-4">
                <h2 id="modalTitle" class="text-sm font-medium text-zinc-900 dark:text-white">معلم جدید</h2>
                <button onclick="closeModal()" class="text-zinc-400">✕</button>
            </div>
            <form method="POST" class="space-y-3">
                <input type="hidden" name="action" value="save_teacher">
                <input type="hidden" name="teacher_id" id="f_tid" value="">
                <input type="hidden" name="user_id" id="f_uid" value="">

                <div>
                    <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">نام و نام خانوادگی</label>
                    <input type="text" name="full_name" id="f_name" required
                        class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                </div>
                <div>
                    <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">نام کاربری ورود</label>
                    <input type="text" name="username" id="f_username" required
                        class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                </div>
                <div>
                    <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">رمز عبور (خالی=بدون تغییر / پیش‌فرض 123456)</label>
                    <input type="text" name="password" id="f_password"
                        class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                </div>
                <div>
                    <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">شماره موبایل</label>
                    <input type="text" name="phone" id="f_phone"
                        class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                </div>
                <div>
                    <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">تخصص</label>
                    <input type="text" name="specialty" id="f_specialty" placeholder="مثلا مدرس کودکان"
                        class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                </div>

                <!-- شماره‌های دفترچه تلفن معلمان -->
                <div class="pt-2 border-t border-zinc-200 dark:border-zinc-700">
                    <p class="text-[11px] text-zinc-400 mb-2">شماره‌های دفترچه تلفن معلمان</p>
                </div>
                <div class="grid grid-cols-2 gap-2">
                    <div>
                        <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">شماره پدر</label>
                        <input type="text" name="father_phone" id="f_father_phone" dir="ltr"
                            class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                    </div>
                    <div>
                        <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">شماره مادر</label>
                        <input type="text" name="mother_phone" id="f_mother_phone" dir="ltr"
                            class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                    </div>
                </div>
                <div class="grid grid-cols-2 gap-2">
                    <div>
                        <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">شماره تماس دوم</label>
                        <input type="text" name="phone2" id="f_phone2" dir="ltr"
                            class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                    </div>
                    <div>
                        <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">شماره تماس سوم</label>
                        <input type="text" name="phone3" id="f_phone3" dir="ltr"
                            class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                    </div>
                </div>

                <button type="submit" class="w-full bg-zinc-900 dark:bg-white text-white dark:text-zinc-900 rounded-xl py-3 text-sm font-medium mt-2">ذخیره</button>
            </form>
        </div>
    </div>

    <?= theme_toggle_script() ?>
    <script>
        function closeModal() {
            document.getElementById('teacherModal').classList.add('hidden');
            document.getElementById('modalTitle').textContent = 'معلم جدید';
            document.querySelector('#teacherModal form').reset();
            document.getElementById('f_tid').value = '';
            document.getElementById('f_uid').value = '';
        }
        function openEdit(t) {
            document.getElementById('modalTitle').textContent = 'ویرایش معلم';
            document.getElementById('f_tid').value = t.teacher_id;
            document.getElementById('f_uid').value = t.user_id;
            document.getElementById('f_name').value = t.full_name;
            document.getElementById('f_username').value = t.username;
            document.getElementById('f_phone').value = t.phone || '';
            document.getElementById('f_specialty').value = t.specialty || '';
            document.getElementById('f_father_phone').value = t.father_phone || '';
            document.getElementById('f_mother_phone').value = t.mother_phone || '';
            document.getElementById('f_phone2').value = t.phone2 || '';
            document.getElementById('f_phone3').value = t.phone3 || '';
            document.getElementById('teacherModal').classList.remove('hidden');
        }
    </script>
    <script src="../assets/js/date-picker.js?v=1.4"></script>

</body>
</html>