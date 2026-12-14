<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/ClassSchedule.php';
require_once __DIR__ . '/../includes/cancellations.php';
require_once __DIR__ . '/../includes/exams.php';
require_once __DIR__ . '/../includes/student_avatar.php';
require_once __DIR__ . '/../includes/admin_icons.php';
require_once __DIR__ . '/../includes/educational_features.php';
require_role(['parent']);

$settings = get_settings();
$parentIconConfig = admin_icons_load($pdo);
$parentIconOrder = admin_parent_icon_resolve_order(is_array($parentIconConfig['_parent_order'] ?? null) ? $parentIconConfig['_parent_order'] : []);
while ($parentIconOrder && end($parentIconOrder) === null) {
    array_pop($parentIconOrder);
}
$appName  = $settings['app_name'] ?? 'آموزشگاه زبان';
$appLogo  = $settings['app_logo'] ?? null;
$schoolLogo = !empty($appLogo) && is_file(__DIR__ . '/../' . ltrim($appLogo, '/'))
    ? '../' . ltrim($appLogo, '/')
    : BASE_URL . '/assets/images/icon-192.png';
$user     = current_user();
$sharedGuestMode = is_shared_student_user();
$showLockedNotice = false;
if ($sharedGuestMode) {
    $showLockedNotice = !empty($_SESSION['shared_student_locked_notice']);
    unset($_SESSION['shared_student_locked_notice']);
}

// =====================================================================
// اطلاعیه‌ی قانون پرداخت شهریه — فقط ۵ بار اول «ورود» ولی نمایش داده شود
// =====================================================================
// شمارنده روی ردیف خودِ کاربر (users.tuition_notice_shown_count) نگه
// داشته می‌شود تا مستقل از مرورگر/دستگاه باشد. نمایش پیام فقط یک‌بار در
// هر «نشستِ ورود» اتفاق می‌افتد (نه در هر رفرش/بارگذاری داشبورد در همان
// نشست) — با کمک پرچم سشن tuition_notice_shown_this_session. تا وقتی
// این پرچم ست است، پیام دوباره نمایش داده نمی‌شود، حتی اگر رفرش شود؛
// با خروج و ورود دوباره (logout_user سشن را کامل پاک می‌کند)، پرچم از
// بین می‌رود و اگر شمارنده هنوز به ۵ نرسیده باشد، پیام دوباره (یک‌بار)
// نمایش داده می‌شود.
$showTuitionNotice = false;
if (!$sharedGuestMode && empty($_SESSION['tuition_notice_shown_this_session'])) {
    $stmt = $pdo->prepare("SELECT tuition_notice_shown_count FROM users WHERE id = ?");
    $stmt->execute([$user['id']]);
    $tuitionNoticeCount = (int)($stmt->fetchColumn() ?: 0);
    if ($tuitionNoticeCount < 5) {
        $showTuitionNotice = true;
        $_SESSION['tuition_notice_shown_this_session'] = true;
        $stmt = $pdo->prepare("UPDATE users SET tuition_notice_shown_count = tuition_notice_shown_count + 1 WHERE id = ?");
        $stmt->execute([$user['id']]);
    }
}

