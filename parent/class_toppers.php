<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/class_toppers.php';
require_once __DIR__ . '/../includes/student_avatar.php';
require_role(['parent']);

$user = current_user();
$childrenStmt = $pdo->prepare("
    SELECT s.id, s.full_name, s.avatar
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
            $topRows[] = [
                'student_id' => (int)$row['student_id'],
                'name' => (string)$row['name'],
                'avatar' => $row['avatar'] ?? null,
                'rank' => (int)$row['rank'],
                'medal' => $row['medal'],
                'score' => (float)$row['score'],
            ];
            if ($isChild) {
                $childRow = [
                    'name' => (string)$row['name'],
                    'avatar' => $row['avatar'] ?? null,
                    'rank' => (int)$row['rank'],
                    'score' => (float)$row['score'],
                ];
            }
        }
        if (!$childRow) {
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
            <h2 class="text-sm font-bold text-zinc-900 dark:text-white"><?= student_identity_html($child['avatar'] ?? null, $child['full_name'], 'sm') ?></h2>
            <p class="text-[11px] text-zinc-500 dark:text-zinc-400 mt-1"><?= e($className) ?> · <?= e($yearMap[$yearId] ?? '') ?> · <?= e($termMap[$termId] ?? '') ?> · <?= e($stageLabel) ?></p>
        </section>

        <?php if (!$childRow): ?><p class="rounded-xl bg-amber-50 px-4 py-3 text-xs text-amber-700 dark:bg-amber-900/20 dark:text-amber-300"><?= e($message) ?></p><?php endif; ?>
        <section class="rounded-2xl border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-800 p-4">
            <h3 class="text-xs font-bold text-zinc-700 dark:text-zinc-200 mb-3">رتبه‌بندی دانش‌آموزان کلاس (<?= ui_fa_digits((string)count($topRows)) ?> نفر)</h3>
            <?php if ($topRows): ?>
                <div class="space-y-2">
                    <?php foreach ($topRows as $row): ?>
                        <?php $isChild = (int)$row['student_id'] === $childId; ?>
                        <div class="flex items-center gap-3 rounded-xl border px-3 py-3 <?= $isChild ? 'border-violet-400 bg-violet-50/90 ring-1 ring-violet-300 dark:border-violet-500 dark:bg-violet-900/30' : 'border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-800' ?>">
                            <span class="text-xl"><?= e($row['medal'] ?? (CLASS_TOPPERS_MEDALS[(int)$row['rank']] ?? '')) ?></span>
                            <span class="w-7 text-center text-xs font-bold <?= $isChild ? 'text-violet-700 dark:text-violet-200' : 'text-zinc-500' ?>"><?= ui_fa_digits((string)$row['rank']) ?></span>
                            <span class="flex-1 text-sm text-zinc-800 dark:text-zinc-100" dir="auto">
                                <?= student_identity_html($row['avatar'] ?? null, (string)$row['name'], 'sm') ?>
                                <?php if ($isChild): ?><span class="mr-1 rounded-full bg-violet-200 px-2 py-0.5 text-[9px] font-medium text-violet-800 dark:bg-violet-800 dark:text-violet-100">فرزند شما</span><?php endif; ?>
                            </span>
                            <span class="text-[10px] text-zinc-500">نمره</span>
                            <span class="text-xs font-bold <?= $isChild ? 'text-violet-800 dark:text-violet-100' : 'text-zinc-900 dark:text-white' ?>"><?= e(class_toppers_format_score((float)$row['score'])) ?></span>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php else: ?>
                <p class="text-xs text-zinc-400">رتبه برتری برای نمایش وجود ندارد.</p>
            <?php endif; ?>
            <?php if ($stageNote !== ''): ?><p class="mt-3 text-[11px] leading-5 text-amber-600 dark:text-amber-400"><?= e($stageNote) ?></p><?php endif; ?>
        </section>

        <aside class="rounded-2xl border border-cyan-200/70 bg-gradient-to-br from-cyan-50/80 via-white/75 to-violet-100/70 p-4 text-xs leading-7 text-slate-700 shadow-lg shadow-violet-900/5 backdrop-blur-xl dark:border-cyan-800/60 dark:from-cyan-950/45 dark:via-zinc-900/70 dark:to-violet-950/50 dark:text-zinc-200">
            <p class="mb-1 font-bold text-violet-800 dark:text-violet-200">والدین گرامی؛</p>
            <p>لطفاً توجه داشته باشید که پایین بودن رتبه فرزندتان در این جدول، لزوماً به معنای ضعف درسی او نیست. ممکن است عملکرد فرزند شما بسیار خوب باشد، اما به دلیل کسب نمرات عالی توسط تعداد زیادی از هم‌کلاسی‌هایش، رتبه پایین‌تری در جدول داشته باشد.</p>
            <p class="mt-2">بنابراین، برای اطلاع دقیق از وضعیت تحصیلی، میزان پیشرفت و نقاط قوت و ضعف فرزندتان، لطفاً با معلم کلاس در ارتباط باشید.</p>
            <p class="mt-2 font-bold text-violet-800 dark:text-violet-200">هدف اصلی ما پیشرفت و یادگیری بهتر فرزندان شماست، نه صرفاً کسب رتبه بالاتر.</p>
        </aside>
    <?php elseif ($message !== ''): ?>
        <p class="rounded-2xl bg-amber-50 dark:bg-amber-900/20 px-4 py-4 text-xs leading-6 text-amber-700 dark:text-amber-300"><?= e($message) ?></p>
    <?php endif; ?>
</div>
<?php ui_page_end(); ?>
