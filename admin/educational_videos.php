<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/ui.php';
require_once __DIR__ . '/../includes/educational_features.php';
require_role(['admin']);

function educational_video_ini_limit_bytes(string $limit): int
{
    if (!preg_match('/^\s*(\d+(?:\.\d+)?)\s*([KMG]?)\s*$/i', $limit, $match)) return 0;
    $multiplier = match (strtoupper($match[2])) {
        'K' => 1024,
        'M' => 1048576,
        'G' => 1073741824,
        default => 1,
    };
    return (int)((float)$match[1] * $multiplier);
}

$phpMaxUpload = (string)ini_get('upload_max_filesize');
$phpMaxPost = (string)ini_get('post_max_size');
$maxPostBytes = educational_video_ini_limit_bytes($phpMaxPost);
$ready = educational_features_ready($pdo);
$catalogReady = $ready && educational_video_catalog_ready($pdo);
$uploadsReady = $ready && educational_video_uploads_ready($pdo);
$coversReady = $ready && educational_video_covers_ready($pdo);
$flash = '';
$errors = [];

if ($ready && $_SERVER['REQUEST_METHOD'] === 'POST'
    && $maxPostBytes > 0
    && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > $maxPostBytes
    && empty($_POST) && empty($_FILES)) {
    $errors[] = 'حجم فایل از سقف درخواست هاست بیشتر است (post_max_size: ' . $phpMaxPost . ').';
}