// فرزندان این ولی
if ($sharedGuestMode) {
    $children = [['id' => 0, 'full_name' => 'دانش‌آموز مهمان', 'avatar' => null]];
} else {
    $stmt = $pdo->prepare("
        SELECT s.* FROM student_parent sp JOIN students s ON s.id = sp.student_id
        WHERE sp.parent_user_id = ? AND s.is_active = 1 ORDER BY s.full_name
    ");
    $stmt->execute([$user['id']]);
    $children = $stmt->fetchAll();
}

if (!$children) {
    // هیچ فرزندی متصل نیست
    $selectedChild = null;
} else {
    $selectedChildId = (int)($_GET['child_id'] ?? $children[0]['id']);
    $selectedChild = null;
    foreach ($children as $c) {
        if ($c['id'] == $selectedChildId) { $selectedChild = $c; break; }
    }
    if (!$selectedChild) { $selectedChild = $children[0]; }
}
$virtualClassUnlocked = !$sharedGuestMode && $selectedChild
    ? virtual_class_user_has_unlocked($pdo, 'parent', (int)$user['id'], (int)$selectedChild['id'])
    : false;

$avatarFlash = $_SESSION['student_avatar_flash'] ?? '';
unset($_SESSION['student_avatar_flash']);
$avatarFlashIsError = $avatarFlash !== '' && strpos($avatarFlash, 'موفقیت') === false;
if (empty($_SESSION['student_avatar_csrf'])) {
    $_SESSION['student_avatar_csrf'] = bin2hex(random_bytes(32));
}

ob_start(static function (string $html) use ($parentIconConfig): string {
    return admin_parent_icons_filter($html, $parentIconConfig);
});

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'upload_student_avatar') {
    $targetStudentId = (int)($_POST['student_id'] ?? 0);
    try {
        if ($sharedGuestMode || !$selectedChild || $targetStudentId < 1 || $targetStudentId !== (int)$selectedChild['id']) {
            throw new RuntimeException('دسترسی به این دانش‌آموز مجاز نیست.');
        }
        if (!hash_equals($_SESSION['student_avatar_csrf'], (string)($_POST['csrf_token'] ?? ''))) {
            throw new RuntimeException('درخواست معتبر نیست؛ صفحه را تازه‌سازی و دوباره تلاش کنید.');
        }

        $stmt = $pdo->prepare("
            SELECT s.avatar
            FROM student_parent sp
            JOIN students s ON s.id = sp.student_id
            WHERE sp.parent_user_id = ? AND sp.student_id = ? AND s.is_active = 1
            LIMIT 1
        ");
        $stmt->execute([$user['id'], $targetStudentId]);
        $avatarRow = $stmt->fetch();
        if (!$avatarRow) {
            throw new RuntimeException('دانش‌آموز انتخاب‌شده به این حساب اولیا متصل نیست.');
        }

        $avatarUploadDir = __DIR__ . '/../assets/avatars/students/';
        $avatarFile = $_FILES['student_avatar_camera'] ?? [];
        if (($avatarFile['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            $avatarFile = $_FILES['student_avatar'] ?? [];
        }
        $newAvatar = store_student_avatar_upload($avatarFile, $avatarUploadDir);
        try {
            $pdo->prepare("UPDATE students SET avatar=? WHERE id=?")
                ->execute([$newAvatar, $targetStudentId]);
        } catch (Throwable $e) {
            if (is_file($avatarUploadDir . $newAvatar)) {
                unlink($avatarUploadDir . $newAvatar);
            }
            throw $e;
        }

        if (!empty($avatarRow['avatar']) && is_file($avatarUploadDir . $avatarRow['avatar'])) {
            unlink($avatarUploadDir . $avatarRow['avatar']);
        }
        $_SESSION['student_avatar_flash'] = 'عکس دانش‌آموز با موفقیت به‌روزرسانی شد.';
        header('Location: dashboard.php?child_id=' . $targetStudentId);
        exit;
    } catch (RuntimeException $e) {
        $avatarFlash = $e->getMessage();
    }
}

$classInfo = null; $attendancePercent = null; $sessionCount = 0; $avgScore = null;

if ($selectedChild) {
    $stmt = $pdo->prepare("
        SELECT c.*, u.full_name AS teacher_name, bk.title AS book_title
        FROM class_students cs
        JOIN classes c ON c.id = cs.class_id
        LEFT JOIN teachers t ON t.id = c.teacher_id
        LEFT JOIN users u ON u.id = t.user_id
        LEFT JOIN books bk ON bk.id = c.book_id
        WHERE cs.student_id = ? AND cs.is_active = 1
        LIMIT 1
    ");
    $stmt->execute([$selectedChild['id']]);
    $classInfo = $stmt->fetch();

    // برنامه‌ی هفتگی کلاس فرزند (ثابت یا چرخشی صبح/بعدازظهر)
    $classScheduleRows = [];
    if ($classInfo) {
        $classScheduleRows = ClassSchedule::loadDaysMap($pdo, [(int)$classInfo['id']])[(int)$classInfo['id']] ?? [];
    }

    // آمار «حضور» و «جلسات» فقط برای جلساتِ کتابِ فعلیِ کلاس محاسبه می‌شود:
    // اگر مدیر کتاب کلاس را عوض کند، این آمار از تاریخ تغییر کتاب دوباره
    // از صفر شمارش می‌شود (چون هر جلسه در لحظه‌ی ساخت، book_id فعلی کلاس
    // را می‌گیرد و book_assigned_at دقیقاً همان تاریخ تغییر کتاب است).
    $counts = ['present'=>0,'absent'=>0,'excused'=>0,'late'=>0];
    if ($classInfo && $classInfo['book_id']) {
        $stmt = $pdo->prepare("
            SELECT a.status, COUNT(*) c
            FROM attendance a
            JOIN class_sessions cs ON cs.id = a.session_id
            WHERE a.student_id = ?
              AND cs.book_id = ?
              AND (? IS NULL OR cs.session_date >= DATE(?))
            GROUP BY a.status
        ");
        $stmt->execute([$selectedChild['id'], $classInfo['book_id'], $classInfo['book_assigned_at'], $classInfo['book_assigned_at']]);
        foreach ($stmt->fetchAll() as $row) { $counts[$row['status']] = (int)$row['c']; }
    }
    $sessionCount = array_sum($counts);
    $attendancePercent = $sessionCount > 0 ? round(($counts['present'] / $sessionCount) * 100) : null;

    // میانگین نمرات هم به همین شکل: فقط نمرات ثبت‌شده برای کتاب فعلی کلاس
    $avgScore = null;
    if ($classInfo && $classInfo['book_id']) {
        $stmt = $pdo->prepare("SELECT AVG(total_score) a FROM term_scores WHERE student_id=? AND book_id=? AND total_score IS NOT NULL");
        $stmt->execute([$selectedChild['id'], $classInfo['book_id']]);
        $avgRow = $stmt->fetch();
        $avgScore = $avgRow['a'] !== null ? round((float)$avgRow['a'], 1) : null;
    }

    // پیام‌های خوانده‌نشده — بر اساس message_reads مخصوص همین والد
    // (ستون is_read روی خود پیام اینجا بی‌ربط است چون آن برای پیام‌های
    // خطاب به معلم/مدیر استفاده می‌شود، نه پیام‌هایی که والد دریافت می‌کند)
    $stmt = $pdo->prepare("
        SELECT COUNT(*) c FROM messages m
        LEFT JOIN message_reads mr ON mr.message_id = m.id AND mr.parent_user_id = ?
        WHERE m.recipient_role = 'parent'
        AND (m.student_id = ? OR m.class_id = (SELECT class_id FROM class_students WHERE student_id=? AND is_active=1 LIMIT 1))
        AND mr.read_at IS NULL
    ");
    $stmt->execute([$user['id'], $selectedChild['id'], $selectedChild['id']]);
    $unreadMessages = (int)$stmt->fetchColumn();
}
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" class="<?= html_theme_class() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>پنل اولیا | <?= e($appName) ?></title>
    <link rel="manifest" href="<?= BASE_URL ?>/manifest.php">
    <meta name="theme-color" content="#18181b">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <link rel="apple-touch-icon" href="<?= BASE_URL ?>/assets/images/icon-192.png">
    <link href="../assets/css/style.css" rel="stylesheet">
    <script src="../assets/js/tailwind.js"></script>
    <script>tailwind.config = { darkMode: 'class' };</script>
    <style>
        #studentAvatarModal .student-avatar-modal-card {
            animation: student-avatar-pop .24s cubic-bezier(.2, .8, .2, 1) both;
            max-height: calc(100vh - 2.5rem);
            max-height: calc(100dvh - 2.5rem);
        }

        @media (max-height: 360px) {
            #studentAvatarModal .student-avatar-modal-card {
                overflow-y: auto;
                overscroll-behavior: contain;
            }
        }

        @keyframes student-avatar-pop {
            from { opacity: 0; transform: translateY(12px) scale(.96); }
            to { opacity: 1; transform: translateY(0) scale(1); }
        }

        body {
            background: #f3f5fb;
            background-image: radial-gradient(ellipse at 90% 0, rgba(99, 102, 241, .09), transparent 34rem);
        }

        html.dark body {
            background: #09090b;
            background-image: radial-gradient(ellipse at 90% 0, rgba(79, 70, 229, .12), transparent 34rem);
        }

        #parentDashboard {
            position: relative;
            width: min(100%, 560px);
            min-height: 100vh;
            min-height: 100dvh;
            padding-bottom: calc(6rem + env(safe-area-inset-bottom));
            box-shadow: 0 16px 70px rgba(24, 24, 27, .08);
        }

        #parentDashboard .parent-hero {
            position: relative;
            isolation: isolate;
            padding-top: calc(1.5rem + env(safe-area-inset-top));
            overflow: hidden;
            background:
                radial-gradient(ellipse at 8% 10%, rgba(45, 212, 191, .24), transparent 42%),
                radial-gradient(ellipse at 95% 0, rgba(129, 140, 248, .35), transparent 44%),
                linear-gradient(145deg, #111827 0%, #172554 54%, #312e81 100%);
            background-size: 140% 140%;
            animation: parent-gradient-shift 14s ease-in-out infinite alternate;
        }

        #parentDashboard .parent-hero::before {
            content: "";
            position: absolute;
            z-index: -1;
            top: -5rem;
            right: -2rem;
            width: 14rem;
            height: 14rem;
            border-radius: 50%;
            background: rgba(34, 211, 238, .2);
            filter: blur(48px);
            animation: parent-glow-drift 9s ease-in-out infinite alternate;
            pointer-events: none;
        }

        #parentDashboard .parent-hero::after {
            content: "";
            position: absolute;
            z-index: -1;
            width: 15rem;
            height: 15rem;
            left: -7rem;
            bottom: -9rem;
            border: 1px solid rgba(255, 255, 255, .1);
            border-radius: 50%;
            box-shadow: 0 0 0 2rem rgba(255, 255, 255, .025), 0 0 0 4rem rgba(255, 255, 255, .02);
            animation: parent-orbit 30s linear infinite;
            pointer-events: none;
        }

        #parentDashboard .parent-header-bar {
            position: relative;
            z-index: 1;
            margin-bottom: 1.5rem;
        }

        #parentDashboard .parent-avatar {
            position: relative;
            isolation: isolate;
            box-shadow: 0 0 0 4px rgba(255, 255, 255, .12), 0 8px 20px rgba(0, 0, 0, .22);
            animation: parent-avatar-pop .75s cubic-bezier(.2, .8, .2, 1) both;
        }

        #parentDashboard .parent-greeting {
            margin-top: .2rem;
            color: rgba(224, 231, 255, .7);
            font-size: .72rem;
            animation: parent-fade-up .65s .1s both;
        }

        #parentDashboard .parent-theme-button {
            width: 2.6rem;
            height: 2.6rem;
            border: 1px solid rgba(255, 255, 255, .14);
            background: rgba(255, 255, 255, .1);
            color: white;
            backdrop-filter: blur(12px);
            transition: transform .3s ease, background .3s ease, box-shadow .3s ease;
        }

        #parentDashboard .parent-theme-button:active {
            transform: scale(.92);
        }

        #parentDashboard .parent-child-card {
            position: relative;
            z-index: 1;
            border-color: rgba(255, 255, 255, .16);
            background: rgba(255, 255, 255, .09);
            box-shadow: inset 0 1px 0 rgba(255, 255, 255, .08);
            backdrop-filter: blur(16px);
            animation: parent-fade-up .7s .12s both;
        }

        #parentDashboard .parent-student-avatar {
            box-shadow: 0 0 0 3px rgba(45, 212, 191, .25), 0 5px 16px rgba(0, 0, 0, .2);
            animation: parent-avatar-pop .8s .18s both;
        }

        #parentDashboard .parent-child-card select {
            max-width: 9.5rem;
            min-height: 2.25rem;
            border: 1px solid rgba(255, 255, 255, .12);
            background-color: rgba(15, 23, 42, .55);
        }

        #parentDashboard .parent-stats-wrap {
            position: relative;
            z-index: 2;
            margin-top: -1.25rem;
        }

        #parentDashboard .parent-stats {
            gap: 0;
            padding: 1.1rem .5rem 1rem;
            overflow: hidden;
            background: linear-gradient(125deg, #ffffff 0%, #f0f9ff 48%, #f5f3ff 100%);
            border-color: rgba(226, 232, 240, .8);
            box-shadow: 0 16px 34px rgba(59, 130, 246, .11), 0 4px 12px rgba(15, 23, 42, .04);
            animation: parent-fade-up .65s .08s both;
        }

        #parentDashboard .parent-stat {
            position: relative;
            padding: .2rem .25rem;
        }

        #parentDashboard .parent-stat:nth-child(1) .parent-stat-value {
            color: #2563eb;
        }

        #parentDashboard .parent-stat:nth-child(2) .parent-stat-value {
            color: #0f9f8f;
        }

        #parentDashboard .parent-stat:nth-child(3) .parent-stat-value {
            color: #7c3aed;
        }

        #parentDashboard .parent-stat-value {
            font-size: clamp(1.35rem, 6vw, 1.8rem);
            line-height: 1.2;
            letter-spacing: -.04em;
            animation: parent-stat-pop .7s cubic-bezier(.2, 1.5, .4, 1) both;
        }

        #parentDashboard .parent-stat:nth-child(2) .parent-stat-value {
            animation-delay: .08s;
        }

        #parentDashboard .parent-stat:nth-child(3) .parent-stat-value {
            animation-delay: .16s;
        }

        #parentDashboard .parent-stat-progress {
            height: .3rem;
            margin: .55rem .3rem 0;
            overflow: hidden;
            border-radius: 999px;
            background: #dbeafe;
        }

        #parentDashboard .parent-stat-progress span {
            display: block;
            width: 0;
            height: 100%;
            border-radius: inherit;
            background: linear-gradient(90deg, #38bdf8, #6366f1);
            box-shadow: 0 0 12px rgba(99, 102, 241, .35);
            animation: parent-progress-fill 1.2s .3s ease-out forwards;
        }

        #parentDashboard .parent-section-heading {
            display: flex;
            align-items: end;
            justify-content: space-between;
            gap: .75rem;
            margin-bottom: .85rem;
        }

        #parentDashboard .parent-schedule-card {
            border-radius: 1.25rem;
            border-color: #dbeafe;
            box-shadow: 0 8px 24px rgba(14, 165, 233, .08);
            animation: parent-fade-up .65s .15s both;
        }

        #parentDashboard .parent-quick-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: .75rem;
        }

        #parentDashboard .parent-quick-grid > a {
            position: relative;
            min-height: 7rem;
            padding: 1rem .65rem;
            gap: .7rem;
            overflow: hidden;
            border-radius: 1.25rem;
            border-color: color-mix(in srgb, var(--tile-accent, #94a3b8) 22%, white);
            background: linear-gradient(145deg, var(--tile-tint, #fff), #fff 78%);
            box-shadow: 0 7px 18px color-mix(in srgb, var(--tile-accent, #94a3b8) 10%, transparent);
            -webkit-tap-highlight-color: transparent;
            transition: transform .28s cubic-bezier(.2, .8, .2, 1), box-shadow .28s ease, border-color .28s ease;
            animation: parent-card-enter .62s cubic-bezier(.2, .8, .2, 1) both;
        }

        #parentDashboard .parent-quick-empty-slot {
            min-height: 7rem;
            border: 1px dashed rgba(148, 163, 184, .38);
            border-radius: 1.25rem;
            background: rgba(148, 163, 184, .035);
        }

        #parentDashboard .parent-quick-grid > a::before {
            content: "";
            position: absolute;
            z-index: 0;
            top: -1.7rem;
            right: -1.7rem;
            width: 5.2rem;
            height: 5.2rem;
            border-radius: 50%;
            background: var(--tile-accent, #94a3b8);
            opacity: .13;
            transition: transform .45s ease, opacity .3s ease;
            pointer-events: none;
        }

        #parentDashboard .parent-quick-grid > a > div:not(.absolute),
        #parentDashboard .parent-quick-grid > a > span:not(.absolute) {
            position: relative;
            z-index: 1;
        }

        #parentDashboard .parent-quick-grid > a:nth-child(1) { --tile-accent: #3b82f6; --tile-tint: #eff6ff; }
        #parentDashboard .parent-quick-grid > a:nth-child(2) { --tile-accent: #14b8a6; --tile-tint: #f0fdfa; }
        #parentDashboard .parent-quick-grid > a:nth-child(3) { --tile-accent: #22c55e; --tile-tint: #f0fdf4; }
        #parentDashboard .parent-quick-grid > a:nth-child(4) { --tile-accent: #a855f7; --tile-tint: #faf5ff; }
        #parentDashboard .parent-quick-grid > a:nth-child(5) { --tile-accent: #f59e0b; --tile-tint: #fffbeb; }
        #parentDashboard .parent-quick-grid > a:nth-child(6) { --tile-accent: #84cc16; --tile-tint: #f7fee7; }
        #parentDashboard .parent-quick-grid > a:nth-child(7) { --tile-accent: #06b6d4; --tile-tint: #ecfeff; }
        #parentDashboard .parent-quick-grid > a:nth-child(8) { --tile-accent: #d946ef; --tile-tint: #fdf4ff; }
        #parentDashboard .parent-quick-grid > a:nth-child(9) { --tile-accent: #ec4899; --tile-tint: #fdf2f8; }
        #parentDashboard .parent-quick-grid > a:nth-child(10) { --tile-accent: #6366f1; --tile-tint: #eef2ff; }
        #parentDashboard .parent-quick-grid > a:nth-child(11) { --tile-accent: #f97316; --tile-tint: #fff7ed; }
        #parentDashboard .parent-quick-grid > a:nth-child(12) { --tile-accent: #8b5cf6; --tile-tint: #f5f3ff; }
        #parentDashboard .parent-quick-grid > a:nth-child(13) { --tile-accent: #0ea5e9; --tile-tint: #f0f9ff; }
        #parentDashboard .parent-quick-grid > a:nth-child(14) { --tile-accent: #fb923c; --tile-tint: #fff7ed; }
        #parentDashboard .parent-quick-grid > a[data-parent-tile="virtual_class.php"] {
            --tile-accent: #059669;
            --tile-tint: #d1fae5;
            border-color: #a7f3d0;
            background: linear-gradient(135deg, #d1fae5, #ecfdf5 58%, #ccfbf1);
        }
        #parentDashboard .parent-quick-grid > a[data-parent-tile="educational_videos.php"] {
            --tile-accent: #c026d3;
            --tile-tint: #fae8ff;
            border-color: #f0abfc;
            background: linear-gradient(135deg, #fae8ff, #fdf2f8 58%, #ede9fe);
        }

        #parentDashboard .parent-quick-grid > a:nth-child(1) { animation-delay: 0s; }
        #parentDashboard .parent-quick-grid > a:nth-child(2) { animation-delay: .035s; }
        #parentDashboard .parent-quick-grid > a:nth-child(3) { animation-delay: .07s; }
        #parentDashboard .parent-quick-grid > a:nth-child(4) { animation-delay: .105s; }
        #parentDashboard .parent-quick-grid > a:nth-child(5) { animation-delay: .14s; }
        #parentDashboard .parent-quick-grid > a:nth-child(6) { animation-delay: .175s; }
        #parentDashboard .parent-quick-grid > a:nth-child(7) { animation-delay: .21s; }
        #parentDashboard .parent-quick-grid > a:nth-child(8) { animation-delay: .245s; }
        #parentDashboard .parent-quick-grid > a:nth-child(9) { animation-delay: .28s; }
        #parentDashboard .parent-quick-grid > a:nth-child(10) { animation-delay: .315s; }
        #parentDashboard .parent-quick-grid > a:nth-child(11) { animation-delay: .35s; }
        #parentDashboard .parent-quick-grid > a:nth-child(12) { animation-delay: .385s; }
        #parentDashboard .parent-quick-grid > a:nth-child(13) { animation-delay: .42s; }
        #parentDashboard .parent-quick-grid > a:nth-child(14) { animation-delay: .455s; }

        #parentDashboard .parent-quick-grid > a > div:not(.absolute) {
            background-image: linear-gradient(145deg, rgba(255, 255, 255, .28), rgba(15, 23, 42, .16));
        }

        #parentDashboard .parent-quick-grid > a:active {
            transform: scale(.95);
            box-shadow: 0 3px 10px color-mix(in srgb, var(--tile-accent) 18%, transparent);
        }

        #parentDashboard .parent-quick-grid > a > div:not(.absolute) {
            width: 3rem;
            height: 3rem;
            border-radius: 1rem;
            background-color: var(--tile-accent);
            box-shadow: 0 8px 17px color-mix(in srgb, var(--tile-accent) 36%, transparent);
            transition: transform .3s cubic-bezier(.2, .8, .2, 1), box-shadow .3s ease;
        }

        #parentDashboard .parent-quick-grid > a:active > div:not(.absolute) {
            transform: rotate(-5deg) scale(.96);
        }

        #parentDashboard .parent-quick-grid > a > span:last-child {
            color: color-mix(in srgb, var(--tile-accent) 60%, #1e293b);
            font-size: .78rem;
            line-height: 1.5;
            text-align: center;
        }

        @media (hover: hover) {
            #parentDashboard .parent-theme-button:hover {
                transform: rotate(18deg) scale(1.08);
                background: rgba(255, 255, 255, .2);
                box-shadow: 0 0 22px rgba(129, 140, 248, .35);
            }

            #parentDashboard .parent-quick-grid > a:hover {
                transform: translateY(-5px) scale(1.025);
                border-color: color-mix(in srgb, var(--tile-accent) 48%, white);
                box-shadow: 0 14px 26px color-mix(in srgb, var(--tile-accent) 19%, transparent);
            }

            #parentDashboard .parent-quick-grid > a:hover::before {
                transform: scale(1.6);
                opacity: .2;
            }

            #parentDashboard .parent-quick-grid > a:hover > div:not(.absolute) {
                transform: translateY(-2px) rotate(-6deg) scale(1.08);
                box-shadow: 0 12px 22px color-mix(in srgb, var(--tile-accent) 43%, transparent);
            }
        }

        #parentDashboard .parent-quick-grid > a > .absolute {
            z-index: 2;
            animation: parent-notice-pulse 2.2s ease-in-out infinite;
        }

        #parentDashboard .shared-student-lock-anchor,
        #parentDashboard .shared-student-nav-lock-anchor {
            position: relative;
        }

        #parentDashboard .shared-student-lock {
            position: absolute;
            z-index: 4;
            top: -5px;
            left: -5px;
            width: 18px;
            height: 18px;
            display: flex;
            align-items: center;
            justify-content: center;
            border: 2px solid #fff;
            border-radius: 9999px;
            background: #18181b;
            color: #fff;
            pointer-events: none;
        }

        #parentDashboard .shared-student-lock svg {
            width: 9px;
            height: 9px;
        }

        #parentDashboard .shared-student-nav-lock {
            top: 0;
            left: 0;
            width: 16px;
            height: 16px;
        }

        .shared-student-notice {
            position: fixed;
            inset: 0;
            z-index: 100;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 1.25rem;
            visibility: hidden;
            opacity: 0;
            pointer-events: none;
            transition: opacity .25s ease, visibility .25s ease;
        }

        .shared-student-notice.is-visible {
            visibility: visible;
            opacity: 1;
            pointer-events: auto;
        }

        .shared-student-notice-backdrop {
            position: absolute;
            inset: 0;
            padding: 0;
            border: 0;
            background: rgba(9, 9, 11, .58);
            backdrop-filter: blur(5px);
            cursor: pointer;
        }

        .shared-student-notice-card {
            position: relative;
            width: min(100%, 22rem);
            padding: 2rem 1.5rem 1.35rem;
            overflow: hidden;
            border: 1px solid rgba(255, 255, 255, .8);
            border-radius: 1.75rem;
            background: #fff;
            color: #18181b;
            text-align: center;
            box-shadow: 0 24px 80px rgba(0, 0, 0, .28);
            transform: translateY(22px) scale(.94);
            transition: transform .38s cubic-bezier(.2, .8, .2, 1);
        }

        .shared-student-notice.is-visible .shared-student-notice-card {
            transform: translateY(0) scale(1);
        }

        .shared-student-notice-card::before {
            position: absolute;
            top: -5rem;
            left: -3rem;
            width: 12rem;
            height: 12rem;
            border-radius: 50%;
            background: radial-gradient(circle, rgba(129, 140, 248, .2), transparent 70%);
            content: "";
            pointer-events: none;
        }

        .shared-student-notice-close {
            position: absolute;
            top: .8rem;
            left: .8rem;
            display: flex;
            width: 2rem;
            height: 2rem;
            align-items: center;
            justify-content: center;
            border: 0;
            border-radius: 50%;
            background: #f4f4f5;
            color: #71717a;
            cursor: pointer;
        }

        .shared-student-notice-icon {
            position: relative;
            display: flex;
            width: 4.5rem;
            height: 4.5rem;
            align-items: center;
            justify-content: center;
            margin: 0 auto 1rem;
            border-radius: 1.5rem;
            background: linear-gradient(145deg, #6366f1, #8b5cf6);
            color: #fff;
            box-shadow: 0 12px 26px rgba(99, 102, 241, .32);
        }

        .shared-student-notice-icon::before,
        .shared-student-notice-icon::after {
            position: absolute;
            inset: -7px;
            border: 1px solid rgba(99, 102, 241, .25);
            border-radius: 1.8rem;
            content: "";
        }

        .shared-student-notice.is-visible .shared-student-notice-icon {
            animation: shared-lock-icon-pop .55s cubic-bezier(.2, .8, .2, 1) both;
        }

        .shared-student-notice.is-visible .shared-student-notice-icon::before,
        .shared-student-notice.is-visible .shared-student-notice-icon::after {
            animation: shared-lock-ring 1.8s ease-out infinite;
        }

        .shared-student-notice-icon::after {
            animation-delay: 0s;
        }

        .shared-student-notice.is-visible .shared-student-notice-icon::after {
            animation-delay: .6s;
        }

        .shared-student-notice-icon svg {
            width: 2rem;
            height: 2rem;
        }

        .shared-student-notice-button {
            width: 100%;
            margin-top: 1.35rem;
            padding: .8rem 1rem;
            border: 0;
            border-radius: .9rem;
            background: linear-gradient(100deg, #4f46e5, #7c3aed);
            color: #fff;
            font: inherit;
            font-size: .85rem;
            font-weight: 700;
            cursor: pointer;
            box-shadow: 0 8px 18px rgba(79, 70, 229, .2);
            transition: transform .2s ease, box-shadow .2s ease;
        }

        .shared-student-notice-button:active {
            transform: scale(.98);
        }

        html.dark .shared-student-notice-card {
            border-color: #3f3f46;
            background: #18181b;
            color: #fafafa;
        }

        html.dark .shared-student-notice-close {
            background: #27272a;
            color: #a1a1aa;
        }

        @keyframes shared-lock-icon-pop {
            0% { opacity: 0; transform: scale(.55) rotate(-12deg); }
            75% { opacity: 1; transform: scale(1.08) rotate(3deg); }
            100% { transform: scale(1) rotate(0); }
        }

        @keyframes shared-lock-ring {
            0% { opacity: .7; transform: scale(.86); }
            100% { opacity: 0; transform: scale(1.28); }
        }

        @media (prefers-reduced-motion: reduce) {
            .shared-student-notice,
            .shared-student-notice-card,
            .shared-student-notice-icon,
            .shared-student-notice-icon::before,
            .shared-student-notice-icon::after {
                animation-duration: .01ms !important;
                animation-iteration-count: 1 !important;
                transition-duration: .01ms !important;
            }
        }

        nav.parent-bottom-nav {
            z-index: 50;
            width: min(100%, 560px);
            gap: .35rem;
            padding: .65rem .6rem calc(.65rem + env(safe-area-inset-bottom));
            border: 1px solid #dfe4f0;
            border-bottom: 0;
            border-radius: 1.25rem 1.25rem 0 0;
            background: #fff;
            box-shadow: 0 -12px 32px rgba(30, 41, 59, .14);
            backdrop-filter: blur(18px);
            animation: parent-nav-rise .5s .12s both;
        }

        nav.parent-bottom-nav a {
            flex: 1 1 0;
            min-width: 0;
            min-height: 3.35rem;
            padding: .4rem .15rem;
            gap: .3rem;
            border: 1px solid transparent;
            border-radius: .95rem;
            color: #64748b;
            transition: color .2s ease, background .2s ease, transform .2s ease, box-shadow .2s ease;
        }

        nav.parent-bottom-nav a svg {
            width: 1.3rem;
            height: 1.3rem;
            flex: 0 0 auto;
        }

        nav.parent-bottom-nav a span {
            font-size: .68rem;
            line-height: 1.2;
            white-space: nowrap;
        }

        nav.parent-bottom-nav a[aria-current="page"] {
            position: relative;
            border-color: #dbeafe;
            background: linear-gradient(145deg, #eef2ff, #f0f9ff);
            color: #4338ca;
            box-shadow: 0 4px 12px rgba(79, 70, 229, .12);
        }

        nav.parent-bottom-nav a[aria-current="page"]::after {
            content: "";
            position: absolute;
            bottom: .1rem;
            width: 1.15rem;
            height: .2rem;
            border-radius: 999px;
            background: linear-gradient(90deg, #06b6d4, #6366f1);
            animation: parent-nav-indicator .45s ease-out both;
        }

        nav.parent-bottom-nav a:active {
            transform: scale(.95);
            background: #eef2ff;
        }

        html.dark #parentDashboard .parent-stats,
        html.dark #parentDashboard .parent-quick-grid > a {
            border-color: rgba(63, 63, 70, .8);
            box-shadow: 0 8px 22px rgba(0, 0, 0, .18);
        }

        html.dark #parentDashboard .parent-stats {
            background: linear-gradient(125deg, #27272a 0%, #1e293b 52%, #27203a 100%);
        }

        html.dark #parentDashboard .parent-stat:nth-child(1) .parent-stat-value { color: #93c5fd; }
        html.dark #parentDashboard .parent-stat:nth-child(2) .parent-stat-value { color: #5eead4; }
        html.dark #parentDashboard .parent-stat:nth-child(3) .parent-stat-value { color: #c4b5fd; }

        html.dark #parentDashboard .parent-stat-progress {
            background: rgba(99, 102, 241, .2);
        }

        html.dark #parentDashboard .parent-schedule-card {
            border-color: rgba(56, 189, 248, .22);
        }

        html.dark #parentDashboard .parent-quick-grid > a {
            background: linear-gradient(145deg, #27272a, #18181b 82%);
        }
        html.dark #parentDashboard .parent-quick-grid > a[data-parent-tile="virtual_class.php"] {
            border-color: #047857;
            background: linear-gradient(135deg, #064e3b, #12312e 58%, #134e4a);
        }
        html.dark #parentDashboard .parent-quick-grid > a[data-parent-tile="educational_videos.php"] {
            border-color: #a21caf;
            background: linear-gradient(135deg, #581c87, #3b2344 58%, #701a75);
        }

        html.dark #parentDashboard .parent-quick-empty-slot {
            border-color: rgba(148, 163, 184, .2);
            background: rgba(148, 163, 184, .025);
        }

        html.dark #parentDashboard .parent-quick-grid > a > span:last-child {
            color: color-mix(in srgb, var(--tile-accent) 52%, #f4f4f5);
        }

        html.dark #parentDashboard .parent-quick-grid > a::before {
            opacity: .2;
        }

        html.dark nav.parent-bottom-nav {
            border-color: #3f3f46;
            background: #18181b;
            box-shadow: 0 -12px 32px rgba(0, 0, 0, .38);
        }

        html.dark nav.parent-bottom-nav a {
            color: #a1a1aa;
        }

        html.dark nav.parent-bottom-nav a[aria-current="page"] {
            border-color: rgba(129, 140, 248, .35);
            background: linear-gradient(145deg, rgba(79, 70, 229, .24), rgba(8, 145, 178, .14));
            color: #c4b5fd;
            box-shadow: 0 4px 14px rgba(79, 70, 229, .22);
        }

        html.dark nav.parent-bottom-nav a:active {
            background: rgba(99, 102, 241, .2);
        }

        @keyframes parent-card-enter {
            0% { opacity: 0; transform: translateY(18px) scale(.96); }
            72% { opacity: 1; transform: translateY(-2px) scale(1.01); }
            100% { opacity: 1; transform: translateY(0) scale(1); }
        }

        @keyframes parent-gradient-shift {
            from { background-position: 0% 50%; }
            to { background-position: 100% 50%; }
        }

        @keyframes parent-glow-drift {
            from { transform: translate3d(0, 0, 0) scale(.88); opacity: .65; }
            to { transform: translate3d(-2rem, 1rem, 0) scale(1.2); opacity: 1; }
        }

        @keyframes parent-orbit {
            to { transform: rotate(360deg); }
        }

        @keyframes parent-avatar-pop {
            0% { opacity: 0; transform: scale(.72); }
            75% { opacity: 1; transform: scale(1.08); }
            100% { opacity: 1; transform: scale(1); }
        }

        @keyframes parent-fade-up {
            from { opacity: 0; transform: translateY(12px); }
            to { opacity: 1; transform: translateY(0); }
        }

        @keyframes parent-stat-pop {
            from { opacity: 0; transform: translateY(7px) scale(.8); }
            to { opacity: 1; transform: translateY(0) scale(1); }
        }

        @keyframes parent-progress-fill {
            to { width: var(--attendance-progress, 0%); }
        }

        @keyframes parent-notice-pulse {
            0%, 100% { box-shadow: 0 0 0 0 rgba(239, 68, 68, .25); }
            50% { box-shadow: 0 0 0 6px rgba(239, 68, 68, 0); }
        }

        @keyframes parent-nav-indicator {
            from { opacity: 0; transform: scaleX(.3); }
            to { opacity: 1; transform: scaleX(1); }
        }

        @keyframes parent-nav-rise {
            from { opacity: 0; transform: translateY(100%); }
            to { opacity: 1; transform: translateY(0); }
        }

        @media (min-width: 640px) {
            #parentDashboard .parent-quick-grid {
                grid-template-columns: repeat(3, minmax(0, 1fr));
                gap: .9rem;
            }

            #parentDashboard .parent-quick-grid > a {
                min-height: 8rem;
            }

            #parentDashboard .parent-quick-empty-slot {
                min-height: 8rem;
            }
        }

        @media (prefers-reduced-motion: reduce) {
            #parentDashboard *,
            #parentDashboard *::before,
            #parentDashboard *::after,
            .parent-bottom-nav,
            .parent-bottom-nav * {
                animation-duration: .01ms !important;
                animation-iteration-count: 1 !important;
                scroll-behavior: auto !important;
                transition-duration: .01ms !important;
            }
        }
    </style>
