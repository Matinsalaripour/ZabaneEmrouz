<?php
// =====================================================================
// includes/ranking.php — رتبه‌بندی فعال‌ترین دانش‌آموزان هر کلاس
//   امتیاز روزانه بر اساس پادکست، ویدیو، لایتنر و آزمون محاسبه می‌شود و زمان تمرین به ۱۵ دقیقه محدود است.
//   (بازه‌ی ۳۰ یا ۶۰ روز اخیر). رتبه‌های ۱ تا ۳ مدال طلا/نقره/برنز می‌گیرند؛ بقیه بدون مدال.
//   برابر بودن امتیاز = رتبه‌ی یکسان. دانش‌آموزِ بدون هیچ فعالیتی رتبه ندارد.
// =====================================================================
require_once __DIR__ . '/ui.php';
require_once __DIR__ . '/usage.php';
require_once __DIR__ . '/student_avatar.php';

const RANK_PODCAST_POINTS_PER_MINUTE = 2;
const RANK_LEITNER_POINTS_PER_MINUTE = 1;
const RANK_QUIZ_POINTS = 1;
const RANK_DAILY_SECONDS_CAP = 900;
const RANK_DAILY_POINTS_CAP = 30;
const RANK_MEDALS = [1 => ['🥇', 'طلا'], 2 => ['🥈', 'نقره'], 3 => ['🥉', 'برنز']];

/** @return array{podcast_seconds:float, video_seconds:float, leitner_seconds:float, points:float} */
function ranking_daily_score(int $podcastSeconds, int $videoSeconds, int $leitnerSeconds, int $quizzes): array
{
    $totalSeconds = max(0, $podcastSeconds) + max(0, $videoSeconds) + max(0, $leitnerSeconds);
    $factor = $totalSeconds > RANK_DAILY_SECONDS_CAP ? RANK_DAILY_SECONDS_CAP / $totalSeconds : 1;
    $podcastSeconds = max(0, $podcastSeconds) * $factor;
    $videoSeconds = max(0, $videoSeconds) * $factor;
    $leitnerSeconds = max(0, $leitnerSeconds) * $factor;
    $points = ($podcastSeconds / 60 * RANK_PODCAST_POINTS_PER_MINUTE)
        + ($videoSeconds / 60 * RANK_PODCAST_POINTS_PER_MINUTE)
        + ($leitnerSeconds / 60 * RANK_LEITNER_POINTS_PER_MINUTE)
        + (max(0, $quizzes) * RANK_QUIZ_POINTS);

    return [
        'podcast_seconds' => $podcastSeconds,
        'video_seconds' => $videoSeconds,
        'leitner_seconds' => $leitnerSeconds,
        'points' => min(RANK_DAILY_POINTS_CAP, $points),
    ];
}

/**
 * @return array<int, array{id:int, name:string, podcast_min:float, video_min:float, leitner_min:float, quizzes:int, points:float, rank:?int, medal:?string}>
 */
