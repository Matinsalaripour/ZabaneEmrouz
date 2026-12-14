<?php
require_once __DIR__ . '/../config.php';
require_role(['admin']);
require_once __DIR__ . '/../includes/ui.php';
require_once __DIR__ . '/../includes/admin_icons.php';
require_once __DIR__ . '/../includes/admin_layout.php';
require_once __DIR__ . '/../includes/cancellations.php';
$__tileIcons = admin_icons_load($pdo);
$__dashboardTiles = admin_icons_tiles();
$__dashboardSections = admin_icons_sections();
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$dashboardCsrfToken = $_SESSION['csrf_token'];
$__defaultTileSections = [];
$__storedTileSections = is_array($__tileIcons['_tile_sections'] ?? null) ? $__tileIcons['_tile_sections'] : [];
$__tileSections = [];
foreach ($__dashboardTiles as $__tile) {
    $__defaultTileSections[$__tile['href']] = $__tile['section'];
    $__savedSection = $__storedTileSections[$__tile['href']] ?? $__tile['section'];
    $__tileSections[$__tile['href']] = in_array($__savedSection, $__dashboardSections, true)
        ? $__savedSection : $__tile['section'];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_tile_order') {
    header('Content-Type: application/json; charset=UTF-8');
    $requestedOrder = json_decode((string)($_POST['tile_order'] ?? ''), true);
    if (!is_array($requestedOrder)) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'ترتیب آیکون‌ها معتبر نیست.']);
        exit;
    }

    try {
        $knownTiles = array_column(admin_icons_tiles(), 'href');
        $__tileIcons['_order'] = admin_icons_resolve_order($requestedOrder, $knownTiles);
        admin_icons_save($pdo, $__tileIcons);
        echo json_encode(['ok' => true]);
    } catch (Throwable $e) {
        error_log('Could not save admin dashboard tile order: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => 'ذخیره ترتیب آیکون‌ها انجام نشد. دوباره تلاش کنید.']);
    }
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_tile_layout') {
    header('Content-Type: application/json; charset=UTF-8');
    $requestedOrder = json_decode((string)($_POST['tile_order'] ?? ''), true);
    $requestedSections = json_decode((string)($_POST['tile_sections'] ?? ''), true);
    if (!is_array($requestedOrder) || !is_array($requestedSections)) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'چیدمان آیکون‌ها معتبر نیست.']);
        exit;
    }

    $tileSections = [];
    $customTileSections = [];
    foreach ($__dashboardTiles as $__tile) {
        $href = $__tile['href'];
        $section = $requestedSections[$href] ?? null;
        if (!is_string($section) || !in_array($section, $__dashboardSections, true)) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'گروه انتخاب‌شده برای یکی از آیکون‌ها معتبر نیست.']);
            exit;
        }
        if ($section !== $__defaultTileSections[$href]) $customTileSections[$href] = $section;
    }

    try {
        $__tileIcons['_order'] = admin_icons_resolve_order($requestedOrder, array_column($__dashboardTiles, 'href'));
        if ($customTileSections) $__tileIcons['_tile_sections'] = $customTileSections;
        else unset($__tileIcons['_tile_sections']);
        admin_icons_save($pdo, $__tileIcons);
        echo json_encode(['ok' => true]);
    } catch (Throwable $e) {
        error_log('Could not save admin dashboard tile layout: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => 'ذخیره چیدمان آیکون‌ها انجام نشد. دوباره تلاش کنید.']);
    }
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'dismiss_teacher_exam_print') {
    header('Content-Type: application/json; charset=UTF-8');
    if (!isset($_POST['csrf_token']) || !hash_equals($dashboardCsrfToken, (string)$_POST['csrf_token'])) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'درخواست معتبر نیست؛ صفحه را تازه‌سازی کنید.']);
        exit;
    }

    $examId = filter_var($_POST['exam_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($examId === false || $examId === null) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'درخواست چاپ معتبر نیست.']);
        exit;
    }

    try {
        $examExists = $pdo->prepare("
            SELECT 1 FROM class_exams
            WHERE id = ? AND created_by_role = 'teacher' AND exam_date >= CURDATE()
        ");
        $examExists->execute([$examId]);
        if (!$examExists->fetchColumn()) {
            http_response_code(404);
            echo json_encode(['ok' => false, 'error' => 'این درخواست چاپ دیگر در دسترس نیست.']);
            exit;
        }

        $dismiss = $pdo->prepare("
            INSERT INTO admin_dismissed_exam_print_requests (exam_id, dismissed_by)
            VALUES (?, ?)
            ON DUPLICATE KEY UPDATE dismissed_by = VALUES(dismissed_by), dismissed_at = CURRENT_TIMESTAMP
        ");
        $dismiss->execute([$examId, (int)(current_user()['id'] ?? 0)]);
        echo json_encode(['ok' => true]);
    } catch (Throwable $e) {
        error_log('Could not dismiss teacher exam print request: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => 'بستن درخواست چاپ انجام نشد. دوباره تلاش کنید.']);
    }
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_section_label') {
    header('Content-Type: application/json; charset=UTF-8');
    $sectionKey = $_POST['section_key'] ?? '';
    $sectionLabel = $_POST['section_label'] ?? '';
    if (!is_string($sectionKey) || !in_array($sectionKey, admin_icons_sections(), true)
        || !is_string($sectionLabel) || trim($sectionLabel) === '' || mb_strlen(trim($sectionLabel)) > 80) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'عنوان واردشده معتبر نیست؛ عنوان باید بین ۱ تا ۸۰ نویسه باشد.']);
        exit;
    }

    $sectionLabel = trim($sectionLabel);
    try {
        $sectionLabels = is_array($__tileIcons['_sections'] ?? null) ? $__tileIcons['_sections'] : [];
        if ($sectionLabel === $sectionKey) unset($sectionLabels[$sectionKey]);
        else $sectionLabels[$sectionKey] = $sectionLabel;
        if ($sectionLabels) $__tileIcons['_sections'] = $sectionLabels;
        else unset($__tileIcons['_sections']);
        admin_icons_save($pdo, $__tileIcons);
        echo json_encode(['ok' => true]);
    } catch (Throwable $e) {
        error_log('Could not save admin dashboard section label: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => 'ذخیره عنوان انجام نشد. دوباره تلاش کنید.']);
    }
    exit;
}

ob_start(fn($html) => admin_icons_filter($html, $__tileIcons));   // اعمال تنظیمات آیکون‌های داشبورد

// «نادیده گرفتن» هشدار نبودنِ شهریه برای یک کلاس
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'ack_tuition_warning') {
    try {
        $pdo->prepare("UPDATE classes SET tuition_warning_ack_at = pending_term_rollover_at WHERE id = ?")->execute([(int)($_POST['class_id'] ?? 0)]);
    } catch (Throwable $e) {}
    redirect('admin/dashboard.php');
}

$settings = get_settings();
$appName  = $settings['app_name'] ?? 'آموزشگاه زبان';
$appLogo  = $settings['app_logo'] ?? null;
$user     = current_user();

// ---- آمار کلی داشبورد ----
$totalClasses  = (int)$pdo->query("SELECT COUNT(*) c FROM classes WHERE is_active = 1")->fetch()['c'];
$totalStudents = (int)$pdo->query("SELECT COUNT(*) c FROM students WHERE is_active = 1")->fetch()['c'];
$totalTeachers = (int)$pdo->query("SELECT COUNT(*) c FROM teachers t JOIN users u ON u.id = t.user_id WHERE u.is_active = 1")->fetch()['c'];

