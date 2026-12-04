<?php
// =====================================================================
// parent/podcast_play.php — ثبت یک «پخش» برای اپیزود (فراخوانی از پلیر)
// =====================================================================
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/podcast_functions.php';
require_role($PODCAST_ROLES ?? ['parent']);

header('Content-Type: application/json');

if (!podcast_ready($pdo) || $_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['ok' => false]);
    exit;
}

$isPlus = ($_GET['plus'] ?? '') === '1';
if ($isPlus && !podcast_plus_ready($pdo)) {
    http_response_code(404);
    echo json_encode(['ok' => false]);
    exit;
}

if (is_shared_student_user()) {
    if ($isPlus) {
        http_response_code(404);
        echo json_encode(['ok' => false]);
        exit;
    }
    echo json_encode(['ok' => true, 'tracked' => false]);
    exit;
}

$id = (int)($_POST['id'] ?? 0);
if ($id > 0) {
    $sql = 'UPDATE podcast_episodes SET play_count = play_count + 1 WHERE id = ? AND is_published = 1';
    if ($isPlus) $sql .= ' AND is_plus = 1';
    elseif (podcast_plus_ready($pdo)) $sql .= ' AND is_plus = 0';
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$id]);
}
echo json_encode(['ok' => true]);
