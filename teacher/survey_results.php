<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/survey_retention.php';
require_role(['teacher']);
survey_purge_old($pdo);   // نتایج بیش از ۳۰ روز پاک می‌شوند

$settings = get_settings();
$appName  = $settings['app_name'] ?? 'آموزشگاه زبان';
$user     = current_user();

// پیدا کردن teacher_id از روی user_id
$stmt = $pdo->prepare("SELECT id FROM teachers WHERE user_id=?");
$stmt->execute([$user['id']]);
$teacherId = $stmt->fetch()['id'] ?? 0;

// فقط کلاس‌های خودِ این معلم — یک معلم هرگز نباید نتایج نظرسنجی کلاس
// معلم دیگری را ببیند
$myClasses = $pdo->prepare("SELECT id, name FROM classes WHERE teacher_id=? AND is_active=1 ORDER BY name");
$myClasses->execute([$teacherId]);
$myClasses = $myClasses->fetchAll();
$myClassIds = array_column($myClasses, 'id');

$classId = (int)($_GET['class_id'] ?? 0);
// اطمینان از اینکه کلاس انتخاب‌شده واقعاً متعلق به همین معلم است
if (!$classId || !in_array($classId, $myClassIds, true)) {
    $classId = $myClassIds[0] ?? 0;
}

$questions = $pdo->query("SELECT * FROM survey_questions WHERE is_active=1 ORDER BY sort_order ASC, id ASC")->fetchAll();

$submissionCount = 0;
$questionStats = [];

