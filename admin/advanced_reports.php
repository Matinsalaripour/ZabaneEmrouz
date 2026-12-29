<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/ClassSchedule.php';
require_once __DIR__ . '/../includes/ui.php';
require_once __DIR__ . '/../includes/student_avatar.php';
require_role(['admin']); // گزارشات پیشرفته فقط برای مدیر

function advanced_report_mobile_number(?string $phone): ?string
{
    $digits = preg_replace('/\D+/', '', ui_en_digits((string)$phone));
    if (str_starts_with($digits, '0098')) $digits = substr($digits, 4);
    elseif (str_starts_with($digits, '98')) $digits = substr($digits, 2);
    if (strlen($digits) === 10 && $digits[0] === '9') $digits = '0' . $digits;
    return preg_match('/^09[0-9]{9}$/', $digits) ? $digits : null;
}

$settings = get_settings();
$appName  = $settings['app_name'] ?? 'آموزشگاه زبان';

$reportType = $_GET['report'] ?? 'dropout_unpaid';
$fromDate   = $_GET['from'] ?? date('Y-m-01');
$toDate     = $_GET['to'] ?? date('Y-m-d');
$classId    = (int)($_GET['class_id'] ?? 0);
$teacherId  = (int)($_GET['teacher_id'] ?? 0);
$termId     = (int)($_GET['term_id'] ?? 0);
$finStatus  = $_GET['fin_status'] ?? ''; // '', unpaid, partial, paid
$attStatus  = $_GET['att_status'] ?? ''; // '', present, absent, excused, late

$classes  = $pdo->query("SELECT id, name FROM classes ORDER BY name")->fetchAll();
$teachersList = $pdo->query("SELECT t.id, u.full_name FROM teachers t JOIN users u ON u.id=t.user_id WHERE u.is_active=1 ORDER BY u.full_name")->fetchAll();
$termsList = $pdo->query("SELECT id, title FROM terms ORDER BY id DESC")->fetchAll();

// گروه‌بندی نوع گزارش‌ها برای منوی کشویی
$reportGroups = [
    'گزارش‌های عمومی' => [
        'dropout_unpaid'   => 'انصراف به دلیل بدهی شهریه',
        'seats_available'  => 'ظرفیت خالی هر کلاس',
        'mobile_phones'    => 'شماره موبایل دانش‌آموزان و اولیا',
    ],
    'گزارش‌های آموزشی' => [
        'avg_score_class'   => 'میانگین نمره هر کلاس',
        'avg_score_teacher' => 'میانگین نمره هر معلم',
        'student_scores'    => 'نمرات هر دانش‌آموز',
        'homework_done'     => 'تعداد تکالیف انجام‌شده',
        'homework_pending'  => 'تعداد تکالیف انجام‌نشده',
        'attendance_report' => 'گزارش حضور و غیاب',
        'student_absences'  => 'غیبت‌های هر دانش‌آموز',
        'lateness_report'   => 'گزارش تأخیرها',
        'attendance_class_summary' => 'خلاصه حضور و غیاب هر کلاس',
        'excessive_absence' => 'دانش‌آموزان با غیبت بیش از حد',
        'leitner_activity' => 'فعالیت جعبه لایتنر',
        'quiz_results'     => 'نتایج آزمون تستی',
    ],
    'گزارش‌های پیامکی' => [
        'sms_total'   => 'تعداد کل پیامک‌های ارسالی',
        'sms_failed'  => 'پیامک‌های ناموفق',
        'sms_last_per_student' => 'تاریخ آخرین پیامک هر دانش‌آموز',
    ],
    'گزارش‌های اپلیکیشن' => [
        'last_login'      => 'آخرین ورود هر کاربر',
        'no_app_install'  => 'کاربران بدون نصب اپلیکیشن',
        'inactive_week'   => 'دانش‌آموزان بدون استفاده از اپ (بیش از یک هفته)',
    ],
    'گزارش‌های معلمان' => [
        'teacher_class_count'   => 'تعداد کلاس‌های هر معلم',
        'teacher_student_count' => 'تعداد دانش‌آموزان هر معلم',
        'teacher_hours'         => 'ساعات تدریس',
        'teacher_salary_payable'=> 'حقوق قابل پرداخت',
        'teacher_last_evaluation' => 'آخرین تاریخ ثبت ارزشیابی توسط معلم',
    ],
];

// =====================================================================
// داده‌های هر گزارش — فقط بلوک گزارش انتخاب‌شده اجرا می‌شود (برای سرعت)
// =====================================================================
$rows = []; $summary = [];
$reportError = '';

// ---------- ۱) انصراف به دلیل بدهی شهریه ----------
if ($reportType === 'dropout_unpaid') {
    $sql = "SELECT s.id, s.full_name, s.national_code, s.withdrawn_debt_flagged_at
            FROM students s WHERE s.is_active=0 AND s.withdrawn_debt_flagged_at IS NOT NULL";
    $params = [];
    if ($fromDate && $toDate) { $sql .= " AND DATE(s.withdrawn_debt_flagged_at) BETWEEN ? AND ?"; $params = [$fromDate, $toDate]; }
    $sql .= " ORDER BY s.withdrawn_debt_flagged_at DESC";
    $stmt = $pdo->prepare($sql); $stmt->execute($params);
    $rows = $stmt->fetchAll();
    $summary['کل'] = count($rows);
}

// ---------- ۲) ظرفیت خالی هر کلاس ----------
if ($reportType === 'seats_available') {
    $sql = "SELECT c.id, c.name, c.capacity,
            (SELECT COUNT(*) FROM class_students cs WHERE cs.class_id=c.id AND cs.is_active=1) AS enrolled
            FROM classes c WHERE c.is_active=1";
    $params = [];
    if ($classId) { $sql .= " AND c.id=?"; $params[] = $classId; }
    if ($teacherId) { $sql .= " AND c.teacher_id=?"; $params[] = $teacherId; }
    if ($termId) { $sql .= " AND c.term_id=?"; $params[] = $termId; }
    $sql .= " ORDER BY c.name";
    $stmt = $pdo->prepare($sql); $stmt->execute($params);
    foreach ($stmt->fetchAll() as $r) {
        $r['available'] = max(0, (int)$r['capacity'] - (int)$r['enrolled']);
        $rows[] = $r;
    }
}

// ---------- ۳) میانگین نمره هر کلاس ----------
if ($reportType === 'avg_score_class') {
    $sql = "SELECT c.id, c.name, AVG(ts.total_score) AS avg_score, COUNT(ts.id) AS cnt
            FROM classes c JOIN term_scores ts ON ts.class_id=c.id
            WHERE 1=1";
    $params = [];
    if ($classId) { $sql .= " AND c.id=?"; $params[] = $classId; }
    if ($teacherId) { $sql .= " AND c.teacher_id=?"; $params[] = $teacherId; }
    if ($termId) { $sql .= " AND ts.term_id=?"; $params[] = $termId; }
    $sql .= " GROUP BY c.id ORDER BY avg_score DESC";
    $stmt = $pdo->prepare($sql); $stmt->execute($params);
    $rows = $stmt->fetchAll();
}

// ---------- ۴) میانگین نمره هر معلم ----------
if ($reportType === 'avg_score_teacher') {
    $sql = "SELECT u.full_name AS teacher_name, AVG(ts.total_score) AS avg_score, COUNT(ts.id) AS cnt
            FROM term_scores ts
            JOIN classes c ON c.id = ts.class_id
            JOIN teachers t ON t.id = c.teacher_id
            JOIN users u ON u.id = t.user_id
            WHERE 1=1";
    $params = [];
    if ($teacherId) { $sql .= " AND t.id=?"; $params[] = $teacherId; }
    if ($termId) { $sql .= " AND ts.term_id=?"; $params[] = $termId; }
    $sql .= " GROUP BY t.id ORDER BY avg_score DESC";
    $stmt = $pdo->prepare($sql); $stmt->execute($params);
    $rows = $stmt->fetchAll();
}

// ---------- ۵) نمرات هر دانش‌آموز (نیازمند جستجو، چون همه دانش‌آموزان با هم زیاد است) ----------
$studentQ = trim($_GET['student_q'] ?? '');
if ($reportType === 'student_scores') {
    if ($studentQ !== '') {
        $sql = "SELECT ts.*, s.full_name AS student_name, s.avatar AS student_avatar, c.name AS class_name
                FROM term_scores ts
                JOIN students s ON s.id = ts.student_id
                JOIN classes c ON c.id = ts.class_id
                WHERE s.full_name LIKE ?";
        $params = ["%$studentQ%"];
        if ($classId) { $sql .= " AND ts.class_id=?"; $params[] = $classId; }
        if ($termId) { $sql .= " AND ts.term_id=?"; $params[] = $termId; }
        $sql .= " ORDER BY ts.updated_at DESC";
        $stmt = $pdo->prepare($sql); $stmt->execute($params);
        $rows = $stmt->fetchAll();
    }
}

// ---------- ۶) تعداد تکالیف انجام‌شده / انجام‌نشده ----------
// توجه: وضعیت «انجام‌نشده» شامل هر دو حالت status='pending' (اصلاً چک
// نشده) و status='late' (با تأخیر تحویل داده شده، که باز هم به‌موقع
// انجام نشده) در نظر گرفته می‌شود، تا گزارش واقع‌بینانه باشد.
if (in_array($reportType, ['homework_done', 'homework_pending'], true)) {
    $statusFilter = $reportType === 'homework_done' ? "hs.status = 'done'" : "hs.status IN ('pending','late','incomplete')";
    $sql = "SELECT c.name AS class_name, h.title, h.session_date, h.due_date,
            COUNT(hs.id) AS cnt
            FROM homework h
            JOIN classes c ON c.id = h.class_id
            LEFT JOIN homework_submissions hs ON hs.homework_id = h.id AND $statusFilter
            WHERE 1=1";
    $params = [];
    if ($classId) { $sql .= " AND h.class_id=?"; $params[] = $classId; }
    if ($fromDate && $toDate) { $sql .= " AND h.session_date BETWEEN ? AND ?"; $params[] = $fromDate; $params[] = $toDate; }
    $sql .= " GROUP BY h.id ORDER BY h.session_date DESC";
    $stmt = $pdo->prepare($sql); $stmt->execute($params);
    $rows = $stmt->fetchAll();
    $summary['مجموع'] = array_sum(array_column($rows, 'cnt'));
}

