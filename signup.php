<?php
// register_parent.php  — در دایرکتوری اصلی (بدون نیاز به لاگین)
require_once __DIR__ . '/config.php';
if (is_shared_student_user()) {
    $_SESSION['shared_student_locked_notice'] = true;
    redirect('parent/dashboard.php');
}

$step   = 'search';   // search | confirm | already_registered | register | done
$errors = [];
$student = null;
$parent  = null;

// ─── مرحله ۱: جستجو با کد ملی ───────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['step'] ?? '') === 'search') {
    $nc = trim($_POST['national_code'] ?? '');

    if (!preg_match('/^\d{10}$/', $nc)) {
        $errors[] = 'کد ملی باید دقیقاً ۱۰ رقم عدد باشد.';
    } else {
        $stmt = $pdo->prepare("SELECT * FROM students WHERE national_code = ? AND is_active = 1 LIMIT 1");
        $stmt->execute([$nc]);
        $student = $stmt->fetch();

        if (!$student) {
            $errors[] = 'دانش‌آموزی با این کد ملی یافت نشد.';
        } else {
            // بررسی اینکه آیا قبلاً ولی دارد
            $stmt2 = $pdo->prepare("SELECT u.* FROM student_parent sp JOIN users u ON u.id = sp.parent_user_id WHERE sp.student_id = ? LIMIT 1");
            $stmt2->execute([$student['id']]);
            $parent = $stmt2->fetch();

            $step = $parent ? 'already_registered' : 'confirm';
        }
    }
}

// ─── مرحله ۲: ثبت حساب ولی ──────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['step'] ?? '') === 'register') {
    $nc             = trim($_POST['national_code'] ?? '');
    $parentName     = trim($_POST['parent_full_name'] ?? '');
    $parentUsername = trim($_POST['parent_username'] ?? '');
    $parentPassword = trim($_POST['parent_password'] ?? '');
    $fatherPhone    = trim($_POST['father_phone'] ?? '');
    $motherPhone    = trim($_POST['mother_phone'] ?? '');

    // بارگذاری مجدد دانش‌آموز
    $stmt = $pdo->prepare("SELECT * FROM students WHERE national_code = ? AND is_active = 1 LIMIT 1");
    $stmt->execute([$nc]);
    $student = $stmt->fetch();

    if (!$student) {
        $errors[] = 'دانش‌آموز یافت نشد. لطفاً دوباره جستجو کنید.';
        $step = 'search';
    } else {
        // بررسی مجدد اینکه آیا قبلاً ولی ثبت شده (جلوگیری از ثبت تکراری / race condition)
        $stmt2 = $pdo->prepare("SELECT u.* FROM student_parent sp JOIN users u ON u.id = sp.parent_user_id WHERE sp.student_id = ? LIMIT 1");
        $stmt2->execute([$student['id']]);
        $parent = $stmt2->fetch();

        if ($parent) {
            $step = 'already_registered';
        } else {
            // Validation
            if ($parentName === '') $errors[] = 'نام ولی الزامی است.';

            if ($parentUsername === '') {
                $errors[] = 'نام کاربری الزامی است.';
            } elseif (!preg_match('/^\d{6,}$/', $parentUsername)) {
                $errors[] = 'نام کاربری باید فقط عدد و حداقل ۶ رقم باشد.';
            }

            if (strlen($parentPassword) < 6) {
                $errors[] = 'رمز عبور باید حداقل ۶ کاراکتر باشد.';
            }
            if ($fatherPhone !== '' && !preg_match('/^\d{7,15}$/', $fatherPhone)) {
                $errors[] = 'شماره تماس پدر باید فقط عدد باشد.';
            }
            if ($motherPhone !== '' && !preg_match('/^\d{7,15}$/', $motherPhone)) {
                $errors[] = 'شماره تماس مادر باید فقط عدد باشد.';
            }

            if (!$errors) {
                try {
                    $pdo->beginTransaction();

                    // بررسی تکراری بودن username
                    $stmt = $pdo->prepare("SELECT id FROM users WHERE username = ?");
                    $stmt->execute([$parentUsername]);
                    $existingUser = $stmt->fetch();

                    if ($existingUser) {
                        // اگر کاربر با این username وجود دارد، فقط اتصال ایجاد می‌کنیم
                        $parentUserId = $existingUser['id'];
                        $pdo->prepare("UPDATE users SET full_name=?, father_phone=?, mother_phone=? WHERE id=?")
                            ->execute([$parentName, $fatherPhone ?: null, $motherPhone ?: null, $parentUserId]);
                    } else {
                        $pdo->prepare("INSERT INTO users (role, full_name, username, password_hash, phone, father_phone, mother_phone) VALUES ('parent',?,?,?,?,?,?)")
                            ->execute([$parentName, $parentUsername, hash_password($parentPassword), $parentUsername, $fatherPhone ?: null, $motherPhone ?: null]);
                        $parentUserId = (int)$pdo->lastInsertId();
                    }

                    // بررسی اتصال تکراری
                    $stmt = $pdo->prepare("SELECT id FROM student_parent WHERE student_id=? AND parent_user_id=?");
                    $stmt->execute([$student['id'], $parentUserId]);
                    if (!$stmt->fetch()) {
                        $pdo->prepare("INSERT INTO student_parent (student_id, parent_user_id) VALUES (?,?)")
                            ->execute([$student['id'], $parentUserId]);
                    }

                    $pdo->commit();
                    $step = 'done';

                } catch (\Exception $e) {
                    $pdo->rollBack();
                    $errors[] = 'خطا در ثبت اطلاعات. لطفاً دوباره تلاش کنید.';
                    $step = 'confirm';
                }
            } else {
                $step = 'confirm';
            }
        }
    }
}

