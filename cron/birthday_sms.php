<?php
declare(strict_types=1);

// =====================================================
// birthday_sms.php — پیامک تولد خودکار + اعلان داخلی
// =====================================================
// طبق الزام کسب‌وکار: هر روز ساعت ۹ صبح، برای دانش‌آموزانی که امروز
// تولدشان است، پیامک تبریک به شماره‌ی خودشان + پدر + مادر ارسال می‌شود
// (SmsProvider::sendBirthdaySms این کار را از قبل انجام می‌دهد) و یک
// اعلان داخلی هم در بخش «پیام‌ها»ی پنل والد ثبت می‌شود.
//
// این فایل باید فقط از طریق cron اجرا شود، نه از طریق مرورگر — برای
// همین از config.php معمولی استفاده نمی‌کند (که session_start می‌زند)
// و مستقیماً به دیتابیس وصل می‌شود.
// =====================================================

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    die('این اسکریپت فقط از طریق cron قابل اجراست.');
}

require_once __DIR__ . '/../includes/SmsProvider.php';

// ---- اتصال مستقیم به دیتابیس (همان مقادیر config.php) ----
define('DB_HOST', 'localhost');
define('DB_NAME', 'alucvpxt_db');
define('DB_USER', 'alucvpxt_admin');
define('DB_PASS', 'IT8@)p+89$JJ;]t-'); // باید با مقدار واقعی config.php یکسان باشد

try {
    $pdo = new PDO(
        "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8mb4",
        DB_USER,
        DB_PASS
    );
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    fwrite(STDERR, 'DB connection failed: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}

$settings = $pdo->query("SELECT * FROM app_settings ORDER BY id DESC LIMIT 1")->fetch() ?: [];
$sms = new SmsProvider($pdo, $settings);

$adminId = (int)($pdo->query("SELECT id FROM users WHERE role='admin' ORDER BY id LIMIT 1")->fetchColumn() ?: 0);

// طبق الزام کسب‌وکار: پیامک تولد باید برای ترک‌تحصیلی‌ها (is_active=0) هم
// ارسال شود، نه فقط دانش‌آموزان فعال؛ بنابراین شرط is_active از این
// کوئری حذف شده است.
$stmt = $pdo->query("
    SELECT id, full_name FROM students
    WHERE birth_date IS NOT NULL
      AND DATE_FORMAT(birth_date, '%m-%d') = DATE_FORMAT(CURDATE(), '%m-%d')
");
$today = $stmt->fetchAll();

$sentCount = 0;
foreach ($today as $s) {
    $studentId = (int)$s['id'];

    // پیامک تولد به دانش‌آموز + پدر + مادر (منطق آن از قبل در SmsProvider هست)
    $sms->sendBirthdaySms($studentId, $s['full_name']);

    // اعلان داخلی در پنل والد
    if ($adminId > 0) {
        $pdo->prepare("
            INSERT INTO messages (sender_id, sender_role, recipient_role, student_id, title, body)
            VALUES (?, 'admin', 'parent', ?, 'تولدت مبارک 🎉', ?)
        ")->execute([
            $adminId,
            $studentId,
            $s['full_name'] . ' عزیز، تولدت مبارک! تیم ' . ($settings['app_name'] ?? 'آموزشگاه') . ' برایت آرزوی موفقیت دارد.',
        ]);
    }

    $sentCount++;
}

echo "birthday_sms.php: {$sentCount} دانش‌آموز پردازش شد." . PHP_EOL;
