<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/student_avatar.php';
require_role(['admin']);
require_once __DIR__ . '/../includes/SmsProvider.php';

$settings = get_settings();
$appName  = $settings['app_name'] ?? 'آموزشگاه زبان';
$user     = current_user();

$flash = ''; $errors = [];
$classFlash = ''; $classErrors = [];
$studentFlash = ''; $studentErrors = [];

// =====================================================
// همه‌ی شماره‌های ولی (پدر/مادر) دانش‌آموزانِ فعال — یک شماره تکراری
// (مثلاً چند فرزند با یک ولی مشترک) فقط یک‌بار پیامک می‌گیرد.
// =====================================================
$rows = $pdo->query("
    SELECT DISTINCT u.father_phone, u.mother_phone
    FROM students s
    JOIN student_parent sp ON sp.student_id = s.id
    JOIN users u ON u.id = sp.parent_user_id
    WHERE s.is_active = 1
")->fetchAll();

$allParentPhones = [];
foreach ($rows as $r) {
    if (!empty($r['father_phone'])) $allParentPhones[$r['father_phone']] = true;
    if (!empty($r['mother_phone'])) $allParentPhones[$r['mother_phone']] = true;
}
$allParentPhones = array_keys($allParentPhones);
$totalParents = count($allParentPhones);

// =====================================================
// لیست کلاس‌های فعال (برای ارسال پیامک به اولیای یک کلاس خاص)
// =====================================================
$classes = $pdo->query("SELECT id, name FROM classes WHERE is_active=1 ORDER BY name")->fetchAll();
$selectedClassId = (int)($_POST['class_id'] ?? ($_GET['class_id'] ?? 0));

// شماره‌های ولی برای کلاس انتخاب‌شده (برای نمایش تعداد در فرم)
$classParentPhones = [];
if ($selectedClassId) {
    $stmt = $pdo->prepare("
        SELECT DISTINCT u.father_phone, u.mother_phone
        FROM class_students cs
        JOIN students s ON s.id = cs.student_id
        JOIN student_parent sp ON sp.student_id = s.id
        JOIN users u ON u.id = sp.parent_user_id
        WHERE cs.class_id = ? AND cs.is_active = 1 AND s.is_active = 1
    ");
    $stmt->execute([$selectedClassId]);
    $classRows = $stmt->fetchAll();
    foreach ($classRows as $r) {
        if (!empty($r['father_phone'])) $classParentPhones[$r['father_phone']] = true;
        if (!empty($r['mother_phone'])) $classParentPhones[$r['mother_phone']] = true;
    }
    $classParentPhones = array_keys($classParentPhones);
}
$totalClassParents = count($classParentPhones);

// =====================================================
// لیست دانش‌آموزان فعال (برای جستجو و ارسال پیامک به شماره‌های یک دانش‌آموز خاص)
// =====================================================
$allStudents = $pdo->query("
    SELECT id, full_name, avatar, phone
    FROM students
    WHERE is_active = 1
    ORDER BY full_name
")->fetchAll();

$selectedStudentId = (int)($_POST['student_id'] ?? ($_GET['student_id'] ?? 0));

// شماره‌های قابل انتخاب برای یک دانش‌آموز: خودِ دانش‌آموز + هر ولیِ متصل
// (هر شماره با یک کلید یکتا شناسایی می‌شود تا در فرم به‌عنوان چک‌باکس جدا نمایش داده شود)
function get_student_numbers(PDO $pdo, int $studentId, array $studentRow): array {
    $numbers = [];
    if (!empty($studentRow['phone'])) {
        $numbers[] = [
            'key'   => 'student',
            'label' => 'خودِ دانش‌آموز',
            'phone' => $studentRow['phone'],
        ];
    }

    $stmt = $pdo->prepare("
        SELECT u.id AS parent_user_id, u.full_name, u.father_phone, u.mother_phone, sp.relation
        FROM student_parent sp
        JOIN users u ON u.id = sp.parent_user_id
        WHERE sp.student_id = ?
    ");
    $stmt->execute([$studentId]);
    foreach ($stmt->fetchAll() as $p) {
        if (!empty($p['father_phone'])) {
            $numbers[] = [
                'key'   => 'parent_father_' . $p['parent_user_id'],
                'label' => e($p['full_name']) . ' — پدر (' . ($p['relation'] ?: 'ولی') . ')',
                'phone' => $p['father_phone'],
            ];
        }
        if (!empty($p['mother_phone'])) {
            $numbers[] = [
                'key'   => 'parent_mother_' . $p['parent_user_id'],
                'label' => e($p['full_name']) . ' — مادر (' . ($p['relation'] ?: 'ولی') . ')',
                'phone' => $p['mother_phone'],
            ];
        }
    }
    return $numbers;
}

$studentNumbers = [];
$selectedStudentRow = null;
if ($selectedStudentId) {
    foreach ($allStudents as $s) {
        if ((int)$s['id'] === $selectedStudentId) { $selectedStudentRow = $s; break; }
    }
    if ($selectedStudentRow) {
        $studentNumbers = get_student_numbers($pdo, $selectedStudentId, $selectedStudentRow);
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'send_broadcast') {
    $text = trim($_POST['message'] ?? '');
    if ($text === '') {
        $errors[] = 'متن پیامک نمی‌تواند خالی باشد.';
    } elseif (mb_strlen($text) > 900) {
        $errors[] = 'متن پیامک بیش از حد طولانی است.';
    }

    if (!$errors) {
        $sms = new SmsProvider($pdo, $settings);
        $sentCount = 0;
        foreach ($allParentPhones as $phone) {
            $sms->sendFreeTextSms($phone, $text, 'parent_broadcast');
            $sentCount++;
        }
        $flash = 'پیامک برای ' . number_format($sentCount) . ' شماره از اولیا ارسال شد.';
    }
}

// =====================================================
// ارسال پیامک به اولیای دانش‌آموزانِ یک کلاس خاص
// =====================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'send_class_broadcast') {
    $classText = trim($_POST['class_message'] ?? '');
    $postedClassId = (int)($_POST['class_id'] ?? 0);

    if (!$postedClassId) {
        $classErrors[] = 'لطفاً یک کلاس را انتخاب کنید.';
    }
    if ($classText === '') {
        $classErrors[] = 'متن پیامک نمی‌تواند خالی باشد.';
    } elseif (mb_strlen($classText) > 900) {
        $classErrors[] = 'متن پیامک بیش از حد طولانی است.';
    }

    if (!$classErrors) {
        $stmt = $pdo->prepare("SELECT name FROM classes WHERE id=?");
        $stmt->execute([$postedClassId]);
        $classRow = $stmt->fetch();

        if (!$classRow) {
            $classErrors[] = 'کلاس مورد نظر یافت نشد.';
        } else {
            $stmt = $pdo->prepare("
                SELECT DISTINCT u.father_phone, u.mother_phone
                FROM class_students cs
                JOIN students s ON s.id = cs.student_id
                JOIN student_parent sp ON sp.student_id = s.id
                JOIN users u ON u.id = sp.parent_user_id
                WHERE cs.class_id = ? AND cs.is_active = 1 AND s.is_active = 1
            ");
            $stmt->execute([$postedClassId]);
            $phonesToSend = [];
            foreach ($stmt->fetchAll() as $r) {
                if (!empty($r['father_phone'])) $phonesToSend[$r['father_phone']] = true;
                if (!empty($r['mother_phone'])) $phonesToSend[$r['mother_phone']] = true;
            }
            $phonesToSend = array_keys($phonesToSend);

            if (!$phonesToSend) {
                $classErrors[] = 'برای این کلاس هیچ شماره‌ی ولیِ فعالی یافت نشد.';
            } else {
                $sms = new SmsProvider($pdo, $settings);
                $sentCount = 0;
                foreach ($phonesToSend as $phone) {
                    $sms->sendFreeTextSms($phone, $classText, 'parent_class_broadcast');
                    $sentCount++;
                }
                $classFlash = 'پیامک برای ' . number_format($sentCount) . ' شماره از اولیای کلاس «' . $classRow['name'] . '» ارسال شد.';
            }
        }
        // نگه‌داشتن کلاس انتخاب‌شده برای نمایش مجدد فرم
        $selectedClassId = $postedClassId;
    }
}

// =====================================================
// ارسال پیامک به شماره‌های انتخاب‌شده‌ی یک دانش‌آموز خاص
// (دانش‌آموز و/یا هر یک از اولیای متصل به او)
// =====================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'send_student_sms') {
    $postedStudentId = (int)($_POST['student_id'] ?? 0);
    $studentText     = trim($_POST['student_message'] ?? '');
    $selectedPhones  = $_POST['recipient_phones'] ?? [];

    $studentRow = null;
    foreach ($allStudents as $s) {
        if ((int)$s['id'] === $postedStudentId) { $studentRow = $s; break; }
    }

    if (!$studentRow) {
        $studentErrors[] = 'دانش‌آموز انتخاب‌شده معتبر نیست.';
    }
    if (!is_array($selectedPhones) || count($selectedPhones) === 0) {
        $studentErrors[] = 'حداقل یک شماره را برای ارسال انتخاب کنید.';
    }
    if ($studentText === '') {
        $studentErrors[] = 'متن پیامک نمی‌تواند خالی باشد.';
    } elseif (mb_strlen($studentText) > 900) {
        $studentErrors[] = 'متن پیامک بیش از حد طولانی است.';
    }

    if (!$studentErrors) {
        // اعتبارسنجی شماره‌های ارسالی در برابر شماره‌های واقعیِ همین دانش‌آموز
        // تا کاربر نتواند شماره‌ی دلخواه/جعلی از طریق فرم ارسال کند.
        $validNumbers = [];
        foreach (get_student_numbers($pdo, $postedStudentId, $studentRow) as $n) {
            $validNumbers[$n['key']] = $n['phone'];
        }

        $phonesToSend = [];
        foreach ($selectedPhones as $key) {
            if (isset($validNumbers[$key])) {
                $phonesToSend[$validNumbers[$key]] = true;
            }
        }
        $phonesToSend = array_keys($phonesToSend);

        if (!$phonesToSend) {
            $studentErrors[] = 'شماره‌های انتخاب‌شده معتبر نیستند.';
        } else {
            $sms = new SmsProvider($pdo, $settings);
            $sentCount = 0;
            foreach ($phonesToSend as $phone) {
                $sms->sendFreeTextSms($phone, $studentText, 'student_direct');
                $sentCount++;
            }
            $studentFlash = 'پیامک برای ' . number_format($sentCount) . ' شماره از «' . e($studentRow['full_name']) . '» و/یا اولیای او ارسال شد.';
        }
    }

    // نگه‌داشتن دانش‌آموز انتخاب‌شده برای نمایش مجدد فرم، با بازخوانیِ شماره‌ها برای رندر
    $selectedStudentId = $postedStudentId;
    $selectedStudentRow = $studentRow;
    $studentNumbers = $studentRow ? get_student_numbers($pdo, $postedStudentId, $studentRow) : [];
}
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" class="<?= html_theme_class() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>پیامک به همه اولیا | <?= e($appName) ?></title>
    <link rel="manifest" href="<?= BASE_URL ?>/manifest.php">
    <meta name="theme-color" content="#18181b">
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
            <h1 class="text-white text-base font-medium flex-1">پیامک به اولیا</h1>
        </header>

        <?php if ($flash): ?>
        <div class="mx-5 mt-4 bg-green-50 dark:bg-green-900/20 text-green-600 dark:text-green-400 text-xs rounded-xl px-4 py-3"><?= e($flash) ?></div>
        <?php endif; ?>
        <?php if ($errors): ?>
        <div class="mx-5 mt-4 bg-red-50 dark:bg-red-900/20 text-red-600 dark:text-red-400 text-xs rounded-xl px-4 py-3"><?= e(implode(' ', $errors)) ?></div>
        <?php endif; ?>

        <div class="px-5 pt-5">
            <div class="bg-blue-50 dark:bg-blue-900/20 text-blue-600 dark:text-blue-400 text-xs rounded-xl px-4 py-3 mb-4">
                این پیامک برای <strong><?= number_format($totalParents) ?></strong> شماره‌ی متعلق به اولیای دانش‌آموزان فعال ارسال می‌شود.
            </div>

            <?php if (empty($settings['sms_enabled'])): ?>
            <div class="bg-amber-50 dark:bg-amber-900/20 text-amber-600 dark:text-amber-400 text-xs rounded-xl px-4 py-3 mb-4">
                سرویس پیامکی در تنظیمات فعال نیست؛ پیام‌ها فقط در سوابق پیامک ثبت می‌شوند و واقعاً ارسال نمی‌شوند.
            </div>
            <?php endif; ?>

            <form method="POST" onsubmit="return confirm('این پیام برای ' + <?= (int)$totalParents ?> + ' شماره ارسال می‌شود. مطمئنید؟');">
                <input type="hidden" name="action" value="send_broadcast">
                <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">متن پیامک</label>
                <textarea name="message" rows="6" required maxlength="900" placeholder="متن پیام خود را بنویسید..."
                    class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-3 text-sm text-zinc-900 dark:text-white outline-none resize-none"><?= isset($_POST['message']) ? e($_POST['message']) : '' ?></textarea>
                <button type="submit" class="w-full bg-zinc-900 dark:bg-white text-white dark:text-zinc-900 rounded-xl py-3 text-sm font-medium mt-4">ارسال پیامک به همه‌ی اولیا</button>
            </form>
        </div>

        <!-- =====================================================
             ارسال پیامک به اولیای یک کلاس خاص
        ====================================================== -->
        <div class="px-5 pt-8">
            <div class="flex items-center gap-2 mb-4">
                <div class="h-px flex-1 bg-zinc-200 dark:bg-zinc-800"></div>
                <span class="text-[11px] text-zinc-400 dark:text-zinc-500">یا ارسال به یک کلاس مشخص</span>
                <div class="h-px flex-1 bg-zinc-200 dark:bg-zinc-800"></div>
            </div>

            <?php if ($classFlash): ?>
            <div class="bg-green-50 dark:bg-green-900/20 text-green-600 dark:text-green-400 text-xs rounded-xl px-4 py-3 mb-4"><?= e($classFlash) ?></div>
            <?php endif; ?>
            <?php if ($classErrors): ?>
            <div class="bg-red-50 dark:bg-red-900/20 text-red-600 dark:text-red-400 text-xs rounded-xl px-4 py-3 mb-4"><?= e(implode(' ', $classErrors)) ?></div>
            <?php endif; ?>

            <?php if (!$classes): ?>
            <div class="bg-zinc-50 dark:bg-zinc-800 text-zinc-500 dark:text-zinc-400 text-xs rounded-xl px-4 py-3">
                هیچ کلاس فعالی یافت نشد.
            </div>
            <?php else: ?>

            <!-- انتخاب کلاس: با تغییر، صفحه با GET رفرش می‌شود تا تعداد اولیای آن کلاس نمایش داده شود -->
            <form method="GET" id="classPickForm">
                <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">انتخاب کلاس</label>
                <select name="class_id" id="classSelect" required
                    onchange="document.getElementById('classPickForm').submit();"
                    class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-3 text-sm text-zinc-900 dark:text-white outline-none mb-4">
                    <option value="">— انتخاب کنید —</option>
                    <?php foreach ($classes as $c): ?>
                    <option value="<?= (int)$c['id'] ?>" <?= $selectedClassId === (int)$c['id'] ? 'selected' : '' ?>>
                        <?= e($c['name']) ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </form>

            <form method="POST" id="classSmsForm" onsubmit="return confirm('این پیام برای اولیای کلاس انتخاب‌شده ارسال می‌شود. مطمئنید؟');">
                <input type="hidden" name="action" value="send_class_broadcast">
                <input type="hidden" name="class_id" value="<?= (int)$selectedClassId ?>">

                <?php if ($selectedClassId): ?>
                <div class="bg-blue-50 dark:bg-blue-900/20 text-blue-600 dark:text-blue-400 text-xs rounded-xl px-4 py-3 mb-4">
                    این پیامک برای <strong><?= number_format($totalClassParents) ?></strong> شماره‌ی متعلق به اولیای دانش‌آموزانِ فعال این کلاس ارسال می‌شود.
                </div>

                <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">متن پیامک</label>
                <textarea name="class_message" rows="6" required maxlength="900" placeholder="متن پیام خود را بنویسید..."
                    class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-3 text-sm text-zinc-900 dark:text-white outline-none resize-none"><?= isset($_POST['class_message']) ? e($_POST['class_message']) : '' ?></textarea>
                <button type="submit" name="__send" value="1" <?= $totalClassParents === 0 ? 'disabled' : '' ?>
                    class="w-full bg-zinc-900 dark:bg-white text-white dark:text-zinc-900 rounded-xl py-3 text-sm font-medium mt-4 disabled:opacity-40">
                    ارسال پیامک به اولیای این کلاس
                </button>
                <?php endif; ?>
            </form>

            <?php endif; ?>
        </div>

        <!-- =====================================================
             ارسال پیامک به شماره‌های یک دانش‌آموز خاص (خودش و/یا اولیایش)
        ====================================================== -->
        <div class="px-5 pt-8">
            <div class="flex items-center gap-2 mb-4">
                <div class="h-px flex-1 bg-zinc-200 dark:bg-zinc-800"></div>
                <span class="text-[11px] text-zinc-400 dark:text-zinc-500">یا ارسال به یک دانش‌آموز مشخص</span>
                <div class="h-px flex-1 bg-zinc-200 dark:bg-zinc-800"></div>
            </div>

            <?php if ($studentFlash): ?>
            <div class="bg-green-50 dark:bg-green-900/20 text-green-600 dark:text-green-400 text-xs rounded-xl px-4 py-3 mb-4"><?= e($studentFlash) ?></div>
            <?php endif; ?>
            <?php if ($studentErrors): ?>
            <div class="bg-red-50 dark:bg-red-900/20 text-red-600 dark:text-red-400 text-xs rounded-xl px-4 py-3 mb-4"><?= e(implode(' ', $studentErrors)) ?></div>
            <?php endif; ?>

            <?php if (empty($settings['sms_enabled'])): ?>
            <div class="bg-amber-50 dark:bg-amber-900/20 text-amber-600 dark:text-amber-400 text-xs rounded-xl px-4 py-3 mb-4">
                سرویس پیامکی در تنظیمات فعال نیست؛ پیام فقط در سوابق پیامک ثبت می‌شود و واقعاً ارسال نمی‌شود.
            </div>
            <?php endif; ?>

            <!-- انتخاب دانش‌آموز: با تغییر، صفحه با GET رفرش می‌شود تا شماره‌های او نمایش داده شود -->
            <form method="GET" id="studentPickForm">
                <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">جستجوی دانش‌آموز</label>
                <input type="text" id="studentSearchBox" placeholder="جستجوی نام دانش‌آموز..." autocomplete="off"
                    class="w-full bg-zinc-100 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none mb-2">

                <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">دانش‌آموز</label>
                <select name="student_id" id="studentSelect" required
                    onchange="document.getElementById('studentPickForm').submit();"
                    class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none mb-4">
                    <option value="">— انتخاب کنید —</option>
                    <?php foreach ($allStudents as $s): ?>
                    <option value="<?= (int)$s['id'] ?>" <?= $selectedStudentId === (int)$s['id'] ? 'selected' : '' ?>>
                        <?= e($s['full_name']) ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </form>

            <?php if ($selectedStudentRow): ?>
            <p class="mb-4 text-sm text-zinc-700 dark:text-zinc-200"><?= student_identity_html($selectedStudentRow['avatar'] ?? null, $selectedStudentRow['full_name'], 'sm') ?></p>
            <?php endif; ?>

            <?php if ($selectedStudentId && $selectedStudentRow): ?>
                <?php if (!$studentNumbers): ?>
                <div class="bg-zinc-50 dark:bg-zinc-800 text-zinc-500 dark:text-zinc-400 text-xs rounded-xl px-4 py-3">
                    برای «<?= e($selectedStudentRow['full_name']) ?>» هیچ شماره‌ای (نه خودش و نه اولیایش) ثبت نشده است.
                </div>
                <?php else: ?>
                <form method="POST" onsubmit="return confirm('پیامک برای شماره‌های انتخاب‌شده ارسال می‌شود. مطمئنید؟');">
                    <input type="hidden" name="action" value="send_student_sms">
                    <input type="hidden" name="student_id" value="<?= (int)$selectedStudentId ?>">

                    <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">ارسال به</label>
                    <div class="space-y-2 mb-4">
                        <?php foreach ($studentNumbers as $n): ?>
                        <label class="flex items-center justify-between gap-3 bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-3 cursor-pointer">
                            <span class="flex items-center gap-2">
                                <input type="checkbox" name="recipient_phones[]" value="<?= e($n['key']) ?>" checked
                                    class="w-4 h-4 accent-zinc-900 dark:accent-white">
                                <span class="text-sm text-zinc-900 dark:text-white"><?= $n['label'] ?></span>
                            </span>
                            <span class="text-xs text-zinc-400 dark:text-zinc-500 font-mono" dir="ltr"><?= e($n['phone']) ?></span>
                        </label>
                        <?php endforeach; ?>
                    </div>

                    <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">متن پیامک</label>
                    <textarea name="student_message" rows="6" required maxlength="900" placeholder="متن پیام خود را بنویسید..."
                        class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-3 text-sm text-zinc-900 dark:text-white outline-none resize-none"><?= (isset($_POST['student_message']) && ($_POST['action'] ?? '') === 'send_student_sms') ? e($_POST['student_message']) : '' ?></textarea>

                    <button type="submit" class="w-full bg-zinc-900 dark:bg-white text-white dark:text-zinc-900 rounded-xl py-3 text-sm font-medium mt-4">ارسال پیامک به شماره‌های انتخاب‌شده</button>
                </form>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>

    <script>
        var studentSearchBox = document.getElementById('studentSearchBox');
        var studentSelect = document.getElementById('studentSelect');
        if (studentSearchBox && studentSelect) {
            studentSearchBox.addEventListener('input', function () {
                var q = this.value.trim().toLowerCase();
                Array.from(studentSelect.options).forEach(function (opt) {
                    if (opt.value === '') { opt.hidden = false; return; }
                    opt.hidden = !opt.text.toLowerCase().includes(q);
                });
            });
        }
    </script>
</body>
</html>
