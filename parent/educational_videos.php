<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/ui.php';
require_once __DIR__ . '/../includes/educational_features.php';
require_role(['parent', 'teacher', 'secretary']);

$role = (string)current_user()['role'];
$back = $role === 'teacher' ? '../teacher/dashboard.php' : ($role === 'secretary' ? '../secretary/dashboard.php' : 'dashboard.php');
$ready = educational_features_ready($pdo);
$categories = [];
$videos = [];
$selectedCategory = (int)($_GET['category_id'] ?? 0);
$selectedChapter = trim((string)($_GET['chapter'] ?? ''));

if ($ready) {
    $categories = $pdo->query("SELECT * FROM educational_video_categories ORDER BY sort_order, name")->fetchAll();
    $sql = "
        SELECT v.*, c.name AS category_name
        FROM educational_videos v
        LEFT JOIN educational_video_categories c ON c.id=v.category_id
        WHERE v.is_published=1
    ";
    $params = [];
    if ($selectedCategory > 0) {
        $sql .= " AND v.category_id=?";
        $params[] = $selectedCategory;
    }
    if ($selectedChapter !== '') {
        $sql .= " AND v.chapter_number=?";
        $params[] = (int)$selectedChapter;
    }
    $sql .= " ORDER BY v.sort_order, v.created_at DESC, v.id DESC";
    $st = $pdo->prepare($sql);
    $st->execute($params);
    $videos = $st->fetchAll();
}

ui_page_start('ویدیوهای آموزشی', $back, '../', false);
?>
<style>
.ev-wrap{overflow:hidden}
.ev-card{transition:.2s ease}
.ev-card:hover{transform:translateY(-2px)}
.ev-frame{aspect-ratio:16/9}
.ev-frame iframe{width:100%;height:100%;border:0}
</style>
<section class="ev-wrap px-5 py-5 space-y-4">
<?php if (!$ready): ?>
    <?= ui_flash('', ['ابتدا migration 14 را اجرا کنید.']) ?>
<?php else: ?>
    <?php if ($categories): ?>
    <div class="flex gap-2 overflow-x-auto pb-1">
        <a href="educational_videos.php" class="shrink-0 rounded-full px-4 py-2 text-xs <?= $selectedCategory === 0 ? 'bg-fuchsia-500 text-white' : 'bg-zinc-100 dark:bg-zinc-800 text-zinc-600 dark:text-zinc-300' ?>">همه بخش‌ها</a>
        <?php foreach ($categories as $category): ?>
        <a href="educational_videos.php?category_id=<?= (int)$category['id'] ?>" class="shrink-0 rounded-full px-4 py-2 text-xs <?= $selectedCategory === (int)$category['id'] ? 'bg-fuchsia-500 text-white' : 'bg-zinc-100 dark:bg-zinc-800 text-zinc-600 dark:text-zinc-300' ?>"><?= e($category['name']) ?></a>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <?php if (!$videos): ?>
    <p class="text-xs text-zinc-500 text-center py-10">ویدیویی در این بخش منتشر نشده است.</p>
    <?php else: ?>
    <?php foreach ($videos as $video): ?>
        <?php $embed = aparat_embed_url((string)$video['aparat_url']); ?>
        <?php if (!$embed) continue; ?>
        <article class="ev-card rounded-2xl border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-800 overflow-hidden">
            <div class="ev-frame bg-black">
                <iframe src="<?= e($embed) ?>" allow="autoplay; fullscreen" allowfullscreen title="<?= e($video['title']) ?>"></iframe>
            </div>
            <div class="p-4">
                <h2 class="text-sm font-bold text-zinc-900 dark:text-white"><?= e($video['title']) ?></h2>
                <p class="text-[11px] text-zinc-500 mt-1"><?= e($video['category_name'] ?: 'بدون بخش') ?><?= $video['chapter_number'] ? ' · فصل ' . (int)$video['chapter_number'] : '' ?></p>
            </div>
        </article>
    <?php endforeach; ?>
    <?php endif; ?>
<?php endif; ?>
</section>
<?php ui_page_end(); ?>