// ---------- ۷) گزارش حضور و غیاب (کلی، با فیلترها) ----------
if ($reportType === 'attendance_report') {
    $sql = "SELECT a.status, COUNT(*) AS cnt
            FROM attendance a
            JOIN class_sessions cs ON cs.id = a.session_id
            JOIN classes c ON c.id = cs.class_id
            WHERE 1=1";
    $params = [];
    if ($classId) { $sql .= " AND c.id=?"; $params[] = $classId; }
    if ($teacherId) { $sql .= " AND c.teacher_id=?"; $params[] = $teacherId; }
    if ($fromDate && $toDate) { $sql .= " AND cs.session_date BETWEEN ? AND ?"; $params[] = $fromDate; $params[] = $toDate; }
    $sql .= " GROUP BY a.status";
    $stmt = $pdo->prepare($sql); $stmt->execute($params);
    $rows = $stmt->fetchAll();
    foreach ($rows as $r) { $summary[$r['status']] = (int)$r['cnt']; }
}

// ---------- ۸) غیبت‌های هر دانش‌آموز (نیازمند جستجو) ----------
if ($reportType === 'student_absences') {
    if ($studentQ !== '') {
        $sql = "SELECT s.full_name AS student_name, s.avatar AS student_avatar, c.name AS class_name, cs.session_date, a.status, a.late_minutes
                FROM attendance a
                JOIN students s ON s.id = a.student_id
                JOIN class_sessions cs ON cs.id = a.session_id
                JOIN classes c ON c.id = cs.class_id
                WHERE s.full_name LIKE ? AND a.status IN ('absent','excused')";
        $params = ["%$studentQ%"];
        if ($classId) { $sql .= " AND c.id=?"; $params[] = $classId; }
        if ($fromDate && $toDate) { $sql .= " AND cs.session_date BETWEEN ? AND ?"; $params[] = $fromDate; $params[] = $toDate; }
        $sql .= " ORDER BY cs.session_date DESC";
        $stmt = $pdo->prepare($sql); $stmt->execute($params);
        $rows = $stmt->fetchAll();
    }
}

// ---------- ۹) گزارش تأخیرها ----------
if ($reportType === 'lateness_report') {
    $sql = "SELECT s.full_name AS student_name, s.avatar AS student_avatar, c.name AS class_name, cs.session_date, a.late_minutes
            FROM attendance a
            JOIN students s ON s.id = a.student_id
            JOIN class_sessions cs ON cs.id = a.session_id
            JOIN classes c ON c.id = cs.class_id
            WHERE a.status='late'";
    $params = [];
    if ($classId) { $sql .= " AND c.id=?"; $params[] = $classId; }
    if ($teacherId) { $sql .= " AND c.teacher_id=?"; $params[] = $teacherId; }
    if ($fromDate && $toDate) { $sql .= " AND cs.session_date BETWEEN ? AND ?"; $params[] = $fromDate; $params[] = $toDate; }
    $sql .= " ORDER BY cs.session_date DESC";
    $stmt = $pdo->prepare($sql); $stmt->execute($params);
    $rows = $stmt->fetchAll();
}

// ---------- ۱۰) خلاصه حضور و غیاب هر کلاس ----------
if ($reportType === 'attendance_class_summary') {
    $sql = "SELECT c.id, c.name,
            SUM(a.status='present') AS present_cnt, SUM(a.status='absent') AS absent_cnt,
            SUM(a.status='excused') AS excused_cnt, SUM(a.status='late') AS late_cnt,
            COUNT(a.id) AS total_cnt
            FROM classes c
            JOIN class_sessions cs ON cs.class_id = c.id
            JOIN attendance a ON a.session_id = cs.id
            WHERE 1=1";
    $params = [];
    if ($classId) { $sql .= " AND c.id=?"; $params[] = $classId; }
    if ($teacherId) { $sql .= " AND c.teacher_id=?"; $params[] = $teacherId; }
    if ($fromDate && $toDate) { $sql .= " AND cs.session_date BETWEEN ? AND ?"; $params[] = $fromDate; $params[] = $toDate; }
    $sql .= " GROUP BY c.id ORDER BY c.name";
    $stmt = $pdo->prepare($sql); $stmt->execute($params);
    $rows = $stmt->fetchAll();
}

// ---------- ۱۱) دانش‌آموزان با غیبت بیش از حد ----------
$excessiveThreshold = (int)($_GET['excessive_threshold'] ?? 3);
if ($reportType === 'excessive_absence') {
    $sql = "SELECT s.id, s.full_name, s.avatar, COUNT(a.id) AS absence_cnt
            FROM attendance a
            JOIN students s ON s.id = a.student_id
            JOIN class_sessions cs ON cs.id = a.session_id
            JOIN classes c ON c.id = cs.class_id
            WHERE a.status IN ('absent','excused')";
    $params = [];
    if ($classId) { $sql .= " AND c.id=?"; $params[] = $classId; }
    if ($fromDate && $toDate) { $sql .= " AND cs.session_date BETWEEN ? AND ?"; $params[] = $fromDate; $params[] = $toDate; }
    $sql .= " GROUP BY s.id HAVING absence_cnt >= ? ORDER BY absence_cnt DESC";
    $params[] = $excessiveThreshold;
    $stmt = $pdo->prepare($sql); $stmt->execute($params);
    $rows = $stmt->fetchAll();
}

// ---------- ۱۲) تعداد کل پیامک‌های ارسالی ----------
if ($reportType === 'sms_total') {
    $sql = "SELECT type, status, COUNT(*) AS cnt FROM sms_logs WHERE 1=1";
    $params = [];
    if ($fromDate && $toDate) { $sql .= " AND DATE(created_at) BETWEEN ? AND ?"; $params = [$fromDate, $toDate]; }
    $sql .= " GROUP BY type, status ORDER BY type";
    $stmt = $pdo->prepare($sql); $stmt->execute($params);
    $rows = $stmt->fetchAll();
    $summary['کل ارسالی'] = array_sum(array_column($rows, 'cnt'));
}

// ---------- ۱۳) پیامک‌های ناموفق ----------
if ($reportType === 'sms_failed') {
    $sql = "SELECT sl.*, s.full_name AS student_name, s.avatar AS student_avatar
            FROM sms_logs sl LEFT JOIN students s ON s.id = sl.student_id
            WHERE sl.status='failed'";
    $params = [];
    if ($fromDate && $toDate) { $sql .= " AND DATE(sl.created_at) BETWEEN ? AND ?"; $params = [$fromDate, $toDate]; }
    $sql .= " ORDER BY sl.created_at DESC LIMIT 200";
    $stmt = $pdo->prepare($sql); $stmt->execute($params);
    $rows = $stmt->fetchAll();
    $summary['تعداد ناموفق'] = count($rows);
}

// ---------- ۱۴) تاریخ آخرین پیامک هر دانش‌آموز (نیازمند جستجو چون تعداد دانش‌آموزان زیاد است) ----------
if ($reportType === 'sms_last_per_student') {
    if ($studentQ !== '') {
        $sql = "SELECT s.id, s.full_name, s.avatar, MAX(sl.created_at) AS last_sms_at,
                (SELECT sl2.status FROM sms_logs sl2 WHERE sl2.student_id=s.id ORDER BY sl2.created_at DESC LIMIT 1) AS last_status
                FROM students s
                LEFT JOIN sms_logs sl ON sl.student_id = s.id
                WHERE s.full_name LIKE ?
                GROUP BY s.id
                ORDER BY last_sms_at DESC";
        $stmt = $pdo->prepare($sql); $stmt->execute(["%$studentQ%"]);
        $rows = $stmt->fetchAll();
    }
}

// ---------- ۱۵) آخرین ورود هر کاربر ----------
$roleFilter = $_GET['role_filter'] ?? '';
if ($reportType === 'last_login') {
    $sql = "SELECT id, full_name, role, last_seen FROM users WHERE is_active=1";
    $params = [];
    if ($roleFilter !== '' && in_array($roleFilter, ['admin','teacher','parent','secretary'], true)) {
        $sql .= " AND role=?"; $params[] = $roleFilter;
    }
    $sql .= " ORDER BY last_seen IS NULL, last_seen DESC";
    $stmt = $pdo->prepare($sql); $stmt->execute($params);
    $rows = $stmt->fetchAll();
}

// ---------- ۱۶) کاربران بدون نصب اپلیکیشن ----------
// توجه: چون اطلاعاتی مبنی بر «نصب PWA/اپلیکیشن» به‌صورت جداگانه در دیتابیس
// ذخیره نمی‌شود، این گزارش با نزدیک‌ترین معیار موجود تخمین زده می‌شود:
// کاربرانی که هرگز last_seen ثبت نشده (یعنی هیچ‌وقت وارد اپلیکیشن نشده‌اند).
if ($reportType === 'no_app_install') {
    $sql = "SELECT id, full_name, role, username, phone FROM users WHERE is_active=1 AND last_seen IS NULL";
    $params = [];
    if ($roleFilter !== '' && in_array($roleFilter, ['admin','teacher','parent','secretary'], true)) {
        $sql .= " AND role=?"; $params[] = $roleFilter;
    }
    $sql .= " ORDER BY full_name";
    $stmt = $pdo->prepare($sql); $stmt->execute($params);
    $rows = $stmt->fetchAll();
    $summary['کل'] = count($rows);
}

// ---------- دانش‌آموزانی که بیش از یک هفته اپ را باز/استفاده نکرده‌اند ----------
// توجه: دانش‌آموزان خودشان حساب کاربری جداگانه ندارند و از طریق حساب
// والدشان وارد اپلیکیشن می‌شوند؛ بنابراین «استفاده از اپ» برای هر
// دانش‌آموز از طریق آخرین بازدید (last_seen) والدینِ متصل به او تخمین
// زده می‌شود: جدیدترین last_seen بین همه‌ی والدینِ آن دانش‌آموز در نظر
// گرفته می‌شود. اگر هیچ‌کدام از والدین تاکنون وارد نشده باشند (last_seen
// همه خالی)، آن دانش‌آموز هم در این گزارش «بدون بازدید» نمایش داده می‌شود.
if ($reportType === 'inactive_week') {
    $sql = "
        SELECT s.id, s.full_name, s.avatar, s.phone,
            (SELECT MAX(u.last_seen) FROM student_parent sp JOIN users u ON u.id = sp.parent_user_id WHERE sp.student_id = s.id) AS last_parent_seen
        FROM students s
        WHERE s.is_active = 1
        HAVING last_parent_seen IS NULL OR last_parent_seen < (NOW() - INTERVAL 7 DAY)
        ORDER BY last_parent_seen IS NULL DESC, last_parent_seen ASC
    ";
    $rows = $pdo->query($sql)->fetchAll();
    $summary['کل'] = count($rows);
}

