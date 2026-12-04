<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/podcast_functions.php';
require_once __DIR__ . '/../includes/usage.php';
require_role($PODCAST_ROLES ?? ['parent']);   // پنل معلم همین صفحه را با نقش teacher باز می‌کند
$plusMode = !empty($PODCAST_PLUS);
$plusLevels = ['children' => 'کودکان', 'beginner' => 'مقدماتی', 'intermediate' => 'متوسط', 'advanced' => 'پیشرفته'];
// کدام فرزند گوش می‌دهد؟ (فعالیت پادکست به نام همان فرزند ثبت می‌شود، نه همه‌ی فرزندان والد)
$podcastChildren = []; $podcastChildId = 0;
if (is_shared_student_user()) {
    $podcastChildId = 0;
} elseif ((current_user()['role'] ?? '') === 'parent') {
    $st = $pdo->prepare("SELECT s.id, s.full_name FROM student_parent sp JOIN students s ON s.id = sp.student_id
                         WHERE sp.parent_user_id = ? AND s.is_active = 1 ORDER BY s.full_name");
    $st->execute([current_user()['id']]);
    $podcastChildren = $st->fetchAll();
    $ids = array_map(fn($c) => (int)$c['id'], $podcastChildren);
    $want = (int)($_GET['child_id'] ?? ($_SESSION['podcast_child'] ?? 0));
    $podcastChildId = in_array($want, $ids, true) ? $want : ($ids[0] ?? 0);
    $_SESSION['podcast_child'] = $podcastChildId;
    if ($podcastChildId && !$plusMode) usage_track($pdo, (int)current_user()['id'], $podcastChildId, 'podcast', 0, true);   // ثبت «سر زدن به پادکست»
}

$settings = get_settings();
$appName  = $settings['app_name'] ?? 'آموزشگاه زبان';
$plusSchemaReady = podcast_plus_ready($pdo);
$ready    = podcast_ready($pdo) && (!$plusMode || $plusSchemaReady);

$categories = [];
$episodes   = [];
if ($ready) {
    if ($plusMode) {
        $episodes = $pdo->query("SELECT e.id, e.title, e.description, e.lyrics, e.category_id, e.plus_level, e.duration_seconds, e.cover_path, e.play_count,
                                        CASE e.plus_level WHEN 'children' THEN 'کودکان' WHEN 'beginner' THEN 'مقدماتی'
                                             WHEN 'intermediate' THEN 'متوسط' WHEN 'advanced' THEN 'پیشرفته' END AS category_name
                                 FROM podcast_episodes e
                                 WHERE e.is_plus = 1 AND e.is_published = 1
                                 ORDER BY FIELD(e.plus_level, 'children', 'beginner', 'intermediate', 'advanced'), e.created_at DESC, e.id DESC")->fetchAll();
    } else {
        $standardFilter = $plusSchemaReady ? ' AND e.is_plus=0' : '';
        $schoolCategoryFilter = is_shared_student_user()
            ? " WHERE (LOWER(c.name) LIKE '%مدرسه%' OR LOWER(COALESCE(c.group_name, '')) LIKE '%مدرسه%')"
            : '';
        $schoolEpisodeFilter = is_shared_student_user()
            ? " AND e.category_id IN (SELECT c.id FROM podcast_categories c WHERE LOWER(c.name) LIKE '%مدرسه%' OR LOWER(COALESCE(c.group_name, '')) LIKE '%مدرسه%')"
            : '';
        $categories = $pdo->query("SELECT c.*, (SELECT COUNT(*) FROM podcast_episodes e WHERE e.category_id=c.id AND e.is_published=1$standardFilter) AS ep_count
                                   FROM podcast_categories c$schoolCategoryFilter
                                   HAVING ep_count > 0
                                   ORDER BY sort_order, name")->fetchAll();
        $typeFilter = $plusSchemaReady ? ' AND e.is_plus=0' : '';
        $episodes = $pdo->query("SELECT e.id, e.title, e.description, e.lyrics, e.category_id, e.duration_seconds, e.cover_path, e.play_count, c.name AS category_name
                                 FROM podcast_episodes e LEFT JOIN podcast_categories c ON c.id = e.category_id
                                 WHERE e.is_published = 1$typeFilter$schoolEpisodeFilter ORDER BY e.created_at DESC, e.id DESC")->fetchAll();
    }
}
$episodesJson = json_encode(array_map(function ($e) {
    return [
        'id' => (int)$e['id'], 'title' => $e['title'], 'description' => $e['description'], 'lyrics' => (string)($e['lyrics'] ?? ''),
        'category_id' => $e['category_id'] ? (int)$e['category_id'] : null, 'category_name' => $e['category_name'],
        'duration' => (int)$e['duration_seconds'], 'has_cover' => !empty($e['cover_path']),
    ];
}, $episodes), JSON_UNESCAPED_UNICODE | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP);

// ---------------------------------------------------------------------
// گروه‌بندی دسته‌ها: دسته‌هایی که group_name یکسان دارند (مثلاً Family 1..N)
// زیر یک دکمه‌ی گروه (Family) جمع می‌شوند؛ با کلیک روی آن، زیرمجموعه‌ها باز می‌شوند.
// $chipItems ترتیب نمایش چیپ‌های ردیف اول را نگه می‌دارد.
// ---------------------------------------------------------------------
$groupMembers = [];   // نام گروه => [دسته‌ها]
$chipItems    = [];   // ['type'=>'cat'|'group', ...]
foreach ($categories as $c) {
    $g = trim((string)($c['group_name'] ?? ''));
    if ($g === '') {
        $chipItems[] = ['type' => 'cat', 'cat' => $c];
    } else {
        if (!isset($groupMembers[$g])) {
            $groupMembers[$g] = [];
            $chipItems[] = ['type' => 'group', 'name' => $g];
        }
        $groupMembers[$g][] = $c;
    }
}
foreach ($groupMembers as $g => &$members) {
    usort($members, fn($a, $b) => strnatcasecmp((string)$a['name'], (string)$b['name']));
}
unset($members);
$groupsJson = json_encode(array_map(function ($members) {
    return array_map(fn($c) => ['id' => (int)$c['id'], 'name' => $c['name']], $members);
}, $groupMembers), JSON_UNESCAPED_UNICODE | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP);
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" class="<?= html_theme_class() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>پادکست | <?= e($appName) ?></title>
    <link rel="manifest" href="<?= BASE_URL ?>/manifest.php">
    <link href="../assets/css/style.css" rel="stylesheet">
    <script src="../assets/js/tailwind.js"></script>
    <script>tailwind.config = { darkMode: 'class' };</script>
    <style>
        .pc-scrollbar-none::-webkit-scrollbar { display: none; }
        .pc-scrollbar-none { -ms-overflow-style: none; scrollbar-width: none; }
        @keyframes pc-spin { from { transform: rotate(0deg); } to { transform: rotate(360deg); } }
        .pc-spinning { animation: pc-spin 8s linear infinite; }
    </style>
</head>
<body class="bg-zinc-950">
<div class="max-w-md mx-auto min-h-screen bg-zinc-950 pb-24 relative">

    <!-- Header -->
    <header class="bg-gradient-to-b from-fuchsia-900/40 to-zinc-950 px-5 pt-12 pb-6 flex items-center gap-3 sticky top-0 z-10 backdrop-blur">
        <a href="dashboard.php" class="text-zinc-300">
            <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
        </a>
        <div class="flex-1">
            <h1 class="text-white text-lg font-bold flex items-center gap-2">
                <svg class="w-5 h-5 text-fuchsia-400" fill="currentColor" viewBox="0 0 24 24"><path d="M12 3c-4.97 0-9 4.03-9 9a9 9 0 0018 0c0-4.97-4.03-9-9-9zm0 3a1 1 0 011 1v5a1 1 0 01-.293.707l-3 3a1 1 0 01-1.414-1.414L11 11.586V7a1 1 0 011-1z"/></svg>
                <?= $plusMode ? 'Podcast Plus' : 'Podcast' ?>
            </h1>
            <p class="text-[11px] text-zinc-400 mt-0.5"><?= $plusMode ? 'Listeningهای تکمیلی همراه با متن' : 'فایل‌های صوتی آموزشی آموزشگاه' ?></p>
        </div>
    </header>

<?php if (count($podcastChildren) > 1): ?>
    <div class="px-5 pt-4">
        <p class="text-[11px] text-zinc-400 mb-1.5">کدام فرزند گوش می‌دهد؟ (فعالیت به نام او ثبت می‌شود)</p>
        <div class="flex gap-2 overflow-x-auto pc-scrollbar-none pb-1">
            <?php foreach ($podcastChildren as $pc): ?>
            <a href="?child_id=<?= (int)$pc['id'] ?>" dir="auto" class="flex-shrink-0 px-4 py-1.5 rounded-full text-xs font-medium <?= (int)$pc['id'] === $podcastChildId ? 'bg-fuchsia-500 text-white' : 'bg-zinc-800 text-zinc-300' ?>"><?= e($pc['full_name']) ?></a>
            <?php endforeach; ?>
        </div>
    </div>
<?php endif; ?>

<?php if (!$ready || !$episodes): ?>
    <div class="mx-5 mt-8 bg-zinc-900 border border-zinc-800 rounded-2xl p-6 text-center">
        <svg class="w-10 h-10 text-zinc-600 mx-auto mb-3" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M9 19V6l12-3v13M9 19c0 1.1-1.34 2-3 2s-3-.9-3-2 1.34-2 3-2 3 .9 3 2zm12-3c0 1.1-1.34 2-3 2s-3-.9-3-2 1.34-2 3-2 3 .9 3 2z"/></svg>
        <p class="text-sm text-zinc-400"><?= !$ready && $plusMode ? 'برای فعال‌سازی پادکست پلاس، migration شماره ۱۰ را اجرا کنید.' : 'هنوز اپیزودی منتشر نشده است.' ?></p>
    </div>
<?php else: ?>

    <!-- دسته‌بندی‌ها -->
    <?php if ($categories || $plusMode): ?>
    <div class="px-5 mb-2">
        <div class="flex gap-2 overflow-x-auto pc-scrollbar-none pb-1">
            <button type="button" onclick="filterCat(null,this)" class="cat-chip flex-shrink-0 px-4 py-2 rounded-full text-xs font-medium bg-white text-zinc-900" data-cat="all">همه</button>
            <?php if ($plusMode): foreach ($plusLevels as $level => $label): ?>
            <button type="button" onclick="filterCat('<?= e($level) ?>',this)" class="cat-chip flex-shrink-0 px-4 py-2 rounded-full text-xs font-medium bg-zinc-800 text-zinc-300" data-cat="<?= e($level) ?>"><?= e($label) ?></button>
            <?php endforeach; endif; ?>
            <?php if (!$plusMode): ?>
            <?php foreach ($chipItems as $item): ?>
            <?php if ($item['type'] === 'group'): ?>
            <button type="button" onclick="filterGroup(this.dataset.group,this)" data-group="<?= e($item['name']) ?>" class="cat-chip group-chip flex-shrink-0 px-4 py-2 rounded-full text-xs font-medium bg-zinc-800 text-zinc-300 flex items-center gap-1">
                <?= e($item['name']) ?>
                <svg class="group-arrow w-3 h-3 transition-transform" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M19 9l-7 7-7-7"/></svg>
            </button>
            <?php continue; endif; $c = $item['cat']; ?>
            <button type="button" onclick="filterCat(<?= (int)$c['id'] ?>,this)" class="cat-chip flex-shrink-0 px-4 py-2 rounded-full text-xs font-medium bg-zinc-800 text-zinc-300" data-cat="<?= (int)$c['id'] ?>"><?= e($c['name']) ?></button>
            <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </div>
    <!-- زیرمجموعه‌ی گروه انتخاب‌شده (مثلاً Family 1, Family 2, ...) -->
    <div id="subChipsWrap" class="hidden px-5 mb-2">
        <div id="subChips" class="flex gap-2 overflow-x-auto pc-scrollbar-none pb-1 border-r-2 border-fuchsia-500/60 pr-2"></div>
    </div>
    <?php endif; ?>

    <!-- لیست اپیزودها -->
    <div class="px-5 pt-3 space-y-2" id="epList">
        <?php foreach ($episodes as $i => $ep): ?>
        <button type="button" onclick="playEpisode(<?= (int)$ep['id'] ?>)"
            class="ep-row w-full flex items-center gap-3 bg-zinc-900 hover:bg-zinc-800 border border-zinc-800 rounded-2xl p-2.5 text-right transition-colors"
            data-cat="<?= $plusMode ? e((string)$ep['plus_level']) : ($ep['category_id'] ? (int)$ep['category_id'] : '') ?>" data-id="<?= (int)$ep['id'] ?>">
            <div class="w-14 h-14 rounded-xl overflow-hidden flex-shrink-0 bg-gradient-to-br <?= podcast_gradient((int)$ep['id']) ?> flex items-center justify-center relative">
                <?php if ($ep['cover_path']): ?>
                    <img src="../podcast/media.php?type=cover&id=<?= (int)$ep['id'] ?>" class="w-full h-full object-cover" alt="" loading="lazy">
                <?php else: ?>
                    <svg class="w-6 h-6 text-white/90" fill="currentColor" viewBox="0 0 24 24"><path d="M8 5v14l11-7z"/></svg>
                <?php endif; ?>
                <div class="ep-playing-badge hidden absolute inset-0 bg-black/50 flex items-center justify-center">
                    <svg class="w-5 h-5 text-white" fill="currentColor" viewBox="0 0 24 24"><path d="M6 4h4v16H6zM14 4h4v16h-4z"/></svg>
                </div>
            </div>
            <div class="flex-1 min-w-0">
                <p class="text-sm font-medium text-white truncate"><?= e($ep['title']) ?></p>
                <p class="text-[11px] text-zinc-400 mt-0.5 truncate"><?= e($ep['category_name'] ?? 'عمومی') ?> · <?= e(podcast_fmt_duration((int)$ep['duration_seconds'])) ?></p>
            </div>
            <?php if (trim((string)($ep['lyrics'] ?? '')) !== ''): ?>
            <span role="button" tabindex="0" onclick="event.stopPropagation(); showLyricsFor(<?= (int)$ep['id'] ?>)"
                  class="flex-shrink-0 px-2.5 py-1 rounded-full text-[10px] font-medium bg-fuchsia-500/20 text-fuchsia-300 border border-fuchsia-500/40">متن</span>
            <?php endif; ?>
            <svg class="w-5 h-5 text-zinc-500 flex-shrink-0" fill="currentColor" viewBox="0 0 24 24"><path d="M8 5v14l11-7z"/></svg>
        </button>
        <?php endforeach; ?>
    </div>
    <p id="emptyFilter" class="hidden text-center text-xs text-zinc-500 mt-8">اپیزودی در این دسته نیست.</p>

<?php endif; ?>
</div>

<!-- ============== Mini player (پایین صفحه) ============== -->
<div id="miniPlayer" class="hidden fixed bottom-0 left-0 right-0 max-w-md mx-auto z-40">
    <div class="bg-zinc-900/95 backdrop-blur border-t border-zinc-800 px-3 pt-1">
        <div class="h-1 bg-zinc-700 rounded-full overflow-hidden cursor-pointer" id="miniSeek">
            <div id="miniProgress" class="h-full bg-fuchsia-500 w-0"></div>
        </div>
        <div class="flex items-center gap-3 py-2 cursor-pointer" onclick="openFullPlayer()">
            <div id="miniCover" class="w-10 h-10 rounded-lg overflow-hidden flex-shrink-0 bg-gradient-to-br from-fuchsia-500 to-purple-600"></div>
            <div class="flex-1 min-w-0">
                <p id="miniTitle" class="text-xs font-medium text-white truncate">—</p>
                <p id="miniSub" class="text-[10px] text-zinc-400 truncate">—</p>
            </div>
            <button type="button" onclick="event.stopPropagation(); togglePlay()" id="miniPlayBtn" class="w-9 h-9 rounded-full bg-white flex items-center justify-center flex-shrink-0">
                <svg id="miniPlayIcon" class="w-4 h-4 text-zinc-900" fill="currentColor" viewBox="0 0 24 24"><path d="M8 5v14l11-7z"/></svg>
            </button>
        </div>
    </div>
</div>

<!-- ============== Full-screen player (اسپاتیفای‌وار) ============== -->
<div id="fullPlayer" class="hidden fixed inset-0 z-50 bg-gradient-to-b from-fuchsia-950 via-zinc-950 to-zinc-950">
    <div class="max-w-md mx-auto h-full overflow-y-auto flex flex-col px-6 pt-12 pb-8">
        <div class="flex items-center justify-between mb-8">
            <button type="button" onclick="closeFullPlayer()" class="text-zinc-300"><svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/></svg></button>
            <p id="fullCategory" class="text-[11px] text-zinc-400 tracking-wide">پادکست</p>
            <button type="button" id="lyricsBtnTop" onclick="openLyrics()" class="hidden px-3 py-1.5 rounded-full text-[11px] font-medium bg-fuchsia-500/25 text-fuchsia-200 border border-fuchsia-400/50 items-center gap-1">
                <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h10"/></svg>
                متن
            </button>
            <div id="lyricsBtnSpacer" class="w-6"></div>
        </div>

        <div class="flex-1 flex items-center justify-center min-h-[13rem]">
            <div id="fullCoverWrap" class="w-64 h-64 rounded-full overflow-hidden shadow-2xl bg-gradient-to-br from-fuchsia-500 to-purple-600 flex items-center justify-center pc-spinning">
                <svg class="w-16 h-16 text-white/80" fill="currentColor" viewBox="0 0 24 24"><path d="M12 3c-4.97 0-9 4.03-9 9a9 9 0 0018 0c0-4.97-4.03-9-9-9zm0 3a1 1 0 011 1v5a1 1 0 01-.293.707l-3 3a1 1 0 01-1.414-1.414L11 11.586V7a1 1 0 011-1z"/></svg>
            </div>
        </div>

        <div class="text-center mb-6">
            <h2 id="fullTitle" class="text-white text-xl font-bold mb-1">—</h2>
            <p id="fullDesc" class="text-zinc-400 text-xs leading-6 max-h-16 overflow-y-auto pc-scrollbar-none"></p>
        </div>

        <div class="mb-2">
            <div class="h-1.5 bg-zinc-700 rounded-full overflow-hidden cursor-pointer" id="fullSeek">
                <div id="fullProgress" class="h-full bg-white w-0"></div>
            </div>
            <div class="flex justify-between text-[10px] text-zinc-400 mt-1.5" dir="ltr">
                <span id="fullCurTime">0:00</span>
                <span id="fullDurTime">0:00</span>
            </div>
        </div>

        <div class="flex items-center justify-center gap-6 mt-4">
            <button type="button" onclick="seekBy(-15)" class="text-zinc-300 flex flex-col items-center gap-0.5">
                <svg class="w-7 h-7" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 15L4 10l5-5M4 10h11a4 4 0 010 8h-1"/></svg>
                <span class="text-[9px]">۱۵ ثانیه</span>
            </button>
            <button type="button" onclick="togglePlay()" class="w-16 h-16 rounded-full bg-white flex items-center justify-center">
                <svg id="fullPlayIcon" class="w-7 h-7 text-zinc-900" fill="currentColor" viewBox="0 0 24 24"><path d="M8 5v14l11-7z"/></svg>
            </button>
            <button type="button" onclick="seekBy(15)" class="text-zinc-300 flex flex-col items-center gap-0.5">
                <svg class="w-7 h-7" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 15l5-5-5-5M20 10H9a4 4 0 000 8h1"/></svg>
                <span class="text-[9px]">۱۵ ثانیه</span>
            </button>
        </div>

        <div class="flex items-center justify-center gap-2 mt-8">
            <button type="button" onclick="setRate(1)" class="rate-btn px-3 py-1.5 rounded-full text-[11px] bg-white text-zinc-900" data-rate="1">۱x</button>
            <button type="button" onclick="setRate(1.25)" class="rate-btn px-3 py-1.5 rounded-full text-[11px] bg-zinc-800 text-zinc-300" data-rate="1.25">۱.۲۵x</button>
            <button type="button" onclick="setRate(1.5)" class="rate-btn px-3 py-1.5 rounded-full text-[11px] bg-zinc-800 text-zinc-300" data-rate="1.5">۱.۵x</button>
            <button type="button" onclick="setRate(2)" class="rate-btn px-3 py-1.5 rounded-full text-[11px] bg-zinc-800 text-zinc-300" data-rate="2">۲x</button>
        </div>
        <div class="flex justify-center mt-4">
            <button type="button" id="lyricsBtn" onclick="openLyrics()" class="hidden px-5 py-2 rounded-full text-xs font-medium bg-fuchsia-500/20 text-fuchsia-300 border border-fuchsia-500/40 flex items-center gap-1.5">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h10"/></svg>
                متن پادکست
            </button>
        </div>
    </div>
</div>

<!-- ============== متن پادکست (Lyrics) ============== -->
<div id="lyricsPanel" class="hidden fixed inset-0 z-[60] bg-zinc-950/98 backdrop-blur">
    <div class="max-w-md mx-auto h-full flex flex-col">
        <div class="flex items-center justify-between px-6 pt-12 pb-4 border-b border-zinc-800">
            <h3 id="lyricsTitle" class="text-white text-sm font-bold truncate">متن پادکست</h3>
            <button type="button" onclick="closeLyrics()" class="text-zinc-300 text-xs border border-zinc-700 rounded-full px-3 py-1">بستن</button>
        </div>
        <div class="flex-1 overflow-y-auto px-6 py-5">
            <p id="lyricsText" dir="auto" class="text-zinc-100 text-base leading-9" style="white-space: pre-wrap;"></p>
        </div>
    </div>
</div>

<!-- Bottom Nav (مثل بقیه‌ی پنل والدین) -->
<nav class="fixed bottom-0 left-0 right-0 max-w-md mx-auto bg-zinc-900 border-t border-zinc-800 flex items-center justify-around py-3 px-2 z-30" id="bottomNav">
    <a href="dashboard.php" class="flex flex-col items-center gap-1 text-zinc-400">
        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 12l2-2m0 0l7-7 7 7M5 10v10a1 1 0 001 1h3m10-11l2 2m-2-2v10a1 1 0 01-1 1h-3m-6 0a1 1 0 001-1v-4a1 1 0 011-1h2a1 1 0 011 1v4a1 1 0 001 1"/></svg>
        <span class="text-[10px] font-medium">داشبورد</span>
    </a>
    <a href="<?= $plusMode ? 'podcast_plus.php' : 'podcast.php' ?>" class="flex flex-col items-center gap-1 text-fuchsia-400">
        <svg class="w-5 h-5" fill="currentColor" viewBox="0 0 24 24"><path d="M12 3c-4.97 0-9 4.03-9 9a9 9 0 0018 0c0-4.97-4.03-9-9-9zm0 3a1 1 0 011 1v5a1 1 0 01-.293.707l-3 3a1 1 0 01-1.414-1.414L11 11.586V7a1 1 0 011-1z"/></svg>
        <span class="text-[10px] font-medium"><?= $plusMode ? 'پادکست پلاس' : 'پادکست' ?></span>
    </a>
</nav>

<audio id="player" preload="none"></audio>

<script>
const EPISODES = <?= $episodesJson ?: '[]' ?>;
const audio = document.getElementById('player');
let currentEp = null;
let currentIndex = -1;

function fmtTime(s) {
    if (!isFinite(s) || s < 0) s = 0;
    const m = Math.floor(s / 60), sec = Math.floor(s % 60);
    return m + ':' + String(sec).padStart(2, '0');
}

function coverUrl(id, has) { return has ? ('../podcast/media.php?type=cover&id=' + id) : null; }
function audioUrl(id) { return '../podcast/media.php?type=audio&id=' + id; }

function findIndex(id) { return EPISODES.findIndex(e => e.id === id); }

function renderNowPlaying(ep) {
    document.getElementById('miniPlayer').classList.remove('hidden');
    document.getElementById('miniTitle').textContent = ep.title;
    document.getElementById('miniSub').textContent = ep.category_name || 'عمومی';
    document.getElementById('fullTitle').textContent = ep.title;
    document.getElementById('fullDesc').textContent = ep.description || '';
    document.getElementById('fullCategory').textContent = ep.category_name || 'پادکست';
    const hasLyrics = !!(ep.lyrics && ep.lyrics.trim());
    document.getElementById('lyricsBtn').classList.toggle('hidden', !hasLyrics);
    document.getElementById('lyricsBtnTop').classList.toggle('hidden', !hasLyrics);
    document.getElementById('lyricsBtnTop').classList.toggle('flex', hasLyrics);
    document.getElementById('lyricsBtnSpacer').classList.toggle('hidden', hasLyrics);
    document.getElementById('lyricsText').textContent = ep.lyrics || '';
    document.getElementById('lyricsTitle').textContent = ep.title;

    const cu = coverUrl(ep.id, ep.has_cover);
    const miniCover = document.getElementById('miniCover');
    const fullCoverWrap = document.getElementById('fullCoverWrap');
    if (cu) {
        miniCover.style.backgroundImage = `url('${cu}')`;
        miniCover.style.backgroundSize = 'cover';
        fullCoverWrap.style.backgroundImage = `url('${cu}')`;
        fullCoverWrap.style.backgroundSize = 'cover';
        fullCoverWrap.querySelector('svg')?.classList.add('hidden');
    } else {
        miniCover.style.backgroundImage = '';
        fullCoverWrap.style.backgroundImage = '';
    }

    document.querySelectorAll('.ep-row').forEach(r => {
        r.querySelector('.ep-playing-badge').classList.toggle('hidden', Number(r.dataset.id) !== ep.id);
    });
}

let playCountSent = false;
function playEpisode(id) {
    const idx = findIndex(id);
    if (idx === -1) return;
    const ep = EPISODES[idx];
    if (currentEp && currentEp.id === id) { togglePlay(); return; }
    currentEp = ep; currentIndex = idx; playCountSent = false;
    audio.src = audioUrl(id);
    audio.playbackRate = currentRate;
    renderNowPlaying(ep);
    audio.play().catch(() => {});
    setPlayIcon(true);
}

function togglePlay() {
    if (!currentEp) return;
    if (audio.paused) { audio.play().catch(() => {}); setPlayIcon(true); }
    else { audio.pause(); setPlayIcon(false); }
}

function setPlayIcon(playing) {
    const pauseSvg = '<path d="M6 4h4v16H6zM14 4h4v16h-4z"/>';
    const playSvg = '<path d="M8 5v14l11-7z"/>';
    document.getElementById('miniPlayIcon').innerHTML = playing ? pauseSvg : playSvg;
    document.getElementById('fullPlayIcon').innerHTML = playing ? pauseSvg : playSvg;
}

function seekBy(sec) {
    if (!currentEp || !isFinite(audio.duration)) return;
    audio.currentTime = Math.min(Math.max(0, audio.currentTime + sec), audio.duration);
}

let currentRate = 1;
function setRate(r) {
    currentRate = r;
    audio.playbackRate = r;
    document.querySelectorAll('.rate-btn').forEach(b => {
        const active = Number(b.dataset.rate) === r;
        b.classList.toggle('bg-white', active); b.classList.toggle('text-zinc-900', active);
        b.classList.toggle('bg-zinc-800', !active); b.classList.toggle('text-zinc-300', !active);
    });
}

audio.addEventListener('timeupdate', () => {
    if (!isFinite(audio.duration) || audio.duration <= 0) return;
    const pct = (audio.currentTime / audio.duration) * 100;
    document.getElementById('miniProgress').style.width = pct + '%';
    document.getElementById('fullProgress').style.width = pct + '%';
    document.getElementById('fullCurTime').textContent = fmtTime(audio.currentTime);
    document.getElementById('fullDurTime').textContent = fmtTime(audio.duration);
    // بعد از پخش ۱۰ ثانیه، یک‌بار به‌عنوان «پخش» ثبت شود
    if (!playCountSent && audio.currentTime > 10 && currentEp) {
        playCountSent = true;
        fetch('podcast_play.php<?= $plusMode ? '?plus=1' : '' ?>', { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: 'id=' + currentEp.id });
    }
});
audio.addEventListener('play', () => setPlayIcon(true));
audio.addEventListener('pause', () => setPlayIcon(false));
audio.addEventListener('ended', () => {
    setPlayIcon(false);
    if (currentIndex > 0) playEpisode(EPISODES[currentIndex - 1].id); // لیست از جدید به قدیم است؛ بعدی = قدیمی‌تر نه، بلکه آیتم بالاتر
});

function seekFromClick(el, ev) {
    if (!currentEp || !isFinite(audio.duration)) return;
    const rect = el.getBoundingClientRect();
    const ratio = Math.min(Math.max((ev.clientX - rect.left) / rect.width, 0), 1);
    audio.currentTime = ratio * audio.duration;
}
document.getElementById('miniSeek').addEventListener('click', e => seekFromClick(e.currentTarget, e));
document.getElementById('fullSeek').addEventListener('click', e => seekFromClick(e.currentTarget, e));

function openFullPlayer() { if (currentEp) document.getElementById('fullPlayer').classList.remove('hidden'); }
function closeFullPlayer() { document.getElementById('fullPlayer').classList.add('hidden'); }

const GROUPS = <?= $groupsJson ?: '{}' ?>;   // نام گروه => [{id, name}, ...]

function styleChips(chips, activeBtn) {
    chips.forEach(c => {
        const active = c === activeBtn;
        c.classList.toggle('bg-white', active); c.classList.toggle('text-zinc-900', active);
        c.classList.toggle('bg-zinc-800', !active); c.classList.toggle('text-zinc-300', !active);
    });
}

function showEpisodes(idList) {          // idList === null یعنی همه
    let any = false;
    document.querySelectorAll('.ep-row').forEach(r => {
        const show = idList === null || idList.some(id => String(id) === r.dataset.cat);
        r.classList.toggle('hidden', !show);
        if (show) any = true;
    });
    document.getElementById('emptyFilter').classList.toggle('hidden', any);
}

function closeSubChips() {
    const wrap = document.getElementById('subChipsWrap');
    if (wrap) { wrap.classList.add('hidden'); document.getElementById('subChips').innerHTML = ''; }
    document.querySelectorAll('.group-arrow').forEach(a => a.style.transform = '');
}

// کلیک روی گروه (مثلاً Family): زیرمجموعه‌ها باز می‌شوند و اپیزودهای کل گروه نمایش داده می‌شود
function filterGroup(name, btn) {
    const members = GROUPS[name] || [];
    styleChips([...document.querySelectorAll('.cat-chip')], btn);
    document.querySelectorAll('.group-arrow').forEach(a => a.style.transform = '');
    btn.querySelector('.group-arrow').style.transform = 'rotate(180deg)';
    const box = document.getElementById('subChips');
    box.innerHTML = '';
    members.forEach(m => {
        const b = document.createElement('button');
        b.type = 'button';
        b.className = 'sub-chip flex-shrink-0 px-4 py-2 rounded-full text-xs font-medium bg-zinc-800 text-zinc-300';
        b.textContent = m.name;
        b.dir = 'auto';
        b.onclick = () => { styleChips([...box.querySelectorAll('.sub-chip')], b); showEpisodes([m.id]); };
        box.appendChild(b);
    });
    document.getElementById('subChipsWrap').classList.remove('hidden');
    showEpisodes(members.map(m => m.id));
}

function filterCat(catId, btn) {
    styleChips([...document.querySelectorAll('.cat-chip')], btn);
    closeSubChips();
    showEpisodes(catId === null ? null : [catId]);
}

function openLyrics() { document.getElementById('lyricsPanel').classList.remove('hidden'); }
function showLyricsFor(id) {      // از لیست اپیزودها، بدون نیاز به پخش
    const ep = EPISODES[findIndex(id)];
    if (!ep || !ep.lyrics) return;
    document.getElementById('lyricsTitle').textContent = ep.title;
    document.getElementById('lyricsText').textContent = ep.lyrics;
    openLyrics();
}
function closeLyrics() { document.getElementById('lyricsPanel').classList.add('hidden'); }
</script>
<?= theme_toggle_script() ?>
<?php if (!$plusMode): ?><?= usage_heartbeat_js('podcast', (int)$podcastChildId, "typeof audio !== 'undefined' && !audio.paused") ?><?php endif; ?>
</body>
</html>
