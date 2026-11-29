<?php
// =====================================================================
// accounting_backup.php — بک‌آپ خودکار شبانه‌ی کامل پایگاه‌داده (Cron)
// =====================================================================
// این فایل برای اجرا از طریق Cron Job سرور (نه از طریق مرورگر) طراحی
// شده و هر شب یک بک‌آپ کامل SQL از تمام جداول پایگاه‌داده می‌سازد —
// نه فقط جداول حسابداری. (نام فایل برای سازگاری با ارجاعی که در
// admin/backup.php آمده حفظ شده است.)
//
// نحوه‌ی کارکرد:
//   - مستقیماً به پایگاه‌داده متصل می‌شود (با همان تنظیمات config.php)
//   - از تمام جداول، ساختار (CREATE TABLE) و داده‌ها را دامپ می‌کند
//   - فایل خروجی را در پوشه‌ای خارج از public_html ذخیره می‌کند تا از
//     طریق وب قابل دانلود مستقیم نباشد
//   - بک‌آپ‌های قدیمی‌تر از BACKUP_RETENTION_DAYS روز را خودکار حذف
//     می‌کند تا فضای هاست پر نشود
//
// نحوه‌ی فعال‌سازی بک‌آپ خودکار هر شب (Cron Job):
//   1) وارد cPanel سایت شوید -> بخش "Cron Jobs"
//   2) یک Cron Job جدید با زمان‌بندی روزانه (مثلاً ساعت 3 بامداد) بسازید:
//        دقیقه: 0    ساعت: 3    روز ماه: *    ماه: *    روز هفته: *
//   3) دستور را دقیقاً به این شکل وارد کنید (مسیر را با مسیر واقعی
//      هاست خودتان جایگزین کنید؛ از "Home Directory" در cPanel بردارید):
//        php /home/USERNAME/public_html/accounting_backup.php
//      (اگر cPanel بخش "Command" جدا از "Additional URLs" دارد، همین
//      خط را همان‌جا وارد کنید. برخی هاست‌ها به‌جای "php" نیاز به مسیر
//      کامل مثل /usr/local/bin/php دارند — اگر خطای "command not found"
//      گرفتید همین را امتحان کنید.)
//   4) پس از ذخیره، Cron هر شب به‌طور خودکار اجرا می‌شود؛ نیازی به باز
//      نگه‌داشتن مرورگر یا لاگین بودن در پنل نیست.
//   5) بک‌آپ‌های ساخته‌شده در پوشه‌ی زیر ذخیره می‌شوند (کنار همین فایل،
//      یک پوشه بالاتر از public_html):
//        /home/USERNAME/full_db_backups/
//
// نکته‌ی امنیتی: این فایل باید فقط از طریق Cron/CLI اجرا شود، نه از
// طریق آدرس وب. اگر کسی سعی کند مستقیماً از مرورگر بازش کند (مثلاً
// zabaneemrouz.ir/accounting_backup.php)، همان ابتدا با خطای دسترسی
// متوقف می‌شود.
// =====================================================================

// اجرای این فایل فقط از خط فرمان (CLI/Cron) مجاز است — اگر کسی بخواهد
// از مرورگر بازش کند، بلافاصله متوقف می‌شود و هیچ داده‌ای فاش نمی‌شود.
if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    die('دسترسی غیرمجاز. این اسکریپت فقط از طریق Cron Job قابل اجراست.');
}

// چند روز بک‌آپ روی سرور نگه داشته شود (بک‌آپ‌های قدیمی‌تر خودکار حذف می‌شوند)
const BACKUP_RETENTION_DAYS = 14;

// اتصال مستقیم به پایگاه‌داده — همان مقادیر config.php اصلی سایت.
// (به‌صورت مستقل تعریف شده تا این اسکریپت بدون نیاز به session_start()
// یا وابستگی به سایر فایل‌های سایت، مستقیماً از CLI اجرا شود.)
define('DB_HOST', 'localhost');
define('DB_NAME', 'alucvpxt_db');
define('DB_USER', 'alucvpxt_admin');
define('DB_PASS', 'IT8@)p+89$JJ;]t-');

// پوشه‌ی ذخیره‌ی بک‌آپ‌ها — خارج از public_html تا از طریق وب در دسترس نباشد
$backupDir = __DIR__ . '/../full_db_backups';
if (!is_dir($backupDir)) {
    @mkdir($backupDir, 0700, true);
}

function log_line(string $msg): void
{
    echo '[' . date('Y-m-d H:i:s') . '] ' . $msg . PHP_EOL;
}

try {
    $pdo = new PDO(
        'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
        DB_USER,
        DB_PASS,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]
    );
} catch (PDOException $e) {
    log_line('خطا در اتصال به پایگاه‌داده: ' . $e->getMessage());
    exit(1);
}

log_line('شروع بک‌آپ کامل پایگاه‌داده...');

// دریافت لیست تمام جداول پایگاه‌داده (نه فقط جداول حسابداری)
$tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);

if (!$tables) {
    log_line('هیچ جدولی در پایگاه‌داده یافت نشد. بک‌آپ متوقف شد.');
    exit(1);
}

$out = "-- =====================================================================\n";
$out .= "-- بک‌آپ خودکار شبانه‌ی کامل پایگاه‌داده — " . DB_NAME . "\n";
$out .= "-- تولیدشده در " . date('Y-m-d H:i:s') . " توسط Cron Job\n";
$out .= "-- این فایل شامل تمام جداول سایت است (نه فقط حسابداری).\n";
$out .= "-- =====================================================================\n\n";
$out .= "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n\n";

foreach ($tables as $table) {
    log_line("در حال دامپ جدول: $table");

    $out .= "-- ---------------------------------------------------------------------\n";
    $out .= "-- جدول: $table\n";
    $out .= "-- ---------------------------------------------------------------------\n";

    // ساختار جدول
    $createStmt = $pdo->query("SHOW CREATE TABLE `$table`")->fetch();
    $createSql = $createStmt['Create Table'] ?? '';
    $out .= "DROP TABLE IF EXISTS `$table`;\n";
    $out .= $createSql . ";\n\n";

    // داده‌های جدول (دسته‌ای، برای جلوگیری از مصرف زیاد حافظه روی جداول بزرگ)
    $totalRows = (int)$pdo->query("SELECT COUNT(*) FROM `$table`")->fetchColumn();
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

$filename = 'full_backup_' . date('Y-m-d_H-i-s') . '.sql';
$filepath = $backupDir . '/' . $filename;

if (file_put_contents($filepath, $out) === false) {
    log_line('خطا: نوشتن فایل بک‌آپ روی دیسک با شکست مواجه شد.');
    exit(1);
}

log_line('بک‌آپ با موفقیت ذخیره شد: ' . $filename . ' (' . round(filesize($filepath) / 1024, 1) . ' کیلوبایت)');

// حذف بک‌آپ‌های قدیمی‌تر از دوره‌ی نگهداری تعیین‌شده
$deletedCount = 0;
$cutoff = time() - (BACKUP_RETENTION_DAYS * 86400);
foreach (glob($backupDir . '/full_backup_*.sql') as $oldFile) {
    if (filemtime($oldFile) < $cutoff) {
        @unlink($oldFile);
        $deletedCount++;
    }
}
if ($deletedCount > 0) {
    log_line("$deletedCount بک‌آپ قدیمی (بیش از " . BACKUP_RETENTION_DAYS . " روز) حذف شد.");
}

log_line('بک‌آپ شبانه با موفقیت به پایان رسید.');
exit(0);