// ---------- شماره‌های موبایلِ دانش‌آموزان و اولیا ----------
if ($reportType === 'mobile_phones') {
    $sql = "
        SELECT s.id AS student_id, s.full_name AS student_name, s.avatar, 'دانش‌آموز' AS contact_type, s.phone AS phone
        FROM students s WHERE s.is_active = 1
        UNION ALL
        SELECT s.id, s.full_name, s.avatar, 'پدر', u.father_phone
        FROM students s JOIN student_parent sp ON sp.student_id = s.id
        JOIN users u ON u.id = sp.parent_user_id
        WHERE s.is_active = 1
        UNION ALL
        SELECT s.id, s.full_name, s.avatar, 'مادر', u.mother_phone
        FROM students s JOIN student_parent sp ON sp.student_id = s.id
        JOIN users u ON u.id = sp.parent_user_id
        WHERE s.is_active = 1
        ORDER BY student_name, contact_type
    ";
    $phoneRows = $pdo->query($sql)->fetchAll();
    $uniquePhones = [];
    foreach ($phoneRows as $phoneRow) {
        $mobile = advanced_report_mobile_number($phoneRow['phone'] ?? null);
        if ($mobile === null) continue;
        $key = $phoneRow['student_id'] . ':' . $phoneRow['contact_type'] . ':' . $mobile;
        $uniquePhones[$key] = [
            'student_name' => $phoneRow['student_name'],
            'avatar' => $phoneRow['avatar'] ?? null,
            'contact_type' => $phoneRow['contact_type'],
            'phone' => $mobile,
        ];
    }
    $rows = array_values($uniquePhones);
    $summary['کل'] = count($rows);
}

// ---------- فعالیت جعبه‌ی لایتنر ----------
if ($reportType === 'leitner_activity') {
    try {
        $pdo->query("SELECT 1 FROM user_feature_usage LIMIT 1");
    } catch (PDOException $e) {
        error_log('Leitner activity report table check failed (SQLSTATE ' . $e->getCode() . '): ' . $e->getMessage());
        $reportError = 'جدول ثبت فعالیت‌ها در دسترس نیست؛ فایل migration مربوط به فعالیت دانش‌آموزان را اجرا کنید.';
    }
    if ($reportError === '') {
        $sql = "
            SELECT s.full_name AS student_name, s.avatar, class_names.class_names,
                   COUNT(DISTINCT u.usage_date) AS active_days, SUM(u.opens) AS opens,
                   SUM(u.seconds) AS seconds, MAX(u.last_at) AS last_at
            FROM user_feature_usage u
            JOIN students s ON s.id = u.student_id
            LEFT JOIN (
                SELECT cs.student_id, GROUP_CONCAT(DISTINCT c.name ORDER BY c.name SEPARATOR '، ') AS class_names
                FROM class_students cs JOIN classes c ON c.id = cs.class_id
                WHERE cs.is_active = 1
                GROUP BY cs.student_id
            ) class_names ON class_names.student_id = s.id
            WHERE u.feature = 'leitner' AND u.student_id > 0 AND s.is_active = 1
              AND u.usage_date BETWEEN ? AND ?
        ";
        $params = [$fromDate, $toDate];
        if ($classId) {
            $sql .= " AND EXISTS (SELECT 1 FROM class_students cs WHERE cs.student_id = s.id AND cs.class_id = ? AND cs.is_active = 1)";
            $params[] = $classId;
        }
        $sql .= " GROUP BY s.id, s.full_name, s.avatar, class_names.class_names ORDER BY s.full_name";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll();
    }
}

// ---------- نتیجه‌ی آزمون‌های تکمیل‌شده ----------
if ($reportType === 'quiz_results') {
    try {
        $pdo->query("SELECT 1 FROM quiz_attempts LIMIT 1");
        $pdo->query("SELECT 1 FROM leitner_books LIMIT 1");
    } catch (PDOException $e) {
        error_log('Quiz results report table check failed (SQLSTATE ' . $e->getCode() . '): ' . $e->getMessage());
        $reportError = 'جدول‌های آزمون تستی در دسترس نیستند؛ migrationهای آزمون را اجرا کنید.';
    }
    if ($reportError === '') {
        $sql = "
            SELECT s.id AS student_id, s.full_name AS student_name, s.avatar, b.title AS book_title,
                   qa.lesson, qa.total, qa.correct, qa.started_at, qa.finished_at,
                   class_names.class_names
            FROM quiz_attempts qa
            JOIN students s ON s.id = qa.student_id
            LEFT JOIN leitner_books b ON b.id = qa.book_id
            LEFT JOIN (
                SELECT cs.student_id, GROUP_CONCAT(DISTINCT c.name ORDER BY c.name SEPARATOR '، ') AS class_names
                FROM class_students cs JOIN classes c ON c.id = cs.class_id
                WHERE cs.is_active = 1
                GROUP BY cs.student_id
            ) class_names ON class_names.student_id = s.id
            WHERE qa.finished_at IS NOT NULL AND s.is_active = 1
              AND DATE(qa.finished_at) BETWEEN ? AND ?
        ";
        $params = [$fromDate, $toDate];
        if ($classId) {
            $sql .= " AND EXISTS (SELECT 1 FROM class_students cs WHERE cs.student_id = s.id AND cs.class_id = ? AND cs.is_active = 1)";
            $params[] = $classId;
        }
        $sql .= " ORDER BY qa.finished_at DESC";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll();
        $summary['کل'] = count($rows);
    }
}

// ---------- ۱۷) تعداد کلاس‌های هر معلم ----------
if ($reportType === 'teacher_class_count') {
    $sql = "SELECT u.full_name AS teacher_name,
            COUNT(c.id) AS class_count
            FROM teachers t JOIN users u ON u.id=t.user_id
            LEFT JOIN classes c ON c.teacher_id = t.id AND c.is_active=1
            WHERE u.is_active=1";
    $params = [];
    if ($teacherId) { $sql .= " AND t.id=?"; $params[] = $teacherId; }
    $sql .= " GROUP BY t.id ORDER BY class_count DESC";
    $stmt = $pdo->prepare($sql); $stmt->execute($params);
    $rows = $stmt->fetchAll();
}

// ---------- ۱۸) تعداد دانش‌آموزان هر معلم ----------
if ($reportType === 'teacher_student_count') {
    $sql = "SELECT u.full_name AS teacher_name,
            COUNT(DISTINCT cs.student_id) AS student_count
            FROM teachers t JOIN users u ON u.id=t.user_id
            LEFT JOIN classes c ON c.teacher_id = t.id AND c.is_active=1
            LEFT JOIN class_students cs ON cs.class_id = c.id AND cs.is_active=1
            WHERE u.is_active=1";
    $params = [];
    if ($teacherId) { $sql .= " AND t.id=?"; $params[] = $teacherId; }
    $sql .= " GROUP BY t.id ORDER BY student_count DESC";
    $stmt = $pdo->prepare($sql); $stmt->execute($params);
    $rows = $stmt->fetchAll();
}

// ---------- ۱۹) ساعات تدریس ----------
// مدت هر جلسه از روی «برنامه‌ی هفتگیِ» کلاس (جدول class_days) و روز هفته‌ی همان
// جلسه محاسبه می‌شود؛ برای کلاس‌های چرخشی، نوع هفته‌ی (صبح/بعدازظهر) همان تاریخ
// جلسه در نظر گرفته می‌شود. یعنی دقیقاً هم‌روش «حقوق من» در پنل معلم.
// (ستون‌های قدیمی classes.start_time/end_time خالی‌اند و دیگر استفاده نمی‌شوند.)
if ($reportType === 'teacher_hours') {
    $sql = "SELECT c.id AS class_id, u.full_name AS teacher_name, c.name AS class_name,
            c.schedule_type, c.rotation_anchor_date, c.rotation_anchor_week
            FROM classes c
            JOIN teachers t ON t.id = c.teacher_id
            JOIN users u ON u.id = t.user_id
            WHERE c.is_active=1";
    $params = [];
    if ($teacherId) { $sql .= " AND t.id=?"; $params[] = $teacherId; }
    if ($classId) { $sql .= " AND c.id=?"; $params[] = $classId; }
    $sql .= " ORDER BY u.full_name";
    $stmt = $pdo->prepare($sql); $stmt->execute($params);
    $hourClasses = $stmt->fetchAll();

    $hourClassIds = array_map(fn($c) => (int)$c['class_id'], $hourClasses);
    $hourDaysMap  = $hourClassIds ? ClassSchedule::loadDaysMap($pdo, $hourClassIds) : [];

    // جلسات برگزارشده (is_held=1) هر کلاس در بازه‌ی انتخابی
    $heldByClass = [];
    if ($hourClassIds) {
        $in = implode(',', array_fill(0, count($hourClassIds), '?'));
        $sessSql = "SELECT class_id, session_date FROM class_sessions WHERE is_held=1 AND class_id IN ($in)";
        $sessParams = $hourClassIds;
        if ($fromDate && $toDate) { $sessSql .= " AND session_date BETWEEN ? AND ?"; $sessParams[] = $fromDate; $sessParams[] = $toDate; }
        $st2 = $pdo->prepare($sessSql); $st2->execute($sessParams);
        foreach ($st2->fetchAll() as $sr) { $heldByClass[(int)$sr['class_id']][] = $sr['session_date']; }
    }

    foreach ($hourClasses as $hc) {
        $cid = (int)$hc['class_id'];
        $dates = $heldByClass[$cid] ?? [];
        $totalMin = 0;
        foreach ($dates as $dt) {
            $totalMin += ClassSchedule::sessionMinutes($hc, $hourDaysMap[$cid] ?? [], $dt);
        }
        $count = count($dates);
        $r = [
            'teacher_name'  => $hc['teacher_name'],
            'class_name'    => $hc['class_name'],
            'sessions_held' => $count,
            // میانگین مدت هر جلسه (برای کلاس چرخشی ممکن است بین هفته‌ها فرق کند)
            'session_hours' => $count > 0 ? round(($totalMin / $count) / 60, 2) : 0,
            'total_hours'   => round($totalMin / 60, 1),
        ];
        $rows[] = $r;
    }
}