$settings = get_settings();
$appName  = $settings['app_name'] ?? 'آموزشگاه زبان';
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" class="<?= html_theme_class() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>ثبت حساب ولی | <?= e($appName) ?></title>
    <link href="assets/css/style.css" rel="stylesheet">
    <script src="assets/js/tailwind.js"></script>
    <script>tailwind.config = { darkMode: 'class' };</script>
</head>
<body class="bg-zinc-100 dark:bg-zinc-950 min-h-screen flex items-center justify-center p-4">
<div class="w-full max-w-md bg-white dark:bg-zinc-900 rounded-2xl shadow-sm p-6 space-y-5">

    <div class="text-center">
        <h1 class="text-base font-semibold text-zinc-900 dark:text-white"><?= e($appName) ?></h1>
        <p class="text-xs text-zinc-500 dark:text-zinc-400 mt-1">ثبت حساب کاربری ولی دانش‌آموز</p>
    </div>

    <?php if ($errors): ?>
    <div class="bg-red-50 dark:bg-red-900/20 text-red-600 dark:text-red-400 text-xs rounded-xl px-4 py-3 space-y-1">
        <?php foreach ($errors as $e_msg): ?>
        <p><?= e($e_msg) ?></p>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <?php if ($step === 'done'): ?>
    <!-- ─── موفقیت ─── -->
    <div class="text-center space-y-3 py-4">
        <div class="w-14 h-14 rounded-full bg-green-100 dark:bg-green-900/30 flex items-center justify-center mx-auto">
            <svg class="w-7 h-7 text-green-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/>
            </svg>
        </div>
        <p class="text-sm font-medium text-zinc-900 dark:text-white">حساب ولی با موفقیت ایجاد شد.</p>
        <p class="text-xs text-zinc-500 dark:text-zinc-400">اکنون می‌توانید با نام کاربری و رمز عبور خود وارد شوید.</p>
        <a href="index.php" class="inline-block mt-2 bg-zinc-900 dark:bg-white text-white dark:text-zinc-900 rounded-xl px-6 py-2.5 text-sm font-medium">ورود به سیستم</a>
    </div>

    <?php elseif ($step === 'already_registered' && $student): ?>
    <!-- ─── حساب ولی از قبل ساخته شده ─── -->
    <div class="text-center space-y-3 py-4">
        <div class="w-14 h-14 rounded-full bg-amber-100 dark:bg-amber-900/30 flex items-center justify-center mx-auto">
            <svg class="w-7 h-7 text-amber-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/>
            </svg>
        </div>
        <p class="text-sm font-medium text-zinc-900 dark:text-white">حساب ولی برای این دانش‌آموز قبلاً ساخته شده است.</p>
        <p class="text-xs text-zinc-500 dark:text-zinc-400">نیازی به ثبت مجدد نیست. برای ورود از نام کاربری و رمز عبور قبلی استفاده کنید.</p>
        <a href="index.php" class="inline-block mt-2 bg-zinc-900 dark:bg-white text-white dark:text-zinc-900 rounded-xl px-6 py-2.5 text-sm font-medium">ورود به سیستم</a>
    </div>

    <?php elseif ($step === 'confirm' && $student): ?>
    <!-- ─── نمایش اطلاعات دانش‌آموز + فرم ولی ─── -->
    <div class="bg-zinc-50 dark:bg-zinc-800 rounded-xl p-4 space-y-1">
        <p class="text-xs text-zinc-500 dark:text-zinc-400">دانش‌آموز یافت شد:</p>
        <p class="text-sm font-medium text-zinc-900 dark:text-white"><?= e($student['full_name']) ?></p>
        <?php if ($student['birth_date']): ?>
        <p class="text-xs text-zinc-500">تاریخ تولد: <?= e(gregorianToJalali($student['birth_date'])) ?></p>
        <?php endif; ?>
    </div>

    <form method="POST" class="space-y-3">
        <input type="hidden" name="step" value="register">
        <input type="hidden" name="national_code" value="<?= e($student['national_code']) ?>">

        <div>
            <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">نام و نام خانوادگی ولی *</label>
            <input type="text" name="parent_full_name" required value="<?= e($_POST['parent_full_name'] ?? '') ?>"
                class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none focus:border-zinc-400">
        </div>
        <div>
            <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">نام کاربری (عدد، حداقل ۶ رقم) *</label>
            <input type="text" name="parent_username" required minlength="6" inputmode="numeric"
                value="<?= e($_POST['parent_username'] ?? '') ?>"
                placeholder="مثال: 123456"
                class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none focus:border-zinc-400 font-mono">
        </div>
        <div>
            <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">رمز عبور * (حداقل ۶ کاراکتر)</label>
            <input type="password" name="parent_password" required minlength="6" maxlength="32"
                class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none focus:border-zinc-400">
        </div>
        <div>
            <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">شماره تماس پدر</label>
            <input type="text" name="father_phone" inputmode="numeric"
                value="<?= e($_POST['father_phone'] ?? '') ?>"
                class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none focus:border-zinc-400 font-mono">
        </div>
        <div>
            <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">شماره تماس مادر</label>
            <input type="text" name="mother_phone" inputmode="numeric"
                value="<?= e($_POST['mother_phone'] ?? '') ?>"
                class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none focus:border-zinc-400 font-mono">
        </div>

        <div class="flex gap-2 pt-1">
            <a href="signup.php" class="flex-1 text-center border border-zinc-200 dark:border-zinc-700 text-zinc-600 dark:text-zinc-300 rounded-xl py-2.5 text-sm">بازگشت</a>
            <button type="submit" class="flex-1 bg-zinc-900 dark:bg-white text-white dark:text-zinc-900 rounded-xl py-2.5 text-sm font-medium">ثبت حساب ولی</button>
        </div>
    </form>

    <?php else: ?>
    <!-- ─── مرحله اول: جستجو با کد ملی ─── -->
    <form method="POST" class="space-y-4">
        <input type="hidden" name="step" value="search">
        <div>
            <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">کد ملی دانش‌آموز *</label>
            <input type="text" name="national_code" required maxlength="10" inputmode="numeric"
                value="<?= e($_POST['national_code'] ?? '') ?>"
                placeholder="۱۰ رقم کد ملی"
                class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none focus:border-zinc-400 font-mono text-center tracking-widest">
        </div>
        <button type="submit" class="w-full bg-zinc-900 dark:bg-white text-white dark:text-zinc-900 rounded-xl py-3 text-sm font-medium">جستجو</button>
    </form>
    <?php endif; ?>

</div>
</body>
</html>