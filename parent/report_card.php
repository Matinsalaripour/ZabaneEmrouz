<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/ui.php';
require_role(['parent']);

$settings = get_settings();
$appName  = $settings['app_name'] ?? 'آموزشگاه زبان';
$user     = current_user();

$about = $pdo->query("SELECT * FROM about_us ORDER BY id LIMIT 1")->fetch() ?: [];
$sett_logo = $pdo->query("SELECT app_logo FROM app_settings")->fetch() ?: '';
$childId = (int)($_GET['child_id'] ?? 0);

$stmt = $pdo->prepare("
    SELECT s.* FROM student_parent sp JOIN students s ON s.id = sp.student_id
    WHERE sp.parent_user_id=? AND sp.student_id=?
");
$stmt->execute([$user['id'], $childId]);
$child = $stmt->fetch();
if (!$child) {
    redirect('parent/dashboard.php');
}

// لیست ترم‌هایی که این دانش‌آموز نمره دارد
$stmt = $pdo->prepare("
    SELECT DISTINCT t.id, t.title
    FROM term_scores ts JOIN terms t ON t.id = ts.term_id
    WHERE ts.student_id = ?
    ORDER BY t.id DESC
");
$stmt->execute([$childId]);
$termsAvailable = $stmt->fetchAll();

if (!$termsAvailable) {
    $termId = 0;
    $bookId = 0;
} else {
    $termId = (int)($_GET['term_id'] ?? $termsAvailable[0]['id']);
    if (!in_array($termId, array_column($termsAvailable, 'id'))) {
        $termId = $termsAvailable[0]['id'];
    }

    $stmt = $pdo->prepare("
    SELECT DISTINCT ts.book_id, ts.book_title_snapshot
    FROM term_scores ts
    WHERE ts.student_id = ? AND ts.term_id = ? AND ts.book_id IS NOT NULL
");
$stmt->execute([$childId, $termId]);
$booksAvailable = $stmt->fetchAll();
$bookId = (int)($_GET['book_id'] ?? ($booksAvailable[0]['book_id'] ?? 0));
if ($booksAvailable && !in_array($bookId, array_column($booksAvailable, 'book_id'))) {
    $bookId = $booksAvailable[0]['book_id'];
}
}

// بررسی تکمیل نظرسنجی این ترم
if ($termId && empty($_GET['skip_survey'])) {
    $stmt = $pdo->prepare("SELECT id FROM survey_submissions WHERE student_id=? AND term_id=?");
    $stmt->execute([$childId, $termId]);
    if (!$stmt->fetch()) {
        redirect('parent/survey.php?child_id=' . $childId . '&term_id=' . $termId);
    }
}

// نمره‌های فیلتر شده بر اساس ترم و کتاب
$scores = [];
$headerInfo = null;
if ($termId && $bookId) {
    $stmt = $pdo->prepare("
        SELECT ts.* FROM term_scores ts
        WHERE ts.student_id = ? AND ts.term_id = ? AND ts.book_id = ?
    ");
    $stmt->execute([$childId, $termId, $bookId]);
    $scores = $stmt->fetchAll();
    $headerInfo = $scores[0] ?? null;
} elseif ($termId) {
    // اگر کتاب انتخاب نشده، همه نمره‌های ترم را نشان بده
    $stmt = $pdo->prepare("
        SELECT ts.*
        FROM term_scores ts
        WHERE ts.student_id = ? AND ts.term_id = ?
    ");
    $stmt->execute([$childId, $termId]);
    $scores = $stmt->fetchAll();
    $headerInfo = $scores[0] ?? null;
}

// حضور و غیاب این ترم (و اگر کتاب انتخاب شده، فقط جلسات همان کتاب)
// توجه: classes.term_id وضعیت *فعلی* کلاس را نشان می‌دهد، نه کتاب/ترمی که دانش‌آموز
// در آن زمان می‌خوانده (کلاس ممکن است بعداً به کتاب/ترم بعدی رفته باشد). به همین دلیل
// معیار قابل‌اعتماد برای تطبیق تاریخی، book_id جلسه است (که در term_scores هم برای
// همین منظور ذخیره شده)، نه term_id فعلی کلاس.
$counts = ['present'=>0,'absent'=>0,'excused'=>0,'late'=>0];
$totalSessions = 0;
if ($termId) {
    if ($bookId) {
        // یک کتاب مشخص انتخاب شده: فقط جلسات همان کتاب
        $stmt = $pdo->prepare("
            SELECT a.status, COUNT(*) c
            FROM attendance a
            JOIN class_sessions cs ON cs.id = a.session_id
            WHERE a.student_id = ? AND cs.book_id = ?
            GROUP BY a.status
        ");
        $stmt->execute([$childId, $bookId]);
    } else {
        // کتابی انتخاب نشده: همه‌ی کتاب‌های این ترم برای این دانش‌آموز را از term_scores بگیر
        // و حضور و غیاب جلسات مربوط به همان کتاب‌ها را جمع بزن
        $stmt = $pdo->prepare("
            SELECT DISTINCT book_id FROM term_scores
            WHERE student_id = ? AND term_id = ? AND book_id IS NOT NULL
        ");
        $stmt->execute([$childId, $termId]);
        $termBookIds = array_column($stmt->fetchAll(), 'book_id');

        if ($termBookIds) {
            $placeholders = implode(',', array_fill(0, count($termBookIds), '?'));
            $stmt = $pdo->prepare("
                SELECT a.status, COUNT(*) c
                FROM attendance a
                JOIN class_sessions cs ON cs.id = a.session_id
                WHERE a.student_id = ? AND cs.book_id IN ($placeholders)
                GROUP BY a.status
            ");
            $stmt->execute(array_merge([$childId], $termBookIds));
        } else {
            $stmt = null;
        }
    }
    if ($stmt) {
        foreach ($stmt->fetchAll() as $row) { $counts[$row['status']] = (int)$row['c']; }
        $totalSessions = array_sum($counts);
    }
}
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" class="<?= html_theme_class() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>کارنامه | <?= e($appName) ?></title>
    <link rel="manifest" href="<?= BASE_URL ?>/manifest.php">
    <link href="../assets/css/style.css" rel="stylesheet">
    <script src="../assets/js/tailwind.js"></script>
    <script>tailwind.config = { darkMode: 'class' };</script>
    <style>
        .report-container {
            max-width: 860px;
        }
        .report-sheet {
            border: 1px solid #d4dbe7;
            border-radius: 20px;
            background: #fff;
            box-shadow: 0 16px 40px rgba(15, 23, 42, .08);
        }
        .report-meta {
            padding: 16px;
            border: 1px solid #e2e8f0;
            border-radius: 14px;
            background: #f8fafc;
        }
        .report-section-title {
            color: #1e3a8a;
            font-weight: 700;
        }
        @media print {
            @page { size: A4 portrait; margin: 10mm; }
            .no-print { display: none !important; }
            html, body { background: #fff !important; }
            body {
                margin: 0 !important;
                -webkit-print-color-adjust: exact;
                print-color-adjust: exact;
            }
            .report-container {
                width: 100% !important;
                max-width: none !important;
                min-height: 0 !important;
                margin: 0 !important;
                padding: 0 !important;
                box-shadow: none !important;
            }
            .report-sheet {
                min-height: 0 !important;
                margin: 0 !important;
                padding: 9mm !important;
                border: 2px double #1e3a8a !important;
                border-radius: 0 !important;
                box-shadow: none !important;
                color: #18181b !important;
                background: #fff !important;
            }
            .report-sheet h2,
            .report-sheet h3,
            .report-sheet p,
            .report-sheet td,
            .report-sheet th {
                color: #18181b !important;
            }
            .report-sheet .report-section-title {
                color: #1e3a8a !important;
            }
            .report-meta {
                border-color: #cbd5e1 !important;
                background: #f8fafc !important;
                break-inside: avoid;
            }
            .report-sheet table,
            .report-sheet .attendance-summary,
            .report-sheet .report-footer {
                break-inside: avoid;
            }
            .report-sheet img {
                print-color-adjust: exact;
            }
        }
    </style>
</head>
<body class="bg-zinc-100 dark:bg-zinc-950">
    <div class="report-container mx-auto min-h-screen bg-white dark:bg-zinc-900 pb-10">

        <header class="no-print bg-zinc-900 dark:bg-zinc-950 px-5 pt-12 pb-5 flex items-center gap-3 sticky top-0 z-10">
            <a href="dashboard.php?child_id=<?= $childId ?>" class="text-zinc-400">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
            </a>
            <h1 class="text-white text-base font-medium flex-1">کارنامه دیجیتال</h1>
            <button onclick="window.print()" class="w-9 h-9 rounded-full bg-zinc-800 flex items-center justify-center text-zinc-400">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4H7v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z"/></svg>
            </button>
        </header>

        <div class="no-print"><?= get_parent_high_debt_banner_html($pdo, $user) ?></div>

        <!-- فیلترهای ترم و کتاب -->
        <?php if ($termsAvailable): ?>
        <div class="no-print px-5 pt-4 space-y-3">
            <form method="GET" id="filterForm">
                <input type="hidden" name="child_id" value="<?= $childId ?>">
                
                <!-- انتخاب ترم -->
                <?php if (count($termsAvailable) > 1): ?>
                <div>
                    <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1">انتخاب ترم</label>
                    <select name="term_id" onchange="document.getElementById('filterForm').submit()"
                        class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                        <?php foreach ($termsAvailable as $t): ?>
                        <option value="<?= $t['id'] ?>" <?= $t['id']==$termId?'selected':'' ?>><?= e($t['title']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php endif; ?>

                <!-- انتخاب کتاب -->
                <?php if ($termId && isset($booksAvailable) && count($booksAvailable) > 0): ?>
                <div>
                    <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1">انتخاب کتاب</label>
                    <select name="book_id" onchange="document.getElementById('filterForm').submit()"
                        class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                       
                        <?php foreach ($booksAvailable as $b): ?>
                        <option value="<?= $b['book_id'] ?>" <?= $b['book_id']==$bookId?'selected':'' ?>><?= e($b['book_title_snapshot']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php endif; ?>
            </form>
        </div>
        <?php endif; ?>

        <?php if (!$termId): ?>
        <p class="text-center text-sm text-zinc-400 py-16 px-5">هنوز نمره‌ای برای این دانش‌آموز ثبت نشده است.</p>
        <?php else: ?>

        <div class="report-sheet m-4 p-5 sm:m-6 sm:p-8">
            <!-- سربرگ کارنامه با لوگو -->
            <div class="text-center mb-6 pb-4 border-b-2 border-zinc-800 dark:border-zinc-200">
                <?php if (!empty($sett_logo['app_logo'])): ?>
                <img src="../<?= e($sett_logo['app_logo']) ?>" class="w-16 h-16 object-contain mx-auto mb-2">
                <?php endif; ?>
                <h2 class="text-lg font-bold text-zinc-900 dark:text-white"><?= e($about['institute_name'] ?? $appName) ?></h2>
                <?php if (!empty($about['address'])): ?>
                <p class="text-[11px] text-zinc-500 dark:text-zinc-400 mt-1"><?= e($about['address']) ?></p>
                <?php endif; ?>
                <p class="text-xs text-zinc-500 dark:text-zinc-400 mt-1">کارنامه دیجیتال دانش‌آموز</p>
            </div>

            <!-- اطلاعات دانش‌آموز -->
            <div class="grid grid-cols-2 gap-3 mb-6 text-sm report-meta">
                <div class="flex items-center gap-3">
                    <div class="w-14 h-[4.5rem] shrink-0 overflow-hidden rounded-lg border border-zinc-200 bg-white">
                        <?php if (!empty($child['avatar'])): ?>
                        <img src="../assets/avatars/students/<?= e($child['avatar']) ?>" alt="عکس <?= e($child['full_name']) ?>" class="w-full h-full object-cover">
                        <?php else: ?>
                        <div class="w-full h-full flex items-center justify-center bg-blue-50 text-lg font-bold text-blue-800"><?= e(mb_substr($child['full_name'], 0, 1)) ?></div>
                        <?php endif; ?>
                    </div>
                    <div>
                        <p class="text-[10px] text-zinc-400">نام دانش‌آموز</p>
                        <p class="text-zinc-800 dark:text-zinc-200 font-medium"><?= e($child['full_name']) ?></p>
                    </div>
                </div>
                <div>
                    <p class="text-[10px] text-zinc-400">ترم</p>
                    <p class="text-zinc-800 dark:text-zinc-200 font-medium"><?= e($headerInfo['term_title_snapshot'] ?? '—') ?></p>
                </div>
                <div>
                    <p class="text-[10px] text-zinc-400">کلاس این ترم</p>
                    <p class="text-zinc-800 dark:text-zinc-200 font-medium"><?= e($headerInfo['class_name_snapshot'] ?? '—') ?></p>
                </div>
                <div>
                    <p class="text-[10px] text-zinc-400">استاد</p>
                    <p class="text-zinc-800 dark:text-zinc-200 font-medium"><?= e($headerInfo['teacher_name_snapshot'] ?? '—') ?></p>
                </div>
                <div>
                    <p class="text-[10px] text-zinc-400">کتاب این ترم</p>
                    <p class="text-zinc-800 dark:text-zinc-200 font-medium"><?= e($headerInfo['book_title_snapshot'] ?? '—') ?></p>
                </div>
                <div>
                    <p class="text-[10px] text-zinc-400">درصد حضور این ترم</p>
                    <p class="text-zinc-800 dark:text-zinc-200 font-medium">
                        <?= $totalSessions > 0 ? round(($counts['present']/$totalSessions)*100) . '%' : '—' ?>
                    </p>
                </div>
            </div>

            <!-- نمرات این ترم -->
            <h3 class="report-section-title text-xs mb-2">نمرات</h3>
            <table class="w-full text-xs border-collapse mb-6">
                <thead>
                    <tr class="bg-zinc-50 dark:bg-zinc-800">
                       
                        <th class="py-2 px-2 border border-zinc-200 dark:border-zinc-700">میان‌ترم</th>
                        <th class="py-2 px-2 border border-zinc-200 dark:border-zinc-700">پایان‌ترم</th>
                        <th class="py-2 px-2 border border-zinc-200 dark:border-zinc-700">کلاسی</th>
                        <th class="py-2 px-2 border border-zinc-200 dark:border-zinc-700">نهایی</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($scores as $sc): ?>
                    <tr>
                        
                        <td class="py-2 px-2 border border-zinc-200 dark:border-zinc-700 text-center"><?= $sc['midterm_score'] ?? '—' ?></td>
                        <td class="py-2 px-2 border border-zinc-200 dark:border-zinc-700 text-center"><?= $sc['final_score'] ?? '—' ?></td>
                        <td class="py-2 px-2 border border-zinc-200 dark:border-zinc-700 text-center"><?= $sc['class_activity_score'] ?? '—' ?></td>
                        <td class="py-2 px-2 border border-zinc-200 dark:border-zinc-700 text-center font-bold text-blue-500"><?= $sc['total_score'] ?? '—' ?></td>
                    </tr>
                    <?php endforeach; ?>
                    <?php if (!$scores): ?>
                    <tr><td colspan="5" class="py-4 text-center text-zinc-400 border border-zinc-200 dark:border-zinc-700">نمره‌ای برای این فیلتر ثبت نشده</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>

            <!-- حضور و غیاب -->
            <h3 class="report-section-title text-xs mb-2">حضور و غیاب <?= $bookId ? '(این کتاب)' : '(این ترم)' ?></h3>
            <div class="grid grid-cols-4 gap-2 attendance-summary">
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

            <?php $sch = ui_school_info($pdo); ?>
            <!-- پایین کارنامه: مشخصات آموزشگاه، نام مدیر و مهر -->
            <div class="report-footer mt-8 pt-4 border-t border-zinc-300 dark:border-zinc-700">
                <div class="flex items-center justify-between gap-3">
                    <div class="text-[11px] leading-6 text-zinc-600 dark:text-zinc-300 flex-1">
                        <p class="font-bold text-sm text-zinc-900 dark:text-white"><?= e($sch['institute_name'] ?? $appName) ?></p>
                        <?php if (!empty($sch['address'])): ?><p>آدرس: <?= e($sch['address']) ?></p><?php endif; ?>
                        <?php if (!empty($sch['phone'])): ?><p>تلفن: <span dir="ltr" style="unicode-bidi:isolate"><?= e(ui_fmt_phone($sch['phone'])) ?></span></p><?php endif; ?>
                        <?php if (!empty($sch['website'])): ?><p>سایت: <span dir="ltr" style="unicode-bidi:isolate"><?= e(ui_short_url($sch['website'])) ?></span></p><?php endif; ?>
                        <?php if (!empty($sch['instagram'])): ?><p>اینستاگرام: <span dir="ltr" style="unicode-bidi:isolate"><?= e(ui_short_url($sch['instagram'])) ?></span></p><?php endif; ?>
                    </div>
                    <div class="text-center shrink-0">
                        <p class="text-[10px] text-zinc-400">مدیر آموزشگاه</p>
                        <p class="text-xs font-bold text-zinc-900 dark:text-white mb-1"><?= e($sch['manager_name'] ?? '') ?></p>
                        <img src="../assets/images/school_stamp.png" alt="مهر آموزشگاه" class="w-24 h-24 object-contain mx-auto" style="mix-blend-mode:multiply">
                    </div>
                </div>
            </div>

            <p class="text-[10px] text-zinc-400 text-center mt-4">تاریخ صدور: <?= gregorianToJalali(date('Y-m-d')) ?></p>
        </div>
        <?php endif; ?>
    </div>
    <?= theme_toggle_script() ?>
    <script src="../assets/js/date-picker.js?v=1.4"></script>
</body>
</html>
