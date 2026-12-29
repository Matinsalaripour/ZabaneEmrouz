<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/podcast_functions.php';
require_role(['admin']);

$settings = get_settings();
$appName  = $settings['app_name'] ?? 'آموزشگاه زبان';

$ready  = podcast_ready($pdo);
$plusSchemaReady = podcast_plus_ready($pdo);
$chaptersReady = podcast_chapters_ready($pdo);
$errors = [];
$flash  = '';
$user   = current_user();

if ($ready && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    // ---------------------------- دسته‌بندی ----------------------------
    if ($action === 'save_category') {
        $id   = (int)($_POST['id'] ?? 0);
        $name = trim($_POST['name'] ?? '');
        $sort = (int)($_POST['sort_order'] ?? 0);
        $groupName = trim($_POST['group_name'] ?? '');
        $chapterCount = 0;
        if ($chaptersReady) {
            $chapterCountInput = trim((string)($_POST['chapter_count'] ?? ''));
            $chapterCount = filter_var($chapterCountInput, FILTER_VALIDATE_INT);
            if ($chapterCount === false || $chapterCount < 0) $errors[] = 'آخرین شماره درس باید عددی بزرگ‌تر یا مساوی صفر باشد.';
        }
        if (mb_strlen($groupName) > 120) $errors[] = 'نام گروه بیش از حد طولانی است.';
        if ($name === '') $errors[] = 'نام دسته‌بندی الزامی است.';
        if (mb_strlen($name) > 120) $errors[] = 'نام دسته‌بندی بیش از حد طولانی است.';

        if (!$errors && $id > 0 && $chaptersReady) {
            $chapterFilter = $plusSchemaReady ? ' AND is_plus=0' : '';
            $assigned = $pdo->prepare("SELECT COUNT(*) FROM podcast_episodes WHERE category_id=? AND chapter_number>?$chapterFilter");
            $assigned->execute([$id, $chapterCount]);
            if ((int)$assigned->fetchColumn() > 0) $errors[] = 'ابتدا شماره درس اپیزودهای موجود را به محدوده جدید منتقل کنید.';
        }

        $newCover = null;
        if (!$errors && !empty($_FILES['cover']['name'])) {
            $up = podcast_save_upload($_FILES['cover'], 'cover');
            if (!$up['ok']) $errors[] = $up['error']; else $newCover = $up['path'];
        }
        if (!$errors) {
            if ($id > 0) {
                $old = $pdo->prepare("SELECT cover_path FROM podcast_categories WHERE id=?");
                $old->execute([$id]);
                $oldCover = $old->fetchColumn();
                if ($oldCover === false) { $errors[] = 'دسته‌بندی پیدا نشد.'; }
                else {
                    if ($newCover !== null) {
                        $sql = "UPDATE podcast_categories SET name=?, sort_order=?, cover_path=?" . ($chaptersReady ? ', chapter_count=?' : '') . " WHERE id=?";
                        $params = [$name, $sort, $newCover];
                        if ($chaptersReady) $params[] = $chapterCount;
                        $params[] = $id;
                        $pdo->prepare($sql)->execute($params);
                        podcast_delete_file($oldCover);
                    } elseif (!empty($_POST['remove_cover'])) {
                        $sql = "UPDATE podcast_categories SET name=?, sort_order=?, cover_path=NULL" . ($chaptersReady ? ', chapter_count=?' : '') . " WHERE id=?";
                        $params = [$name, $sort];
                        if ($chaptersReady) $params[] = $chapterCount;
                        $params[] = $id;
                        $pdo->prepare($sql)->execute($params);
                        podcast_delete_file($oldCover);
                    } else {
                        $sql = "UPDATE podcast_categories SET name=?, sort_order=?" . ($chaptersReady ? ', chapter_count=?' : '') . " WHERE id=?";
                        $params = [$name, $sort];
                        if ($chaptersReady) $params[] = $chapterCount;
                        $params[] = $id;
                        $pdo->prepare($sql)->execute($params);
                    }
                    $pdo->prepare("UPDATE podcast_categories SET group_name=? WHERE id=?")->execute([$groupName !== '' ? $groupName : null, $id]);
                    $flash = 'دسته‌بندی ذخیره شد.';
                }
            } else {
                $columns = 'name, group_name, sort_order, cover_path' . ($chaptersReady ? ', chapter_count' : '');
                $placeholders = '?,?,?,?' . ($chaptersReady ? ',?' : '');
                $params = [$name, $groupName !== '' ? $groupName : null, $sort, $newCover];
                if ($chaptersReady) $params[] = $chapterCount;
                $pdo->prepare("INSERT INTO podcast_categories ($columns) VALUES ($placeholders)")->execute($params);
                $flash = 'دسته‌بندی جدید اضافه شد.';
            }
        }
    }

    if ($action === 'delete_category') {
        $id = (int)($_POST['id'] ?? 0);
        $old = $pdo->prepare("SELECT cover_path FROM podcast_categories WHERE id=?");
        $old->execute([$id]);
        $oldCover = $old->fetchColumn();
        if ($oldCover !== false) {
            // اپیزودهای این دسته حذف نمی‌شوند؛ «بدون دسته» می‌شوند (FK: ON DELETE SET NULL)
            if ($chaptersReady) {
                $pdo->prepare("UPDATE podcast_episodes SET chapter_number=NULL WHERE category_id=?")->execute([$id]);
            }
            $pdo->prepare("DELETE FROM podcast_categories WHERE id=?")->execute([$id]);
            podcast_delete_file($oldCover);
            $flash = 'دسته‌بندی حذف شد. اپیزودهای آن به «بدون دسته» منتقل شدند.';
        }
    }

    // ----------------------------- اپیزود -----------------------------
    if ($action === 'save_episode') {
        $id    = (int)($_POST['id'] ?? 0);
        $title = trim($_POST['title'] ?? '');
        $desc  = trim($_POST['description'] ?? '');
        $lyrics = trim(str_replace("\r\n", "\n", (string)($_POST['lyrics'] ?? '')));   // متن پادکست (lyrics)
        if (mb_strlen($lyrics) > 60000) $errors[] = 'متن پادکست بیش از حد طولانی است.';
        $catId = (int)($_POST['category_id'] ?? 0);
        $chapterNumber = null;
        if ($chaptersReady) {
            $chapterInput = trim((string)($_POST['chapter_number'] ?? ''));
            if ($chapterInput !== '') {
                $chapterNumber = filter_var($chapterInput, FILTER_VALIDATE_INT);
                if ($chapterNumber === false || $chapterNumber < 0) $errors[] = 'درس انتخاب‌شده معتبر نیست.';
            }
        }
        $pub   = !empty($_POST['is_published']) ? 1 : 0;
        $dur   = max(0, min(86400, (int)($_POST['duration_seconds'] ?? 0)));

        if ($title === '') $errors[] = 'عنوان اپیزود الزامی است.';
        if (mb_strlen($title) > 200) $errors[] = 'عنوان بیش از حد طولانی است.';
        if ($catId > 0) {
            $chk = $pdo->prepare("SELECT " . ($chaptersReady ? 'chapter_count' : 'id') . " FROM podcast_categories WHERE id=?");
            $chk->execute([$catId]);
            $categoryChapterCount = $chk->fetchColumn();
            if ($categoryChapterCount === false) {
                $errors[] = 'دسته‌بندی انتخاب‌شده معتبر نیست.';
            } elseif ($chaptersReady && $chapterNumber !== null && $chapterNumber > (int)$categoryChapterCount) {
                $errors[] = 'درس انتخاب‌شده خارج از محدوده درس‌های این کتاب است.';
            }
        } elseif ($chaptersReady && $chapterNumber !== null) {
            $errors[] = 'برای انتخاب درس، ابتدا یک کتاب انتخاب کنید.';
        }
        $catVal = $catId > 0 ? $catId : null;

        $hasAudio = !empty($_FILES['audio']['name']);
        if ($id === 0 && !$hasAudio) $errors[] = 'برای اپیزود جدید باید فایل صوتی انتخاب کنید.';

        $newAudio = null; $newSize = 0; $newCover = null;
        if (!$errors && $hasAudio) {
            $up = podcast_save_upload($_FILES['audio'], 'audio');
            if (!$up['ok']) $errors[] = $up['error']; else { $newAudio = $up['path']; $newSize = $up['size']; }
        }
        if (!$errors && !empty($_FILES['cover']['name'])) {
            $up = podcast_save_upload($_FILES['cover'], 'cover');
            if (!$up['ok']) {
                $errors[] = $up['error'];
                if ($newAudio) podcast_delete_file($newAudio);   // آپلود نیمه‌کاره را پاک کن
            } else $newCover = $up['path'];
        }

        if (!$errors) {
            if ($id > 0) {
                $old = $pdo->prepare("SELECT audio_path, cover_path FROM podcast_episodes WHERE id=?" . ($plusSchemaReady ? " AND is_plus=0" : ""));
                $old->execute([$id]);
                $oldRow = $old->fetch();
                if (!$oldRow) {
                    $errors[] = 'اپیزود پیدا نشد.';
                    if ($newAudio) podcast_delete_file($newAudio);
                    if ($newCover) podcast_delete_file($newCover);
                } else {
                    $sql = "UPDATE podcast_episodes SET title=?, description=?, category_id=?, is_published=?" . ($chaptersReady ? ', chapter_number=?' : '') . " WHERE id=?" . ($plusSchemaReady ? " AND is_plus=0" : "");
                    $params = [$title, $desc, $catVal, $pub];
                    if ($chaptersReady) $params[] = $catVal === null ? null : $chapterNumber;
                    $params[] = $id;
                    $pdo->prepare($sql)->execute($params);
                    if ($newAudio !== null) {
                        $pdo->prepare("UPDATE podcast_episodes SET audio_path=?, file_size=?, duration_seconds=? WHERE id=?")
                            ->execute([$newAudio, $newSize, $dur, $id]);
                        podcast_delete_file($oldRow['audio_path']);
                    } elseif ($dur > 0) {
                        $pdo->prepare("UPDATE podcast_episodes SET duration_seconds=? WHERE id=?")->execute([$dur, $id]);
                    }
                    if ($newCover !== null) {
                        $pdo->prepare("UPDATE podcast_episodes SET cover_path=? WHERE id=?")->execute([$newCover, $id]);
                        podcast_delete_file($oldRow['cover_path']);
                    } elseif (!empty($_POST['remove_cover'])) {
                        $pdo->prepare("UPDATE podcast_episodes SET cover_path=NULL WHERE id=?")->execute([$id]);
                        podcast_delete_file($oldRow['cover_path']);
                    }
                    $pdo->prepare("UPDATE podcast_episodes SET lyrics=? WHERE id=?")->execute([$lyrics !== '' ? $lyrics : null, $id]);
                    $flash = 'اپیزود ذخیره شد.';
                }
            } else {
                $columns = 'category_id, title, description, audio_path, cover_path, duration_seconds, file_size, is_published, created_by' . ($chaptersReady ? ', chapter_number' : '');
                $placeholders = '?,?,?,?,?,?,?,?,?' . ($chaptersReady ? ',?' : '');
                $params = [$catVal, $title, $desc, $newAudio, $newCover, $dur, $newSize, $pub, $user['id'] ?? null];
                if ($chaptersReady) $params[] = $catVal === null ? null : $chapterNumber;
                $pdo->prepare("INSERT INTO podcast_episodes ($columns) VALUES ($placeholders)")->execute($params);
                if ($lyrics !== '') {
                    $pdo->prepare("UPDATE podcast_episodes SET lyrics=? WHERE id=?")->execute([$lyrics, (int)$pdo->lastInsertId()]);
                }
                $flash = 'اپیزود جدید بارگذاری شد.';
            }
        }
    }

    if ($action === 'toggle_episode') {
        $id = (int)($_POST['id'] ?? 0);
        $st = $pdo->prepare("UPDATE podcast_episodes SET is_published = 1 - is_published WHERE id=?" . ($plusSchemaReady ? " AND is_plus=0" : ""));
        $st->execute([$id]);
        if ($st->rowCount()) $flash = 'وضعیت انتشار تغییر کرد.';
    }

    if ($action === 'delete_episode') {
        $id = (int)($_POST['id'] ?? 0);
        $old = $pdo->prepare("SELECT audio_path, cover_path FROM podcast_episodes WHERE id=?" . ($plusSchemaReady ? " AND is_plus=0" : ""));
        $old->execute([$id]);
        $oldRow = $old->fetch();
        if ($oldRow) {
            $pdo->prepare("DELETE FROM podcast_episodes WHERE id=?" . ($plusSchemaReady ? " AND is_plus=0" : ""))->execute([$id]);
            podcast_delete_file($oldRow['audio_path']);
            podcast_delete_file($oldRow['cover_path']);
            $flash = 'اپیزود حذف شد.';
        }
    }
}

