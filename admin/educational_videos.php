<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/ui.php';
require_once __DIR__ . '/../includes/educational_features.php';
require_role(['admin']);

$ready = educational_features_ready($pdo);
$catalogReady = $ready && educational_video_catalog_ready($pdo);
$flash = '';
$errors = [];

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
        if (!$errors && $catalogReady) {
            if ($id) {
                $pdo->prepare("UPDATE educational_video_categories SET name=?, group_name=?, chapter_count=?, sort_order=? WHERE id=?")
                    ->execute([$name, $groupName !== '' ? $groupName : null, $chapterCount, $sort, $id]);
                $flash = 'کتاب ویدیوها ذخیره شد.';
            } else {
                $pdo->prepare("INSERT INTO educational_video_categories (name, group_name, chapter_count, sort_order) VALUES (?,?,?,?)")
                    ->execute([$name, $groupName !== '' ? $groupName : null, $chapterCount, $sort]);
                $flash = 'کتاب جدید اضافه شد.';
            }
        } elseif (!$errors && $id) {
            $pdo->prepare("UPDATE educational_video_categories SET name=?, sort_order=? WHERE id=?")->execute([$name, $sort, $id]);
            $flash = 'کتاب ویدیوها ذخیره شد.';
        } elseif (!$errors) {
            $pdo->prepare("INSERT INTO educational_video_categories (name, sort_order) VALUES (?,?)")->execute([$name, $sort]);
            $flash = 'کتاب جدید اضافه شد.';
        }
    }
    if ($action === 'delete_category') {
        $id = (int)($_POST['id'] ?? 0);
        $pdo->prepare("UPDATE educational_videos SET category_id=NULL WHERE category_id=?")->execute([$id]);
        $pdo->prepare("DELETE FROM educational_video_categories WHERE id=?")->execute([$id]);
        $flash = 'کتاب حذف شد؛ ویدیوها بدون کتاب باقی ماندند.';
    }
    if ($action === 'save_video') {
        $id = (int)($_POST['id'] ?? 0);
        $categoryId = (int)($_POST['category_id'] ?? 0);
        $title = mb_substr(trim((string)($_POST['title'] ?? '')), 0, 200);
        $url = trim((string)($_POST['aparat_url'] ?? ''));
        $embedUrl = aparat_embed_url($url);
        $chapter = trim((string)($_POST['chapter_number'] ?? ''));
        $chapterNumber = $chapter === '' ? null : filter_var($chapter, FILTER_VALIDATE_INT);
        $sort = max(0, (int)($_POST['sort_order'] ?? 0));
        $published = !empty($_POST['is_published']) ? 1 : 0;
        if ($title === '') $errors[] = 'عنوان ویدیو الزامی است.';
        if ($embedUrl === null) $errors[] = 'لینک آپارات معتبر نیست؛ لینک ویدیو یا کد embed آپارات را وارد کنید.';
        if ($chapterNumber !== null && ($chapterNumber === false || $chapterNumber < 0)) $errors[] = 'شمارهٔ درس معتبر نیست.';
        if ($categoryId > 0) {
            $st = $pdo->prepare("SELECT " . ($catalogReady ? 'chapter_count' : 'id') . " FROM educational_video_categories WHERE id=?");
            $st->execute([$categoryId]);
            $categoryLimit = $st->fetchColumn();
            if ($categoryLimit === false) $errors[] = 'کتاب ویدیو معتبر نیست.';
            elseif ($catalogReady && $chapterNumber !== null && $chapterNumber > (int)$categoryLimit) $errors[] = 'شمارهٔ درس خارج از محدودهٔ درس‌های این کتاب است.';
            elseif (!$catalogReady && !(int)$categoryLimit) $errors[] = 'کتاب ویدیو معتبر نیست.';
        } else $categoryId = 0;
        if ($catalogReady && $chapterNumber !== null && $categoryId === 0) $errors[] = 'برای تعیین درس، ابتدا یک کتاب انتخاب کنید.';
        if (!$errors) {
            $cat = $categoryId ?: null;
            $chap = $chapterNumber === false ? null : $chapterNumber;
            if ($id) {
                $pdo->prepare("UPDATE educational_videos SET category_id=?, title=?, aparat_url=?, chapter_number=?, sort_order=?, is_published=? WHERE id=?")
                    ->execute([$cat, $title, $embedUrl, $chap, $sort, $published, $id]);
                $flash = 'ویدیو ذخیره شد.';
            } else {
                $pdo->prepare("INSERT INTO educational_videos (category_id,title,aparat_url,chapter_number,sort_order,is_published,created_by)
                               VALUES (?,?,?,?,?,?,?)")
                    ->execute([$cat, $title, $embedUrl, $chap, $sort, $published, (int)current_user()['id']]);
                $flash = 'ویدیو آموزشی اضافه شد.';
            }
        }
    }
    if ($action === 'toggle_video') {
        $id = (int)($_POST['id'] ?? 0);
        $pdo->prepare("UPDATE educational_videos SET is_published=1-is_published WHERE id=?")->execute([$id]);
        $flash = 'وضعیت انتشار ویدیو تغییر کرد.';
    }
    if ($action === 'delete_video') {
        $id = (int)($_POST['id'] ?? 0);
        $pdo->prepare("DELETE FROM educational_videos WHERE id=?")->execute([$id]);
        $flash = 'ویدیو حذف شد.';
    }
}

