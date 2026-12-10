<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/podcast_functions.php';
require_once __DIR__ . '/../includes/usage.php';
require_once __DIR__ . '/../includes/student_avatar.php';
require_role($PODCAST_ROLES ?? ['parent']);   // پنل معلم همین صفحه را با نقش teacher باز می‌کند
$plusMode = !empty($PODCAST_PLUS);
$plusLevels = ['children' => 'کودکان', 'beginner' => 'مقدماتی', 'intermediate' => 'متوسط', 'advanced' => 'پیشرفته'];
// کدام فرزند گوش می‌دهد؟ (فعالیت پادکست به نام همان فرزند ثبت می‌شود، نه همه‌ی فرزندان والد)
$podcastChildren = []; $podcastChildId = 0;
if (is_shared_student_user()) {
    $podcastChildId = 0;
} elseif ((current_user()['role'] ?? '') === 'parent') {
    $st = $pdo->prepare("SELECT s.id, s.full_name, s.avatar FROM student_parent sp JOIN students s ON s.id = sp.student_id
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
$chaptersReady = podcast_chapters_ready($pdo);
$ready    = podcast_ready($pdo) && (!$plusMode || $plusSchemaReady);

$categories = [];
$episodes   = [];
$bookChapterCounts = [];
if ($ready) {
    if ($plusMode) {
        $episodes = $pdo->query("SELECT e.id, e.title, e.description, e.lyrics, e.category_id, NULL AS chapter_number, e.plus_level, e.duration_seconds, e.cover_path, e.play_count,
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
        foreach ($categories as $category) {
            $bookChapterCounts[(int)$category['id']] = $chaptersReady ? (int)$category['chapter_count'] : 0;
        }
        $typeFilter = $plusSchemaReady ? ' AND e.is_plus=0' : '';
        $chapterColumn = $chaptersReady ? 'e.chapter_number' : 'NULL AS chapter_number';
        $episodeOrder = $chaptersReady
            ? 'CASE WHEN e.chapter_number IS NULL THEN 1 ELSE 0 END, e.chapter_number ASC, e.created_at DESC, e.id DESC'
            : 'e.created_at DESC, e.id DESC';
        $episodes = $pdo->query("SELECT e.id, e.title, e.description, e.lyrics, e.category_id, $chapterColumn, e.duration_seconds, e.cover_path, e.play_count, c.name AS category_name
                                 FROM podcast_episodes e LEFT JOIN podcast_categories c ON c.id = e.category_id
                                 WHERE e.is_published = 1$typeFilter$schoolEpisodeFilter ORDER BY $episodeOrder")->fetchAll();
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
    <title><?= $plusMode ? 'پادکست پلاس' : 'پادکست' ?> | <?= e($appName) ?></title>
    <link rel="manifest" href="<?= BASE_URL ?>/manifest.php">
    <link href="../assets/css/style.css" rel="stylesheet">
    <script src="../assets/js/tailwind.js"></script>
    <script>tailwind.config = { darkMode: 'class' };</script>
    <style>
        .pc-scrollbar-none::-webkit-scrollbar { display: none; }
        .pc-scrollbar-none { -ms-overflow-style: none; scrollbar-width: none; }
        @keyframes pc-spin { from { transform: rotate(0deg); } to { transform: rotate(360deg); } }
        .pc-spinning { animation: pc-spin 8s linear infinite; }
        @keyframes pc-orbit { from { transform: rotate(0deg); } to { transform: rotate(360deg); } }
        @keyframes pc-glow { 0%, 100% { opacity: .42; transform: scale(.92); } 50% { opacity: .8; transform: scale(1.08); } }
        @keyframes pc-wave { 0%, 100% { transform: scaleY(.35); } 50% { transform: scaleY(1); } }
        @keyframes pc-enter { from { opacity: 0; transform: translateY(16px); } to { opacity: 1; transform: translateY(0); } }
        @keyframes pc-slide-up { from { opacity: 0; transform: translateY(28px); } to { opacity: 1; transform: translateY(0); } }
        @keyframes pc-modal-in { from { opacity: 0; } to { opacity: 1; } }
        @keyframes pc-disc-in { from { opacity: 0; transform: scale(.82) rotate(-12deg); } to { opacity: 1; transform: scale(1) rotate(0); } }
        @keyframes pc-lyric-in { from { opacity: 0; transform: translateY(8px); } to { opacity: 1; transform: translateY(0); } }
        @keyframes pc-bar-pulse { 0%, 100% { transform: scaleY(.35); opacity: .58; } 50% { transform: scaleY(1); opacity: 1; } }
        @keyframes pc-cover-breathe { 0%, 100% { box-shadow: 0 0 0 0 rgba(232,121,249,.12); } 50% { box-shadow: 0 0 0 8px rgba(232,121,249,.03); } }
        .podcast-shell { overflow: hidden; background: radial-gradient(ellipse at 50% -12%, rgba(147, 51, 234, .2), transparent 38%), #09090b; }
        .podcast-hero { position: relative; isolation: isolate; overflow: hidden; margin: 8px 18px 22px; padding: 22px 20px 19px; min-height: 256px; border: 1px solid rgba(232, 121, 249, .22); border-radius: 28px; background: linear-gradient(135deg, rgba(76, 29, 149, .7), rgba(24, 24, 45, .96) 58%, rgba(49, 18, 68, .9)); box-shadow: 0 20px 50px rgba(0, 0, 0, .28), inset 0 1px rgba(255, 255, 255, .08); animation: pc-enter .65s cubic-bezier(.2,.8,.2,1) both; }
        .podcast-hero::before, .podcast-hero::after { content: ""; position: absolute; z-index: -1; border-radius: 999px; pointer-events: none; }
        .podcast-hero::before { width: 220px; height: 220px; top: -105px; left: -66px; background: #d946ef; filter: blur(72px); opacity: .32; animation: pc-glow 7s ease-in-out infinite; }
        .podcast-hero::after { width: 160px; height: 160px; right: 14%; bottom: -120px; background: #6366f1; filter: blur(65px); opacity: .4; }
        .pc-hero-art { position: absolute; left: 19px; top: 45px; width: 116px; height: 116px; display: grid; place-items: center; opacity: .92; pointer-events: none; }
        .pc-hero-disc { position: absolute; inset: 12px; border: 1px solid rgba(255,255,255,.24); border-radius: 50%; background: repeating-radial-gradient(circle, rgba(255,255,255,.08) 0 1px, transparent 2px 8px), linear-gradient(145deg, rgba(232,121,249,.42), rgba(99,102,241,.13)); box-shadow: 0 0 35px rgba(217,70,239,.18); animation: pc-spin 24s linear infinite; }
        .pc-hero-disc::before, .pc-hero-disc::after { content: ""; position: absolute; border: 1px solid rgba(255,255,255,.25); border-radius: 50%; }
        .pc-hero-disc::before { inset: 20px; }
        .pc-hero-disc::after { inset: 39px; background: rgba(15, 10, 30, .65); }
        .pc-hero-orbit { position: absolute; inset: 0; border: 1px dashed rgba(255,255,255,.25); border-radius: 50%; animation: pc-orbit 16s linear infinite; }
        .pc-hero-orbit::after { content: ""; position: absolute; top: 10px; left: 18px; width: 8px; height: 8px; border-radius: 50%; background: #f0abfc; box-shadow: 0 0 14px #e879f9; }
        .pc-hero-mic { position: relative; z-index: 1; width: 25px; height: 25px; color: white; filter: drop-shadow(0 2px 8px rgba(0,0,0,.5)); }
        .pc-hero-kicker { display: inline-flex; align-items: center; gap: 7px; color: #f5d0fe; font-size: 10px; font-weight: 600; letter-spacing: .02em; }
        .pc-live-dot { width: 7px; height: 7px; border-radius: 50%; background: #4ade80; box-shadow: 0 0 0 4px rgba(74,222,128,.13), 0 0 13px rgba(74,222,128,.8); animation: pc-glow 2.4s ease-in-out infinite; }
        .pc-hero-title { position: relative; z-index: 1; max-width: 74%; margin: 15px 0 6px; color: #fff; font-size: 23px; line-height: 1.5; font-weight: 900; }
        .pc-hero-title span { color: #f0abfc; text-shadow: 0 0 24px rgba(232,121,249,.35); }
        .pc-hero-copy { position: relative; z-index: 1; max-width: 74%; margin: 0; color: rgba(244,244,245,.72); font-size: 11px; line-height: 1.9; }
        .pc-hero-wave { position: absolute; left: 27px; top: 202px; height: 24px; display: flex; align-items: center; gap: 3px; direction: ltr; opacity: .72; }
        .pc-hero-wave i { display: block; width: 3px; height: 14px; border-radius: 99px; background: linear-gradient(#f0abfc, #818cf8); transform: scaleY(.4); animation: pc-wave .8s ease-in-out infinite; animation-delay: calc(var(--bar) * -0.07s); }
        .pc-hero-bottom { position: relative; z-index: 2; display: flex; align-items: center; justify-content: space-between; gap: 10px; margin-top: 21px; }
        .pc-hero-play { display: inline-flex; align-items: center; gap: 9px; min-height: 42px; padding: 0 17px; border: 0; border-radius: 999px; color: #311044; background: linear-gradient(110deg, #f5d0fe, #c4b5fd); box-shadow: 0 7px 22px rgba(192,132,252,.25); font-size: 11px; font-weight: 800; transition: transform .25s, box-shadow .25s, filter .25s; }
        .pc-hero-play:hover { transform: translateY(-2px); box-shadow: 0 11px 28px rgba(192,132,252,.38); filter: brightness(1.06); }
        .pc-hero-play svg { width: 14px; height: 14px; }
        .pc-hero-count { display: flex; align-items: center; gap: 8px; color: rgba(255,255,255,.76); font-size: 10px; }
        .pc-hero-count strong { display: block; color: white; font-size: 18px; line-height: 1; }
        .pc-library-heading { display: flex; align-items: end; justify-content: space-between; margin: 0 21px 12px; }
        .pc-library-heading h2 { margin: 0; color: white; font-size: 15px; font-weight: 800; }
        .pc-library-heading p { margin: 3px 0 0; color: #a1a1aa; font-size: 10px; }
        .cat-chip { border: 1px solid rgba(255,255,255,.07); transition: color .25s, background .25s, transform .25s, box-shadow .25s; }
        .cat-chip:hover { transform: translateY(-2px); }
        .cat-chip.bg-white { box-shadow: 0 5px 18px rgba(232,121,249,.15); }
        .ep-row { position: relative; overflow: hidden; min-height: 82px; border-color: rgba(255,255,255,.075); background: linear-gradient(110deg, rgba(39,39,42,.96), rgba(24,24,27,.96)); box-shadow: 0 7px 18px rgba(0,0,0,.12); animation: pc-enter .5s both; transition: transform .24s ease, box-shadow .24s ease, border-color .24s ease, background .24s ease; }
        .ep-row:nth-child(2) { animation-delay: .04s; } .ep-row:nth-child(3) { animation-delay: .08s; } .ep-row:nth-child(4) { animation-delay: .12s; } .ep-row:nth-child(5) { animation-delay: .16s; } .ep-row:nth-child(6) { animation-delay: .2s; }
        .ep-row:hover { transform: translateY(-2px); border-color: rgba(232,121,249,.32); box-shadow: 0 12px 25px rgba(0,0,0,.22); }
        .ep-row > div:first-child { border: 1px solid rgba(255,255,255,.13); box-shadow: 0 4px 14px rgba(0,0,0,.24); }
        .ep-row > div:first-child img { transition: transform .45s; }
        .ep-row:hover > div:first-child img { transform: scale(1.08); }
        .ep-row .ep-playing-badge { background: rgba(76,29,149,.67); backdrop-filter: blur(3px); }
        .ep-row.is-current { border-color: rgba(232,121,249,.5); background: linear-gradient(110deg, rgba(88,28,135,.38), rgba(39,39,42,.96)); }
        #miniPlayer > div { border-color: rgba(232,121,249,.25); box-shadow: 0 -12px 35px rgba(0,0,0,.3); }
        #miniProgress, #fullProgress { background: linear-gradient(90deg, #c084fc, #f0abfc); transition: width .15s linear; }
        #miniPlayBtn, #fullPlayer button.w-16 { box-shadow: 0 0 0 6px rgba(232,121,249,.1), 0 6px 20px rgba(232,121,249,.18); transition: transform .2s, box-shadow .2s; }
        #miniPlayBtn:hover, #fullPlayer button.w-16:hover { transform: scale(1.07); box-shadow: 0 0 0 9px rgba(232,121,249,.12), 0 8px 25px rgba(232,121,249,.3); }
        #fullPlayer { background-image: radial-gradient(ellipse at 50% 24%, rgba(168,85,247,.28), transparent 42%), linear-gradient(180deg, #3b0764, #09090b 64%); }
        #fullCoverWrap { box-shadow: 0 0 0 10px rgba(232,121,249,.07), 0 0 0 20px rgba(232,121,249,.035), 0 24px 70px rgba(168,85,247,.25); }
        .podcast-is-playing .pc-hero-play { box-shadow: 0 0 0 5px rgba(232,121,249,.12), 0 0 28px rgba(232,121,249,.35); }
        .podcast-is-playing .pc-hero-wave i { animation-duration: .42s; }
        .pc-child-switcher { margin: 4px 18px 17px; padding: 13px 14px 11px; border: 1px solid rgba(255,255,255,.07); border-radius: 20px; background: linear-gradient(120deg, rgba(39,39,42,.72), rgba(24,24,27,.56)); animation: pc-enter .45s both; }
        .pc-child-switcher > p { display: flex; align-items: center; gap: 7px; color: #d4d4d8; }
        .pc-child-chip { position: relative; overflow: hidden; border: 1px solid rgba(255,255,255,.08); transition: transform .22s, background .22s, box-shadow .22s; }
        .pc-child-chip:hover { transform: translateY(-2px); }
        .pc-child-chip.is-selected { border-color: rgba(232,121,249,.5); background: linear-gradient(115deg, #c026d3, #7c3aed); box-shadow: 0 5px 16px rgba(192,38,211,.25); }
        .pc-empty-state { position: relative; overflow: hidden; margin-top: 24px; border-color: rgba(232,121,249,.2); background: radial-gradient(circle at 50% 0, rgba(168,85,247,.16), transparent 58%), linear-gradient(145deg, #18131f, #18181b); animation: pc-enter .55s both; }
        .pc-empty-state svg { filter: drop-shadow(0 0 14px rgba(232,121,249,.4)); animation: pc-float 4s ease-in-out infinite; }
        @keyframes pc-float { 0%, 100% { transform: translateY(0); } 50% { transform: translateY(-7px); } }
        .pc-category-strip { margin-bottom: 13px; }
        .cat-chip { position: relative; overflow: hidden; }
        .cat-chip.bg-white, .sub-chip.bg-white { border-color: transparent !important; color: #fff !important; background: linear-gradient(115deg, #d946ef, #8b5cf6) !important; box-shadow: 0 5px 18px rgba(192,132,252,.25); }
        .cat-chip:not(.bg-white), .sub-chip:not(.bg-white) { background: linear-gradient(140deg, rgba(39,39,42,.95), rgba(24,24,27,.92)); }
        #subChipsWrap:not(.hidden) > div { animation: pc-enter .32s cubic-bezier(.2,.8,.2,1) both; }
        .pc-episode-list { padding-top: 8px; }
        .ep-row:focus-visible, .cat-chip:focus-visible, .pc-child-chip:focus-visible, .pc-hero-play:focus-visible { outline: 2px solid #e879f9; outline-offset: 3px; }
        .ep-row .ep-playing-badge svg { filter: drop-shadow(0 0 7px rgba(255,255,255,.65)); }
        .ep-row.is-current .ep-playing-badge { animation: pc-glow 2.2s ease-in-out infinite; }
        .pc-mini-player { bottom: 84px; padding: 0 9px; }
        #miniPlayer:not(.hidden) { animation: pc-slide-up .38s cubic-bezier(.2,.8,.2,1) both; }
        #miniPlayer > div { overflow: hidden; border: 1px solid rgba(232,121,249,.25); border-radius: 19px; background: linear-gradient(115deg, rgba(39,18,55,.98), rgba(24,24,27,.98) 60%, rgba(39,18,55,.98)); box-shadow: 0 8px 30px rgba(0,0,0,.4), 0 0 24px rgba(168,85,247,.12); }
        #miniSeek { height: 4px; background: rgba(255,255,255,.12); }
        #miniCover { position: relative; border: 1px solid rgba(255,255,255,.16); border-radius: 13px; box-shadow: 0 4px 16px rgba(0,0,0,.28); }
        #miniCover svg { width: 18px; height: 18px; color: rgba(255,255,255,.9); }
        body.pc-audio-playing #miniCover { animation: pc-cover-breathe 2.5s ease-in-out infinite; }
        #miniPlayBtn { color: #fff; background: linear-gradient(135deg, #e879f9, #8b5cf6); }
        #miniPlayIcon { color: #fff; }
        body.pc-has-player .podcast-shell { padding-bottom: 12rem; }
        .pc-bottom-nav { border-top-color: rgba(232,121,249,.17); background: linear-gradient(100deg, rgba(24,24,27,.97), rgba(39,20,53,.97), rgba(24,24,27,.97)); box-shadow: 0 -8px 25px rgba(0,0,0,.22); backdrop-filter: blur(18px); }
        .pc-bottom-nav a { position: relative; min-width: 76px; padding: 5px 10px; border-radius: 16px; transition: transform .2s, color .2s, background .2s; }
        .pc-bottom-nav a:hover { transform: translateY(-3px); background: rgba(255,255,255,.045); }
        .pc-bottom-nav a.text-fuchsia-400 { color: #f0abfc; background: rgba(217,70,239,.09); }
        .pc-bottom-nav a.text-fuchsia-400::before { content: ""; position: absolute; top: -9px; left: 50%; width: 22px; height: 2px; border-radius: 99px; background: #e879f9; box-shadow: 0 0 12px #e879f9; transform: translateX(-50%); }
        #fullPlayer:not(.hidden) { animation: pc-modal-in .3s ease both; }
        .pc-full-inner { position: relative; isolation: isolate; padding-top: 3rem; padding-bottom: 2rem; }
        .pc-player-topbar { position: relative; z-index: 1; margin-bottom: 2rem; padding-bottom: 13px; border-bottom: 1px solid rgba(255,255,255,.08); }
        .pc-player-topbar > button, .pc-control-button { transition: color .2s, transform .2s, background .2s; }
        .pc-player-topbar > button:hover, .pc-control-button:hover { color: #f0abfc; transform: scale(1.08); }
        .pc-player-topbar #fullCategory { padding: 6px 12px; border: 1px solid rgba(255,255,255,.1); border-radius: 999px; background: rgba(255,255,255,.055); color: #f5d0fe; }
        .pc-cover-stage { position: relative; min-height: 17rem; }
        .pc-cover-stage::before, .pc-cover-stage::after { content: ""; position: absolute; width: 238px; height: 238px; border: 1px solid rgba(232,121,249,.13); border-radius: 50%; pointer-events: none; }
        .pc-cover-stage::after { width: 278px; height: 278px; border-color: rgba(129,140,248,.09); }
        #fullCoverWrap { position: relative; z-index: 1; width: 14rem; height: 14rem; border: 5px solid rgba(255,255,255,.08); background-position: center; background-size: cover; animation: pc-disc-in .65s cubic-bezier(.2,.8,.2,1) both; }
        #fullCoverWrap.pc-spinning { animation: pc-spin 14s linear infinite; }
        .pc-full-caption { position: relative; margin-bottom: 1.5rem; }
        .pc-player-controls { margin-top: 1rem; }
        .pc-player-rates { margin-top: 2rem; }
        .pc-player-lyrics { margin-top: 1rem; }
        .pc-player-equalizer { display: flex; align-items: center; justify-content: center; gap: 3px; height: 18px; margin-top: 10px; opacity: .74; }
        .pc-player-equalizer i { width: 3px; height: 13px; border-radius: 99px; background: linear-gradient(#f0abfc, #818cf8); transform: scaleY(.4); animation: pc-bar-pulse .85s ease-in-out infinite; animation-delay: calc(var(--bar) * -.08s); }
        body:not(.pc-audio-playing) .pc-player-equalizer i { animation-play-state: paused; transform: scaleY(.3); }
        .pc-full-seek { height: 6px; background: rgba(255,255,255,.13); box-shadow: inset 0 1px 3px rgba(0,0,0,.4); }
        .pc-control-button { padding: 8px; border-radius: 16px; }
        #fullPlayer button.w-16 { background: linear-gradient(135deg, #fff, #f0abfc); }
        .rate-btn { border: 1px solid rgba(255,255,255,.07); transition: transform .2s, box-shadow .2s, background .2s; }
        .rate-btn:hover { transform: translateY(-2px); }
        .rate-btn.bg-white { border-color: rgba(232,121,249,.45); color: white !important; background: linear-gradient(115deg, #c026d3, #7c3aed) !important; box-shadow: 0 4px 14px rgba(168,85,247,.2); }
        #lyricsBtn, #lyricsBtnTop { transition: transform .2s, box-shadow .2s, background .2s; }
        #lyricsBtn:hover, #lyricsBtnTop:hover { transform: translateY(-2px); box-shadow: 0 7px 20px rgba(217,70,239,.2); }
        #lyricsPanel:not(.hidden) { animation: pc-modal-in .25s ease both; background: radial-gradient(ellipse at 50% -10%, rgba(126,34,206,.24), transparent 45%), rgba(9,9,11,.98); }
        .pc-lyrics-inner { background: radial-gradient(ellipse at top, rgba(168,85,247,.07), transparent 60%); }
        .pc-lyrics-header { border-bottom-color: rgba(232,121,249,.18); }
        #lyricsTitle { padding-right: 12px; border-right: 3px solid #e879f9; }
        #lyricsPanel button { transition: transform .2s, color .2s, border-color .2s; }
        #lyricsPanel button:hover { transform: translateY(-2px); color: #f0abfc; border-color: rgba(232,121,249,.6); }
        #lyricsText { padding: 22px 18px; border: 1px solid rgba(255,255,255,.07); border-radius: 22px; background: linear-gradient(145deg, rgba(39,39,42,.64), rgba(24,24,27,.76)); box-shadow: 0 12px 35px rgba(0,0,0,.18); animation: pc-lyric-in .45s .08s both; }
        .podcast-plus .podcast-shell { background: radial-gradient(ellipse at 50% -12%, rgba(245,158,11,.16), transparent 38%), radial-gradient(ellipse at 100% 38%, rgba(99,102,241,.1), transparent 42%), #09090b; }
        .podcast-plus header { background-image: linear-gradient(to bottom, rgba(120,53,15,.48), #09090b) !important; }
        .podcast-plus header h1 svg { color: #fbbf24; }
        .podcast-plus .podcast-hero { border-color: rgba(251,191,36,.28); background: linear-gradient(135deg, rgba(120,53,15,.78), rgba(35,31,42,.96) 58%, rgba(67,36,21,.9)); box-shadow: 0 20px 50px rgba(0,0,0,.28), inset 0 1px rgba(255,255,255,.1); }
        .podcast-plus .podcast-hero::before { background: #f59e0b; }
        .podcast-plus .podcast-hero::after { background: #818cf8; }
        .podcast-plus .pc-hero-disc { background: repeating-radial-gradient(circle, rgba(255,255,255,.08) 0 1px, transparent 2px 8px), linear-gradient(145deg, rgba(251,191,36,.46), rgba(99,102,241,.18)); box-shadow: 0 0 35px rgba(245,158,11,.2); }
        .podcast-plus .pc-hero-orbit::after { background: #fde68a; box-shadow: 0 0 14px #fbbf24; }
        .podcast-plus .pc-hero-kicker { color: #fef3c7; }
        .podcast-plus .pc-hero-title span { color: #fde68a; text-shadow: 0 0 24px rgba(251,191,36,.38); }
        .podcast-plus .pc-hero-wave i { background: linear-gradient(#fde68a, #f59e0b); }
        .podcast-plus .pc-hero-play { color: #422006; background: linear-gradient(110deg, #fef3c7, #fbbf24); box-shadow: 0 7px 22px rgba(245,158,11,.24); }
        .podcast-plus .pc-hero-play:hover { box-shadow: 0 11px 28px rgba(245,158,11,.38); }
        .podcast-plus .pc-library-heading > span { color: #fde68a; background: rgba(245,158,11,.12); border-color: rgba(251,191,36,.2); }
        .podcast-plus .cat-chip.bg-white, .podcast-plus .sub-chip.bg-white { background: linear-gradient(115deg, #f59e0b, #d97706) !important; box-shadow: 0 5px 18px rgba(245,158,11,.24); }
        .podcast-plus .cat-chip.bg-white { color: #422006 !important; }
        .podcast-plus .ep-row:hover { border-color: rgba(251,191,36,.34); }
        .podcast-plus .ep-row.is-current { border-color: rgba(251,191,36,.52); background: linear-gradient(110deg, rgba(120,53,15,.34), rgba(39,39,42,.96)); }
        .podcast-plus .ep-row .ep-playing-badge { background: rgba(120,53,15,.72); }
        .podcast-plus .ep-row [role="button"], .podcast-plus #lyricsBtn, .podcast-plus #lyricsBtnTop { color: #fde68a; border-color: rgba(251,191,36,.36); background: rgba(245,158,11,.14); }
        .podcast-plus .pc-mini-player > div { border-color: rgba(251,191,36,.28); background: linear-gradient(115deg, rgba(55,35,16,.98), rgba(24,24,27,.98) 60%, rgba(55,35,16,.98)); }
        .podcast-plus #miniProgress, .podcast-plus #fullProgress { background: linear-gradient(90deg, #f59e0b, #fde68a); }
        .podcast-plus #miniPlayBtn { background: linear-gradient(135deg, #fbbf24, #d97706); }
        .podcast-plus #miniPlayBtn, .podcast-plus #fullPlayer button.w-16 { box-shadow: 0 0 0 6px rgba(245,158,11,.1), 0 6px 20px rgba(245,158,11,.18); }
        .podcast-plus #miniPlayBtn:hover, .podcast-plus #fullPlayer button.w-16:hover { box-shadow: 0 0 0 9px rgba(245,158,11,.12), 0 8px 25px rgba(245,158,11,.3); }
        .podcast-plus #fullPlayer { background-image: radial-gradient(ellipse at 50% 24%, rgba(245,158,11,.23), transparent 42%), linear-gradient(180deg, #451a03, #09090b 64%); }
        .podcast-plus #fullCoverWrap { box-shadow: 0 0 0 10px rgba(245,158,11,.08), 0 0 0 20px rgba(245,158,11,.035), 0 24px 70px rgba(245,158,11,.2); }
        .podcast-plus .pc-player-equalizer i { background: linear-gradient(#fde68a, #f59e0b); }
        .podcast-plus .pc-player-topbar #fullCategory { color: #fde68a; }
        .podcast-plus .pc-bottom-nav { border-top-color: rgba(251,191,36,.18); background: linear-gradient(100deg, rgba(24,24,27,.97), rgba(55,35,16,.97), rgba(24,24,27,.97)); }
        .podcast-plus .pc-bottom-nav a.text-fuchsia-400 { color: #fcd34d; background: rgba(245,158,11,.09); }
        .podcast-plus .pc-bottom-nav a.text-fuchsia-400::before { background: #fbbf24; box-shadow: 0 0 12px #fbbf24; }
        .podcast-plus .pc-empty-state { border-color: rgba(251,191,36,.22); background: radial-gradient(circle at 50% 0, rgba(245,158,11,.14), transparent 58%), linear-gradient(145deg, #21190f, #18181b); }
        .podcast-plus .pc-empty-state svg { color: #fbbf24; filter: drop-shadow(0 0 14px rgba(245,158,11,.35)); }
        .podcast-plus #lyricsPanel:not(.hidden) { background: radial-gradient(ellipse at 50% -10%, rgba(245,158,11,.18), transparent 45%), rgba(9,9,11,.98); }
        .podcast-plus .pc-lyrics-header { border-bottom-color: rgba(251,191,36,.18); }
        .podcast-plus #lyricsTitle { border-right-color: #fbbf24; }
        .podcast-plus #lyricsPanel button:hover { color: #fde68a; border-color: rgba(251,191,36,.6); }
        @media (max-height: 520px) {
            .pc-full-inner { padding-top: 1rem; padding-bottom: 1rem; }
            .pc-player-topbar { margin-bottom: .75rem; padding-bottom: 8px; }
            .pc-cover-stage { min-height: 11.5rem; }
            #fullCoverWrap { width: 9rem; height: 9rem; }
            .pc-cover-stage::before { width: 10rem; height: 10rem; }
            .pc-cover-stage::after { width: 11rem; height: 11rem; }
            .pc-full-caption { margin-bottom: .75rem; }
            #fullDesc { max-height: 2rem; }
            .pc-player-equalizer { height: 12px; margin-top: 5px; }
            .pc-player-controls { margin-top: .5rem; }
            .pc-player-rates { margin-top: .75rem; }
            .pc-player-lyrics { margin-top: .5rem; }
            #fullPlayer button.w-16 { width: 3.5rem; height: 3.5rem; }
        }
        @media (max-width: 360px) {
            .podcast-hero { margin-right: 14px; margin-left: 14px; padding-right: 16px; padding-left: 16px; }
            .pc-hero-art { left: 8px; transform: scale(.84); }
            .pc-hero-title, .pc-hero-copy { max-width: 78%; }
            .pc-cover-stage { min-height: 15rem; }
            #fullCoverWrap { width: 12.5rem; height: 12.5rem; }
            .pc-cover-stage::before { width: 208px; height: 208px; }
            .pc-cover-stage::after { width: 244px; height: 244px; }
        }
        @media (max-height: 520px) and (max-width: 360px) {
            .pc-cover-stage { min-height: 11.5rem; }
            #fullCoverWrap { width: 9rem; height: 9rem; }
        }
        @media (prefers-reduced-motion: reduce) {
            .podcast-hero, .podcast-hero::before, .pc-hero-disc, .pc-hero-orbit, .pc-live-dot, .pc-hero-wave i, .ep-row, .pc-spinning, .pc-empty-state svg, #miniPlayer:not(.hidden), #fullPlayer:not(.hidden), #lyricsPanel:not(.hidden), #fullCoverWrap, #lyricsText, .pc-player-equalizer i { animation: none !important; }
            .pc-hero-play, .ep-row, .cat-chip, .pc-child-chip, .pc-bottom-nav a, .rate-btn, .pc-control-button { transition: none !important; }
            *, *::before, *::after { scroll-behavior: auto !important; transition-duration: .01ms !important; }
        }
    </style>
</head>
<body class="bg-zinc-950<?= $plusMode ? ' podcast-plus' : '' ?>">
<div class="podcast-shell max-w-md mx-auto min-h-screen bg-zinc-950 pb-24 relative">

    <!-- Header -->
    <header class="bg-gradient-to-b from-fuchsia-900/40 to-zinc-950 px-5 pt-12 pb-6 flex items-center gap-3 sticky top-0 z-10 backdrop-blur">
        <a href="dashboard.php" class="text-zinc-300">
            <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
        </a>
        <div class="flex-1">
            <h1 class="text-white text-lg font-bold flex items-center gap-2">
                <svg class="w-5 h-5 text-fuchsia-400" fill="currentColor" viewBox="0 0 24 24"><path d="M12 3c-4.97 0-9 4.03-9 9a9 9 0 0018 0c0-4.97-4.03-9-9-9zm0 3a1 1 0 011 1v5a1 1 0 01-.293.707l-3 3a1 1 0 01-1.414-1.414L11 11.586V7a1 1 0 011-1z"/></svg>
                <?= $plusMode ? 'پادکست پلاس' : 'پادکست' ?>
            </h1>
            <p class="text-[11px] text-zinc-400 mt-0.5"><?= $plusMode ? 'شنیدن تکمیلی همراه با متن' : 'فایل‌های صوتی آموزشی آموزشگاه' ?></p>
        </div>
    </header>

<?php if (count($podcastChildren) > 1): ?>
    <div class="pc-child-switcher">
        <p class="text-[11px] text-zinc-400 mb-1.5">کدام فرزند گوش می‌دهد؟ (فعالیت به نام او ثبت می‌شود)</p>
        <div class="flex gap-2 overflow-x-auto pc-scrollbar-none pb-1">
            <?php foreach ($podcastChildren as $pc): ?>
            <a href="?child_id=<?= (int)$pc['id'] ?>" dir="auto" class="pc-child-chip flex-shrink-0 px-4 py-1.5 rounded-full text-xs font-medium <?= (int)$pc['id'] === $podcastChildId ? 'is-selected text-white' : 'bg-zinc-800 text-zinc-300' ?>"><?= student_identity_html($pc['avatar'] ?? null, $pc['full_name'], 'sm') ?></a>
            <?php endforeach; ?>
        </div>
    </div>
<?php endif; ?>

<?php if (!$ready || !$episodes): ?>
    <div class="pc-empty-state mx-5 bg-zinc-900 border border-zinc-800 rounded-2xl p-6 text-center">
        <svg class="w-10 h-10 text-zinc-600 mx-auto mb-3" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M9 19V6l12-3v13M9 19c0 1.1-1.34 2-3 2s-3-.9-3-2 1.34-2 3-2 3 .9 3 2zm12-3c0 1.1-1.34 2-3 2s-3-.9-3-2 1.34-2 3-2 3 .9 3 2z"/></svg>
        <p class="text-sm text-zinc-400"><?= !$ready && $plusMode ? 'برای فعال‌سازی پادکست پلاس، migration شماره ۱۰ را اجرا کنید.' : 'هنوز اپیزودی منتشر نشده است.' ?></p>
    </div>
<?php else: ?>

    <section class="podcast-hero" aria-label="معرفی پادکست آموزشی">
        <div class="pc-hero-art" aria-hidden="true">
            <div class="pc-hero-disc"></div>
            <div class="pc-hero-orbit"></div>
            <svg class="pc-hero-mic" fill="none" stroke="currentColor" viewBox="0 0 24 24"><rect x="9" y="2" width="6" height="12" rx="3" stroke-width="1.7"/><path d="M5 10v2a7 7 0 0014 0v-2M12 19v3m-4 0h8" stroke-width="1.7" stroke-linecap="round"/></svg>
        </div>
        <div class="pc-hero-kicker"><span class="pc-live-dot"></span><?= $plusMode ? 'باشگاه شنیداری زبان · نسخه‌ی پلاس' : 'استودیو شنیداری زبان امروز' ?></div>
        <h2 class="pc-hero-title"><?= $plusMode ? 'یک قدم جلوتر، با <span>پلاس</span>' : 'یادگیری، با یک <span>پلی</span> تازه' ?></h2>
        <p class="pc-hero-copy"><?= $plusMode ? 'از سطح کودکان تا پیشرفته، گوش کن و مهارت شنیداری‌ات را تقویت کن.' : 'گوش کن، تکرار کن و هر روز یک قدم به انگلیسی روان‌تر نزدیک شو.' ?></p>
        <div class="pc-hero-wave" aria-hidden="true">
            <?php for ($bar = 0; $bar < 19; $bar++): ?><i style="--bar:<?= $bar ?>"></i><?php endfor; ?>
        </div>
        <div class="pc-hero-bottom">
            <button type="button" class="pc-hero-play" id="heroPlayButton" onclick="heroAction()">
                <svg id="heroPlayIcon" fill="currentColor" viewBox="0 0 24 24"><path d="M8 5v14l11-7z"/></svg>
                <span id="heroPlayLabel">شروع شنیدن</span>
            </button>
            <div class="pc-hero-count"><strong><?= count($episodes) ?></strong><span>اپیزود<br>برای کشف</span></div>
        </div>
    </section>

    <div class="pc-library-heading">
        <div><h2>کتابخانه‌ی شنیداری</h2><p>یک اپیزود انتخاب کن و همراه شو</p></div>
        <span class="text-[10px] text-fuchsia-200 bg-fuchsia-400/10 border border-fuchsia-300/15 rounded-full px-3 py-1.5"><?= count($episodes) ?> فایل</span>
    </div>

    <!-- دسته‌بندی‌ها -->
    <?php if ($categories || $plusMode): ?>
    <div class="pc-category-strip px-5 mb-2">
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

    <?php if (!$plusMode && $chaptersReady && $categories): ?>
    <div class="px-5 mb-3">
        <label for="chapterFilter" class="block text-[11px] text-zinc-400 mb-1.5">فیلتر بر اساس درس</label>
        <select id="chapterFilter" onchange="filterChapter(this.value)" class="w-full rounded-xl border border-zinc-700 bg-zinc-900 px-3 py-2.5 text-xs text-zinc-200">
            <option value="">همه درس‌ها</option>
            <?php $maxChapterCount = max($bookChapterCounts ?: [0]); for ($chapter = 0; $chapter <= $maxChapterCount; $chapter++): ?>
            <option value="<?= $chapter ?>">درس <?= $chapter ?></option>
            <?php endfor; ?>
            <option value="none">بدون درس</option>
        </select>
    </div>
    <?php endif; ?>

    <!-- لیست اپیزودها -->
    <div class="pc-episode-list px-5 space-y-2" id="epList">
        <?php foreach ($episodes as $i => $ep): ?>
        <button type="button" onclick="playEpisode(<?= (int)$ep['id'] ?>)"
            class="ep-row w-full flex items-center gap-3 bg-zinc-900 hover:bg-zinc-800 border border-zinc-800 rounded-2xl p-2.5 text-right transition-colors"
            data-cat="<?= $plusMode ? e((string)$ep['plus_level']) : ($ep['category_id'] ? (int)$ep['category_id'] : '') ?>" data-chapter="<?= $chaptersReady && $ep['chapter_number'] !== null ? (int)$ep['chapter_number'] : '' ?>" data-id="<?= (int)$ep['id'] ?>">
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
                <p class="text-[11px] text-zinc-400 mt-0.5 truncate"><?= e($ep['category_name'] ?? 'عمومی') ?><?= $chaptersReady && $ep['chapter_number'] !== null ? ' · درس ' . (int)$ep['chapter_number'] : '' ?> · <?= e(podcast_fmt_duration((int)$ep['duration_seconds'])) ?></p>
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
<div id="miniPlayer" class="pc-mini-player hidden fixed left-0 right-0 max-w-md mx-auto z-40">
    <div class="bg-zinc-900/95 backdrop-blur border-t border-zinc-800 px-3 pt-1">
        <div class="h-1 bg-zinc-700 rounded-full overflow-hidden cursor-pointer" id="miniSeek">
            <div id="miniProgress" class="h-full bg-fuchsia-500 w-0"></div>
        </div>
        <div class="flex items-center gap-3 py-2 cursor-pointer" onclick="openFullPlayer()">
            <div id="miniCover" class="w-10 h-10 rounded-lg overflow-hidden flex-shrink-0 bg-gradient-to-br from-fuchsia-500 to-purple-600 flex items-center justify-center">
                <svg class="pc-mini-fallback" fill="currentColor" viewBox="0 0 24 24"><path d="M12 3c-4.97 0-9 4.03-9 9a9 9 0 0018 0c0-4.97-4.03-9-9-9zm0 3a1 1 0 011 1v5a1 1 0 01-.293.707l-3 3a1 1 0 01-1.414-1.414L11 11.586V7a1 1 0 011-1z"/></svg>
            </div>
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
<div id="fullPlayer" class="pc-full-player hidden fixed inset-0 z-50 bg-gradient-to-b from-fuchsia-950 via-zinc-950 to-zinc-950">
    <div class="pc-full-inner max-w-md mx-auto h-full overflow-y-auto flex flex-col px-6">
        <div class="pc-player-topbar flex items-center justify-between">
            <button type="button" aria-label="بستن پخش‌کننده" onclick="closeFullPlayer()" class="text-zinc-300"><svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/></svg></button>
            <p id="fullCategory" class="text-[11px] text-zinc-400 tracking-wide">پادکست</p>
            <button type="button" id="lyricsBtnTop" onclick="openLyrics()" class="hidden px-3 py-1.5 rounded-full text-[11px] font-medium bg-fuchsia-500/25 text-fuchsia-200 border border-fuchsia-400/50 items-center gap-1">
                <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h10"/></svg>
                متن
            </button>
            <div id="lyricsBtnSpacer" class="w-6"></div>
        </div>

        <div class="pc-cover-stage flex-1 flex items-center justify-center">
            <div id="fullCoverWrap" class="rounded-full overflow-hidden shadow-2xl bg-gradient-to-br from-fuchsia-500 to-purple-600 flex items-center justify-center">
                <svg class="w-16 h-16 text-white/80" fill="currentColor" viewBox="0 0 24 24"><path d="M12 3c-4.97 0-9 4.03-9 9a9 9 0 0018 0c0-4.97-4.03-9-9-9zm0 3a1 1 0 011 1v5a1 1 0 01-.293.707l-3 3a1 1 0 01-1.414-1.414L11 11.586V7a1 1 0 011-1z"/></svg>
            </div>
        </div>

        <div class="pc-full-caption text-center">
            <h2 id="fullTitle" class="text-white text-xl font-bold mb-1">—</h2>
            <p id="fullDesc" class="text-zinc-400 text-xs leading-6 max-h-16 overflow-y-auto pc-scrollbar-none"></p>
            <div class="pc-player-equalizer" aria-hidden="true"><?php for ($bar = 0; $bar < 17; $bar++): ?><i style="--bar:<?= $bar ?>"></i><?php endfor; ?></div>
        </div>

        <div class="mb-2">
            <div class="pc-full-seek h-1.5 bg-zinc-700 rounded-full overflow-hidden cursor-pointer" id="fullSeek">
                <div id="fullProgress" class="h-full bg-white w-0"></div>
            </div>
            <div class="flex justify-between text-[10px] text-zinc-400 mt-1.5" dir="ltr">
                <span id="fullCurTime">0:00</span>
                <span id="fullDurTime">0:00</span>
            </div>
        </div>

        <div class="pc-player-controls flex items-center justify-center gap-6">
            <button type="button" onclick="seekBy(-15)" class="pc-control-button text-zinc-300 flex flex-col items-center gap-0.5">
                <svg class="w-7 h-7" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 15L4 10l5-5M4 10h11a4 4 0 010 8h-1"/></svg>
                <span class="text-[9px]">۱۵ ثانیه</span>
            </button>
            <button type="button" onclick="togglePlay()" class="w-16 h-16 rounded-full bg-white flex items-center justify-center">
                <svg id="fullPlayIcon" class="w-7 h-7 text-zinc-900" fill="currentColor" viewBox="0 0 24 24"><path d="M8 5v14l11-7z"/></svg>
            </button>
            <button type="button" onclick="seekBy(15)" class="pc-control-button text-zinc-300 flex flex-col items-center gap-0.5">
                <svg class="w-7 h-7" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 15l5-5-5-5M20 10H9a4 4 0 000 8h1"/></svg>
                <span class="text-[9px]">۱۵ ثانیه</span>
            </button>
        </div>

        <div class="pc-player-rates flex items-center justify-center gap-2">
            <button type="button" onclick="setRate(1)" class="rate-btn px-3 py-1.5 rounded-full text-[11px] bg-white text-zinc-900" data-rate="1">۱x</button>
            <button type="button" onclick="setRate(1.25)" class="rate-btn px-3 py-1.5 rounded-full text-[11px] bg-zinc-800 text-zinc-300" data-rate="1.25">۱.۲۵x</button>
            <button type="button" onclick="setRate(1.5)" class="rate-btn px-3 py-1.5 rounded-full text-[11px] bg-zinc-800 text-zinc-300" data-rate="1.5">۱.۵x</button>
            <button type="button" onclick="setRate(2)" class="rate-btn px-3 py-1.5 rounded-full text-[11px] bg-zinc-800 text-zinc-300" data-rate="2">۲x</button>
        </div>
        <div class="pc-player-lyrics flex justify-center">
            <button type="button" id="lyricsBtn" onclick="openLyrics()" class="hidden px-5 py-2 rounded-full text-xs font-medium bg-fuchsia-500/20 text-fuchsia-300 border border-fuchsia-500/40 flex items-center gap-1.5">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h10"/></svg>
                متن پادکست
            </button>
        </div>
    </div>
</div>

<!-- ============== متن پادکست (Lyrics) ============== -->
<div id="lyricsPanel" class="pc-lyrics-panel hidden fixed inset-0 z-[60] bg-zinc-950/98 backdrop-blur">
    <div class="pc-lyrics-inner max-w-md mx-auto h-full flex flex-col">
        <div class="pc-lyrics-header flex items-center justify-between px-6 pt-12 pb-4 border-b border-zinc-800">
            <h3 id="lyricsTitle" class="text-white text-sm font-bold truncate">متن پادکست</h3>
            <button type="button" onclick="closeLyrics()" class="text-zinc-300 text-xs border border-zinc-700 rounded-full px-3 py-1">بستن</button>
        </div>
        <div class="flex-1 overflow-y-auto px-6 py-5">
            <p id="lyricsText" dir="auto" class="text-zinc-100 text-base leading-9" style="white-space: pre-wrap;"></p>
        </div>
    </div>
</div>

<!-- Bottom Nav (مثل بقیه‌ی پنل والدین) -->
<nav class="pc-bottom-nav fixed bottom-0 left-0 right-0 max-w-md mx-auto bg-zinc-900 border-t border-zinc-800 flex items-center justify-around py-3 px-2 z-30" id="bottomNav">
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

function getVisibleEpisodes() {
    const visibleIds = new Set([...document.querySelectorAll('.ep-row:not(.hidden)')].map(row => Number(row.dataset.id)));
    return EPISODES.filter(episode => visibleIds.has(episode.id));
}

function fmtTime(s) {
    if (!isFinite(s) || s < 0) s = 0;
    const m = Math.floor(s / 60), sec = Math.floor(s % 60);
    return m + ':' + String(sec).padStart(2, '0');
}

function coverUrl(id, has) { return has ? ('../podcast/media.php?type=cover&id=' + id) : null; }
function audioUrl(id) { return '../podcast/media.php?type=audio&id=' + id; }

function findIndex(id) { return EPISODES.findIndex(e => e.id === id); }

function renderNowPlaying(ep) {
    document.body.classList.add('pc-has-player');
    document.getElementById('miniPlayer').classList.remove('hidden');
    document.getElementById('miniTitle').textContent = ep.title;
    document.getElementById('miniSub').textContent = ep.category_name || 'عمومی';
    document.getElementById('fullTitle').textContent = ep.title;
    document.getElementById('fullDesc').textContent = ep.description || '';
    document.getElementById('fullCategory').textContent = ep.category_name || 'پادکست';
    document.getElementById('heroPlayLabel').textContent = 'باز کردن پلیر';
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
    } else {
        miniCover.style.backgroundImage = '';
        fullCoverWrap.style.backgroundImage = '';
    }
    miniCover.querySelector('svg').classList.toggle('hidden', !!cu);
    fullCoverWrap.querySelector('svg').classList.toggle('hidden', !!cu);

    document.querySelectorAll('.ep-row').forEach(r => {
        const isCurrent = Number(r.dataset.id) === ep.id;
        r.classList.toggle('is-current', isCurrent);
        r.setAttribute('aria-current', isCurrent ? 'true' : 'false');
        r.querySelector('.ep-playing-badge').classList.toggle('hidden', !isCurrent);
    });
}

let playCountSent = false;
function playEpisode(id) {
    const idx = findIndex(id);
    if (idx === -1) return;
    const ep = EPISODES[idx];
    if (!getVisibleEpisodes().some(visibleEpisode => visibleEpisode.id === ep.id)) return;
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
    document.body.classList.toggle('pc-audio-playing', playing);
    document.querySelector('.podcast-shell').classList.toggle('podcast-is-playing', playing);
    document.getElementById('fullCoverWrap').classList.toggle('pc-spinning', playing);
    document.getElementById('heroPlayIcon').innerHTML = playing
        ? '<path d="M6 4h4v16H6zM14 4h4v16h-4z"/>'
        : '<path d="M8 5v14l11-7z"/>';
    document.getElementById('heroPlayLabel').textContent = playing ? 'در حال شنیدن' : (currentEp ? 'ادامه‌ی شنیدن' : 'شروع شنیدن');
    const pauseSvg = '<path d="M6 4h4v16H6zM14 4h4v16h-4z"/>';
    const playSvg = '<path d="M8 5v14l11-7z"/>';
    document.getElementById('miniPlayIcon').innerHTML = playing ? pauseSvg : playSvg;
    document.getElementById('fullPlayIcon').innerHTML = playing ? pauseSvg : playSvg;
}

function heroAction() {
    if (currentEp) {
        if (audio.paused) togglePlay();
        openFullPlayer();
        return;
    }
    const firstVisibleEpisode = getVisibleEpisodes()[0];
    if (firstVisibleEpisode) playEpisode(firstVisibleEpisode.id);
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
    const visibleEpisodes = getVisibleEpisodes();
    const visibleIndex = visibleEpisodes.findIndex(episode => episode.id === currentEp?.id);
    if (visibleIndex > 0) playEpisode(visibleEpisodes[visibleIndex - 1].id);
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
const BOOK_CHAPTER_COUNTS = <?= json_encode($bookChapterCounts, JSON_UNESCAPED_UNICODE | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP) ?: '{}' ?>;
let activeCategoryIds = null;
let activeChapter = null;

function styleChips(chips, activeBtn) {
    chips.forEach(c => {
        const active = c === activeBtn;
        c.classList.toggle('bg-white', active); c.classList.toggle('text-zinc-900', active);
        c.classList.toggle('bg-zinc-800', !active); c.classList.toggle('text-zinc-300', !active);
        c.setAttribute('aria-pressed', active ? 'true' : 'false');
    });
}

function applyEpisodeFilters() {
    let any = false;
    document.querySelectorAll('.ep-row').forEach(r => {
        const categoryMatches = activeCategoryIds === null || activeCategoryIds.some(id => String(id) === r.dataset.cat);
        const chapterMatches = activeChapter === null
            || (activeChapter === 'none' ? r.dataset.chapter === '' : r.dataset.chapter === activeChapter);
        const show = categoryMatches && chapterMatches;
        r.classList.toggle('hidden', !show);
        if (show) any = true;
    });
    document.getElementById('emptyFilter').classList.toggle('hidden', any);
    if (currentEp && !getVisibleEpisodes().some(episode => episode.id === currentEp.id)) {
        audio.pause();
        audio.removeAttribute('src');
        audio.load();
        currentEp = null;
        currentIndex = -1;
        document.getElementById('miniPlayer').classList.add('hidden');
        document.getElementById('fullPlayer').classList.add('hidden');
        document.body.classList.remove('pc-has-player');
        document.querySelector('.podcast-shell').classList.remove('podcast-is-playing');
        document.querySelectorAll('.ep-row').forEach(row => {
            row.classList.remove('is-current');
            row.removeAttribute('aria-current');
            row.querySelector('.ep-playing-badge').classList.add('hidden');
        });
        setPlayIcon(false);
    }
}

function updateChapterOptions(categoryIds) {
    const select = document.getElementById('chapterFilter');
    if (!select) return;
    let maxChapter = 0;
    const ids = categoryIds === null ? Object.keys(BOOK_CHAPTER_COUNTS) : categoryIds;
    ids.forEach(id => { maxChapter = Math.max(maxChapter, Number(BOOK_CHAPTER_COUNTS[id]) || 0); });
    const previous = select.value;
    const keepPrevious = previous === 'none' || (previous !== '' && Number(previous) <= maxChapter);
    select.innerHTML = '';
    select.add(new Option('همه درس‌ها', ''));
    for (let chapter = 0; chapter <= maxChapter; chapter++) {
        select.add(new Option('درس ' + chapter, String(chapter)));
    }
    select.add(new Option('بدون درس', 'none'));
    select.value = keepPrevious ? previous : '';
    activeChapter = select.value === '' ? null : select.value;
}

function filterChapter(chapter) {
    activeChapter = chapter === '' ? null : chapter;
    applyEpisodeFilters();
}

function closeSubChips() {
    const wrap = document.getElementById('subChipsWrap');
    if (wrap) { wrap.classList.add('hidden'); document.getElementById('subChips').innerHTML = ''; }
    document.querySelectorAll('.group-arrow').forEach(a => a.style.transform = '');
}

// کلیک روی گروه (مثلاً Family): زیرمجموعه‌ها باز می‌شوند و اپیزودهای کل گروه نمایش داده می‌شود
function filterGroup(name, btn) {
    const members = GROUPS[name] || [];
    activeCategoryIds = members.map(m => m.id);
    updateChapterOptions(activeCategoryIds);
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
        b.onclick = () => {
            styleChips([...box.querySelectorAll('.sub-chip')], b);
            activeCategoryIds = [m.id];
            updateChapterOptions(activeCategoryIds);
            applyEpisodeFilters();
        };
        box.appendChild(b);
    });
    document.getElementById('subChipsWrap').classList.remove('hidden');
    applyEpisodeFilters();
}

function filterCat(catId, btn) {
    activeCategoryIds = catId === null ? null : [catId];
    updateChapterOptions(activeCategoryIds);
    styleChips([...document.querySelectorAll('.cat-chip')], btn);
    closeSubChips();
    applyEpisodeFilters();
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
