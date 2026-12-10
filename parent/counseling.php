<?php
// parent/counseling.php — مشاوره‌های تأییدشده‌ی مدیر برای فرزند (یادداشت‌های اختصاصیِ او + یادداشت‌های کل کلاسش)
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/ui.php';
require_once __DIR__ . '/../includes/student_avatar.php';
require_role(['parent']);

$user = current_user();
$st = $pdo->prepare("
    SELECT s.* FROM student_parent sp JOIN students s ON s.id = sp.student_id
    WHERE sp.parent_user_id = ? AND s.is_active = 1 ORDER BY s.full_name
");
$st->execute([$user['id']]);
$children = $st->fetchAll();
if (!$children) redirect('parent/dashboard.php');

$child = $children[0];
foreach ($children as $c) if ((int)$c['id'] === (int)($_GET['child_id'] ?? 0)) $child = $c;
$sid = (int)$child['id'];

try {
    $st = $pdo->prepare("
        SELECT n.*, c.name AS class_name, ua.full_name AS author_name
        FROM counseling_notes n
        LEFT JOIN classes c ON c.id = n.class_id
        LEFT JOIN users ua ON ua.id = n.author_user_id
        WHERE n.status = 'approved'
          AND ( n.student_id = ?
                OR (n.student_id IS NULL AND n.class_id IN (SELECT class_id FROM class_students WHERE student_id = ? AND is_active = 1)) )
        ORDER BY n.created_at DESC, n.id DESC
    ");
    $st->execute([$sid, $sid]);
    $notes = $st->fetchAll();
} catch (Throwable $e) { $notes = []; }

// یادداشت‌هایی که این والد هنوز ندیده (برای برچسب «جدید»)؛ بعد از نمایش، «دیده‌شده» ثبت می‌شوند
$unseen = [];
try {
    if ($notes) {
        $in = implode(',', array_map(fn($n) => (int)$n['id'], $notes));
        $st = $pdo->prepare("SELECT note_id FROM counseling_seen WHERE user_id = ? AND note_id IN ($in)");
        $st->execute([$user['id']]);
        $seenIds = array_column($st->fetchAll(), 'note_id');
        foreach ($notes as $n) if (!in_array($n['id'], $seenIds)) $unseen[(int)$n['id']] = true;
        $ins = $pdo->prepare("INSERT IGNORE INTO counseling_seen (user_id, note_id) VALUES (?,?)");
        foreach (array_keys($unseen) as $nid) $ins->execute([$user['id'], $nid]);
    }
} catch (Throwable $e) { /* migration 10 هنوز اجرا نشده */ }

ui_page_start('مشاوره', 'dashboard.php', '../');
?>
<div class="px-5 py-5 space-y-3">
    <?php if (count($children) > 1): ?>
    <form method="GET"><select name="child_id" onchange="this.form.submit()" class="<?= UI_INPUT ?>">
        <?php foreach ($children as $c): ?><option value="<?= (int)$c['id'] ?>" <?= (int)$c['id'] === $sid ? 'selected' : '' ?>><?= e($c['full_name']) ?></option><?php endforeach; ?>
    </select></form>
    <?php endif; ?>
    <p class="text-xs text-zinc-500 dark:text-zinc-400">مشاوره‌های آموزشی ثبت‌شده برای <b dir="auto"><?= student_identity_html($child['avatar'] ?? null, $child['full_name'], 'sm') ?></b></p>

    <?php foreach ($notes as $n): ?>
    <div class="bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-2xl p-4">
        <div class="flex items-center justify-between mb-2">
            <span class="text-[11px] font-medium px-2 py-0.5 rounded-full <?= $n['student_id'] ? 'bg-pink-50 dark:bg-pink-900/20 text-pink-600 dark:text-pink-400' : 'bg-blue-50 dark:bg-blue-900/20 text-blue-600 dark:text-blue-400' ?>">
                <?= $n['student_id'] ? 'مشاوره‌ی اختصاصی' : 'مشاوره‌ی کلاس ' . e(ui_class_number($n['class_name'] ?? '')) ?>
            </span>
            <span class="flex items-center gap-2">
                <?php if (!empty($unseen[(int)$n['id']])): ?><span class="text-[10px] font-bold bg-red-500 text-white px-2 py-0.5 rounded-full">جدید</span><?php endif; ?>
                <span class="text-[11px] text-zinc-400"><?= e(ui_fa_digits(gregorianToJalali(date('Y-m-d', strtotime($n['created_at']))))) ?></span>
            </span>
        </div>
        <p class="text-[10px] font-medium text-red-500 mb-0.5">موضوع / مشکل مشاهده‌شده</p>
        <p class="text-sm text-zinc-800 dark:text-zinc-200 leading-7 mb-3"><?= nl2br(e($n['problem'])) ?></p>
        <?php if (!empty($n['suggestion'])): ?>
        <p class="text-[10px] font-medium text-green-600 mb-0.5">پیشنهاد / راه‌حل</p>
        <p class="text-sm text-zinc-800 dark:text-zinc-200 leading-7"><?= nl2br(e($n['suggestion'])) ?></p>
        <?php endif; ?>
    </div>
    <?php endforeach; ?>
    <?php if (!$notes): ?><p class="text-sm text-zinc-400 text-center py-12">هنوز مشاوره‌ای برای نمایش وجود ندارد.</p><?php endif; ?>
</div>
<?php ui_page_end(); ?>
