<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/student_avatar.php';
require_role(['parent']);

$settings = get_settings();
$appName  = $settings['app_name'] ?? 'آموزشگاه زبان';
$user     = current_user();

$childId = (int)($_GET['child_id'] ?? 0);

// چک امنیتی: این فرزند واقعاً متعلق به همین ولی است؟
$stmt = $pdo->prepare("
    SELECT s.* FROM student_parent sp JOIN students s ON s.id = sp.student_id
    WHERE sp.parent_user_id=? AND sp.student_id=?
");
$stmt->execute([$user['id'], $childId]);
$child = $stmt->fetch();
if (!$child) {
    redirect('parent/dashboard.php');
}

$statusLabels = [
    'present' => ['حاضر', 'green'],
    'absent'  => ['غایب', 'red'],
    'excused' => ['غیبت موجه', 'amber'],
    'late'    => ['تأخیر', 'orange'],
];

$stmt = $pdo->prepare("
    SELECT a.*, cs.session_date, cs.book_id, c.name AS class_name, bk.title AS book_title
    FROM attendance a
    JOIN class_sessions cs ON cs.id = a.session_id
    JOIN classes c ON c.id = cs.class_id
    LEFT JOIN books bk ON bk.id = cs.book_id
    WHERE a.student_id = ?
    ORDER BY cs.session_date DESC
    LIMIT 60
");
$stmt->execute([$childId]);
$records = $stmt->fetchAll();

$counts = ['present'=>0,'absent'=>0,'excused'=>0,'late'=>0];
foreach ($records as $r) { $counts[$r['status']]++; }
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" class="<?= html_theme_class() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>حضور و غیاب | <?= e($appName) ?></title>
    <link rel="manifest" href="<?= BASE_URL ?>/manifest.php">
    <link href="../assets/css/style.css" rel="stylesheet">
    <script src="../assets/js/tailwind.js"></script>
    <script>tailwind.config = { darkMode: 'class' };</script>
</head>
<body class="bg-zinc-100 dark:bg-zinc-950">
    <div class="max-w-md mx-auto min-h-screen bg-white dark:bg-zinc-900 pb-10">

        <header class="bg-zinc-900 dark:bg-zinc-950 px-5 pt-12 pb-5 flex items-center gap-3 sticky top-0 z-10">
            <a href="dashboard.php?child_id=<?= $childId ?>" class="text-zinc-400">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
            </a>
            <div class="flex-1">
                <h1 class="text-white text-sm font-medium"><?= student_identity_html($child['avatar'] ?? null, $child['full_name'], 'sm') ?></h1>
                <p class="text-zinc-400 text-[11px]">حضور و غیاب</p>
            </div>
        </header>

        <?= get_parent_high_debt_banner_html($pdo, $user) ?>

        <!-- خلاصه آماری -->
        <div class="px-5 pt-5">
            <div class="grid grid-cols-4 gap-2">
                <div class="text-center bg-green-50 dark:bg-green-900/20 rounded-xl py-3">
                    <div class="text-sm font-bold text-green-600 dark:text-green-400"><?= $counts['present'] ?></div>
                    <div class="text-[10px] text-zinc-500 dark:text-zinc-400">حاضر</div>
                </div>
                <div class="text-center bg-red-50 dark:bg-red-900/20 rounded-xl py-3">
                    <div class="text-sm font-bold text-red-600 dark:text-red-400"><?= $counts['absent'] ?></div>
                    <div class="text-[10px] text-zinc-500 dark:text-zinc-400">غایب</div>
                </div>
                <div class="text-center bg-amber-50 dark:bg-amber-900/20 rounded-xl py-3">
                    <div class="text-sm font-bold text-amber-600 dark:text-amber-400"><?= $counts['excused'] ?></div>
                    <div class="text-[10px] text-zinc-500 dark:text-zinc-400">موجه</div>
                </div>
                <div class="text-center bg-orange-50 dark:bg-orange-900/20 rounded-xl py-3">
                    <div class="text-sm font-bold text-orange-600 dark:text-orange-400"><?= $counts['late'] ?></div>
                    <div class="text-[10px] text-zinc-500 dark:text-zinc-400">تأخیر</div>
                </div>
            </div>
        </div>

        <!-- تاریخچه -->
        <div class="px-5 py-5 space-y-2">
            <?php foreach ($records as $r):
                [$label, $color] = $statusLabels[$r['status']];
            ?>
            <div class="flex items-center justify-between bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-3">
                <div>
                    <p class="text-sm text-zinc-800 dark:text-zinc-200"><?= e($r['class_name']) ?></p>
                    <p class="text-sm text-zinc-800 dark:text-zinc-200">کتاب : <?= e($r['book_title']) ?></p>
                    <p class="text-[11px] text-zinc-400"><?= e(gregorianToJalali($r['session_date'])) ?></p>
                </div>
                <div class="flex items-center gap-2">
                    <?php if ($r['status']==='late' && $r['late_minutes']>0): ?>
                    <span class="text-[11px] text-zinc-400"><?= (int)$r['late_minutes'] ?> دقیقه</span>
                    <?php endif; ?>
                    <span class="text-[11px] px-2.5 py-1 rounded-full bg-<?= $color ?>-50 dark:bg-<?= $color ?>-900/20 text-<?= $color ?>-600 dark:text-<?= $color ?>-400">
                        <?= e($label) ?>
                    </span>
                </div>
            </div>
            <?php endforeach; ?>
            <?php if (!$records): ?>
                <p class="text-sm text-zinc-400 text-center py-10">هنوز رکوردی ثبت نشده است.</p>
            <?php endif; ?>
        </div>
    </div>
    <?= theme_toggle_script() ?>
    <script src="../assets/js/date-picker.js?v=1.4"></script>

</body>
</html>