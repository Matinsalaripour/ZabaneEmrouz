<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/educational_features.php';
require_once __DIR__ . '/../includes/podcast_functions.php';
require_role(['admin', 'secretary', 'teacher', 'parent']);

if (!educational_features_ready($pdo)) {
    http_response_code(404);
    exit('Not found');
}

$id = (int)($_GET['id'] ?? 0);
if ($id <= 0) {
    http_response_code(404);
    exit('Not found');
}

if (in_array((string)($_GET['type'] ?? ''), ['category_cover', 'video_cover'], true)) {
    if (!educational_video_covers_ready($pdo)) {
        http_response_code(404);
        exit('Not found');
    }

    $coverType = (string)$_GET['type'];
    if ($coverType === 'category_cover') {
        $st = $pdo->prepare("SELECT cover_path, name AS category_name, group_name FROM educational_video_categories WHERE id=?");
        $st->execute([$id]);
    } else {
        $st = $pdo->prepare("
            SELECT v.cover_path, v.is_published, c.name AS category_name, c.group_name
            FROM educational_videos v
            LEFT JOIN educational_video_categories c ON c.id=v.category_id
            WHERE v.id=?
        ");
        $st->execute([$id]);
    }
    $cover = $st->fetch();
    if (!$cover || ($coverType === 'video_cover' && empty($cover['is_published']) && (current_user()['role'] ?? '') !== 'admin')) {
        http_response_code(404);
        exit('Not found');
    }
    if (is_shared_student_user()
        && (stripos((string)($cover['category_name'] ?? ''), 'مدرسه') === false
            && stripos((string)($cover['group_name'] ?? ''), 'مدرسه') === false)) {
        http_response_code(404);
        exit('Not found');
    }

    $relativePath = (string)($cover['cover_path'] ?? '');
    $extension = strtolower(pathinfo($relativePath, PATHINFO_EXTENSION));
    $coverMimes = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];
    if (!str_starts_with($relativePath, 'assets/uploads/educational-videos/covers/')
        || str_contains($relativePath, '..')
        || !isset($coverMimes[$extension])) {
        http_response_code(404);
        exit('Not found');
    }

    $uploadRoot = realpath(dirname(__DIR__) . '/assets/uploads/educational-videos/covers');
    $absolutePath = realpath(dirname(__DIR__) . '/' . $relativePath);
    if (!$uploadRoot || !$absolutePath || strpos($absolutePath, $uploadRoot . DIRECTORY_SEPARATOR) !== 0) {
        http_response_code(404);
        exit('Not found');
    }
    podcast_stream_file($absolutePath, $coverMimes[$extension]);
}

if (!educational_video_uploads_ready($pdo)) {
    http_response_code(404);
    exit('Not found');
}

$st = $pdo->prepare("
    SELECT v.video_path, v.video_mime, v.title, v.is_published, c.id AS category_id,
           c.name AS category_name, c.group_name
    FROM educational_videos v
    LEFT JOIN educational_video_categories c ON c.id=v.category_id
    WHERE v.id=?
");
$st->execute([$id]);
$video = $st->fetch();
if (!$video || (!$video['is_published'] && (current_user()['role'] ?? '') !== 'admin')) {
    http_response_code(404);
    exit('Not found');
}

if (is_shared_student_user()
    && (stripos((string)($video['category_name'] ?? ''), 'مدرسه') === false
        && stripos((string)($video['group_name'] ?? ''), 'مدرسه') === false)) {
    http_response_code(404);
    exit('Not found');
}

$relativePath = (string)($video['video_path'] ?? '');
$allowedMimes = ['video/mp4', 'video/webm', 'video/ogg'];
if (!str_starts_with($relativePath, 'assets/uploads/educational-videos/')
    || str_contains($relativePath, '..')
    || !in_array((string)$video['video_mime'], $allowedMimes, true)) {
    http_response_code(404);
    exit('Not found');
}

$uploadRoot = realpath(dirname(__DIR__) . '/assets/uploads/educational-videos');
$absolutePath = realpath(dirname(__DIR__) . '/' . $relativePath);
if (!$uploadRoot || !$absolutePath || strpos($absolutePath, $uploadRoot . DIRECTORY_SEPARATOR) !== 0) {
    http_response_code(404);
    exit('Not found');
}

podcast_stream_file($absolutePath, (string)$video['video_mime'], (string)$video['title']);