$categories = [];
$episodes   = [];
$stats      = ['episodes' => 0, 'categories' => 0, 'plays' => 0, 'bytes' => 0];
$selCat     = null;
if ($ready) {
    $standardFilter = $plusSchemaReady ? ' AND e.is_plus=0' : '';
    $categories = $pdo->query("SELECT c.*, (SELECT COUNT(*) FROM podcast_episodes e WHERE e.category_id=c.id$standardFilter) AS ep_count
                               FROM podcast_categories c ORDER BY c.sort_order, c.name")->fetchAll();
    // آمار کل (مستقل از فیلتر کتاب)
    $agg = $pdo->query("SELECT COUNT(*) c, COALESCE(SUM(play_count),0) p, COALESCE(SUM(file_size),0) b FROM podcast_episodes" . ($plusSchemaReady ? " WHERE is_plus=0" : ""))->fetch();
    $stats['episodes'] = (int)$agg['c']; $stats['plays'] = (int)$agg['p']; $stats['bytes'] = (int)$agg['b'];
    $stats['categories'] = count($categories);

    // فیلتر کتاب: ?cat=ID فقط اپیزودهای همان کتاب ، ?cat=0 بدون دسته ، ?cat=all همه
    $selCat = isset($_GET['cat']) ? (string)$_GET['cat'] : null;
    if ($selCat !== null && $selCat !== 'all' && $selCat !== '0' && !in_array((int)$selCat, array_map('intval', array_column($categories, 'id')), true)) $selCat = null;
    if ($selCat !== null) {
        $where = $selCat === 'all' ? '' : ($selCat === '0' ? 'WHERE e.category_id IS NULL OR e.category_id = 0' : 'WHERE e.category_id = ' . (int)$selCat);
        if ($plusSchemaReady) {
            $where = $where === ''
                ? 'WHERE e.is_plus=0'
                : 'WHERE (' . substr($where, 6) . ') AND e.is_plus=0';
        }
        $episodes = $pdo->query("SELECT e.*, c.name AS category_name FROM podcast_episodes e
                                 LEFT JOIN podcast_categories c ON c.id=e.category_id
                                 $where ORDER BY e.created_at DESC, e.id DESC")->fetchAll();
    }
}

function fmt_mb(int $b): string { return $b >= 1073741824 ? round($b / 1073741824, 2) . ' GB' : round($b / 1048576, 1) . ' MB'; }
$phpMaxUpload = ini_get('upload_max_filesize');
$phpMaxPost   = ini_get('post_max_size');
$inputCls = 'w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-3 text-sm text-zinc-900 dark:text-white outline-none';
?>
<?php
function podcast_admin_cat_row(array $c, ?string $selCat): void
{ ?>
            <div class="flex items-center gap-3 bg-white dark:bg-zinc-800 border <?= (string)$selCat === (string)$c['id'] ? 'border-fuchsia-500 ring-2 ring-fuchsia-300 dark:ring-fuchsia-800' : 'border-zinc-200 dark:border-zinc-700' ?> rounded-xl p-2.5">
                <div class="w-12 h-12 rounded-lg overflow-hidden flex-shrink-0 bg-gradient-to-br <?= podcast_gradient((int)$c['id']) ?> flex items-center justify-center">
                    <?php if ($c['cover_path']): ?>
                        <img src="../podcast/media.php?type=catcover&id=<?= (int)$c['id'] ?>" class="w-full h-full object-cover" alt="">
                    <?php else: ?>
                        <svg class="w-6 h-6 text-white/90" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 19V6l12-3v13M9 19c0 1.1-1.34 2-3 2s-3-.9-3-2 1.34-2 3-2 3 .9 3 2zm12-3c0 1.1-1.34 2-3 2s-3-.9-3-2 1.34-2 3-2 3 .9 3 2z"/></svg>
                    <?php endif; ?>
                </div>
                <a href="?cat=<?= (int)$c['id'] ?>#episodes" class="flex-1 min-w-0 block">
                    <p class="text-sm font-medium text-zinc-900 dark:text-white truncate"><?= e($c['name']) ?></p>
                    <p class="text-[11px] text-zinc-400"><?= !empty($c['group_name']) ? 'گروه: ' . e($c['group_name']) . ' · ' : '' ?><?= $chaptersReady ? 'درس ۰ تا ' . (int)$c['chapter_count'] . ' · ' : '' ?><?= (int)$c['ep_count'] ?> اپیزود — نمایش فایل‌ها ←</p>
                </a>
                <button type="button" onclick='openCategory(<?= json_encode($c, JSON_UNESCAPED_UNICODE | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP) ?>)' class="text-[11px] text-blue-500 px-2 py-1">ویرایش</button>
                <form method="post" onsubmit="return confirm('این دسته حذف شود؟ اپیزودهای آن حذف نمی‌شوند و «بدون دسته» می‌شوند.')">
                    <input type="hidden" name="action" value="delete_category">
                    <input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
                    <button class="text-[11px] text-red-500 px-2 py-1">حذف</button>
                </form>
            </div>
<?php }
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" class="<?= html_theme_class() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>مدیریت پادکست | <?= e($appName) ?></title>
    <link rel="manifest" href="<?= BASE_URL ?>/manifest.php">
    <link href="../assets/css/style.css" rel="stylesheet">
    <link href="../assets/css/admin-desktop-scale.css?v=<?= (int)filemtime(__DIR__ . '/../assets/css/admin-desktop-scale.css') ?>" rel="stylesheet">
    <script src="../assets/js/tailwind.js"></script>
    <script>tailwind.config = { darkMode: 'class' };</script>
</head>
<body class="bg-zinc-100 dark:bg-zinc-950">
<div class="max-w-md mx-auto min-h-screen bg-white dark:bg-zinc-900 pb-28">

    <header class="bg-zinc-900 dark:bg-zinc-950 px-5 pt-12 pb-5 flex items-center gap-3 sticky top-0 z-10">
        <a href="dashboard.php" class="text-zinc-400">
            <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
        </a>
        <h1 class="text-white text-base font-medium flex-1">مدیریت پادکست</h1>
        <?php if ($ready): ?>
        <button type="button" onclick="openEpisode()" class="h-9 px-3 rounded-full bg-fuchsia-500 flex items-center gap-1.5 text-white text-xs font-medium">
            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"/></svg>
            اپیزود جدید
        </button>
        <?php endif; ?>
    </header>

<?php if (!$ready): ?>
    <div class="mx-5 mt-6 bg-amber-50 dark:bg-amber-900/20 border border-amber-200 dark:border-amber-800 rounded-2xl p-5 text-sm text-amber-800 dark:text-amber-300 leading-7">
        جدول‌های پادکست هنوز روی دیتابیس ساخته نشده‌اند. فایل
        <b dir="ltr">sql_migrations/8_podcast.sql</b>
        را در phpMyAdmin اجرا کنید و سپس این صفحه را دوباره باز کنید.
    </div>
<?php else: ?>

    <?php if ($flash): ?><div class="mx-5 mt-4 bg-emerald-50 dark:bg-emerald-900/20 text-emerald-700 dark:text-emerald-400 rounded-xl px-4 py-3 text-xs"><?= e($flash) ?></div><?php endif; ?>
    <?php foreach ($errors as $er): ?><div class="mx-5 mt-4 bg-red-50 dark:bg-red-900/20 text-red-600 dark:text-red-400 rounded-xl px-4 py-3 text-xs"><?= e($er) ?></div><?php endforeach; ?>
    <?php if (!$chaptersReady): ?><div class="mx-5 mt-4 rounded-xl bg-amber-50 dark:bg-amber-900/20 px-4 py-3 text-xs leading-6 text-amber-700 dark:text-amber-300">برای فعال‌کردن درس‌بندی پادکست، migration شماره ۱۲ را از پوشه‌ی sql_migrations اجرا کنید.</div><?php endif; ?>

    <!-- آمار -->
    <div class="px-5 pt-5 grid grid-cols-4 gap-2">
        <?php foreach ([['اپیزود', $stats['episodes']], ['دسته', $stats['categories']], ['پخش', $stats['plays']], ['حجم', fmt_mb($stats['bytes'])]] as [$lbl, $val]): ?>
        <div class="bg-zinc-50 dark:bg-zinc-800 rounded-xl py-3 text-center">
            <p class="text-sm font-bold text-zinc-900 dark:text-white"><?= e((string)$val) ?></p>
            <p class="text-[10px] text-zinc-400 mt-0.5"><?= e($lbl) ?></p>
        </div>
        <?php endforeach; ?>
    </div>

    <!-- دسته‌بندی‌ها -->
    <div class="px-5 pt-6">
        <div class="flex items-center justify-between mb-3">
            <h2 class="text-sm font-medium text-zinc-900 dark:text-white">دسته‌بندی‌ها</h2>
            <button type="button" onclick="openCategory()" class="text-xs text-fuchsia-600 dark:text-fuchsia-400 font-medium">+ دسته‌ی جدید</button>
        </div>
        <?php if (!$categories): ?>
            <div class="bg-zinc-50 dark:bg-zinc-800 rounded-xl px-4 py-5 text-center text-xs text-zinc-400">هنوز دسته‌بندی‌ای نساخته‌اید (مثلاً Grammar، Listening، Stories).</div>
        <?php endif; ?>
        <div class="space-y-2">
        <?php
        // گروه‌بندی کتاب‌ها: دسته‌هایی با group_name یکسان زیر یک گروه جمع می‌شوند (مثل پنل اولیا)
        $catMembers = []; $catOrder = [];
        foreach ($categories as $c) {
            $g = trim((string)($c['group_name'] ?? ''));
            if ($g === '') { $catOrder[] = ['cat', $c]; continue; }
            if (!isset($catMembers[$g])) { $catMembers[$g] = []; $catOrder[] = ['group', $g]; }
            $catMembers[$g][] = $c;
        }
        foreach ($catMembers as &$mm) usort($mm, fn($x, $y) => strnatcasecmp((string)$x['name'], (string)$y['name']));
        unset($mm);
        foreach ($catOrder as [$kind, $val]):
            if ($kind === 'cat') { podcast_admin_cat_row($val, $selCat); continue; }
            $open = false; foreach ($catMembers[$val] as $m) if ((string)$selCat === (string)$m['id']) $open = true; ?>
            <details class="rounded-xl border border-zinc-200 dark:border-zinc-700 bg-zinc-50 dark:bg-zinc-900/40" <?= $open ? 'open' : '' ?>>
                <summary class="px-4 py-2.5 cursor-pointer flex items-center justify-between">
                    <span class="text-sm font-medium text-zinc-900 dark:text-white" dir="auto"><?= e($val) ?></span>
                    <span class="text-[10px] text-zinc-400"><?= count($catMembers[$val]) ?> کتاب</span>
                </summary>
                <div class="space-y-2 p-2.5 pt-1">
                    <?php foreach ($catMembers[$val] as $m) podcast_admin_cat_row($m, $selCat); ?>
                </div>
            </details>
        <?php endforeach; ?>
        </div>
    </div>

    <!-- اپیزودها -->
    <div class="px-5 pt-7" id="episodes">
        <?php
        $selName = $selCat === null ? '' : ($selCat === 'all' ? 'همه‌ی اپیزودها' : ($selCat === '0' ? 'بدون دسته' : ''));
        if ($selName === '' && $selCat !== null) foreach ($categories as $c) if ((string)$c['id'] === (string)$selCat) $selName = $c['name'];
        ?>
        <div class="flex items-center justify-between mb-3">
            <h2 class="text-sm font-medium text-zinc-900 dark:text-white" dir="auto">
                <?= $selCat === null ? 'اپیزودها' : ($selCat === 'all' ? 'همه‌ی اپیزودها' : 'اپیزودهای «' . e($selName) . '»') ?>
                <?php if ($selCat !== null): ?><span class="text-[11px] text-zinc-400">(<?= count($episodes) ?>)</span><?php endif; ?>
            </h2>
            <span class="flex items-center gap-3 text-[11px]">
                <?php if ($selCat !== 'all'): ?><a href="?cat=all#episodes" class="text-fuchsia-600 dark:text-fuchsia-400">نمایش همه</a><?php endif; ?>
                <a href="?cat=0#episodes" class="text-zinc-500">بدون دسته</a>
                <?php if ($selCat !== null): ?><a href="?" class="text-zinc-500">بستن</a><?php endif; ?>
            </span>
        </div>
        <?php if ($selCat === null): ?>
            <div class="bg-zinc-50 dark:bg-zinc-800 rounded-xl px-4 py-8 text-center text-xs text-zinc-500 leading-6">برای ویرایش اپیزودها، روی نام یک کتاب (دسته) در بالا کلیک کنید تا فقط فایل‌های همان کتاب نمایش داده شود.</div>
        <?php elseif (!$episodes): ?>
            <div class="bg-zinc-50 dark:bg-zinc-800 rounded-xl px-4 py-8 text-center text-xs text-zinc-400">اپیزودی در این بخش نیست. با دکمه‌ی «اپیزود جدید» اضافه کنید.</div>
        <?php endif; ?>
        <div class="space-y-2.5">
        <?php foreach ($episodes as $ep): ?>
            <div class="bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-2xl p-3 <?= $ep['is_published'] ? '' : 'opacity-60' ?>">
                <div class="flex items-center gap-3">
                    <div class="w-16 h-16 rounded-xl overflow-hidden flex-shrink-0 bg-gradient-to-br <?= podcast_gradient((int)$ep['id']) ?> flex items-center justify-center">
                        <?php if ($ep['cover_path']): ?>
                            <img src="../podcast/media.php?type=cover&id=<?= (int)$ep['id'] ?>" class="w-full h-full object-cover" alt="" loading="lazy">
                        <?php else: ?>
                            <svg class="w-7 h-7 text-white/90" fill="currentColor" viewBox="0 0 24 24"><path d="M8 5v14l11-7z"/></svg>
                        <?php endif; ?>
                    </div>
                    <div class="flex-1 min-w-0">
                        <p class="text-sm font-medium text-zinc-900 dark:text-white truncate"><?= e($ep['title']) ?></p>
                        <p class="text-[11px] text-zinc-400 mt-0.5 truncate">
                            <?= e($ep['category_name'] ?? 'بدون دسته') ?><?= $chaptersReady && $ep['chapter_number'] !== null ? ' · درس ' . (int)$ep['chapter_number'] : '' ?> · <?= e(podcast_fmt_duration((int)$ep['duration_seconds'])) ?> · <?= fmt_mb((int)$ep['file_size']) ?>
                        </p>
                        <p class="text-[11px] mt-0.5">
                            <?php if ($ep['is_published']): ?><span class="text-emerald-500">منتشرشده</span><?php else: ?><span class="text-amber-500">پیش‌نویس (مخفی)</span><?php endif; ?>
                            <span class="text-zinc-400"> · <?= (int)$ep['play_count'] ?> پخش</span>
                        </p>
                    </div>
                </div>
                <audio controls preload="none" class="w-full mt-2.5 h-9" src="../podcast/media.php?type=audio&id=<?= (int)$ep['id'] ?>"></audio>
                <div class="flex items-center gap-1 mt-2">
                    <button type="button" onclick='openEpisode(<?= json_encode($ep, JSON_UNESCAPED_UNICODE | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP) ?>)' class="text-[11px] text-blue-500 px-2 py-1">ویرایش</button>
                    <form method="post">
                        <input type="hidden" name="action" value="toggle_episode"><input type="hidden" name="id" value="<?= (int)$ep['id'] ?>">
                        <button class="text-[11px] text-amber-600 px-2 py-1"><?= $ep['is_published'] ? 'مخفی‌کردن' : 'انتشار' ?></button>
                    </form>
                    <form method="post" onsubmit="return confirm('این اپیزود و فایل صوتی‌اش برای همیشه حذف شود؟')">
                        <input type="hidden" name="action" value="delete_episode"><input type="hidden" name="id" value="<?= (int)$ep['id'] ?>">
                        <button class="text-[11px] text-red-500 px-2 py-1">حذف</button>
                    </form>
                </div>
            </div>
        <?php endforeach; ?>
        </div>
    </div>
<?php endif; ?>
</div>

<?php if ($ready): ?>
<!-- ===================== مودال دسته‌بندی ===================== -->
<div id="catModal" class="hidden fixed inset-0 z-50 bg-black/60 flex items-end justify-center">
    <div class="w-full max-w-md bg-white dark:bg-zinc-900 rounded-t-3xl p-5 max-h-[90vh] overflow-y-auto">
        <div class="flex items-center justify-between mb-4">
            <h3 id="catTitle" class="text-sm font-medium text-zinc-900 dark:text-white">دسته‌ی جدید</h3>
            <button type="button" onclick="closeModals()" class="text-zinc-400 text-xl leading-none">&times;</button>
        </div>
        <form method="post" enctype="multipart/form-data" class="space-y-3">
            <input type="hidden" name="action" value="save_category">
            <input type="hidden" name="id" id="cat_id" value="">
            <div>
                <label class="block text-xs text-zinc-500 mb-1.5">نام دسته (ترجیحاً انگلیسی)</label>
                <input type="text" name="name" id="cat_name" required maxlength="120" dir="auto" class="<?= $inputCls ?>" placeholder="Grammar">
            </div>
            <?php if ($chaptersReady): ?>
            <div>
                <label class="block text-xs text-zinc-500 mb-1.5">آخرین شماره درس (درس‌ها از ۰ تا این عدد)</label>
                <input type="number" name="chapter_count" id="cat_chapter_count" min="0" step="1" value="0" required class="<?= $inputCls ?>">
            </div>
            <?php endif; ?>
            <div>
                <label class="block text-xs text-zinc-500 mb-1.5">گروه (اختیاری) — مثلاً <span dir="ltr">Family</span> برای Family 1، Family 2، ...</label>
                <input type="text" name="group_name" id="cat_group" maxlength="120" dir="auto" list="groupList" autocomplete="off" class="<?= $inputCls ?>" placeholder="Family">
                <datalist id="groupList">
                    <?php foreach (array_unique(array_filter(array_column($categories, 'group_name'))) as $g): ?><option value="<?= e($g) ?>"><?php endforeach; ?>
                </datalist>
                <p class="text-[10px] text-zinc-400 mt-1">دسته‌هایی که گروه یکسان دارند، برای والدین زیر یک دکمه‌ی گروه جمع می‌شوند و با کلیک روی آن باز می‌شوند.</p>
            </div>
            <div>
                <label class="block text-xs text-zinc-500 mb-1.5">ترتیب نمایش کتاب در فهرست (عدد کوچک‌تر بالاتر)</label>
                <input type="number" name="sort_order" id="cat_sort" value="0" class="<?= $inputCls ?>">
            </div>
            <div>
                <label class="block text-xs text-zinc-500 mb-1.5">کاور دسته (jpg / png / webp، حداکثر ۵ مگابایت)</label>
                <input type="file" name="cover" accept="image/jpeg,image/png,image/webp" class="text-xs text-zinc-500 w-full">
            </div>
            <label id="cat_rm_wrap" class="hidden flex items-center gap-2 text-xs text-zinc-500"><input type="checkbox" name="remove_cover" value="1"> حذف کاور فعلی</label>
            <button type="submit" class="w-full bg-zinc-900 dark:bg-white text-white dark:text-zinc-900 rounded-xl py-3 text-sm font-medium">ذخیره</button>
        </form>
    </div>
</div>

<!-- ===================== مودال اپیزود ===================== -->
<div id="epModal" class="hidden fixed inset-0 z-50 bg-black/60 flex items-end justify-center">
    <div class="w-full max-w-md bg-white dark:bg-zinc-900 rounded-t-3xl p-5 max-h-[92vh] overflow-y-auto">
        <div class="flex items-center justify-between mb-4">
            <h3 id="epTitle" class="text-sm font-medium text-zinc-900 dark:text-white">اپیزود جدید</h3>
            <button type="button" onclick="closeModals()" class="text-zinc-400 text-xl leading-none">&times;</button>
        </div>
        <form method="post" enctype="multipart/form-data" class="space-y-3" id="epForm">
            <input type="hidden" name="action" value="save_episode">
            <input type="hidden" name="id" id="ep_id" value="">
            <input type="hidden" name="duration_seconds" id="ep_duration" value="0">
            <div>
                <label class="block text-xs text-zinc-500 mb-1.5">عنوان</label>
                <input type="text" name="title" id="ep_title" required maxlength="200" dir="auto" class="<?= $inputCls ?>" placeholder="Lesson 1 – Greetings">
            </div>
            <div>
                <label class="block text-xs text-zinc-500 mb-1.5">دسته‌بندی</label>
                <select name="category_id" id="ep_cat" class="<?= $inputCls ?>" <?= $chaptersReady ? 'onchange="updateEpisodeChapter(0)"' : '' ?>>
                    <option value="0">بدون دسته</option>
                    <?php foreach ($categories as $c): ?><option value="<?= (int)$c['id'] ?>"><?= e($c['name']) ?></option><?php endforeach; ?>
                </select>
            </div>
            <?php if ($chaptersReady): ?>
            <div>
                <label class="block text-xs text-zinc-500 mb-1.5">درس</label>
                <select name="chapter_number" id="ep_chapter" class="<?= $inputCls ?>">
                    <option value="">ابتدا کتاب را انتخاب کنید</option>
                </select>
            </div>
            <?php endif; ?>
            <div>
                <label class="block text-xs text-zinc-500 mb-1.5">توضیحات (اختیاری)</label>
                <textarea name="description" id="ep_desc" rows="3" dir="auto" class="<?= $inputCls ?>"></textarea>
            </div>
            <div>
                <label class="block text-xs text-zinc-500 mb-1.5">متن پادکست — Lyrics (اختیاری)</label>
                <textarea name="lyrics" id="ep_lyrics" rows="8" dir="auto" class="<?= $inputCls ?>" placeholder="هر جمله را در یک خط جدید بنویسید..."></textarea>
                <p class="text-[10px] text-zinc-400 mt-1">این متن در پخش‌کننده‌ی والدین زیر پادکست نمایش داده می‌شود. خطوط جدید حفظ می‌شوند.</p>
            </div>
            <div>
                <label class="block text-xs text-zinc-500 mb-1.5">فایل صوتی <span id="ep_audio_hint" class="text-zinc-400">(mp3, m4a, aac, wav, ogg, opus, flac)</span></label>
                <input type="file" name="audio" id="ep_audio" accept="audio/*,.mp3,.m4a,.aac,.wav,.ogg,.opus,.flac" class="text-xs text-zinc-500 w-full">
                <p class="text-[10px] text-zinc-400 mt-1">سقف آپلود فعلی هاست: <?= e($phpMaxUpload) ?> (post: <?= e($phpMaxPost) ?>). مدت زمان به‌صورت خودکار تشخیص داده می‌شود.</p>
            </div>
            <div>
                <label class="block text-xs text-zinc-500 mb-1.5">کاور اپیزود (jpg / png / webp، حداکثر ۵ مگابایت)</label>
                <input type="file" name="cover" accept="image/jpeg,image/png,image/webp" class="text-xs text-zinc-500 w-full">
            </div>
            <label id="ep_rm_wrap" class="hidden flex items-center gap-2 text-xs text-zinc-500"><input type="checkbox" name="remove_cover" value="1"> حذف کاور فعلی</label>
            <label class="flex items-center gap-2 text-xs text-zinc-700 dark:text-zinc-300"><input type="checkbox" name="is_published" id="ep_pub" value="1" checked> منتشر شود (برای دانش‌آموزان قابل مشاهده باشد)</label>
            <div id="uploadProgress" class="hidden">
                <div class="h-2 bg-zinc-200 dark:bg-zinc-700 rounded-full overflow-hidden"><div id="uploadBar" class="h-full bg-fuchsia-500 w-0 transition-all"></div></div>
                <p id="uploadPct" class="text-[11px] text-zinc-400 mt-1 text-center">در حال آپلود…</p>
            </div>
            <button type="submit" id="epSubmit" class="w-full bg-zinc-900 dark:bg-white text-white dark:text-zinc-900 rounded-xl py-3 text-sm font-medium">ذخیره‌ی اپیزود</button>
        </form>
    </div>
</div>

<script>
const $ = id => document.getElementById(id);
function closeModals() { $('catModal').classList.add('hidden'); $('epModal').classList.add('hidden'); }

function openCategory(c) {
    const f = $('catModal').querySelector('form'); f.reset();
    $('catTitle').textContent = c ? 'ویرایش دسته' : 'دسته‌ی جدید';
    $('cat_id').value = c ? c.id : '';
    $('cat_name').value = c ? c.name : '';
    $('cat_sort').value = c ? c.sort_order : 0;
    $('cat_group').value = c && c.group_name ? c.group_name : '';
    if ($('cat_chapter_count')) $('cat_chapter_count').value = c ? (c.chapter_count || 0) : 0;
    $('cat_rm_wrap').classList.toggle('hidden', !(c && c.cover_path));
    $('catModal').classList.remove('hidden');
}

const SELECTED_CAT = <?= ctype_digit((string)$selCat) ? (int)$selCat : 0 ?>;   // کتابِ انتخاب‌شده؛ اپیزود جدید در همین کتاب ساخته می‌شود
<?php if ($chaptersReady): ?>
const CATEGORY_CHAPTERS = <?= json_encode(array_column(array_map(fn($c) => ['id' => (int)$c['id'], 'chapter_count' => (int)$c['chapter_count']], $categories), 'chapter_count', 'id'), JSON_UNESCAPED_UNICODE | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
function updateEpisodeChapter(chapterNumber) {
    const select = $('ep_chapter');
    const categoryId = $('ep_cat').value;
    select.innerHTML = '';
    if (!categoryId || CATEGORY_CHAPTERS[categoryId] === undefined) {
        select.add(new Option('ابتدا کتاب را انتخاب کنید', ''));
        select.disabled = true;
        return;
    }
    select.disabled = false;
    select.add(new Option('بدون درس', ''));
    for (let chapter = 0; chapter <= CATEGORY_CHAPTERS[categoryId]; chapter++) {
        select.add(new Option('درس ' + chapter, String(chapter)));
    }
    select.value = chapterNumber === null || chapterNumber === undefined ? '' : String(chapterNumber);
}
<?php endif; ?>
function openEpisode(ep) {
    $('epForm').reset();
    $('uploadProgress').classList.add('hidden');
    $('epSubmit').disabled = false;
    $('epTitle').textContent = ep ? 'ویرایش اپیزود' : 'اپیزود جدید';
    $('ep_id').value = ep ? ep.id : '';
    $('ep_title').value = ep ? ep.title : '';
    const categoryId = ep && ep.category_id ? String(ep.category_id) : (ep ? '0' : (SELECTED_CAT > 0 ? String(SELECTED_CAT) : '0'));
    $('ep_cat').value = categoryId;
    <?php if ($chaptersReady): ?>
    updateEpisodeChapter(ep ? ep.chapter_number : (categoryId !== '0' ? 0 : null));
    <?php endif; ?>
    $('ep_desc').value = ep ? (ep.description || '') : '';
    $('ep_lyrics').value = ep ? (ep.lyrics || '') : '';
    $('ep_pub').checked = ep ? String(ep.is_published) === '1' : true;
    $('ep_duration').value = ep ? ep.duration_seconds : 0;
    $('ep_audio').required = !ep;
    $('ep_audio_hint').textContent = ep ? '(فقط برای جایگزینی فایل فعلی انتخاب کنید)' : '(mp3, m4a, aac, wav, ogg, opus, flac)';
    $('ep_rm_wrap').classList.toggle('hidden', !(ep && ep.cover_path));
    $('epModal').classList.remove('hidden');
}

// مدت زمان فایل صوتی را در مرورگر بخوان و همراه فرم بفرست
$('ep_audio').addEventListener('change', function () {
    const file = this.files && this.files[0];
    if (!file) return;
    const url = URL.createObjectURL(file);
    const a = new Audio();
    a.preload = 'metadata';
    a.onloadedmetadata = () => {
        if (isFinite(a.duration) && a.duration > 0) $('ep_duration').value = Math.round(a.duration);
        URL.revokeObjectURL(url);
    };
    a.onerror = () => URL.revokeObjectURL(url);
    a.src = url;
});

// آپلود با نوار پیشرفت (فایل‌های صوتی بزرگ‌اند)
$('epForm').addEventListener('submit', function (ev) {
    const hasFile = ($('ep_audio').files && $('ep_audio').files.length) || (this.querySelector('[name=cover]').files.length);
    if (!hasFile || !window.XMLHttpRequest || !window.FormData) return; // بدون فایل: ارسال معمولی
    ev.preventDefault();
    $('epSubmit').disabled = true;
    $('uploadProgress').classList.remove('hidden');
    const xhr = new XMLHttpRequest();
    xhr.open('POST', location.href);
    xhr.upload.onprogress = e => {
        if (e.lengthComputable) {
            const p = Math.round(e.loaded / e.total * 100);
            $('uploadBar').style.width = p + '%';
            $('uploadPct').textContent = p + '٪ آپلود شد…';
        }
    };
    xhr.onload = () => { document.open(); document.write(xhr.responseText); document.close(); };
    xhr.onerror = () => { $('epSubmit').disabled = false; $('uploadPct').textContent = 'خطا در ارتباط با سرور؛ دوباره تلاش کنید.'; };
    xhr.send(new FormData(this));
});
</script>
<?php endif; ?>

<?= theme_toggle_script() ?>
</body>
</html>
