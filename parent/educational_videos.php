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
$chapters = [];
$stats = ['videos' => 0, 'categories' => 0];
$selectedCategory = (int)($_GET['category_id'] ?? 0);
$selectedChapter = trim((string)($_GET['chapter'] ?? ''));

if ($ready) {
    $categories = $pdo->query("
        SELECT c.*,
               (SELECT COUNT(*) FROM educational_videos v WHERE v.category_id=c.id AND v.is_published=1) AS video_count
        FROM educational_video_categories c
        ORDER BY c.sort_order, c.name
    ")->fetchAll();
    $categoryIds = array_map('intval', array_column($categories, 'id'));
    if ($selectedCategory > 0 && !in_array($selectedCategory, $categoryIds, true)) {
        $selectedCategory = 0;
    }

    $stats['categories'] = count($categories);
    $stats['videos'] = (int)$pdo->query("SELECT COUNT(*) FROM educational_videos WHERE is_published=1")->fetchColumn();

    $chapterSql = "SELECT DISTINCT chapter_number FROM educational_videos WHERE is_published=1";
    $chapterParams = [];
    if ($selectedCategory > 0) {
        $chapterSql .= " AND category_id=?";
        $chapterParams[] = $selectedCategory;
    }
    $chapterSql .= " ORDER BY chapter_number";
    $chapterStmt = $pdo->prepare($chapterSql);
    $chapterStmt->execute($chapterParams);
    $chapters = $chapterStmt->fetchAll(PDO::FETCH_COLUMN);
    $chapterValues = array_map(static function ($chapter) {
        return $chapter === null ? 'none' : (string)(int)$chapter;
    }, $chapters);
    if ($selectedChapter !== '' && !in_array($selectedChapter, $chapterValues, true)) {
        $selectedChapter = '';
    }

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
    if ($selectedChapter === 'none') {
        $sql .= " AND v.chapter_number IS NULL";
    } elseif ($selectedChapter !== '') {
        $sql .= " AND v.chapter_number=?";
        $params[] = (int)$selectedChapter;
    }
    $sql .= " ORDER BY v.chapter_number IS NULL, v.chapter_number, v.sort_order, v.created_at DESC, v.id DESC";
    $st = $pdo->prepare($sql);
    $st->execute($params);
    $videos = $st->fetchAll();
}

$chapterLabel = static function (string $chapter): string {
    return $chapter === 'none' ? 'بدون فصل' : 'فصل ' . ui_fa_digits($chapter);
};
$filterUrl = static function (int $category, string $chapter = ''): string {
    $query = [];
    if ($category > 0) $query['category_id'] = $category;
    if ($chapter !== '') $query['chapter'] = $chapter;
    return 'educational_videos.php' . ($query ? '?' . http_build_query($query) : '');
};

$videoGroups = [];
foreach ($videos as $video) {
    $key = $video['chapter_number'] === null ? 'none' : (string)(int)$video['chapter_number'];
    $videoGroups[$key][] = $video;
}

ui_page_start('ویدیوهای آموزشی', $back, '../', false);
?>
<style>
.ev-page{min-height:calc(100vh - 76px);padding:14px 14px 34px;background:radial-gradient(ellipse at 50% 0,rgba(168,85,247,.11),transparent 42%),#fafafa}
html.dark .ev-page{background:radial-gradient(ellipse at 50% 0,rgba(168,85,247,.15),transparent 42%),#09090b}
.ev-hero{position:relative;isolation:isolate;overflow:hidden;padding:22px 20px 20px;border:1px solid rgba(255,255,255,.16);border-radius:28px;color:#fff;background:linear-gradient(125deg,#312e81 0%,#6d28d9 48%,#c026d3 100%);box-shadow:0 18px 42px rgba(109,40,217,.2)}
.ev-hero:before,.ev-hero:after{content:"";position:absolute;z-index:-1;border-radius:50%;pointer-events:none}
.ev-hero:before{width:205px;height:205px;top:-115px;left:-42px;background:#67e8f9;filter:blur(75px);opacity:.37}
.ev-hero:after{width:180px;height:180px;right:-65px;bottom:-130px;background:#f0abfc;filter:blur(62px);opacity:.5}
.ev-hero-art{position:absolute;left:18px;top:24px;width:92px;height:92px;display:grid;place-items:center;border:1px solid rgba(255,255,255,.2);border-radius:28px;background:linear-gradient(145deg,rgba(255,255,255,.2),rgba(255,255,255,.04));box-shadow:inset 0 1px rgba(255,255,255,.25),0 12px 30px rgba(30,27,75,.22);transform:rotate(-7deg)}
.ev-hero-art:before{content:"";position:absolute;inset:8px;border:1px solid rgba(255,255,255,.16);border-radius:22px}
.ev-hero-art svg{width:38px;height:38px;filter:drop-shadow(0 4px 10px rgba(0,0,0,.2))}
.ev-kicker{display:flex;align-items:center;gap:7px;color:#f5d0fe;font-size:10px;font-weight:800;letter-spacing:.04em}
.ev-kicker i{width:7px;height:7px;border-radius:50%;background:#a7f3d0;box-shadow:0 0 0 4px rgba(167,243,208,.16),0 0 14px #6ee7b7}
.ev-hero h2{max-width:70%;margin:12px 0 5px;font-size:22px;line-height:1.55;font-weight:900}
.ev-hero h2 span{color:#cffafe;text-shadow:0 0 20px rgba(103,232,249,.4)}
.ev-hero p{max-width:72%;margin:0;color:rgba(255,255,255,.77);font-size:11px;line-height:1.9}
.ev-hero-bottom{display:flex;align-items:center;gap:8px;margin-top:18px}
.ev-stat{display:flex;align-items:center;gap:7px;padding:8px 11px;border:1px solid rgba(255,255,255,.17);border-radius:15px;background:rgba(255,255,255,.1);backdrop-filter:blur(8px)}
.ev-stat strong{font-size:14px}.ev-stat span{font-size:9px;color:rgba(255,255,255,.76)}
.ev-section-head{display:flex;align-items:end;justify-content:space-between;gap:10px;margin:22px 3px 11px}
.ev-section-head h2{margin:0;color:#18181b;font-size:14px;font-weight:900}
.ev-section-head p{margin:3px 0 0;color:#71717a;font-size:10px}
html.dark .ev-section-head h2{color:#fafafa}html.dark .ev-section-head p{color:#a1a1aa}
.ev-count{white-space:nowrap;padding:6px 10px;border:1px solid #e9d5ff;border-radius:999px;color:#7e22ce;background:#faf5ff;font-size:9px;font-weight:800}
html.dark .ev-count{border-color:#581c87;color:#e9d5ff;background:rgba(88,28,135,.28)}
.ev-category-row,.ev-chapter-row{display:flex;gap:8px;overflow-x:auto;padding:2px 2px 8px;scrollbar-width:none}
.ev-category-row::-webkit-scrollbar,.ev-chapter-row::-webkit-scrollbar{display:none}
.ev-chip{flex:0 0 auto;display:inline-flex;align-items:center;gap:8px;min-height:40px;padding:0 13px;border:1px solid #e4e4e7;border-radius:15px;color:#52525b;background:rgba(255,255,255,.88);font-size:10px;font-weight:700;text-decoration:none;transition:transform .2s,border-color .2s,box-shadow .2s,background .2s}
.ev-chip:hover{transform:translateY(-2px);border-color:#c084fc;box-shadow:0 7px 18px rgba(126,34,206,.1)}
.ev-chip.is-active{border-color:transparent;color:#fff;background:linear-gradient(115deg,#7c3aed,#c026d3);box-shadow:0 7px 18px rgba(126,34,206,.23)}
.ev-chip small{display:grid;place-items:center;min-width:20px;height:20px;padding:0 5px;border-radius:8px;color:#71717a;background:#f4f4f5;font-size:9px}
.ev-chip.is-active small{color:#fff;background:rgba(255,255,255,.2)}
html.dark .ev-chip{border-color:#3f3f46;color:#d4d4d8;background:#18181b}
html.dark .ev-chip.is-active{border-color:transparent;color:#fff;background:linear-gradient(115deg,#7c3aed,#c026d3)}
html.dark .ev-chip small{color:#d4d4d8;background:#27272a}
html.dark .ev-chip.is-active small{color:#fff;background:rgba(255,255,255,.2)}
.ev-chapter-card{padding:11px;border:1px solid #e4e4e7;border-radius:21px;background:rgba(255,255,255,.72)}
html.dark .ev-chapter-card{border-color:#27272a;background:rgba(24,24,27,.7)}
.ev-chapter-head{display:flex;align-items:center;gap:9px;margin:2px 2px 10px}
.ev-chapter-icon{display:grid;place-items:center;width:34px;height:34px;border-radius:12px;color:#7c3aed;background:linear-gradient(145deg,#ede9fe,#fae8ff)}
html.dark .ev-chapter-icon{color:#e9d5ff;background:linear-gradient(145deg,#4c1d95,#701a75)}
.ev-chapter-icon svg{width:17px;height:17px}
.ev-chapter-head h3{margin:0;color:#18181b;font-size:12px;font-weight:900}
.ev-chapter-head p{margin:2px 0 0;color:#71717a;font-size:9px}
html.dark .ev-chapter-head h3{color:#fafafa}html.dark .ev-chapter-head p{color:#a1a1aa}
.ev-video-grid{display:grid;grid-template-columns:1fr;gap:11px}
.ev-video-card{overflow:hidden;border:1px solid #e4e4e7;border-radius:19px;background:#fff;box-shadow:0 7px 20px rgba(24,24,27,.045);transition:transform .24s,border-color .24s,box-shadow .24s}
.ev-video-card:hover{transform:translateY(-3px);border-color:#d8b4fe;box-shadow:0 15px 28px rgba(126,34,206,.11)}
html.dark .ev-video-card{border-color:#3f3f46;background:#18181b;box-shadow:0 8px 20px rgba(0,0,0,.18)}
.ev-frame{position:relative;aspect-ratio:16/9;background:radial-gradient(circle at 50% 45%,#27213d,#09090b 70%);overflow:hidden}
.ev-frame:after{content:"";position:absolute;inset:0;border:1px solid rgba(255,255,255,.08);pointer-events:none}
.ev-frame iframe{position:absolute;inset:0;width:100%;height:100%;border:0}
.ev-video-meta{padding:12px 13px 13px}
.ev-video-title{display:flex;align-items:flex-start;gap:8px}
.ev-play-icon{flex:0 0 27px;display:grid;place-items:center;width:27px;height:27px;border-radius:9px;color:#7c3aed;background:#f3e8ff}
.ev-play-icon svg{width:13px;height:13px}
html.dark .ev-play-icon{color:#e9d5ff;background:#3b0764}
.ev-video-title h4{margin:2px 0 0;color:#18181b;font-size:12px;line-height:1.8;font-weight:800}
html.dark .ev-video-title h4{color:#fafafa}
.ev-video-sub{margin:8px 0 0;padding-right:35px;color:#71717a;font-size:9px}
html.dark .ev-video-sub{color:#a1a1aa}
.ev-empty{padding:30px 18px;border:1px dashed #d4d4d8;border-radius:23px;text-align:center;background:rgba(255,255,255,.65)}
.ev-empty svg{width:35px;height:35px;margin:0 auto 10px;color:#a78bfa}
.ev-empty h2{margin:0;color:#27272a;font-size:13px;font-weight:900}
.ev-empty p{margin:5px 0 0;color:#71717a;font-size:10px;line-height:1.8}
html.dark .ev-empty{border-color:#3f3f46;background:rgba(24,24,27,.6)}
html.dark .ev-empty h2{color:#f4f4f5}html.dark .ev-empty p{color:#a1a1aa}
.ev-chip:focus-visible{outline:2px solid #a855f7;outline-offset:3px}
@media(prefers-reduced-motion:reduce){.ev-chip,.ev-video-card{transition:none}}
</style>

<main class="ev-page">
    <?php if (!$ready): ?>
    <div class="ev-empty">
        <p>برای فعال‌شدن ویدیوهای آموزشی، ابتدا migration شمارهٔ ۱۴ را اجرا کنید.</p>
    </div>
    <?php else: ?>
    <section class="ev-hero" aria-label="کتابخانه ویدیوهای آموزشی">
        <div class="ev-hero-art" aria-hidden="true">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="5" width="18" height="14" rx="3"/><path d="m10 9 5 3-5 3z"/><path d="M7 2v3m10-3v3"/></svg>
        </div>
        <div class="ev-kicker"><i></i> کتابخانهٔ تصویری زبان امروز</div>
        <h2>یادگیری را <span>تماشا کن</span></h2>
        <p>درس‌ها را بخش‌بندی‌شده ببین، فصل دلخواهت را انتخاب کن و قدم‌به‌قدم پیش برو.</p>
        <div class="ev-hero-bottom">
            <div class="ev-stat"><strong><?= ui_fa_digits((string)$stats['videos']) ?></strong><span>ویدیوی منتشرشده</span></div>
            <div class="ev-stat"><strong><?= ui_fa_digits((string)$stats['categories']) ?></strong><span>بخش آموزشی</span></div>
        </div>
    </section>

    <section aria-labelledby="evCategoriesTitle">
        <div class="ev-section-head">
            <div><h2 id="evCategoriesTitle">مسیر یادگیری</h2><p>یک بخش را برای دیدن ویدیوهایش انتخاب کن</p></div>
            <span class="ev-count"><?= $selectedCategory > 0 ? 'بخش انتخاب‌شده' : 'همهٔ بخش‌ها' ?></span>
        </div>
        <div class="ev-category-row">
            <a href="<?= e($filterUrl(0)) ?>" class="ev-chip <?= $selectedCategory === 0 ? 'is-active' : '' ?>">
                <span>همهٔ ویدیوها</span><small><?= ui_fa_digits((string)$stats['videos']) ?></small>
            </a>
            <?php foreach ($categories as $category): ?>
            <a href="<?= e($filterUrl((int)$category['id'])) ?>" class="ev-chip <?= $selectedCategory === (int)$category['id'] ? 'is-active' : '' ?>">
                <span><?= e($category['name']) ?></span><small><?= ui_fa_digits((string)$category['video_count']) ?></small>
            </a>
            <?php endforeach; ?>
        </div>
    </section>

    <?php if ($chapters): ?>
    <section aria-labelledby="evChaptersTitle">
        <div class="ev-section-head">
            <div><h2 id="evChaptersTitle">فصل‌بندی</h2><p>نمایش همهٔ فصل‌ها یا رفتن مستقیم به یک فصل</p></div>
        </div>
        <div class="ev-chapter-row">
            <a href="<?= e($filterUrl($selectedCategory)) ?>" class="ev-chip <?= $selectedChapter === '' ? 'is-active' : '' ?>">همهٔ فصل‌ها</a>
            <?php foreach ($chapters as $chapter): ?>
                <?php $chapterKey = $chapter === null ? 'none' : (string)(int)$chapter; ?>
                <a href="<?= e($filterUrl($selectedCategory, $chapterKey)) ?>" class="ev-chip <?= $selectedChapter === $chapterKey ? 'is-active' : '' ?>">
                    <?= e($chapterLabel($chapterKey)) ?>
                </a>
            <?php endforeach; ?>
        </div>
    </section>
    <?php endif; ?>

    <section aria-labelledby="evLibraryTitle">
        <div class="ev-section-head">
            <div><h2 id="evLibraryTitle">ویدیوها</h2><p><?= $selectedCategory > 0 ? 'فهرست بخش انتخاب‌شده' : 'درس‌های تازه برای تماشا' ?></p></div>
            <span class="ev-count"><?= ui_fa_digits((string)count($videos)) ?> ویدیو</span>
        </div>

        <?php if (!$videos): ?>
        <div class="ev-empty">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="5" width="18" height="14" rx="3"/><path d="m10 9 5 3-5 3z"/></svg>
            <h2>هنوز ویدیویی در این مسیر نیست</h2>
            <p>بخش یا فصل دیگری را انتخاب کن؛ ویدیوهای تازه به‌زودی اینجا قرار می‌گیرند.</p>
        </div>
        <?php else: ?>
        <div class="space-y-3">
            <?php foreach ($videoGroups as $chapterKey => $groupVideos): ?>
            <section class="ev-chapter-card" aria-label="<?= e($chapterLabel((string)$chapterKey)) ?>">
                <div class="ev-chapter-head">
                    <span class="ev-chapter-icon" aria-hidden="true">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M4 5.5A2.5 2.5 0 0 1 6.5 3H20v17H6.5A2.5 2.5 0 0 1 4 17.5z"/><path d="M4 17.5A2.5 2.5 0 0 1 6.5 15H20M8 7h8m-8 4h5"/></svg>
                    </span>
                    <div><h3><?= e($chapterLabel((string)$chapterKey)) ?></h3><p><?= ui_fa_digits((string)count($groupVideos)) ?> ویدیو در این فصل</p></div>
                </div>
                <div class="ev-video-grid">
                    <?php foreach ($groupVideos as $video): ?>
                        <?php $embed = aparat_embed_url((string)$video['aparat_url']); ?>
                        <?php if ($embed === null) continue; ?>
                    <article class="ev-video-card">
                        <div class="ev-frame">
                            <iframe src="<?= e($embed) ?>" loading="lazy" allow="autoplay; fullscreen" allowfullscreen title="<?= e($video['title']) ?>"></iframe>
                        </div>
                        <div class="ev-video-meta">
                            <div class="ev-video-title">
                                <span class="ev-play-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="currentColor"><path d="M8 5v14l11-7z"/></svg></span>
                                <h4><?= e($video['title']) ?></h4>
                            </div>
                            <p class="ev-video-sub"><?= e($video['category_name'] ?: 'بدون بخش') ?><?= $video['chapter_number'] !== null ? ' · ' . e($chapterLabel((string)(int)$video['chapter_number'])) : '' ?></p>
                        </div>
                    </article>
                    <?php endforeach; ?>
                </div>
            </section>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
    </section>
    <?php endif; ?>
</main>
<?php ui_page_end(); ?>
