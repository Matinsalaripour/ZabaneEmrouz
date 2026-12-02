<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/class_toppers.php';
require_role(['teacher']);

$user = current_user();
$teacherId = ui_teacher_id($pdo, (int)$user['id']);
$years = class_toppers_year_options($pdo);
$yearIds = array_map(static fn(array $year): int => (int)$year['id'], $years);
$yearId = (int)($_GET['year_id'] ?? 0);
if (!in_array($yearId, $yearIds, true)) {
    $yearId = $yearIds[0] ?? 0;
}

$terms = $yearId ? class_toppers_term_options($pdo, $yearId) : [];
$termIds = array_map(static fn(array $term): int => (int)$term['id'], $terms);
$termId = (int)($_GET['term_id'] ?? 0);
if (!in_array($termId, $termIds, true)) {
    $termId = $termIds[0] ?? 0;
}

$classes = $termId ? class_toppers_class_options($pdo, $termId, $teacherId) : [];
$classIds = array_map(static fn(array $class): int => (int)$class['id'], $classes);
$classId = (int)($_GET['class_id'] ?? 0);
if (!in_array($classId, $classIds, true)) {
    $classId = $classIds[0] ?? 0;
}

$liveFinal = $classId && $termId
    ? class_toppers_load_live($pdo, $classId, $termId, 'final')
    : ['ok' => false, 'message' => '', 'context' => null, 'rows' => []];
$liveMidterm = $classId && $termId
    ? class_toppers_load_live($pdo, $classId, $termId, 'midterm')
    : ['ok' => false, 'message' => '', 'context' => null, 'rows' => []];
$finalStarted = $classId && $termId
    ? class_toppers_final_started($pdo, $classId, $termId)
    : false;
$showMidterm = !$liveFinal['ok'] && !$finalStarted && $liveMidterm['ok'];

$title = 'برترین‌های کلاس';
$rows = [];
$status = '';
$stageLabel = '';
if ($liveFinal['ok']) {
    $rows = $liveFinal['rows'];
    $stageLabel = 'رتبه‌بندی زنده نهایی';
    $status = 'رتبه‌بندی بلافاصله با ثبت نمرات نهایی به‌روزرسانی می‌شود.';
} elseif ($showMidterm) {
    $rows = $liveMidterm['rows'];
    $stageLabel = 'رتبه‌بندی موقت میان‌ترم';
    if ($liveFinal['message'] !== '') {
        $status = 'تا زمان تکمیل نمره نهایی، رتبه‌بندی موقت میان‌ترم نمایش داده می‌شود. ' . $liveFinal['message'];
    }
} elseif ($classId && $termId) {
    $status = $finalStarted
        ? $liveFinal['message']
        : trim($liveMidterm['message'] . ' ' . $liveFinal['message']);
} else {
    $status = 'برای مشاهده رتبه‌بندی، سال تحصیلی، ترم و کلاس را انتخاب کنید.';
}

ui_page_start($title, 'dashboard.php', '../');
?>
<div class="px-5 py-5 space-y-4">
    <form method="GET" class="space-y-3">
        <select name="year_id" onchange="this.form.submit()" class="<?= UI_INPUT ?>">
            <?php foreach ($years as $year): ?>
                <option value="<?= (int)$year['id'] ?>" <?= $yearId === (int)$year['id'] ? 'selected' : '' ?>><?= e($year['title']) ?></option>
            <?php endforeach; ?>
        </select>
        <select name="term_id" onchange="this.form.submit()" class="<?= UI_INPUT ?>">
            <?php foreach ($terms as $term): ?>
                <option value="<?= (int)$term['id'] ?>" <?= $termId === (int)$term['id'] ? 'selected' : '' ?>><?= e($term['title']) ?></option>
            <?php endforeach; ?>
        </select>
        <select name="class_id" onchange="this.form.submit()" class="<?= UI_INPUT ?>">
            <?php foreach ($classes as $class): ?>
                <option value="<?= (int)$class['id'] ?>" <?= $classId === (int)$class['id'] ? 'selected' : '' ?>><?= e($class['name']) ?></option>
            <?php endforeach; ?>
        </select>
    </form>

    <?php if ($stageLabel !== ''): ?>
        <section class="rounded-2xl border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-800 p-4">
            <h2 class="text-sm font-bold text-zinc-900 dark:text-white mb-1"><?= e($stageLabel) ?></h2>
            <?php if ($status !== ''): ?><p class="text-xs text-amber-600 dark:text-amber-400 mb-3"><?= e($status) ?></p><?php endif; ?>
            <?php class_toppers_render_staff_table($rows, $stageLabel === 'رتبه‌بندی موقت میان‌ترم' ? 'نمره میان‌ترم از ۴۰' : 'نمره نهایی از ۱۰۰'); ?>
        </section>
    <?php else: ?>
        <p class="text-sm text-zinc-500 text-center py-8"><?= e($status) ?></p>
    <?php endif; ?>

    <?php if (!$years || !$terms || !$classes): ?>
        <p class="text-xs text-zinc-400 text-center">برای کلاس‌های مجاز شما رتبه‌ای ثبت نشده است.</p>
    <?php endif; ?>
</div>
<?php ui_page_end(); ?>
