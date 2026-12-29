<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/student_avatar.php';
require_role(['admin']);

$settings = get_settings();
$appName  = $settings['app_name'] ?? 'آموزشگاه زبان';

$ratingLabels = ['excellent'=>'عالی','good'=>'خوب','average'=>'متوسط','weak'=>'ضعیف'];
$ratingColors = ['excellent'=>'green','good'=>'blue','average'=>'amber','weak'=>'red'];

$q = trim($_GET['q'] ?? '');
$selectedStudentId = (int)($_GET['student_id'] ?? 0);

$searchResults = [];
if ($q !== '') {
    $stmt = $pdo->prepare("SELECT * FROM students WHERE is_active=1 AND full_name LIKE ? ORDER BY full_name LIMIT 15");
    $stmt->execute(["%$q%"]);
    $searchResults = $stmt->fetchAll();
}

$student = null; $scores = []; $attendanceSummary = []; $evaluations = [];
if ($selectedStudentId) {
    $stmt = $pdo->prepare("SELECT * FROM students WHERE id=?");
    $stmt->execute([$selectedStudentId]);
    $student = $stmt->fetch();

    if ($student) {
        $stmt = $pdo->prepare("
            SELECT ts.*, c.name AS class_name, t.title AS term_title
            FROM term_scores ts
            JOIN classes c ON c.id = ts.class_id
            JOIN terms t ON t.id = ts.term_id
            WHERE ts.student_id = ?
            ORDER BY ts.updated_at DESC
        ");
        $stmt->execute([$selectedStudentId]);
        $scores = $stmt->fetchAll();

        $stmt = $pdo->prepare("
            SELECT status, COUNT(*) AS cnt FROM attendance WHERE student_id=? GROUP BY status
        ");
        $stmt->execute([$selectedStudentId]);
        foreach ($stmt->fetchAll() as $row) {
            $attendanceSummary[$row['status']] = (int)$row['cnt'];
        }

        $stmt = $pdo->prepare("
            SELECT de.rating, cs.session_date, c.name AS class_name
            FROM daily_evaluations de
            JOIN class_sessions cs ON cs.id = de.session_id
            JOIN classes c ON c.id = cs.class_id
            WHERE de.student_id = ?
            ORDER BY cs.session_date DESC LIMIT 10
        ");
        $stmt->execute([$selectedStudentId]);
        $evaluations = $stmt->fetchAll();
    }
}
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" class="<?= html_theme_class() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>گزارش‌ها | <?= e($appName) ?></title>
    <link rel="manifest" href="<?= BASE_URL ?>/manifest.php">
    <link href="../assets/css/style.css" rel="stylesheet">
    <link href="../assets/css/admin-desktop-scale.css?v=<?= (int)filemtime(__DIR__ . '/../assets/css/admin-desktop-scale.css') ?>" rel="stylesheet">
    <script src="../assets/js/tailwind.js"></script>
    <script>tailwind.config = { darkMode: 'class' };</script>
</head>
<body class="bg-zinc-100 dark:bg-zinc-950">
    <div class="max-w-md mx-auto min-h-screen bg-white dark:bg-zinc-900 pb-10">

        <header class="bg-zinc-900 dark:bg-zinc-950 px-5 pt-12 pb-5 flex items-center gap-3 sticky top-0 z-10">
            <a href="dashboard.php" class="text-zinc-400">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
            </a>
            <h1 class="text-white text-base font-medium flex-1">گزارش کارنامه</h1>
        </header>

        <div class="px-5 pt-5">
            <form method="GET" class="relative">
                <input type="text" name="q" value="<?= e($q) ?>" placeholder="جستجوی نام دانش‌آموز..."
                    class="w-full bg-zinc-100 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl pr-10 pl-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                <svg class="w-4 h-4 text-zinc-400 absolute right-3 top-1/2 -translate-y-1/2" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/></svg>
            </form>

            <?php if ($searchResults && !$student): ?>
            <div class="mt-3 space-y-2">
                <?php foreach ($searchResults as $s): ?>
                <a href="?q=<?= urlencode($q) ?>&student_id=<?= $s['id'] ?>" class="block bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-3 text-sm text-zinc-800 dark:text-zinc-200">
                    <?= student_identity_html($s['avatar'] ?? null, $s['full_name'], 'sm') ?>
                </a>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </div>

        <?php if ($student): ?>
        <div class="px-5 py-5">
            <div class="bg-gradient-to-br from-zinc-900 to-zinc-800 dark:from-zinc-800 dark:to-zinc-900 rounded-2xl p-5 mb-5">
                <h2 class="text-white text-base font-medium"><?= student_identity_html($student['avatar'] ?? null, $student['full_name'], 'sm') ?></h2>
                <p class="text-zinc-400 text-xs mt-1">کارنامه و وضعیت کلی</p>
            </div>

            <!-- خلاصه حضور غیاب -->
            <h3 class="text-xs font-medium text-zinc-500 dark:text-zinc-400 mb-2">خلاصه حضور و غیاب</h3>
            <div class="grid grid-cols-4 gap-2 mb-5">
                <div class="text-center bg-green-50 dark:bg-green-900/20 rounded-xl py-3">
                    <div class="text-sm font-bold text-green-600 dark:text-green-400"><?= $attendanceSummary['present'] ?? 0 ?></div>
                    <div class="text-[10px] text-zinc-500 dark:text-zinc-400">حاضر</div>
                </div>
                <div class="text-center bg-red-50 dark:bg-red-900/20 rounded-xl py-3">
                    <div class="text-sm font-bold text-red-600 dark:text-red-400"><?= $attendanceSummary['absent'] ?? 0 ?></div>
                    <div class="text-[10px] text-zinc-500 dark:text-zinc-400">غایب</div>
                </div>
                <div class="text-center bg-amber-50 dark:bg-amber-900/20 rounded-xl py-3">
                    <div class="text-sm font-bold text-amber-600 dark:text-amber-400"><?= $attendanceSummary['excused'] ?? 0 ?></div>
                    <div class="text-[10px] text-zinc-500 dark:text-zinc-400">موجه</div>
                </div>
                <div class="text-center bg-orange-50 dark:bg-orange-900/20 rounded-xl py-3">
                    <div class="text-sm font-bold text-orange-600 dark:text-orange-400"><?= $attendanceSummary['late'] ?? 0 ?></div>
                    <div class="text-[10px] text-zinc-500 dark:text-zinc-400">تأخیر</div>
                </div>
            </div>

            <!-- نمرات رسمی هر ترم -->
            <h3 class="text-xs font-medium text-zinc-500 dark:text-zinc-400 mb-2">نمرات رسمی</h3>
            <div class="space-y-2 mb-5">
                <?php foreach ($scores as $sc): ?>
                <div class="bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl p-4">
                    <div class="flex items-center justify-between mb-2">
                        <span class="text-sm text-zinc-800 dark:text-zinc-200"><?= e($sc['class_name']) ?></span>
                        <span class="text-[10px] text-zinc-400"><?= e($sc['term_title']) ?></span>
                    </div>
                    <div class="grid grid-cols-4 gap-2 text-center">
                        <div>
                            <div class="text-xs font-bold text-zinc-700 dark:text-zinc-300"><?= $sc['midterm_score'] ?? '—' ?></div>
                            <div class="text-[9px] text-zinc-400">میان‌ترم</div>
                        </div>
                        <div>
                            <div class="text-xs font-bold text-zinc-700 dark:text-zinc-300"><?= $sc['final_score'] ?? '—' ?></div>
                            <div class="text-[9px] text-zinc-400">پایان‌ترم</div>
                        </div>
                        <div>
                            <div class="text-xs font-bold text-zinc-700 dark:text-zinc-300"><?= $sc['class_activity_score'] ?? '—' ?></div>
                            <div class="text-[9px] text-zinc-400">کلاسی</div>
                        </div>
                        <div>
                            <div class="text-xs font-bold text-blue-500"><?= $sc['total_score'] ?? '—' ?></div>
                            <div class="text-[9px] text-zinc-400">نهایی</div>
                        </div>
                    </div>
                </div>
                <?php endforeach; ?>
                <?php if (!$scores): ?>
                    <p class="text-xs text-zinc-400 text-center py-3">نمره‌ای ثبت نشده.</p>
                <?php endif; ?>
            </div>

            <!-- ارزشیابی‌های اخیر -->
            <h3 class="text-xs font-medium text-zinc-500 dark:text-zinc-400 mb-2">ارزشیابی روزانه (اخیر)</h3>
            <div class="space-y-2">
                <?php foreach ($evaluations as $ev): ?>
                <div class="flex items-center justify-between bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5">
                    <span class="text-[11px] text-zinc-500 dark:text-zinc-400"><?= e(gregorianToJalali($ev['class_name'])) ?> · <?= e(gregorianToJalali($ev['session_date'])) ?></span>
                    <span class="text-[11px] px-2.5 py-1 rounded-full bg-<?= $ratingColors[$ev['rating']] ?>-50 dark:bg-<?= $ratingColors[$ev['rating']] ?>-900/20 text-<?= $ratingColors[$ev['rating']] ?>-600 dark:text-<?= $ratingColors[$ev['rating']] ?>-400">
                        <?= e($ratingLabels[$ev['rating']]) ?>
                    </span>
                </div>
                <?php endforeach; ?>
                <?php if (!$evaluations): ?>
                    <p class="text-xs text-zinc-400 text-center py-3">ارزشیابی ثبت نشده.</p>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>
    </div>
    <script src="../assets/js/date-picker.js?v=1.4"></script>

    <?= theme_toggle_script() ?>
</body>
</html>