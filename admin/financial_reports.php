<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/student_avatar.php';
require_role(['admin']); // گزارش‌های مالی کامل فقط برای مدیر
require_once __DIR__ . '/../includes/Accounting.php';

$settings = get_settings();
$appName  = $settings['app_name'] ?? 'آموزشگاه زبان';
$acc      = new Accounting($pdo);

$reportType = $_GET['report'] ?? 'debtors';
$fromDate   = $_GET['from'] ?? date('Y-m-01');
$toDate     = $_GET['to'] ?? date('Y-m-d');
$classId    = (int)($_GET['class_id'] ?? 0);
$minDebt    = (int)($_GET['min_debt'] ?? 0);

$classes = $pdo->query("SELECT id, name FROM classes ORDER BY name")->fetchAll();

// =====================================================================
// ۱) گزارش بدهکاران (به تفکیک کلاس و کل آموزشگاه)، با امکان فیلتر بر
//    اساس حداقل مبلغ بدهی (مثلاً فقط دانش‌آموزانی که بیش از ۵۰۰٬۰۰۰
//    تومان بدهکارند) — طبق درخواست مدیریت.
// =====================================================================
$debtorsByClass = [];
$totalDebt = 0;
if ($reportType === 'debtors') {
    $stmt = $pdo->query("
        SELECT s.id AS student_id, s.full_name, s.avatar, s.national_code, c.id AS class_id, c.name AS class_name,
            u.full_name AS parent_name, u.father_phone, u.mother_phone
        FROM students s
        JOIN class_students cs ON cs.student_id = s.id AND cs.is_active = 1
        JOIN classes c ON c.id = cs.class_id
        LEFT JOIN student_parent sp ON sp.student_id = s.id
        LEFT JOIN users u ON u.id = sp.parent_user_id
        WHERE s.is_active = 1
        ORDER BY c.name, s.full_name
    ");
    foreach ($stmt->fetchAll() as $row) {
        $balance = $acc->getStudentBalance((int)$row['student_id']);
        if ($balance <= 0) continue;
        if ($minDebt > 0 && $balance < $minDebt) continue;
        $row['balance'] = $balance;
        $debtorsByClass[$row['class_name']][] = $row;
        $totalDebt += $balance;
    }
}

// =====================================================================
// ۲) درآمد بر اساس بازه‌ی زمانی (کل / به تفکیک کلاس / معلم)
// =====================================================================
$revenueByClass = [];
$revenueByTeacher = [];
$totalRevenue = 0;
if (in_array($reportType, ['revenue_class', 'revenue_teacher', 'pnl'], true)) {
    $stmt = $pdo->prepare("
        SELECT c.name AS class_name, u.full_name AS teacher_name, SUM(p.amount) AS total
        FROM payments p
        LEFT JOIN tuition_installments ti ON ti.id = p.installment_id
        LEFT JOIN tuitions t ON t.id = ti.tuition_id
        LEFT JOIN student_charges sc ON sc.id = p.charge_id
        LEFT JOIN classes c ON c.id = COALESCE(t.class_id, sc.class_id)
        LEFT JOIN teachers te ON te.id = c.teacher_id
        LEFT JOIN users u ON u.id = te.user_id
        WHERE DATE(p.paid_at) BETWEEN ? AND ?
        GROUP BY c.id, te.id
    ");
    $stmt->execute([$fromDate, $toDate]);
    foreach ($stmt->fetchAll() as $row) {
        $cName = $row['class_name'] ?: 'سایر (بدون کلاس)';
        $tName = $row['teacher_name'] ?: 'سایر';
        $revenueByClass[$cName] = ($revenueByClass[$cName] ?? 0) + (int)$row['total'];
        $revenueByTeacher[$tName] = ($revenueByTeacher[$tName] ?? 0) + (int)$row['total'];
        $totalRevenue += (int)$row['total'];
    }
}

// =====================================================================
// ۳) سود و زیان (P&L) — درآمد منهای هزینه‌های عملیاتی و حقوق
// =====================================================================
$totalExpenses = 0;
$totalSalaries = 0;
if ($reportType === 'pnl') {
    $stmt = $pdo->prepare("SELECT COALESCE(SUM(amount),0) s FROM expenses WHERE deleted_at IS NULL AND expense_date BETWEEN ? AND ?");
    $stmt->execute([$fromDate, $toDate]);
    $totalExpenses = (int)$stmt->fetch()['s'];

    $stmt = $pdo->prepare("SELECT COALESCE(SUM(amount),0) s FROM teacher_salary_payments WHERE deleted_at IS NULL AND pay_date BETWEEN ? AND ?");
    $stmt->execute([$fromDate, $toDate]);
    $totalSalaries = (int)$stmt->fetch()['s'];
}
$netProfit = $totalRevenue - $totalExpenses - $totalSalaries;

// =====================================================================
// ۴) درآمد بر اساس ترم تحصیلی
// =====================================================================
$revenueByTerm = [];
if ($reportType === 'revenue_term') {
    $stmt = $pdo->prepare("
        SELECT trm.title AS term_title, SUM(p.amount) AS total
        FROM payments p
        JOIN tuition_installments ti ON ti.id = p.installment_id
        JOIN tuitions t ON t.id = ti.tuition_id
        JOIN classes c ON c.id = t.class_id
        LEFT JOIN terms trm ON trm.id = c.term_id
        WHERE DATE(p.paid_at) BETWEEN ? AND ?
        GROUP BY trm.id
    ");
    $stmt->execute([$fromDate, $toDate]);
    foreach ($stmt->fetchAll() as $row) {
        $revenueByTerm[$row['term_title'] ?: 'بدون ترم'] = (int)$row['total'];
    }
}

// =====================================================================
// خروجی CSV/Excel (UTF-8 BOM برای نمایش صحیح فارسی در Excel)
// =====================================================================
if (isset($_GET['export']) && $_GET['export'] === 'excel') {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="report_' . $reportType . '_' . date('Ymd') . '.csv"');
    echo "\xEF\xBB\xBF"; // BOM
    $out = fopen('php://output', 'w');

    if ($reportType === 'debtors') {
        fputcsv($out, ['کلاس', 'نام دانش‌آموز', 'کد ملی', 'نام والد', 'موبایل پدر', 'موبایل مادر', 'مانده بدهی (تومان)']);
        foreach ($debtorsByClass as $className => $rows) {
            foreach ($rows as $r) {
                fputcsv($out, [$className, $r['full_name'], $r['national_code'], $r['parent_name'], $r['father_phone'], $r['mother_phone'], $r['balance']]);
            }
        }
        fputcsv($out, []);
        fputcsv($out, ['جمع کل بدهی', '', '', '', '', '', $totalDebt]);
    } elseif ($reportType === 'revenue_class') {
        fputcsv($out, ['کلاس', 'درآمد (تومان)']);
        foreach ($revenueByClass as $name => $total) fputcsv($out, [$name, $total]);
        fputcsv($out, ['جمع کل', $totalRevenue]);
    } elseif ($reportType === 'revenue_teacher') {
        fputcsv($out, ['معلم', 'درآمد (تومان)']);
        foreach ($revenueByTeacher as $name => $total) fputcsv($out, [$name, $total]);
        fputcsv($out, ['جمع کل', $totalRevenue]);
    } elseif ($reportType === 'revenue_term') {
        fputcsv($out, ['ترم', 'درآمد (تومان)']);
        foreach ($revenueByTerm as $name => $total) fputcsv($out, [$name, $total]);
    } elseif ($reportType === 'pnl') {
        fputcsv($out, ['شرح', 'مبلغ (تومان)']);
        fputcsv($out, ['مجموع درآمد', $totalRevenue]);
        fputcsv($out, ['مجموع هزینه‌های عملیاتی', -$totalExpenses]);
        fputcsv($out, ['مجموع حقوق پرداختی', -$totalSalaries]);
        fputcsv($out, ['سود/زیان خالص', $netProfit]);
    }
    fclose($out);
    exit;
}

// حالت چاپ/PDF: از window.print() مرورگر استفاده می‌شود (بدون نیاز به کتابخانه‌ی خارجی)
$printMode = isset($_GET['print']);
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" class="<?= html_theme_class() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>گزارش‌های مالی | <?= e($appName) ?></title>
    <?php if (!$printMode): ?>
    <link rel="manifest" href="<?= BASE_URL ?>/manifest.php">
    <meta name="theme-color" content="#18181b">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <link rel="apple-touch-icon" href="<?= BASE_URL ?>/assets/images/icon-192.png">
    <?php endif; ?>
    <link href="../assets/css/style.css" rel="stylesheet">
    <link href="../assets/css/admin-desktop-scale.css?v=<?= (int)filemtime(__DIR__ . '/../assets/css/admin-desktop-scale.css') ?>" rel="stylesheet">
    <script src="../assets/js/tailwind.js"></script>
    <script>tailwind.config = { darkMode: 'class' };</script>
    <style>
        @media print {
            .no-print { display: none !important; }
            body { background: white !important; }
        }
    </style>
</head>
<body class="bg-zinc-100 dark:bg-zinc-950">
    <div class="max-w-md mx-auto min-h-screen bg-white dark:bg-zinc-900 pb-10">

        <header class="no-print bg-zinc-900 dark:bg-zinc-950 px-5 pt-12 pb-5 flex items-center gap-3 sticky top-0 z-10">
            <a href="tuitions.php" class="text-zinc-400">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
            </a>
            <h1 class="text-white text-base font-medium flex-1">گزارش‌های مالی</h1>
        </header>

        <div class="px-5 pt-5">
            <p class="text-center font-bold text-lg mb-1 hidden print:block"><?= e($appName) ?></p>
            <p class="text-center text-xs text-zinc-500 mb-4 hidden print:block">تاریخ گزارش: <?= gregorianToJalali(date('Y-m-d')) ?></p>

            <form method="GET" class="no-print space-y-3 mb-5">
                <div>
                    <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">نوع گزارش</label>
                    <select name="report" onchange="this.form.submit()" class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                        <option value="debtors" <?= $reportType==='debtors'?'selected':'' ?>>بدهکاران (به تفکیک کلاس)</option>
                        <option value="revenue_class" <?= $reportType==='revenue_class'?'selected':'' ?>>درآمد به تفکیک کلاس</option>
                        <option value="revenue_teacher" <?= $reportType==='revenue_teacher'?'selected':'' ?>>درآمد به تفکیک معلم</option>
                        <option value="revenue_term" <?= $reportType==='revenue_term'?'selected':'' ?>>درآمد به تفکیک ترم</option>
                        <option value="pnl" <?= $reportType==='pnl'?'selected':'' ?>>سود و زیان</option>
                    </select>
                </div>
                <?php if ($reportType !== 'debtors'): ?>
                <div class="grid grid-cols-2 gap-2">
                    <div>
                        <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">از تاریخ</label>
                        <input type="date" name="from" value="<?= e($fromDate) ?>" dir="ltr" class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-3 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                    </div>
                    <div>
                        <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">تا تاریخ</label>
                        <input type="date" name="to" value="<?= e($toDate) ?>" dir="ltr" class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-3 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                    </div>
                </div>
                <button type="submit" class="w-full bg-zinc-900 dark:bg-white text-white dark:text-zinc-900 rounded-xl py-2.5 text-sm font-medium">اعمال بازه</button>
                <?php else: ?>
                <div>
                    <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">حداقل مبلغ بدهی (تومان) — اختیاری</label>
                    <input type="number" name="min_debt" min="0" step="10000" value="<?= $minDebt > 0 ? (int)$minDebt : '' ?>" dir="ltr"
                        placeholder="مثلاً 500000 برای نمایش فقط بدهکاران بالای ۵۰۰ هزار تومان"
                        class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-3 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                </div>
                <button type="submit" class="w-full bg-zinc-900 dark:bg-white text-white dark:text-zinc-900 rounded-xl py-2.5 text-sm font-medium">اعمال فیلتر</button>
                <?php endif; ?>
            </form>

            <div class="no-print flex gap-2 mb-5">
                <a href="?report=<?= $reportType ?>&from=<?= e($fromDate) ?>&to=<?= e($toDate) ?>&min_debt=<?= (int)$minDebt ?>&export=excel"
                    class="flex-1 text-center bg-green-600 text-white rounded-xl py-2 text-xs">خروجی اکسل</a>
                <a href="?report=<?= $reportType ?>&from=<?= e($fromDate) ?>&to=<?= e($toDate) ?>&min_debt=<?= (int)$minDebt ?>&print=1" target="_blank"
                    class="flex-1 text-center bg-zinc-700 text-white rounded-xl py-2 text-xs">چاپ / PDF</a>
            </div>

            <?php if ($reportType === 'debtors'): ?>
                <h2 class="font-bold text-sm mb-1">گزارش بدهکاران — کل آموزشگاه</h2>
                <?php if ($minDebt > 0): ?>
                <p class="text-[11px] text-zinc-500 dark:text-zinc-400 mb-3">فیلتر فعال: فقط بدهکاران با مانده حداقل <span dir="ltr"><?= number_format($minDebt) ?></span> تومان</p>
                <?php endif; ?>
                <div class="bg-zinc-900 dark:bg-zinc-800 rounded-2xl p-4 mb-4 text-center print:bg-zinc-100 print:text-black">
                    <p class="text-zinc-400 print:text-zinc-600 text-[11px] mb-1">مجموع بدهی (بر اساس فیلتر فعلی)</p>
                    <p class="text-white print:text-black text-xl font-bold" dir="ltr"><?= number_format($totalDebt) ?> ت</p>
                </div>

                <?php if (!$debtorsByClass): ?>
                <div class="bg-zinc-50 dark:bg-zinc-800 rounded-xl px-4 py-6 text-center text-xs text-zinc-400">هیچ بدهکاری با این فیلتر یافت نشد.</div>
                <?php endif; ?>

                <?php foreach ($debtorsByClass as $className => $rows):
                    $classTotal = array_sum(array_column($rows, 'balance'));
                ?>
                <div class="mb-4">
                    <div class="flex items-center justify-between mb-2">
                        <h3 class="text-xs font-medium text-zinc-700 dark:text-zinc-300"><?= e($className) ?></h3>
                        <span class="text-xs font-bold text-red-500" dir="ltr"><?= number_format($classTotal) ?> ت</span>
                    </div>
                    <div class="space-y-1.5">
                        <?php foreach ($rows as $r): ?>
                        <div class="bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-lg p-2.5 flex items-center justify-between text-xs">
                            <div>
                                <p class="text-zinc-900 dark:text-white"><?= student_identity_html($r['avatar'] ?? null, $r['full_name'], 'sm') ?></p>
                                <p class="text-[10px] text-zinc-500 dark:text-zinc-400"><?= e($r['parent_name'] ?: 'بدون نام والد ثبت‌شده') ?></p>
                                <p class="text-[10px] text-zinc-400" dir="ltr"><?= e($r['father_phone'] ?: $r['mother_phone'] ?: '—') ?></p>
                            </div>
                            <span class="font-bold text-red-500" dir="ltr"><?= number_format($r['balance']) ?> ت</span>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>
                <?php endforeach; ?>

            <?php elseif ($reportType === 'revenue_class'): ?>
                <h2 class="font-bold text-sm mb-3">درآمد به تفکیک کلاس</h2>
                <div class="bg-zinc-900 dark:bg-zinc-800 rounded-2xl p-4 mb-4 text-center print:bg-zinc-100 print:text-black">
                    <p class="text-zinc-400 print:text-zinc-600 text-[11px] mb-1">جمع کل درآمد بازه</p>
                    <p class="text-white print:text-black text-xl font-bold" dir="ltr"><?= number_format($totalRevenue) ?> ت</p>
                </div>
                <div class="space-y-1.5">
                    <?php foreach ($revenueByClass as $name => $total): ?>
                    <div class="bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-lg p-2.5 flex items-center justify-between text-xs">
                        <span class="text-zinc-900 dark:text-white"><?= e($name) ?></span>
                        <span class="font-bold text-green-600 dark:text-green-400" dir="ltr"><?= number_format($total) ?> ت</span>
                    </div>
                    <?php endforeach; ?>
                </div>

            <?php elseif ($reportType === 'revenue_teacher'): ?>
                <h2 class="font-bold text-sm mb-3">درآمد به تفکیک معلم</h2>
                <div class="bg-zinc-900 dark:bg-zinc-800 rounded-2xl p-4 mb-4 text-center print:bg-zinc-100 print:text-black">
                    <p class="text-zinc-400 print:text-zinc-600 text-[11px] mb-1">جمع کل درآمد بازه</p>
                    <p class="text-white print:text-black text-xl font-bold" dir="ltr"><?= number_format($totalRevenue) ?> ت</p>
                </div>
                <div class="space-y-1.5">
                    <?php foreach ($revenueByTeacher as $name => $total): ?>
                    <div class="bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-lg p-2.5 flex items-center justify-between text-xs">
                        <span class="text-zinc-900 dark:text-white"><?= e($name) ?></span>
                        <span class="font-bold text-green-600 dark:text-green-400" dir="ltr"><?= number_format($total) ?> ت</span>
                    </div>
                    <?php endforeach; ?>
                </div>

            <?php elseif ($reportType === 'revenue_term'): ?>
                <h2 class="font-bold text-sm mb-3">درآمد به تفکیک ترم تحصیلی</h2>
                <div class="space-y-1.5">
                    <?php foreach ($revenueByTerm as $name => $total): ?>
                    <div class="bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-lg p-2.5 flex items-center justify-between text-xs">
                        <span class="text-zinc-900 dark:text-white"><?= e($name) ?></span>
                        <span class="font-bold text-green-600 dark:text-green-400" dir="ltr"><?= number_format($total) ?> ت</span>
                    </div>
                    <?php endforeach; ?>
                </div>

            <?php elseif ($reportType === 'pnl'): ?>
                <h2 class="font-bold text-sm mb-3">سود و زیان (بازه‌ی انتخاب‌شده)</h2>
                <div class="space-y-1.5 mb-4">
                    <div class="bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-lg p-3 flex items-center justify-between text-xs">
                        <span class="text-zinc-700 dark:text-zinc-300">مجموع درآمد</span>
                        <span class="font-bold text-green-600 dark:text-green-400" dir="ltr">+<?= number_format($totalRevenue) ?> ت</span>
                    </div>
                    <div class="bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-lg p-3 flex items-center justify-between text-xs">
                        <span class="text-zinc-700 dark:text-zinc-300">مجموع هزینه‌های عملیاتی</span>
                        <span class="font-bold text-red-500" dir="ltr">-<?= number_format($totalExpenses) ?> ت</span>
                    </div>
                    <div class="bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-lg p-3 flex items-center justify-between text-xs">
                        <span class="text-zinc-700 dark:text-zinc-300">مجموع حقوق پرداختی</span>
                        <span class="font-bold text-red-500" dir="ltr">-<?= number_format($totalSalaries) ?> ت</span>
                    </div>
                </div>
                <div class="bg-zinc-900 dark:bg-zinc-800 rounded-2xl p-4 text-center print:bg-zinc-100 print:text-black">
                    <p class="text-zinc-400 print:text-zinc-600 text-[11px] mb-1">سود/زیان خالص</p>
                    <p class="<?= $netProfit >= 0 ? 'text-green-400' : 'text-red-400' ?> print:text-black text-xl font-bold" dir="ltr">
                        <?= number_format($netProfit) ?> ت
                    </p>
                </div>
            <?php endif; ?>
        </div>
    </div>
    <?php if (!$printMode): ?><?= theme_toggle_script() ?><script src="../assets/js/date-picker.js?v=1.5"></script><?php endif; ?>
    <?php if ($printMode): ?><script>window.onload = () => window.print();</script><?php endif; ?>
</body>
</html>
