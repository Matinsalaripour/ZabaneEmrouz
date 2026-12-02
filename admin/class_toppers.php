<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/class_toppers.php';
require_once __DIR__ . '/../includes/admin_layout.php';
require_role(['admin']);

$errors = [];
$notice = '';
$selectedYearId = (int)($_REQUEST['year_id'] ?? 0);
$selectedTermId = (int)($_REQUEST['term_id'] ?? 0);
$selectedClassId = (int)($_REQUEST['class_id'] ?? 0);

$years = class_toppers_year_options($pdo);
$yearIds = array_map(static fn(array $year): int => (int)$year['id'], $years);
if (!in_array($selectedYearId, $yearIds, true)) {
    $selectedYearId = $yearIds[0] ?? 0;
}

$terms = $selectedYearId ? class_toppers_term_options($pdo, $selectedYearId) : [];
$termIds = array_map(static fn(array $term): int => (int)$term['id'], $terms);
if (!in_array($selectedTermId, $termIds, true)) {
    $selectedTermId = $termIds[0] ?? 0;
}

$classes = $selectedTermId ? class_toppers_class_options($pdo, $selectedTermId) : [];
$classIds = array_map(static fn(array $class): int => (int)$class['id'], $classes);
if (!in_array($selectedClassId, $classIds, true)) {
    $selectedClassId = $classIds[0] ?? 0;
}

$finalLive = $selectedClassId && $selectedTermId
    ? class_toppers_load_live($pdo, $selectedClassId, $selectedTermId, 'final')
    : ['ok' => false, 'message' => 'ابتدا سال، ترم و کلاس را انتخاب کنید.', 'context' => null, 'rows' => []];
$finalStarted = $selectedClassId && $selectedTermId
    ? class_toppers_final_started($pdo, $selectedClassId, $selectedTermId)
    : false;
$midtermLive = !$finalLive['ok'] && !$finalStarted && $selectedClassId && $selectedTermId
    ? class_toppers_load_live($pdo, $selectedClassId, $selectedTermId, 'midterm')
    : ['ok' => false, 'message' => '', 'context' => null, 'rows' => []];

$displayTitle = '';
$displayRows = [];
$displayMessage = '';
$isPreview = false;
if ($finalLive['ok']) {
    $displayTitle = 'رتبه‌بندی زنده نهایی';
    $displayRows = $finalLive['rows'];
} elseif ($midtermLive['ok']) {
    $displayTitle = 'رتبه‌بندی موقت میان‌ترم';
    $displayRows = $midtermLive['rows'];
} else {
    $displayMessage = $selectedClassId && $selectedTermId
        ? ($finalStarted ? $finalLive['message'] : trim($finalLive['message'] . ' ' . $midtermLive['message']))
        : 'برای مشاهده رتبه‌بندی، سال تحصیلی، ترم و کلاس را انتخاب کنید.';
}

$noticeKey = (string)($_GET['notice'] ?? '');
if ($noticeKey === 'published') {
    $notice = 'رتبه‌بندی نهایی با موفقیت منتشر شد.';
} elseif ($noticeKey === 'corrected') {
    $notice = 'نسخه اصلاحی با موفقیت ثبت شد.';
}

ze_admin_layout_start(
    'برترین‌های کلاس',
    'class_toppers.php',
    [['label' => 'امکانات آموزشی', 'href' => 'class_toppers.php']],
    'رتبه‌بندی زنده میان‌ترم یا نهایی، بلافاصله با ثبت نمرات.'
);
?>
<?php if ($notice !== ''): ?><div class="mb-4"><?= ze_admin_alert($notice, 'success') ?></div><?php endif; ?>
<?php foreach ($errors as $error): ?><div class="mb-4"><?= ze_admin_alert($error, 'danger') ?></div><?php endforeach; ?>

<?php ze_admin_card_start('انتخاب سال، ترم و کلاس'); ?>
<form method="GET" class="grid gap-3 md:grid-cols-3">
    <label class="ze-field">سال تحصیلی
        <select class="ze-select" name="year_id" onchange="this.form.submit()">
            <?php foreach ($years as $year): ?>
                <option value="<?= (int)$year['id'] ?>" <?= $selectedYearId === (int)$year['id'] ? 'selected' : '' ?>><?= e($year['title']) ?></option>
            <?php endforeach; ?>
        </select>
    </label>
    <label class="ze-field">ترم
        <select class="ze-select" name="term_id" onchange="this.form.submit()">
            <?php foreach ($terms as $term): ?>
                <option value="<?= (int)$term['id'] ?>" <?= $selectedTermId === (int)$term['id'] ? 'selected' : '' ?>><?= e($term['title']) ?></option>
            <?php endforeach; ?>
        </select>
    </label>
    <label class="ze-field">کلاس
        <select class="ze-select" name="class_id" onchange="this.form.submit()">
            <?php foreach ($classes as $class): ?>
                <option value="<?= (int)$class['id'] ?>" <?= $selectedClassId === (int)$class['id'] ? 'selected' : '' ?>><?= e($class['name']) ?></option>
            <?php endforeach; ?>
        </select>
    </label>
</form>
<?php if (!$years || !$terms || !$classes): ?><p class="mt-4 text-sm text-zinc-500">برای این فیلترها نمره یا آرشیوی وجود ندارد.</p><?php endif; ?>
<?php ze_admin_card_end(); ?>

<?php if ($selectedClassId && $selectedTermId): ?>
    <div class="mt-4">
        <?php ze_admin_card_start($displayTitle !== '' ? $displayTitle : 'وضعیت رتبه‌بندی'); ?>
        <?php if ($displayMessage !== ''): ?>
            <?= ze_admin_alert($displayMessage, 'warning') ?>
        <?php else: ?>
            <?php class_toppers_render_staff_table($displayRows, $displayTitle === 'رتبه‌بندی موقت میان‌ترم' ? 'نمره میان‌ترم از ۴۰' : 'نمره نهایی از ۱۰۰'); ?>
        <?php endif; ?>
        <?php ze_admin_card_end(); ?>
    </div>
<?php endif; ?>
<?php ze_admin_layout_end(); ?>
