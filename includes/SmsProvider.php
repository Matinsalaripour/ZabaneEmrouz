<?php
declare(strict_types=1);

class SmsProvider
{
    private PDO $pdo;
    private array $settings;
    private array $templateCache = [];

    public function __construct(PDO $pdo, array $settings)
    {
        $this->pdo = $pdo;
        $this->settings = $settings;
    }

    public function renderTemplate(string $key, array $vars): string
    {
        if (!isset($this->templateCache[$key])) {
            $stmt = $this->pdo->prepare("SELECT body FROM sms_templates WHERE `key` = ?");
            $stmt->execute([$key]);
            $this->templateCache[$key] = $stmt->fetchColumn() ?: '';
        }
        $body = $this->templateCache[$key];
        foreach ($vars as $k => $v) {
            $body = str_replace('{' . $k . '}', (string)$v, $body);
        }
        return $body;
    }

    public function sendAbsenceSms(int $studentId, int $attendanceId, string $studentName, string $className, string $date): void
    {
        // طبق الزام کسب‌وکار: تاریخ داخل متن پیامک باید شمسی باشد، نه
        // میلادی. ورودی $date همیشه به‌صورت Y-m-d میلادی از صفحات حضور و
        // غیاب می‌آید؛ اینجا قبل از قرارگرفتن در قالب پیامک به شمسی تبدیل
        // می‌شود. اگر به هر دلیلی تابع تبدیل در دسترس نبود (مثلاً فراخوانی
        // خارج از یک درخواست وب معمولی)، به همان تاریخ میلادی برمی‌گردیم
        // تا ارسال پیامک متوقف نشود.
        $jalaliDate = function_exists('gregorianToJalali') ? gregorianToJalali($date) : $date;

        $text = $this->renderTemplate('absence', [
            'student_name' => $studentName,
            'class_name'   => $className,
            'date'         => $jalaliDate,
        ]);
        $this->dispatch($studentId, $attendanceId, 'absence', $text);
    }