if ($classId) {
    // تعداد کل پاسخ‌دهندگان این کلاس (فقط عدد؛ هیچ نامی نمایش داده نمی‌شود)
    $stmt = $pdo->prepare("
        SELECT COUNT(DISTINCT ss.id) c
        FROM survey_submissions ss
        JOIN class_students cs ON cs.student_id = ss.student_id
        WHERE cs.class_id = ? AND ss.submitted_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
    ");
    $stmt->execute([$classId]);
    $submissionCount = (int)$stmt->fetchColumn();

    // جمع‌بندی هر سوال — فقط آمار کلی (میانگین امتیاز یا فراوانی پاسخ‌ها)،
    // بدون اتصال به هیچ دانش‌آموز یا پاسخ‌دهنده‌ی خاصی
    foreach ($questions as $q) {
        $stmt = $pdo->prepare("
            SELECT sa.answer_text, COUNT(*) cnt
            FROM survey_answers sa
            JOIN survey_submissions ss ON ss.id = sa.submission_id
            JOIN class_students cs ON cs.student_id = ss.student_id
            WHERE sa.question_id=? AND cs.class_id=? AND ss.submitted_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
            GROUP BY sa.answer_text
            ORDER BY cnt DESC
        ");
        $stmt->execute([$q['id'], $classId]);
        $rows = $stmt->fetchAll();

        $avg = null;
        if ($q['question_type'] === 'rating' && $rows) {
            $sum = 0; $cnt = 0;
            foreach ($rows as $r) { $sum += ((float)$r['answer_text']) * $r['cnt']; $cnt += $r['cnt']; }
            $avg = $cnt ? round($sum / $cnt, 1) : null;
        }
        $questionStats[$q['id']] = ['rows' => $rows, 'avg' => $avg];
    }
}
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" class="<?= html_theme_class() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>نتایج نظرسنجی | <?= e($appName) ?></title>
    <link rel="manifest" href="<?= BASE_URL ?>/manifest.php">
    <link href="../assets/css/style.css" rel="stylesheet">
    <script src="../assets/js/tailwind.js"></script>
    <link href="../assets/css/teacher-portal.css?v=1" rel="stylesheet">
    <script>tailwind.config = { darkMode: 'class' };</script>
</head>
<body class="teacher-portal-page bg-zinc-100 dark:bg-zinc-950">
    <div class="teacher-portal-shell max-w-md mx-auto min-h-screen bg-white dark:bg-zinc-900 pb-10">

        <header class="teacher-page-header bg-zinc-900 dark:bg-zinc-950 px-5 pt-12 pb-5 flex items-center gap-3 sticky top-0 z-10">
            <a href="dashboard.php" class="text-zinc-400">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
            </a>
            <h1 class="text-white text-base font-medium flex-1">نتایج نظرسنجی</h1>
        </header>

        <?php if (!$myClasses): ?>
        <p class="text-sm text-zinc-400 text-center py-16 px-5">کلاسی به شما تخصیص داده نشده است.</p>
        <?php else: ?>

        <div class="px-5 py-4">
            <form method="GET">
                <select name="class_id" onchange="this.form.submit()"
                    class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                    <?php foreach ($myClasses as $c): ?>
                    <option value="<?= $c['id'] ?>" <?= $c['id']==$classId?'selected':'' ?>><?= e($c['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </form>
        </div>

        <div class="px-5">
            <p class="text-xs text-zinc-500 dark:text-zinc-400 mb-1">تعداد پاسخ‌دهندگان این کلاس: <span class="font-medium text-zinc-800 dark:text-zinc-200"><?= $submissionCount ?></span></p>
            <p class="text-[11px] text-zinc-400 mb-4">
                برای حفظ محرمانگی، فقط جمع‌بندی کلی پاسخ‌ها نمایش داده می‌شود و نام یا مشخصات هیچ دانش‌آموز یا والدی قابل مشاهده نیست.
            </p>

            <?php if ($submissionCount === 0): ?>
            <div class="bg-zinc-50 dark:bg-zinc-800 rounded-xl px-4 py-10 text-center text-xs text-zinc-400">
                هنوز کسی برای این کلاس نظرسنجی تکمیل نکرده است.
            </div>
            <?php else: ?>
            <h2 class="text-xs font-medium text-zinc-500 dark:text-zinc-400 mb-2">خلاصه پاسخ‌ها</h2>
            <div class="space-y-3 mb-6">
                <?php foreach ($questions as $q): $stat = $questionStats[$q['id']]; ?>
                <div class="bg-white dark:bg-zinc-800 rounded-2xl border border-zinc-200 dark:border-zinc-700 p-4">
                    <p class="text-sm text-zinc-900 dark:text-white mb-2"><?= e($q['question_text']) ?></p>
                    <?php if ($q['question_type'] === 'rating'): ?>
                        <p class="text-lg font-bold text-blue-500"><?= $stat['avg'] ?? '—' ?> <span class="text-xs text-zinc-400 font-normal">میانگین از ۵</span></p>
                    <?php elseif ($q['question_type'] === 'choice'): ?>
                        <?php foreach ($stat['rows'] as $r): ?>
                        <div class="flex items-center justify-between text-xs text-zinc-600 dark:text-zinc-300 py-1">
                            <span><?= e($r['answer_text']) ?></span>
                            <span class="font-medium"><?= $r['cnt'] ?></span>
                        </div>
                        <?php endforeach; ?>
                        <?php if (!$stat['rows']): ?><p class="text-xs text-zinc-400">پاسخی ثبت نشده</p><?php endif; ?>
                    <?php else: ?>
                        <!-- سوالات متنی: چون پاسخ آزاد است، فقط متن پاسخ‌ها بدون هیچ نام یا
                             مشخصات پاسخ‌دهنده نمایش داده می‌شود (کاملاً ناشناس) -->
                        <?php foreach ($stat['rows'] as $r): ?>
                        <p class="text-xs text-zinc-600 dark:text-zinc-300 bg-zinc-50 dark:bg-zinc-900 rounded-lg px-3 py-2 mb-1">«<?= e($r['answer_text']) ?>»</p>
                        <?php endforeach; ?>
                        <?php if (!$stat['rows']): ?><p class="text-xs text-zinc-400">پاسخی ثبت نشده</p><?php endif; ?>
                    <?php endif; ?>
                </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </div>
        <?php endif; ?>
    </div>

    <?= theme_toggle_script() ?>
</body>
</html>
