<?php
// =====================================================================
// podcast/media.php — پخش امن فایل‌های پادکست (صوت و کاور)
// فقط کاربران واردشده (دانش‌آموز/ولی، معلم، مدیر، منشی) می‌توانند فایل را بگیرند.
// GET: ?type=audio|cover&id=<episode id>   یا   ?type=catcover&id=<category id>
// =====================================================================
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/podcast_functions.php';
require_role(['admin', 'secretary', 'teacher', 'parent']);

if (!podcast_ready($pdo)) { http_response_code(404); exit('Not found'); }

$type = $_GET['type'] ?? '';
$id   = (int)($_GET['id'] ?? 0);
if ($id <= 0) { http_response_code(404); exit('Not found'); }

$user      = current_user();
$isManager = in_array($user['role'] ?? '', ['admin', 'secretary'], true);

if ($type === 'audio' || $type === 'cover') {
    $hasPlusColumn = podcast_plus_ready($pdo);
    $stmt = $pdo->prepare("SELECT audio_path, cover_path, title, is_published, category_id"
                          . ($hasPlusColumn ? ", is_plus" : "") . " FROM podcast_episodes WHERE id=?");
    $stmt->execute([$id]);
    $ep = $stmt->fetch();
    if (!$ep) { http_response_code(404); exit('Not found'); }
    // اپیزودهای پیش‌نویس فقط برای مدیر قابل دسترسی‌اند
    if (!$ep['is_published'] && ($user['role'] ?? '') !== 'admin') { http_response_code(404); exit('Not found'); }
    if (is_shared_student_user()
        && (($hasPlusColumn && !empty($ep['is_plus']))
            || !shared_student_is_school_podcast_category($pdo, (int)($ep['category_id'] ?? 0)))) {
        http_response_code(404); exit('Not found');
    }

    $rel = $type === 'audio' ? $ep['audio_path'] : $ep['cover_path'];
} elseif ($type === 'catcover') {
    $stmt = $pdo->prepare("SELECT cover_path FROM podcast_categories WHERE id=?");
    $stmt->execute([$id]);
    $rel = $stmt->fetchColumn();
    if (is_shared_student_user() && !shared_student_is_school_podcast_category($pdo, $id)) {
        http_response_code(404); exit('Not found');
    }
} else {
    http_response_code(400); exit('Bad request');
}

if (!$rel || !str_starts_with($rel, 'assets/uploads/podcast/') || str_contains($rel, '..')) {
    http_response_code(404); exit('Not found');
}

$abs = podcast_root() . '/' . $rel;
$ext = strtolower(pathinfo($rel, PATHINFO_EXTENSION));

if ($type === 'audio') {
    $mime = PODCAST_AUDIO_TYPES[$ext] ?? 'application/octet-stream';
    podcast_stream_file($abs, $mime);
}

// کاور (تصویر): کش مرورگر مجاز
$mime = PODCAST_COVER_TYPES[$ext] ?? 'application/octet-stream';
if (!is_file($abs)) { http_response_code(404); exit('Not found'); }
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
header('Content-Type: ' . $mime);
header('Content-Length: ' . filesize($abs));
header('Cache-Control: private, max-age=86400');
header('X-Content-Type-Options: nosniff');
readfile($abs);
exit;