if ($ready && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    if ($action === 'save_category') {
        $id = (int)($_POST['id'] ?? 0);
        $name = mb_substr(trim((string)($_POST['name'] ?? '')), 0, 150);
        $sort = max(0, (int)($_POST['sort_order'] ?? 0));
        $groupName = $catalogReady ? mb_substr(trim((string)($_POST['group_name'] ?? '')), 0, 120) : '';
        $chapterCount = $catalogReady ? filter_var(trim((string)($_POST['chapter_count'] ?? '0')), FILTER_VALIDATE_INT) : 0;
        if ($name === '') $errors[] = 'نام کتاب الزامی است.';
        if ($catalogReady && ($chapterCount === false || $chapterCount < 0)) $errors[] = 'آخرین شمارهٔ درس باید عددی بزرگ‌تر یا مساوی صفر باشد.';
        if ($catalogReady && $id > 0 && $chapterCount !== false) {
            $assigned = $pdo->prepare("SELECT COUNT(*) FROM educational_videos WHERE category_id=? AND chapter_number>?");
            $assigned->execute([$id, $chapterCount]);
            if ((int)$assigned->fetchColumn() > 0) $errors[] = 'ابتدا شمارهٔ درس ویدیوهای این کتاب را به محدودهٔ جدید منتقل کنید.';
        }
        $coverFile = $_FILES['cover'] ?? [];
        $hasCover = (int)($coverFile['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
        if ($hasCover && !$coversReady) $errors[] = 'برای ذخیرهٔ کاور، migration شمارهٔ ۱۷ را اجرا کنید.';
        $newCover = null;
        if (!$errors && $hasCover) {
            $upload = educational_video_save_cover_upload($coverFile);
            if (!$upload['ok']) $errors[] = $upload['error'];
            else $newCover = $upload['path'];
        }
        if (!$errors) {
            $oldCover = null;
            if ($id > 0) {
                $st = $pdo->prepare("SELECT " . ($coversReady ? 'cover_path' : 'NULL AS cover_path') . " FROM educational_video_categories WHERE id=?");
                $st->execute([$id]);
                $oldCover = $st->fetchColumn();
                if ($oldCover === false) $errors[] = 'کتاب ویدیو پیدا نشد.';
            }
        }
        if (!$errors) {
            try {
                $coverPath = $newCover ?? (!empty($_POST['remove_cover']) ? null : $oldCover);
                if ($id > 0) {
                    if ($catalogReady) {
                        $pdo->prepare("UPDATE educational_video_categories SET name=?, group_name=?, chapter_count=?, sort_order=? WHERE id=?")
                            ->execute([$name, $groupName !== '' ? $groupName : null, $chapterCount, $sort, $id]);
                    } else {
                        $pdo->prepare("UPDATE educational_video_categories SET name=?, sort_order=? WHERE id=?")->execute([$name, $sort, $id]);
                    }
                    if ($coversReady && ($newCover !== null || !empty($_POST['remove_cover']))) {
                        $pdo->prepare("UPDATE educational_video_categories SET cover_path=? WHERE id=?")->execute([$coverPath, $id]);
                    }
                    if ($coversReady && $oldCover && $oldCover !== $coverPath) educational_video_delete_file($oldCover);
                    $flash = 'کتاب ویدیوها ذخیره شد.';
                } elseif ($catalogReady) {
                    if ($coversReady) {
                        $pdo->prepare("INSERT INTO educational_video_categories (name, group_name, chapter_count, sort_order, cover_path) VALUES (?,?,?,?,?)")
                            ->execute([$name, $groupName !== '' ? $groupName : null, $chapterCount, $sort, $newCover]);
                    } else {
                        $pdo->prepare("INSERT INTO educational_video_categories (name, group_name, chapter_count, sort_order) VALUES (?,?,?,?)")
                            ->execute([$name, $groupName !== '' ? $groupName : null, $chapterCount, $sort]);
                    }
                    $flash = 'کتاب جدید اضافه شد.';
                } elseif ($coversReady) {
                    $pdo->prepare("INSERT INTO educational_video_categories (name, sort_order, cover_path) VALUES (?,?,?)")->execute([$name, $sort, $newCover]);
                    $flash = 'کتاب جدید اضافه شد.';
                } else {
                    $pdo->prepare("INSERT INTO educational_video_categories (name, sort_order) VALUES (?,?)")->execute([$name, $sort]);
                    $flash = 'کتاب جدید اضافه شد.';
                }
            } catch (Throwable $e) {
                if ($newCover) educational_video_delete_file($newCover);
                throw $e;
            }
        } elseif ($newCover) {
            educational_video_delete_file($newCover);
        }
    }
    if ($action === 'delete_category') {
        $id = (int)($_POST['id'] ?? 0);
        $oldCover = null;
        if ($coversReady) {
            $st = $pdo->prepare("SELECT cover_path FROM educational_video_categories WHERE id=?");
            $st->execute([$id]);
            $oldCover = $st->fetchColumn() ?: null;
        }
        $pdo->prepare("UPDATE educational_videos SET category_id=NULL WHERE category_id=?")->execute([$id]);
        $pdo->prepare("DELETE FROM educational_video_categories WHERE id=?")->execute([$id]);
        if ($oldCover) educational_video_delete_file($oldCover);
        $flash = 'کتاب حذف شد؛ ویدیوها بدون کتاب باقی ماندند.';
    }
    if ($action === 'save_video') {
        $id = (int)($_POST['id'] ?? 0);
        $categoryId = (int)($_POST['category_id'] ?? 0);
        $categoryGroup = mb_substr(trim((string)($_POST['category_group'] ?? '')), 0, 120);
        $title = mb_substr(trim((string)($_POST['title'] ?? '')), 0, 200);
        $url = trim((string)($_POST['aparat_url'] ?? ''));
        $embedUrl = $url !== '' ? aparat_embed_url($url) : null;
        $chapter = trim((string)($_POST['chapter_number'] ?? ''));
        $chapterNumber = $chapter === '' ? null : filter_var($chapter, FILTER_VALIDATE_INT);
        $sort = max(0, (int)($_POST['sort_order'] ?? 0));
        $published = !empty($_POST['is_published']) ? 1 : 0;
        $videoFile = $_FILES['video'] ?? [];
        $coverFile = $_FILES['cover'] ?? [];
        $hasVideoFile = (int)($videoFile['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
        $hasCover = (int)($coverFile['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;

        if ($title === '') $errors[] = 'عنوان ویدیو الزامی است.';
        if ($url !== '' && $embedUrl === null) $errors[] = 'لینک آپارات معتبر نیست؛ لینک ویدیو یا کد embed آپارات را وارد کنید.';
        if ($url !== '' && $hasVideoFile) $errors[] = 'فایل ویدیو یا لینک آپارات را وارد کنید؛ هر دو را هم‌زمان انتخاب نکنید.';
        if (!$hasVideoFile && $url === '' && $id === 0) $errors[] = 'برای ویدیوی جدید فایل ویدیو یا لینک آپارات الزامی است.';
        if ($hasVideoFile && !$uploadsReady) $errors[] = 'برای بارگذاری مستقیم ویدیو ابتدا migration شمارهٔ ۱۶ را اجرا کنید.';
        if ($hasCover && !$coversReady) $errors[] = 'برای ذخیرهٔ کاور، migration شمارهٔ ۱۷ را اجرا کنید.';
        if ($chapterNumber !== null && ($chapterNumber === false || $chapterNumber < 0)) $errors[] = 'شمارهٔ درس معتبر نیست.';

        $category = null;
        if ($categoryId > 0) {
            $categoryColumns = $catalogReady ? 'chapter_count, group_name, name' : 'id AS chapter_count, NULL AS group_name, name';
            $st = $pdo->prepare("SELECT $categoryColumns FROM educational_video_categories WHERE id=?");
            $st->execute([$categoryId]);
            $category = $st->fetch() ?: null;
            if (!$category) {
                $errors[] = 'کتاب ویدیو معتبر نیست.';
            } else {
                $expectedGroup = trim((string)($category['group_name'] ?? '')) ?: trim((string)$category['name']);
                if ($categoryGroup === '' || $categoryGroup !== $expectedGroup) $errors[] = 'دسته‌بندی انتخاب‌شده با کتاب انتخابی مطابقت ندارد.';
                if ($catalogReady && $chapterNumber !== null && $chapterNumber > (int)$category['chapter_count']) $errors[] = 'شمارهٔ درس خارج از محدودهٔ درس‌های این کتاب است.';
            }
        } else {
            $errors[] = 'برای ویدیو ابتدا دوره و کتاب را انتخاب کنید.';
        }

        $oldVideo = null;
        if (!$errors) {
            if ($id > 0) {
                $oldColumns = ($uploadsReady ? 'video_path, video_mime, file_size' : 'NULL AS video_path, NULL AS video_mime, 0 AS file_size')
                    . ', aparat_url' . ($coversReady ? ', cover_path' : ', NULL AS cover_path');
                $st = $pdo->prepare("SELECT $oldColumns FROM educational_videos WHERE id=?");
                $st->execute([$id]);
                $oldVideo = $st->fetch() ?: null;
                if (!$oldVideo) $errors[] = 'ویدیوی موردنظر پیدا نشد.';
            }
        }

        $newUpload = null;
        $newCover = null;
        if (!$errors && $hasVideoFile) {
            $newUpload = educational_video_save_upload($videoFile);
            if (!$newUpload['ok']) $errors[] = $newUpload['error'];
        }
        if (!$errors && $hasCover) {
            $upload = educational_video_save_cover_upload($coverFile);
            if (!$upload['ok']) $errors[] = $upload['error'];
            else $newCover = $upload['path'];
        }
        if (!$errors) {
            $videoPath = $newUpload['path'] ?? ($embedUrl !== null ? null : ($oldVideo['video_path'] ?? null));
            $videoMime = $newUpload['mime'] ?? ($embedUrl !== null ? null : ($oldVideo['video_mime'] ?? null));
            $fileSize = $newUpload['size'] ?? ($embedUrl !== null ? 0 : (int)($oldVideo['file_size'] ?? 0));
            $savedUrl = $newUpload ? null : ($embedUrl ?? ($oldVideo['aparat_url'] ?? null));
            if (!$videoPath && !$savedUrl) $errors[] = 'فایل ویدیو یا لینک آپارات موجود نیست.';
            $coverPath = $newCover ?? (!empty($_POST['remove_cover']) ? null : ($oldVideo['cover_path'] ?? null));
        }
        if (!$errors) {
            try {
                if ($id > 0) {
                    if ($uploadsReady) {
                        $sql = "UPDATE educational_videos SET category_id=?, title=?, aparat_url=?, video_path=?, video_mime=?, file_size=?, chapter_number=?, sort_order=?, is_published=?";
                    } else {
                        $sql = "UPDATE educational_videos SET category_id=?, title=?, aparat_url=?, chapter_number=?, sort_order=?, is_published=?";
                    }
                    $params = [$categoryId, $title, $savedUrl];
                    if ($uploadsReady) array_push($params, $videoPath, $videoMime, $fileSize);
                    array_push($params, $chapterNumber, $sort, $published);
                    if ($coversReady) {
                        $sql .= ', cover_path=?';
                        $params[] = $coverPath;
                    }
                    $pdo->prepare($sql . ' WHERE id=?')->execute(array_merge($params, [$id]));
                    if (!empty($oldVideo['video_path']) && $oldVideo['video_path'] !== $videoPath) educational_video_delete_file($oldVideo['video_path']);
                    if (!empty($oldVideo['cover_path']) && $oldVideo['cover_path'] !== $coverPath) educational_video_delete_file($oldVideo['cover_path']);
                    $flash = 'ویدیو ذخیره شد.';
                } elseif ($uploadsReady) {
                    if ($coversReady) {
                        $pdo->prepare("INSERT INTO educational_videos (category_id,title,aparat_url,video_path,video_mime,file_size,chapter_number,sort_order,is_published,created_by,cover_path)
                                       VALUES (?,?,?,?,?,?,?,?,?,?,?)")
                            ->execute([$categoryId, $title, $savedUrl, $videoPath, $videoMime, $fileSize, $chapterNumber, $sort, $published, (int)current_user()['id'], $coverPath]);
                    } else {
                        $pdo->prepare("INSERT INTO educational_videos (category_id,title,aparat_url,video_path,video_mime,file_size,chapter_number,sort_order,is_published,created_by)
                                       VALUES (?,?,?,?,?,?,?,?,?,?)")
                            ->execute([$categoryId, $title, $savedUrl, $videoPath, $videoMime, $fileSize, $chapterNumber, $sort, $published, (int)current_user()['id']]);
                    }
                    $flash = 'ویدیوی آموزشی اضافه شد.';
                } else {
                    if ($coversReady) {
                        $pdo->prepare("INSERT INTO educational_videos (category_id,title,aparat_url,chapter_number,sort_order,is_published,created_by,cover_path)
                                       VALUES (?,?,?,?,?,?,?,?)")
                            ->execute([$categoryId, $title, $savedUrl, $chapterNumber, $sort, $published, (int)current_user()['id'], $coverPath]);
                    } else {
                        $pdo->prepare("INSERT INTO educational_videos (category_id,title,aparat_url,chapter_number,sort_order,is_published,created_by)
                                       VALUES (?,?,?,?,?,?,?)")
                            ->execute([$categoryId, $title, $savedUrl, $chapterNumber, $sort, $published, (int)current_user()['id']]);
                    }
                    $flash = 'ویدیوی آموزشی اضافه شد.';
                }
            } catch (Throwable $e) {
                if ($newUpload && $newUpload['ok']) educational_video_delete_file($newUpload['path']);
                if ($newCover) educational_video_delete_file($newCover);
                throw $e;
            }
        } else {
            if ($newUpload && $newUpload['ok']) educational_video_delete_file($newUpload['path']);
            if ($newCover) educational_video_delete_file($newCover);
        }
    }
    if ($action === 'toggle_video') {
        $id = (int)($_POST['id'] ?? 0);
        $pdo->prepare("UPDATE educational_videos SET is_published=1-is_published WHERE id=?")->execute([$id]);
        $flash = 'وضعیت انتشار ویدیو تغییر کرد.';
    }
    if ($action === 'delete_video') {
        $id = (int)($_POST['id'] ?? 0);
        $oldFiles = [];
        if ($uploadsReady || $coversReady) {
            $columns = ($uploadsReady ? 'video_path' : 'NULL AS video_path')
                . ($coversReady ? ', cover_path' : ', NULL AS cover_path');
            $st = $pdo->prepare("SELECT $columns FROM educational_videos WHERE id=?");
            $st->execute([$id]);
            $oldFiles = $st->fetch() ?: [];
        }
        $pdo->prepare("DELETE FROM educational_videos WHERE id=?")->execute([$id]);
        if (!empty($oldFiles['video_path'])) educational_video_delete_file($oldFiles['video_path']);
        if (!empty($oldFiles['cover_path'])) educational_video_delete_file($oldFiles['cover_path']);
        $flash = 'ویدیو حذف شد.';
    }
}

$categories = [];
$videos = [];
$editVideo = null;
$stats = ['videos' => 0, 'published' => 0, 'categories' => 0, 'bytes' => 0];
$selectedCategory = isset($_GET['category']) ? (string)$_GET['category'] : null;
$selectedChapter = trim((string)($_GET['chapter'] ?? ''));
if ($ready) {
    $categories = $pdo->query("
        SELECT c.*,
               COUNT(v.id) AS video_count,
               SUM(CASE WHEN v.is_published=1 THEN 1 ELSE 0 END) AS published_count
        FROM educational_video_categories c
        LEFT JOIN educational_videos v ON v.category_id=c.id
        GROUP BY c.id
        ORDER BY c.sort_order, c.name
    ")->fetchAll();
    if (!$catalogReady) {
        foreach ($categories as &$category) {
            $category['group_name'] = null;
            $category['chapter_count'] = 0;
        }
        unset($category);
    }
    $categoryIds = array_map('strval', array_column($categories, 'id'));
    if ($selectedCategory !== null && $selectedCategory !== 'all' && $selectedCategory !== 'none' && !in_array($selectedCategory, $categoryIds, true)) {
        $selectedCategory = null;
    }
    $stats['categories'] = count($categories);
    $statsSql = "SELECT COUNT(*) AS total, COALESCE(SUM(is_published=1),0) AS published"
        . ($uploadsReady ? ', COALESCE(SUM(file_size),0) AS bytes' : ', 0 AS bytes')
        . " FROM educational_videos";
    $statsRow = $pdo->query($statsSql)->fetch();
    $stats['videos'] = (int)$statsRow['total'];
    $stats['published'] = (int)$statsRow['published'];
    $stats['bytes'] = (int)$statsRow['bytes'];

    if ($selectedCategory !== null) {
        $where = [];
        $params = [];
        if ($selectedCategory === 'none') {
            $where[] = 'v.category_id IS NULL';
        } elseif ($selectedCategory !== 'all') {
            $where[] = 'v.category_id=?';
            $params[] = (int)$selectedCategory;
        }
        if ($selectedChapter === 'none') {
            $where[] = 'v.chapter_number IS NULL';
        } elseif ($selectedChapter !== '') {
            $where[] = 'v.chapter_number=?';
            $params[] = (int)$selectedChapter;
        }
        $whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';
        $videoStmt = $pdo->prepare("
            SELECT v.*, c.name AS category_name, " . ($catalogReady ? "c.group_name" : "NULL AS group_name") . "
            FROM educational_videos v
            LEFT JOIN educational_video_categories c ON c.id=v.category_id
            $whereSql
            ORDER BY v.chapter_number IS NULL, v.chapter_number, v.sort_order, v.created_at DESC, v.id DESC
        ");
        $videoStmt->execute($params);
        $videos = $videoStmt->fetchAll();
    }

    $editId = (int)($_GET['edit'] ?? 0);
    if ($editId > 0) {
        $editStmt = $pdo->prepare("SELECT * FROM educational_videos WHERE id=?");
        $editStmt->execute([$editId]);
        $editVideo = $editStmt->fetch() ?: null;
    }
}
$chapterLabel = static function (string $chapter): string {
    return $chapter === 'none' ? 'بدون درس' : 'درس ' . ui_fa_digits($chapter);
};
$filterUrl = static function (?string $category = null, string $chapter = ''): string {
    $query = [];
    if ($category !== null) $query['category'] = $category;
    if ($chapter !== '') $query['chapter'] = $chapter;
    return 'educational_videos.php' . ($query ? '?' . http_build_query($query) : '');
};
$videoGroups = [];
foreach ($videos as $video) {
    $key = $video['chapter_number'] === null ? 'none' : (string)(int)$video['chapter_number'];
    $videoGroups[$key][] = $video;
}
$categoryGroups = [];
foreach ($categories as $category) {
    $group = trim((string)($category['group_name'] ?? ''));
    $key = $group !== '' ? $group : "\0" . (int)$category['id'];
    if (!isset($categoryGroups[$key])) $categoryGroups[$key] = ['name' => $group, 'items' => []];
    $categoryGroups[$key]['items'][] = $category;
}
$videoCategoryNames = [];
foreach ($categories as $category) {
    $name = trim((string)($category['group_name'] ?? '')) ?: trim((string)$category['name']);
    if ($name !== '' && !in_array($name, $videoCategoryNames, true)) $videoCategoryNames[] = $name;
}
usort($videoCategoryNames, 'strnatcasecmp');
foreach ($categoryGroups as &$categoryGroup) {
    usort($categoryGroup['items'], static fn($a, $b) => strnatcasecmp((string)$a['name'], (string)$b['name']));
}
unset($categoryGroup);
$fmtMb = static function (int $bytes): string {
    return $bytes >= 1073741824 ? round($bytes / 1073741824, 2) . ' GB' : round($bytes / 1048576, 1) . ' MB';
};
$appName = get_settings()['app_name'] ?? 'آموزشگاه زبان';

function educational_video_admin_category_row(array $category, ?string $selectedCategory, bool $coversReady): void
{
    $coverPath = $coversReady ? (string)($category['cover_path'] ?? '') : '';
    ?>
    <article class="ev-admin-category <?= $selectedCategory === (string)$category['id'] ? 'ring-2 ring-violet-300' : '' ?>">
        <a href="educational_videos.php?category=<?= (int)$category['id'] ?>#videos" class="ev-admin-category-cover">
            <?php if ($coverPath !== ''): ?>
                <img src="../educational_videos/media.php?type=category_cover&amp;id=<?= (int)$category['id'] ?>" alt="" loading="lazy">
            <?php else: ?>
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" class="w-7 h-7" aria-hidden="true"><path d="M4 5.5A2.5 2.5 0 0 1 6.5 3H20v17H6.5A2.5 2.5 0 0 1 4 17.5z"/><path d="M4 17.5A2.5 2.5 0 0 1 6.5 15H20"/></svg>
            <?php endif; ?>
        </a>
        <a href="educational_videos.php?category=<?= (int)$category['id'] ?>#videos" class="min-w-0 flex-1">
            <p class="ev-admin-category-title truncate"><?= e((string)$category['name']) ?></p>
            <p class="ev-admin-category-meta">
                <?= !empty($category['group_name']) ? 'گروه: ' . e((string)$category['group_name']) . ' · ' : '' ?>
                <?= ui_fa_digits((string)$category['chapter_count']) ?> درس · <?= ui_fa_digits((string)$category['video_count']) ?> ویدیو — نمایش فایل‌ها ←
            </p>
        </a>
        <div class="ev-admin-category-actions">
            <button type="button" class="text-blue-500" onclick='openCategory(<?= json_encode($category, JSON_UNESCAPED_UNICODE | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP) ?>)'>ویرایش</button>
            <form method="post" onsubmit="return confirm('این کتاب حذف شود؟ ویدیوهایش بدون کتاب باقی می‌مانند.')">
                <input type="hidden" name="action" value="delete_category">
                <input type="hidden" name="id" value="<?= (int)$category['id'] ?>">
                <button type="submit" class="text-rose-500">حذف</button>
            </form>
        </div>
    </article>
    <?php
}
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" class="<?= html_theme_class() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>مدیریت ویدیوهای آموزشی | <?= e($appName) ?></title>
    <link rel="manifest" href="<?= BASE_URL ?>/manifest.php">
    <link href="../assets/css/style.css" rel="stylesheet">
    <link href="../assets/css/admin-desktop-scale.css?v=<?= (int)filemtime(__DIR__ . '/../assets/css/admin-desktop-scale.css') ?>" rel="stylesheet">
    <script src="../assets/js/tailwind.js"></script>
    <script>tailwind.config = { darkMode: 'class' };</script>
</head>
<body class="bg-zinc-100 dark:bg-zinc-950">
<style>
.ev-admin{padding:14px 14px 34px;background:radial-gradient(ellipse at 50% 0,rgba(168,85,247,.1),transparent 40%),#fafafa}
html.dark .ev-admin{background:radial-gradient(ellipse at 50% 0,rgba(168,85,247,.15),transparent 40%),#09090b}
.ev-admin-hero{position:relative;isolation:isolate;overflow:hidden;padding:21px 19px;border:1px solid rgba(255,255,255,.16);border-radius:26px;color:#fff;background:linear-gradient(125deg,#312e81,#7c3aed 54%,#c026d3);box-shadow:0 18px 40px rgba(109,40,217,.2)}
.ev-admin-hero:after{content:"";position:absolute;z-index:-1;width:180px;height:180px;left:-40px;top:-115px;border-radius:50%;background:#67e8f9;filter:blur(70px);opacity:.45}
.ev-admin-hero-kicker{font-size:10px;font-weight:800;color:#f5d0fe}
.ev-admin-hero h2{margin:8px 0 4px;font-size:19px;font-weight:900}
.ev-admin-hero p{margin:0;color:rgba(255,255,255,.75);font-size:10px;line-height:1.9}
.ev-admin-stats{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:7px;margin-top:17px}
.ev-admin-stat{padding:11px 4px;border:1px solid #e4e4e7;border-radius:20px;text-align:center;background:rgba(255,255,255,.82);box-shadow:0 6px 20px rgba(24,24,27,.035)}
.ev-admin-stat strong{display:block;color:#27272a;font-size:14px}.ev-admin-stat span{font-size:9px;color:#a1a1aa}
html.dark .ev-admin-stat{border-color:#3f3f46;background:#202023}html.dark .ev-admin-stat strong{color:#fafafa}
.ev-admin-section{margin-top:13px;padding:14px;border:1px solid #e4e4e7;border-radius:22px;background:#fff;box-shadow:0 7px 22px rgba(24,24,27,.035)}
html.dark .ev-admin-section{border-color:#3f3f46;background:#18181b}
.ev-admin-heading{display:flex;align-items:center;gap:9px;margin-bottom:12px}
.ev-admin-heading-icon{display:grid;place-items:center;flex:0 0 34px;width:34px;height:34px;border-radius:12px;color:#7c3aed;background:#f3e8ff}
.ev-admin-heading-icon svg{width:17px;height:17px}
html.dark .ev-admin-heading-icon{color:#e9d5ff;background:#3b0764}
.ev-admin-heading h2{margin:0;color:#18181b;font-size:13px;font-weight:900}
.ev-admin-heading p{margin:3px 0 0;color:#71717a;font-size:9px}
html.dark .ev-admin-heading h2{color:#fafafa}html.dark .ev-admin-heading p{color:#a1a1aa}
.ev-admin-category-list{display:grid;gap:8px;margin-top:12px}
.ev-admin-category{display:flex;align-items:center;gap:9px;padding:9px;border:1px solid #e4e4e7;border-radius:23px;background:linear-gradient(120deg,#fff,#faf5ff)}
html.dark .ev-admin-category{border-color:#3f3f46;background:#202023}
.ev-admin-category-meta{margin:6px 2px 0;color:#71717a;font-size:9px}
.ev-admin-category-cover{display:grid;place-items:center;flex:0 0 60px;width:60px;height:60px;overflow:hidden;border-radius:15px;color:#fff;background:linear-gradient(145deg,#8b5cf6,#0ea5e9)}
.ev-admin-category-cover img{width:100%;height:100%;object-fit:cover}
.ev-admin-category-title{font-size:13px;font-weight:700;color:#18181b}
html.dark .ev-admin-category-title{color:#fafafa}
.ev-admin-category-actions{display:flex;flex-direction:column;gap:9px;white-space:nowrap;font-size:10px;font-weight:700}
.ev-admin-modal{position:fixed;inset:0;z-index:50;display:flex;align-items:flex-end;justify-content:center;background:rgba(0,0,0,.6)}
.ev-admin-modal[hidden]{display:none}
.ev-admin-modal-card{width:100%;max-width:448px;max-height:92vh;overflow-y:auto;border-radius:28px 28px 0 0;background:#fff;padding:20px}
html.dark .ev-admin-modal-card{background:#18181b}
.ev-admin-cover-preview{display:block;width:74px;height:74px;object-fit:cover;border-radius:15px}
.ev-admin-cover-preview.hidden{display:none}
.ev-admin-btn{min-height:40px;padding:0 14px;border:0;border-radius:13px;color:#fff;background:linear-gradient(115deg,#7c3aed,#c026d3);font-size:10px;font-weight:800;box-shadow:0 5px 13px rgba(126,34,206,.17)}
.ev-admin-btn-secondary{color:#6b21a8;background:#f3e8ff;box-shadow:none}
html.dark .ev-admin-btn-secondary{color:#e9d5ff;background:#3b0764}
.ev-admin-filter{display:flex;gap:7px;overflow-x:auto;padding:2px 1px 9px;scrollbar-width:none}
.ev-admin-filter::-webkit-scrollbar{display:none}
.ev-admin-chip{flex:0 0 auto;display:flex;align-items:center;gap:6px;padding:8px 11px;border:1px solid #e4e4e7;border-radius:13px;color:#52525b;background:#fafafa;text-decoration:none;font-size:9px;font-weight:700}
.ev-admin-chip.is-active{border-color:transparent;color:#fff;background:linear-gradient(115deg,#7c3aed,#c026d3)}
html.dark .ev-admin-chip{border-color:#3f3f46;color:#d4d4d8;background:#202023}
html.dark .ev-admin-chip.is-active{border-color:transparent;color:#fff;background:linear-gradient(115deg,#7c3aed,#c026d3)}
.ev-admin-chip small{opacity:.7}
.ev-admin-input{width:100%;min-width:0;padding:10px 12px;border:1px solid #e4e4e7;border-radius:13px;color:#18181b;background:#fafafa;font-size:11px;outline:none}
.ev-admin-input:focus{border-color:#a855f7;box-shadow:0 0 0 3px rgba(168,85,247,.12)}
html.dark .ev-admin-input{border-color:#3f3f46;color:#fafafa;background:#202023}
.ev-admin-video{padding:12px;border:1px solid #e4e4e7;border-radius:17px;background:#fff}
html.dark .ev-admin-video{border-color:#3f3f46;background:#202023}
.ev-admin-video-top{display:flex;align-items:flex-start;gap:10px}
.ev-admin-video-icon{display:grid;place-items:center;flex:0 0 40px;width:40px;height:40px;border-radius:14px;color:#fff;background:linear-gradient(145deg,#8b5cf6,#d946ef);box-shadow:0 6px 13px rgba(126,34,206,.18)}
.ev-admin-video-icon svg{width:19px;height:19px}
.ev-admin-video h3{margin:1px 0 3px;color:#18181b;font-size:11px;line-height:1.7;font-weight:900}
html.dark .ev-admin-video h3{color:#fafafa}
.ev-admin-video-meta{color:#71717a;font-size:9px;line-height:1.8}
.ev-admin-status{margin-right:auto;white-space:nowrap;padding:5px 8px;border-radius:999px;font-size:8px;font-weight:800}
.ev-admin-status.is-live{color:#047857;background:#d1fae5}
.ev-admin-status.is-hidden{color:#a16207;background:#fef3c7}
.ev-admin-actions{display:flex;align-items:center;gap:8px;margin-top:10px;padding-top:9px;border-top:1px solid #f4f4f5}
html.dark .ev-admin-actions{border-color:#3f3f46}
.ev-admin-actions button{padding:4px 2px;border:0;background:none;font-size:9px;font-weight:700}
.ev-admin-empty{padding:22px 14px;border:1px dashed #d4d4d8;border-radius:17px;color:#71717a;text-align:center;font-size:10px;line-height:1.8}
.ev-admin-empty svg{display:block;width:30px;height:30px;margin:0 auto 8px;color:#a78bfa}
.ev-admin-chapter{margin-top:12px;padding:11px;border:1px solid #e4e4e7;border-radius:18px;background:rgba(250,250,250,.8)}
html.dark .ev-admin-chapter{border-color:#27272a;background:#18181b}
.ev-admin-chapter-head{display:flex;align-items:center;justify-content:space-between;margin:0 1px 9px}
.ev-admin-chapter-head strong{color:#27272a;font-size:10px}
.ev-admin-chapter-head span{color:#71717a;font-size:9px}
html.dark .ev-admin-chapter-head strong{color:#fafafa}html.dark .ev-admin-chapter-head span{color:#a1a1aa}
@media(prefers-reduced-motion:reduce){.ev-admin-chip{transition:none}}
</style>

<div class="max-w-md mx-auto min-h-screen bg-white dark:bg-zinc-900 pb-28">
<main class="ev-admin">
    <header class="sticky top-0 z-10 -mx-3 flex items-center gap-3 bg-gradient-to-l from-sky-600 via-indigo-600 to-fuchsia-600 px-4 pb-4 pt-10 text-white shadow-lg">
        <a href="dashboard.php" class="text-xl" aria-label="بازگشت">›</a>
        <h1 class="flex-1 text-base font-black">مدیریت ویدیوهای آموزشی</h1>
        <button type="button" onclick="openVideo()" class="flex h-10 items-center gap-1 rounded-full bg-fuchsia-500 px-3 text-xs font-bold shadow">
            ویدیوی جدید <span class="text-lg leading-none">＋</span>
        </button>
    </header>

    <?php if ($flash): ?><div class="mt-4 rounded-xl bg-emerald-50 px-4 py-3 text-xs text-emerald-700 dark:bg-emerald-900/20 dark:text-emerald-300"><?= e($flash) ?></div><?php endif; ?>
    <?php foreach ($errors as $error): ?><div class="mt-3 rounded-xl bg-red-50 px-4 py-3 text-xs text-red-600 dark:bg-red-900/20 dark:text-red-300"><?= e($error) ?></div><?php endforeach; ?>
    <?php if (!$ready): ?><div class="mt-4 rounded-xl bg-amber-50 px-4 py-3 text-xs leading-6 text-amber-700 dark:bg-amber-950/30 dark:text-amber-300">برای فعال‌شدن این بخش، ابتدا migration شمارهٔ ۱۴ را اجرا کنید.</div><?php endif; ?>
    <?php if ($ready && !$catalogReady): ?><div class="mt-4 rounded-xl bg-amber-50 px-4 py-3 text-xs leading-6 text-amber-700 dark:bg-amber-950/30 dark:text-amber-300">برای گروه‌بندی کتاب‌ها و تعیین تعداد درس‌ها، migration شمارهٔ ۱۵ را اجرا کنید.</div><?php endif; ?>
    <?php if ($ready && !$uploadsReady): ?><div class="mt-4 rounded-xl bg-amber-50 px-4 py-3 text-xs leading-6 text-amber-700 dark:bg-amber-950/30 dark:text-amber-300">برای بارگذاری مستقیم فایل ویدیو، migration شمارهٔ ۱۶ را اجرا کنید. تا آن زمان می‌توانید لینک آپارات ثبت کنید.</div><?php endif; ?>
    <?php if ($ready && !$coversReady): ?><div class="mt-3 rounded-xl bg-amber-50 px-4 py-3 text-xs leading-6 text-amber-700 dark:bg-amber-950/30 dark:text-amber-300">برای کاور کتاب و ویدیو، migration شمارهٔ ۱۷ را اجرا کنید.</div><?php endif; ?>

    <div class="ev-admin-stats">
        <div class="ev-admin-stat"><strong><?= ui_fa_digits((string)$stats['videos']) ?></strong><span>ویدیو</span></div>
        <div class="ev-admin-stat"><strong><?= ui_fa_digits((string)$stats['categories']) ?></strong><span>کتاب</span></div>
        <div class="ev-admin-stat"><strong><?= ui_fa_digits((string)$stats['published']) ?></strong><span>منتشرشده</span></div>
        <div class="ev-admin-stat"><strong><?= e($fmtMb((int)$stats['bytes'])) ?></strong><span>حجم</span></div>
    </div>

    <section class="mt-6 px-1">
        <div class="mb-3 flex items-center justify-between">
            <h2 class="text-sm font-black text-zinc-800 dark:text-white">دسته‌بندی‌ها</h2>
            <button type="button" onclick="openCategory()" class="text-xs font-bold text-fuchsia-600 dark:text-fuchsia-400">+ کتاب جدید</button>
        </div>
        <?php if ($catalogReady): ?>
        <datalist id="evGroupList"><?php foreach (array_unique(array_filter(array_column($categories, 'group_name'))) as $groupName): ?><option value="<?= e($groupName) ?>"><?php endforeach; ?></datalist>
        <?php endif; ?>

        <?php if ($categories): ?>
        <div class="ev-admin-category-list">
            <?php foreach ($categoryGroups as $group): ?>
                <?php if ($group['name'] !== ''): ?>
                <?php $groupOpen = false; foreach ($group['items'] as $member) if ((string)$selectedCategory === (string)$member['id']) $groupOpen = true; ?>
                <details class="overflow-hidden rounded-2xl border border-zinc-200 bg-white/80 dark:border-zinc-700 dark:bg-zinc-900/60" <?= $groupOpen ? 'open' : '' ?>>
                    <summary class="flex cursor-pointer list-none items-center justify-between px-4 py-3">
                        <span class="text-sm font-medium text-zinc-900 dark:text-white" dir="auto"><?= e($group['name']) ?></span>
                        <span class="text-[10px] text-zinc-400"><?= ui_fa_digits((string)count($group['items'])) ?> کتاب</span>
                    </summary>
                    <div class="space-y-2 px-2.5 pb-2.5">
                        <?php foreach ($group['items'] as $category) educational_video_admin_category_row($category, $selectedCategory, $coversReady); ?>
                    </div>
                </details>
                <?php else: ?>
                    <?php foreach ($group['items'] as $category) educational_video_admin_category_row($category, $selectedCategory, $coversReady); ?>
                <?php endif; ?>
            <?php endforeach; ?>
        </div>
        <?php else: ?>
        <p class="ev-admin-empty mt-3">هنوز دسته‌بندی یا کتابی نساخته‌اید. ابتدا یک کتاب اضافه کنید.</p>
        <?php endif; ?>
    </section>

    <section class="px-1 pt-7" id="videos">
        <div class="mb-3 flex items-center justify-between">
            <h2 class="text-sm font-black text-zinc-800 dark:text-white">
                <?php
                $selectedName = $selectedCategory === 'all' ? 'همهٔ ویدیوها' : ($selectedCategory === 'none' ? 'بدون کتاب' : '');
                foreach ($categories as $category) if ((string)$category['id'] === (string)$selectedCategory) $selectedName = (string)$category['name'];
                ?>
                <?= $selectedCategory === null ? 'ویدیوها' : 'ویدیوهای «' . e($selectedName) . '»' ?>
                <?php if ($selectedCategory !== null): ?><span class="text-[10px] font-normal text-zinc-400">(<?= ui_fa_digits((string)count($videos)) ?>)</span><?php endif; ?>
            </h2>
            <div class="flex items-center gap-3 text-[10px]">
                <?php if ($selectedCategory !== 'all'): ?><a href="<?= e($filterUrl('all')) ?>" class="font-bold text-fuchsia-600">نمایش همه</a><?php endif; ?>
                <a href="<?= e($filterUrl('none')) ?>" class="text-zinc-500">بدون کتاب</a>
                <?php if ($selectedCategory !== null): ?><a href="<?= e($filterUrl()) ?>" class="text-zinc-500">بستن</a><?php endif; ?>
            </div>
        </div>
        <?php if ($selectedCategory === null): ?>
            <div class="rounded-3xl border border-zinc-200 bg-gradient-to-br from-fuchsia-50 to-sky-50 px-5 py-9 text-center text-xs leading-7 text-zinc-500 dark:border-zinc-700 dark:from-zinc-800 dark:to-zinc-900">
                برای ویرایش ویدیوها، روی نام یک کتاب در بالا بزنید تا فایل‌های همان کتاب نمایش داده شوند.
            </div>
        <?php elseif (!$videos): ?>
            <div class="ev-admin-empty">ویدیویی در این کتاب نیست. با دکمهٔ «ویدیوی جدید» یک فایل اضافه کنید.</div>
        <?php else: ?>
            <div class="space-y-3">
            <?php foreach ($videoGroups as $chapter => $groupVideos): ?>
                <section class="rounded-2xl border border-zinc-200 bg-zinc-50/80 p-2.5 dark:border-zinc-700 dark:bg-zinc-900/60">
                    <div class="mb-2 flex items-center justify-between px-1">
                        <strong class="text-[11px] text-zinc-700 dark:text-white"><?= e($chapterLabel((string)$chapter)) ?></strong>
                        <span class="text-[9px] text-zinc-400"><?= ui_fa_digits((string)count($groupVideos)) ?> ویدیو</span>
                    </div>
                    <div class="space-y-2">
                    <?php foreach ($groupVideos as $video): ?>
                        <article class="rounded-2xl border border-zinc-200 bg-white p-3 dark:border-zinc-700 dark:bg-zinc-800 <?= $video['is_published'] ? '' : 'opacity-60' ?>">
                            <div class="flex items-center gap-3">
                                <div class="grid h-16 w-16 flex-shrink-0 place-items-center overflow-hidden rounded-xl bg-gradient-to-br from-violet-500 to-sky-500 text-white">
                                    <?php if ($coversReady && !empty($video['cover_path'])): ?>
                                        <img src="../educational_videos/media.php?type=video_cover&amp;id=<?= (int)$video['id'] ?>" class="h-full w-full object-cover" alt="" loading="lazy">
                                    <?php else: ?>
                                        <svg class="h-7 w-7" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M8 5v14l11-7z"/></svg>
                                    <?php endif; ?>
                                </div>
                                <div class="min-w-0 flex-1">
                                    <p class="truncate text-sm font-bold text-zinc-900 dark:text-white"><?= e((string)$video['title']) ?></p>
                                    <p class="mt-1 truncate text-[10px] text-zinc-400">
                                        <?= e((string)($video['category_name'] ?? 'بدون کتاب')) ?> · <?= e($chapterLabel($video['chapter_number'] === null ? 'none' : (string)(int)$video['chapter_number'])) ?>
                                        <?php if ($uploadsReady): ?> · <?= e($fmtMb((int)$video['file_size'])) ?><?php endif; ?>
                                    </p>
                                    <p class="mt-1 text-[10px] <?= $video['is_published'] ? 'text-emerald-500' : 'text-amber-500' ?>"><?= $video['is_published'] ? 'منتشرشده' : 'پیش‌نویس (مخفی)' ?></p>
                                </div>
                            </div>
                            <?php if ($uploadsReady && !empty($video['video_path'])): ?>
                                <video controls preload="none" class="mt-2.5 max-h-56 w-full rounded-xl bg-black" src="../educational_videos/media.php?id=<?= (int)$video['id'] ?>"></video>
                            <?php elseif (!empty($video['aparat_url'])): ?>
                                <p class="mt-2 text-[10px] text-zinc-400">ویدیوی آپارات ثبت شده است.</p>
                            <?php endif; ?>
                            <div class="ev-admin-actions">
                                <button type="button" class="text-blue-500" onclick='openVideo(<?= json_encode($video, JSON_UNESCAPED_UNICODE | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP) ?>)'>ویرایش</button>
                                <form method="post">
                                    <input type="hidden" name="action" value="toggle_video">
                                    <input type="hidden" name="id" value="<?= (int)$video['id'] ?>">
                                    <button type="submit" class="text-amber-600"><?= $video['is_published'] ? 'مخفی‌کردن' : 'انتشار' ?></button>
                                </form>
                                <form method="post" onsubmit="return confirm('این ویدیو و فایل‌هایش برای همیشه حذف شوند؟')">
                                    <input type="hidden" name="action" value="delete_video">
                                    <input type="hidden" name="id" value="<?= (int)$video['id'] ?>">
                                    <button type="submit" class="text-rose-500">حذف</button>
                                </form>
                            </div>
                        </article>
                    <?php endforeach; ?>
                    </div>
                </section>
            <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>
</main>

<div id="evCategoryModal" class="ev-admin-modal" hidden>
    <div class="ev-admin-modal-card">
        <div class="mb-4 flex items-center justify-between">
            <h3 id="evCategoryTitle" class="text-sm font-black text-zinc-900 dark:text-white">کتاب جدید</h3>
            <button type="button" onclick="closeVideoModals()" class="text-2xl leading-none text-zinc-400" aria-label="بستن">&times;</button>
        </div>
        <form method="post" enctype="multipart/form-data" id="evCategoryForm" class="space-y-3">
            <input type="hidden" name="action" value="save_category">
            <input type="hidden" name="id" id="evCategoryId" value="">
            <div>
                <label class="mb-1.5 block text-xs text-zinc-500">نام کتاب (ترجیحاً انگلیسی)</label>
                <input type="text" name="name" id="evCategoryName" required maxlength="150" dir="auto" class="ev-admin-input" placeholder="Grammar 1">
            </div>
            <?php if ($catalogReady): ?>
            <div>
                <label class="mb-1.5 block text-xs text-zinc-500">آخرین شمارهٔ درس (درس‌ها از ۰ تا این عدد)</label>
                <input type="number" name="chapter_count" id="evCategoryChapterCount" min="0" step="1" value="0" required class="ev-admin-input">
            </div>
            <div>
                <label class="mb-1.5 block text-xs text-zinc-500">دسته‌بندی (اختیاری) — مثلاً Family برای Family 1، Family 2، ...</label>
                <input type="text" name="group_name" id="evCategoryGroup" maxlength="120" dir="auto" list="evGroupList" autocomplete="off" class="ev-admin-input" placeholder="Family">
                <p class="mt-1 text-[10px] text-zinc-400">کتاب‌هایی که گروه یکسان دارند زیر یک دکمهٔ گروه جمع می‌شوند.</p>
            </div>
            <?php endif; ?>
            <div>
                <label class="mb-1.5 block text-xs text-zinc-500">ترتیب نمایش کتاب (عدد کوچک‌تر بالاتر)</label>
                <input type="number" name="sort_order" id="evCategorySort" min="0" value="0" class="ev-admin-input">
            </div>
            <div>
                <label class="mb-1.5 block text-xs text-zinc-500">کاور کتاب (jpg / png / webp، حداکثر ۵ مگابایت)</label>
                <input type="file" name="cover" id="evCategoryCover" accept="image/jpeg,image/png,image/webp" class="w-full text-xs text-zinc-500" <?= $coversReady ? '' : 'disabled' ?>>
                <img id="evCategoryCoverPreview" class="ev-admin-cover-preview mt-2 hidden" alt="کاور فعلی">
            </div>
            <label id="evCategoryRemoveCover" class="hidden flex items-center gap-2 text-xs text-zinc-500"><input type="checkbox" name="remove_cover" value="1"> حذف کاور فعلی</label>
            <button type="submit" class="w-full rounded-xl bg-zinc-900 py-3 text-sm font-bold text-white dark:bg-white dark:text-zinc-900">ذخیره</button>
        </form>
    </div>
</div>

<div id="evVideoModal" class="ev-admin-modal" hidden>
    <div class="ev-admin-modal-card">
        <div class="mb-4 flex items-center justify-between">
            <h3 id="evVideoTitle" class="text-sm font-black text-zinc-900 dark:text-white">ویدیوی جدید</h3>
            <button type="button" onclick="closeVideoModals()" class="text-2xl leading-none text-zinc-400" aria-label="بستن">&times;</button>
        </div>
        <form method="post" enctype="multipart/form-data" class="space-y-3" id="evVideoForm">
            <input type="hidden" name="action" value="save_video">
            <input type="hidden" name="id" id="evVideoId" value="0">
            <div>
                <label class="mb-1.5 block text-xs text-zinc-500">عنوان</label>
                <input type="text" name="title" id="evVideoName" required maxlength="200" dir="auto" class="ev-admin-input" placeholder="Lesson 1 – Greetings">
            </div>
            <div>
                <label class="mb-1.5 block text-xs text-zinc-500">دسته‌بندی</label>
                <select name="category_group" id="evVideoGroup" required class="ev-admin-input">
                    <option value="">انتخاب دسته‌بندی</option>
                    <?php foreach ($videoCategoryNames as $categoryName): ?>
                    <option value="<?= e($categoryName) ?>"><?= e($categoryName) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label class="mb-1.5 block text-xs text-zinc-500">کتاب</label>
                <select name="category_id" id="evVideoCategory" required class="ev-admin-input" disabled>
                    <option value="0">ابتدا کتاب را انتخاب کنید</option>
                    <?php foreach ($categories as $category): ?>
                    <?php $categoryGroup = trim((string)($category['group_name'] ?? '')) ?: trim((string)$category['name']); ?>
                    <option value="<?= (int)$category['id'] ?>" data-group="<?= e($categoryGroup) ?>" data-chapters="<?= (int)$category['chapter_count'] ?>"><?= e((string)$category['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label class="mb-1.5 block text-xs text-zinc-500">درس (اختیاری)</label>
                <?php if ($catalogReady): ?>
                <select name="chapter_number" id="evVideoChapter" class="ev-admin-input"><option value="">بدون درس</option></select>
                <?php else: ?>
                <input type="number" name="chapter_number" id="evVideoChapter" min="0" class="ev-admin-input" placeholder="شمارهٔ درس">
                <?php endif; ?>
            </div>
            <div>
                <label class="mb-1.5 block text-xs text-zinc-500">فایل ویدیو (mp4، webm یا ogv؛ حداکثر ۵۰۰ مگابایت)</label>
                <input type="file" name="video" id="evVideoFile" accept="video/mp4,video/webm,video/ogg,.ogv" class="w-full text-xs text-zinc-500" <?= $uploadsReady ? '' : 'disabled' ?>>
                <p id="evVideoCurrentFile" class="mt-1 hidden text-[10px] text-emerald-600">فایل فعلی ذخیره شده است؛ برای جایگزینی فایل تازه انتخاب کنید.</p>
                <p class="mt-1 text-[10px] leading-5 text-zinc-400">سقف آپلود هاست: <?= e((string)$phpMaxUpload) ?> (حداکثر درخواست: <?= e((string)$phpMaxPost) ?>).</p>
            </div>
            <div>
                <label class="mb-1.5 block text-xs text-zinc-500">کاور ویدیو (jpg / png / webp، حداکثر ۵ مگابایت)</label>
                <input type="file" name="cover" id="evVideoCover" accept="image/jpeg,image/png,image/webp" class="w-full text-xs text-zinc-500" <?= $coversReady ? '' : 'disabled' ?>>
                <img id="evVideoCoverPreview" class="ev-admin-cover-preview mt-2 hidden" alt="کاور فعلی">
            </div>
            <label id="evVideoRemoveCover" class="hidden flex items-center gap-2 text-xs text-zinc-500"><input type="checkbox" name="remove_cover" value="1"> حذف کاور فعلی</label>
            <details id="evAparatDetails" class="rounded-xl border border-zinc-200 p-3 dark:border-zinc-700">
                <summary class="cursor-pointer text-xs text-zinc-500">لینک آپارات (اختیاری)</summary>
                <textarea name="aparat_url" id="evVideoAparat" dir="ltr" rows="2" placeholder="لینک ویدیو یا کد embed آپارات" class="ev-admin-input mt-2"></textarea>
            </details>
            <input type="number" name="sort_order" id="evVideoSort" min="0" value="0" class="ev-admin-input" placeholder="ترتیب نمایش">
            <label class="flex items-center gap-2 text-xs text-zinc-700 dark:text-zinc-300">
                <input type="checkbox" name="is_published" id="evVideoPublished" value="1" checked> منتشر شود (برای دانش‌آموزان قابل مشاهده باشد)
            </label>
            <div id="evVideoUploadProgress" class="hidden">
                <div class="h-2 overflow-hidden rounded-full bg-zinc-200 dark:bg-zinc-700"><div id="evVideoUploadBar" class="h-full w-0 bg-violet-500 transition-all"></div></div>
                <p id="evVideoUploadStatus" class="mt-1 text-center text-[11px] text-zinc-400">در حال بارگذاری…</p>
            </div>
            <button type="submit" id="evVideoSubmit" class="w-full rounded-xl bg-zinc-900 py-3 text-sm font-bold text-white dark:bg-white dark:text-zinc-900">ذخیرهٔ ویدیو</button>
        </form>
    </div>
</div>

<script>
(() => {
    const categoryModal = document.getElementById('evCategoryModal');
    const videoModal = document.getElementById('evVideoModal');
    const categoryForm = document.getElementById('evCategoryForm');
    const videoForm = document.getElementById('evVideoForm');
    const categoryGroup = document.getElementById('evVideoGroup');
    const book = document.getElementById('evVideoCategory');
    const chapter = document.getElementById('evVideoChapter');
    const currentCategory = <?= $selectedCategory !== null && ctype_digit($selectedCategory) ? (int)$selectedCategory : 0 ?>;
    const chaptersReady = <?= $catalogReady ? 'true' : 'false' ?>;

    function closeVideoModals() {
        categoryModal.hidden = true;
        videoModal.hidden = true;
    }

    function updateCoverPreview(preview, removeLabel, path, type, id) {
        preview.classList.toggle('hidden', !path);
        removeLabel.classList.toggle('hidden', !path);
        if (path) preview.src = '../educational_videos/media.php?type=' + type + '&id=' + id;
        else preview.removeAttribute('src');
    }

    function openCategory(item) {
        categoryForm.reset();
        document.getElementById('evCategoryTitle').textContent = item ? 'ویرایش کتاب' : 'کتاب جدید';
        document.getElementById('evCategoryId').value = item ? item.id : '';
        document.getElementById('evCategoryName').value = item ? item.name : '';
        document.getElementById('evCategorySort').value = item ? item.sort_order : 0;
        const group = document.getElementById('evCategoryGroup');
        const count = document.getElementById('evCategoryChapterCount');
        if (group) group.value = item && item.group_name ? item.group_name : '';
        if (count) count.value = item ? (item.chapter_count || 0) : 0;
        const coverInput = document.getElementById('evCategoryCover');
        if (coverInput) coverInput.value = '';
        updateCoverPreview(
            document.getElementById('evCategoryCoverPreview'),
            document.getElementById('evCategoryRemoveCover'),
            item && item.cover_path,
            'category_cover',
            item ? item.id : 0
        );
        categoryModal.hidden = false;
    }

    function updateChapterOptions(selectedChapter) {
        if (!chapter || chapter.tagName !== 'SELECT') return;
        const selectedOption = book.options[book.selectedIndex];
        chapter.innerHTML = '';
        if (!selectedOption || book.value === '0') {
            chapter.add(new Option('ابتدا کتاب را انتخاب کنید', ''));
            chapter.disabled = true;
            return;
        }
        chapter.disabled = false;
        chapter.add(new Option('بدون درس', ''));
        const lastChapter = Number(selectedOption.dataset.chapters || 0);
        for (let lesson = 0; lesson <= lastChapter; lesson++) {
            chapter.add(new Option('درس ' + lesson, String(lesson)));
        }
        chapter.value = selectedChapter === null || selectedChapter === undefined ? '' : String(selectedChapter);
    }

    function updateBooks(selectedBook) {
        Array.from(book.options).forEach(option => {
            if (option.value === '0') {
                option.hidden = false;
                return;
            }
            option.hidden = !categoryGroup.value || option.dataset.group !== categoryGroup.value;
        });
        const matchingBooks = Array.from(book.options).filter(option => option.value !== '0' && !option.hidden);
        book.disabled = !categoryGroup.value || matchingBooks.length === 0;
        if (selectedBook && matchingBooks.some(option => option.value === String(selectedBook))) {
            book.value = String(selectedBook);
        } else if (!matchingBooks.some(option => option.value === book.value)) {
            book.value = '0';
        }
        updateChapterOptions(null);
    }

    function openVideo(item) {
        videoForm.reset();
        document.getElementById('evVideoTitle').textContent = item ? 'ویرایش ویدیو' : 'ویدیوی جدید';
        document.getElementById('evVideoId').value = item ? item.id : '0';
        document.getElementById('evVideoName').value = item ? item.title : '';
        document.getElementById('evVideoSort').value = item ? item.sort_order : 0;
        document.getElementById('evVideoAparat').value = item && item.aparat_url ? item.aparat_url : '';
        document.getElementById('evVideoPublished').checked = item ? String(item.is_published) === '1' : true;
        const defaultBook = item && item.category_id ? String(item.category_id) : (currentCategory ? String(currentCategory) : '0');
        const bookOption = Array.from(book.options).find(option => option.value === defaultBook);
        categoryGroup.value = item && item.category_id
            ? (bookOption ? bookOption.dataset.group : '')
            : (currentCategory && bookOption ? bookOption.dataset.group : '');
        updateBooks(defaultBook);
        updateChapterOptions(item ? item.chapter_number : null);
        if (chapter && chapter.tagName !== 'SELECT') {
            chapter.value = item && item.chapter_number !== null ? item.chapter_number : '';
            if (chaptersReady && book.selectedOptions.length) chapter.max = book.selectedOptions[0].dataset.chapters || '0';
        }
        document.getElementById('evVideoFile').value = '';
        document.getElementById('evVideoCover').value = '';
        document.getElementById('evVideoCurrentFile').classList.toggle('hidden', !(item && item.video_path));
        document.getElementById('evAparatDetails').open = !!(item && item.aparat_url);
        updateCoverPreview(
            document.getElementById('evVideoCoverPreview'),
            document.getElementById('evVideoRemoveCover'),
            item && item.cover_path,
            'video_cover',
            item ? item.id : 0
        );
        document.getElementById('evVideoUploadProgress').classList.add('hidden');
        document.getElementById('evVideoUploadBar').style.width = '0%';
        document.getElementById('evVideoSubmit').disabled = false;
        videoModal.hidden = false;
    }

    window.closeVideoModals = closeVideoModals;
    window.openCategory = openCategory;
    window.openVideo = openVideo;
    categoryGroup.addEventListener('change', () => updateBooks('0'));
    book.addEventListener('change', () => updateChapterOptions(null));
    document.querySelectorAll('.ev-admin-modal').forEach(modal => {
        modal.addEventListener('click', event => {
            if (event.target === modal) closeVideoModals();
        });
    });
    document.addEventListener('keydown', event => {
        if (event.key === 'Escape') closeVideoModals();
    });

    const form = document.getElementById('evVideoForm');
    const fileInputs = form ? Array.from(form.querySelectorAll('input[type="file"]')) : [];
    const progress = document.getElementById('evVideoUploadProgress');
    const bar = document.getElementById('evVideoUploadBar');
    const status = document.getElementById('evVideoUploadStatus');
    const submit = document.getElementById('evVideoSubmit');
    if (form && fileInputs.length && progress && bar && status && submit) {
        form.addEventListener('submit', event => {
            const hasFile = fileInputs.some(input => input.files && input.files.length);
            if (!hasFile || !window.XMLHttpRequest || !window.FormData) return;
            event.preventDefault();
            submit.disabled = true;
            progress.classList.remove('hidden');
            status.textContent = 'در حال بارگذاری…';
            const xhr = new XMLHttpRequest();
            xhr.open('POST', location.href);
            xhr.upload.onprogress = uploadEvent => {
                if (!uploadEvent.lengthComputable) return;
                const percent = Math.round(uploadEvent.loaded / uploadEvent.total * 100);
                bar.style.width = percent + '%';
                status.textContent = percent + '٪ بارگذاری شد…';
            };
            xhr.upload.onload = () => {
                status.textContent = 'ویدیو ارسال شد؛ در حال ذخیره‌سازی…';
            };
            xhr.onload = () => {
                if (xhr.status >= 200 && xhr.status < 300 && xhr.responseText) {
                    document.open();
                    document.write(xhr.responseText);
                    document.close();
                } else {
                    submit.disabled = false;
                    status.textContent = xhr.status
                        ? 'ذخیرهٔ ویدیو ناموفق بود (خطای ' + xhr.status + ')؛ دوباره تلاش کنید.'
                        : 'پاسخی از سرور دریافت نشد؛ دوباره تلاش کنید.';
                }
            };
            xhr.onerror = () => {
                submit.disabled = false;
                status.textContent = 'خطا در ارتباط با سرور؛ دوباره تلاش کنید.';
            };
            xhr.send(new FormData(form));
        });
    }

    <?php if ($editVideo): ?>
    openVideo(<?= json_encode($editVideo, JSON_UNESCAPED_UNICODE | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP) ?>);
    <?php endif; ?>
})();
</script>
<?= theme_toggle_script() ?>
</div>
</body>
</html>
