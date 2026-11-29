<?php
// teacher/shad.php — لینک گروه‌های شاد کلاس‌های خود معلم
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/shad.php';
require_role(['teacher']);

$user = current_user();
$links = [];
try {
    $st = $pdo->prepare("SELECT name, shad_link FROM classes WHERE teacher_id = ? AND is_active = 1 AND shad_link IS NOT NULL AND shad_link <> '' ORDER BY name");
    $st->execute([ui_teacher_id($pdo, (int)$user['id'])]);
    foreach ($st->fetchAll() as $c) if ($u = shad_clean_url($c['shad_link'])) $links[] = ['title' => 'گروه شاد کلاس ' . ui_class_number((string)$c['name']), 'url' => $u];
} catch (Throwable $e) {}
if (count($links) === 1 && !isset($_GET['stay'])) { header('Location: ' . $links[0]['url']); exit; }
shad_open_page('گروه‌های شاد کلاس‌های من', $links, 'dashboard.php', 'هنوز مدیر لینک گروه شاد کلاس‌های شما را ثبت نکرده است.');