$categories = [];
$videos = [];
$editVideo = null;
$editChapterLimit = 0;
$stats = ['videos' => 0, 'published' => 0, 'categories' => 0];
$selectedCategory = isset($_GET['category']) ? (string)$_GET['category'] : 'all';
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
    if ($selectedCategory !== 'all' && $selectedCategory !== 'none' && !in_array($selectedCategory, $categoryIds, true)) {
        $selectedCategory = 'all';
    }
    $stats['categories'] = count($categories);
    $statsRow = $pdo->query("SELECT COUNT(*) AS total, SUM(is_published=1) AS published FROM educational_videos")->fetch();
    $stats['videos'] = (int)$statsRow['total'];
    $stats['published'] = (int)$statsRow['published'];

    $chapterSql = "SELECT DISTINCT chapter_number FROM educational_videos";
    $chapterParams = [];
    if ($selectedCategory === 'none') {
        $chapterSql .= " WHERE category_id IS NULL";
    } elseif ($selectedCategory !== 'all') {
        $chapterSql .= " WHERE category_id=?";
        $chapterParams[] = (int)$selectedCategory;
    }
    $chapterSql .= " ORDER BY chapter_number";
    $chapterStmt = $pdo->prepare($chapterSql);
    $chapterStmt->execute($chapterParams);
    $chapterValues = array_map(static function ($chapter) {
        return $chapter === null ? 'none' : (string)(int)$chapter;
    }, $chapterStmt->fetchAll(PDO::FETCH_COLUMN));
    if ($selectedChapter !== '' && !in_array($selectedChapter, $chapterValues, true)) {
        $selectedChapter = '';
    }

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
        SELECT v.*, c.name AS category_name
        FROM educational_videos v
        LEFT JOIN educational_video_categories c ON c.id=v.category_id
        $whereSql
        ORDER BY v.chapter_number IS NULL, v.chapter_number, v.sort_order, v.created_at DESC, v.id DESC
    ");
    $videoStmt->execute($params);
    $videos = $videoStmt->fetchAll();
    $editId = (int)($_GET['edit'] ?? 0);
    if ($editId > 0) {
        $editStmt = $pdo->prepare("SELECT * FROM educational_videos WHERE id=?");
        $editStmt->execute([$editId]);
        $editVideo = $editStmt->fetch() ?: null;
        if ($editVideo && $catalogReady) {
            foreach ($categories as $category) {
                if ((int)$category['id'] === (int)$editVideo['category_id']) {
                    $editChapterLimit = (int)$category['chapter_count'];
                    break;
                }
            }
        }
    }
}

