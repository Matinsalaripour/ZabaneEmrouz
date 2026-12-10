<?php
// admin/shad_links.php — مدیر لینک گروه شاد را برای هر کلاس (و اختیاری برای هر دانش‌آموز) ثبت می‌کند
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/student_avatar.php';
require_once __DIR__ . '/../includes/shad.php';
require_role(['admin']);

$flash = ''; $errors = [];
$ready = true;
try { $pdo->query("SELECT shad_link FROM classes LIMIT 1"); $pdo->query("SELECT shad_link FROM students LIMIT 1"); } catch (Throwable $e) { $ready = false; }

if ($ready && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $upC = $pdo->prepare("UPDATE classes SET shad_link = ? WHERE id = ?");
    $upS = $pdo->prepare("UPDATE students SET shad_link = ? WHERE id = ?");
    $nC = $nS = 0;
    foreach ((array)($_POST['class_link'] ?? []) as $cid => $raw) {
        $raw = trim((string)$raw);
        $clean = shad_clean_url($raw);
        if ($raw !== '' && $clean === '') { $errors[] = 'لینک کلاس ' . (int)$cid . ' معتبر نیست (باید با https:// شروع شود).'; continue; }
        $upC->execute([$clean !== '' ? $clean : null, (int)$cid]); $nC++;
    }
    foreach ((array)($_POST['student_link'] ?? []) as $sid => $raw) {
        $raw = trim((string)$raw);
        $clean = shad_clean_url($raw);
        if ($raw !== '' && $clean === '') { $errors[] = 'لینک یکی از دانش‌آموزان معتبر نیست.'; continue; }
        $upS->execute([$clean !== '' ? $clean : null, (int)$sid]); $nS++;
    }
    if (!$errors) $flash = "لینک‌ها ذخیره شد ({$nC} کلاس، {$nS} دانش‌آموز).";
}

$classes = []; $studentsByClass = [];
if ($ready) {
    $classes = $pdo->query("SELECT id, name, shad_link FROM classes WHERE is_active = 1 ORDER BY name")->fetchAll();
    foreach ($pdo->query("SELECT cs.class_id, s.id, s.full_name, s.avatar, s.shad_link FROM class_students cs JOIN students s ON s.id = cs.student_id
                          WHERE cs.is_active = 1 AND s.is_active = 1 ORDER BY s.full_name")->fetchAll() as $r) $studentsByClass[(int)$r['class_id']][] = $r;
}
$missing = count(array_filter($classes, fn($c) => trim((string)$c['shad_link']) === ''));

ui_page_start('لینک گروه‌های شاد', 'dashboard.php', '../', true);
ui_flash($flash, $errors);
if (!$ready): ui_flash('', ['ابتدا فایل sql_migrations/11_sms_shad_quiz_leitner_extras.sql را روی دیتابیس اجرا کنید.']); ui_page_end(); exit; endif;
?>
<form method="POST" class="px-5 py-5 space-y-3">
    <p class="text-xs text-zinc-500 dark:text-zinc-400 leading-6">
        لینک گروه شاد هر کلاس را وارد کنید. با زدن آیکون «گروه شاد»، دانش‌آموزان همان کلاس مستقیم وارد گروه می‌شوند.
        اگر دانش‌آموزی گروه جداگانه دارد، لینک اختصاصی‌اش را زیر همان کلاس بنویسید (اولویت با لینک اختصاصی است).
        لینک باید با <span dir="ltr">https://</span> شروع شود.
        <?php if ($missing): ?><b class="text-amber-600"><?= ui_fa_digits((string)$missing) ?> کلاس هنوز لینک ندارد.</b><?php endif; ?>
    </p>

    <?php foreach ($classes as $c): $stu = $studentsByClass[(int)$c['id']] ?? []; $has = trim((string)$c['shad_link']) !== ''; ?>
    <div class="bg-white dark:bg-zinc-800 border <?= $has ? 'border-zinc-200 dark:border-zinc-700' : 'border-amber-300 dark:border-amber-700' ?> rounded-2xl p-3">
        <label class="block text-sm font-medium text-zinc-900 dark:text-white mb-1.5" dir="auto"><?= e($c['name']) ?></label>
        <input type="url" name="class_link[<?= (int)$c['id'] ?>]" value="<?= e($c['shad_link'] ?? '') ?>" dir="ltr" placeholder="https://shad.ir/..." class="<?= UI_INPUT ?>">
        <?php if ($stu): ?>
        <details class="mt-2">
            <summary class="text-[11px] text-blue-600 dark:text-blue-400 cursor-pointer">لینک اختصاصی دانش‌آموزان (<?= ui_fa_digits((string)count($stu)) ?> نفر) — اختیاری</summary>
            <div class="mt-2 space-y-1.5">
                <?php foreach ($stu as $s): ?>
                <div class="flex items-center gap-2">
                    <span class="text-[11px] text-zinc-600 dark:text-zinc-300 w-28 shrink-0 truncate" dir="auto"><?= student_identity_html($s['avatar'] ?? null, $s['full_name'], 'sm') ?></span>
                    <input type="url" name="student_link[<?= (int)$s['id'] ?>]" value="<?= e($s['shad_link'] ?? '') ?>" dir="ltr" placeholder="(همان لینک کلاس)" class="<?= UI_INPUT ?> !py-1.5 !text-xs">
                </div>
                <?php endforeach; ?>
            </div>
        </details>
        <?php endif; ?>
    </div>
    <?php endforeach; ?>
    <button type="submit" class="<?= UI_BTN ?>">ذخیره‌ی همه‌ی لینک‌ها</button>
</form>
<?php ui_page_end(); ?>
