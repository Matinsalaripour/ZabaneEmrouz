<?php
// parent/shad.php — آیکون «گروه شاد»: اگر فقط یک گروه برای فرزند ثبت شده باشد مستقیم وارد شاد می‌شود
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/shad.php';
require_role(['parent']);

$user = current_user();
$st = $pdo->prepare("SELECT s.id, s.full_name, s.avatar FROM student_parent sp JOIN students s ON s.id = sp.student_id
                     WHERE sp.parent_user_id = ? AND s.is_active = 1 ORDER BY s.full_name");
$st->execute([$user['id']]);
$children = $st->fetchAll();
if (!$children) redirect('parent/dashboard.php');

$child = $children[0];
foreach ($children as $c) if ((int)$c['id'] === (int)($_GET['child_id'] ?? 0)) $child = $c;

$links = shad_links_for_student($pdo, (int)$child['id'], (string)$child['full_name']);
if (count($links) === 1 && !isset($_GET['stay'])) {
    header('Location: ' . $links[0]['url']);      // مستقیم وارد گروه شاد
    exit;
}
shad_open_page('گروه شاد ' . $child['full_name'], $links, 'dashboard.php',
    'هنوز لینک گروه شاد برای این دانش‌آموز ثبت نشده است. لطفاً به آموزشگاه اطلاع دهید.',
    (string)$child['full_name'], $child['avatar'] ?? null);
