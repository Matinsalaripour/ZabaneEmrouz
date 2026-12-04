<?php
// usage_ping.php — ضربان زمانی صفحه‌های پادکست/لایتنر (فقط برای نقش اولیا ثبت می‌شود)
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/usage.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== 0) {
    http_response_code(400); echo '{"ok":false}'; exit;
}
if (is_shared_student_user()) { echo '{"ok":true,"tracked":false}'; exit; }
if (!is_logged_in() || ($_SESSION['user']['role'] ?? '') !== 'parent') { echo '{"ok":true}'; exit; }   // معلم/مدیر: بی‌اثر

$in = json_decode(file_get_contents('php://input'), true) ?: [];
$feature = (string)($in['feature'] ?? '');
if (!in_array($feature, ['podcast', 'leitner'], true)) { http_response_code(400); echo '{"ok":false}'; exit; }

// فرزندی که فعالیت به نام او ثبت می‌شود؛ باید واقعاً فرزند همین والد باشد (لایتنر و پادکست هر دو)
$childId = 0;
$st = $pdo->prepare("SELECT COUNT(*) FROM student_parent WHERE parent_user_id=? AND student_id=?");
$st->execute([$_SESSION['user']['id'], (int)($in['child_id'] ?? 0)]);
if ($st->fetchColumn()) $childId = (int)$in['child_id'];
if ($feature === 'podcast' && $childId === 0) { echo '{"ok":true}'; exit; }   // پادکست بدون فرزند معتبر ثبت نمی‌شود

// جلوگیری از باد کردن زمان: حداکثر یک ضربان هر ۱۰ ثانیه برای هر فرزند و ویژگی
$now = time();
$usageKey = $feature . ':' . $childId;
if ($now - (int)($_SESSION['_usage_last'][$usageKey] ?? 0) < 10) { echo '{"ok":true}'; exit; }
$_SESSION['_usage_last'][$usageKey] = $now;

usage_track($pdo, (int)$_SESSION['user']['id'], $childId, $feature, min(20, max(1, (int)($in['seconds'] ?? 15))), false);
echo '{"ok":true}';
