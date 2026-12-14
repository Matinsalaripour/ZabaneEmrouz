<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/ui.php';
require_once __DIR__ . '/../includes/educational_features.php';
require_role(['parent', 'teacher', 'secretary']);

$role = (string)current_user()['role'];
$ready = educational_features_ready($pdo);
$back = $role === 'teacher' ? '../teacher/dashboard.php' : ($role === 'secretary' ? '../secretary/dashboard.php' : 'dashboard.php');
$links = [];

if ($ready) {
    if ($role === 'secretary') {
        $links = $pdo->query("
            SELECT c.id AS class_id, c.name AS class_name, v.title, v.room_url, v.is_unlocked
            FROM classes c JOIN virtual_class_links v ON v.class_id=c.id
            WHERE c.is_active=1 ORDER BY c.name
        ")->fetchAll();
    } elseif ($role === 'teacher') {
        $st = $pdo->prepare("SELECT id FROM teachers WHERE user_id=?");
        $st->execute([(int)current_user()['id']]);
        $teacherId = (int)$st->fetchColumn();
        $st = $pdo->prepare("
            SELECT c.id AS class_id, c.name AS class_name, v.title, v.room_url, v.is_unlocked
            FROM classes c JOIN virtual_class_links v ON v.class_id=c.id
            WHERE c.is_active=1 AND c.teacher_id=? ORDER BY c.name
        ");
        $st->execute([$teacherId]);
        $links = $st->fetchAll();
    } else {
        $childIds = [];
        if (is_shared_student_user()) {
            $childIds = [0];
        } else {
            $st = $pdo->prepare("SELECT student_id FROM student_parent WHERE parent_user_id=?");
            $st->execute([(int)current_user()['id']]);
            $childIds = array_map('intval', array_column($st->fetchAll(), 'student_id'));
        }
        foreach ($childIds as $studentId) {
            if ($studentId === 0) continue;
            $st = $pdo->prepare("
                SELECT c.id AS class_id, c.name AS class_name, v.title, v.room_url, v.is_unlocked
                FROM class_students cs
                JOIN classes c ON c.id=cs.class_id
                JOIN virtual_class_links v ON v.class_id=c.id
                WHERE cs.student_id=? AND cs.is_active=1 AND c.is_active=1
                ORDER BY c.name
            ");
            $st->execute([$studentId]);
            foreach ($st->fetchAll() as $row) {
                $links[(int)$row['class_id']] = $row;
            }
        }
    }
}

ui_page_start('کلاس مجازی', $back, '../', false);
?>
<section class="px-5 py-5 space-y-3">
<?php if (!$ready): ?>
    <?= ui_flash('', ['ابتدا migration 14 را اجرا کنید.']) ?>
<?php elseif (!$links): ?>
    <p class="text-xs text-zinc-500 text-center py-10">هنوز لینکی برای کلاس‌های شما ثبت نشده است.</p>
<?php else: ?>
    <?php foreach ($links as $link): ?>
        <?php $unlocked = $role === 'secretary' || (int)$link['is_unlocked'] === 1; ?>
        <?php if ($unlocked): ?>
        <a href="<?= e($link['room_url']) ?>" target="_blank" rel="noopener" class="block rounded-2xl border border-green-200 dark:border-green-900 bg-green-50 dark:bg-green-950/30 p-4">
            <div class="flex items-center justify-between gap-3">
                <div>
                    <h2 class="text-sm font-bold text-zinc-900 dark:text-white"><?= e($link['title'] ?: $link['class_name']) ?></h2>
                    <p class="text-[11px] text-zinc-500 mt-1"><?= e($link['class_name']) ?> · ورود به اسکای‌روم</p>
                </div>
                <span class="w-11 h-11 rounded-xl bg-green-500 text-white flex items-center justify-center">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 10l4.5 2.25L15 14.5v-4.5zm-11 8V6m0 12h7m-7-6h7m0-6h7a2 2 0 012 2v8a2 2 0 01-2 2h-7V6z"/></svg>
                </span>
            </div>
        </a>
        <?php else: ?>
        <div class="block rounded-2xl border border-zinc-200 dark:border-zinc-700 bg-zinc-50 dark:bg-zinc-800 p-4 opacity-80">
            <div class="flex items-center justify-between gap-3">
                <div>
                    <h2 class="text-sm font-bold text-zinc-900 dark:text-white"><?= e($link['title'] ?: $link['class_name']) ?></h2>
                    <p class="text-[11px] text-zinc-500 mt-1"><?= e($link['class_name']) ?> · هنوز قفل است</p>
                </div>
                <span class="w-11 h-11 rounded-xl bg-zinc-200 dark:bg-zinc-700 text-zinc-600 dark:text-zinc-300 flex items-center justify-center" title="قفل">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><rect x="5" y="10" width="14" height="11" rx="2"/><path d="M8 10V7a4 4 0 118 0v3"/></svg>
                </span>
            </div>
        </div>
        <?php endif; ?>
    <?php endforeach; ?>
<?php endif; ?>
</section>
<?php ui_page_end(); ?>