$chapterLabel = static function (string $chapter): string {
    return $chapter === 'none' ? 'بدون درس' : 'درس ' . ui_fa_digits($chapter);
};
$filterUrl = static function (string $category, string $chapter = ''): string {
    $query = [];
    if ($category !== 'all') $query['category'] = $category;
    if ($chapter !== '') $query['chapter'] = $chapter;
    return 'educational_videos.php' . ($query ? '?' . http_build_query($query) : '');
};
$categoryLabel = 'همهٔ ویدیوها';
if ($selectedCategory === 'none') $categoryLabel = 'ویدیوهای بدون کتاب';
foreach ($categories as $category) {
    if ((string)$category['id'] === $selectedCategory) $categoryLabel = $category['name'];
}
$videoGroups = [];
foreach ($videos as $video) {
    $key = $video['chapter_number'] === null ? 'none' : (string)(int)$video['chapter_number'];
    $videoGroups[$key][] = $video;
}
$editUrlFor = static function (string $category, string $chapter, int $videoId) use ($filterUrl): string {
    $url = $filterUrl($category, $chapter);
    return $url . (strpos($url, '?') === false ? '?' : '&') . 'edit=' . $videoId;
};

ui_page_start('ویدیوهای آموزشی', 'dashboard.php', '../', true);
ui_flash($flash, $errors);
if (!$ready) {
    ui_flash('', ['ابتدا migration 14 را اجرا کنید.']);
    ui_page_end();
    exit;
}
?>
<style>
.ev-admin{padding:14px 14px 34px;background:radial-gradient(ellipse at 50% 0,rgba(168,85,247,.1),transparent 40%),#fafafa}
html.dark .ev-admin{background:radial-gradient(ellipse at 50% 0,rgba(168,85,247,.15),transparent 40%),#09090b}
.ev-admin-hero{position:relative;isolation:isolate;overflow:hidden;padding:21px 19px;border:1px solid rgba(255,255,255,.16);border-radius:26px;color:#fff;background:linear-gradient(125deg,#312e81,#7c3aed 54%,#c026d3);box-shadow:0 18px 40px rgba(109,40,217,.2)}
.ev-admin-hero:after{content:"";position:absolute;z-index:-1;width:180px;height:180px;left:-40px;top:-115px;border-radius:50%;background:#67e8f9;filter:blur(70px);opacity:.45}
.ev-admin-hero-kicker{font-size:10px;font-weight:800;color:#f5d0fe}
.ev-admin-hero h2{margin:8px 0 4px;font-size:19px;font-weight:900}
.ev-admin-hero p{margin:0;color:rgba(255,255,255,.75);font-size:10px;line-height:1.9}
.ev-admin-stats{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:7px;margin-top:16px}
.ev-admin-stat{padding:9px 5px;border:1px solid rgba(255,255,255,.16);border-radius:14px;text-align:center;background:rgba(255,255,255,.1)}
.ev-admin-stat strong{display:block;font-size:15px}.ev-admin-stat span{font-size:9px;color:rgba(255,255,255,.75)}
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
.ev-admin-category{padding:10px;border:1px solid #f4f4f5;border-radius:16px;background:#fafafa}
html.dark .ev-admin-category{border-color:#27272a;background:#202023}
.ev-admin-category form{display:flex;align-items:center;gap:7px}
.ev-admin-category input[type=text]{min-width:0;flex:1}
.ev-admin-category .ev-sort{width:58px;flex:0 0 58px}
.ev-admin-category-meta{margin:6px 2px 0;color:#71717a;font-size:9px}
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

<main class="ev-admin">
    <section class="ev-admin-hero">
        <div class="ev-admin-hero-kicker">مدیریت محتوای تصویری</div>
        <h2>استودیوی ویدیوهای آموزشی</h2>
        <p>گروه، کتاب و درس‌ها را مرتب کن تا مسیر یادگیری برای همه روشن و منظم باشد.</p>
        <div class="ev-admin-stats">
            <div class="ev-admin-stat"><strong><?= ui_fa_digits((string)$stats['videos']) ?></strong><span>کل ویدیوها</span></div>
            <div class="ev-admin-stat"><strong><?= ui_fa_digits((string)$stats['published']) ?></strong><span>منتشرشده</span></div>
            <div class="ev-admin-stat"><strong><?= ui_fa_digits((string)$stats['categories']) ?></strong><span>کتاب</span></div>
        </div>
    </section>

    <section class="ev-admin-section">
        <div class="ev-admin-heading">
            <span class="ev-admin-heading-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M4 5.5A2.5 2.5 0 0 1 6.5 3H20v17H6.5A2.5 2.5 0 0 1 4 17.5z"/><path d="M4 17.5A2.5 2.5 0 0 1 6.5 15H20"/></svg></span>
            <div><h2>کتاب‌ها و زیربخش‌ها</h2><p>گروه، کتاب و تعداد درس‌ها را مانند کتابخانهٔ پادکست تنظیم کن</p></div>
        </div>
        <form method="POST" class="grid grid-cols-2 gap-2">
            <input type="hidden" name="action" value="save_category">
            <input type="text" name="name" required maxlength="150" placeholder="نام کتاب؛ مثلاً Family 1" class="ev-admin-input col-span-2">
            <?php if ($catalogReady): ?>
            <input type="text" name="group_name" maxlength="120" list="evGroupList" placeholder="گروه زیربخش؛ مثلاً Family" class="ev-admin-input">
            <input type="number" name="chapter_count" min="0" value="0" aria-label="آخرین شمارهٔ درس" placeholder="آخرین شمارهٔ درس" class="ev-admin-input">
            <?php endif; ?>
            <input type="number" name="sort_order" value="0" min="0" aria-label="ترتیب" class="ev-admin-input">
            <button type="submit" class="ev-admin-btn">افزودن کتاب</button>
        </form>
        <?php if (!$catalogReady): ?>
        <p class="mt-2 text-[10px] text-amber-600">برای گروه‌بندی کتاب‌ها و تعیین تعداد درس‌ها، migration شمارهٔ ۱۵ را اجرا کنید.</p>
        <?php endif; ?>
        <?php if ($catalogReady): ?>
        <datalist id="evGroupList"><?php foreach (array_unique(array_filter(array_column($categories, 'group_name'))) as $groupName): ?><option value="<?= e($groupName) ?>"><?php endforeach; ?></datalist>
        <?php endif; ?>

        <?php if ($categories): ?>
        <div class="ev-admin-category-list">
            <?php foreach ($categories as $category): ?>
            <article class="ev-admin-category">
                <form method="POST" class="grid grid-cols-2 gap-2">
                    <input type="hidden" name="action" value="save_category">
                    <input type="hidden" name="id" value="<?= (int)$category['id'] ?>">
                    <input type="text" name="name" required maxlength="150" value="<?= e($category['name']) ?>" aria-label="نام کتاب" class="ev-admin-input col-span-2">
                    <input type="number" name="sort_order" min="0" value="<?= (int)$category['sort_order'] ?>" aria-label="ترتیب نمایش" class="ev-admin-input">
                    <?php if ($catalogReady): ?>
                    <input type="text" name="group_name" maxlength="120" list="evGroupList" value="<?= e((string)($category['group_name'] ?? '')) ?>" placeholder="گروه زیربخش" class="ev-admin-input">
                    <input type="number" name="chapter_count" min="0" value="<?= (int)$category['chapter_count'] ?>" aria-label="آخرین شمارهٔ درس" class="ev-admin-input">
                    <?php endif; ?>
                    <button type="submit" class="ev-admin-btn ev-admin-btn-secondary col-span-2">ذخیرهٔ کتاب و درس‌ها</button>
                </form>
                <div class="flex items-center justify-between gap-2">
                    <p class="ev-admin-category-meta"><?= ui_fa_digits((string)$category['video_count']) ?> ویدیو · <?= ui_fa_digits((string)$category['published_count']) ?> منتشرشده</p>
                    <form method="POST" onsubmit="return confirm('این کتاب حذف شود؟ ویدیوهایش بدون کتاب باقی می‌مانند.')">
                        <input type="hidden" name="action" value="delete_category">
                        <input type="hidden" name="id" value="<?= (int)$category['id'] ?>">
                        <button type="submit" class="text-[9px] font-bold text-rose-500">حذف کتاب</button>
                    </form>
                </div>
            </article>
            <?php endforeach; ?>
        </div>
        <?php else: ?>
        <p class="ev-admin-empty mt-3">هنوز بخشی نساخته‌ای. ابتدا یک بخش آموزشی اضافه کن.</p>
        <?php endif; ?>
    </section>

    <section class="ev-admin-section">
        <div class="ev-admin-heading">
            <span class="ev-admin-heading-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="5" width="18" height="14" rx="3"/><path d="m10 9 5 3-5 3z"/></svg></span>
            <div><h2><?= $editVideo ? 'ویرایش ویدیو' : 'افزودن ویدیو' ?></h2><p>ویدیو را به کتاب و درس مناسب پیوند بده</p></div>
        </div>
        <form method="POST" class="space-y-2.5">
            <input type="hidden" name="action" value="save_video">
            <input type="hidden" name="id" value="<?= (int)($editVideo['id'] ?? 0) ?>">
            <input type="text" name="title" required maxlength="200" value="<?= e((string)($editVideo['title'] ?? '')) ?>" placeholder="عنوان ویدیو" class="ev-admin-input">
            <textarea name="aparat_url" required dir="ltr" rows="3" placeholder="لینک ویدیو یا کد embed آپارات" class="ev-admin-input"><?= e((string)($editVideo['aparat_url'] ?? '')) ?></textarea>
            <select name="category_id" id="evVideoBook" class="ev-admin-input">
                <option value="0">بدون کتاب</option>
                <?php foreach ($categories as $category): ?>
                <option value="<?= (int)$category['id'] ?>" data-chapters="<?= (int)$category['chapter_count'] ?>" <?= (int)($editVideo['category_id'] ?? 0) === (int)$category['id'] ? 'selected' : '' ?>><?= e($category['name']) ?></option>
                <?php endforeach; ?>
            </select>
            <div class="grid grid-cols-2 gap-2">
                <input type="number" name="chapter_number" id="evVideoLesson" min="0" <?= $catalogReady ? 'max="' . $editChapterLimit . '"' : '' ?> value="<?= $editVideo && $editVideo['chapter_number'] !== null ? (int)$editVideo['chapter_number'] : '' ?>" placeholder="شمارهٔ درس" class="ev-admin-input">
                <input type="number" name="sort_order" min="0" value="<?= (int)($editVideo['sort_order'] ?? 0) ?>" placeholder="ترتیب نمایش" class="ev-admin-input">
            </div>
            <label class="flex items-center gap-2 text-[10px] text-zinc-600 dark:text-zinc-300">
                <input type="checkbox" name="is_published" value="1" <?= !$editVideo || $editVideo['is_published'] ? 'checked' : '' ?> class="accent-violet-600"> منتشر باشد
            </label>
            <button type="submit" class="ev-admin-btn w-full"><?= $editVideo ? 'ذخیرهٔ تغییرات ویدیو' : 'ذخیره ویدیو در کتابخانه' ?></button>
            <?php if ($editVideo): ?><a href="<?= e($filterUrl($selectedCategory, $selectedChapter)) ?>" class="block text-center text-xs text-zinc-500">لغو ویرایش</a><?php endif; ?>
        </form>
    </section>

    <section class="ev-admin-section">
        <div class="ev-admin-heading">
            <span class="ev-admin-heading-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M4 19V5m0 14h16"/><path d="m7 15 4-4 3 3 5-6"/></svg></span>
            <div><h2>کتابخانهٔ ویدیوها</h2><p><?= e($categoryLabel) ?> · <?= ui_fa_digits((string)count($videos)) ?> ویدیو</p></div>
        </div>

        <div class="ev-admin-filter" aria-label="فیلتر بر اساس کتاب">
            <a href="<?= e($filterUrl('all')) ?>" class="ev-admin-chip <?= $selectedCategory === 'all' ? 'is-active' : '' ?>">همه <small><?= ui_fa_digits((string)$stats['videos']) ?></small></a>
            <a href="<?= e($filterUrl('none')) ?>" class="ev-admin-chip <?= $selectedCategory === 'none' ? 'is-active' : '' ?>">بدون کتاب</a>
            <?php foreach ($categories as $category): ?>
            <a href="<?= e($filterUrl((string)$category['id'])) ?>" class="ev-admin-chip <?= $selectedCategory === (string)$category['id'] ? 'is-active' : '' ?>"><?= e($category['name']) ?><small><?= ui_fa_digits((string)$category['video_count']) ?></small></a>
            <?php endforeach; ?>
        </div>
        <?php if ($chapterValues): ?>
        <div class="ev-admin-filter" aria-label="فیلتر بر اساس درس">
            <a href="<?= e($filterUrl($selectedCategory)) ?>" class="ev-admin-chip <?= $selectedChapter === '' ? 'is-active' : '' ?>">همهٔ درس‌ها</a>
            <?php foreach ($chapterValues as $chapter): ?>
            <a href="<?= e($filterUrl($selectedCategory, $chapter)) ?>" class="ev-admin-chip <?= $selectedChapter === $chapter ? 'is-active' : '' ?>"><?= e($chapterLabel($chapter)) ?></a>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <?php if (!$videos): ?>
        <p class="ev-admin-empty">ویدیویی با این فیلتر پیدا نشد. یک بخش دیگر را انتخاب کن یا ویدیوی تازه اضافه کن.</p>
        <?php else: ?>
            <?php foreach ($videoGroups as $chapter => $groupVideos): ?>
            <section class="ev-admin-chapter">
                <div class="ev-admin-chapter-head"><strong><?= e($chapterLabel((string)$chapter)) ?></strong><span><?= ui_fa_digits((string)count($groupVideos)) ?> ویدیو</span></div>
                <div class="space-y-2">
                    <?php foreach ($groupVideos as $video): ?>
                    <article class="ev-admin-video">
                        <div class="ev-admin-video-top">
                            <span class="ev-admin-video-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="currentColor"><path d="M8 5v14l11-7z"/></svg></span>
                            <div class="min-w-0 flex-1">
                                <h3><?= e($video['title']) ?></h3>
                                <p class="ev-admin-video-meta"><?= e($video['category_name'] ?: 'بدون کتاب') ?> · <?= e($chapterLabel($video['chapter_number'] === null ? 'none' : (string)(int)$video['chapter_number'])) ?></p>
                            </div>
                            <span class="ev-admin-status <?= $video['is_published'] ? 'is-live' : 'is-hidden' ?>"><?= $video['is_published'] ? 'منتشر' : 'پیش‌نویس' ?></span>
                        </div>
                        <div class="ev-admin-actions">
                            <form method="POST">
                                <input type="hidden" name="action" value="toggle_video">
                                <input type="hidden" name="id" value="<?= (int)$video['id'] ?>">
                                <button type="submit" class="text-violet-600 dark:text-violet-300"><?= $video['is_published'] ? 'مخفی‌کردن' : 'انتشار' ?></button>
                            </form>
                            <a href="<?= e($editUrlFor($selectedCategory, $selectedChapter, (int)$video['id'])) ?>" class="text-[9px] font-bold text-blue-500">ویرایش</a>
                            <form method="POST" onsubmit="return confirm('این ویدیو حذف شود؟')">
                                <input type="hidden" name="action" value="delete_video">
                                <input type="hidden" name="id" value="<?= (int)$video['id'] ?>">
                                <button type="submit" class="text-rose-500">حذف ویدیو</button>
                            </form>
                        </div>
                    </article>
                    <?php endforeach; ?>
                </div>
            </section>
            <?php endforeach; ?>
        <?php endif; ?>
    </section>
</main>
<script>
(() => {
    const book = document.getElementById('evVideoBook');
    const lesson = document.getElementById('evVideoLesson');
    if (!book || !lesson) return;
    const syncLessonLimit = () => {
        const selected = book.options[book.selectedIndex];
        if (selected && selected.dataset.chapters !== undefined) lesson.max = selected.dataset.chapters;
        else lesson.removeAttribute('max');
    };
    book.addEventListener('change', syncLessonLimit);
    syncLessonLimit();
})();
</script>
<?php ui_page_end(); ?>
