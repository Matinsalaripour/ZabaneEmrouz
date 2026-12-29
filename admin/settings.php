<?php
require_once __DIR__ . '/../config.php';
require_role(['admin']);

$flash = ''; $errors = [];
$settings = get_settings();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $appName        = trim($_POST['app_name'] ?? '');
    $smsProvider    = trim($_POST['sms_provider'] ?? '');
    $smsApiKey      = trim($_POST['sms_api_key'] ?? '');
    $smsLine        = trim($_POST['sms_line_number'] ?? '');
    $smsAbsPattern  = trim($_POST['sms_absence_pattern_id'] ?? '');
    $smsLatePattern = trim($_POST['sms_lateness_pattern_id'] ?? '');
    $smsEnabled     = isset($_POST['sms_enabled']) ? 1 : 0;
    $adminPhone     = trim($_POST['admin_phone'] ?? '');
    $zarinpalMerchantId = trim($_POST['zarinpal_merchant_id'] ?? '');
    $zarinpalSandbox    = isset($_POST['zarinpal_sandbox']) ? 1 : 0;

    if ($appName === '') {
        $errors[] = 'نام اپلیکیشن نمی‌تواند خالی باشد.';
    }
    if ($adminPhone !== '' && !preg_match('/^09\d{9}$/', $adminPhone)) {
        $errors[] = 'شماره موبایل مدیر باید به فرمت 09xxxxxxxxx باشد.';
    }
    if ($zarinpalMerchantId !== '' && !preg_match('/^[a-f0-9\-]{36}$/i', $zarinpalMerchantId)) {
        $errors[] = 'کد Merchant ID زرین‌پال معتبر نیست (باید ۳۶ کاراکتر باشد).';
    }

    $logoPath = $settings['app_logo'] ?? null;

    // آپلود لوگوی جدید (اختیاری)
    if (!empty($_FILES['app_logo']['name']) && $_FILES['app_logo']['error'] === UPLOAD_ERR_OK) {
        $allowed = ['image/png','image/jpeg','image/webp','image/svg+xml'];
        $mime = mime_content_type($_FILES['app_logo']['tmp_name']);
        if (!in_array($mime, $allowed, true)) {
            $errors[] = 'فرمت تصویر لوگو باید PNG, JPG, WEBP یا SVG باشد.';
        } else {
            $ext = pathinfo($_FILES['app_logo']['name'], PATHINFO_EXTENSION);
            $newName = 'logo_' . time() . '.' . $ext;
            $destDir = __DIR__ . '/../assets/uploads/';
            if (!is_dir($destDir)) { mkdir($destDir, 0755, true); }
            if (move_uploaded_file($_FILES['app_logo']['tmp_name'], $destDir . $newName)) {
                $logoPath = 'assets/uploads/' . $newName;
            } else {
                $errors[] = 'خطا در آپلود فایل لوگو.';
            }
        }
    }

    if (!$errors) {
        if (!empty($settings['id'])) {
            $stmt = $pdo->prepare("
                UPDATE app_settings SET app_name=?, app_logo=?, sms_provider=?, sms_api_key=?,
                    sms_line_number=?, sms_absence_pattern_id=?, sms_lateness_pattern_id=?, sms_enabled=?,
                    admin_phone=?, zarinpal_merchant_id=?, zarinpal_sandbox=?
                WHERE id=?
            ");
            $stmt->execute([$appName, $logoPath, $smsProvider, $smsApiKey, $smsLine, $smsAbsPattern, $smsLatePattern, $smsEnabled, $adminPhone ?: null, $zarinpalMerchantId ?: null, $zarinpalSandbox, $settings['id']]);
        } else {
            $stmt = $pdo->prepare("
                INSERT INTO app_settings (app_name, app_logo, sms_provider, sms_api_key, sms_line_number, sms_absence_pattern_id, sms_lateness_pattern_id, sms_enabled, admin_phone, zarinpal_merchant_id, zarinpal_sandbox)
                VALUES (?,?,?,?,?,?,?,?,?,?,?)
            ");
            $stmt->execute([$appName, $logoPath, $smsProvider, $smsApiKey, $smsLine, $smsAbsPattern, $smsLatePattern, $smsEnabled, $adminPhone ?: null, $zarinpalMerchantId ?: null, $zarinpalSandbox]);
        }
        clear_settings_cache();
        $settings = get_settings();
        $flash = 'تنظیمات با موفقیت ذخیره شد.';
    }
}

$appName = $settings['app_name'] ?? 'آموزشگاه زبان';
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" class="<?= html_theme_class() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>تنظیمات | <?= e($appName) ?></title>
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
            <h1 class="text-white text-base font-medium flex-1">تنظیمات اپلیکیشن</h1>
        </header>

        <?php if ($flash): ?>
        <div class="mx-5 mt-4 bg-green-50 dark:bg-green-900/20 text-green-600 dark:text-green-400 text-xs rounded-xl px-4 py-3"><?= e($flash) ?></div>
        <?php endif; ?>
        <?php if ($errors): ?>
        <div class="mx-5 mt-4 bg-red-50 dark:bg-red-900/20 text-red-600 dark:text-red-400 text-xs rounded-xl px-4 py-3"><?= e(implode(' ', $errors)) ?></div>
        <?php endif; ?>

        <form method="POST" enctype="multipart/form-data" class="px-5 py-5 space-y-6">

            <!-- هویت اپ -->
            <div>
                <h2 class="text-xs font-medium text-zinc-500 dark:text-zinc-400 mb-3">هویت بصری</h2>
                <div class="flex items-center gap-4 mb-4">
                    <?php if (!empty($settings['app_logo'])): ?>
                        <img src="../<?= e($settings['app_logo']) ?>" class="w-16 h-16 rounded-2xl object-cover border border-zinc-200 dark:border-zinc-700">
                    <?php else: ?>
                        <div class="w-16 h-16 rounded-2xl bg-gradient-to-br from-blue-500 to-violet-600 flex items-center justify-center text-white text-xl font-bold">
                            <?= e(mb_substr($appName,0,1)) ?>
                        </div>
                    <?php endif; ?>
                    <div class="flex-1">
                        <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">لوگوی جدید</label>
                        <input type="file" name="app_logo" accept="image/*"
                            class="w-full text-xs text-zinc-600 dark:text-zinc-300 file:ml-2 file:py-1.5 file:px-3 file:rounded-lg file:border-0 file:bg-zinc-100 dark:file:bg-zinc-700 file:text-xs">
                    </div>
                </div>
                <div>
                    <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">نام اپلیکیشن</label>
                    <input type="text" name="app_name" value="<?= e($appName) ?>" required
                        class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                </div>
            </div>

            <!-- پنل پیامکی -->
            <div>
                <div class="flex items-center justify-between mb-3">
                    <h2 class="text-xs font-medium text-zinc-500 dark:text-zinc-400">پنل پیامکی</h2>
                    <label class="flex items-center gap-2 text-xs text-zinc-500 dark:text-zinc-400">
                        فعال
                        <input type="checkbox" name="sms_enabled" <?= !empty($settings['sms_enabled']) ? 'checked' : '' ?> class="w-4 h-4 accent-blue-500">
                    </label>
                </div>
                <div class="space-y-3">
                    <div>
                        <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">سرویس‌دهنده</label>
                        <select name="sms_provider" class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                            <?php $cur = $settings['sms_provider'] ?? ''; ?>
                            <option value="sms.ir" <?= $cur==='sms.ir'?'selected':'' ?>>sms.ir</option>
                            <option value="kavenegar" <?= $cur==='kavenegar'?'selected':'' ?>>Kavenegar</option>
                            <option value="melipayamak" <?= $cur==='melipayamak'?'selected':'' ?>>ملی پیامک</option>
                            <option value="" <?= $cur===''?'selected':'' ?>>هنوز انتخاب نشده</option>
                        </select>
                    </div>
                    <div>
                        <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">کلید API</label>
                        <input type="text" name="sms_api_key" value="<?= e($settings['sms_api_key'] ?? '') ?>"
                            class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none" dir="ltr">
                    </div>
                    <div>
                        <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">شماره خط ارسال</label>
                        <input type="text" name="sms_line_number" value="<?= e($settings['sms_line_number'] ?? '') ?>"
                            class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none" dir="ltr">
                    </div>
                    <div>
                        <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">شماره موبایل مدیر</label>
                        <input type="text" name="admin_phone" value="<?= e($settings['admin_phone'] ?? '') ?>" placeholder="09xxxxxxxxx"
                            class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none" dir="ltr">
                        <p class="text-[10px] text-zinc-400 mt-1">وقتی معلمی نمرات پایان‌ترم یک کلاس را نهایی می‌کند، پیامک یادآوری «تعیین کتاب و ترم جدید» به همین شماره ارسال می‌شود.</p>
                    </div>
                    <div class="grid grid-cols-2 gap-3">
                        <div>
                            <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">کد پترن غیبت</label>
                            <input type="text" name="sms_absence_pattern_id" value="<?= e($settings['sms_absence_pattern_id'] ?? '') ?>"
                                class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none" dir="ltr">
                        </div>
                        <div>
                            <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">کد پترن تأخیر</label>
                            <input type="text" name="sms_lateness_pattern_id" value="<?= e($settings['sms_lateness_pattern_id'] ?? '') ?>"
                                class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none" dir="ltr">
                        </div>
                    </div>
                    <p class="text-[10px] text-zinc-400 leading-5">
                        تا زمانی که سرویس‌دهنده مشخص نشود، سیستم همه‌ی پیامک‌ها را در جدول <code dir="ltr">sms_logs</code> با وضعیت «در صف» ثبت می‌کند و ارسال واقعی انجام نمی‌شود.
                    </p>
                </div>
            </div>

            <!-- درگاه پرداخت زرین‌پال -->
            <div>
                <div class="flex items-center justify-between mb-3">
                    <h2 class="text-xs font-medium text-zinc-500 dark:text-zinc-400">درگاه پرداخت (زرین‌پال)</h2>
                    <label class="flex items-center gap-2 text-xs text-zinc-500 dark:text-zinc-400">
                        حالت آزمایشی
                        <input type="checkbox" name="zarinpal_sandbox" <?= !empty($settings['zarinpal_sandbox']) ? 'checked' : '' ?> class="w-4 h-4 accent-blue-500">
                    </label>
                </div>
                <div class="space-y-3">
                    <div>
                        <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">Merchant ID</label>
                        <input type="text" name="zarinpal_merchant_id" value="<?= e($settings['zarinpal_merchant_id'] ?? '') ?>"
                            placeholder="xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx"
                            class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none" dir="ltr">
                    </div>
                    <p class="text-[10px] text-zinc-400 leading-5">
                        کد Merchant ID را از پنل زرین‌پال (zarinpal.com) دریافت کنید. تا زمانی که این کد وارد نشود، خانواده‌ها امکان پرداخت آنلاین شهریه را نخواهند داشت. «حالت آزمایشی» را فقط برای تست فعال نگه دارید و پیش از استفاده واقعی خاموش کنید.
                    </p>
                </div>
            </div>

            <button type="submit" class="w-full bg-zinc-900 dark:bg-white text-white dark:text-zinc-900 rounded-xl py-3 text-sm font-medium">ذخیره تنظیمات</button>
        </form>
    </div>
    <?= theme_toggle_script() ?>
    <script src="../assets/js/date-picker.js?v=1.4"></script>

</body>
</html>