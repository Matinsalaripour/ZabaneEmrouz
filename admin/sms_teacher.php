<?php
require_once __DIR__ . '/../config.php';
require_role(['admin']);
require_once __DIR__ . '/../includes/SmsProvider.php';

$settings = get_settings();
$appName  = $settings['app_name'] ?? 'آموزشگاه زبان';
$user     = current_user();

$flash = ''; $errors = [];

$teachers = $pdo->query("
    SELECT t.id, u.full_name, u.phone
    FROM teachers t
    JOIN users u ON u.id = t.user_id
    WHERE u.is_active = 1
    ORDER BY u.full_name
")->fetchAll();

$teachersWithPhone = array_values(array_filter($teachers, fn($t) => !empty($t['phone'])));
$totalTeachersWithPhone = count($teachersWithPhone);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'send_teacher_sms') {
    $teacherId = (int)($_POST['teacher_id'] ?? 0);
    $text      = trim($_POST['message'] ?? '');

    $teacherRow = null;
    foreach ($teachers as $t) {
        if ((int)$t['id'] === $teacherId) { $teacherRow = $t; break; }
    }

    if (!$teacherRow) {
        $errors[] = 'معلم انتخاب‌شده معتبر نیست.';
    } elseif (empty($teacherRow['phone'])) {
        $errors[] = 'برای این معلم شماره موبایلی ثبت نشده است.';
    } elseif ($text === '') {
        $errors[] = 'متن پیامک نمی‌تواند خالی باشد.';
    } elseif (mb_strlen($text) > 900) {
        $errors[] = 'متن پیامک بیش از حد طولانی است.';
    }

    if (!$errors) {
        $sms = new SmsProvider($pdo, $settings);
        $sms->sendFreeTextSms($teacherRow['phone'], $text, 'teacher_message');
        $flash = 'پیامک برای ' . e($teacherRow['full_name']) . ' ارسال شد.';
    }
}