$teacherExamPrintJobs = [];
$teacherExamPrintJobsError = false;
try {
    $teacherExamPrintJobs = $pdo->query("
        SELECT e.id, e.exam_type, e.from_page, e.to_page, e.exam_date, c.name AS class_name,
               COALESCE(b.title, 'تعیین‌نشده') AS book_title,
               (SELECT COUNT(*) FROM class_students cs
                JOIN students s ON s.id = cs.student_id
                WHERE cs.class_id = c.id AND cs.is_active = 1 AND s.is_active = 1) AS student_count
        FROM class_exams e
        JOIN classes c ON c.id = e.class_id
        LEFT JOIN books b ON b.id = c.book_id
        LEFT JOIN admin_dismissed_exam_print_requests d ON d.exam_id = e.id
        WHERE e.created_by_role = 'teacher' AND e.exam_date >= CURDATE() AND d.exam_id IS NULL
        ORDER BY e.exam_date ASC, e.created_at DESC, e.id DESC
        LIMIT 20
    ")->fetchAll();
} catch (Throwable $e) {
    error_log('Could not load teacher exam print requests: ' . $e->getMessage());
    $teacherExamPrintJobsError = true;
}
$cancellationNoticesHtml = cancel_staff_notices_html($pdo);

// غایبین امروز: غیرموجه (absent) + موجه (excused)
$totalAbsences = (int)$pdo->query("
    SELECT COUNT(*) c FROM attendance a
    JOIN class_sessions cs ON cs.id = a.session_id
    WHERE a.status IN ('absent','excused') AND cs.session_date = CURDATE()
")->fetch()['c'];
$totalExcused = (int)$pdo->query("
    SELECT COUNT(*) c FROM attendance a
    JOIN class_sessions cs ON cs.id = a.session_id
    WHERE a.status = 'excused' AND cs.session_date = CURDATE()
")->fetch()['c'];
$totalLate     = (int)$pdo->query("
    SELECT COUNT(*) c FROM attendance a
    JOIN class_sessions cs ON cs.id = a.session_id
    WHERE a.status = 'late' AND cs.session_date = CURDATE()
")->fetch()['c'];

// ---- کلاس‌هایی که معلم نمرات پایان‌ترم را نهایی کرده و منتظر تعیین
// کتاب/ترم جدید توسط مدیر هستند (جایگزین «میانگین نمرات» در بالای داشبورد) ----
$pendingRolloverClasses = $pdo->query("
    SELECT c.id, c.name, u.full_name AS teacher_name
    FROM classes c
    LEFT JOIN teachers tc ON tc.id = c.teacher_id
    LEFT JOIN users u ON u.id = tc.user_id
    WHERE c.pending_term_rollover = 1
    ORDER BY c.pending_term_rollover_at DESC
")->fetchAll();
$pendingRolloverCount = count($pendingRolloverClasses);

// ---- هشدار: معلم پایان ترم را اعلام کرده، ۳ روز گذشته و برای آن کلاس هنوز شهریه‌ای ثبت نشده ----
// (اعلام = نهایی‌کردن نمرات پایان‌ترم توسط معلم؛ فقط اعلام‌های ۶۰ روز اخیر)
try {
    $tuitionWarnings = $pdo->query("
        SELECT c.id, c.name, c.pending_term_rollover_at
        FROM classes c
        WHERE c.is_active = 1
          AND c.pending_term_rollover_at IS NOT NULL
          AND c.pending_term_rollover_at <= DATE_SUB(NOW(), INTERVAL 3 DAY)
          AND c.pending_term_rollover_at >= DATE_SUB(NOW(), INTERVAL 60 DAY)
          AND c.pending_term_rollover_at >= COALESCE((SELECT tuition_warning_since FROM app_settings ORDER BY id DESC LIMIT 1), '2000-01-01')
          AND (c.tuition_warning_ack_at IS NULL OR c.tuition_warning_ack_at < c.pending_term_rollover_at)
          AND NOT EXISTS (SELECT 1 FROM tuitions t WHERE t.class_id = c.id AND t.created_at >= c.pending_term_rollover_at)
        ORDER BY c.pending_term_rollover_at ASC
    ")->fetchAll();
} catch (Throwable $e) { $tuitionWarnings = []; }   // قبل از migration 9

// ---- بدهکاران با بدهی بالا (بر اساس آستانه‌ی تنظیم‌شده در تنظیمات) ----
require_once __DIR__ . '/../includes/Accounting.php';
$acc = new Accounting($pdo);
$highBalanceThreshold = isset($settings['high_balance_threshold']) && $settings['high_balance_threshold'] !== null
    ? (int)$settings['high_balance_threshold'] : null;
$highBalanceDebtorsCount = $highBalanceThreshold ? count($acc->getHighBalanceDebtors($highBalanceThreshold)) : 0;

// ---- آخرین غیبت‌ها (برای نمایش سریع) ----
// همه‌ی غایبین امروز (موجه و غیرموجه)؛ اگر امروز غایبی نبود، آخرین غیبت‌ها نمایش داده می‌شود
$absenceSql = "
    SELECT s.full_name, cs.session_date, c.name AS class_name, a.status
    FROM attendance a
    JOIN students s ON s.id = a.student_id
    JOIN class_sessions cs ON cs.id = a.session_id
    JOIN classes c ON c.id = cs.class_id
    WHERE a.status IN ('absent','excused')";
$recentAbsences = $pdo->query($absenceSql . " AND cs.session_date = CURDATE() ORDER BY c.name, s.full_name")->fetchAll();
$absencesAreToday = (bool)$recentAbsences;
if (!$recentAbsences) {
    $recentAbsences = $pdo->query($absenceSql . " ORDER BY cs.session_date DESC, a.id DESC LIMIT 15")->fetchAll();
}
$unexcusedAbsences = max(0, $totalAbsences - $totalExcused);
$unexcusedShare = $totalAbsences > 0 ? (int)round($unexcusedAbsences / $totalAbsences * 100) : 0;
$excusedShare = $totalAbsences > 0 ? 100 - $unexcusedShare : 0;
ze_admin_layout_start(
    'داشبورد مدیریت',
    'dashboard.php',
    [],
    'نمای کلی امروز و دسترسی سریع به بخش‌های آموزشگاه.'
);
?>
<div class="ze-dashboard">
    <section class="ze-dashboard-welcome">
        <div class="ze-dashboard-welcome-copy">
            <span class="ze-dashboard-date"><?= e(ui_jalali_dmy(date('Y-m-d'))) ?> <span aria-hidden="true">·</span> <?= e(date('H:i')) ?></span>
            <h2>سلام، <?= e($user['full_name'] ?? 'مدیر') ?></h2>
            <p>نمای کلی آموزشگاه و کارهای مهم امروز را از اینجا دنبال کنید.</p>
            <div class="ze-dashboard-welcome-actions">
                <a class="ze-dashboard-hero-action" href="classes.php?pending=1">
                    <?= ze_admin_icon('calendar') ?><span>بررسی تعیین ترم</span>
                    <?php if ($pendingRolloverCount > 0): ?><strong><?= number_format($pendingRolloverCount) ?></strong><?php endif; ?>
                </a>
                <a class="ze-dashboard-hero-link" href="students.php"><?= ze_admin_icon('people') ?><span>مدیریت دانش‌آموزان</span></a>
            </div>
        </div>
        <div class="ze-dashboard-welcome-art" aria-hidden="true">
            <span class="ze-dashboard-art-orbit ze-dashboard-art-orbit--one"></span>
            <span class="ze-dashboard-art-orbit ze-dashboard-art-orbit--two"></span>
            <span class="ze-dashboard-art-icon"><?= ze_admin_icon('chart') ?></span>
            <span class="ze-dashboard-art-spark ze-dashboard-art-spark--one"></span>
            <span class="ze-dashboard-art-spark ze-dashboard-art-spark--two"></span>
        </div>
    </section>

    <section class="ze-dashboard-stats" aria-label="آمار آموزشگاه">
        <a class="ze-dashboard-stat ze-dashboard-stat--violet" href="classes.php">
            <span class="ze-dashboard-stat-icon"><?= ze_admin_icon('school') ?></span>
            <span class="ze-dashboard-stat-label">کلاس‌های فعال</span>
            <strong><?= number_format($totalClasses) ?></strong>
            <span class="ze-dashboard-stat-note">مشاهدهٔ کلاس‌ها <?= ze_admin_icon('chevron') ?></span>
        </a>
        <a class="ze-dashboard-stat ze-dashboard-stat--blue" href="students.php">
            <span class="ze-dashboard-stat-icon"><?= ze_admin_icon('people') ?></span>
            <span class="ze-dashboard-stat-label">دانش‌آموزان</span>
            <strong><?= number_format($totalStudents) ?></strong>
            <span class="ze-dashboard-stat-note">مدیریت دانش‌آموزان <?= ze_admin_icon('chevron') ?></span>
        </a>
        <a class="ze-dashboard-stat ze-dashboard-stat--teal" href="teachers.php">
            <span class="ze-dashboard-stat-icon"><?= ze_admin_icon('people') ?></span>
            <span class="ze-dashboard-stat-label">معلمان فعال</span>
            <strong><?= number_format($totalTeachers) ?></strong>
            <span class="ze-dashboard-stat-note">مشاهدهٔ معلمان <?= ze_admin_icon('chevron') ?></span>
        </a>
        <a class="ze-dashboard-stat ze-dashboard-stat--rose" href="attendance_today.php">
            <span class="ze-dashboard-stat-icon"><?= ze_admin_icon('info') ?></span>
            <span class="ze-dashboard-stat-label">غیبت‌های امروز</span>
            <strong><?= number_format($totalAbsences) ?></strong>
            <span class="ze-dashboard-stat-note"><?= number_format($unexcusedAbsences) ?> غیرموجه · <?= number_format($totalExcused) ?> موجه</span>
        </a>
        <a class="ze-dashboard-stat ze-dashboard-stat--amber" href="attendance_today.php">
            <span class="ze-dashboard-stat-icon"><?= ze_admin_icon('clock') ?></span>
            <span class="ze-dashboard-stat-label">تأخیرهای امروز</span>
            <strong><?= number_format($totalLate) ?></strong>
            <span class="ze-dashboard-stat-note">بررسی حضور و غیاب <?= ze_admin_icon('chevron') ?></span>
        </a>
        <a class="ze-dashboard-stat ze-dashboard-stat--indigo" href="tuitions.php">
            <span class="ze-dashboard-stat-icon"><?= ze_admin_icon('wallet') ?></span>
            <span class="ze-dashboard-stat-label">حسابداری و شهریه</span>
            <strong>ورود</strong>
            <span class="ze-dashboard-stat-note">رفتن به امور مالی <?= ze_admin_icon('chevron') ?></span>
        </a>
    </section>

    <div class="ze-dashboard-columns">
        <div class="ze-dashboard-main-column">
            <?= $cancellationNoticesHtml ?>
            <?php if ($teacherExamPrintJobsError): ?>
                <section class="ze-card ze-dashboard-print-requests-error" role="status">
                    درخواست‌های چاپ در دسترس نیستند؛ اتصال دیتابیس و اجرای migration شمارهٔ ۱۳ را بررسی کنید.
                </section>
            <?php elseif ($teacherExamPrintJobs): ?>
                <section class="ze-card ze-dashboard-print-requests" aria-labelledby="teacher-exam-print-title">
                    <div class="ze-dashboard-panel-heading">
                        <div>
                            <span class="ze-dashboard-eyebrow">درخواست چاپ</span>
                            <h2 id="teacher-exam-print-title">اعلام امتحان معلمان</h2>
                        </div>
                        <span class="ze-dashboard-alert-count"><?= number_format(count($teacherExamPrintJobs)) ?></span>
                    </div>
                    <div class="ze-dashboard-print-request-list">
                        <?php foreach ($teacherExamPrintJobs as $printJob):
                            $examLabel = $printJob['exam_type'] === 'final' ? 'پایانترم' : 'میانترم';
                            $printMessage = 'کلاس ' . ui_class_number((string)$printJob['class_name'])
                                . ' به تعداد ' . ui_fa_digits((string)(int)$printJob['student_count'])
                                . ' تعداد برای کتاب ' . $printJob['book_title']
                                . ' ' . $examLabel . ' صفحه ' . ui_fa_digits((string)(int)$printJob['from_page'])
                                . ' تا ' . ui_fa_digits((string)(int)$printJob['to_page'])
                                . ' چاپ شود.';
                        ?>
                            <div class="ze-dashboard-print-request" role="status" data-print-request data-exam-id="<?= (int)$printJob['id'] ?>">
                                <span class="ze-dashboard-print-request-icon" aria-hidden="true"><?= ze_admin_icon('printer') ?></span>
                                <p><?= e($printMessage) ?></p>
                                <button type="button" class="ze-dashboard-print-request-dismiss" data-dismiss-print-request aria-label="بستن درخواست چاپ" title="بستن درخواست چاپ">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="m18 6-12 12M6 6l12 12"/></svg>
                                </button>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </section>
            <?php endif; ?>
            <section class="ze-dashboard-alerts ze-card" aria-labelledby="ze-dashboard-alerts-title">
                <div class="ze-dashboard-panel-heading">
                    <div>
                        <span class="ze-dashboard-eyebrow">نیازمند پیگیری</span>
                        <h2 id="ze-dashboard-alerts-title">هشدارهای مهم</h2>
                    </div>
                    <span class="ze-dashboard-alert-count"><?= number_format(count($tuitionWarnings) + ($pendingRolloverCount > 0 ? 1 : 0) + (($highBalanceThreshold && $highBalanceDebtorsCount > 0) ? 1 : 0)) ?></span>
                </div>
                <?php if (!$tuitionWarnings && $pendingRolloverCount <= 0 && !($highBalanceThreshold && $highBalanceDebtorsCount > 0)): ?>
                    <div class="ze-dashboard-empty-alert">
                        <?= ze_admin_icon('check') ?><span>در حال حاضر هشدار مهمی برای پیگیری وجود ندارد.</span>
                    </div>
                <?php endif; ?>
                <?php foreach ($tuitionWarnings as $tw): ?>
                    <div class="ze-dashboard-alert ze-dashboard-alert--danger">
                        <span class="ze-dashboard-alert-icon"><?= ze_admin_icon('info') ?></span>
                        <a href="tuitions.php" class="ze-dashboard-alert-copy">
                            <strong>شهریهٔ کلاس <?= e(ui_class_number((string)$tw['name'])) ?> ثبت نشده است</strong>
                            <span>پایان ترم این کلاس <?= e(ui_fa_digits((string)max(3, (int)floor((time() - strtotime($tw['pending_term_rollover_at'])) / 86400)))) ?> روز پیش اعلام شده است.</span>
                        </a>
                        <form method="POST" class="ze-dashboard-alert-action" onsubmit="return confirm('این هشدار برای این کلاس نادیده گرفته شود؟')">
                            <input type="hidden" name="action" value="ack_tuition_warning">
                            <input type="hidden" name="class_id" value="<?= (int)$tw['id'] ?>">
                            <button type="submit">نادیده گرفتن</button>
                        </form>
                    </div>
                <?php endforeach; ?>
                <?php if ($pendingRolloverCount > 0): ?>
                    <a href="classes.php?pending=1" class="ze-dashboard-alert ze-dashboard-alert--warning">
                        <span class="ze-dashboard-alert-icon"><?= ze_admin_icon('clock') ?></span>
                        <span class="ze-dashboard-alert-copy">
                            <strong>تعیین کتاب و ترم جدید</strong>
                            <span><?= number_format($pendingRolloverCount) ?> کلاس — <?= e(implode('، ', array_column(array_slice($pendingRolloverClasses, 0, 3), 'name'))) ?><?= $pendingRolloverCount > 3 ? ' و ...' : '' ?></span>
                        </span>
                        <?= ze_admin_icon('chevron') ?>
                    </a>
                <?php endif; ?>
                <?php if ($highBalanceThreshold && $highBalanceDebtorsCount > 0): ?>
                    <a href="high_balance_debtors.php" class="ze-dashboard-alert ze-dashboard-alert--danger">
                        <span class="ze-dashboard-alert-icon"><?= ze_admin_icon('info') ?></span>
                        <span class="ze-dashboard-alert-copy">
                            <strong>بدهکاران با بدهی بالا</strong>
                            <span><?= number_format($highBalanceDebtorsCount) ?> دانش‌آموز از آستانهٔ تعیین‌شده بیشتر بدهکارند.</span>
                        </span>
                        <?= ze_admin_icon('chevron') ?>
                    </a>
                <?php endif; ?>
            </section>

            <div class="ze-dashboard-overview-grid">
                <section class="ze-card ze-dashboard-attendance" aria-labelledby="ze-dashboard-attendance-title">
                    <div class="ze-dashboard-panel-heading">
                        <div>
                            <span class="ze-dashboard-eyebrow">وضعیت امروز</span>
                            <h2 id="ze-dashboard-attendance-title">حضور و غیاب</h2>
                        </div>
                        <a class="ze-dashboard-panel-link" href="attendance_today.php">جزئیات <?= ze_admin_icon('chevron') ?></a>
                    </div>
                    <div class="ze-dashboard-attendance-total">
                        <strong><?= number_format($totalAbsences) ?></strong>
                        <span>غیبت ثبت‌شده امروز</span>
                    </div>
                    <div class="ze-dashboard-attendance-bar" role="img" aria-label="<?= number_format($unexcusedAbsences) ?> غیبت غیرموجه و <?= number_format($totalExcused) ?> غیبت موجه">
                        <span class="ze-dashboard-attendance-bar--unexcused" style="width: <?= $unexcusedShare ?>%"></span>
                        <span class="ze-dashboard-attendance-bar--excused" style="width: <?= $excusedShare ?>%"></span>
                    </div>
                    <div class="ze-dashboard-attendance-legend">
                        <span><i class="ze-dashboard-legend-dot ze-dashboard-legend-dot--danger"></i>غیرموجه <strong><?= number_format($unexcusedAbsences) ?></strong></span>
                        <span><i class="ze-dashboard-legend-dot ze-dashboard-legend-dot--success"></i>موجه <strong><?= number_format($totalExcused) ?></strong></span>
                        <span><i class="ze-dashboard-legend-dot ze-dashboard-legend-dot--warning"></i>تأخیر <strong><?= number_format($totalLate) ?></strong></span>
                    </div>
                </section>
                <section class="ze-card ze-dashboard-search" aria-labelledby="ze-dashboard-search-title">
                    <div class="ze-dashboard-panel-heading">
                        <div>
                            <span class="ze-dashboard-eyebrow">دسترسی سریع</span>
                            <h2 id="ze-dashboard-search-title">جستجوی دانش‌آموز</h2>
                        </div>
                        <span class="ze-dashboard-search-icon"><?= ze_admin_icon('search') ?></span>
                    </div>
                    <p>نام دانش‌آموز یا کلاس را برای دسترسی سریع به اطلاعات وارد کنید.</p>
                    <form action="search.php" method="GET" class="ze-dashboard-search-form" role="search">
                        <label class="sr-only" for="ze-dashboard-search-input">جستجوی دانش‌آموز یا کلاس</label>
                        <input id="ze-dashboard-search-input" type="search" name="q" placeholder="نام دانش‌آموز یا کلاس..." autocomplete="off">
                        <button type="submit" aria-label="جستجو"><?= ze_admin_icon('search') ?></button>
                    </form>
                </section>
            </div>

        <!-- Navigation Grid -->
        <section class="ze-card ze-dashboard-shortcuts" aria-labelledby="ze-dashboard-shortcuts-title">
            <div class="ze-dashboard-panel-heading">
                <div>
                    <span class="ze-dashboard-eyebrow">میانبرها</span>
                    <h2 id="ze-dashboard-shortcuts-title">دسترسی سریع به امکانات</h2>
                    <p class="ze-dashboard-shortcuts-hint">آیکون‌ها را به گروه دلخواه بکشید و در فضای خالی رها کنید؛ برای جابه‌جایی بین بخش‌های دور، نزدیک لبه صفحه نگه دارید تا صفحه اسکرول شود.</p>
                </div>
            </div>
            <div class="ze-dashboard-search-form" role="search">
                <label class="sr-only" for="ze-dashboard-feature-search">جستجو بین امکانات پنل مدیریت</label>
                <input id="ze-dashboard-feature-search" type="search" placeholder="جستجو بین امکانات؛ معلمان، پیام‌ها، گزارش‌ها..." autocomplete="off" aria-controls="ze-dashboard-shortcut-grid">
                <span class="ze-dashboard-search-icon" aria-hidden="true"><?= ze_admin_icon('search') ?></span>
            </div>
            <p id="ze-dashboard-feature-search-empty" class="px-5 pb-4 text-xs text-zinc-500 dark:text-zinc-400" role="status" hidden>امکانی با این عبارت پیدا نشد.</p>
            <div class="ze-dashboard-shortcut-grid" id="ze-dashboard-shortcut-grid">
                <h3 class="ze-dashboard-section-label">آموزشگاه و حضور و غیاب</h3>
                <a href="classes.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-blue-500 transition-all active:scale-95">
                    <div class="w-12 h-12 rounded-xl bg-blue-500 flex items-center justify-center">
                        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 21V5a2 2 0 00-2-2H7a2 2 0 00-2 2v16m14 0h2M19 21H5m0 0H3m4-14h2m-2 4h2m4-4h2m-2 4h2"/></svg>
                    </div>
                    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">کلاس‌ها</span>
                </a>
                <a href="students.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-green-500 transition-all active:scale-95">
                    <div class="w-12 h-12 rounded-xl bg-green-500 flex items-center justify-center">
                        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 20h5v-2a4 4 0 00-3-3.87M9 20H4v-2a4 4 0 013-3.87m6-1.13a4 4 0 10-4-4 4 4 0 004 4zm6 0a4 4 0 10-4-4"/></svg>
                    </div>
                    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">دانش‌آموزان</span>
                </a>
                <a href="teachers.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-purple-500 transition-all active:scale-95">
                    <div class="w-12 h-12 rounded-xl bg-purple-500 flex items-center justify-center">
                        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 14l9-5-9-5-9 5 9 5zm0 0l6.16-3.42A12.083 12.083 0 0118 18.165M12 14l-6.16-3.42A12.083 12.083 0 006 18.165"/></svg>
                    </div>
                    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">معلمان</span>
                </a>
                <a href="academic_years.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-orange-500 transition-all active:scale-95">
                    <div class="w-12 h-12 rounded-xl bg-orange-500 flex items-center justify-center">
                        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
                    </div>
                    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">سال/ترم</span>
                </a>
                <a href="attendance_overview.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-amber-500 transition-all active:scale-95">
                    <div class="w-12 h-12 rounded-xl bg-amber-500 flex items-center justify-center">
                        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                    </div>
                    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">حضور و غیاب</span>
                </a>
                <a href="teacher_attendance.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-cyan-500 transition-all active:scale-95">
                    <div class="w-12 h-12 rounded-xl bg-cyan-500 flex items-center justify-center">
                        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z"/></svg>
                    </div>
                    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">حضور و غیاب معلمان</span>
                </a>
                <h3 class="ze-dashboard-section-label">ارتباطات و پیام‌رسانی</h3>
                <a href="messages.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-purple-500 transition-all active:scale-95 relative">
                    <div class="w-12 h-12 rounded-xl bg-purple-500 flex items-center justify-center">
                        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 10h.01M12 10h.01M16 10h.01M9 16H5a2 2 0 01-2-2V6a2 2 0 012-2h14a2 2 0 012 2v8a2 2 0 01-2 2h-5l-5 5v-5z"/></svg>
                    </div>
                    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">پیام‌ها</span>
                </a>
                <a href="sms_parents.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-pink-500 transition-all active:scale-95">
                    <div class="w-12 h-12 rounded-xl bg-pink-500 flex items-center justify-center">
                        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 8l7.89 5.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"/></svg>
                    </div>
                    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">پیامک به همه اولیا</span>
                </a>
                <a href="sms_teacher.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-violet-500 transition-all active:scale-95">
                    <div class="w-12 h-12 rounded-xl bg-violet-500 flex items-center justify-center">
                        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 8l7.89 5.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"/></svg>
                    </div>
                    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">پیامک به معلمان</span>
                </a>
                <a href="shad_links.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-indigo-500 transition-all active:scale-95">
                    <div class="w-12 h-12 rounded-xl bg-indigo-500 flex items-center justify-center">
                        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 8h2a2 2 0 012 2v6a2 2 0 01-2 2h-2v4l-4-4H9a1.994 1.994 0 01-1.414-.586m0 0L11 14h4a2 2 0 002-2V6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h1v4l3.586-3.586z"/></svg>
                    </div>
                    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">لینک گروه‌های شاد</span>
                </a>
                <h3 class="ze-dashboard-section-label">گزارش‌ها و آمار</h3>
                <a href="reports.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-rose-500 transition-all active:scale-95">
                    <div class="w-12 h-12 rounded-xl bg-rose-500 flex items-center justify-center">
                        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2"/></svg>
                    </div>
                    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">گزارش‌ها</span>
                </a>
                <a href="advanced_reports.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-indigo-500 transition-all active:scale-95">
                    <div class="w-12 h-12 rounded-xl bg-indigo-500 flex items-center justify-center">
                        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 3.055A9.001 9.001 0 1020.945 13H11V3.055z"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20.488 9H15V3.512A9.025 9.025 0 0120.488 9z"/></svg>
                    </div>
                    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">گزارشات پیشرفته</span>
                </a>
                <h3 class="ze-dashboard-section-label">ابزارهای آموزشی</h3>
                 <a href="scores_approval.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-teal-500 transition-all active:scale-95">
    <div class="w-12 h-12 rounded-xl bg-teal-500 flex items-center justify-center">
        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                d="M9 12l2 2 4-4M7 4H4a1 1 0 00-1 1v14a1 1 0 001 1h16a1 1 0 001-1V5a1 1 0 00-1-1h-3M9 4h6a1 1 0 011 1v0a1 1 0 01-1 1H9a1 1 0 01-1-1v0a1 1 0 011-1z"/>
        </svg>
    </div>
    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">تایید نمرات</span>
</a>
<a href="books.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-emerald-500 transition-all active:scale-95">
    <div class="w-12 h-12 rounded-xl bg-emerald-500 flex items-center justify-center">
        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 6.253v13m0-13C10.832 5.477 9.246 5 7.5 5S4.168 5.477 3 6.253v13C4.168 18.477 5.754 18 7.5 18s3.332.477 4.5 1.253m0-13C13.168 5.477 14.754 5 16.5 5c1.747 0 3.332.477 4.5 1.253v13C19.832 18.477 18.247 18 16.5 18c-1.746 0-3.332.477-4.5 1.253"/>
        </svg>
    </div>
    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">کتاب‌ها</span>
</a>
<a href="podcast.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-fuchsia-500 transition-all active:scale-95">
    <div class="w-12 h-12 rounded-xl bg-fuchsia-500 flex items-center justify-center">
        <svg class="w-6 h-6 text-white" fill="currentColor" viewBox="0 0 24 24"><path d="M12 3c-4.97 0-9 4.03-9 9a9 9 0 0018 0c0-4.97-4.03-9-9-9zm0 3a1 1 0 011 1v5a1 1 0 01-.293.707l-3 3a1 1 0 01-1.414-1.414L11 11.586V7a1 1 0 011-1z"/></svg>
    </div>
    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">پادکست</span>
</a>
<a href="podcast_plus.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-violet-500 transition-all active:scale-95">
    <div class="w-12 h-12 rounded-xl bg-violet-500 flex items-center justify-center">
        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 3v18m9-9H3"/></svg>
    </div>
    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">پادکست پلاس</span>
</a>
<h3 class="ze-dashboard-section-label">امور مالی و شهریه</h3>
<a href="tuitions.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-lime-500 transition-all active:scale-95">
    <div class="w-12 h-12 rounded-xl bg-lime-600 flex items-center justify-center">
        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 9V7a4 4 0 00-8 0v2M5 9h14l1 11H4L5 9z"/>
        </svg>
    </div>
    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">حسابداری و شهریه</span>
</a>
<a href="high_balance_debtors.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-red-500 transition-all active:scale-95">
    <div class="w-12 h-12 rounded-xl bg-red-500 flex items-center justify-center">
        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/></svg>
    </div>
    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">بدهکاران بدهی بالا</span>
</a>
<a href="withdrawn_debtors.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-amber-600 transition-all active:scale-95">
    <div class="w-12 h-12 rounded-xl bg-amber-600 flex items-center justify-center">
        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1"/></svg>
    </div>
    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">بدهکاران انصرافی</span>
</a>
<h3 class="ze-dashboard-section-label">دفترچه‌ها و کاربران</h3>
<a href="contacts.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-emerald-500 transition-all active:scale-95">
    <div class="w-12 h-12 rounded-xl bg-emerald-500 flex items-center justify-center">
        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 5a2 2 0 012-2h3.28a1 1 0 01.948.684l1.498 4.493a1 1 0 01-.502 1.21l-2.257 1.13a11.042 11.042 0 005.516 5.516l1.13-2.257a1 1 0 011.21-.502l4.493 1.498a1 1 0 01.684.949V19a2 2 0 01-2 2h-1C9.716 21 3 14.284 3 6V5z"/></svg>
    </div>
    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">دفترچه تماس</span>
</a>
<a href="teacher_contacts.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-emerald-600 transition-all active:scale-95">
    <div class="w-12 h-12 rounded-xl bg-emerald-600 flex items-center justify-center">
        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 14l9-5-9-5-9 5 9 5z"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 14l6.16-3.422A12.083 12.083 0 0121 15.5v.5a12.083 12.083 0 01-2.84 4.922L12 14z"/></svg>
    </div>
    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">دفترچه تلفن معلمان</span>
</a>
<a href="secretaries.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-fuchsia-500 transition-all active:scale-95">
    <div class="w-12 h-12 rounded-xl bg-fuchsia-500 flex items-center justify-center">
        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z"/></svg>
    </div>
    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">مدیریت منشی‌ها</span>
</a>
<h3 class="ze-dashboard-section-label">نظرسنجی</h3>
<a href="survey_questions.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-violet-500 transition-all active:scale-95">
    <div class="w-12 h-12 rounded-xl bg-violet-500 flex items-center justify-center">
        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8.228 9c.549-1.165 2.03-2 3.772-2 2.21 0 4 1.343 4 3 0 1.4-1.278 2.575-3.006 2.907-.542.104-.994.54-.994 1.093m0 3h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
    </div>
    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">سوالات نظرسنجی</span>
</a>

<a href="survey_reports.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-orange-500 transition-all active:scale-95">
    <div class="w-12 h-12 rounded-xl bg-orange-500 flex items-center justify-center">
        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z"/></svg>
    </div>
    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">گزارش نظرسنجی</span>
</a>
<h3 class="ze-dashboard-section-label">پیامک‌ها و اطلاع‌رسانی</h3>
<a href="sms_templates.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-sky-500 transition-all active:scale-95">
    <div class="w-12 h-12 rounded-xl bg-sky-500 flex items-center justify-center">
        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 10h.01M12 10h.01M16 10h.01M9 16H5a2 2 0 01-2-2V6a2 2 0 012-2h14a2 2 0 012 2v8a2 2 0 01-2 2h-5l-5 5v-5z"/>
        </svg>
    </div>
    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">قالب‌های پیامک</span>
</a>
<a href="sms_history.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-teal-500 transition-all active:scale-95">
    <div class="w-12 h-12 rounded-xl bg-teal-500 flex items-center justify-center">
        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/>
        </svg>
    </div>
    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">تاریخچه پیامک‌ها</span>
</a>

<a href="about.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-sky-500 transition-all active:scale-95">
    <div class="w-12 h-12 rounded-xl bg-sky-500 flex items-center justify-center">
        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/>
        </svg>
    </div>
    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">درباره ما</span>
</a>
<a href="exam_sms_recipients.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-teal-500 transition-all active:scale-95">
    <div class="w-12 h-12 rounded-xl bg-teal-500 flex items-center justify-center">
        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 5a2 2 0 012-2h3.28a1 1 0 01.948.684l1.498 4.493a1 1 0 01-.502 1.21l-2.257 1.13a11.042 11.042 0 005.516 5.516l1.13-2.257a1 1 0 011.21-.502l4.493 1.498a1 1 0 01.684.949V19a2 2 0 01-2 2h-1C9.716 21 3 14.284 3 6V5z"/></svg>
    </div>
    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">گیرنده‌ی پیامک امتحان</span>
</a>
<a href="exams.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-blue-500 transition-all active:scale-95">
    <div class="w-12 h-12 rounded-xl bg-blue-500 flex items-center justify-center">
        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/></svg>
    </div>
    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">اعلام امتحان</span>
</a>
<a href="cancellations.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-red-500 transition-all active:scale-95">
    <div class="w-12 h-12 rounded-xl bg-red-500 flex items-center justify-center">
        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z"/></svg>
    </div>
    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">اعلام کنسلی کلاس</span>
</a>
<?php try { $pendingCounsel = (int)$pdo->query("SELECT COUNT(*) FROM counseling_notes WHERE status='pending'")->fetchColumn(); } catch (Throwable $e) { $pendingCounsel = 0; } ?>
<a href="counseling.php" class="relative bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-pink-500 transition-all active:scale-95">
    <?php if ($pendingCounsel > 0): ?><span class="absolute top-2 left-2 min-w-[20px] h-5 px-1.5 rounded-full bg-red-500 text-white text-[10px] font-bold flex items-center justify-center"><?= $pendingCounsel ?></span><?php endif; ?>
    <div class="w-12 h-12 rounded-xl bg-pink-500 flex items-center justify-center">
        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 10h.01M12 10h.01M16 10h.01M9 16H5a2 2 0 01-2-2V6a2 2 0 012-2h14a2 2 0 012 2v8a2 2 0 01-2 2h-5l-5 5v-5z"/></svg>
    </div>
    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">مشاوره اختصاصی</span>
</a>
<h3 class="ze-dashboard-section-label">فعالیت‌های آموزشی</h3>
<a href="class_toppers.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-violet-500 transition-all active:scale-95">
    <div class="w-12 h-12 rounded-xl bg-violet-500 flex items-center justify-center">
        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 3l2.2 5.2L20 9l-4.3 3.8 1.2 5.7L12 15.6l-4.9 2.9 1.2-5.7L4 9l5.8-.8L12 3z"/></svg>
    </div>
    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">برترین‌های کلاس</span>
</a>
<a href="class_ranking.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-amber-500 transition-all active:scale-95">
    <div class="w-12 h-12 rounded-xl bg-amber-500 flex items-center justify-center">
        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 3v4M3 5h4M6 17v4m-2-2h4m5-16l2.286 6.857L21 12l-5.714 2.143L13 21l-2.286-6.857L5 12l5.714-2.143L13 3z"/></svg>
    </div>
    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">رتبه‌بندی فعال‌ترین‌ها</span>
</a>
<a href="quiz.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-blue-500 transition-all active:scale-95">
    <div class="w-12 h-12 rounded-xl bg-blue-500 flex items-center justify-center">
        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4M7.835 4.697a3.42 3.42 0 001.946-.806 3.42 3.42 0 014.438 0 3.42 3.42 0 001.946.806 3.42 3.42 0 013.138 3.138 3.42 3.42 0 00.806 1.946 3.42 3.42 0 010 4.438 3.42 3.42 0 00-.806 1.946 3.42 3.42 0 01-3.138 3.138 3.42 3.42 0 00-1.946.806 3.42 3.42 0 01-4.438 0 3.42 3.42 0 00-1.946-.806 3.42 3.42 0 01-3.138-3.138 3.42 3.42 0 00-.806-1.946 3.42 3.42 0 010-4.438 3.42 3.42 0 00.806-1.946 3.42 3.42 0 013.138-3.138z"/></svg>
    </div>
    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">آزمون تستی</span>
</a>
<a href="leitner.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-orange-500 transition-all active:scale-95">
    <div class="w-12 h-12 rounded-xl bg-orange-500 flex items-center justify-center">
        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4"/></svg>
    </div>
    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">جعبه لایتنر</span>
</a>
<a href="virtual_classes.php" class="bg-gradient-to-br from-emerald-100 via-green-50 to-teal-100 dark:from-emerald-900/60 dark:via-zinc-900 dark:to-teal-900/50 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-emerald-200 dark:border-emerald-800 hover:border-green-500 transition-all active:scale-95 shadow-sm shadow-emerald-500/10">
    <div class="w-12 h-12 rounded-xl bg-green-500 flex items-center justify-center">
        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 10l4.5 2.25L15 14.5v-4.5zm-11 8V6m0 12h7m-7-6h7m0-6h7a2 2 0 012 2v8a2 2 0 01-2 2h-7V6z"/></svg>
    </div>
    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">کلاس مجازی</span>
</a>
<a href="educational_videos.php" class="bg-gradient-to-br from-fuchsia-100 via-pink-50 to-violet-100 dark:from-fuchsia-900/50 dark:via-zinc-900 dark:to-violet-900/50 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-fuchsia-200 dark:border-fuchsia-800 hover:border-fuchsia-500 transition-all active:scale-95 shadow-sm shadow-fuchsia-500/10">
    <div class="w-12 h-12 rounded-xl bg-fuchsia-500 flex items-center justify-center">
        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><rect x="3" y="5" width="18" height="14" rx="3"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 9l5 3-5 3V9z"/></svg>
    </div>
    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">ویدیوهای آموزشی</span>
</a>
<h3 class="ze-dashboard-section-label">حساب و تنظیمات</h3>
<a href="../fingerprint.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-indigo-500 transition-all active:scale-95">
    <div class="w-12 h-12 rounded-xl bg-indigo-500 flex items-center justify-center">
        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 11c0 3.517-1.009 6.799-2.753 9.571m-3.44-2.04l.054-.09A13.916 13.916 0 008 11a4 4 0 118 0c0 1.017-.07 2.019-.203 3m-2.118 6.844A21.88 21.88 0 0015.171 17m3.839 1.132c.645-2.266.99-4.659.99-7.132A8 8 0 008 4.07M3 15.364c.64-1.319 1-2.8 1-4.364 0-1.457.39-2.823 1.07-4"/></svg>
    </div>
    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">ورود با اثر انگشت</span>
</a>
<a href="icons.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-lime-500 transition-all active:scale-95">
    <div class="w-12 h-12 rounded-xl bg-lime-500 flex items-center justify-center">
        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M7 21a4 4 0 01-4-4V5a2 2 0 012-2h4a2 2 0 012 2v12a4 4 0 01-4 4zm0 0h12a2 2 0 002-2v-4a2 2 0 00-2-2h-2.343M11 7.343l1.657-1.657a2 2 0 012.828 0l2.829 2.829a2 2 0 010 2.828l-8.486 8.485M7 17h.01"/></svg>
    </div>
    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">چیدمان پنل اولیا</span>
</a>
<a href="password.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-sky-500 transition-all active:scale-95">
    <div class="w-12 h-12 rounded-xl bg-sky-500 flex items-center justify-center">
        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z"/>
        </svg>
    </div>
    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">تغییر رمز عبور</span>
</a>


            </div>
        </section>
        </div>

        <aside class="ze-dashboard-aside">
            <section class="ze-card ze-dashboard-activity" aria-labelledby="ze-dashboard-activity-title">
                <div class="ze-dashboard-panel-heading">
                    <div>
                        <span class="ze-dashboard-eyebrow">پیگیری حضور</span>
                        <h2 id="ze-dashboard-activity-title"><?= $absencesAreToday ? 'غایبین امروز' : 'آخرین غیبت‌ها' ?></h2>
                    </div>
                    <span class="ze-dashboard-activity-count"><?= number_format(count($recentAbsences)) ?></span>
                </div>
                <?php if ($recentAbsences): ?>
                <div class="ze-dashboard-activity-list">
                <?php foreach ($recentAbsences as $row): ?>
                <div class="ze-dashboard-activity-item">
                    <span class="ze-dashboard-activity-copy">
                        <strong><?= e($row['full_name']) ?></strong>
                        <span><?= e($row['class_name']) ?><?php if (!$absencesAreToday): ?> <i>·</i> <?= e(gregorianToJalali($row['session_date'])) ?><?php endif; ?></span>
                    </span>
                    <span class="ze-dashboard-absence-status <?= $row['status'] === 'excused' ? 'is-excused' : 'is-unexcused' ?>"><?= $row['status'] === 'excused' ? 'موجه' : 'غیرموجه' ?></span>
                </div>
                <?php endforeach; ?>
                </div>
                <?php else: ?>
                <div class="ze-dashboard-empty-activity">
                    <?= ze_admin_icon('check') ?>
                    <strong>غیبتی برای نمایش نیست</strong>
                    <span>در این بخش، غیبت‌های امروز یا آخرین غیبت‌های ثبت‌شده نمایش داده می‌شوند.</span>
                </div>
                <?php endif; ?>
                <a class="ze-dashboard-activity-link" href="attendance_today.php">مشاهدهٔ حضور و غیاب <?= ze_admin_icon('chevron') ?></a>
            </section>
        </aside>
    </div>
</div>

<script>
(() => {
    document.querySelectorAll('.ze-dashboard-section-label[data-section-key]').forEach(heading => {
        const editButton = heading.querySelector('[data-section-edit]');
        const title = heading.querySelector('[data-section-title]');
        if (!editButton || !title) return;

        editButton.addEventListener('click', () => {
            if (heading.querySelector('[data-section-editor]')) return;

            const input = document.createElement('input');
            input.type = 'text';
            input.maxLength = 80;
            input.value = title.textContent.trim();
            input.className = 'ze-dashboard-section-input';
            input.setAttribute('aria-label', 'عنوان گروه');

            const actions = document.createElement('span');
            actions.className = 'ze-dashboard-section-editor';
            actions.setAttribute('data-section-editor', '');
            let savingTitle = false;

            const saveButton = document.createElement('button');
            saveButton.type = 'button';
            saveButton.className = 'ze-dashboard-section-save';
            saveButton.textContent = 'ذخیره';

            const cancelButton = document.createElement('button');
            cancelButton.type = 'button';
            cancelButton.className = 'ze-dashboard-section-cancel';
            cancelButton.textContent = 'لغو';

            title.replaceWith(input);
            editButton.hidden = true;
            actions.append(saveButton, cancelButton);
            heading.appendChild(actions);
            input.focus();
            input.select();

            const closeEditor = () => {
                input.replaceWith(title);
                editButton.hidden = false;
                actions.remove();
            };
            const saveTitle = async () => {
                if (savingTitle) return;
                const label = input.value.trim();
                if (!label || label.length > 80) {
                    if (window.ZabaneAdmin) window.ZabaneAdmin.toast('عنوان باید بین ۱ تا ۸۰ نویسه باشد.', 'warning');
                    input.focus();
                    return;
                }

                savingTitle = true;
                saveButton.disabled = true;
                cancelButton.disabled = true;
                try {
                    const response = await fetch('dashboard.php', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
                        body: new URLSearchParams({
                            action: 'save_section_label',
                            section_key: heading.dataset.sectionKey,
                            section_label: label
                        })
                    });
                    const result = await response.json().catch(() => null);
                    if (!response.ok || !result || !result.ok) {
                        throw new Error(result && result.error ? result.error : 'ذخیره عنوان انجام نشد. دوباره تلاش کنید.');
                    }

                    title.textContent = label;
                    editButton.setAttribute('aria-label', `ویرایش عنوان ${label}`);
                    closeEditor();
                    if (window.ZabaneAdmin) window.ZabaneAdmin.toast('عنوان گروه ذخیره شد.');
                } catch (error) {
                    savingTitle = false;
                    saveButton.disabled = false;
                    cancelButton.disabled = false;
                    if (window.ZabaneAdmin) window.ZabaneAdmin.toast(error.message || 'ذخیره عنوان انجام نشد.', 'danger');
                }
            };

            saveButton.addEventListener('click', saveTitle);
            cancelButton.addEventListener('click', () => {
                if (!savingTitle) closeEditor();
            });
            input.addEventListener('keydown', event => {
                if (savingTitle) return;
                if (event.key === 'Enter') saveTitle();
                if (event.key === 'Escape') closeEditor();
            });
        });
    });
})();
</script>
<script>
(() => {
    const section = document.querySelector('.ze-dashboard-print-requests');
    if (!section) return;

    const csrfToken = <?= json_encode($dashboardCsrfToken, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
    section.addEventListener('click', async event => {
        const button = event.target.closest('[data-dismiss-print-request]');
        if (!button) return;

        const request = button.closest('[data-print-request]');
        if (!request || button.disabled) return;
        button.disabled = true;
        try {
            const response = await fetch('dashboard.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
                body: new URLSearchParams({
                    action: 'dismiss_teacher_exam_print',
                    exam_id: request.dataset.examId,
                    csrf_token: csrfToken
                })
            });
            const result = await response.json().catch(() => null);
            if (!response.ok || !result || !result.ok) {
                throw new Error(result && result.error ? result.error : 'بستن درخواست چاپ انجام نشد.');
            }

            request.remove();
            const remaining = section.querySelectorAll('[data-print-request]').length;
            if (!remaining) {
                section.remove();
            } else {
                const count = section.querySelector('.ze-dashboard-alert-count');
                if (count) count.textContent = new Intl.NumberFormat('fa-IR').format(remaining);
            }
        } catch (error) {
            button.disabled = false;
            if (window.ZabaneAdmin) window.ZabaneAdmin.toast(error.message || 'بستن درخواست چاپ انجام نشد.', 'danger');
        }
    });
})();
</script>
<script>
(() => {
    const grid = document.querySelector('.ze-dashboard-shortcut-grid');
    if (!grid) return;

    const tileSections = <?= json_encode($__tileSections, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
    const tiles = () => Array.from(grid.querySelectorAll(':scope > a'));
    const headings = Array.from(grid.querySelectorAll(':scope > h3[data-section-key]'));
    const headingBySection = new Map(headings.map(heading => [heading.dataset.sectionKey, heading]));
    const hrefOf = tile => tile.getAttribute('href');
    const sectionOf = tile => tileSections[hrefOf(tile)];

    const groups = new Map(headings.map(heading => [heading.dataset.sectionKey, []]));
    tiles().forEach(tile => {
        const section = sectionOf(tile);
        const group = groups.get(section) || groups.get(headings[0] && headings[0].dataset.sectionKey);
        if (group) group.push(tile);
    });
    tiles().forEach(tile => tile.remove());
    headings.forEach(heading => {
        const group = groups.get(heading.dataset.sectionKey) || [];
        const nextHeading = heading.nextElementSibling;
        group.forEach(tile => grid.insertBefore(tile, nextHeading));
    });

    let draggedTile = null;
    let saving = false;
    let pointerY = 0;
    let autoScrollFrame = 0;

    tiles().forEach(tile => {
        tile.draggable = true;
        tile.setAttribute('aria-grabbed', 'false');
    });

    const distanceToElement = (element, x, y) => {
        const bounds = element.getBoundingClientRect();
        const dx = Math.max(bounds.left - x, 0, x - bounds.right);
        const dy = Math.max(bounds.top - y, 0, y - bounds.bottom);
        return dx * dx + dy * dy;
    };
    const nearestElement = (elements, x, y) => elements.reduce((nearest, element) => {
        return distanceToElement(element, x, y) < distanceToElement(nearest, x, y) ? element : nearest;
    });
    const nearestSection = (x, y) => {
        const candidates = [...headings, ...tiles()];
        if (!candidates.length) return null;
        const nearest = nearestElement(candidates, x, y);
        return nearest.matches('h3') ? nearest.dataset.sectionKey : sectionOf(nearest);
    };
    const shouldInsertBefore = (tile, event) => {
        const bounds = tile.getBoundingClientRect();
        const middleY = bounds.top + bounds.height / 2;
        const nearMiddle = Math.abs(event.clientY - middleY) < bounds.height * 0.25;
        return nearMiddle
            ? (getComputedStyle(grid).direction === 'rtl'
                ? event.clientX > bounds.left + bounds.width / 2
                : event.clientX < bounds.left + bounds.width / 2)
            : event.clientY < middleY;
    };
    const autoScroll = () => {
        if (!draggedTile) {
            autoScrollFrame = 0;
            return;
        }
        const edgeSize = 84;
        const maxSpeed = 24;
        let delta = 0;
        if (pointerY < edgeSize) delta = -Math.ceil((edgeSize - pointerY) / 3);
        else if (pointerY > window.innerHeight - edgeSize) {
            delta = Math.ceil((pointerY - (window.innerHeight - edgeSize)) / 3);
        }
        delta = Math.max(-maxSpeed, Math.min(maxSpeed, delta));
        const maxScroll = document.documentElement.scrollHeight - window.innerHeight;
        if ((delta < 0 && window.scrollY <= 0) || (delta > 0 && window.scrollY >= maxScroll)) delta = 0;
        if (delta) {
            window.scrollBy(0, delta);
            autoScrollFrame = window.requestAnimationFrame(autoScroll);
        } else {
            autoScrollFrame = 0;
        }
    };

    grid.addEventListener('dragstart', event => {
        const tile = event.target instanceof Element ? event.target.closest('a') : null;
        if (saving || !tile || !grid.contains(tile)) {
            event.preventDefault();
            return;
        }
        draggedTile = tile;
        tile.classList.add('is-dragging');
        tile.setAttribute('aria-grabbed', 'true');
        event.dataTransfer.effectAllowed = 'move';
        event.dataTransfer.setData('text/plain', tile.getAttribute('href'));
    });

    document.addEventListener('dragover', event => {
        if (!draggedTile) return;
        pointerY = event.clientY;
        if (grid.contains(event.target)) {
            event.preventDefault();
            event.dataTransfer.dropEffect = 'move';
        }
        if (!autoScrollFrame) autoScrollFrame = window.requestAnimationFrame(autoScroll);
    });

    grid.addEventListener('drop', async event => {
        if (!draggedTile || !grid.contains(event.target)) return;
        event.preventDefault();

        const previousChildren = Array.from(grid.childNodes);
        const previousSections = { ...tileSections };
        const target = event.target instanceof Element ? event.target : null;
        const targetTile = target && target.closest('a');
        const targetHeading = target && target.closest('h3[data-section-key]');
        let destination = targetTile && targetTile !== draggedTile
            ? sectionOf(targetTile)
            : targetHeading ? targetHeading.dataset.sectionKey : nearestSection(event.clientX, event.clientY);
        if (!headingBySection.has(destination)) return;

        const destinationTiles = tiles().filter(tile => tile !== draggedTile && sectionOf(tile) === destination);
        let insertionTarget = targetTile && destinationTiles.includes(targetTile) ? targetTile : null;
        let insertBefore = true;
        if (insertionTarget) {
            insertBefore = shouldInsertBefore(insertionTarget, event);
        } else if (targetHeading && targetHeading.dataset.sectionKey === destination) {
            insertionTarget = destinationTiles[0] || null;
            insertBefore = true;
        } else if (destinationTiles.length) {
            insertionTarget = nearestElement(destinationTiles, event.clientX, event.clientY);
            insertBefore = shouldInsertBefore(insertionTarget, event);
        }

        tileSections[hrefOf(draggedTile)] = destination;
        if (insertionTarget) {
            if (insertBefore) grid.insertBefore(draggedTile, insertionTarget);
            else insertionTarget.after(draggedTile);
        } else {
            headingBySection.get(destination).after(draggedTile);
        }

        const tileOrder = tiles().map(tile => tile.getAttribute('href'));
        const previousOrder = previousChildren.filter(node => node instanceof HTMLAnchorElement).map(hrefOf);
        const orderChanged = tileOrder.some((href, index) => href !== previousOrder[index]);
        const sectionChanged = tileSections[hrefOf(draggedTile)] !== previousSections[hrefOf(draggedTile)];
        if (!orderChanged && !sectionChanged) return;

        saving = true;
        try {
            const response = await fetch('dashboard.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
                body: new URLSearchParams({
                    action: 'save_tile_layout',
                    tile_order: JSON.stringify(tileOrder),
                    tile_sections: JSON.stringify(tileSections)
                })
            });
            const result = await response.json().catch(() => null);
            if (!response.ok || !result || !result.ok) {
                throw new Error(result && result.error ? result.error : 'ذخیره چیدمان آیکون‌ها انجام نشد. دوباره تلاش کنید.');
            }
            if (window.ZabaneAdmin) window.ZabaneAdmin.toast('چیدمان آیکون‌ها ذخیره شد.');
        } catch (error) {
            grid.replaceChildren(...previousChildren);
            Object.keys(tileSections).forEach(href => delete tileSections[href]);
            Object.assign(tileSections, previousSections);
            if (window.ZabaneAdmin) window.ZabaneAdmin.toast(error.message || 'ذخیره چیدمان آیکون‌ها انجام نشد.', 'danger');
        } finally {
            saving = false;
        }
    });

    grid.addEventListener('dragend', () => {
        if (draggedTile) {
            draggedTile.classList.remove('is-dragging');
            draggedTile.setAttribute('aria-grabbed', 'false');
        }
        draggedTile = null;
        if (autoScrollFrame) window.cancelAnimationFrame(autoScrollFrame);
        autoScrollFrame = 0;
    });
})();
</script>
<script>
(() => {
    const input = document.getElementById('ze-dashboard-feature-search');
    const grid = document.getElementById('ze-dashboard-shortcut-grid');
    const emptyState = document.getElementById('ze-dashboard-feature-search-empty');
    if (!input || !grid || !emptyState) return;

    const entries = [];
    let heading = null;
    Array.from(grid.children).forEach(item => {
        if (item.matches('h3[data-section-key]')) {
            heading = item;
        } else if (item.matches('a[href]')) {
            entries.push({ tile: item, heading: heading });
        }
    });

    const normalize = value => String(value || '')
        .toLocaleLowerCase('fa')
        .replace(/[يى]/g, 'ی')
        .replace(/ك/g, 'ک')
        .replace(/[\u064b-\u065f\u0670]/g, '')
        .replace(/[\u200c\u200d\u0640،,؛;:.!?؟]+/g, ' ')
        .trim()
        .split(/\s+/)
        .filter(Boolean);

    const filterTiles = () => {
        const terms = normalize(input.value);
        const visibleByHeading = new Map();
        let visibleCount = 0;

        entries.forEach(entry => {
            const searchText = normalize(entry.tile.textContent + ' ' + entry.tile.getAttribute('href'));
            const matches = !terms.length || terms.every(term => searchText.some(value => value.includes(term)));

            entry.tile.style.display = matches ? '' : 'none';
            entry.tile.draggable = terms.length === 0;
            if (terms.length) entry.tile.setAttribute('aria-grabbed', 'false');
            if (matches) {
                visibleCount++;
                if (entry.heading) visibleByHeading.set(entry.heading, true);
            }
        });

        Array.from(grid.querySelectorAll(':scope > h3[data-section-key]')).forEach(sectionHeading => {
            sectionHeading.style.display = !terms.length || visibleByHeading.has(sectionHeading) ? '' : 'none';
        });
        emptyState.hidden = !terms.length || visibleCount > 0;
    };

    input.addEventListener('input', filterTiles);
    filterTiles();
})();
</script>
<script>
    if ('serviceWorker' in navigator) {
        navigator.serviceWorker.register('<?= BASE_URL ?>/sw.js?v=1.2');
    }
</script>
<script src="../assets/js/date-picker.js?v=1.4" defer></script>
<?php ze_admin_layout_end(); ?>