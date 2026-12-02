<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/class_toppers.php';
require_role(['parent']);

$user = current_user();
$childrenStmt = $pdo->prepare("
    SELECT s.id, s.full_name
    FROM student_parent sp
    JOIN students s ON s.id = sp.student_id
    WHERE sp.parent_user_id = ? AND s.is_active = 1
    ORDER BY s.full_name
");
$childrenStmt->execute([(int)$user['id']]);
$children = $childrenStmt->fetchAll();
if (!$children) {
    redirect('parent/dashboard.php');
}

$childId = (int)($_GET['child_id'] ?? $children[0]['id']);
$child = null;
foreach ($children as $candidate) {
    if ((int)$candidate['id'] === $childId) {
        $child = $candidate;
        break;
    }
}
if (!$child) {
    redirect('parent/dashboard.php');
}

$options = class_toppers_parent_options($pdo, $childId);
$yearMap = [];
foreach ($options as $option) {
    $yearMap[(int)$option['academic_year_id']] = (string)$option['academic_year_title'];
}
uksort($yearMap, static fn(int $a, int $b): int => $b <=> $a);
$yearId = (int)($_GET['year_id'] ?? (array_key_first($yearMap) ?? 0));
if (!array_key_exists($yearId, $yearMap)) {
    $yearId = (int)(array_key_first($yearMap) ?? 0);
}

$termOptions = array_values(array_filter($options, static fn(array $option): bool => (int)$option['academic_year_id'] === $yearId));
$termMap = [];
foreach ($termOptions as $option) {
    $termMap[(int)$option['term_id']] = (string)$option['term_title'];
}
uksort($termMap, static fn(int $a, int $b): int => $b <=> $a);
$termId = (int)($_GET['term_id'] ?? (array_key_first($termMap) ?? 0));
if (!array_key_exists($termId, $termMap)) {
    $termId = (int)(array_key_first($termMap) ?? 0);
}

$classOptions = array_values(array_filter($termOptions, static fn(array $option): bool => (int)$option['term_id'] === $termId));
$classMap = [];
foreach ($classOptions as $option) {
    $classMap[(int)$option['class_id']] = (string)$option['class_name'];
}
$classId = (int)($_GET['class_id'] ?? (array_key_first($classMap) ?? 0));
if (!array_key_exists($classId, $classMap)) {
    $classId = (int)(array_key_first($classMap) ?? 0);
}

$message = '';
$stageNote = '';
$stageLabel = '';
$topRows = [];
$childRow = null;
$className = $classMap[$classId] ?? '';
$classStudentCount = 0;
if ($classId) {
    $countStmt = $pdo->prepare("
        SELECT COUNT(DISTINCT cs.student_id)
        FROM class_students cs
        JOIN students s ON s.id = cs.student_id
        WHERE cs.class_id = ? AND cs.is_active = 1 AND s.is_active = 1
    ");
    $countStmt->execute([$classId]);
    $classStudentCount = (int)$countStmt->fetchColumn();
}

if ($classId && $termId) {
    $finalLive = class_toppers_load_live($pdo, $classId, $termId, 'final');
    $finalStarted = class_toppers_final_started($pdo, $classId, $termId);
    $liveMidterm = !$finalLive['ok'] && !$finalStarted
        ? class_toppers_load_live($pdo, $classId, $termId, 'midterm')
        : ['ok' => false, 'message' => '', 'context' => null, 'rows' => []];
    $live = $finalLive['ok'] ? $finalLive : $liveMidterm;
    if ($live['ok']) {
        $classStudentCount = max($classStudentCount, count($live['rows']));
        $stageLabel = $finalLive['ok'] ? 'نهایی از ۱۰۰ · زنده' : 'میان‌ترم از ۴۰ · زنده';
        foreach ($live['rows'] as $row) {
            $isChild = (int)$row['student_id'] === $childId;
            if ((int)$row['rank'] <= 3) {
                $topRows[] = [
                    'student_id' => (int)$row['student_id'],
                    'name' => (string)$row['name'],
                    'rank' => (int)$row['rank'],
                    'medal' => $row['medal'],
                ] + ($isChild ? ['score' => (float)$row['score']] : []);
            }
            if ($isChild) {
                $childRow = [
                    'name' => (string)$row['name'],
                    'rank' => (int)$row['rank'],
                    'score' => (float)$row['score'],
                ];
            }
        }
        if (!$childRow) {
            $topRows = [];
            $message = 'رتبه‌ای برای فرزند شما در این کلاس و ترم در دسترس نیست.';
        } elseif (!$finalLive['ok']) {
            $stageNote = 'تا زمان تکمیل نمره نهایی، رتبه‌بندی موقت میان‌ترم نمایش داده می‌شود. ' . $finalLive['message'];
        }
    } else {
        $message = trim($finalLive['message'] . ' ' . $live['message']);
    }
} else {
    $message = 'برای فرزند شما هنوز رتبه‌بندی میان‌ترم یا نهایی‌ای برای نمایش وجود ندارد.';
}

ui_page_start('برترین‌های کلاس', 'dashboard.php?child_id=' . $childId, '../');
?>
<div class="px-5 py-5 space-y-4">
    <?php if ($children): ?>
        <form method="GET" class="space-y-3">
            <?php if (count($children) > 1): ?>
                <select name="child_id" onchange="this.form.submit()" class="<?= UI_INPUT ?>">
                    <?php foreach ($children as $candidate): ?>
                        <option value="<?= (int)$candidate['id'] ?>" <?= (int)$candidate['id'] === $childId ? 'selected' : '' ?>><?= e($candidate['full_name']) ?></option>
                    <?php endforeach; ?>
                </select>
            <?php else: ?>
                <input type="hidden" name="child_id" value="<?= $childId ?>">
            <?php endif; ?>
            <select name="year_id" onchange="this.form.submit()" class="<?= UI_INPUT ?>">
                <?php foreach ($yearMap as $id => $title): ?>
                    <option value="<?= (int)$id ?>" <?= $yearId === (int)$id ? 'selected' : '' ?>><?= e($title) ?></option>
                <?php endforeach; ?>
            </select>
            <select name="term_id" onchange="this.form.submit()" class="<?= UI_INPUT ?>">
                <?php foreach ($termMap as $id => $title): ?>
                    <option value="<?= (int)$id ?>" <?= $termId === (int)$id ? 'selected' : '' ?>><?= e($title) ?></option>
                <?php endforeach; ?>
            </select>
            <select name="class_id" onchange="this.form.submit()" class="<?= UI_INPUT ?>">
                <?php foreach ($classMap as $id => $title): ?>
                    <option value="<?= (int)$id ?>" <?= $classId === (int)$id ? 'selected' : '' ?>><?= e($title) ?></option>
                <?php endforeach; ?>
            </select>
        </form>
    <?php endif; ?>

    <?php if ($stageLabel !== ''): ?>
        <section class="rounded-2xl border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-800 p-4">
            <h2 class="text-sm font-bold text-zinc-900 dark:text-white"><?= e($child['full_name']) ?></h2>
            <p class="text-[11px] text-zinc-500 dark:text-zinc-400 mt-1"><?= e($className) ?> · <?= e($yearMap[$yearId] ?? '') ?> · <?= e($termMap[$termId] ?? '') ?> · <?= e($stageLabel) ?></p>
        </section>

        <section class="rounded-2xl border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-800 p-4">
            <h3 class="text-xs font-bold text-zinc-700 dark:text-zinc-200 mb-3">سه رتبه برتر کلاس از <?= ui_fa_digits((string)$classStudentCount) ?> دانش‌آموز</h3>
            <?php if ($topRows): ?>
                <div class="space-y-2">
                    <?php foreach ($topRows as $row): ?>
                        <?php $isChild = (int)$row['student_id'] === $childId; ?>
                        <div class="flex items-center gap-3 rounded-xl border border-zinc-200 dark:border-zinc-700 px-3 py-3">
                            <span class="text-xl"><?= e($row['medal'] ?? (CLASS_TOPPERS_MEDALS[(int)$row['rank']] ?? '')) ?></span>
                            <span class="text-xs text-zinc-500"><?= ui_fa_digits((string)$row['rank']) ?></span>
                            <span class="flex-1 text-sm text-zinc-800 dark:text-zinc-100" dir="auto">
                                <?= e((string)$row['name']) ?><?= $isChild ? ' <span class="text-[10px] text-blue-600">· فرزند شما</span>' : '' ?>
                            </span>
                            <?php if ($isChild): ?>
                                <span class="text-[10px] text-zinc-500">نمره</span>
                                <span class="text-xs font-bold text-zinc-900 dark:text-white"><?= e(class_toppers_format_score((float)$row['score'])) ?></span>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php else: ?>
                <p class="text-xs text-zinc-400">رتبه برتری برای نمایش وجود ندارد.</p>
            <?php endif; ?>
            <?php if ($stageNote !== ''): ?><p class="mt-3 text-[11px] leading-5 text-amber-600 dark:text-amber-400"><?= e($stageNote) ?></p><?php endif; ?>
        </section>

        <?php
        $childIsTopThree = false;
        foreach ($topRows as $row) {
            if ((int)$row['student_id'] === $childId) {
                $childIsTopThree = true;
                break;
            }
        }
        ?>
        <?php if ($childRow && !$childIsTopThree): ?>
            <section class="rounded-2xl border border-blue-200 dark:border-blue-900 bg-blue-50 dark:bg-blue-900/20 p-4">
                <h3 class="text-xs font-bold text-blue-800 dark:text-blue-200 mb-3">رتبه فرزند شما</h3>
                <div class="grid grid-cols-2 gap-3 text-xs">
                    <div><span class="text-zinc-500">نام</span><p class="mt-1 font-medium text-zinc-900 dark:text-white"><?= e((string)$childRow['name']) ?></p></div>
                    <div><span class="text-zinc-500">رتبه از کل کلاس</span><p class="mt-1 font-bold text-zinc-900 dark:text-white"><?= ui_fa_digits((string)$childRow['rank']) ?> از <?= ui_fa_digits((string)$classStudentCount) ?> نفر</p></div>
                    <div><span class="text-zinc-500">نمره</span><p class="mt-1 font-bold text-zinc-900 dark:text-white"><?= e(class_toppers_format_score((float)$childRow['score'])) ?></p></div>
                    <div><span class="text-zinc-500">مرحله</span><p class="mt-1 font-medium text-zinc-900 dark:text-white"><?= e($stageLabel) ?></p></div>
                </div>
            </section>
        <?php endif; ?>
    <?php elseif ($message !== ''): ?>
        <p class="rounded-2xl bg-amber-50 dark:bg-amber-900/20 px-4 py-4 text-xs leading-6 text-amber-700 dark:text-amber-300"><?= e($message) ?></p>
    <?php endif; ?>
</div>
<?php ui_page_end(); ?>