function ranking_for_class(PDO $pdo, int $classId, int $days = 30): array
{
    $days = in_array($days, [30, 60], true) ? $days : 30;
    $from = date('Y-m-d', strtotime("-$days days"));
    $st = $pdo->prepare("SELECT s.id, s.full_name, s.avatar FROM class_students cs JOIN students s ON s.id = cs.student_id
                         WHERE cs.class_id = ? AND cs.is_active = 1 AND s.is_active = 1 ORDER BY s.full_name");
    $st->execute([$classId]);
    $rows = [];
    foreach ($st->fetchAll() as $s) $rows[(int)$s['id']] = ['id' => (int)$s['id'], 'name' => $s['full_name'], 'avatar' => $s['avatar'], 'podcast_min' => 0.0, 'video_min' => 0.0, 'leitner_min' => 0.0, 'quizzes' => 0, 'points' => 0.0, 'rank' => null, 'medal' => null];
    if (!$rows) return [];
    $in = implode(',', array_keys($rows));

    $daily = [];
    try {
        $st = $pdo->prepare("SELECT t.sid, t.usage_date, SUM(t.seconds) secs
            FROM (" . usage_podcast_union_sql($in) . ") t
            WHERE t.usage_date >= ? GROUP BY t.sid, t.usage_date");
        $st->execute([$from]);
        foreach ($st->fetchAll() as $r) {
            $sid = (int)$r['sid'];
            $daily[$sid][$r['usage_date']]['podcast_seconds'] = (int)$r['secs'];
        }
        $st = $pdo->prepare("SELECT t.sid, t.usage_date, SUM(t.seconds) secs
            FROM (" . usage_video_union_sql($in) . ") t
            WHERE t.usage_date >= ? GROUP BY t.sid, t.usage_date");
        $st->execute([$from]);
        foreach ($st->fetchAll() as $r) {
            $sid = (int)$r['sid'];
            $daily[$sid][$r['usage_date']]['video_seconds'] = (int)$r['secs'];
        }
        $st = $pdo->prepare("SELECT student_id sid, usage_date, SUM(seconds) secs
            FROM user_feature_usage
            WHERE feature='leitner' AND student_id IN ($in) AND usage_date >= ?
            GROUP BY student_id, usage_date");
        $st->execute([$from]);
        foreach ($st->fetchAll() as $r) {
            $sid = (int)$r['sid'];
            $daily[$sid][$r['usage_date']]['leitner_seconds'] = (int)$r['secs'];
        }
    } catch (Throwable $e) { /* migration 9 هنوز اجرا نشده */ }
    try {
        $st = $pdo->prepare("SELECT student_id sid, DATE(finished_at) activity_date, COUNT(*) c
            FROM quiz_attempts
            WHERE student_id IN ($in) AND finished_at IS NOT NULL AND finished_at >= ?
            GROUP BY student_id, DATE(finished_at)");
        $st->execute([$from . ' 00:00:00']);
        foreach ($st->fetchAll() as $r) {
            $sid = (int)$r['sid'];
            $daily[$sid][$r['activity_date']]['quizzes'] = (int)$r['c'];
        }
    } catch (Throwable $e) { /* migration 11 هنوز اجرا نشده */ }

    foreach ($daily as $sid => $days) {
        foreach ($days as $activity) {
            $score = ranking_daily_score(
                (int)($activity['podcast_seconds'] ?? 0),
                (int)($activity['video_seconds'] ?? 0),
                (int)($activity['leitner_seconds'] ?? 0),
                (int)($activity['quizzes'] ?? 0)
            );
            $rows[$sid]['podcast_min'] += $score['podcast_seconds'] / 60;
            $rows[$sid]['video_min'] += $score['video_seconds'] / 60;
            $rows[$sid]['leitner_min'] += $score['leitner_seconds'] / 60;
            $rows[$sid]['quizzes'] += (int)($activity['quizzes'] ?? 0);
            $rows[$sid]['points'] += $score['points'];
        }
    }
    foreach ($rows as &$r) {
        $r['podcast_min'] = round($r['podcast_min'], 1);
        $r['video_min'] = round($r['video_min'], 1);
        $r['leitner_min'] = round($r['leitner_min'], 1);
        $r['points'] = round($r['points'], 1);
    }
    unset($r);
    $list = array_values($rows);
    usort($list, fn($a, $b) => $b['points'] <=> $a['points'] ?: strcmp($a['name'], $b['name']));
    $pos = 0; $prevPoints = null; $prevRank = null;
    foreach ($list as &$r) {
        $pos++;
        if ($r['points'] <= 0) { $r['rank'] = null; continue; }
        $r['rank'] = ($prevPoints !== null && $r['points'] === $prevPoints) ? $prevRank : $pos;
        $prevPoints = $r['points']; $prevRank = $r['rank'];
        $r['medal'] = RANK_MEDALS[$r['rank']][0] ?? null;
    }
    unset($r);
    return $list;
}

/** جدول رتبه‌بندی (برای والدین / مدیر / معلم). $highlight = شناسه‌ی دانش‌آموزانی که باید «فرزند شما» علامت بخورند. */
function ranking_render(array $list, array $highlight = [], bool $showBreakdown = false): void
{
    if (!$list) { echo '<p class="text-sm text-zinc-400 text-center py-10">دانش‌آموزی در این کلاس نیست.</p>'; return; }
    echo '<div class="space-y-2">';
    foreach ($list as $r) {
        $mine = in_array($r['id'], $highlight, true);
        $bg = match ($r['rank']) { 1 => 'bg-amber-50 dark:bg-amber-900/15 border-amber-300 dark:border-amber-700', 2 => 'bg-zinc-50 dark:bg-zinc-800 border-zinc-300 dark:border-zinc-600',
                                   3 => 'bg-orange-50 dark:bg-orange-900/10 border-orange-300 dark:border-orange-800', default => 'bg-white dark:bg-zinc-800 border-zinc-200 dark:border-zinc-700' };
        echo '<div class="flex items-center gap-3 border rounded-2xl px-4 py-3 ' . $bg . ($mine ? ' ring-2 ring-blue-400' : '') . '">';
        echo '<div class="w-10 text-center text-2xl leading-none">' . ($r['medal'] ?? ($r['rank'] ? '<span class="text-sm text-zinc-400">' . ui_fa_digits((string)$r['rank']) . '</span>' : '<span class="text-sm text-zinc-300">—</span>')) . '</div>';
        echo '<div class="flex-1 min-w-0"><p class="flex items-center gap-2 text-sm font-medium text-zinc-900 dark:text-white truncate" dir="auto">' . student_avatar_badge_html($r['avatar'] ?? null, (string)$r['name'], 'sm') . '<span class="truncate">' . e($r['name']) . ($mine ? ' <span class="text-[10px] text-blue-600">(فرزند شما)</span>' : '') . '</span></p>';
        if ($showBreakdown) {
            echo '<p class="text-[10px] text-zinc-400">پادکست ' . ui_fa_digits((string)round($r['podcast_min'])) . ' دقیقه · ویدیو ' . ui_fa_digits((string)round($r['video_min'])) . ' دقیقه · لایتنر ' . ui_fa_digits((string)round($r['leitner_min'])) . ' دقیقه · آزمون ' . ui_fa_digits((string)$r['quizzes']) . ' بار</p>';
        }
        echo '</div><div class="text-left shrink-0"><p class="text-sm font-bold text-zinc-900 dark:text-white">' . ui_fa_digits((string)(float)$r['points'] == (int)$r['points'] ? (string)(int)$r['points'] : (string)$r['points']) . '</p><p class="text-[9px] text-zinc-400">امتیاز</p></div>';
        echo '</div>';
    }
    echo '</div>';
}

/** صفحه‌ی رتبه‌بندی برای مدیر و معلم */
function ranking_staff_page(string $role): void
{
    global $pdo;
    $user = current_user();
    if ($role === 'teacher') {
        $st = $pdo->prepare("SELECT id, name FROM classes WHERE teacher_id=? AND is_active=1 ORDER BY name"); $st->execute([ui_teacher_id($pdo, (int)$user['id'])]);
    } else { $st = $pdo->query("SELECT id, name FROM classes WHERE is_active=1 ORDER BY name"); }
    $classes = $st->fetchAll();
    $ids = array_map(fn($c) => (int)$c['id'], $classes);
    $classId = (int)($_GET['class_id'] ?? ($ids[0] ?? 0));
    if (!in_array($classId, $ids, true)) $classId = $ids[0] ?? 0;
    $requestedDays = $_GET['days'] ?? 30;
    $days = is_scalar($requestedDays) && in_array((int)$requestedDays, [30, 60], true) ? (int)$requestedDays : 30;
    $list = $classId ? ranking_for_class($pdo, $classId, $days) : [];

    ui_page_start('رتبه‌بندی فعال‌ترین دانش‌آموزان', 'dashboard.php', '../', $role === 'admin');
    ?>
    <form method="GET" class="px-5 pt-5 flex gap-2">
        <select name="class_id" onchange="this.form.submit()" class="<?= UI_INPUT ?>"><?php foreach ($classes as $c): ?><option value="<?= (int)$c['id'] ?>" <?= $classId === (int)$c['id'] ? 'selected' : '' ?>><?= e($c['name']) ?></option><?php endforeach; ?></select>
        <select name="days" onchange="this.form.submit()" class="<?= UI_INPUT ?> !w-32"><option value="30" <?= $days === 30 ? 'selected' : '' ?>>۳۰ روز اخیر</option><option value="60" <?= $days === 60 ? 'selected' : '' ?>>۶۰ روز اخیر</option></select>
    </form>
    <p class="px-5 mt-3 text-[11px] text-zinc-500 dark:text-zinc-400 leading-5">در هر روز، حداکثر ۱۵ دقیقه‌ی تمرین محاسبه می‌شود: هر دقیقه پادکست یا ویدیو <?= ui_fa_digits((string)RANK_PODCAST_POINTS_PER_MINUTE) ?> امتیاز، هر دقیقه لایتنر <?= ui_fa_digits((string)RANK_LEITNER_POINTS_PER_MINUTE) ?> امتیاز و هر آزمون کامل <?= ui_fa_digits((string)RANK_QUIZ_POINTS) ?> امتیاز دارد. سقف امتیاز روزانه <?= ui_fa_digits((string)RANK_DAILY_POINTS_CAP) ?> است.</p>
    <div class="px-5 py-4"><?php ranking_render($list, [], true); ?></div>
    <?php
    ui_page_end();
}