</head>
<body class="bg-zinc-100 dark:bg-zinc-950">
    <div id="parentDashboard" class="mx-auto min-h-screen bg-white dark:bg-zinc-900">

        <!-- Header -->
        <header class="parent-hero px-5 pb-8">
            <div class="parent-header-bar flex items-center justify-between">
                <div class="flex items-center gap-3">
                    <div class="parent-avatar w-11 h-11 rounded-full bg-white flex items-center justify-center overflow-hidden p-1">
                        <img src="<?= e($schoolLogo) ?>" alt="لوگوی آموزشگاه" class="w-full h-full object-contain">
                    </div>
                    <div>
                        <h1 class="text-white text-sm font-medium"><?= e($user['full_name']) ?></h1>
                        <p class="parent-greeting">همراه مسیر یادگیری فرزندتان</p>
                    </div>
                </div>
                <button type="button" aria-label="تغییر پوسته" onclick="toggleTheme()" class="parent-theme-button rounded-full flex items-center justify-center">
                    <svg class="w-4 h-4 hidden dark:block" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 3v1m0 16v1m9-9h-1M4 12H3m15.364 6.364l-.707-.707M6.343 6.343l-.707-.707m12.728 0l-.707.707M6.343 17.657l-.707.707M16 12a4 4 0 11-8 0 4 4 0 018 0z"/></svg>
                    <svg class="w-4 h-4 block dark:hidden" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20.354 15.354A9 9 0 018.646 3.646 9.003 9.003 0 0012 21a9.003 9.003 0 008.354-5.646z"/></svg>
                </button>
            </div>

          <?php if ($selectedChild): ?>
    <div class="parent-child-card rounded-2xl p-4 backdrop-blur-sm border">
        <div class="flex items-center gap-3 mb-3">
            <?php if (!$sharedGuestMode): ?>
    <button type="button" onclick="openStudentAvatarModal()" title="بارگذاری یا ویرایش عکس دانش‌آموز"
                    aria-label="بارگذاری یا ویرایش عکس دانش‌آموز"
            class="parent-student-avatar group relative block w-10 h-10 shrink-0 cursor-pointer overflow-hidden rounded-full border border-zinc-600 bg-zinc-700 p-0">
                    <?php if (!empty($selectedChild['avatar'])): ?>
                    <img src="/assets/avatars/students/<?= e($selectedChild['avatar']) ?>" alt="<?= e($selectedChild['full_name']) ?>" class="w-full h-full object-cover">
                    <?php else: ?>
                    <span class="w-full h-full flex items-center justify-center text-sm font-medium text-white"><?= e(mb_substr($selectedChild['full_name'], 0, 1)) ?></span>
                    <?php endif; ?>
                    <span class="absolute inset-0 flex items-center justify-center bg-black/35 text-white opacity-0 transition-opacity group-hover:opacity-100" aria-hidden="true">
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 7h3l2-3h8l2 3h3v13H3z"/><circle cx="12" cy="13" r="3" stroke-width="2"/></svg>
                    </span>
                    <span class="absolute bottom-0 left-0 rounded-full bg-blue-500 p-0.5 text-white" aria-hidden="true">
                        <svg class="w-3 h-3" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 7h3l2-3h8l2 3h3v13H3z"/><circle cx="12" cy="13" r="3" stroke-width="2"/></svg>
                    </span>
            </button>
            <?php else: ?>
            <div class="parent-student-avatar w-10 h-10 rounded-full overflow-hidden bg-zinc-700 border border-zinc-600 flex-shrink-0">
                <?php if (!empty($selectedChild['avatar'])): ?>
                <img src="/assets/avatars/students/<?= e($selectedChild['avatar']) ?>" alt="<?= e($selectedChild['full_name']) ?>" class="w-full h-full object-cover">
                <?php else: ?>
                <span class="w-full h-full flex items-center justify-center text-sm font-medium text-white"><?= e(mb_substr($selectedChild['full_name'], 0, 1)) ?></span>
                <?php endif; ?>
            </div>
            <?php endif; ?>

            <div class="flex-1 min-w-0">
                <div class="flex items-center justify-between">
                    <h2 class="text-white font-medium min-w-0 flex-1 truncate pl-2"><?= e($selectedChild['full_name']) ?></h2>
                    <?php if (count($children) > 1): ?>
                    <form method="GET">
                        <select name="child_id" onchange="this.form.submit()" class="bg-zinc-700/50 text-white text-xs rounded-full px-3 py-1 outline-none">
                            <?php foreach ($children as $c): ?>
                            <option value="<?= $c['id'] ?>" <?= $c['id']==$selectedChild['id']?'selected':'' ?>><?= e($c['full_name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </form>
                    <?php else: ?>
                    <span class="text-xs text-zinc-400 bg-zinc-700/50 px-2 py-1 rounded-full">دانش‌آموز</span>
                    <?php endif; ?>
                </div>
                <?php if (!$sharedGuestMode): ?>
                <?php if ($avatarFlash !== '' && !$avatarFlashIsError): ?>
                <p class="text-[10px] mt-1 <?= strpos($avatarFlash, 'موفقیت') !== false ? 'text-emerald-300' : 'text-rose-300' ?>"><?= e($avatarFlash) ?></p>
                <?php endif; ?>
                <?php endif; ?>
                <div class="flex flex-wrap items-center gap-x-2 gap-y-1 text-xs text-zinc-400 mt-1">
                    <span class="min-w-0 max-w-full truncate"><?= e($classInfo['name'] ?? 'بدون کلاس') ?></span>
                    <?php if ($classInfo): ?>
                    <span>•</span>
                    <span class="min-w-0 max-w-full truncate">مدرس: <?= e($classInfo['teacher_name'] ?? 'تعیین‌نشده') ?></span>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        <?php if (!$sharedGuestMode): ?>
        <div id="studentAvatarModal" class="<?= $avatarFlashIsError ? '' : 'hidden' ?> fixed inset-0 z-50 flex items-center justify-center p-5"
            role="dialog" aria-modal="true" aria-labelledby="studentAvatarModalTitle" tabindex="-1"
            onclick="if (event.target === this) closeStudentAvatarModal()">
            <div class="absolute inset-0 bg-slate-950/60 backdrop-blur-sm" aria-hidden="true" onclick="closeStudentAvatarModal()"></div>
            <div class="student-avatar-modal-card relative w-full max-w-sm overflow-hidden rounded-3xl border border-white/70 bg-gradient-to-br from-sky-50 via-white to-violet-100 shadow-2xl">
                <div class="absolute -left-10 -top-12 h-36 w-36 rounded-full bg-fuchsia-200/50 blur-2xl" aria-hidden="true"></div>
                <div class="absolute -bottom-12 -right-10 h-36 w-36 rounded-full bg-sky-200/60 blur-2xl" aria-hidden="true"></div>
                <div class="relative flex items-start gap-3 p-5 pb-3">
                    <div class="flex h-11 w-11 shrink-0 items-center justify-center rounded-2xl bg-gradient-to-br from-blue-500 to-violet-600 text-white shadow-lg shadow-blue-500/25">
                        <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 7h3l2-3h8l2 3h3v13H3z"/><circle cx="12" cy="13" r="3" stroke-width="2"/></svg>
                    </div>
                    <div class="min-w-0 flex-1">
                        <h3 id="studentAvatarModalTitle" class="text-sm font-bold text-slate-900">عکس دانش‌آموز</h3>
                        <p class="mt-1 text-xs text-slate-500">عکس را از دستگاه انتخاب کنید یا همان لحظه با دوربین بگیرید.</p>
                    </div>
                    <button type="button" onclick="closeStudentAvatarModal()" aria-label="بستن" class="rounded-full p-2 text-slate-400 transition hover:bg-white/70 hover:text-slate-700">
                        <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
                    </button>
                </div>
                <form method="POST" enctype="multipart/form-data" action="dashboard.php?child_id=<?= (int)$selectedChild['id'] ?>" class="relative space-y-2 px-5 pb-5">
                    <input type="hidden" name="action" value="upload_student_avatar">
                    <input type="hidden" name="student_id" value="<?= (int)$selectedChild['id'] ?>">
                    <input type="hidden" name="csrf_token" value="<?= e($_SESSION['student_avatar_csrf']) ?>">
                    <input type="file" id="student_avatar_upload" name="student_avatar" class="hidden" accept="image/jpeg,image/png,image/webp"
                        onchange="if (this.files.length) this.form.submit()">
                    <input type="file" id="student_avatar_camera" name="student_avatar_camera" class="hidden" accept="image/jpeg,image/png,image/webp" capture="environment"
                        onchange="if (this.files.length) this.form.submit()">
                    <?php if ($avatarFlash !== '' && $avatarFlashIsError): ?>
                    <p class="rounded-xl border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-rose-700"><?= e($avatarFlash) ?></p>
                    <?php endif; ?>
                    <button type="button" onclick="document.getElementById('student_avatar_upload').click()"
                        class="flex w-full items-center gap-3 rounded-2xl border border-blue-100 bg-white/80 p-3 text-right shadow-sm transition hover:-translate-y-0.5 hover:border-blue-300 hover:bg-white hover:shadow-md">
                        <span class="flex h-10 w-10 items-center justify-center rounded-xl bg-blue-100 text-blue-600">
                            <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v2a2 2 0 002 2h12a2 2 0 002-2v-2M7 10l5-5m0 0l5 5m-5-5v12"/></svg>
                        </span>
                        <span>
                            <span class="block text-sm font-semibold text-slate-800">انتخاب عکس از دستگاه</span>
                            <span class="mt-0.5 block text-[10px] text-slate-500">بارگذاری تصویر موجود</span>
                        </span>
                    </button>
                    <button type="button" onclick="document.getElementById('student_avatar_camera').click()"
                        class="flex w-full items-center gap-3 rounded-2xl border border-violet-100 bg-gradient-to-l from-violet-50 to-white/90 p-3 text-right shadow-sm transition hover:-translate-y-0.5 hover:border-violet-300 hover:shadow-md">
                        <span class="flex h-10 w-10 items-center justify-center rounded-xl bg-violet-100 text-violet-600">
                            <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 7h3l2-3h8l2 3h3v13H3z"/><circle cx="12" cy="13" r="3" stroke-width="2"/></svg>
                        </span>
                        <span>
                            <span class="block text-sm font-semibold text-slate-800">گرفتن عکس با دوربین</span>
                            <span class="mt-0.5 block text-[10px] text-slate-500">باز کردن دوربین دستگاه</span>
                        </span>
                    </button>
                    <p class="rounded-xl bg-slate-900/[0.04] px-3 py-2 text-[10px] leading-5 text-slate-600">
                        JPG، PNG یا WebP؛ حداکثر ۵۰۰ کیلوبایت و ابعاد ۱۲۰۰×۱۲۰۰ پیکسل.
                    </p>
                </form>
            </div>
        </div>
        <?php endif; ?>
    </div>
<?php else: ?>
    <div class="bg-zinc-800/50 rounded-2xl p-4 text-center text-zinc-400 text-xs">
        هنوز دانش‌آموزی به حساب شما متصل نشده است.
    </div>
<?php endif; ?>

        </header>

        <?= get_parent_high_debt_banner_html($pdo, $user) ?>

        <?php $cancelBanner = cancel_parent_banner_html($pdo, $children) . exam_parent_banner_html($pdo, $children); if ($cancelBanner): ?>
        <div class="relative z-10 pb-8"><?= $cancelBanner ?></div>
        <?php endif; ?>

        <?php if ($selectedChild): ?>
        <!-- Stats -->
        <div class="parent-stats-wrap px-5">
            <div class="parent-stats bg-white dark:bg-zinc-800 rounded-2xl p-5 grid grid-cols-3 border">
                <div class="parent-stat text-center">
                    <div class="parent-stat-value font-bold text-zinc-900 dark:text-white mb-1"><?= $attendancePercent !== null ? $attendancePercent.'%' : '—' ?></div>
                    <div class="text-xs text-zinc-500 dark:text-zinc-400">حضور</div>
                    <?php if ($attendancePercent !== null): ?>
                    <div class="parent-stat-progress" role="progressbar" aria-label="درصد حضور" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?= (int)$attendancePercent ?>">
                        <span style="--attendance-progress: <?= (int)$attendancePercent ?>%"></span>
                    </div>
                    <?php endif; ?>
                </div>
                <div class="parent-stat text-center border-r border-l border-zinc-200 dark:border-zinc-700">
                    <div class="parent-stat-value font-bold text-zinc-900 dark:text-white mb-1"><?= $sessionCount ?></div>
                    <div class="text-xs text-zinc-500 dark:text-zinc-400">جلسات</div>
                </div>
                <div class="parent-stat text-center">
                    <div class="parent-stat-value font-bold text-zinc-900 dark:text-white mb-1"><?= $avgScore !== null ? $avgScore : '—' ?></div>
                    <div class="text-xs text-zinc-500 dark:text-zinc-400">میانگین</div>
                </div>
            </div>
        </div>

        <!-- برنامه‌ی هفتگی کلاس -->
        <?php if (!empty($classScheduleRows)): ?>
        <?php
        $weekdaysFa = ClassSchedule::WEEKDAYS;
        $isRotP   = ($classInfo['schedule_type'] ?? 'fixed') === 'rotating';
        $curWeekP = $isRotP ? ClassSchedule::currentWeekType($classInfo) : null;
        $sortDays = function (array $rows) {
            $order = array_flip(ClassSchedule::DISPLAY_ORDER);
            usort($rows, fn($a, $b) => ($order[$a['weekday']] ?? 9) <=> ($order[$b['weekday']] ?? 9));
            return $rows;
        };
        ?>
        <div class="px-5 pt-5">
            <div class="parent-schedule-card bg-white dark:bg-zinc-800 rounded-2xl border border-zinc-200 dark:border-zinc-700 p-4">
                <div class="flex items-center justify-between mb-3">
                    <h3 class="text-xs font-medium text-zinc-500 dark:text-zinc-400">برنامه‌ی کلاس</h3>
                    <?php if ($isRotP): ?>
                    <span class="text-[10px] bg-violet-50 dark:bg-violet-900/30 text-violet-600 dark:text-violet-400 px-2 py-0.5 rounded-full">چرخشی</span>
                    <?php endif; ?>
                </div>
                <?php if ($isRotP): ?>
                    <?php if ($curWeekP): ?>
                    <p class="text-[11px] text-zinc-500 dark:text-zinc-400 mb-2">این هفته: <b class="text-zinc-800 dark:text-zinc-200"><?= e(ClassSchedule::WEEK_LABELS[$curWeekP]) ?></b> — هفته‌ها یک‌درمیان جابه‌جا می‌شوند.</p>
                    <?php endif; ?>
                    <div class="space-y-2">
                    <?php foreach (['A' => 'هفته‌ی صبح', 'B' => 'هفته‌ی بعدازظهر'] as $wk => $wkLabel):
                        $wkRows = $sortDays(array_values(array_filter($classScheduleRows, fn($d) => ($d['week_type'] ?? 'all') === $wk)));
                        if (!$wkRows) continue;
                        $isNowP = ($curWeekP === $wk);
                    ?>
                        <div class="rounded-xl px-3 py-2 <?= $isNowP ? 'bg-violet-50 dark:bg-violet-900/20 border border-violet-200 dark:border-violet-800' : 'bg-zinc-50 dark:bg-zinc-900/40' ?>">
                            <p class="text-[10px] font-medium mb-1 <?= $isNowP ? 'text-violet-600 dark:text-violet-400' : 'text-zinc-400' ?>"><?= e($wkLabel) ?><?= $isNowP ? ' (این هفته)' : '' ?></p>
                            <?php foreach ($wkRows as $d): ?>
                            <div class="flex items-center justify-between text-xs text-zinc-700 dark:text-zinc-300 py-0.5">
                                <span><?= e($weekdaysFa[$d['weekday']]) ?></span>
                                <span dir="ltr"><?= e(ClassSchedule::hm($d['start_time'])) ?> - <?= e(ClassSchedule::hm($d['end_time'])) ?></span>
                            </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endforeach; ?>
                    </div>
                <?php else: ?>
                    <div class="space-y-1">
                    <?php foreach ($sortDays($classScheduleRows) as $d): ?>
                        <div class="flex items-center justify-between text-xs text-zinc-700 dark:text-zinc-300 py-0.5">
                            <span><?= e($weekdaysFa[$d['weekday']]) ?></span>
                            <span dir="ltr"><?= e(ClassSchedule::hm($d['start_time'])) ?> - <?= e(ClassSchedule::hm($d['end_time'])) ?></span>
                        </div>
                    <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>

        <!-- Navigation Grid -->
        <div class="px-5 py-6">
            <div class="parent-section-heading">
                <div>
                    <h3 class="text-sm font-bold text-zinc-900 dark:text-white">همه‌ی بخش‌ها</h3>
                    <p class="text-xs text-zinc-500 dark:text-zinc-400 mt-1">برای پیگیری و همراهی، انتخاب کنید</p>
                </div>
            </div>
            <div id="parentQuickLinks" class="parent-quick-grid" data-parent-order="<?= e(json_encode($parentIconOrder, JSON_UNESCAPED_UNICODE | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP)) ?>">
                <a data-parent-tile="attendance.php" href="attendance.php?child_id=<?= $selectedChild['id'] ?>" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-blue-500 transition-all active:scale-95">
                    <div class="w-12 h-12 rounded-xl bg-blue-500 flex items-center justify-center">
                        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
                    </div>
                    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">حضور و غیاب</span>
                </a>
                  <a data-parent-tile="homework.php" href="homework.php?child_id=<?= $selectedChild['id'] ?>" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-teal-500 transition-all active:scale-95">
                    <div class="w-12 h-12 rounded-xl bg-teal-500 flex items-center justify-center">
                        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-3 7h3m-3 4h3m-6-4h.01M9 16h.01"/></svg>
                    </div>
                    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">تکالیف</span>
                </a>
                <a data-parent-tile="scores.php" href="scores.php?child_id=<?= $selectedChild['id'] ?>" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-green-500 transition-all active:scale-95">
                    <div class="w-12 h-12 rounded-xl bg-green-500 flex items-center justify-center">
                        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z"/></svg>
                    </div>
                    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">نمرات</span>
                </a>
                <a data-parent-tile="messages.php" href="messages.php?child_id=<?= $selectedChild['id'] ?>" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-purple-500 transition-all active:scale-95 relative">
                    <?php if ($unreadMessages > 0): ?>
                    <div class="absolute -top-1.5 -left-1.5 w-5 h-5 bg-red-500 rounded-full flex items-center justify-center">
                        <span class="text-white text-xs font-bold"><?= $unreadMessages ?></span>
                    </div>
                    <?php endif; ?>
                    <div class="w-12 h-12 rounded-xl bg-purple-500 flex items-center justify-center">
                        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 10h.01M12 10h.01M16 10h.01M9 16H5a2 2 0 01-2-2V6a2 2 0 012-2h14a2 2 0 012 2v8a2 2 0 01-2 2h-5l-5 5v-5z"/></svg>
                    </div>
                    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">پیام‌ها</span>
                </a>
                <a data-parent-tile="report_card.php" href="report_card.php?child_id=<?= $selectedChild['id'] ?>" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-amber-500 transition-all active:scale-95">
                    <div class="w-12 h-12 rounded-xl bg-amber-500 flex items-center justify-center">
                        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/></svg>
                    </div>
                    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">کارنامه</span>
                </a>
                <a data-parent-tile="statement.php" href="statement.php?child_id=<?= $selectedChild['id'] ?>" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-lime-500 transition-all active:scale-95">
                    <div class="w-12 h-12 rounded-xl bg-lime-600 flex items-center justify-center">
                        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 9V7a4 4 0 00-8 0v2M5 9h14l1 11H4L5 9z"/>
                        </svg>
                    </div>
                    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">شهریه</span>
                </a>
                <a data-parent-tile="about.php" href="about.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-sky-500 transition-all active:scale-95">
    <div class="w-12 h-12 rounded-xl bg-sky-500 flex items-center justify-center">
        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/>
        </svg>
    </div>
    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">درباره ما</span>
</a>
<a data-parent-tile="podcast.php" href="podcast.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-fuchsia-500 transition-all active:scale-95">
    <div class="w-12 h-12 rounded-xl bg-fuchsia-500 flex items-center justify-center">
        <svg class="w-6 h-6 text-white" fill="currentColor" viewBox="0 0 24 24"><path d="M12 3c-4.97 0-9 4.03-9 9a9 9 0 0018 0c0-4.97-4.03-9-9-9zm0 3a1 1 0 011 1v5a1 1 0 01-.293.707l-3 3a1 1 0 01-1.414-1.414L11 11.586V7a1 1 0 011-1z"/></svg>
    </div>
    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">پادکست</span>
</a>
<a data-parent-tile="podcast_plus.php" href="podcast_plus.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-violet-500 transition-all active:scale-95">
    <div class="w-12 h-12 rounded-xl bg-violet-500 flex items-center justify-center text-white text-lg font-bold">+</div>
    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">پادکست پلاس</span>
</a>
<?php
// تعداد مشاوره‌های تأییدشده‌ی دیده‌نشده برای فرزند انتخاب‌شده (نشانگر روی آیکون مشاوره)
$counselUnseen = 0;
try {
    $st = $pdo->prepare("SELECT COUNT(*) FROM counseling_notes n
        WHERE n.status = 'approved'
          AND ( n.student_id = ? OR (n.student_id IS NULL AND n.class_id IN (SELECT class_id FROM class_students WHERE student_id = ? AND is_active = 1)) )
          AND NOT EXISTS (SELECT 1 FROM counseling_seen cs WHERE cs.user_id = ? AND cs.note_id = n.id)");
    $st->execute([(int)$selectedChild['id'], (int)$selectedChild['id'], (int)$user['id']]);
    $counselUnseen = (int)$st->fetchColumn();
} catch (Throwable $e) { /* migration 10 هنوز اجرا نشده */ }
?>
<a data-parent-tile="counseling.php" href="counseling.php?child_id=<?= (int)$selectedChild['id'] ?>" class="relative bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-pink-500 transition-all active:scale-95">
    <?php if ($counselUnseen > 0): ?><span class="absolute top-2 left-2 min-w-[20px] h-5 px-1.5 rounded-full bg-red-500 text-white text-[10px] font-bold flex items-center justify-center"><?= $counselUnseen ?></span><?php endif; ?>
    <div class="w-12 h-12 rounded-xl bg-pink-500 flex items-center justify-center">
        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 10h.01M12 10h.01M16 10h.01M9 16H5a2 2 0 01-2-2V6a2 2 0 012-2h14a2 2 0 012 2v8a2 2 0 01-2 2h-5l-5 5v-5z"/></svg>
    </div>
    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">مشاوره</span>
</a>
<a data-parent-tile="../fingerprint.php" href="../fingerprint.php" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-indigo-500 transition-all active:scale-95">
    <div class="w-12 h-12 rounded-xl bg-indigo-500 flex items-center justify-center">
        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 11c0 3.517-1.009 6.799-2.753 9.571m-3.44-2.04l.054-.09A13.916 13.916 0 008 11a4 4 0 118 0c0 1.017-.07 2.019-.203 3m-2.118 6.844A21.88 21.88 0 0015.171 17m3.839 1.132c.645-2.266.99-4.659.99-7.132A8 8 0 008 4.07M3 15.364c.64-1.319 1-2.8 1-4.364 0-1.457.39-2.823 1.07-4"/></svg>
    </div>
    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">ورود با اثر انگشت</span>
</a>
<a data-parent-tile="ranking.php" href="ranking.php?child_id=<?= (int)$selectedChild['id'] ?>" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-amber-500 transition-all active:scale-95">
    <div class="w-12 h-12 rounded-xl bg-amber-500 flex items-center justify-center">
        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 3v4M3 5h4M6 17v4m-2-2h4m5-16l2.286 6.857L21 12l-5.714 2.143L13 21l-2.286-6.857L5 12l5.714-2.143L13 3z"/></svg>
    </div>
    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">فعال‌ترین‌ها</span>
</a>
<a data-parent-tile="class_toppers.php" href="class_toppers.php?child_id=<?= (int)$selectedChild['id'] ?>" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-violet-500 transition-all active:scale-95">
    <div class="w-12 h-12 rounded-xl bg-violet-500 flex items-center justify-center">
        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 3l2.2 5.2L20 9l-4.3 3.8 1.2 5.7L12 15.6l-4.9 2.9 1.2-5.7L4 9l5.8-.8L12 3z"/></svg>
    </div>
    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">برترین‌های کلاس</span>
</a>
<a data-parent-tile="quiz.php" href="quiz.php?child_id=<?= (int)$selectedChild['id'] ?>" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-blue-500 transition-all active:scale-95">
    <div class="w-12 h-12 rounded-xl bg-blue-500 flex items-center justify-center">
        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4M7.835 4.697a3.42 3.42 0 001.946-.806 3.42 3.42 0 014.438 0 3.42 3.42 0 001.946.806 3.42 3.42 0 013.138 3.138 3.42 3.42 0 00.806 1.946 3.42 3.42 0 010 4.438 3.42 3.42 0 00-.806 1.946 3.42 3.42 0 01-3.138 3.138 3.42 3.42 0 00-1.946.806 3.42 3.42 0 01-4.438 0 3.42 3.42 0 00-1.946-.806 3.42 3.42 0 01-3.138-3.138 3.42 3.42 0 00-.806-1.946 3.42 3.42 0 010-4.438 3.42 3.42 0 00.806-1.946 3.42 3.42 0 013.138-3.138z"/></svg>
    </div>
    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">آزمون تستی</span>
</a>
<a data-parent-tile="leitner.php" href="leitner.php?child_id=<?= (int)$selectedChild['id'] ?>" class="bg-white dark:bg-zinc-800 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-zinc-200 dark:border-zinc-700 hover:border-orange-500 transition-all active:scale-95">
    <div class="w-12 h-12 rounded-xl bg-orange-500 flex items-center justify-center">
        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4"/></svg>
    </div>
    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">جعبه لایتنر</span>
</a>
<a data-parent-tile="virtual_class.php" <?php if (!$sharedGuestMode): ?>data-virtual-class-entry data-virtual-locked="<?= $virtualClassUnlocked ? '0' : '1' ?>"<?php endif; ?> href="virtual_class.php" class="bg-gradient-to-br from-emerald-100 via-green-50 to-teal-100 dark:from-emerald-900/60 dark:via-zinc-900 dark:to-teal-900/50 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-emerald-200 dark:border-emerald-800 hover:border-green-500 transition-all active:scale-95 shadow-sm shadow-emerald-500/10">
    <div class="relative w-12 h-12 rounded-xl bg-gradient-to-br from-emerald-400 to-teal-600 flex items-center justify-center shadow-md shadow-emerald-500/20">
        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 10l4.5 2.25L15 14.5v-4.5zm-11 8V6m0 12h7m-7-6h7m0-6h7a2 2 0 012 2v8a2 2 0 01-2 2h-7V6z"/></svg>
        <?= $sharedGuestMode ? '' : virtual_class_lock_badge(!$virtualClassUnlocked) ?>
    </div>
    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">کلاس مجازی</span>
</a>
<a data-parent-tile="educational_videos.php" href="educational_videos.php" class="bg-gradient-to-br from-fuchsia-100 via-pink-50 to-violet-100 dark:from-fuchsia-900/50 dark:via-zinc-900 dark:to-violet-900/50 rounded-2xl p-4 flex flex-col items-center justify-center gap-3 border border-fuchsia-200 dark:border-fuchsia-800 hover:border-fuchsia-500 transition-all active:scale-95 shadow-sm shadow-fuchsia-500/10">
    <div class="w-12 h-12 rounded-xl bg-fuchsia-500 flex items-center justify-center">
        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><rect x="3" y="5" width="18" height="14" rx="3"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 9l5 3-5 3V9z"/></svg>
    </div>
    <span class="text-xs text-zinc-700 dark:text-zinc-300 font-medium">ویدیوهای آموزشی</span>
</a>


            </div>
            <script>
            (() => {
                const grid = document.getElementById('parentQuickLinks');
                if (!grid) return;
                const links = new Map(Array.from(grid.querySelectorAll(':scope > a[data-parent-tile]'), link => [link.dataset.parentTile, link]));
                const orderedSlots = JSON.parse(grid.dataset.parentOrder);
                const fragment = document.createDocumentFragment();
                orderedSlots.forEach(key => {
                    if (key === null) {
                        const emptySlot = document.createElement('div');
                        emptySlot.className = 'parent-quick-empty-slot';
                        emptySlot.setAttribute('aria-hidden', 'true');
                        fragment.appendChild(emptySlot);
                        return;
                    }
                    const link = links.get(key);
                    if (!link) return;
                    fragment.appendChild(link);
                    links.delete(key);
                });
                links.forEach(link => fragment.appendChild(link));
                grid.replaceChildren(fragment);
            })();
            </script>
        </div>
        <?php endif; ?>
    </div>

    <!-- Bottom Nav -->
    <nav class="parent-bottom-nav fixed bottom-0 left-0 right-0 mx-auto border-t flex items-center justify-around" aria-label="ناوبری اصلی">
        <a href="dashboard.php" aria-current="page" class="flex flex-col items-center gap-1 text-blue-500">
            <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 12l2-2m0 0l7-7 7 7M5 10v10a1 1 0 001 1h3m10-11l2 2m-2-2v10a1 1 0 01-1 1h-3m-6 0a1 1 0 001-1v-4a1 1 0 011-1h2a1 1 0 011 1v4a1 1 0 001 1m-6 0h6"/></svg>
            <span class="text-[10px] font-medium">داشبورد</span>
        </a>
        <?php if ($selectedChild): ?>
        <a href="shad.php?child_id=<?= (int)$selectedChild['id'] ?>" class="flex flex-col items-center gap-1 text-zinc-400">
           <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 8h2a2 2 0 012 2v6a2 2 0 01-2 2h-2v4l-4-4H9a1.994 1.994 0 01-1.414-.586m0 0L11 14h4a2 2 0 002-2V6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h1v4l3.586-3.586z"/></svg>
            <span class="text-[10px]">گروه شاد</span>
        </a>
        <?php endif; ?>
        <a href="change_password.php" class="flex flex-col items-center gap-1 text-zinc-400">
    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z"/></svg>
    <span class="text-[10px]">رمز عبور</span>
</a>

        <a href="../logout.php" class="flex flex-col items-center gap-1 text-zinc-400">
            <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1"/></svg>
            <span class="text-[10px]">خروج</span>
        </a>
        
    </nav>

    <?php if ($sharedGuestMode): ?>
    <div id="sharedStudentNotice" class="shared-student-notice" aria-hidden="true">
        <button type="button" class="shared-student-notice-backdrop" data-close-notice aria-label="بستن پیام"></button>
        <section class="shared-student-notice-card" role="dialog" aria-modal="true" aria-labelledby="sharedStudentNoticeTitle">
            <button type="button" id="sharedStudentNoticeClose" class="shared-student-notice-close" aria-label="بستن">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="m6 6 12 12M18 6 6 18"/></svg>
            </button>
            <div class="shared-student-notice-icon" aria-hidden="true">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8">
                    <rect x="4" y="10" width="16" height="11" rx="3"/>
                    <path d="M8 10V7a4 4 0 1 1 8 0v3"/>
                    <path d="M12 14v3"/>
                </svg>
            </div>
            <p class="text-xs font-bold text-indigo-500 mb-2">دسترسی محدود</p>
            <h2 id="sharedStudentNoticeTitle" class="text-base font-bold mb-2">این بخش قفل است</h2>
            <p data-lock-message class="text-sm leading-7 text-zinc-600 dark:text-zinc-300">
                این بخش فقط مخصوص زبان آموزان آموزشگاه زبان امروز میباشد.
            </p>
            <button type="button" id="sharedStudentNoticeConfirm" class="shared-student-notice-button">متوجه شدم</button>
        </section>
    </div>
    <?php endif; ?>

    <?php if ($showTuitionNotice): ?>
    <!-- اطلاعیه‌ی قانون پرداخت شهریه (فقط ۵ بار اول ورود ولی) -->
    <div id="tuitionNoticeModal" class="fixed inset-0 bg-black/50 z-[60] flex items-end sm:items-center justify-center px-4">
        <div class="bg-white dark:bg-zinc-900 w-full max-w-sm rounded-t-3xl sm:rounded-3xl p-6 max-h-[90vh] overflow-y-auto text-center shadow-2xl">
            <div class="w-14 h-14 mx-auto mb-4 rounded-full bg-amber-100 dark:bg-amber-500/10 flex items-center justify-center">
                <svg class="w-7 h-7 text-amber-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v3.75m0 3.75h.007v.008H12v-.008zM21 12a9 9 0 11-18 0 9 9 0 0118 0z"/>
                </svg>
            </div>
            <h2 class="text-base font-semibold text-zinc-900 dark:text-white mb-3">توجه: قانون پرداخت شهریه</h2>
            <p class="text-sm leading-7 text-zinc-600 dark:text-zinc-300 mb-6">
                طبق قانون مراکز غیر دولتی، شهریه باید در ابتدای هر ترم پرداخت شود و اگر حتی ۱ جلسه در کلاس شرکت کنید، موظف به پرداخت شهریه کامل آن ترم می‌باشید.
            </p>
            <button onclick="document.getElementById('tuitionNoticeModal').remove()"
                class="w-full py-3 rounded-xl bg-zinc-900 dark:bg-white text-white dark:text-zinc-900 text-sm font-medium">
                متوجه شدم
            </button>
        </div>
    </div>
    <?php endif; ?>

    <?= theme_toggle_script() ?>
    <script src="../assets/js/date-picker.js?v=1.4"></script>
    <script>
        let studentAvatarModalTrigger = null;
        const studentAvatarModal = document.getElementById('studentAvatarModal');
        if (studentAvatarModal) document.body.appendChild(studentAvatarModal);

        function openStudentAvatarModal() {
            const modal = document.getElementById('studentAvatarModal');
            if (!modal) return;
            studentAvatarModalTrigger = document.activeElement;
            modal.classList.remove('hidden');
            document.body.classList.add('overflow-hidden');
            const firstButton = modal.querySelector('button');
            if (firstButton) firstButton.focus();
        }

        function closeStudentAvatarModal() {
            const modal = document.getElementById('studentAvatarModal');
            if (!modal) return;
            modal.classList.add('hidden');
            document.body.classList.remove('overflow-hidden');
            if (studentAvatarModalTrigger) studentAvatarModalTrigger.focus();
        }

        document.addEventListener('keydown', event => {
            if (event.key === 'Escape') closeStudentAvatarModal();
        });

        <?php if ($avatarFlashIsError): ?>
        openStudentAvatarModal();
        <?php endif; ?>
    </script>
    <?php if ($sharedGuestMode): ?>
    <script>
        (() => {
            const notice = document.getElementById('sharedStudentNotice');
            const closeButton = document.getElementById('sharedStudentNoticeClose');
            let lastTrigger = null;
            let previousOverflow = '';
            function showNotice(trigger) {
                lastTrigger = trigger;
                previousOverflow = document.body.style.overflow;
                notice.classList.add('is-visible');
                notice.setAttribute('aria-hidden', 'false');
                document.body.style.overflow = 'hidden';
                closeButton.focus();
            }
            function hideNotice() {
                notice.classList.remove('is-visible');
                notice.setAttribute('aria-hidden', 'true');
                document.body.style.overflow = previousOverflow;
                if (lastTrigger) lastTrigger.focus();
            }

            const lockIcon = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" aria-hidden="true"><rect x="5" y="10" width="14" height="11" rx="2"/><path d="M8 10V7a4 4 0 1 1 8 0v3"/></svg>';
            const allowedPages = new Set(['about.php', 'podcast.php', 'podcast_plus.php', 'quiz.php', 'leitner.php']);

            function lockLink(link, anchor, isNav) {
                link.addEventListener('click', event => {
                    event.preventDefault();
                    showNotice(link);
                });
                anchor.classList.add(isNav ? 'shared-student-nav-lock-anchor' : 'shared-student-lock-anchor');
                const badge = document.createElement('span');
                badge.className = 'shared-student-lock' + (isNav ? ' shared-student-nav-lock' : '');
                badge.setAttribute('aria-hidden', 'true');
                badge.innerHTML = lockIcon;
                (isNav ? link : anchor).appendChild(badge);
            }

            document.querySelectorAll('#parentQuickLinks > a').forEach(link => {
                const page = new URL(link.href, window.location.href).pathname.split('/').pop();
                if (allowedPages.has(page)) return;
                const icon = link.querySelector('div.w-12.h-12');
                if (icon) lockLink(link, icon, false);
            });

            document.querySelectorAll('nav.parent-bottom-nav a').forEach(link => {
                const page = new URL(link.href, window.location.href).pathname.split('/').pop();
                if (page === 'dashboard.php' || page === 'logout.php') return;
                if (link.querySelector('svg')) lockLink(link, link, true);
            });

            notice.querySelectorAll('[data-close-notice]').forEach(button => button.addEventListener('click', hideNotice));
            closeButton.addEventListener('click', hideNotice);
            document.getElementById('sharedStudentNoticeConfirm').addEventListener('click', hideNotice);
            document.addEventListener('keydown', event => {
                if (event.key === 'Escape' && notice.classList.contains('is-visible')) hideNotice();
            });
            <?php if ($showLockedNotice): ?>showNotice(null);<?php endif; ?>

        })();
    </script>
    <?php endif; ?>

    <?= virtual_class_ui_assets() ?>
</body>
</html>
<?php ob_end_flush(); ?>