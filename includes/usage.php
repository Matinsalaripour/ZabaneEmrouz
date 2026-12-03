<?php
// =====================================================================
// includes/usage.php — ثبت تاریخچه‌ی استفاده‌ی اولیا/دانش‌آموز از پادکست، جعبه‌ی لایتنر
// و دیدن ارزشیابی روزانه. (جدول user_feature_usage — migration 9)
//
// هر ردیف = «یک کاربر + یک فرزند + یک ویژگی + یک روز». هیچ‌وقت خودکار پاک نمی‌شود.
//   opens   = چند بار آن روز صفحه را باز کرد
//   seconds = مدت حضور (از ضربان صفحه که هر ۱۵ ثانیه یک‌بار ارسال می‌شود)
// فقط نقش «اولیا» ثبت می‌شود؛ استفاده‌ی معلم/مدیر از همان صفحه‌ها ثبت نمی‌شود.
// =====================================================================

const USAGE_FEATURES = ['podcast', 'leitner', 'evaluation'];

function usage_track(PDO $pdo, int $userId, int $studentId, string $feature, int $seconds = 0, bool $open = false): void
{
    if (!in_array($feature, USAGE_FEATURES, true) || $userId <= 0) return;
    if ($open && random_int(1, 40) === 1) usage_purge_old($pdo);   // پاکسازی دوره‌ای بدون نیاز به cron
    try {
        $now = date('Y-m-d H:i:s');
        $pdo->prepare("
            INSERT INTO user_feature_usage (user_id, student_id, feature, usage_date, opens, seconds, first_at, last_at)
            VALUES (?,?,?,?,?,?,?,?)
            ON DUPLICATE KEY UPDATE opens = opens + VALUES(opens), seconds = seconds + VALUES(seconds), last_at = VALUES(last_at)
        ")->execute([$userId, max(0, $studentId), $feature, date('Y-m-d'), $open ? 1 : 0, max(0, $seconds), $now, $now]);
    } catch (Throwable $e) { /* migration 9 هنوز اجرا نشده — نمایش صفحه را خراب نکند */ }
}

/**
 * پادکست «به نام هر فرزند» ثبت می‌شود (student_id > 0).
 * ردیف‌های قدیمی (student_id = 0) فقط وقتی به یک دانش‌آموز نسبت داده می‌شوند که آن والد دقیقاً یک فرزند دارد
 * (برای والدی با چند فرزند معلوم نیست کدام فرزند گوش داده، پس به هیچ‌کدام داده نمی‌شود — رفع باگ خواهر/برادر).
 * خروجی: SQL با ستون‌های sid, usage_date, opens, seconds, last_at ؛ $in = لیست امن شناسه‌ها (عدد، با ویرگول).
 */
function usage_podcast_union_sql(string $in): string
{
    return "SELECT u.student_id AS sid, u.usage_date, u.opens, u.seconds, u.last_at
            FROM user_feature_usage u
            WHERE u.feature = 'podcast' AND u.student_id > 0 AND u.student_id IN ($in)
            UNION ALL
            SELECT sp.student_id AS sid, u.usage_date, u.opens, u.seconds, u.last_at
            FROM user_feature_usage u JOIN student_parent sp ON sp.parent_user_id = u.user_id
            WHERE u.feature = 'podcast' AND u.student_id = 0 AND sp.student_id IN ($in)
              AND (SELECT COUNT(*) FROM student_parent x WHERE x.parent_user_id = u.user_id) = 1";
}

const USAGE_KEEP_DAYS = 60;   // فقط عملکرد دو ماه اخیر نگه داشته می‌شود

/** حذف عملکرد پادکست/لایتنر قدیمی‌تر از ۶۰ روز. (آخرین دیدن ارزشیابی نگه داشته می‌شود تا «هنوز ندیده» غلط نشان داده نشود.) */
function usage_purge_old(PDO $pdo): void
{
    try {
        $pdo->prepare("DELETE FROM user_feature_usage WHERE feature IN ('podcast','leitner') AND usage_date < ?")
            ->execute([date('Y-m-d', strtotime('-' . USAGE_KEEP_DAYS . ' days'))]);
    } catch (Throwable $e) { /* migration 9 هنوز اجرا نشده */ }
}

/** اسکریپت ضربان: هر ۱۵ ثانیه، اگر صفحه دیده می‌شود (یا $playingExpr درست است)، ۱۵ ثانیه حضور ثبت می‌کند. */
function usage_heartbeat_js(string $feature, int $childId, string $playingExpr = 'false'): string
{
    $f = json_encode($feature);
    return "<script>
(function () {
    setInterval(function () {
        var playing = false; try { playing = !!($playingExpr); } catch (e) {}
        if (document.visibilityState !== 'visible' && !playing) return;
        fetch('../usage_ping.php', { method: 'POST', keepalive: true, headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ feature: $f, child_id: $childId, seconds: 15 }) }).catch(function () {});
    }, 15000);
})();
</script>";
}

function usage_fmt_duration(int $sec): string
{
    if ($sec < 60) return ui_fa_digits((string)$sec) . ' ثانیه';
    $m = (int)round($sec / 60);
    if ($m < 60) return ui_fa_digits((string)$m) . ' دقیقه';
    return ui_fa_digits((string)intdiv($m, 60)) . ' ساعت و ' . ui_fa_digits((string)($m % 60)) . ' دقیقه';
}
