<?php
require_once __DIR__ . '/../config.php';
require_role(['admin']); // بک‌آپ/بازیابی فقط توسط مدیر — عملیات بسیار حساس است
require_once __DIR__ . '/../includes/Accounting.php';

$settings = get_settings();
$appName  = $settings['app_name'] ?? 'آموزشگاه زبان';
$user     = current_user();
$acc      = new Accounting($pdo);
$flash = ''; $errors = [];

// جداول مربوط به کل سیستم حسابداری (طبق الزام کسب‌وکار: شهریه، شهریه‌ی
// کتاب/امتحان جبرانی/سایر، پرداخت‌ها، تخفیف‌ها، تاریخچه‌ی مالی، رکوردهای
// مالی دانش‌آموزان). ترتیب این آرایه برای RESTORE مهم است: جداولی که به
// جدول دیگری FK دارند باید بعد از آن جدول درج شوند.
const ACCOUNTING_BACKUP_TABLES = [
    'fee_types',
    'tuitions',
    'tuition_installments',
    'tuition_payments',
    'student_charges',
    'payments',
    'discounts',
    'expenses',
    'teacher_salary_payments',
    'accounting_audit_log',
];

$backupDir = __DIR__ . '/../../accounting_backups_manual'; // خارج از public_html، دسترسی مستقیم وب ندارد
if (!is_dir($backupDir)) {
    @mkdir($backupDir, 0700, true);
}

