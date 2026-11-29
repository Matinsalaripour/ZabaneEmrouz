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

$id = (int)($_POST['id'] ?? 0);
if ($id > 0) {
    $stmt = $pdo->prepare("UPDATE podcast_episodes SET play_count = play_count + 1 WHERE id = ? AND is_published = 1");
    $stmt->execute([$id]);
}
echo json_encode(['ok' => true]);
