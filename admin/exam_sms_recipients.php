<?php
// admin/exam_sms_recipients.php — «گیرنده‌ی پیامک امتحان»: مدیر یک‌بار برای دانش‌آموزان (به‌تفکیک کلاس)
// تعیین می‌کند پیامک اعلام امتحان به چه کسانی برود: فقط پدر / فقط مادر / هر دو / ارسال نشود / خودکار.
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/student_avatar.php';
require_once __DIR__ . '/../includes/exam_sms.php';
require_role(['admin']);

$flash = ''; $errors = [];
$ready = true;
try { $pdo->query("SELECT exam_sms_recipient FROM students LIMIT 1"); } catch (Throwable $e) { $ready = false; }

if ($ready && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $mode   = $_POST['mode'] ?? '';
    if ($action === 'set_all' && isset(EXAM_SMS_MODES[$mode])) {
        $n = $pdo->prepare("UPDATE students SET exam_sms_recipient = ? WHERE is_active = 1");
        $n->execute([$mode]);
        $flash = 'برای همه‌ی دانش‌آموزان فعال ثبت شد: ' . EXAM_SMS_MODES[$mode] . ' (' . $n->rowCount() . ' نفر).';
    } elseif ($action === 'set_class' && isset(EXAM_SMS_MODES[$mode])) {
        $cid = (int)($_POST['class_id'] ?? 0);
        $n = $pdo->prepare("UPDATE students SET exam_sms_recipient = ? WHERE id IN (SELECT student_id FROM (SELECT student_id FROM class_students WHERE class_id = ? AND is_active = 1) t)");
        $n->execute([$mode, $cid]);
        $flash = 'برای دانش‌آموزان این کلاس ثبت شد: ' . EXAM_SMS_MODES[$mode] . ' (' . $n->rowCount() . ' نفر).';
    } elseif ($action === 'save_students') {
        $cid = (int)($_POST['class_id'] ?? 0);
        $allowedIds = array_column($pdo->query("SELECT student_id FROM class_students WHERE class_id = " . $cid . " AND is_active = 1")->fetchAll(), 'student_id');
        $upd = $pdo->prepare("UPDATE students SET exam_sms_recipient = ? WHERE id = ?");
        $c = 0;
        foreach ((array)($_POST['modes'] ?? []) as $sid => $m) {
            if (isset(EXAM_SMS_MODES[$m]) && in_array((int)$sid, array_map('intval', $allowedIds), true)) { $upd->execute([$m, (int)$sid]); $c++; }
        }
        $flash = "تنظیم {$c} دانش‌آموز ذخیره شد.";
    }
}

$classes = $pdo->query("SELECT id, name FROM classes WHERE is_active = 1 ORDER BY name")->fetchAll();
$classId = (int)($_GET['class_id'] ?? $_POST['class_id'] ?? 0);
$students = [];
if ($ready && $classId) $students = exam_sms_class_recipients($pdo, $classId);

// آمار کلی
$stats = [];
if ($ready) foreach ($pdo->query("SELECT exam_sms_recipient m, COUNT(*) c FROM students WHERE is_active = 1 GROUP BY exam_sms_recipient")->fetchAll() as $r) $stats[$r['m']] = (int)$r['c'];