// =====================================================
// ارسال یک پیامک برای همه‌ی معلمان فعال، یک‌جا (مثل «پیامک به همه اولیا»)
// =====================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'send_all_teachers_sms') {
    $text = trim($_POST['message_all'] ?? '');

    if ($totalTeachersWithPhone === 0) {
        $errors[] = 'هیچ معلمی با شماره موبایل ثبت‌شده وجود ندارد.';
    } elseif ($text === '') {
        $errors[] = 'متن پیامک نمی‌تواند خالی باشد.';
    } elseif (mb_strlen($text) > 900) {
        $errors[] = 'متن پیامک بیش از حد طولانی است.';
    }

    if (!$errors) {
        $sms = new SmsProvider($pdo, $settings);
        $sentCount = 0;
        foreach ($teachersWithPhone as $t) {
            $sms->sendFreeTextSms($t['phone'], $text, 'teacher_broadcast');
            $sentCount++;
        }
        $flash = 'پیامک برای ' . number_format($sentCount) . ' معلم ارسال شد.';
    }
}
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" class="<?= html_theme_class() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>پیامک به معلمان | <?= e($appName) ?></title>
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
            <h1 class="text-white text-base font-medium flex-1">پیامک به معلمان</h1>
        </header>

        <?php if ($flash): ?>
        <div class="mx-5 mt-4 bg-green-50 dark:bg-green-900/20 text-green-600 dark:text-green-400 text-xs rounded-xl px-4 py-3"><?= e($flash) ?></div>
        <?php endif; ?>
        <?php if ($errors): ?>
        <div class="mx-5 mt-4 bg-red-50 dark:bg-red-900/20 text-red-600 dark:text-red-400 text-xs rounded-xl px-4 py-3"><?= e(implode(' ', $errors)) ?></div>
        <?php endif; ?>

        <!-- تب: پیامک به یک معلم مشخص یا به همه‌ی معلمان -->
        <div class="px-5 pt-4">
            <div class="flex gap-2 bg-zinc-100 dark:bg-zinc-900 rounded-xl p-1">
                <button type="button" onclick="showTab('single')" id="tabBtnSingle"
                    class="flex-1 text-center text-xs rounded-lg py-2 font-medium transition-colors bg-white dark:bg-zinc-700 text-zinc-900 dark:text-white shadow-sm">
                    به یک معلم
                </button>
                <button type="button" onclick="showTab('all')" id="tabBtnAll"
                    class="flex-1 text-center text-xs rounded-lg py-2 font-medium transition-colors text-zinc-500 dark:text-zinc-400">
                    به همه‌ی معلمان
                </button>
            </div>
        </div>

        <div class="px-5 pt-5" id="tabPanelSingle">
            <?php if (empty($settings['sms_enabled'])): ?>
            <div class="bg-amber-50 dark:bg-amber-900/20 text-amber-600 dark:text-amber-400 text-xs rounded-xl px-4 py-3 mb-4">
                سرویس پیامکی در تنظیمات فعال نیست؛ پیام فقط در سوابق پیامک ثبت می‌شود و واقعاً ارسال نمی‌شود.
            </div>
            <?php endif; ?>

            <form method="POST">
                <input type="hidden" name="action" value="send_teacher_sms">

                <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">جستجوی معلم</label>
                <input type="text" id="teacherSearchBox" placeholder="جستجوی نام معلم..." autocomplete="off"
                    class="w-full bg-zinc-100 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none mb-2">

                <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">معلم</label>
                <select name="teacher_id" id="teacherSelect" required
                    class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none mb-4">
                    <option value="">انتخاب کنید</option>
                    <?php foreach ($teachers as $t): ?>
                    <option value="<?= (int)$t['id'] ?>"><?= e($t['full_name']) ?><?= $t['phone'] ? '' : ' (بدون شماره موبایل)' ?></option>
                    <?php endforeach; ?>
                </select>

                <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">متن پیامک</label>
                <textarea name="message" rows="6" required maxlength="900" placeholder="متن پیام خود را بنویسید..."
                    class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-3 text-sm text-zinc-900 dark:text-white outline-none resize-none"><?= (isset($_POST['message']) && ($_POST['action'] ?? '') === 'send_teacher_sms') ? e($_POST['message']) : '' ?></textarea>

                <button type="submit" class="w-full bg-zinc-900 dark:bg-white text-white dark:text-zinc-900 rounded-xl py-3 text-sm font-medium mt-4">ارسال پیامک</button>
            </form>
        </div>

        <div class="px-5 pt-5 hidden" id="tabPanelAll">
            <div class="bg-blue-50 dark:bg-blue-900/20 text-blue-600 dark:text-blue-400 text-xs rounded-xl px-4 py-3 mb-4">
                این پیامک برای <strong><?= number_format($totalTeachersWithPhone) ?></strong> معلمِ فعال که شماره موبایل ثبت‌شده دارند ارسال می‌شود.
            </div>

            <?php if (empty($settings['sms_enabled'])): ?>
            <div class="bg-amber-50 dark:bg-amber-900/20 text-amber-600 dark:text-amber-400 text-xs rounded-xl px-4 py-3 mb-4">
                سرویس پیامکی در تنظیمات فعال نیست؛ پیام‌ها فقط در سوابق پیامک ثبت می‌شوند و واقعاً ارسال نمی‌شوند.
            </div>
            <?php endif; ?>

            <form method="POST" onsubmit="return confirm('این پیام برای ' + <?= (int)$totalTeachersWithPhone ?> + ' معلم ارسال می‌شود. مطمئنید؟');">
                <input type="hidden" name="action" value="send_all_teachers_sms">
                <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">متن پیامک</label>
                <textarea name="message_all" rows="6" required maxlength="900" placeholder="متن پیام خود را بنویسید..."
                    class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-3 text-sm text-zinc-900 dark:text-white outline-none resize-none"><?= (isset($_POST['message_all']) && ($_POST['action'] ?? '') === 'send_all_teachers_sms') ? e($_POST['message_all']) : '' ?></textarea>

                <button type="submit" class="w-full bg-zinc-900 dark:bg-white text-white dark:text-zinc-900 rounded-xl py-3 text-sm font-medium mt-4">ارسال پیامک به همه‌ی معلمان</button>
            </form>
        </div>
    </div>

    <script>
        var teacherSearchBox = document.getElementById('teacherSearchBox');
        var teacherSelect = document.getElementById('teacherSelect');
        teacherSearchBox.addEventListener('input', function () {
            var q = this.value.trim().toLowerCase();
            Array.from(teacherSelect.options).forEach(function (opt) {
                if (opt.value === '') { opt.hidden = false; return; }
                opt.hidden = !opt.text.toLowerCase().includes(q);
            });
        });

        function showTab(tab) {
            var isSingle = tab === 'single';
            document.getElementById('tabPanelSingle').classList.toggle('hidden', !isSingle);
            document.getElementById('tabPanelAll').classList.toggle('hidden', isSingle);
            document.getElementById('tabBtnSingle').classList.toggle('bg-white', isSingle);
            document.getElementById('tabBtnSingle').classList.toggle('dark:bg-zinc-700', isSingle);
            document.getElementById('tabBtnSingle').classList.toggle('shadow-sm', isSingle);
            document.getElementById('tabBtnSingle').classList.toggle('text-zinc-900', isSingle);
            document.getElementById('tabBtnSingle').classList.toggle('dark:text-white', isSingle);
            document.getElementById('tabBtnSingle').classList.toggle('text-zinc-500', !isSingle);
            document.getElementById('tabBtnSingle').classList.toggle('dark:text-zinc-400', !isSingle);

            document.getElementById('tabBtnAll').classList.toggle('bg-white', !isSingle);
            document.getElementById('tabBtnAll').classList.toggle('dark:bg-zinc-700', !isSingle);
            document.getElementById('tabBtnAll').classList.toggle('shadow-sm', !isSingle);
            document.getElementById('tabBtnAll').classList.toggle('text-zinc-900', !isSingle);
            document.getElementById('tabBtnAll').classList.toggle('dark:text-white', !isSingle);
            document.getElementById('tabBtnAll').classList.toggle('text-zinc-500', isSingle);
            document.getElementById('tabBtnAll').classList.toggle('dark:text-zinc-400', isSingle);
        }

        <?php if (($_POST['action'] ?? '') === 'send_all_teachers_sms'): ?>
        showTab('all');
        <?php endif; ?>
    </script>
</body>
</html>
