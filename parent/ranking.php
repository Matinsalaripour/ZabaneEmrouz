<?php
// parent/ranking.php — رتبه‌بندی فعال‌ترین دانش‌آموزان کلاسِ فرزند (مدال طلا/نقره/برنز)
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/ranking.php';
require_once __DIR__ . '/../includes/student_avatar.php';
require_role(['parent']);

$user = current_user();
$st = $pdo->prepare("SELECT s.id, s.full_name, s.avatar FROM student_parent sp JOIN students s ON s.id = sp.student_id
                     WHERE sp.parent_user_id = ? AND s.is_active = 1 ORDER BY s.full_name");
$st->execute([$user['id']]);
$children = $st->fetchAll();
if (!$children) redirect('parent/dashboard.php');
$childIds = array_map(fn($c) => (int)$c['id'], $children);
$child = $children[0];
foreach ($children as $c) if ((int)$c['id'] === (int)($_GET['child_id'] ?? 0)) $child = $c;

$st = $pdo->prepare("SELECT c.id, c.name FROM class_students cs JOIN classes c ON c.id = cs.class_id WHERE cs.student_id = ? AND cs.is_active = 1 AND c.is_active = 1 ORDER BY c.name");
$st->execute([$child['id']]);
$classes = $st->fetchAll();
$classId = (int)($_GET['class_id'] ?? ($classes[0]['id'] ?? 0));
if (!in_array($classId, array_map(fn($c) => (int)$c['id'], $classes), true)) $classId = (int)($classes[0]['id'] ?? 0);
$requestedDays = $_GET['days'] ?? 30;
$days = is_scalar($requestedDays) && in_array((int)$requestedDays, [30, 60], true) ? (int)$requestedDays : 30;
$list = $classId ? ranking_for_class($pdo, $classId, $days) : [];

ui_page_start('فعال‌ترین‌های کلاس', 'dashboard.php', '../');
?>
<div class="px-5 py-5 space-y-3">
    <form method="GET" class="flex gap-2">
        <?php if (count($children) > 1): ?><select name="child_id" onchange="this.form.submit()" class="<?= UI_INPUT ?>"><?php foreach ($children as $c): ?><option value="<?= (int)$c['id'] ?>" <?= (int)$c['id'] === (int)$child['id'] ? 'selected' : '' ?>><?= e($c['full_name']) ?></option><?php endforeach; ?></select><?php endif; ?>
        <?php if (count($classes) > 1): ?><select name="class_id" onchange="this.form.submit()" class="<?= UI_INPUT ?>"><?php foreach ($classes as $c): ?><option value="<?= (int)$c['id'] ?>" <?= $classId === (int)$c['id'] ? 'selected' : '' ?>><?= e($c['name']) ?></option><?php endforeach; ?></select><?php endif; ?>
        <select name="days" onchange="this.form.submit()" class="<?= UI_INPUT ?> !w-32"><option value="30" <?= $days === 30 ? 'selected' : '' ?>>۳۰ روز اخیر</option><option value="60" <?= $days === 60 ? 'selected' : '' ?>>۶۰ روز اخیر</option></select>
    </form>
    <p class="text-sm font-medium text-zinc-800 dark:text-zinc-200"><?= student_identity_html($child['avatar'] ?? null, $child['full_name'], 'sm') ?></p>
    <p class="text-[11px] text-zinc-500 dark:text-zinc-400 leading-5">دانش‌آموزان کلاس بر اساس گوش دادن به پادکست، تماشای ویدیو، تمرین جعبه لایتنر و شرکت در آزمون‌ها رتبه‌بندی می‌شوند. 🥇 🥈 🥉 برای سه نفر اول.</p>
    <?php ranking_render($list, $childIds, false); ?>
</div>
<?php ui_page_end(); ?>