    public function sendBirthdaySms(int $studentId, string $studentName): void
    {
        $text = $this->renderTemplate('birthday', [
            'student_name' => $studentName,
            'app_name'     => $this->settings['app_name'] ?? 'آموزشگاه',
        ]);

        $stmt = $this->pdo->prepare("SELECT phone FROM students WHERE id = ?");
        $stmt->execute([$studentId]);
        $studentPhone = $stmt->fetchColumn();

        $parentStmt = $this->pdo->prepare("
            SELECT u.father_phone, u.mother_phone 
            FROM student_parent sp 
            JOIN users u ON u.id = sp.parent_user_id
            WHERE sp.student_id = ? LIMIT 1
        ");
        $parentStmt->execute([$studentId]);
        $parentData = $parentStmt->fetch(PDO::FETCH_ASSOC);

        $phones = array_filter([
            $studentPhone,
            $parentData['father_phone'] ?? null,
            $parentData['mother_phone'] ?? null,
        ]);

        foreach ($phones as $phone) {
            $logStmt = $this->pdo->prepare("
                INSERT INTO sms_logs (student_id, recipient_phone, type, message_text, status)
                VALUES (?, ?, 'birthday', ?, 'pending')
            ");
            $logStmt->execute([$studentId, $phone, $text]);
            $logId = (int)$this->pdo->lastInsertId();

            $result = $this->send($phone, $text);
            $status = $result['success'] ? 'sent' : 'failed';
            $this->pdo->prepare("UPDATE sms_logs SET status=?, provider_response=? WHERE id=?")
                ->execute([$status, $result['raw'], $logId]);
        }
    }

    public function sendScoreSms(string $phone, string $message): array
    {
        if (empty($this->settings['sms_enabled'])) {
            return ['success' => false, 'raw' => 'SMS service not enabled'];
        }
        return $this->send($phone, $message);
    }

    // =====================================================
    // پیامک به مدیر: وقتی معلم نمرات پایان‌ترم یک کلاس را نهایی می‌کند
    // (teacher/scores.php، دکمه‌ی «پایان‌دهی نمرات»)، طبق الزام کسب‌وکار باید
    // به شماره‌ی مدیر (app_settings.admin_phone) یادآوری فرستاده شود که
    // کتاب و ترم جدید برای آن کلاس تعیین شود.
    //
    // مقدار برگشتی:
    //   true  → پیامک واقعاً تلاش شد ارسال شود (چه موفق چه ناموفقِ سمت پنل پیامکی)
    //   false → اصلاً امکان ارسال نبود (شماره مدیر خالی است) — در این حالت
    //           هم یک رکورد در sms_logs با وضعیت failed ثبت می‌شود تا مدیر
    //           بعداً در سوابق پیامک بفهمد که این یادآوری قرار بوده ارسال شود
    //           ولی به‌خاطر نبودن شماره ارسال نشده — و صفحه‌ی معلم هم به او
    //           پیام صادقانه می‌دهد (نه اینکه ادعا کند پیامک رفته).
    // توجه: خودِ هشدار «بخش ۱» بالای داشبورد مدیر (admin/dashboard.php)
    // مستقل از این پیامک است و مستقیماً از روی classes.pending_term_rollover
    // نمایش داده می‌شود؛ پس حتی بدون شماره‌ی مدیر هم مدیر آن هشدار را می‌بیند.
    // =====================================================
    public function sendFinalGradesAdminAlert(string $className, string $teacherName): bool
    {
        $adminPhone = trim((string)($this->settings['admin_phone'] ?? ''));

        $text = $this->renderTemplate('final_grades_admin', [
            'class_name'   => $className,
            'teacher_name' => $teacherName,
            'app_name'     => $this->settings['app_name'] ?? 'آموزشگاه',
        ]);
        if ($text === '') {
            $text = 'کلاس ' . $className . ' توسط ' . $teacherName . ' نمرات پایان‌ترم را نهایی کرد.';
        }

        if ($adminPhone === '') {
            // شماره‌ی مدیر تنظیم نشده — نمی‌شود پیامک فرستاد، ولی برای
            // شفافیت یک رکورد ناموفق در سوابق پیامک ثبت می‌شود
            $this->pdo->prepare("
                INSERT INTO sms_logs (student_id, recipient_phone, type, message_text, status, provider_response)
                VALUES (NULL, '', 'final_grades_admin', ?, 'failed', 'شماره موبایل مدیر در تنظیمات ثبت نشده است')
            ")->execute([$text]);
            return false;
        }

        $logStmt = $this->pdo->prepare("
            INSERT INTO sms_logs (student_id, recipient_phone, type, message_text, status)
            VALUES (NULL, ?, 'final_grades_admin', ?, 'pending')
        ");
        $logStmt->execute([$adminPhone, $text]);
        $logId = (int)$this->pdo->lastInsertId();

        $result = $this->send($adminPhone, $text);
        $status = $result['success'] ? 'sent' : 'failed';
        $this->pdo->prepare("UPDATE sms_logs SET status=?, provider_response=? WHERE id=?")
            ->execute([$status, $result['raw'] ?? null, $logId]);

        return true;
    }

    // =====================================================
    // پیامک آزاد (متن دلخواه مدیر) به یک شماره مشخص — برای «پیامک به همه‌ی
    // اولیا» و «پیامک به یک معلم مشخص». student_id در sms_logs خالی
    // می‌ماند چون این پیامک‌ها به یک دانش‌آموز خاص مرتبط نیستند.
    // =====================================================
    public function sendFreeTextSms(string $phone, string $text, string $type = 'admin_broadcast'): array
    {
        $logStmt = $this->pdo->prepare("
            INSERT INTO sms_logs (student_id, recipient_phone, type, message_text, status)
            VALUES (NULL, ?, ?, ?, 'pending')
        ");
        $logStmt->execute([$phone, $type, $text]);
        $logId = (int)$this->pdo->lastInsertId();

        $result = $this->send($phone, $text);
        $status = $result['success'] ? 'sent' : 'failed';
        $this->pdo->prepare("UPDATE sms_logs SET status=?, provider_response=? WHERE id=?")
            ->execute([$status, $result['raw'] ?? null, $logId]);

        return $result;
    }

    private function dispatch(int $studentId, int $attendanceId, string $type, string $text): void
    {
        // طبق تصمیم کسب‌وکار: پیامک غیبت فقط برای غیبت غیرموجه (status=absent،
        // نه excused) صادر می‌شود (این تصمیم در سطح فراخوانی/attendance.php
        // گرفته می‌شود) و فقط به شماره‌ی پدر و مادر ارسال می‌شود، نه شماره‌ی
        // خود دانش‌آموز.
        $parentStmt = $this->pdo->prepare("
            SELECT u.father_phone, u.mother_phone 
            FROM student_parent sp 
            JOIN users u ON u.id = sp.parent_user_id
            WHERE sp.student_id = ? LIMIT 1
        ");
        $parentStmt->execute([$studentId]);
        $parentData = $parentStmt->fetch(PDO::FETCH_ASSOC);

        $phones = array_filter([
            $parentData['father_phone'] ?? null,
            $parentData['mother_phone'] ?? null,
        ]);

        if (empty($phones)) return;

        foreach ($phones as $phone) {
            $logStmt = $this->pdo->prepare("
                INSERT INTO sms_logs (student_id, recipient_phone, type, message_text, status, related_attendance_id)
                VALUES (?, ?, ?, ?, 'pending', ?)
            ");
            $logStmt->execute([$studentId, $phone, $type, $text, $attendanceId]);
            $logId = (int)$this->pdo->lastInsertId();

            $result = $this->send($phone, $text);
            $status = $result['success'] ? 'sent' : 'failed';
            $this->pdo->prepare("UPDATE sms_logs SET status=?, provider_response=? WHERE id=?")
                ->execute([$status, $result['raw'], $logId]);
        }

        $this->pdo->prepare("UPDATE attendance SET sms_sent=1, sms_sent_at=NOW() WHERE id=?")
            ->execute([$attendanceId]);
    }

    private function send(string $phone, string $text): array
    {
        // نکته‌ی مهم (رفع باگ امنیتی/عملکردی): پیش از این، اگر کلید API یا
        // شماره‌ی خط در تنظیمات پر نمی‌شد، این متد به‌طور خاموش از یک
        // ApiKey و شماره‌ی خط هاردکدشده (متعلق به توسعه‌دهنده‌ی قبلی)
        // استفاده می‌کرد — یعنی پیامک‌ها از حساب/اعتبار شخص دیگری ارسال
        // می‌شدند بدون اطلاع کسی. حالا اگر تنظیمات پر نشده باشد، ارسال
        // به‌درستی با خطا متوقف می‌شود.
        //
        // همچنین نام کلید تنظیمات برای شماره‌ی خط اصلاح شد: مقدار واقعی
        // در جدول app_settings و در فرم admin/settings.php با نام ستون
        // sms_line_number ذخیره می‌شود، نه sms_sender — قبلاً این عدم
        // تطابق باعث می‌شد شماره‌ی خط وارد شده در تنظیمات هیچ‌وقت واقعاً
        // استفاده نشود.
        $apiKey = $this->settings['sms_api_key'] ?? null;
        $sender = $this->settings['sms_line_number'] ?? null;

        if (!$apiKey || !$sender) {
            return ['success' => false, 'raw' => 'missing api_key or sender — تنظیمات پیامک را در پنل مدیر کامل کنید'];
        }

        $url = 'http://api.sms-webservice.com/api/V3/Send?' . http_build_query([
            'ApiKey'     => $apiKey,
            'Text'       => $text,
            'Sender'     => $sender,
            'Recipients' => $phone,
        ]);

        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL            => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_HTTP_VERSION   => CURL_HTTP_VERSION_1_1,
            CURLOPT_CUSTOMREQUEST  => 'GET',
        ]);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error    = curl_error($ch);
        curl_close($ch);

        if ($error) return ['success' => false, 'raw' => "curl error: {$error}"];

        return [
            'success' => $httpCode >= 200 && $httpCode < 300,
            'raw'     => json_encode(['http_code' => $httpCode, 'response' => $response]),
        ];
    }
}