ui_page_start('گیرنده‌ی پیامک امتحان', 'dashboard.php', '../', true);
ui_flash($flash, $errors);
if (!$ready): ui_flash('', ['ابتدا فایل sql_migrations/11_sms_shad_quiz_leitner_extras.sql را روی دیتابیس اجرا کنید.']); ui_page_end(); exit; endif;
?>
<div class="px-5 py-5 space-y-5">
    <p class="text-xs text-zinc-500 dark:text-zinc-400 leading-6">
        تعیین کنید پیامک اعلام امتحان برای هر دانش‌آموز به کدام شماره برود. حالت «خودکار» یعنی مادر، و اگر شماره‌ی مادر ثبت نبود پدر.
        فقط شماره‌های موبایل معتبر پیامک می‌گیرند. خودِ ارسال از صفحه‌ی «اعلام امتحان» انجام می‌شود.
    </p>

    <form method="POST" class="bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-2xl p-4 space-y-2"
          onsubmit="return confirm('این تنظیم برای همه‌ی دانش‌آموزان فعال (همه‌ی کلاس‌ها) اعمال شود؟')">
        <input type="hidden" name="action" value="set_all">
        <label class="block text-xs font-medium text-zinc-700 dark:text-zinc-200">تنظیم یک‌جا برای همه‌ی دانش‌آموزان</label>
        <select name="mode" class="<?= UI_INPUT ?>"><?php foreach (EXAM_SMS_MODES as $k => $l): ?><option value="<?= $k ?>"><?= e($l) ?></option><?php endforeach; ?></select>
        <button type="submit" class="<?= UI_BTN ?>">اعمال برای همه</button>
        <p class="text-[10px] text-zinc-400"><?php foreach (EXAM_SMS_MODES as $k => $l): ?><?= e(explode(':', $l)[0]) ?>: <?= ui_fa_digits((string)($stats[$k] ?? 0)) ?> نفر · <?php endforeach; ?></p>
    </form>

    <form method="GET" class="space-y-2">
        <label class="block text-xs font-medium text-zinc-700 dark:text-zinc-200">تنظیم به‌تفکیک کلاس</label>
        <select name="class_id" onchange="this.form.submit()" class="<?= UI_INPUT ?>">
            <option value="0">انتخاب کلاس...</option>
            <?php foreach ($classes as $c): ?><option value="<?= (int)$c['id'] ?>" <?= $classId === (int)$c['id'] ? 'selected' : '' ?>><?= e($c['name']) ?></option><?php endforeach; ?>
        </select>
    </form>

    <?php if ($classId): ?>
    <form method="POST" class="flex gap-2" onsubmit="return confirm('این تنظیم برای همه‌ی دانش‌آموزان این کلاس اعمال شود؟')">
        <input type="hidden" name="action" value="set_class"><input type="hidden" name="class_id" value="<?= $classId ?>">
        <select name="mode" class="<?= UI_INPUT ?>"><?php foreach (EXAM_SMS_MODES as $k => $l): ?><option value="<?= $k ?>"><?= e($l) ?></option><?php endforeach; ?></select>
        <button type="submit" class="shrink-0 bg-zinc-900 dark:bg-white text-white dark:text-zinc-900 rounded-xl px-4 text-xs font-medium">اعمال برای کل کلاس</button>
    </form>

    <form method="POST" class="space-y-2">
        <input type="hidden" name="action" value="save_students"><input type="hidden" name="class_id" value="<?= $classId ?>">
        <?php foreach ($students as $s): $m = exam_sms_norm_phone($s['mother_phone']); $f = exam_sms_norm_phone($s['father_phone']); ?>
        <div class="bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl p-3">
            <div class="flex items-center justify-between gap-2 mb-2">
                <span class="text-sm font-medium text-zinc-900 dark:text-white" dir="auto"><?= student_identity_html($s['avatar'] ?? null, $s['full_name'], 'sm') ?></span>
                <span class="text-[10px] flex gap-1.5">
                    <span class="px-2 py-0.5 rounded-full <?= $m ? 'bg-green-50 text-green-600 dark:bg-green-900/20 dark:text-green-400' : 'bg-zinc-100 text-zinc-400 dark:bg-zinc-700' ?>">مادر <?= $m ? '✓' : '—' ?></span>
                    <span class="px-2 py-0.5 rounded-full <?= $f ? 'bg-green-50 text-green-600 dark:bg-green-900/20 dark:text-green-400' : 'bg-zinc-100 text-zinc-400 dark:bg-zinc-700' ?>">پدر <?= $f ? '✓' : '—' ?></span>
                </span>
            </div>
            <select name="modes[<?= (int)$s['id'] ?>]" class="<?= UI_INPUT ?>">
                <?php foreach (EXAM_SMS_MODES as $k => $l): ?><option value="<?= $k ?>" <?= $s['mode'] === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?>
            </select>
        </div>
        <?php endforeach; ?>
        <?php if ($students): ?><button type="submit" class="<?= UI_BTN ?>">ذخیره‌ی تنظیم دانش‌آموزان</button><?php else: ?><p class="text-xs text-zinc-400 text-center py-6">دانش‌آموزی در این کلاس نیست.</p><?php endif; ?>
    </form>
    <?php endif; ?>
</div>
<?php ui_page_end(); ?>
