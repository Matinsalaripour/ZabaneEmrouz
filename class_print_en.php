<?php
require_once __DIR__ . '/../config.php';
require_role(['admin', 'secretary']);

$settings = get_settings();
$appName  = $settings['app_name'] ?? 'آموزشگاه زبان';
$appLogo  = $settings['app_logo'] ?? null;

$classId = (int)($_GET['class_id'] ?? 0);
if ($classId <= 0) {
    redirect('admin/classes.php');
}

$classStmt = $pdo->prepare("
    SELECT c.*, t.title AS term_title, u.full_name AS teacher_name
    FROM classes c
    LEFT JOIN terms t ON t.id = c.term_id
    LEFT JOIN teachers tc ON tc.id = c.teacher_id
    LEFT JOIN users u ON u.id = tc.user_id
    WHERE c.id = ?
");
$classStmt->execute([$classId]);
$class = $classStmt->fetch();
if (!$class) {
    redirect('admin/classes.php');
}

// دانش‌آموزان فعالِ این کلاس، به همراه نام انگلیسی
$studentsStmt = $pdo->prepare("
    SELECT s.id, s.full_name, s.first_name_en, s.last_name_en
    FROM class_students cs
    JOIN students s ON s.id = cs.student_id
    WHERE cs.class_id = ? AND cs.is_active = 1
    ORDER BY s.full_name
");
$studentsStmt->execute([$classId]);
$students = $studentsStmt->fetchAll();

$missingEnCount = 0;
foreach ($students as $s) {
    if (!$s['first_name_en'] && !$s['last_name_en']) $missingEnCount++;
}

// همیشه حداقل ۱۶ ردیف نمایش داده می‌شود (مثل نمونه‌ی شما) تا برای
// دانش‌آموزانی که بعداً وارد کلاس می‌شوند هم جا باشد.
$totalRows = max(16, count($students));
// تعداد ستون‌های خالی برای علامت‌گذاری روزهای کلاس (مثل نمونه‌ی شما)
$blankColumns = 17;
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" class="<?= html_theme_class() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>لیست کلاسی <?= e($class['name']) ?> | <?= e($appName) ?></title>
    <link href="../assets/css/style.css" rel="stylesheet">
    <script src="../assets/js/tailwind.js"></script>
    <script>tailwind.config = { darkMode: 'class' };</script>
    <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:ital@1&display=swap" rel="stylesheet">
    <style>
        @page { size: A4 landscape; margin: 10mm; }
        @media print {
            .no-print { display: none !important; }
            body { background: #fff !important; }
            .print-sheet { box-shadow: none !important; margin: 0 !important; max-width: 100% !important; }
        }
        .roster-title { font-family: 'Playfair Display', serif; font-style: italic; }
        .roster-table th, .roster-table td { border: 1px solid #444; }
        .roster-table tr:nth-child(even) td { background: #e5e5e5; }
        .roster-table td.blank-col { width: 28px; }
    </style>
</head>
<body class="bg-zinc-100 dark:bg-zinc-950">
    <div class="max-w-md mx-auto min-h-screen bg-white dark:bg-zinc-900 pb-10 no-print">
        <header class="bg-zinc-900 dark:bg-zinc-950 px-5 pt-12 pb-5 flex items-center gap-3 sticky top-0 z-10">
            <a href="classes.php" class="text-zinc-400">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
            </a>
            <h1 class="text-white text-base font-medium flex-1">چاپ لیست انگلیسی</h1>
            <button onclick="window.print()" class="bg-blue-500 text-white text-xs rounded-lg px-3 py-2">چاپ / ذخیره PDF</button>
        </header>
        <?php if ($missingEnCount > 0): ?>
        <div class="mx-5 mt-4 bg-amber-50 dark:bg-amber-900/20 text-amber-700 dark:text-amber-400 text-xs rounded-xl px-4 py-3">
            <?= $missingEnCount ?> دانش‌آموز از این کلاس هنوز نام انگلیسی ثبت‌شده ندارند و در لیست خالی نمایش داده می‌شوند.
            برای تکمیل، به پروفایل هر دانش‌آموز در صفحه‌ی «دانش‌آموزان» مراجعه کنید.
        </div>
        <?php endif; ?>
        <p class="text-center text-[11px] text-zinc-400 px-5 mt-3">برای دریافت PDF، دکمه‌ی «چاپ» را بزنید و در پنجره‌ی چاپ مرورگر، گزینه‌ی «Save as PDF» و جهت کاغذ «Landscape» را انتخاب کنید.</p>
    </div>

    <!-- برگه‌ی چاپ -->
    <div class="print-sheet max-w-5xl mx-auto bg-white my-6 p-8 shadow" dir="ltr">
        <div class="flex items-start justify-between mb-4">
            <div style="width:120px;"></div>
            <div class="text-center flex-1">
                <h1 class="roster-title text-3xl text-zinc-800">Class List</h1>
            </div>
            <div style="width:120px;" class="flex justify-end">
                <?php if ($appLogo): ?>
                <img src="../<?= e($appLogo) ?>" alt="<?= e($appName) ?>" style="max-height:70px;">
                <?php endif; ?>
            </div>
        </div>

        <div class="flex items-center justify-between text-sm text-zinc-700 mb-3 px-2">
            <span>Level: <?= e($class['level']) ?: '……………………….' ?></span>
            <span>Teacher: <?= e($class['teacher_name'] ?: '……………………….') ?></span>
        </div>

        <table class="w-full roster-table border-collapse text-sm" style="border:1px solid #444;">
            <thead>
                <tr>
                    <th class="px-2 py-1.5 text-center" style="width:40px;">NO</th>
                    <th class="px-2 py-1.5 text-left" style="background:#d4d4d4;">Name</th>
                    <?php for ($i = 0; $i < $blankColumns; $i++): ?>
                    <th class="blank-col" style="background:#d4d4d4;"></th>
                    <?php endfor; ?>
                </tr>
            </thead>
            <tbody>
                <?php for ($i = 0; $i < $totalRows; $i++):
                    $s = $students[$i] ?? null;
                    $displayName = $s ? trim(($s['first_name_en'] ?: '') . ' ' . ($s['last_name_en'] ?: '')) : '';
                ?>
                <tr>
                    <td class="px-2 py-1.5 text-center"><?= $i + 1 ?></td>
                    <td class="px-2 py-1.5"><?= e($displayName) ?></td>
                    <?php for ($c = 0; $c < $blankColumns; $c++): ?>
                    <td class="blank-col">&nbsp;</td>
                    <?php endfor; ?>
                </tr>
                <?php endfor; ?>
            </tbody>
        </table>

        <p class="text-xs text-zinc-400 mt-4">Printed: <?= date('Y-m-d') ?> — Total students: <?= count($students) ?></p>
    </div>
</body>
</html>
