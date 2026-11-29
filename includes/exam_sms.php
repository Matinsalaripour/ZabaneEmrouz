<?php
// =====================================================================
// includes/exam_sms.php — پیامک اعلام امتحان به اولیا
//
// گیرنده‌ی هر دانش‌آموز (students.exam_sms_recipient، تنظیم‌شده در «گیرنده‌ی پیامک امتحان»):
//   auto   ← مادر، و اگر شماره‌ی مادر ثبت نبود (یا موبایل معتبر نبود) پدر   (پیش‌فرض)
//   mother ← فقط مادر      father ← فقط پدر      both ← هر دو      none ← ارسال نشود
// متن پیامک:
//   امتحان میان‌ترم   (یا پایان‌ترم)
//   دوشنبه ۲۰ آبان
//   آموزشگاه زبان امروز
// هر شماره فقط یک بار پیامک می‌گیرد (مثلاً دو فرزند یک خانواده در یک کلاس).
// =====================================================================
require_once __DIR__ . '/ui.php';
require_once __DIR__ . '/SmsProvider.php';

const EXAM_TYPES = ['midterm' => 'میان‌ترم', 'final' => 'پایان ترم'];

const EXAM_SMS_SCHOOL = 'آموزشگاه زبان امروز';   // آخرین خط متن پیامک

const EXAM_SMS_MODES = [
    'auto'   => 'خودکار: مادر، و اگر نبود پدر',
    'mother' => 'فقط شماره‌ی مادر',
    'father' => 'فقط شماره‌ی پدر',
    'both'   => 'هر دو شماره',
    'none'   => 'عدم ارسال پیامک',
];

/** موبایل معتبر (۰۹xxxxxxxxx) یا رشته‌ی خالی */
function exam_sms_norm_phone(?string $p): string
{
    $d = preg_replace('/\D+/', '', ui_en_digits((string)$p));
    if (strlen($d) === 10 && $d[0] === '9') $d = '0' . $d;
    return preg_match('/^09\d{9}$/', $d) ? $d : '';
}

/** گیرنده‌های پیامک یک دانش‌آموز بر اساس تنظیم او */
function exam_sms_phones_for(string $mode, ?string $mother, ?string $father): array
{
    $m = exam_sms_norm_phone($mother); $f = exam_sms_norm_phone($father);
    return match ($mode) {
        'none'   => [],
        'mother' => $m !== '' ? [$m] : [],
        'father' => $f !== '' ? [$f] : [],
        'both'   => array_values(array_unique(array_filter([$m, $f]))),
        default  => $m !== '' ? [$m] : ($f !== '' ? [$f] : []),
    };
}

/** دانش‌آموزان فعال یک کلاس همراه با گیرنده‌های محاسبه‌شده */
function exam_sms_class_recipients(PDO $pdo, int $classId): array
{
    $hasCol = true;
    try { $pdo->query("SELECT exam_sms_recipient FROM students LIMIT 1"); } catch (Throwable $e) { $hasCol = false; }
    $modeCol = $hasCol ? 's.exam_sms_recipient' : "'auto'";
    $st = $pdo->prepare("
        SELECT s.id, s.full_name, $modeCol AS mode,
               MAX(NULLIF(u.mother_phone, '')) AS mother_phone, MAX(NULLIF(u.father_phone, '')) AS father_phone
        FROM class_students cs
        JOIN students s ON s.id = cs.student_id
        LEFT JOIN student_parent sp ON sp.student_id = s.id
        LEFT JOIN users u ON u.id = sp.parent_user_id
        WHERE cs.class_id = ? AND cs.is_active = 1 AND s.is_active = 1
        GROUP BY s.id, s.full_name" . ($hasCol ? ', s.exam_sms_recipient' : '') . "
        ORDER BY s.full_name
    ");
    $st->execute([$classId]);
    $rows = $st->fetchAll();
    foreach ($rows as &$r) $r['phones'] = exam_sms_phones_for((string)$r['mode'], $r['mother_phone'], $r['father_phone']);
    unset($r);
    return $rows;
}

/** «۲۰ آبان» از تاریخ میلادی */
function exam_sms_jalali_day_month(string $ymd): string
{
    $f = new IntlDateFormatter('fa_IR@calendar=persian', IntlDateFormatter::FULL, IntlDateFormatter::FULL, 'Asia/Tehran',
        IntlDateFormatter::TRADITIONAL, 'd MMMM');
    return (string)$f->format(strtotime($ymd));
}

function exam_sms_text(array $exam, string $appName): string
{
    $school = EXAM_SMS_SCHOOL;   // طبق متن مصوب پیامک: «آموزشگاه زبان امروز»
    return 'امتحان ' . (EXAM_TYPES[$exam['exam_type']] ?? '') . "\n"
         . ui_weekday_fa($exam['exam_date']) . ' ' . exam_sms_jalali_day_month($exam['exam_date']) . "\n"
         . $school;
}

/**
 * ارسال پیامک اعلام امتحان. هر شماره فقط یک بار. رکورد همه در sms_logs ثبت می‌شود.
 * اگر سرویس پیامک در تنظیمات فعال نباشد، رکوردها «pending» می‌مانند و ارسال واقعی انجام نمی‌شود.
 * @return array{recipients:int, sent:int, failed:int, pending:int, no_phone:int, text:string}
 */
function exam_sms_send(PDO $pdo, int $examId): array
{
    $st = $pdo->prepare("SELECT * FROM class_exams WHERE id = ?");
    $st->execute([$examId]);
    $exam = $st->fetch();
    if (!$exam) throw new RuntimeException('امتحان پیدا نشد.');

    $settings = get_settings();
    $text     = exam_sms_text($exam, $settings['app_name'] ?? 'زبان امروز');
    $enabled  = !empty($settings['sms_enabled']) && !empty($settings['sms_provider']);
    $provider = $enabled ? new SmsProvider($pdo, $settings) : null;

    $seen = []; $res = ['recipients' => 0, 'sent' => 0, 'failed' => 0, 'pending' => 0, 'no_phone' => 0, 'text' => $text];
    foreach (exam_sms_class_recipients($pdo, (int)$exam['class_id']) as $s) {
        if ($s['mode'] !== 'none' && !$s['phones']) $res['no_phone']++;
        foreach ($s['phones'] as $phone) {
            if (isset($seen[$phone])) continue;
            $seen[$phone] = true; $res['recipients']++;
            $pdo->prepare("INSERT INTO sms_logs (student_id, recipient_phone, type, message_text, status) VALUES (?,?,'exam_announce',?, 'pending')")
                ->execute([$s['id'], $phone, $text]);
            $logId = (int)$pdo->lastInsertId();
            if ($provider) {
                try {
                    $r = $provider->sendScoreSms($phone, $text);
                } catch (Throwable $e) {      // قطعی اینترنت/پنل پیامکی: ثبت به‌عنوان ناموفق، بدون توقف بقیه
                    $r = ['success' => false, 'raw' => 'exception: ' . $e->getMessage()];
                }
                $status = !empty($r['success']) ? 'sent' : 'failed';
                $pdo->prepare("UPDATE sms_logs SET status=?, provider_response=? WHERE id=?")->execute([$status, $r['raw'] ?? null, $logId]);
                $res[$status]++;
            } else {
                $res['pending']++;
            }
        }
    }
    try {
        $pdo->prepare("UPDATE class_exams SET sms_sent_at = NOW(), sms_count = ? WHERE id = ?")->execute([$res['recipients'], $examId]);
    } catch (Throwable $e) { /* migration 11 هنوز اجرا نشده */ }
    return $res;
}