// ---------- ۲۰) حقوق قابل پرداخت ----------
if ($reportType === 'teacher_salary_payable') {
    $sql = "SELECT u.full_name AS teacher_name,
            COALESCE(SUM(sp.amount),0) AS paid_total
            FROM teachers t JOIN users u ON u.id=t.user_id
            LEFT JOIN teacher_salary_payments sp ON sp.teacher_id = t.id AND sp.deleted_at IS NULL";
    $params = [];
    if ($fromDate && $toDate) { $sql .= " AND sp.pay_date BETWEEN ? AND ?"; $params = [$fromDate, $toDate]; }
    $sql .= " WHERE u.is_active=1";
    if ($teacherId) { $sql .= " AND t.id=?"; $params[] = $teacherId; }
    $sql .= " GROUP BY t.id ORDER BY u.full_name";
    $stmt = $pdo->prepare($sql); $stmt->execute($params);
    $rows = $stmt->fetchAll();
}

// ---------- آخرین تاریخ ثبت ارزشیابی توسط معلم ----------
// برای هر معلم، جدیدترین زمان ثبت‌شده در daily_evaluations (ستون
// recorded_by = آی‌دی کاربرِ معلم) نشان داده می‌شود تا مدیر ببیند کدام
// معلمان مدتی است ارزشیابی روزانه ثبت نکرده‌اند.
if ($reportType === 'teacher_last_evaluation') {
    $sql = "
        SELECT u.full_name AS teacher_name,
            (SELECT MAX(de.created_at) FROM daily_evaluations de WHERE de.recorded_by = u.id) AS last_evaluation_at
        FROM teachers t JOIN users u ON u.id = t.user_id
        WHERE u.is_active = 1
    ";
    $params = [];
    if ($teacherId) { $sql .= " AND t.id=?"; $params[] = $teacherId; }
    $sql .= " ORDER BY last_evaluation_at IS NULL, last_evaluation_at DESC";
    $stmt = $pdo->prepare($sql); $stmt->execute($params);
    $rows = $stmt->fetchAll();
}

