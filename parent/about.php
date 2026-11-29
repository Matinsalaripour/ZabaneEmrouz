<?php
require_once __DIR__ . '/../config.php';
require_role(['parent', 'teacher', 'admin']);

$stmt = $pdo->query("SELECT * FROM about_us ORDER BY id LIMIT 1");
$about = $stmt->fetch() ?: [];

$settings = get_settings();
$appName  = $settings['app_name'] ?? 'آموزشگاه زبان';

$socials = [
    ['key' => 'instagram', 'label' => 'اینستاگرام', 'color' => 'from-pink-500 to-purple-600',
        'icon' => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M7 3h10a4 4 0 014 4v10a4 4 0 01-4 4H7a4 4 0 01-4-4V7a4 4 0 014-4z"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 15.5a3.5 3.5 0 100-7 3.5 3.5 0 000 7zM16.5 7.5h.01"/>'],
    ['key' => 'telegram', 'label' => 'تلگرام', 'color' => 'from-sky-400 to-blue-600',
        'icon' => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M22 3L2 11l6 2m14-10l-4 18-8-6m12-12L8 13m0 0l-1 6"/>'],
    ['key' => 'rubika', 'label' => 'روبیکا', 'color' => 'from-orange-400 to-red-500',
        'icon' => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 10h.01M12 10h.01M16 10h.01M9 16H5a2 2 0 01-2-2V6a2 2 0 012-2h14a2 2 0 012 2v8a2 2 0 01-2 2h-5l-5 5v-5z"/>'],
    ['key' => 'shad', 'label' => 'شاد', 'color' => 'from-emerald-400 to-teal-600',
        'icon' => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 14l9-5-9-5-9 5 9 5zm0 0l6.16-3.42A12.02 12.02 0 0122 9c0 5-4 9-10 9S2 14 2 9c0-.65.076-1.283.22-1.882L12 14z"/>'],
    ['key' => 'bale', 'label' => 'بله', 'color' => 'from-cyan-400 to-blue-500',
        'icon' => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 10h.01M12 10h.01M16 10h.01M9 16H5a2 2 0 01-2-2V6a2 2 0 012-2h14a2 2 0 012 2v8a2 2 0 01-2 2h-5l-5 5v-5z"/>'],
    ['key' => 'neshan', 'label' => 'نشان', 'color' => 'from-lime-500 to-green-600',
        'icon' => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17.657 16.657L13.414 20.9a2 2 0 01-2.828 0l-4.243-4.243a8 8 0 1111.314 0z"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 11a3 3 0 11-6 0 3 3 0 016 0z"/>'],
    ['key' => 'balad', 'label' => 'بلد', 'color' => 'from-amber-500 to-orange-600',
        'icon' => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 20l-5.447-2.724A1 1 0 013 16.382V5.618a1 1 0 011.447-.894L9 7m0 13l6-3m-6 3V7m6 10l4.553 2.276A1 1 0 0021 18.382V7.618a1 1 0 00-.553-.894L15 4m0 13V4m0 0L9 7"/>'],
];
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" class="<?= html_theme_class() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>درباره ما | <?= e($appName) ?></title>
    <link rel="manifest" href="<?= BASE_URL ?>/manifest.php">
    <link href="../assets/css/style.css" rel="stylesheet">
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

        <?php if (empty($about)): ?>
        <div class="mx-5 mt-6 bg-zinc-50 dark:bg-zinc-800 rounded-xl px-4 py-6 text-center text-xs text-zinc-400">
            اطلاعاتی ثبت نشده است.
        </div>
        <?php else: ?>

        <!-- معرفی -->
        <div class="px-5 pt-6">
            <?php if (!empty($about['photo'])): ?>
            <div class="rounded-2xl overflow-hidden mb-3">
                <img src="../<?= e($about['photo']) ?>" class="w-full h-44 object-cover" alt="<?= e($about['institute_name'] ?? '') ?>">
            </div>
            <?php endif; ?>
            <div class="bg-gradient-to-br from-zinc-900 to-zinc-800 dark:from-zinc-950 dark:to-zinc-900 rounded-2xl p-5 text-center">
                <?php if (empty($about['photo'])): ?>
                <div class="w-14 h-14 mx-auto rounded-2xl bg-gradient-to-br from-blue-500 to-violet-600 flex items-center justify-center text-white text-xl font-bold mb-3">
                    <?= e(mb_substr($about['institute_name'] ?? $appName, 0, 1)) ?>
                </div>
                <?php endif; ?>
                <h2 class="text-white text-sm font-medium mb-2"><?= e($about['institute_name'] ?? '') ?></h2>
                <?php if (!empty($about['description'])): ?>
                <p class="text-zinc-400 text-xs leading-6"><?= nl2br(e($about['description'])) ?></p>
                <?php endif; ?>
            </div>
        </div>

        <!-- تماس -->
        <div class="px-5 pt-5">
            <h3 class="text-xs font-medium text-zinc-500 dark:text-zinc-400 mb-3">اطلاعات تماس</h3>
            <div class="bg-white dark:bg-zinc-800 rounded-2xl border border-zinc-200 dark:border-zinc-700 divide-y divide-zinc-100 dark:divide-zinc-700">
                <?php if (!empty($about['address'])): ?>
                <div class="flex items-start gap-3 p-4">
                    <div class="w-9 h-9 rounded-xl bg-blue-50 dark:bg-blue-900/20 flex items-center justify-center flex-shrink-0">
                        <svg class="w-4 h-4 text-blue-500" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17.657 16.657L13.414 20.9a2 2 0 01-2.828 0l-4.243-4.243a8 8 0 1111.314 0z"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 11a3 3 0 11-6 0 3 3 0 016 0z"/></svg>
                    </div>
                    <div class="flex-1">
                        <p class="text-xs text-zinc-500 dark:text-zinc-400 mb-1">آدرس</p>
                        <p class="text-sm text-zinc-900 dark:text-white leading-6"><?= e($about['address']) ?></p>
                    </div>
                </div>
                <?php endif; ?>
                <?php if (!empty($about['phone'])): ?>
                <a href="tel:<?= e($about['phone']) ?>" class="flex items-center gap-3 p-4">
                    <div class="w-9 h-9 rounded-xl bg-green-50 dark:bg-green-900/20 flex items-center justify-center flex-shrink-0">
                        <svg class="w-4 h-4 text-green-500" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 5a2 2 0 012-2h3.28a1 1 0 01.948.684l1.498 4.493a1 1 0 01-.502 1.21l-2.257 1.13a11.042 11.042 0 005.516 5.516l1.13-2.257a1 1 0 011.21-.502l4.493 1.498a1 1 0 01.684.949V19a2 2 0 01-2 2h-1C9.716 21 3 14.284 3 6V5z"/></svg>
                    </div>
                    <div class="flex-1">
                        <p class="text-xs text-zinc-500 dark:text-zinc-400 mb-1">تلفن</p>
                        <p class="text-sm text-zinc-900 dark:text-white" dir="ltr"><?= e($about['phone']) ?></p>
                    </div>
                </a>
                <?php endif; ?>
                <?php if (!empty($about['website'])): ?>
                <a href="<?= e($about['website']) ?>" target="_blank" rel="noopener" class="flex items-center gap-3 p-4">
                    <div class="w-9 h-9 rounded-xl bg-violet-50 dark:bg-violet-900/20 flex items-center justify-center flex-shrink-0">
                        <svg class="w-4 h-4 text-violet-500" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 12a9 9 0 11-18 0 9 9 0 0118 0zM3.6 9h16.8M3.6 15h16.8M11.5 3a17 17 0 000 18M12.5 3a17 17 0 010 18"/></svg>
                    </div>
                    <div class="flex-1">
                        <p class="text-xs text-zinc-500 dark:text-zinc-400 mb-1">سایت اطلاع‌رسانی</p>
                        <p class="text-sm text-zinc-900 dark:text-white" dir="ltr"><?= e($about['website']) ?></p>
                    </div>
                </a>
                <?php endif; ?>
            </div>
        </div>

        <!-- شبکه‌های اجتماعی -->
        <?php
        $hasSocial = false;
        foreach ($socials as $s) { if (!empty($about[$s['key']])) { $hasSocial = true; break; } }
        ?>
        <?php if ($hasSocial): ?>
        <div class="px-5 pt-5">
            <h3 class="text-xs font-medium text-zinc-500 dark:text-zinc-400 mb-3">شبکه‌های اجتماعی و نقشه</h3>
            <div class="grid grid-cols-5 gap-3">
                <?php foreach ($socials as $s): if (empty($about[$s['key']])) continue; ?>
                <a href="<?= e($about[$s['key']]) ?>" target="_blank" rel="noopener" class="flex flex-col items-center gap-2">
                    <div class="w-12 h-12 rounded-2xl bg-gradient-to-br <?= $s['color'] ?> flex items-center justify-center">
                        <svg class="w-5 h-5 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><?= $s['icon'] ?></svg>
                    </div>
                    <span class="text-[10px] text-zinc-600 dark:text-zinc-400"><?= $s['label'] ?></span>
                </a>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>

        <?php endif; ?>
    </div>
    <?= theme_toggle_script() ?>
</body>
</html>
