<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/ui.php';
require_once __DIR__ . '/../includes/educational_features.php';
require_role(['admin']);

$ready = educational_features_ready($pdo);
$flash = '';
$errors = [];

if ($ready && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    if ($action === 'save_category') {
        $id = (int)($_POST['id'] ?? 0);
        $name = mb_substr(trim((string)($_POST['name'] ?? '')), 0, 150);
        $sort = max(0, (int)($_POST['sort_order'] ?? 0));
        if ($name === '') $errors[] = 'نام بخش الزامی است.';
        elseif ($id) {
            $pdo->prepare("UPDATE educational_video_categories SET name=?, sort_order=? WHERE id=?")->execute([$name, $sort, $id]);
            $flash = 'بخش ویدیوها ذخیره شد.';
        } else {
            $pdo->prepare("INSERT INTO educational_video_categories (name, sort_order) VALUES (?,?)")->execute([$name, $sort]);
            $flash = 'بخش جدید اضافه شد.';
        }
    }
    if ($action === 'delete_category') {
        $id = (int)($_POST['id'] ?? 0);
        $pdo->prepare("UPDATE educational_videos SET category_id=NULL WHERE category_id=?")->execute([$id]);
        $pdo->prepare("DELETE FROM educational_video_categories WHERE id=?")->execute([$id]);
        $flash = 'بخش حذف شد؛ ویدیوها به بخش عمومی منتقل شدند.';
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
        if ($chapterNumber !== null && ($chapterNumber === false || $chapterNumber < 1)) $errors[] = 'شماره فصل معتبر نیست.';
        if ($categoryId > 0) {
            $st = $pdo->prepare("SELECT COUNT(*) FROM educational_video_categories WHERE id=?");
            $st->execute([$categoryId]);
            if (!(int)$st->fetchColumn()) $errors[] = 'بخش ویدیو معتبر نیست.';
        } else $categoryId = 0;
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
if ($ready) {
    $categories = $pdo->query("SELECT * FROM educational_video_categories ORDER BY sort_order, name")->fetchAll();
    $videos = $pdo->query("
        SELECT v.*, c.name AS category_name
        FROM educational_videos v
        LEFT JOIN educational_video_categories c ON c.id=v.category_id
        ORDER BY v.sort_order, v.created_at DESC, v.id DESC
    ")->fetchAll();
}

ui_page_start('ویدیوهای آموزشی', 'dashboard.php', '../', true);
ui_flash($flash, $errors);
if (!$ready) {
    ui_flash('', ['ابتدا migration 14 را اجرا کنید.']);
    ui_page_end();
    exit;
}
?>
<section class="px-5 py-5 space-y-5">
    <article class="rounded-2xl border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-800 p-4 space-y-3">
        <h2 class="text-sm font-bold text-zinc-900 dark:text-white">بخش‌های فصل‌بندی‌شده</h2>
        <form method="POST" class="flex gap-2">
            <input type="hidden" name="action" value="save_category">
            <input type="text" name="name" required maxlength="150" placeholder="مثلاً پایه اول یا درس‌های رایگان" class="<?= UI_INPUT ?>">
            <input type="number" name="sort_order" value="0" min="0" class="w-20 <?= UI_INPUT ?>">
            <button type="submit" class="shrink-0 rounded-xl px-4 bg-zinc-900 dark:bg-white text-white dark:text-zinc-900 text-xs">افزودن</button>
        </form>
        <?php foreach ($categories as $category): ?>
        <div class="flex items-center gap-2 rounded-xl bg-zinc-50 dark:bg-zinc-900 p-2">
            <form method="POST" class="flex-1 flex gap-2">
                <input type="hidden" name="action" value="save_category">
                <input type="hidden" name="id" value="<?= (int)$category['id'] ?>">
                <input type="text" name="name" required maxlength="150" value="<?= e($category['name']) ?>" class="<?= UI_INPUT ?>">
                <input type="number" name="sort_order" min="0" value="<?= (int)$category['sort_order'] ?>" class="w-20 <?= UI_INPUT ?>">
                <button type="submit" class="shrink-0 text-xs text-blue-500 px-2">ذخیره</button>
            </form>
            <form method="POST" onsubmit="return confirm('این بخش حذف شود؟')">
                <input type="hidden" name="action" value="delete_category">
                <input type="hidden" name="id" value="<?= (int)$category['id'] ?>">
                <button type="submit" class="text-xs text-red-500 px-2">حذف</button>
            </form>
        </div>
        <?php endforeach; ?>
    </article>

    <article class="rounded-2xl border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-800 p-4 space-y-3">
        <h2 class="text-sm font-bold text-zinc-900 dark:text-white">افزودن ویدیو آپارات</h2>
        <form method="POST" class="space-y-2">
            <input type="hidden" name="action" value="save_video">
            <input type="text" name="title" required maxlength="200" placeholder="عنوان ویدیو" class="<?= UI_INPUT ?>">
            <textarea name="aparat_url" required dir="ltr" rows="3" placeholder="لینک ویدیو یا کد embed آپارات را اینجا جایگذاری کنید" class="<?= UI_INPUT ?>"></textarea>
            <select name="category_id" class="<?= UI_INPUT ?>">
                <option value="0">بدون بخش</option>
                <?php foreach ($categories as $category): ?>
                <option value="<?= (int)$category['id'] ?>"><?= e($category['name']) ?></option>
                <?php endforeach; ?>
            </select>
            <div class="grid grid-cols-2 gap-2">
                <input type="number" name="chapter_number" min="1" placeholder="شماره فصل" class="<?= UI_INPUT ?>">
                <input type="number" name="sort_order" min="0" value="0" placeholder="ترتیب" class="<?= UI_INPUT ?>">
            </div>
            <label class="flex items-center gap-2 text-xs text-zinc-600 dark:text-zinc-300">
                <input type="checkbox" name="is_published" value="1" checked> منتشر شود
            </label>
            <button type="submit" class="<?= UI_BTN ?>">ذخیره ویدیو</button>
        </form>
    </article>

    <article class="space-y-2">
        <?php foreach ($videos as $video): ?>
        <div class="rounded-2xl border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-800 p-3">
            <div class="flex items-start justify-between gap-3">
                <div class="min-w-0">
                    <p class="text-sm font-bold text-zinc-900 dark:text-white truncate"><?= e($video['title']) ?></p>
                    <p class="text-[11px] text-zinc-500 mt-1"><?= e($video['category_name'] ?: 'بدون بخش') ?><?= $video['chapter_number'] ? ' · فصل ' . (int)$video['chapter_number'] : '' ?></p>
                </div>
                <span class="text-[10px] rounded-full px-2 py-1 <?= $video['is_published'] ? 'bg-green-100 text-green-700' : 'bg-zinc-100 text-zinc-500' ?>"><?= $video['is_published'] ? 'منتشر' : 'پنهان' ?></span>
            </div>
            <form method="POST" class="mt-3 flex gap-2">
                <input type="hidden" name="action" value="toggle_video">
                <input type="hidden" name="id" value="<?= (int)$video['id'] ?>">
                <button type="submit" class="text-xs text-blue-500">تغییر وضعیت</button>
            </form>
            <form method="POST" class="inline" onsubmit="return confirm('این ویدیو حذف شود؟')">
                <input type="hidden" name="action" value="delete_video">
                <input type="hidden" name="id" value="<?= (int)$video['id'] ?>">
                <button type="submit" class="text-xs text-red-500 mt-2">حذف</button>
            </form>
        </div>
        <?php endforeach; ?>
    </article>
</section>
<?php ui_page_end(); ?>