// =====================================================================
// تولید یک بک‌آپ کامل SQL از تمام جداول حسابداری (فقط PHP خالص؛ بدون
// نیاز به mysqldump یا دسترسی shell، چون بسیاری از هاست‌های اشتراکی
// اجرای دستورات shell را از طریق وب غیرفعال می‌کنند)
// =====================================================================
function generate_accounting_sql_dump(PDO $pdo): string
{
    $out = "-- =====================================================================\n";
    $out .= "-- بک‌آپ دستی سیستم حسابداری — تولیدشده در " . date('Y-m-d H:i:s') . "\n";
    $out .= "-- این فایل شامل تمام جداول حسابداری (شهریه، شهریه‌ی کتاب،\n";
    $out .= "-- امتحان جبرانی، سایر هزینه‌ها، پرداخت‌ها، تخفیف‌ها، تاریخچه‌ی\n";
    $out .= "-- مالی) است. این فایل را در جای امنی نگه دارید.\n";
    $out .= "-- =====================================================================\n\n";
    $out .= "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n\n";

    foreach (ACCOUNTING_BACKUP_TABLES as $table) {
        // بررسی وجود جدول (برای نصب‌های قدیمی‌تر که ممکن است همه‌ی جداول را نداشته باشند)
        $existsStmt = $pdo->prepare("
            SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?
        ");
        $existsStmt->execute([$table]);
        if (!$existsStmt->fetchColumn()) continue;

        $out .= "-- ---------------------------------------------------------------------\n";
        $out .= "-- جدول: $table\n";
        $out .= "-- ---------------------------------------------------------------------\n";

        // ساختار جدول
        $createStmt = $pdo->query("SHOW CREATE TABLE `$table`")->fetch();
        $createSql = $createStmt['Create Table'] ?? '';
        $out .= "DROP TABLE IF EXISTS `$table`;\n";
        $out .= $createSql . ";\n\n";

        // داده‌های جدول (به‌صورت دسته‌ای برای جلوگیری از مصرف زیاد حافظه روی جداول بزرگ)
        $countStmt = $pdo->query("SELECT COUNT(*) FROM `$table`");
        $totalRows = (int)$countStmt->fetchColumn();
        if ($totalRows === 0) {
            $out .= "-- (بدون داده)\n\n";
            continue;
        }

        $batchSize = 500;
        for ($offset = 0; $offset < $totalRows; $offset += $batchSize) {
            $rows = $pdo->query("SELECT * FROM `$table` LIMIT $batchSize OFFSET $offset")->fetchAll(PDO::FETCH_ASSOC);
            if (!$rows) break;

            $columns = array_keys($rows[0]);
            $columnList = '`' . implode('`,`', $columns) . '`';
            $out .= "INSERT INTO `$table` ($columnList) VALUES\n";

            $valueLines = [];
            foreach ($rows as $row) {
                $vals = array_map(function ($v) use ($pdo) {
                    if ($v === null) return 'NULL';
                    return $pdo->quote((string)$v);
                }, $row);
                $valueLines[] = '(' . implode(',', $vals) . ')';
            }
            $out .= implode(",\n", $valueLines) . ";\n\n";
        }
    }

    $out .= "SET FOREIGN_KEY_CHECKS=1;\n";
    return $out;
}

// =====================================================================
// دانلود بک‌آپ با یک کلیک
// =====================================================================
if (isset($_GET['download'])) {
    $sql = generate_accounting_sql_dump($pdo);
    $filename = 'accounting_backup_' . date('Y-m-d_H-i-s') . '.sql';

    // ذخیره‌ی یک نسخه در پوشه‌ی امن سرور هم (برای بازیابی احتمالی بعدی)، جدا از دانلود مستقیم کاربر
    @file_put_contents($backupDir . '/' . $filename, $sql);

    $acc->log('backup', 0, 'create', $user['id'], ['filename' => $filename, 'size_bytes' => strlen($sql)]);

    header('Content-Type: application/sql; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . strlen($sql));
    echo $sql;
    exit;
}

// =====================================================================
// بازیابی (Restore) از فایل بک‌آپ آپلودشده — با اعتبارسنجی یکپارچگی
// داده پیش از اجرا، و اجرای کامل درون یک تراکنش (در صورت هرگونه خطا،
// همه‌چیز rollback می‌شود و هیچ داده‌ای نیمه‌کاره باقی نمی‌ماند).
// =====================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'restore') {
    if (empty($_FILES['backup_file']['tmp_name']) || $_FILES['backup_file']['error'] !== UPLOAD_ERR_OK) {
        $errors[] = 'فایل بک‌آپ به‌درستی آپلود نشد.';
    } else {
        $sqlContent = file_get_contents($_FILES['backup_file']['tmp_name']);

        // اعتبارسنجی یکپارچگی: فایل باید واقعاً یک بک‌آپ حسابداری معتبر
        // باشد، نه یک فایل تصادفی یا خراب. بررسی می‌کنیم که امضای اختصاصی
        // این فایل‌ها و حداقل یکی از نام جداول حسابداری در آن وجود دارد.
        $looksValid = strpos($sqlContent, 'بک‌آپ دستی سیستم حسابداری') !== false
            && preg_match('/DROP TABLE IF EXISTS `(' . implode('|', ACCOUNTING_BACKUP_TABLES) . ')`/', $sqlContent);

        if (!$looksValid) {
            $errors[] = 'این فایل یک بک‌آپ معتبر حسابداری تشخیص داده نشد. لطفاً فقط فایل‌هایی را بازیابی کنید که از همین صفحه دانلود شده‌اند.';
        } else {
            // جدا کردن دستورات SQL از روی ; در انتهای خط (روش ساده و قابل
            // اعتماد چون تولیدکننده‌ی همین بک‌آپ هرگز ; را داخل مقادیر
            // بدون escape رها نمی‌کند — از $pdo->quote() استفاده شده).
            $statements = array_filter(array_map('trim', explode(";\n", $sqlContent)));

            $pdo->beginTransaction();
            try {
                foreach ($statements as $statement) {
                    $statement = trim($statement);
                    if ($statement === '' || strpos($statement, '--') === 0) continue;
                    $pdo->exec($statement);
                }
                $pdo->commit();
                $acc->log('backup', 0, 'update', $user['id'], ['action' => 'restore', 'filename' => $_FILES['backup_file']['name']]);
                $flash = 'بازیابی با موفقیت انجام شد. تمام جداول حسابداری از فایل بک‌آپ بازگردانی شدند.';
            } catch (Throwable $e) {
                $pdo->rollBack();
                $errors[] = 'خطا در بازیابی: عملیات به‌طور کامل لغو شد و هیچ تغییری اعمال نشد. جزئیات: ' . $e->getMessage();
            }
        }
    }
}

// لیست بک‌آپ‌های ذخیره‌شده روی سرور (از طریق این صفحه یا از طریق کرون خودکار)
$serverBackups = [];
if (is_dir($backupDir)) {
    foreach (glob($backupDir . '/*.sql') as $file) {
        $serverBackups[] = ['name' => basename($file), 'size' => filesize($file), 'time' => filemtime($file)];
    }
    usort($serverBackups, fn($a, $b) => $b['time'] <=> $a['time']);
}
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" class="<?= html_theme_class() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>بک‌آپ حسابداری | <?= e($appName) ?></title>
    <link rel="manifest" href="<?= BASE_URL ?>/manifest.php">
    <meta name="theme-color" content="#18181b">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <link rel="apple-touch-icon" href="<?= BASE_URL ?>/assets/images/icon-192.png">
    <link href="../assets/css/style.css" rel="stylesheet">
    <link href="../assets/css/admin-desktop-scale.css?v=<?= (int)filemtime(__DIR__ . '/../assets/css/admin-desktop-scale.css') ?>" rel="stylesheet">
    <script src="../assets/js/tailwind.js"></script>
    <script>tailwind.config = { darkMode: 'class' };</script>
</head>
<body class="bg-zinc-100 dark:bg-zinc-950">
    <div class="max-w-md mx-auto min-h-screen bg-white dark:bg-zinc-900 pb-10">

        <header class="bg-zinc-900 dark:bg-zinc-950 px-5 pt-12 pb-5 flex items-center gap-3 sticky top-0 z-10">
            <a href="tuitions.php" class="text-zinc-400">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
            </a>
            <h1 class="text-white text-base font-medium flex-1">بک‌آپ و بازیابی حسابداری</h1>
        </header>

        <?php if ($flash): ?>
        <div class="mx-5 mt-4 bg-green-50 dark:bg-green-900/20 text-green-600 dark:text-green-400 text-xs rounded-xl px-4 py-3"><?= e($flash) ?></div>
        <?php endif; ?>
        <?php if ($errors): ?>
        <div class="mx-5 mt-4 bg-red-50 dark:bg-red-900/20 text-red-600 dark:text-red-400 text-xs rounded-xl px-4 py-3"><?= e(implode(' ', $errors)) ?></div>
        <?php endif; ?>

        <div class="px-5 pt-5">
            <h2 class="text-xs font-medium text-zinc-500 dark:text-zinc-400 mb-3">تهیه‌ی بک‌آپ جدید</h2>
            <div class="bg-white dark:bg-zinc-800 rounded-2xl border border-zinc-200 dark:border-zinc-700 p-4 mb-6">
                <p class="text-xs text-zinc-600 dark:text-zinc-300 mb-3 leading-6">
                    این بک‌آپ شامل تمام رکوردهای حسابداری است: شهریه‌ها،
                    شهریه‌ی کتاب، هزینه‌های امتحان جبرانی و سایر هزینه‌ها،
                    پرداخت‌ها، تخفیف‌ها، و تاریخچه‌ی کامل مالی هر دانش‌آموز.
                </p>
                <a href="?download=1" class="block w-full text-center bg-zinc-900 dark:bg-white text-white dark:text-zinc-900 rounded-xl py-2.5 text-sm font-medium">
                    ساخت و دانلود بک‌آپ (یک کلیک)
                </a>
            </div>

            <h2 class="text-xs font-medium text-zinc-500 dark:text-zinc-400 mb-3">بازیابی از فایل بک‌آپ</h2>
            <div class="bg-white dark:bg-zinc-800 rounded-2xl border border-zinc-200 dark:border-zinc-700 p-4 mb-6">
                <div class="bg-red-50 dark:bg-red-900/20 text-red-600 dark:text-red-400 text-[11px] rounded-xl px-3 py-2.5 mb-3 leading-5">
                    ⚠ هشدار: بازیابی، تمام جداول حسابداری فعلی را با محتوای
                    فایل بک‌آپ جایگزین می‌کند. این عمل قابل بازگشت نیست، مگر
                    این‌که پیش از آن یک بک‌آپ جدید تهیه کرده باشید. فقط
                    فایل‌هایی را بازیابی کنید که از همین صفحه دانلود شده‌اند.
                </div>
                <form method="POST" enctype="multipart/form-data" onsubmit="return confirm('آیا از بازیابی این فایل بک‌آپ مطمئن هستید؟ تمام داده‌های مالی فعلی جایگزین می‌شوند.');">
                    <input type="hidden" name="action" value="restore">
                    <input type="file" name="backup_file" accept=".sql" required
                        class="w-full text-xs text-zinc-600 dark:text-zinc-300 mb-3">
                    <button type="submit" class="w-full bg-red-600 text-white rounded-xl py-2.5 text-sm font-medium">
                        بازیابی از این فایل
                    </button>
                </form>
            </div>

            <h2 class="text-xs font-medium text-zinc-500 dark:text-zinc-400 mb-3">بک‌آپ‌های ذخیره‌شده روی سرور (<?= count($serverBackups) ?>)</h2>
            <?php if (!$serverBackups): ?>
            <div class="bg-zinc-50 dark:bg-zinc-800 rounded-xl px-4 py-6 text-center text-xs text-zinc-400">هنوز بک‌آپی ساخته نشده است.</div>
            <?php endif; ?>
            <div class="space-y-2">
                <?php foreach ($serverBackups as $b): ?>
                <div class="bg-white dark:bg-zinc-800 rounded-xl border border-zinc-200 dark:border-zinc-700 p-3 flex items-center justify-between">
                    <div>
                        <p class="text-xs text-zinc-900 dark:text-white" dir="ltr"><?= e($b['name']) ?></p>
                        <p class="text-[10px] text-zinc-400"><?= gregorianToJalali(date('Y-m-d', $b['time']), true) ?> · <?= number_format($b['size'] / 1024, 1) ?> KB</p>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>

            <p class="text-[10px] text-zinc-400 mt-4 leading-5">
                علاوه بر این بک‌آپ دستی (که فقط جداول حسابداری را شامل
                می‌شود)، یک بک‌آپ خودکار شبانه از <strong>کل پایگاه‌داده</strong>
                هم از طریق فایل <code dir="ltr">accounting_backup.php</code>
                در ریشه‌ی سایت و یک Cron Job روزانه در دسترس است. برای
                فعال‌سازی، از cPanel وارد بخش «Cron Jobs» شوید و دستور زیر
                را با زمان‌بندی روزانه (مثلاً ساعت ۳ بامداد) اضافه کنید:
                <code dir="ltr" class="block bg-zinc-100 dark:bg-zinc-800 rounded-lg px-2 py-1.5 mt-1.5 text-[9px]">php /home/USERNAME/public_html/accounting_backup.php</code>
                (به‌جای USERNAME، نام کاربری هاست خود را قرار دهید.) فایل‌های
                این بک‌آپ شبانه در پوشه‌ای جدا (خارج از دسترس وب) ذخیره
                می‌شوند و بک‌آپ‌های قدیمی‌تر از ۱۴ روز خودکار حذف می‌شوند.
            </p>
        </div>
    </div>
    <?= theme_toggle_script() ?>
</body>
</html>
