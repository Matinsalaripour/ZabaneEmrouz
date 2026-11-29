<?php
// =====================================================================
// includes/class_score.php — محاسبه‌ی خودکار «نمره‌ی کلاسی» (از ۲۰)
//
//   ۱) ارزشیابی روزانه: عالی=۱ ، خوب=۰٫۷۵ ، متوسط=۰٫۵ ، ضعیف=۰٫۲۵
//      حداکثر ۱۶ جلسه در هر ترم  ← حداکثر ۱۶ نمره
//   ۲) ورود به برنامه: هر روزی که حداقل یکی از اولیای دانش‌آموز وارد برنامه شده
//      ۰٫۲۵ نمره (چند بار ورود در یک روز = یک بار) ← حداکثر ۴ نمره
//
// نتیجه فقط «پیشنهاد» است؛ معلم می‌تواند آن را ویرایش کند.
// =====================================================================

const CS_RATING_VALUES = ['excellent' => 1.0, 'good' => 0.75, 'average' => 0.5, 'weak' => 0.25];
const CS_MAX_SESSIONS  = 16;
const CS_VISIT_POINT   = 0.25;
const CS_MAX_VISITS    = 16;   // × ۰٫۲۵ = ۴ نمره

/**
 * @param int[] $studentIds
 * @return array<int, array{eval:float, visits:float, days:int, rated:int, total:float}>
 */
function auto_class_activity(PDO $pdo, int $classId, int $termId, ?int $bookId, array $studentIds): array
{
    $out = [];
    foreach ($studentIds as $sid) {
        $out[(int)$sid] = ['eval' => 0.0, 'visits' => 0.0, 'days' => 0, 'rated' => 0, 'total' => 0.0];
    }
    if (!$studentIds) return $out;

    // بازه‌ی تاریخی ترم (اگر تعریف شده باشد)
    $st = $pdo->prepare("SELECT start_date, end_date FROM terms WHERE id=?");
    $st->execute([$termId]);
    $term  = $st->fetch() ?: [];
    $start = $term['start_date'] ?? null;
    $end   = $term['end_date'] ?? null;

    // ۱۶ جلسه‌ی اول برگزارشده‌ی کتاب فعلی در این ترم
    $sql = "SELECT id, session_date FROM class_sessions
            WHERE class_id = ? AND is_held = 1 AND book_id <=> ?";
    $args = [$classId, $bookId];
    if ($start) { $sql .= " AND session_date >= ?"; $args[] = $start; }
    if ($end)   { $sql .= " AND session_date <= ?"; $args[] = $end; }
    $sql .= " ORDER BY session_date ASC, id ASC LIMIT " . CS_MAX_SESSIONS;
    $st = $pdo->prepare($sql);
    $st->execute($args);
    $sessions = $st->fetchAll();

    $sessionIds = array_map(fn($s) => (int)$s['id'], $sessions);
    if ($sessionIds) {
        $inSess = implode(',', $sessionIds);
        $inStu  = implode(',', array_map('intval', $studentIds));
        $rows = $pdo->query("SELECT student_id, rating FROM daily_evaluations
                             WHERE session_id IN ($inSess) AND student_id IN ($inStu)")->fetchAll();
        foreach ($rows as $r) {
            $sid = (int)$r['student_id'];
            $out[$sid]['eval']  += CS_RATING_VALUES[$r['rating']] ?? 0;
            $out[$sid]['rated'] += 1;
        }
    }

    // روزهای ورود والدین. بازه: از شروع ترم (یا اولین جلسه) تا پایان ترم (یا امروز)
    $from = $start ?: ($sessions[0]['session_date'] ?? null);
    if ($from) {
        $to = $end && $end < date('Y-m-d') ? $end : date('Y-m-d');
        try {
            $inStu = implode(',', array_map('intval', $studentIds));
            $st = $pdo->prepare("
                SELECT sp.student_id, COUNT(DISTINCT v.visit_date) AS days
                FROM student_parent sp
                JOIN user_daily_visits v ON v.user_id = sp.parent_user_id
                WHERE sp.student_id IN ($inStu) AND v.visit_date BETWEEN ? AND ?
                GROUP BY sp.student_id
            ");
            $st->execute([$from, $to]);
            foreach ($st->fetchAll() as $r) {
                $days = min(CS_MAX_VISITS, (int)$r['days']);
                $out[(int)$r['student_id']]['days']   = $days;
                $out[(int)$r['student_id']]['visits'] = $days * CS_VISIT_POINT;
            }
        } catch (Throwable $e) { /* جدول user_daily_visits هنوز ساخته نشده */ }
    }

    foreach ($out as $sid => &$o) {
        $o['eval']  = min(16.0, $o['eval']);
        $o['total'] = round(min(20.0, $o['eval'] + $o['visits']), 1);
    }
    unset($o);
    return $out;
}
