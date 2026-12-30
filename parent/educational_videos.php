<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/ui.php';
require_once __DIR__ . '/../includes/educational_features.php';
require_once __DIR__ . '/../includes/usage.php';
require_role(['parent', 'teacher', 'secretary']);

$role = (string)current_user()['role'];
$back = $role === 'teacher' ? '../teacher/dashboard.php' : ($role === 'secretary' ? '../secretary/dashboard.php' : 'dashboard.php');
$ready = educational_features_ready($pdo);
$catalogReady = $ready && educational_video_catalog_ready($pdo);
$uploadsReady = $ready && educational_video_uploads_ready($pdo);
$sharedStudent = is_shared_student_user();
$videoChildren = [];
$videoChildId = 0;
if ($role === 'parent' && !$sharedStudent) {
    $st = $pdo->prepare("SELECT s.id, s.full_name FROM student_parent sp JOIN students s ON s.id=sp.student_id
                         WHERE sp.parent_user_id=? AND s.is_active=1 ORDER BY s.full_name");
    $st->execute([(int)current_user()['id']]);
    $videoChildren = $st->fetchAll();
    $childIds = array_map('intval', array_column($videoChildren, 'id'));
    $wantedChildId = (int)($_GET['child_id'] ?? ($_SESSION['educational_video_child'] ?? 0));
    $videoChildId = in_array($wantedChildId, $childIds, true) ? $wantedChildId : ($childIds[0] ?? 0);
    $_SESSION['educational_video_child'] = $videoChildId;
}
$categories = [];
$videos = [];
$chapters = [];
$groups = [];
$stats = ['videos' => 0, 'categories' => 0];
$selectedCategory = (int)($_GET['category_id'] ?? 0);
$selectedChapter = trim((string)($_GET['chapter'] ?? ''));
$selectedGroup = trim((string)($_GET['group'] ?? ''));

if ($ready) {
    $schoolCategoryFilter = $sharedStudent
        ? "(LOWER(c.name) LIKE '%مدرسه%'" . ($catalogReady ? " OR LOWER(COALESCE(c.group_name, '')) LIKE '%مدرسه%'" : '') . ')'
        : '1=1';
    $categories = $pdo->query("
        SELECT c.*, COALESCE(vc.video_count, 0) AS video_count
        FROM educational_video_categories c
        LEFT JOIN (
            SELECT category_id, COUNT(*) AS video_count
            FROM educational_videos
            WHERE is_published=1
            GROUP BY category_id
        ) vc ON vc.category_id=c.id
        WHERE $schoolCategoryFilter AND COALESCE(vc.video_count, 0) > 0
        ORDER BY c.sort_order, c.name
    ")->fetchAll();
    if (!$catalogReady) foreach ($categories as &$category) { $category['group_name'] = null; $category['chapter_count'] = 0; }
    unset($category);
    $courseForCategory = static fn(array $category): string => trim((string)$category['group_name']) !== ''
        ? trim((string)$category['group_name'])
        : trim((string)$category['name']);
    $groups = array_values(array_unique(array_map($courseForCategory, $categories)));
    if (!in_array($selectedGroup, $groups, true)) $selectedGroup = '';
    $selectedCategoryRow = null;
    if ($selectedGroup !== '') {
        foreach ($categories as $category) {
            if ($courseForCategory($category) === $selectedGroup && (int)$category['id'] === $selectedCategory) {
                $selectedCategoryRow = $category;
                break;
            }
        }
    }
    if (!$selectedCategoryRow) $selectedCategory = 0;
    if ($selectedGroup === '') $selectedChapter = '';

    $stats['categories'] = count($categories);
    $schoolVideoFilter = $sharedStudent
        ? " AND (LOWER(c.name) LIKE '%مدرسه%'" . ($catalogReady ? " OR LOWER(COALESCE(c.group_name, '')) LIKE '%مدرسه%'" : '') . ')'
        : '';
    $stats['videos'] = (int)$pdo->query("SELECT COUNT(*) FROM educational_videos v LEFT JOIN educational_video_categories c ON c.id=v.category_id
                                         WHERE v.is_published=1" . $schoolVideoFilter)->fetchColumn();

    if ($selectedCategory > 0) {
        $chapterSql = "SELECT DISTINCT chapter_number FROM educational_videos WHERE is_published=1 AND category_id=? AND chapter_number IS NOT NULL";
        $chapterParams = [$selectedCategory];
        if ($sharedStudent) {
            $chapterSql .= " AND EXISTS (SELECT 1 FROM educational_video_categories c WHERE c.id=educational_videos.category_id AND $schoolCategoryFilter)";
        }
        $chapterSql .= " ORDER BY chapter_number";
        $chapterStmt = $pdo->prepare($chapterSql);
        $chapterStmt->execute($chapterParams);
        $chapters = $chapterStmt->fetchAll(PDO::FETCH_COLUMN);
        $chapterValues = array_map(static fn($chapter) => (string)(int)$chapter, $chapters);
        if ($selectedChapter !== '' && !in_array($selectedChapter, $chapterValues, true)) $selectedChapter = '';
    } else {
        $selectedChapter = '';
    }

    if ($selectedCategory > 0 && $selectedChapter !== '') {
        $sql = "
            SELECT v.*, c.name AS category_name, " . ($catalogReady ? 'c.group_name' : 'NULL AS group_name') . "
            FROM educational_videos v
            JOIN educational_video_categories c ON c.id=v.category_id
            WHERE v.is_published=1 AND v.category_id=? AND v.chapter_number=?
        ";
        $params = [$selectedCategory, (int)$selectedChapter];
        if ($sharedStudent) $sql .= " AND $schoolCategoryFilter";
        $sql .= " ORDER BY v.sort_order, v.created_at DESC, v.id DESC";
        $st = $pdo->prepare($sql);
        $st->execute($params);
        $videos = $st->fetchAll();
    }
}

$chapterLabel = static function (string $chapter): string {
    return $chapter === 'none' ? 'بدون درس' : 'درس ' . ui_fa_digits($chapter);
};
if ($role === 'parent' && !$sharedStudent && $videoChildId > 0) {
    usage_track($pdo, (int)current_user()['id'], $videoChildId, 'video', 0, true);
}

ui_page_start('ویدیوهای آموزشی', $back, '../', false);
?>
<style>
.ev-page{min-height:calc(100vh - 76px);padding:14px 14px 34px;color:#fff;background:radial-gradient(ellipse at 50% -12%,rgba(147,51,234,.2),transparent 38%),#09090b}
.ev-hero{position:relative;isolation:isolate;overflow:hidden;margin:8px 4px 22px;padding:22px 20px 19px;min-height:220px;border:1px solid rgba(232,121,249,.22);border-radius:28px;background:linear-gradient(135deg,rgba(76,29,149,.7),rgba(24,24,45,.96) 58%,rgba(49,18,68,.9));box-shadow:0 20px 50px rgba(0,0,0,.28),inset 0 1px rgba(255,255,255,.08)}
.ev-hero:before,.ev-hero:after{content:"";position:absolute;z-index:-1;border-radius:999px;pointer-events:none}
.ev-hero:before{width:220px;height:220px;top:-105px;left:-66px;background:#d946ef;filter:blur(72px);opacity:.32}
.ev-hero:after{width:160px;height:160px;right:14%;bottom:-120px;background:#6366f1;filter:blur(65px);opacity:.4}
.ev-hero-art{position:absolute;left:19px;top:38px;width:100px;height:100px;display:grid;place-items:center;border:1px solid rgba(255,255,255,.2);border-radius:28px;background:linear-gradient(145deg,rgba(255,255,255,.18),rgba(255,255,255,.04));transform:rotate(-7deg)}
.ev-hero-art svg{width:36px;height:36px;color:#fff}
.ev-hero-kicker{display:flex;align-items:center;gap:7px;color:#f5d0fe;font-size:10px;font-weight:700}
.ev-hero-kicker i{width:7px;height:7px;border-radius:50%;background:#4ade80;box-shadow:0 0 0 4px rgba(74,222,128,.13),0 0 13px rgba(74,222,128,.8)}
.ev-hero h2{position:relative;z-index:1;max-width:74%;margin:15px 0 6px;color:#fff;font-size:22px;line-height:1.5;font-weight:900}
.ev-hero h2 span{color:#f0abfc}
.ev-hero p{position:relative;z-index:1;max-width:74%;margin:0;color:rgba(244,244,245,.72);font-size:11px;line-height:1.9}
.ev-hero-bottom{display:flex;align-items:center;justify-content:space-between;gap:10px;margin-top:18px}
.ev-hero-count{display:flex;align-items:center;gap:8px;color:rgba(255,255,255,.76);font-size:10px}
.ev-hero-count strong{color:#fff;font-size:18px;line-height:1}
.ev-section-heading{display:flex;align-items:end;justify-content:space-between;gap:10px;margin:0 7px 12px}
.ev-section-heading h2{margin:0;color:#fff;font-size:15px;font-weight:800}
.ev-section-heading p{margin:3px 0 0;color:#a1a1aa;font-size:10px}
.ev-count{white-space:nowrap;padding:6px 10px;border:1px solid rgba(232,121,249,.18);border-radius:999px;color:#f0abfc;background:rgba(217,70,239,.09);font-size:9px;font-weight:700}
.ev-category-row{display:flex;gap:8px;overflow-x:auto;padding:2px 6px 8px;scrollbar-width:none}
.ev-category-row::-webkit-scrollbar{display:none}
.ev-chip{flex:0 0 auto;display:inline-flex;align-items:center;gap:8px;min-height:38px;padding:0 13px;border:1px solid rgba(255,255,255,.08);border-radius:999px;color:#d4d4d8;background:linear-gradient(140deg,rgba(39,39,42,.95),rgba(24,24,27,.92));font-size:10px;font-weight:600;text-decoration:none}
.ev-chip.is-active{border-color:transparent;color:#fff;background:linear-gradient(115deg,#d946ef,#8b5cf6);box-shadow:0 5px 18px rgba(192,132,252,.25)}
.ev-chip small{color:#a1a1aa;font-size:9px}
.ev-chip.is-active small{color:#fff}
.ev-chapter-filter{margin:5px 7px 16px}
.ev-chapter-filter label{display:block;margin-bottom:6px;color:#a1a1aa;font-size:10px}
.ev-chapter-filter select{width:100%;padding:10px 12px;border:1px solid #3f3f46;border-radius:13px;color:#e4e4e7;background:#18181b;font-size:11px}
.ev-list{padding:0 6px}
.ev-row{position:relative;display:flex;width:100%;min-height:78px;align-items:center;gap:12px;margin-bottom:9px;padding:10px;border:1px solid rgba(255,255,255,.075);border-radius:18px;color:#fff;text-align:right;background:linear-gradient(110deg,rgba(39,39,42,.96),rgba(24,24,27,.96));box-shadow:0 7px 18px rgba(0,0,0,.12);transition:transform .2s,border-color .2s,background .2s}
.ev-row:hover{transform:translateY(-2px);border-color:rgba(232,121,249,.32)}
.ev-row:focus-visible,.ev-chip:focus-visible{outline:2px solid #e879f9;outline-offset:3px}
.ev-row-icon{display:grid;flex:0 0 54px;width:54px;height:54px;place-items:center;border:1px solid rgba(255,255,255,.13);border-radius:14px;color:#fff;background:linear-gradient(145deg,#c026d3,#7c3aed);box-shadow:0 4px 14px rgba(0,0,0,.24)}
.ev-row-icon svg{width:22px;height:22px}
.ev-row-copy{flex:1;min-width:0}
.ev-row-copy strong{display:block;overflow:hidden;color:#fafafa;font-size:12px;line-height:1.8;font-weight:700;text-overflow:ellipsis;white-space:nowrap}
.ev-row-copy small{display:block;margin-top:3px;overflow:hidden;color:#a1a1aa;font-size:10px;text-overflow:ellipsis;white-space:nowrap}
.ev-row-play{display:grid;flex:0 0 32px;width:32px;height:32px;place-items:center;border-radius:50%;color:#fff;background:rgba(232,121,249,.14)}
.ev-row-play svg{width:15px;height:15px}
.ev-empty{margin:18px 6px 0;padding:30px 18px;border:1px solid rgba(232,121,249,.2);border-radius:22px;text-align:center;background:radial-gradient(circle at 50% 0,rgba(168,85,247,.16),transparent 58%),linear-gradient(145deg,#18131f,#18181b)}
.ev-empty svg{width:38px;height:38px;margin:0 auto 10px;color:#e879f9}
.ev-empty h2{margin:0;color:#f4f4f5;font-size:13px;font-weight:900}
.ev-empty p{margin:5px 0 0;color:#a1a1aa;font-size:10px;line-height:1.8}
.ev-player[hidden]{display:none}
.ev-player{position:fixed;inset:0;z-index:80;display:grid;place-items:center;padding:18px;background:rgba(0,0,0,.82);backdrop-filter:blur(10px)}
.ev-player-card{width:min(100%,520px);overflow:hidden;border:1px solid rgba(232,121,249,.24);border-radius:22px;background:#18181b;box-shadow:0 24px 80px rgba(0,0,0,.5)}
.ev-player-head{display:flex;align-items:center;gap:12px;padding:12px 14px}
.ev-player-head h2{flex:1;overflow:hidden;margin:0;color:#fafafa;font-size:12px;text-overflow:ellipsis;white-space:nowrap}
.ev-player-close{display:grid;width:34px;height:34px;place-items:center;border:1px solid #3f3f46;border-radius:11px;color:#e4e4e7;background:#27272a}
.ev-player-close svg{width:17px;height:17px}
.ev-player-frame{position:relative;aspect-ratio:16/9;background:#09090b}
.ev-player-frame iframe,.ev-player-frame video{position:absolute;inset:0;width:100%;height:100%;border:0}
@media(max-width:360px){.ev-hero{padding-inline:15px}.ev-hero-art{left:8px;transform:scale(.82) rotate(-7deg)}.ev-hero h2,.ev-hero p{max-width:78%}}
@media(prefers-reduced-motion:reduce){.ev-row{transition:none}}
</style>

<main class="ev-page">
    <?php if (!$ready): ?>
    <div class="ev-empty">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="5" width="18" height="14" rx="3"/><path d="m10 9 5 3-5 3z"/></svg>
        <h2>ویدیوهای آموزشی</h2>
        <p>برای فعال‌شدن ویدیوهای آموزشی، ابتدا migration شمارهٔ ۱۴ را اجرا کنید.</p>
    </div>
    <?php elseif (!$videos && !$categories): ?>
    <div class="ev-empty">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="5" width="18" height="14" rx="3"/><path d="m10 9 5 3-5 3z"/></svg>
        <h2>هنوز ویدیویی منتشر نشده است</h2>
        <p>ویدیوهای تازه به‌زودی در اینجا قرار می‌گیرند.</p>
    </div>
    <?php else: ?>
    <?php if (!$catalogReady): ?><p class="ev-empty">برای گروه‌بندی کتاب‌ها و تعیین تعداد درس‌ها، migration شمارهٔ ۱۵ را اجرا کنید.</p><?php endif; ?>
    <?php if ($role === 'parent' && !$sharedStudent && $videoChildren): ?>
    <form method="GET" class="ev-chapter-filter">
        <label for="evChildFilter">تماشای ویدیو برای</label>
        <select id="evChildFilter" name="child_id" onchange="this.form.submit()">
            <?php foreach ($videoChildren as $child): ?>
            <option value="<?= (int)$child['id'] ?>" <?= $videoChildId === (int)$child['id'] ? 'selected' : '' ?>><?= e($child['full_name']) ?></option>
            <?php endforeach; ?>
        </select>
    </form>
    <?php endif; ?>
    <section class="ev-hero" aria-label="کتابخانه ویدیوهای آموزشی">
        <div class="ev-hero-art" aria-hidden="true">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="5" width="18" height="14" rx="3"/><path d="m10 9 5 3-5 3z"/></svg>
        </div>
        <div class="ev-hero-kicker"><i></i> کتابخانهٔ تصویری زبان امروز</div>
        <h2>یادگیری، با یک <span>پلی</span> تازه</h2>
        <p>یک درس را انتخاب کن و همراه ویدیو قدم‌به‌قدم پیش برو.</p>
        <div class="ev-hero-bottom">
            <div class="ev-count"><?= ui_fa_digits((string)$stats['categories']) ?> کتاب آموزشی</div>
            <div class="ev-hero-count"><strong><?= ui_fa_digits((string)$stats['videos']) ?></strong><span>ویدیو<br>برای تماشا</span></div>
        </div>
    </section>

    <?php if ($categories): ?>
    <form method="GET" class="ev-chapter-filter space-y-3" aria-label="انتخاب دوره، کتاب و درس">
        <?php if ($role === 'parent' && $videoChildId > 0): ?><input type="hidden" name="child_id" value="<?= $videoChildId ?>"><?php endif; ?>
        <div>
            <label for="evCourseFilter">۱. انتخاب دوره</label>
            <select id="evCourseFilter" name="group" onchange="this.form.submit()">
                <option value="">انتخاب دوره</option>
                <?php foreach ($groups as $course): ?>
                <option value="<?= e($course) ?>" <?= $selectedGroup === $course ? 'selected' : '' ?>><?= e($course) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <?php if ($selectedGroup !== ''): ?>
        <div>
            <label for="evBookFilter">۲. انتخاب کتاب</label>
            <select id="evBookFilter" name="category_id" onchange="this.form.submit()">
                <option value="">انتخاب کتاب</option>
                <?php foreach ($categories as $category): ?>
                    <?php if ($courseForCategory($category) !== $selectedGroup) continue; ?>
                <option value="<?= (int)$category['id'] ?>" <?= $selectedCategory === (int)$category['id'] ? 'selected' : '' ?>><?= e($category['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <?php endif; ?>
        <?php if ($selectedCategory > 0): ?>
        <div>
            <label for="evChapterFilter">۳. انتخاب درس</label>
            <select id="evChapterFilter" name="chapter" onchange="this.form.submit()">
                <option value="">انتخاب درس</option>
                <?php foreach ($chapters as $chapter): $chapterKey = (string)(int)$chapter; ?>
                <option value="<?= e($chapterKey) ?>" <?= $selectedChapter === $chapterKey ? 'selected' : '' ?>><?= e($chapterLabel($chapterKey)) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <?php endif; ?>
    </form>
    <?php endif; ?>

    <section aria-labelledby="evLibraryTitle">
        <div class="ev-section-heading">
            <div><h2 id="evLibraryTitle">کتابخانه‌ی ویدیوها</h2><p>دوره، کتاب و درس را به‌ترتیب انتخاب کن</p></div>
            <span class="ev-count"><?= ui_fa_digits((string)count($videos)) ?> ویدیو</span>
        </div>
        <?php if ($selectedGroup === '' || $selectedCategory < 1 || $selectedChapter === ''): ?>
        <div class="ev-empty">
            <h2>ویدیوهای درس اینجا نمایش داده می‌شوند</h2>
            <p>ابتدا دوره، سپس کتاب و در پایان درس را انتخاب کن.</p>
        </div>
        <?php elseif (!$videos): ?>
        <div class="ev-empty">
            <h2>ویدیویی در این فهرست نیست</h2>
            <p>گروه، کتاب یا درس دیگری را انتخاب کن.</p>
        </div>
        <?php else: ?>
        <div class="ev-list">
            <?php foreach ($videos as $video): ?>
                <?php
                $isUploadedVideo = $uploadsReady && !empty($video['video_path']);
                $videoUrl = $isUploadedVideo ? '../educational_videos/media.php?id=' . (int)$video['id'] : (aparat_embed_url((string)($video['aparat_url'] ?? '')) ?? '');
                ?>
                <?php if ($videoUrl === '') continue; ?>
            <button type="button" class="ev-row" data-video-type="<?= $isUploadedVideo ? 'file' : 'aparat' ?>" data-video-url="<?= e($videoUrl) ?>" data-video-title="<?= e($video['title']) ?>">
                <span class="ev-row-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="currentColor"><path d="M8 5v14l11-7z"/></svg></span>
                <span class="ev-row-copy">
                    <strong><?= e($video['title']) ?></strong>
                    <small><?= e($video['group_name'] ?: $video['category_name']) ?> · <?= e($video['category_name']) ?><?= $video['chapter_number'] !== null ? ' · ' . e($chapterLabel((string)(int)$video['chapter_number'])) : '' ?></small>
                </span>
                <span class="ev-row-play" aria-hidden="true"><svg viewBox="0 0 24 24" fill="currentColor"><path d="M8 5v14l11-7z"/></svg></span>
            </button>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
    </section>
    <?php endif; ?>
</main>
<div id="evVideoPlayer" class="ev-player" hidden aria-hidden="true">
    <section class="ev-player-card" role="dialog" aria-modal="true" aria-labelledby="evVideoTitle">
        <div class="ev-player-head">
            <h2 id="evVideoTitle"></h2>
            <button type="button" class="ev-player-close" data-video-close aria-label="بستن پخش‌کننده">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="m18 6-12 12M6 6l12 12"/></svg>
            </button>
        </div>
        <div class="ev-player-frame">
            <iframe id="evVideoFrame" src="about:blank" allow="autoplay; fullscreen" allowfullscreen title="پخش ویدیوی آموزشی"></iframe>
            <video id="evVideoLocal" class="hidden" controls playsinline preload="metadata"></video>
        </div>
    </section>
</div>
<script>
(() => {
    const player = document.getElementById('evVideoPlayer');
    const frame = document.getElementById('evVideoFrame');
    const localVideo = document.getElementById('evVideoLocal');
    const title = document.getElementById('evVideoTitle');
    if (!player || !frame || !title) return;

    let activeButton = null;
    window.evVideoIsPlaying = false;
    const closePlayer = () => {
        window.evVideoIsPlaying = false;
        frame.src = 'about:blank';
        localVideo.pause();
        localVideo.removeAttribute('src');
        localVideo.load();
        localVideo.classList.add('hidden');
        frame.classList.remove('hidden');
        player.hidden = true;
        player.setAttribute('aria-hidden', 'true');
        document.body.classList.remove('overflow-hidden');
        if (activeButton) activeButton.focus();
        activeButton = null;
    };

    document.querySelectorAll('.ev-row[data-video-url]').forEach(button => {
        button.addEventListener('click', () => {
            activeButton = button;
            title.textContent = button.dataset.videoTitle || '';
            if (button.dataset.videoType === 'file') {
                frame.src = 'about:blank';
                frame.classList.add('hidden');
                localVideo.classList.remove('hidden');
                localVideo.src = button.dataset.videoUrl;
                window.evVideoIsPlaying = false;
                localVideo.play().catch(() => { window.evVideoIsPlaying = false; });
            } else {
                localVideo.pause();
                localVideo.removeAttribute('src');
                localVideo.classList.add('hidden');
                frame.classList.remove('hidden');
                frame.src = button.dataset.videoUrl;
                window.evVideoIsPlaying = true;
            }
            player.hidden = false;
            player.setAttribute('aria-hidden', 'false');
            document.body.classList.add('overflow-hidden');
            player.querySelector('[data-video-close]').focus();
        });
    });
    player.addEventListener('click', event => {
        if (event.target === player || event.target.closest('[data-video-close]')) closePlayer();
    });
    localVideo.addEventListener('play', () => { window.evVideoIsPlaying = true; });
    localVideo.addEventListener('pause', () => { window.evVideoIsPlaying = false; });
    localVideo.addEventListener('ended', () => { window.evVideoIsPlaying = false; });
    document.addEventListener('keydown', event => {
        if (event.key === 'Escape' && !player.hidden) closePlayer();
    });
})();
</script>
<?php if ($role === 'parent' && !$sharedStudent && $videoChildId > 0): ?>
<?= usage_heartbeat_js('video', $videoChildId, 'window.evVideoIsPlaying === true', true) ?>
<?php endif; ?>
<?php ui_page_end(); ?>
