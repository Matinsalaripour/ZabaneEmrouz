<?php
require_once __DIR__ . '/../config.php';
require_role(['admin']);

$flash = ''; $errors = [];

$stmt = $pdo->query("SELECT * FROM about_us ORDER BY id LIMIT 1");
$about = $stmt->fetch() ?: [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $instituteName = trim($_POST['institute_name'] ?? '');
    $description   = trim($_POST['description'] ?? '');
    $address       = trim($_POST['address'] ?? '');
    $phone         = trim($_POST['phone'] ?? '');
    $website       = trim($_POST['website'] ?? '');
    $instagram     = trim($_POST['instagram'] ?? '');
    $managerName   = trim($_POST['manager_name'] ?? '');   // نام و نام خانوادگی مدیر (پایین کارنامه)
    $telegram      = trim($_POST['telegram'] ?? '');
    $rubika        = trim($_POST['rubika'] ?? '');
    $shad          = trim($_POST['shad'] ?? '');
    $bale          = trim($_POST['bale'] ?? '');
    $neshan        = trim($_POST['neshan'] ?? '');
    $balad         = trim($_POST['balad'] ?? '');

    if ($instituteName === '') {
        $errors[] = 'نام موسسه نمی‌تواند خالی باشد.';
    }

    $photoPath = $about['photo'] ?? null;

    // آپلود عکس درباره ما (اختیاری)
    if (!empty($_FILES['photo']['name']) && $_FILES['photo']['error'] === UPLOAD_ERR_OK) {
        $allowed = ['image/png', 'image/jpeg', 'image/webp'];
        $mime = mime_content_type($_FILES['photo']['tmp_name']);
        if (!in_array($mime, $allowed, true)) {
            $errors[] = 'فرمت تصویر باید PNG, JPG یا WEBP باشد.';
        } elseif ($_FILES['photo']['size'] > 5 * 1024 * 1024) {
            $errors[] = 'حجم تصویر نباید بیشتر از ۵ مگابایت باشد.';
        } else {
            $ext = pathinfo($_FILES['photo']['name'], PATHINFO_EXTENSION);
            $newName = 'about_' . time() . '.' . $ext;
            $destDir = __DIR__ . '/../assets/uploads/';
            if (!is_dir($destDir)) { mkdir($destDir, 0755, true); }
            if (move_uploaded_file($_FILES['photo']['tmp_name'], $destDir . $newName)) {
                $photoPath = 'assets/uploads/' . $newName;
            } else {
                $errors[] = 'خطا در آپلود تصویر.';
            }
        }
    }

    // حذف عکس فعلی در صورت درخواست
    if (!empty($_POST['remove_photo'])) {
        $photoPath = null;
    }

    if (!$errors) {
        if (!empty($about['id'])) {
            $stmt = $pdo->prepare("
                UPDATE about_us SET institute_name=?, photo=?, description=?, address=?, phone=?, website=?,
                    instagram=?, telegram=?, rubika=?, shad=?, bale=?, neshan=?, balad=?
                WHERE id=?
            ");
            $stmt->execute([$instituteName, $photoPath, $description, $address, $phone, $website, $instagram, $telegram, $rubika, $shad, $bale, $neshan, $balad, $about['id']]);
        } else {
            $stmt = $pdo->prepare("
                INSERT INTO about_us (institute_name, photo, description, address, phone, website, instagram, telegram, rubika, shad, bale, neshan, balad)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)
            ");
            $stmt->execute([$instituteName, $photoPath, $description, $address, $phone, $website, $instagram, $telegram, $rubika, $shad, $bale, $neshan, $balad]);
        }
        try {   // ستون manager_name با migration 11 ساخته می‌شود
            $pdo->prepare("UPDATE about_us SET manager_name = ? WHERE id = (SELECT id FROM (SELECT id FROM about_us ORDER BY id LIMIT 1) t)")->execute([$managerName !== '' ? mb_substr($managerName, 0, 120) : null]);
        } catch (Throwable $e) {}
        $stmt = $pdo->query("SELECT * FROM about_us ORDER BY id LIMIT 1");
        $about = $stmt->fetch();
        $flash = 'اطلاعات درباره ما با موفقیت ذخیره شد.';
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
    <title>درباره ما | <?= e($appName) ?></title>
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
            <h1 class="text-white text-base font-medium flex-1">درباره ما</h1>
        </header>

        <?php if ($flash): ?>
        <div class="mx-5 mt-4 bg-green-50 dark:bg-green-900/20 text-green-600 dark:text-green-400 text-xs rounded-xl px-4 py-3"><?= e($flash) ?></div>
        <?php endif; ?>
        <?php if ($errors): ?>
        <div class="mx-5 mt-4 bg-red-50 dark:bg-red-900/20 text-red-600 dark:text-red-400 text-xs rounded-xl px-4 py-3"><?= e(implode(' ', $errors)) ?></div>
        <?php endif; ?>

        <form method="POST" enctype="multipart/form-data" class="px-5 py-5 space-y-6">

            <!-- معرفی -->
            <div>
                <h2 class="text-xs font-medium text-zinc-500 dark:text-zinc-400 mb-3">معرفی موسسه</h2>
                <div class="space-y-3">
                    <div>
                        <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">عکس درباره ما</label>
                        <?php if (!empty($about['photo'])): ?>
                            <div class="relative w-full h-40 rounded-xl overflow-hidden mb-2 border border-zinc-200 dark:border-zinc-700">
                                <img src="../<?= e($about['photo']) ?>" class="w-full h-full object-cover" alt="عکس درباره ما">
                            </div>
                            <label class="flex items-center gap-2 text-xs text-red-500 mb-2">
                                <input type="checkbox" name="remove_photo" value="1" class="rounded">
                                حذف عکس فعلی
                            </label>
                        <?php else: ?>
                            <div class="w-full h-40 rounded-xl mb-2 border border-dashed border-zinc-300 dark:border-zinc-700 flex items-center justify-center text-zinc-400 text-xs">
                                عکسی ثبت نشده است
                            </div>
                        <?php endif; ?>
                        <input type="file" name="photo" accept="image/png, image/jpeg, image/webp"
                            class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-xs text-zinc-900 dark:text-white outline-none file:ml-3 file:py-1.5 file:px-3 file:rounded-lg file:border-0 file:text-xs file:bg-zinc-900 file:text-white dark:file:bg-white dark:file:text-zinc-900">
                        <p class="text-[10px] text-zinc-400 mt-1">فرمت مجاز: PNG, JPG, WEBP — حداکثر حجم ۵ مگابایت</p>
                    </div>
                    <div>
                        <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">نام موسسه</label>
                        <input type="text" name="institute_name" value="<?= e($about['institute_name'] ?? '') ?>" required
                            class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                    </div>
                    <div>
                        <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">توضیحات / معرفی</label>
                        <textarea name="description" rows="5"
                            class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none resize-none"><?= e($about['description'] ?? '') ?></textarea>
                    </div>
                </div>
            </div>

            <!-- تماس -->
            <div>
                <h2 class="text-xs font-medium text-zinc-500 dark:text-zinc-400 mb-3">اطلاعات تماس</h2>
                <div class="space-y-3">
                    <div>
                        <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">نام و نام خانوادگی مدیر آموزشگاه (پایین کارنامه)</label>
                        <input type="text" name="manager_name" value="<?= e($about['manager_name'] ?? '') ?>" dir="auto"
                            class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                    </div>
                    <div>
                        <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">آدرس</label>
                        <textarea name="address" rows="3"
                            class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none resize-none"><?= e($about['address'] ?? '') ?></textarea>
                    </div>
                    <div>
                        <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">تلفن</label>
                        <input type="text" name="phone" value="<?= e($about['phone'] ?? '') ?>" dir="ltr"
                            class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                    </div>
                    <div>
                        <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">سایت اطلاع‌رسانی</label>
                        <input type="url" name="website" value="<?= e($about['website'] ?? '') ?>" dir="ltr" placeholder="https://example.com"
                            class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                    </div>
                </div>
            </div>

            <!-- نقشه -->
            <div>
                <h2 class="text-xs font-medium text-zinc-500 dark:text-zinc-400 mb-3">نقشه</h2>
                <div class="space-y-3">
                    <div>
                        <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">نشان</label>
                        <input type="url" name="neshan" value="<?= e($about['neshan'] ?? '') ?>" dir="ltr" placeholder="https://neshan.org/..."
                            class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                    </div>
                    <div>
                        <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">بلد</label>
                        <input type="url" name="balad" value="<?= e($about['balad'] ?? '') ?>" dir="ltr" placeholder="https://balad.ir/..."
                            class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                    </div>
                </div>
            </div>

            <!-- شبکه‌های اجتماعی -->
            <div>
                <h2 class="text-xs font-medium text-zinc-500 dark:text-zinc-400 mb-3">شبکه‌های اجتماعی</h2>
                <div class="space-y-3">
                    <div>
                        <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">اینستاگرام</label>
                        <input type="url" name="instagram" value="<?= e($about['instagram'] ?? '') ?>" dir="ltr" placeholder="https://instagram.com/..."
                            class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                    </div>
                    <div>
                        <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">تلگرام</label>
                        <input type="url" name="telegram" value="<?= e($about['telegram'] ?? '') ?>" dir="ltr" placeholder="https://t.me/..."
                            class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                    </div>
                    <div>
                        <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">روبیکا</label>
                        <input type="url" name="rubika" value="<?= e($about['rubika'] ?? '') ?>" dir="ltr" placeholder="https://rubika.ir/..."
                            class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                    </div>
                    <div>
                        <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">شاد</label>
                        <input type="url" name="shad" value="<?= e($about['shad'] ?? '') ?>" dir="ltr" placeholder="https://shad.ir/..."
                            class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                    </div>
                    <div>
                        <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">بله</label>
                        <input type="url" name="bale" value="<?= e($about['bale'] ?? '') ?>" dir="ltr" placeholder="https://bale.ai/..."
                            class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                    </div>
                </div>
            </div>

            <button type="submit" class="w-full bg-zinc-900 dark:bg-white text-white dark:text-zinc-900 rounded-xl py-3 text-sm font-medium">ذخیره اطلاعات</button>
        </form>
    </div>
    <?= theme_toggle_script() ?>
</body>
</html>