// =====================================================================
// خروجی CSV/Excel (همان روش استفاده‌شده در گزارش‌های مالی — بدون کتابخانه‌ی
// خارجی، سازگار با هاست اشتراکی)
// =====================================================================
if (isset($_GET['export']) && $_GET['export'] === 'excel') {
    if ($reportError !== '') {
        http_response_code(503);
        exit($reportError);
    }
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="report_' . $reportType . '_' . date('Ymd') . '.csv"');
    echo "\xEF\xBB\xBF"; // BOM برای نمایش صحیح فارسی در اکسل
    $out = fopen('php://output', 'w');

    switch ($reportType) {
        case 'dropout_unpaid':
            fputcsv($out, ['نام دانش‌آموز', 'کد ملی', 'تاریخ انصراف با بدهی']);
            foreach ($rows as $r) fputcsv($out, [$r['full_name'], $r['national_code'], gregorianToJalali($r['withdrawn_debt_flagged_at'])]);
            break;
        case 'seats_available':
            fputcsv($out, ['کلاس', 'ظرفیت', 'ثبت‌نام‌شده', 'ظرفیت خالی']);
            foreach ($rows as $r) fputcsv($out, [$r['name'], $r['capacity'], $r['enrolled'], $r['available']]);
            break;
        case 'avg_score_class':
            fputcsv($out, ['کلاس', 'میانگین نمره', 'تعداد نمرات']);
            foreach ($rows as $r) fputcsv($out, [$r['name'], round((float)$r['avg_score'],1), $r['cnt']]);
            break;
        case 'avg_score_teacher':
            fputcsv($out, ['معلم', 'میانگین نمره', 'تعداد نمرات']);
            foreach ($rows as $r) fputcsv($out, [$r['teacher_name'], round((float)$r['avg_score'],1), $r['cnt']]);
            break;
        case 'student_scores':
            fputcsv($out, ['دانش‌آموز', 'کلاس', 'نمره میان‌ترم', 'نمره پایان‌ترم', 'نمره کلاسی', 'نمره کل']);
            foreach ($rows as $r) fputcsv($out, [$r['student_name'], $r['class_name'], $r['midterm_score'], $r['final_score'], $r['class_activity_score'], $r['total_score']]);
            break;
        case 'homework_done':
        case 'homework_pending':
            fputcsv($out, ['کلاس', 'عنوان تکلیف', 'تاریخ جلسه', 'مهلت', 'تعداد']);
            foreach ($rows as $r) fputcsv($out, [$r['class_name'], $r['title'], gregorianToJalali($r['session_date']), $r['due_date'] ? gregorianToJalali($r['due_date']) : '-', $r['cnt']]);
            break;
        case 'attendance_report':
            fputcsv($out, ['وضعیت', 'تعداد']);
            $labels = ['present'=>'حاضر','absent'=>'غایب','excused'=>'موجه','late'=>'تأخیر'];
            foreach ($summary as $k => $v) fputcsv($out, [$labels[$k] ?? $k, $v]);
            break;
        case 'student_absences':
            fputcsv($out, ['دانش‌آموز', 'کلاس', 'تاریخ', 'وضعیت']);
            $labels = ['absent'=>'غایب','excused'=>'موجه'];
            foreach ($rows as $r) fputcsv($out, [$r['student_name'], $r['class_name'], gregorianToJalali($r['session_date']), $labels[$r['status']] ?? $r['status']]);
            break;
        case 'lateness_report':
            fputcsv($out, ['دانش‌آموز', 'کلاس', 'تاریخ', 'دقیقه تأخیر']);
            foreach ($rows as $r) fputcsv($out, [$r['student_name'], $r['class_name'], gregorianToJalali($r['session_date']), $r['late_minutes']]);
            break;
        case 'attendance_class_summary':
            fputcsv($out, ['کلاس', 'حاضر', 'غایب', 'موجه', 'تأخیر', 'کل']);
            foreach ($rows as $r) fputcsv($out, [$r['name'], $r['present_cnt'], $r['absent_cnt'], $r['excused_cnt'], $r['late_cnt'], $r['total_cnt']]);
            break;
        case 'excessive_absence':
            fputcsv($out, ['دانش‌آموز', 'تعداد غیبت']);
            foreach ($rows as $r) fputcsv($out, [$r['full_name'], $r['absence_cnt']]);
            break;
        case 'sms_total':
            fputcsv($out, ['نوع', 'وضعیت', 'تعداد']);
            $typeLabels = ['absence'=>'غیبت','lateness'=>'تأخیر','general'=>'عمومی'];
            $statusLabels = ['pending'=>'در انتظار','sent'=>'ارسال‌شده','failed'=>'ناموفق'];
            foreach ($rows as $r) fputcsv($out, [$typeLabels[$r['type']] ?? $r['type'], $statusLabels[$r['status']] ?? $r['status'], $r['cnt']]);
            break;
        case 'sms_failed':
            fputcsv($out, ['دانش‌آموز', 'شماره گیرنده', 'نوع', 'تاریخ']);
            foreach ($rows as $r) fputcsv($out, [$r['student_name'] ?? '-', $r['recipient_phone'], $r['type'], gregorianToJalali(date('Y-m-d', strtotime($r['created_at'])))]);
            break;
        case 'sms_last_per_student':
            fputcsv($out, ['دانش‌آموز', 'آخرین پیامک', 'وضعیت آخرین پیامک']);
            foreach ($rows as $r) fputcsv($out, [$r['full_name'], $r['last_sms_at'] ? gregorianToJalali(date('Y-m-d', strtotime($r['last_sms_at']))) : 'هرگز', $r['last_status'] ?? '-']);
            break;
        case 'last_login':
            $roleLabels = ['admin'=>'مدیر','teacher'=>'معلم','parent'=>'والد','secretary'=>'منشی'];
            fputcsv($out, ['نام', 'نقش', 'آخرین ورود']);
            foreach ($rows as $r) fputcsv($out, [$r['full_name'], $roleLabels[$r['role']] ?? $r['role'], $r['last_seen'] ? gregorianToJalali($r['last_seen'], true) : 'هرگز وارد نشده']);
            break;
        case 'no_app_install':
            $roleLabels = ['admin'=>'مدیر','teacher'=>'معلم','parent'=>'والد','secretary'=>'منشی'];
            fputcsv($out, ['نام', 'نقش', 'نام کاربری', 'موبایل']);
            foreach ($rows as $r) fputcsv($out, [$r['full_name'], $roleLabels[$r['role']] ?? $r['role'], $r['username'], $r['phone']]);
            break;
        case 'inactive_week':
            fputcsv($out, ['دانش‌آموز', 'موبایل', 'آخرین بازدید والدین']);
            foreach ($rows as $r) fputcsv($out, [$r['full_name'], $r['phone'], $r['last_parent_seen'] ? gregorianToJalali($r['last_parent_seen'], true) : 'هرگز']);
            break;
        case 'mobile_phones':
            fputcsv($out, ['دانش‌آموز', 'نوع مخاطب', 'شماره موبایل']);
            foreach ($rows as $r) fputcsv($out, [$r['student_name'], $r['contact_type'], $r['phone']]);
            break;
        case 'leitner_activity':
            fputcsv($out, ['دانش‌آموز', 'کلاس‌ها', 'روزهای تمرین', 'دفعات ورود', 'مدت تمرین (ثانیه)', 'آخرین فعالیت']);
            foreach ($rows as $r) fputcsv($out, [
                $r['student_name'], $r['class_names'] ?? '', $r['active_days'], $r['opens'], $r['seconds'],
                $r['last_at'] ? gregorianToJalali($r['last_at'], true) : '',
            ]);
            break;
        case 'quiz_results':
            fputcsv($out, ['دانش‌آموز', 'کلاس‌ها', 'کتاب', 'درس', 'پاسخ درست', 'تعداد سؤال', 'درصد', 'شروع آزمون', 'پایان آزمون']);
            foreach ($rows as $r) {
                $total = (int)$r['total'];
                fputcsv($out, [
                    $r['student_name'], $r['class_names'] ?? '', $r['book_title'] ?? 'کتاب حذف‌شده',
                    $r['lesson'] ?? '', $r['correct'], $total, $total > 0 ? round((int)$r['correct'] / $total * 100, 1) : 0,
                    $r['started_at'] ? gregorianToJalali($r['started_at'], true) : '',
                    $r['finished_at'] ? gregorianToJalali($r['finished_at'], true) : '',
                ]);
            }
            break;
        case 'teacher_class_count':
            fputcsv($out, ['معلم', 'تعداد کلاس']);
            foreach ($rows as $r) fputcsv($out, [$r['teacher_name'], $r['class_count']]);
            break;
        case 'teacher_student_count':
            fputcsv($out, ['معلم', 'تعداد دانش‌آموز']);
            foreach ($rows as $r) fputcsv($out, [$r['teacher_name'], $r['student_count']]);
            break;
        case 'teacher_hours':
            fputcsv($out, ['معلم', 'کلاس', 'ساعت هر جلسه', 'تعداد جلسات برگزارشده', 'مجموع ساعات']);
            foreach ($rows as $r) fputcsv($out, [$r['teacher_name'], $r['class_name'], $r['session_hours'], $r['sessions_held'], $r['total_hours']]);
            break;
        case 'teacher_salary_payable':
            fputcsv($out, ['معلم', 'مجموع پرداختی در بازه (تومان)']);
            foreach ($rows as $r) fputcsv($out, [$r['teacher_name'], $r['paid_total']]);
            break;
        case 'teacher_last_evaluation':
            fputcsv($out, ['معلم', 'آخرین تاریخ ثبت ارزشیابی']);
            foreach ($rows as $r) fputcsv($out, [$r['teacher_name'], $r['last_evaluation_at'] ? gregorianToJalali($r['last_evaluation_at'], true) : 'هرگز ثبت نشده']);
            break;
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
    <title>گزارشات پیشرفته | <?= e($appName) ?></title>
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
            <a href="dashboard.php" class="text-zinc-400">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
            </a>
            <h1 class="text-white text-base font-medium flex-1">گزارشات پیشرفته</h1>
        </header>

        <div class="no-print px-5 pt-4">
            <a href="student_activity.php" class="flex items-center justify-between bg-fuchsia-50 dark:bg-fuchsia-900/20 border border-fuchsia-200 dark:border-fuchsia-800 rounded-2xl px-4 py-3">
                <span class="text-sm font-medium text-fuchsia-700 dark:text-fuchsia-300">فعالیت دانش‌آموزان: پادکست، ویدیو، جعبه لایتنر، آزمون و ارزشیابی</span>
                <svg class="w-4 h-4 text-fuchsia-500" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7"/></svg>
            </a>
        </div>
        <div class="px-5 pt-5">
            <p class="text-center font-bold text-lg mb-1 hidden print:block"><?= e($appName) ?></p>
            <p class="text-center text-xs text-zinc-500 mb-4 hidden print:block">تاریخ گزارش: <?= gregorianToJalali(date('Y-m-d')) ?></p>

            <form method="GET" class="no-print space-y-3 mb-5">
                <div>
                    <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">نوع گزارش</label>
                    <select name="report" onchange="this.form.submit()" class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                        <?php foreach ($reportGroups as $groupLabel => $opts): ?>
                        <optgroup label="<?= e($groupLabel) ?>">
                            <?php foreach ($opts as $val => $label): ?>
                            <option value="<?= $val ?>" <?= $reportType===$val?'selected':'' ?>><?= e($label) ?></option>
                            <?php endforeach; ?>
                        </optgroup>
                        <?php endforeach; ?>
                    </select>
                </div>

                <?php
                // تعیین اینکه کدام فیلترها برای این نوع گزارش معنادار هستند
                $needsDateRange = in_array($reportType, ['dropout_unpaid','homework_done','homework_pending','attendance_report','student_absences','lateness_report','attendance_class_summary','excessive_absence','sms_total','sms_failed','teacher_hours','teacher_salary_payable','leitner_activity','quiz_results'], true);
                $needsClass = in_array($reportType, ['seats_available','avg_score_class','student_scores','homework_done','homework_pending','attendance_report','student_absences','lateness_report','attendance_class_summary','excessive_absence','teacher_hours','leitner_activity','quiz_results'], true);
                $needsTeacher = in_array($reportType, ['seats_available','avg_score_teacher','attendance_report','lateness_report','attendance_class_summary','teacher_class_count','teacher_student_count','teacher_hours','teacher_salary_payable'], true);
                $needsTerm = in_array($reportType, ['seats_available','avg_score_class','avg_score_teacher','student_scores'], true);
                $needsStudentSearch = in_array($reportType, ['student_scores','student_absences','sms_last_per_student'], true);
                $needsRoleFilter = in_array($reportType, ['last_login','no_app_install'], true);
                $needsThreshold = $reportType === 'excessive_absence';
                $needsTeacher = $needsTeacher || $reportType === 'teacher_last_evaluation';
                ?>

                <?php if ($needsStudentSearch): ?>
                <div>
                    <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">جستجوی دانش‌آموز (الزامی برای این گزارش)</label>
                    <input type="text" name="student_q" value="<?= e($studentQ) ?>" placeholder="نام دانش‌آموز..."
                        class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-3 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                </div>
                <?php endif; ?>

                <?php if ($needsDateRange): ?>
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
                <?php endif; ?>

                <?php if ($needsClass): ?>
                <div>
                    <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">کلاس (اختیاری)</label>
                    <select name="class_id" class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-3 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                        <option value="0">همه کلاس‌ها</option>
                        <?php foreach ($classes as $c): ?>
                        <option value="<?= $c['id'] ?>" <?= $classId==$c['id']?'selected':'' ?>><?= e($c['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php endif; ?>

                <?php if ($needsTeacher): ?>
                <div>
                    <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">معلم (اختیاری)</label>
                    <select name="teacher_id" class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-3 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                        <option value="0">همه معلمان</option>
                        <?php foreach ($teachersList as $t): ?>
                        <option value="<?= $t['id'] ?>" <?= $teacherId==$t['id']?'selected':'' ?>><?= e($t['full_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php endif; ?>

                <?php if ($needsTerm): ?>
                <div>
                    <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">ترم (اختیاری)</label>
                    <select name="term_id" class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-3 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                        <option value="0">همه ترم‌ها</option>
                        <?php foreach ($termsList as $tm): ?>
                        <option value="<?= $tm['id'] ?>" <?= $termId==$tm['id']?'selected':'' ?>><?= e($tm['title']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php endif; ?>

                <?php if ($needsRoleFilter): ?>
                <div>
                    <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">نقش (اختیاری)</label>
                    <select name="role_filter" class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-3 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                        <option value="">همه نقش‌ها</option>
                        <option value="admin" <?= $roleFilter==='admin'?'selected':'' ?>>مدیر</option>
                        <option value="teacher" <?= $roleFilter==='teacher'?'selected':'' ?>>معلم</option>
                        <option value="parent" <?= $roleFilter==='parent'?'selected':'' ?>>والد</option>
                        <option value="secretary" <?= $roleFilter==='secretary'?'selected':'' ?>>منشی</option>
                    </select>
                </div>
                <?php endif; ?>

                <?php if ($needsThreshold): ?>
                <div>
                    <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">حداقل تعداد غیبت</label>
                    <input type="number" name="excessive_threshold" min="1" value="<?= (int)$excessiveThreshold ?>" dir="ltr" class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-3 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                </div>
                <?php endif; ?>

                <button type="submit" class="w-full bg-zinc-900 dark:bg-white text-white dark:text-zinc-900 rounded-xl py-2.5 text-sm font-medium">اعمال فیلتر</button>
            </form>

            <section class="no-print mb-5 rounded-2xl border border-violet-200 dark:border-violet-800 bg-violet-50 dark:bg-violet-950/30 p-4">
                <h2 class="font-bold text-sm text-violet-900 dark:text-violet-100 mb-1">خروجی محتوای آموزشی</h2>
                <p class="text-[11px] leading-5 text-violet-700 dark:text-violet-300 mb-3">
                    فایل‌های اکسلِ واژه‌های لایتنر و سؤال‌های آزمون، و فایل ZIP پادکست‌ها شامل صوت‌ها، کاورها و فهرست محتوا.
                </p>
                <div class="grid gap-2 sm:grid-cols-3">
                    <a href="content_export.php?type=leitner" class="text-center rounded-xl bg-white dark:bg-zinc-800 border border-violet-200 dark:border-violet-800 px-3 py-2.5 text-xs font-medium text-violet-800 dark:text-violet-200">دریافت اکسل جعبه لایتنر</a>
                    <a href="content_export.php?type=podcast" class="text-center rounded-xl bg-white dark:bg-zinc-800 border border-violet-200 dark:border-violet-800 px-3 py-2.5 text-xs font-medium text-violet-800 dark:text-violet-200">دریافت فایل‌های پادکست</a>
                    <a href="content_export.php?type=quiz" class="text-center rounded-xl bg-white dark:bg-zinc-800 border border-violet-200 dark:border-violet-800 px-3 py-2.5 text-xs font-medium text-violet-800 dark:text-violet-200">دریافت اکسل آزمون تستی</a>
                </div>
            </section>

            <?php
            $exportParams = http_build_query(array_filter([
                'report' => $reportType, 'from' => $fromDate, 'to' => $toDate,
                'class_id' => $classId ?: null, 'teacher_id' => $teacherId ?: null, 'term_id' => $termId ?: null,
                'student_q' => $studentQ ?: null, 'role_filter' => $roleFilter ?: null,
                'excessive_threshold' => $excessiveThreshold ?: null,
            ]));
            ?>
            <div class="no-print flex gap-2 mb-5">
                <?php if ($reportError === ''): ?><a href="?<?= $exportParams ?>&export=excel" class="flex-1 text-center bg-green-600 text-white rounded-xl py-2 text-xs">خروجی اکسل</a><?php endif; ?>
                <a href="?<?= $exportParams ?>&print=1" target="_blank" class="flex-1 text-center bg-zinc-700 text-white rounded-xl py-2 text-xs">چاپ / PDF</a>
            </div>

            <?php if ($reportError !== ''): ?>
                <div class="bg-red-50 dark:bg-red-900/20 text-red-600 dark:text-red-300 rounded-xl px-4 py-3 text-xs"><?= e($reportError) ?></div>
            <?php endif; ?>

            <?php
            $roleLabelsFa = ['admin'=>'مدیر','teacher'=>'معلم','parent'=>'والد','secretary'=>'منشی'];
            $attStatusLabelsFa = ['present'=>'حاضر','absent'=>'غایب','excused'=>'موجه','late'=>'تأخیر'];
            $smsTypeLabelsFa = ['absence'=>'غیبت','lateness'=>'تأخیر','general'=>'عمومی'];
            $smsStatusLabelsFa = ['pending'=>'در انتظار','sent'=>'ارسال‌شده','failed'=>'ناموفق'];
            ?>

            <?php if ($reportType === 'dropout_unpaid'): ?>
                <h2 class="font-bold text-sm mb-3">انصراف به دلیل بدهی شهریه</h2>
                <div class="bg-zinc-900 dark:bg-zinc-800 rounded-2xl p-4 mb-4 text-center print:bg-zinc-100 print:text-black">
                    <p class="text-zinc-400 print:text-zinc-600 text-[11px] mb-1">تعداد کل</p>
                    <p class="text-white print:text-black text-xl font-bold"><?= $summary['کل'] ?? 0 ?> نفر</p>
                </div>
                <?php if (!$rows): ?><div class="bg-zinc-50 dark:bg-zinc-800 rounded-xl px-4 py-6 text-center text-xs text-zinc-400">موردی یافت نشد.</div><?php endif; ?>
                <div class="space-y-1.5">
                    <?php foreach ($rows as $r): ?>
                    <div class="bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-lg p-2.5 flex items-center justify-between text-xs">
                        <div>
                            <p class="text-zinc-900 dark:text-white"><?= e($r['full_name']) ?></p>
                            <p class="text-[10px] text-zinc-400"><?= e($r['national_code'] ?: '—') ?></p>
                        </div>
                        <span class="text-[10px] text-zinc-500"><?= gregorianToJalali($r['withdrawn_debt_flagged_at']) ?></span>
                    </div>
                    <?php endforeach; ?>
                </div>

            <?php elseif ($reportType === 'seats_available'): ?>
                <h2 class="font-bold text-sm mb-3">ظرفیت خالی هر کلاس</h2>
                <?php if (!$rows): ?><div class="bg-zinc-50 dark:bg-zinc-800 rounded-xl px-4 py-6 text-center text-xs text-zinc-400">کلاسی یافت نشد.</div><?php endif; ?>
                <div class="space-y-1.5">
                    <?php foreach ($rows as $r): ?>
                    <div class="bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-lg p-2.5 flex items-center justify-between text-xs">
                        <span class="text-zinc-900 dark:text-white"><?= e($r['name']) ?></span>
                        <span class="<?= $r['available']>0 ? 'text-green-600 dark:text-green-400' : 'text-red-500' ?> font-bold"><?= $r['enrolled'] ?>/<?= $r['capacity'] ?> — <?= $r['available'] ?> خالی</span>
                    </div>
                    <?php endforeach; ?>
                </div>

            <?php elseif ($reportType === 'avg_score_class'): ?>
                <h2 class="font-bold text-sm mb-3">میانگین نمره هر کلاس</h2>
                <?php if (!$rows): ?><div class="bg-zinc-50 dark:bg-zinc-800 rounded-xl px-4 py-6 text-center text-xs text-zinc-400">نمره‌ای ثبت نشده است.</div><?php endif; ?>
                <div class="space-y-1.5">
                    <?php foreach ($rows as $r): ?>
                    <div class="bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-lg p-2.5 flex items-center justify-between text-xs">
                        <span class="text-zinc-900 dark:text-white"><?= e($r['name']) ?> <span class="text-zinc-400">(<?= $r['cnt'] ?> نمره)</span></span>
                        <span class="font-bold text-blue-600 dark:text-blue-400"><?= round((float)$r['avg_score'],1) ?></span>
                    </div>
                    <?php endforeach; ?>
                </div>

            <?php elseif ($reportType === 'avg_score_teacher'): ?>
                <h2 class="font-bold text-sm mb-3">میانگین نمره هر معلم</h2>
                <?php if (!$rows): ?><div class="bg-zinc-50 dark:bg-zinc-800 rounded-xl px-4 py-6 text-center text-xs text-zinc-400">نمره‌ای ثبت نشده است.</div><?php endif; ?>
                <div class="space-y-1.5">
                    <?php foreach ($rows as $r): ?>
                    <div class="bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-lg p-2.5 flex items-center justify-between text-xs">
                        <span class="text-zinc-900 dark:text-white"><?= e($r['teacher_name']) ?> <span class="text-zinc-400">(<?= $r['cnt'] ?> نمره)</span></span>
                        <span class="font-bold text-blue-600 dark:text-blue-400"><?= round((float)$r['avg_score'],1) ?></span>
                    </div>
                    <?php endforeach; ?>
                </div>

            <?php elseif ($reportType === 'student_scores'): ?>
                <h2 class="font-bold text-sm mb-3">نمرات دانش‌آموز</h2>
                <?php if ($studentQ === ''): ?>
                <div class="bg-zinc-50 dark:bg-zinc-800 rounded-xl px-4 py-6 text-center text-xs text-zinc-400">برای این گزارش، نام دانش‌آموز را در فیلترها جستجو کنید.</div>
                <?php elseif (!$rows): ?>
                <div class="bg-zinc-50 dark:bg-zinc-800 rounded-xl px-4 py-6 text-center text-xs text-zinc-400">نمره‌ای یافت نشد.</div>
                <?php endif; ?>
                <div class="space-y-1.5">
                    <?php foreach ($rows as $r): ?>
                    <div class="bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-lg p-3 text-xs">
                        <p class="text-zinc-900 dark:text-white mb-1"><?= student_identity_html($r['student_avatar'] ?? null, $r['student_name'], 'sm') ?> — <?= e($r['class_name']) ?></p>
                        <p class="text-[11px] text-zinc-500 dark:text-zinc-400" dir="ltr">میان‌ترم: <?= $r['midterm_score'] ?? '-' ?> · پایان‌ترم: <?= $r['final_score'] ?? '-' ?> · کلاسی: <?= $r['class_activity_score'] ?? '-' ?> · <span class="font-bold text-blue-600 dark:text-blue-400">کل: <?= $r['total_score'] ?></span></p>
                    </div>
                    <?php endforeach; ?>
                </div>

            <?php elseif (in_array($reportType, ['homework_done','homework_pending'], true)): ?>
                <h2 class="font-bold text-sm mb-3"><?= $reportType==='homework_done'?'تکالیف انجام‌شده':'تکالیف انجام‌نشده' ?></h2>
                <div class="bg-zinc-900 dark:bg-zinc-800 rounded-2xl p-4 mb-4 text-center print:bg-zinc-100 print:text-black">
                    <p class="text-zinc-400 print:text-zinc-600 text-[11px] mb-1">مجموع</p>
                    <p class="text-white print:text-black text-xl font-bold"><?= $summary['مجموع'] ?? 0 ?></p>
                </div>
                <?php if (!$rows): ?><div class="bg-zinc-50 dark:bg-zinc-800 rounded-xl px-4 py-6 text-center text-xs text-zinc-400">موردی یافت نشد.</div><?php endif; ?>
                <div class="space-y-1.5">
                    <?php foreach ($rows as $r): ?>
                    <div class="bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-lg p-2.5 text-xs">
                        <p class="text-zinc-900 dark:text-white"><?= e($r['class_name']) ?> — <?= e($r['title']) ?></p>
                        <p class="text-[10px] text-zinc-400">تاریخ: <?= gregorianToJalali($r['session_date']) ?> — تعداد: <?= $r['cnt'] ?></p>
                    </div>
                    <?php endforeach; ?>
                </div>

            <?php elseif ($reportType === 'attendance_report'): ?>
                <h2 class="font-bold text-sm mb-3">گزارش حضور و غیاب</h2>
                <div class="grid grid-cols-2 gap-2">
                    <?php foreach ($attStatusLabelsFa as $key => $lbl): ?>
                    <div class="bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-lg p-3 text-center text-xs">
                        <p class="text-lg font-bold text-zinc-900 dark:text-white"><?= $summary[$key] ?? 0 ?></p>
                        <p class="text-zinc-400"><?= $lbl ?></p>
                    </div>
                    <?php endforeach; ?>
                </div>

            <?php elseif ($reportType === 'student_absences'): ?>
                <h2 class="font-bold text-sm mb-3">غیبت‌های دانش‌آموز</h2>
                <?php if ($studentQ === ''): ?>
                <div class="bg-zinc-50 dark:bg-zinc-800 rounded-xl px-4 py-6 text-center text-xs text-zinc-400">برای این گزارش، نام دانش‌آموز را در فیلترها جستجو کنید.</div>
                <?php elseif (!$rows): ?>
                <div class="bg-zinc-50 dark:bg-zinc-800 rounded-xl px-4 py-6 text-center text-xs text-zinc-400">غیبتی یافت نشد.</div>
                <?php endif; ?>
                <div class="space-y-1.5">
                    <?php foreach ($rows as $r): ?>
                    <div class="bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-lg p-2.5 flex items-center justify-between text-xs">
                        <span class="text-zinc-900 dark:text-white"><?= student_identity_html($r['student_avatar'] ?? null, $r['student_name'], 'sm') ?> — <?= e($r['class_name']) ?></span>
                        <span class="text-[10px] <?= $r['status']==='absent' ? 'text-red-500' : 'text-amber-500' ?>"><?= $attStatusLabelsFa[$r['status']] ?> · <?= gregorianToJalali($r['session_date']) ?></span>
                    </div>
                    <?php endforeach; ?>
                </div>

            <?php elseif ($reportType === 'lateness_report'): ?>
                <h2 class="font-bold text-sm mb-3">گزارش تأخیرها</h2>
                <?php if (!$rows): ?><div class="bg-zinc-50 dark:bg-zinc-800 rounded-xl px-4 py-6 text-center text-xs text-zinc-400">تأخیری ثبت نشده است.</div><?php endif; ?>
                <div class="space-y-1.5">
                    <?php foreach ($rows as $r): ?>
                    <div class="bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-lg p-2.5 flex items-center justify-between text-xs">
                        <span class="text-zinc-900 dark:text-white"><?= student_identity_html($r['student_avatar'] ?? null, $r['student_name'], 'sm') ?> — <?= e($r['class_name']) ?></span>
                        <span class="text-[10px] text-orange-500"><?= (int)$r['late_minutes'] ?> دقیقه · <?= gregorianToJalali($r['session_date']) ?></span>
                    </div>
                    <?php endforeach; ?>
                </div>

            <?php elseif ($reportType === 'attendance_class_summary'): ?>
                <h2 class="font-bold text-sm mb-3">خلاصه حضور و غیاب هر کلاس</h2>
                <?php if (!$rows): ?><div class="bg-zinc-50 dark:bg-zinc-800 rounded-xl px-4 py-6 text-center text-xs text-zinc-400">داده‌ای یافت نشد.</div><?php endif; ?>
                <div class="space-y-2">
                    <?php foreach ($rows as $r): ?>
                    <div class="bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-lg p-3 text-xs">
                        <p class="text-zinc-900 dark:text-white mb-1.5 font-medium"><?= e($r['name']) ?></p>
                        <div class="grid grid-cols-4 gap-1 text-center">
                            <div><p class="font-bold text-green-600 dark:text-green-400"><?= $r['present_cnt'] ?></p><p class="text-[10px] text-zinc-400">حاضر</p></div>
                            <div><p class="font-bold text-red-500"><?= $r['absent_cnt'] ?></p><p class="text-[10px] text-zinc-400">غایب</p></div>
                            <div><p class="font-bold text-amber-500"><?= $r['excused_cnt'] ?></p><p class="text-[10px] text-zinc-400">موجه</p></div>
                            <div><p class="font-bold text-orange-500"><?= $r['late_cnt'] ?></p><p class="text-[10px] text-zinc-400">تأخیر</p></div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>

            <?php elseif ($reportType === 'excessive_absence'): ?>
                <h2 class="font-bold text-sm mb-3">دانش‌آموزان با غیبت بیش از حد (حداقل <?= (int)$excessiveThreshold ?> غیبت)</h2>
                <?php if (!$rows): ?><div class="bg-zinc-50 dark:bg-zinc-800 rounded-xl px-4 py-6 text-center text-xs text-zinc-400">دانش‌آموزی با این آستانه یافت نشد.</div><?php endif; ?>
                <div class="space-y-1.5">
                    <?php foreach ($rows as $r): ?>
                    <div class="bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-lg p-2.5 flex items-center justify-between text-xs">
                        <span class="text-zinc-900 dark:text-white"><?= student_identity_html($r['avatar'] ?? null, $r['full_name'], 'sm') ?></span>
                        <span class="font-bold text-red-500"><?= $r['absence_cnt'] ?> غیبت</span>
                    </div>
                    <?php endforeach; ?>
                </div>

            <?php elseif ($reportType === 'sms_total'): ?>
                <h2 class="font-bold text-sm mb-3">تعداد کل پیامک‌های ارسالی</h2>
                <div class="bg-zinc-900 dark:bg-zinc-800 rounded-2xl p-4 mb-4 text-center print:bg-zinc-100 print:text-black">
                    <p class="text-zinc-400 print:text-zinc-600 text-[11px] mb-1">مجموع کل</p>
                    <p class="text-white print:text-black text-xl font-bold"><?= $summary['کل ارسالی'] ?? 0 ?></p>
                </div>
                <?php if (!$rows): ?><div class="bg-zinc-50 dark:bg-zinc-800 rounded-xl px-4 py-6 text-center text-xs text-zinc-400">پیامکی ثبت نشده است.</div><?php endif; ?>
                <div class="space-y-1.5">
                    <?php foreach ($rows as $r): ?>
                    <div class="bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-lg p-2.5 flex items-center justify-between text-xs">
                        <span class="text-zinc-900 dark:text-white"><?= $smsTypeLabelsFa[$r['type']] ?? $r['type'] ?> — <?= $smsStatusLabelsFa[$r['status']] ?? $r['status'] ?></span>
                        <span class="font-bold text-blue-600 dark:text-blue-400"><?= $r['cnt'] ?></span>
                    </div>
                    <?php endforeach; ?>
                </div>

            <?php elseif ($reportType === 'sms_failed'): ?>
                <h2 class="font-bold text-sm mb-3">پیامک‌های ناموفق (<?= $summary['تعداد ناموفق'] ?? 0 ?>)</h2>
                <?php if (!$rows): ?><div class="bg-zinc-50 dark:bg-zinc-800 rounded-xl px-4 py-6 text-center text-xs text-zinc-400">پیامک ناموفقی ثبت نشده است.</div><?php endif; ?>
                <div class="space-y-1.5">
                    <?php foreach ($rows as $r): ?>
                    <div class="bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-lg p-2.5 flex items-center justify-between text-xs">
                        <div>
                            <p class="text-zinc-900 dark:text-white"><?= $r['student_name'] ? student_identity_html($r['student_avatar'] ?? null, $r['student_name'], 'sm') : '—' ?></p>
                            <p class="text-[10px] text-zinc-400" dir="ltr"><?= e($r['recipient_phone']) ?></p>
                        </div>
                        <span class="text-[10px] text-red-500"><?= $smsTypeLabelsFa[$r['type']] ?? $r['type'] ?> · <?= gregorianToJalali(date('Y-m-d', strtotime($r['created_at']))) ?></span>
                    </div>
                    <?php endforeach; ?>
                </div>

            <?php elseif ($reportType === 'sms_last_per_student'): ?>
                <h2 class="font-bold text-sm mb-3">تاریخ آخرین پیامک هر دانش‌آموز</h2>
                <?php if ($studentQ === ''): ?>
                <div class="bg-zinc-50 dark:bg-zinc-800 rounded-xl px-4 py-6 text-center text-xs text-zinc-400">برای این گزارش، نام دانش‌آموز را در فیلترها جستجو کنید.</div>
                <?php elseif (!$rows): ?>
                <div class="bg-zinc-50 dark:bg-zinc-800 rounded-xl px-4 py-6 text-center text-xs text-zinc-400">موردی یافت نشد.</div>
                <?php endif; ?>
                <div class="space-y-1.5">
                    <?php foreach ($rows as $r): ?>
                    <div class="bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-lg p-2.5 flex items-center justify-between text-xs">
                        <span class="text-zinc-900 dark:text-white"><?= student_identity_html($r['avatar'] ?? null, $r['full_name'], 'sm') ?></span>
                        <span class="text-[10px] text-zinc-500"><?= $r['last_sms_at'] ? gregorianToJalali(date('Y-m-d', strtotime($r['last_sms_at']))) : 'هرگز' ?> <?= $r['last_status'] ? '(' . ($smsStatusLabelsFa[$r['last_status']] ?? $r['last_status']) . ')' : '' ?></span>
                    </div>
                    <?php endforeach; ?>
                </div>

            <?php elseif ($reportType === 'last_login'): ?>
                <h2 class="font-bold text-sm mb-3">آخرین ورود هر کاربر</h2>
                <?php if (!$rows): ?><div class="bg-zinc-50 dark:bg-zinc-800 rounded-xl px-4 py-6 text-center text-xs text-zinc-400">کاربری یافت نشد.</div><?php endif; ?>
                <div class="space-y-1.5">
                    <?php foreach ($rows as $r): ?>
                    <div class="bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-lg p-2.5 flex items-center justify-between text-xs">
                        <span class="text-zinc-900 dark:text-white"><?= e($r['full_name']) ?> <span class="text-[10px] text-zinc-400">(<?= $roleLabelsFa[$r['role']] ?? $r['role'] ?>)</span></span>
                        <span class="text-[10px] <?= $r['last_seen'] ? 'text-zinc-500' : 'text-red-500' ?>"><?= $r['last_seen'] ? gregorianToJalali($r['last_seen'], true) : 'هرگز وارد نشده' ?></span>
                    </div>
                    <?php endforeach; ?>
                </div>

            <?php elseif ($reportType === 'no_app_install'): ?>
                <h2 class="font-bold text-sm mb-1">کاربران بدون ورود به اپلیکیشن</h2>
                <p class="text-[11px] text-zinc-400 mb-3">این گزارش بر اساس «هرگز وارد نشدن» تخمین زده می‌شود، چون نصب PWA به‌صورت جداگانه ردیابی نمی‌شود.</p>
                <div class="bg-zinc-900 dark:bg-zinc-800 rounded-2xl p-4 mb-4 text-center print:bg-zinc-100 print:text-black">
                    <p class="text-zinc-400 print:text-zinc-600 text-[11px] mb-1">تعداد کل</p>
                    <p class="text-white print:text-black text-xl font-bold"><?= $summary['کل'] ?? 0 ?> نفر</p>
                </div>
                <?php if (!$rows): ?><div class="bg-zinc-50 dark:bg-zinc-800 rounded-xl px-4 py-6 text-center text-xs text-zinc-400">همه‌ی کاربران حداقل یک‌بار وارد شده‌اند.</div><?php endif; ?>
                <div class="space-y-1.5">
                    <?php foreach ($rows as $r): ?>
                    <div class="bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-lg p-2.5 flex items-center justify-between text-xs">
                        <span class="text-zinc-900 dark:text-white"><?= e($r['full_name']) ?> <span class="text-[10px] text-zinc-400">(<?= $roleLabelsFa[$r['role']] ?? $r['role'] ?>)</span></span>
                        <span class="text-[10px] text-zinc-500" dir="ltr"><?= e($r['phone'] ?: $r['username']) ?></span>
                    </div>
                    <?php endforeach; ?>
                </div>

            <?php elseif ($reportType === 'inactive_week'): ?>
                <h2 class="font-bold text-sm mb-1">دانش‌آموزان بدون استفاده از اپ (بیش از یک هفته)</h2>
                <p class="text-[11px] text-zinc-400 mb-3">چون دانش‌آموزان حساب کاربری جداگانه ندارند، این گزارش بر اساس آخرین بازدید (last_seen) والدینِ متصل به هر دانش‌آموز محاسبه می‌شود.</p>
                <div class="bg-zinc-900 dark:bg-zinc-800 rounded-2xl p-4 mb-4 text-center print:bg-zinc-100 print:text-black">
                    <p class="text-zinc-400 print:text-zinc-600 text-[11px] mb-1">تعداد کل</p>
                    <p class="text-white print:text-black text-xl font-bold"><?= $summary['کل'] ?? 0 ?> نفر</p>
                </div>
                <?php if (!$rows): ?><div class="bg-zinc-50 dark:bg-zinc-800 rounded-xl px-4 py-6 text-center text-xs text-zinc-400">همه‌ی دانش‌آموزان در هفته‌ی اخیر فعال بوده‌اند.</div><?php endif; ?>
                <div class="space-y-1.5">
                    <?php foreach ($rows as $r): ?>
                    <div class="bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-lg p-2.5 flex items-center justify-between text-xs">
                        <span class="text-zinc-900 dark:text-white"><?= student_identity_html($r['avatar'] ?? null, $r['full_name'], 'sm') ?></span>
                        <span class="text-[10px] <?= $r['last_parent_seen'] ? 'text-zinc-500' : 'text-red-500' ?>"><?= $r['last_parent_seen'] ? gregorianToJalali($r['last_parent_seen'], true) : 'هرگز وارد نشده' ?></span>
                    </div>
                    <?php endforeach; ?>
                </div>

            <?php elseif ($reportType === 'mobile_phones'): ?>
                <h2 class="font-bold text-sm mb-1">شماره موبایل دانش‌آموزان و اولیا</h2>
                <p class="text-[11px] text-zinc-400 mb-3">فقط شماره‌های موبایل معتبر ایران نمایش داده می‌شوند؛ شماره ثابت و نامعتبر حذف شده است.</p>
                <div class="bg-zinc-900 dark:bg-zinc-800 rounded-2xl p-4 mb-4 text-center print:bg-zinc-100 print:text-black">
                    <p class="text-zinc-400 print:text-zinc-600 text-[11px] mb-1">تعداد شماره‌ها</p>
                    <p class="text-white print:text-black text-xl font-bold"><?= number_format($summary['کل'] ?? 0) ?></p>
                </div>
                <?php if (!$rows): ?><div class="bg-zinc-50 dark:bg-zinc-800 rounded-xl px-4 py-6 text-center text-xs text-zinc-400">شماره موبایل معتبری پیدا نشد.</div><?php endif; ?>
                <div class="space-y-1.5">
                    <?php foreach ($rows as $r): ?>
                    <div class="bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-lg p-2.5 flex items-center justify-between text-xs">
                        <span class="text-zinc-900 dark:text-white"><?= student_identity_html($r['avatar'] ?? null, $r['student_name'], 'sm') ?> <span class="text-[10px] text-zinc-400">(<?= e($r['contact_type']) ?>)</span></span>
                        <span class="text-zinc-600 dark:text-zinc-300" dir="ltr"><?= e($r['phone']) ?></span>
                    </div>
                    <?php endforeach; ?>
                </div>

            <?php elseif ($reportType === 'leitner_activity'): ?>
                <h2 class="font-bold text-sm mb-1">فعالیت جعبه لایتنر</h2>
                <p class="text-[11px] text-zinc-400 mb-3">خلاصه تمرین هر دانش‌آموز در بازه انتخاب‌شده (داده‌های فعالیت تا ۶۰ روز نگهداری می‌شوند).</p>
                <?php if ($reportError === '' && !$rows): ?><div class="bg-zinc-50 dark:bg-zinc-800 rounded-xl px-4 py-6 text-center text-xs text-zinc-400">فعالیتی در این بازه ثبت نشده است.</div><?php endif; ?>
                <div class="space-y-1.5">
                    <?php foreach ($rows as $r): ?>
                    <div class="bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-lg p-2.5 text-xs">
                        <p class="text-zinc-900 dark:text-white"><?= student_identity_html($r['avatar'] ?? null, $r['student_name'], 'sm') ?></p>
                        <p class="text-[10px] text-zinc-400"><?= e($r['class_names'] ?? 'بدون کلاس فعال') ?></p>
                        <p class="mt-1 text-[10px] text-orange-600 dark:text-orange-300">
                            <?= number_format((int)$r['active_days']) ?> روز · <?= number_format((int)$r['opens']) ?> بار ورود ·
                            <?= number_format((int)$r['seconds']) ?> ثانیه
                            <?= $r['last_at'] ? ' · ' . e(gregorianToJalali($r['last_at'], true)) : '' ?>
                        </p>
                    </div>
                    <?php endforeach; ?>
                </div>

            <?php elseif ($reportType === 'quiz_results'): ?>
                <h2 class="font-bold text-sm mb-1">نتایج آزمون تستی</h2>
                <?php if ($reportError === '' && !$rows): ?><div class="bg-zinc-50 dark:bg-zinc-800 rounded-xl px-4 py-6 text-center text-xs text-zinc-400">آزمون تکمیل‌شده‌ای در این بازه پیدا نشد.</div><?php endif; ?>
                <div class="space-y-1.5">
                    <?php foreach ($rows as $r):
                        $quizTotal = (int)$r['total'];
                        $quizPercent = $quizTotal > 0 ? round((int)$r['correct'] / $quizTotal * 100, 1) : 0;
                    ?>
                    <div class="bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-lg p-2.5 text-xs">
                        <div class="flex items-center justify-between gap-2">
                            <span class="text-zinc-900 dark:text-white"><?= student_identity_html($r['avatar'] ?? null, $r['student_name'], 'sm') ?></span>
                            <strong class="text-blue-600 dark:text-blue-400"><?= (int)$r['correct'] ?> از <?= $quizTotal ?> (<?= $quizPercent ?>٪)</strong>
                        </div>
                        <p class="text-[10px] text-zinc-400"><?= e($r['book_title'] ?? 'کتاب حذف‌شده') ?><?= !empty($r['lesson']) ? ' · ' . e($r['lesson']) : '' ?> · <?= e($r['class_names'] ?? 'بدون کلاس فعال') ?></p>
                        <p class="mt-1 text-[10px] text-zinc-500"><?= e(gregorianToJalali($r['finished_at'], true)) ?></p>
                    </div>
                    <?php endforeach; ?>
                </div>

            <?php elseif ($reportType === 'teacher_class_count'): ?>
                <h2 class="font-bold text-sm mb-3">تعداد کلاس‌های هر معلم</h2>
                <?php if (!$rows): ?><div class="bg-zinc-50 dark:bg-zinc-800 rounded-xl px-4 py-6 text-center text-xs text-zinc-400">معلمی یافت نشد.</div><?php endif; ?>
                <div class="space-y-1.5">
                    <?php foreach ($rows as $r): ?>
                    <div class="bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-lg p-2.5 flex items-center justify-between text-xs">
                        <span class="text-zinc-900 dark:text-white"><?= e($r['teacher_name']) ?></span>
                        <span class="font-bold text-blue-600 dark:text-blue-400"><?= $r['class_count'] ?> کلاس</span>
                    </div>
                    <?php endforeach; ?>
                </div>

            <?php elseif ($reportType === 'teacher_student_count'): ?>
                <h2 class="font-bold text-sm mb-3">تعداد دانش‌آموزان هر معلم</h2>
                <?php if (!$rows): ?><div class="bg-zinc-50 dark:bg-zinc-800 rounded-xl px-4 py-6 text-center text-xs text-zinc-400">معلمی یافت نشد.</div><?php endif; ?>
                <div class="space-y-1.5">
                    <?php foreach ($rows as $r): ?>
                    <div class="bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-lg p-2.5 flex items-center justify-between text-xs">
                        <span class="text-zinc-900 dark:text-white"><?= e($r['teacher_name']) ?></span>
                        <span class="font-bold text-blue-600 dark:text-blue-400"><?= $r['student_count'] ?> دانش‌آموز</span>
                    </div>
                    <?php endforeach; ?>
                </div>

            <?php elseif ($reportType === 'teacher_hours'): ?>
                <h2 class="font-bold text-sm mb-1">ساعات تدریس</h2>
                <p class="text-[11px] text-zinc-400 mb-3">بر اساس برنامه‌ی هفتگی هر کلاس (ساعت شروع/پایان هر روز؛ در کلاس‌های چرخشی، بر اساس هفته‌ی صبح/بعدازظهرِ همان جلسه) برای جلسات برگزارشده در بازه‌ی انتخابی — تخمینی، نه ثبت دقیقه‌به‌دقیقه.</p>
                <?php if (!$rows): ?><div class="bg-zinc-50 dark:bg-zinc-800 rounded-xl px-4 py-6 text-center text-xs text-zinc-400">کلاسی یافت نشد.</div><?php endif; ?>
                <div class="space-y-1.5">
                    <?php foreach ($rows as $r): ?>
                    <div class="bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-lg p-2.5 text-xs">
                        <p class="text-zinc-900 dark:text-white"><?= e($r['teacher_name']) ?> — <?= e($r['class_name']) ?></p>
                        <p class="text-[10px] text-zinc-400"><?= $r['sessions_held'] ?> جلسه × <?= $r['session_hours'] ?> ساعت = <span class="font-bold text-blue-600 dark:text-blue-400"><?= $r['total_hours'] ?> ساعت</span></p>
                    </div>
                    <?php endforeach; ?>
                </div>

            <?php elseif ($reportType === 'teacher_salary_payable'): ?>
                <h2 class="font-bold text-sm mb-3">حقوق پرداخت‌شده در بازه</h2>
                <?php if (!$rows): ?><div class="bg-zinc-50 dark:bg-zinc-800 rounded-xl px-4 py-6 text-center text-xs text-zinc-400">پرداختی ثبت نشده است.</div><?php endif; ?>
                <div class="space-y-1.5">
                    <?php foreach ($rows as $r): ?>
                    <div class="bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-lg p-2.5 flex items-center justify-between text-xs">
                        <span class="text-zinc-900 dark:text-white"><?= e($r['teacher_name']) ?></span>
                        <span class="font-bold text-green-600 dark:text-green-400" dir="ltr"><?= number_format((int)$r['paid_total']) ?> ت</span>
                    </div>
                    <?php endforeach; ?>
                </div>

            <?php elseif ($reportType === 'teacher_last_evaluation'): ?>
                <h2 class="font-bold text-sm mb-3">آخرین تاریخ ثبت ارزشیابی توسط معلم</h2>
                <?php if (!$rows): ?><div class="bg-zinc-50 dark:bg-zinc-800 rounded-xl px-4 py-6 text-center text-xs text-zinc-400">معلمی یافت نشد.</div><?php endif; ?>
                <div class="space-y-1.5">
                    <?php foreach ($rows as $r): ?>
                    <div class="bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-lg p-2.5 flex items-center justify-between text-xs">
                        <span class="text-zinc-900 dark:text-white"><?= e($r['teacher_name']) ?></span>
                        <span class="text-[10px] <?= $r['last_evaluation_at'] ? 'text-zinc-500' : 'text-red-500' ?>"><?= $r['last_evaluation_at'] ? gregorianToJalali($r['last_evaluation_at'], true) : 'هرگز ثبت نشده' ?></span>
                    </div>
                    <?php endforeach; ?>
                </div>

            <?php endif; ?>
        </div>
    </div>
    <?php if (!$printMode): ?><?= theme_toggle_script() ?><script src="../assets/js/date-picker.js?v=1.5"></script><?php endif; ?>
    <?php if ($printMode): ?><script>window.onload = () => window.print();</script><?php endif; ?>
</body>
</html>
