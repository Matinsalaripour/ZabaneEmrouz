<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/student_avatar.php';
require_role(['admin', 'secretary']);

$settings = get_settings();
$appName  = $settings['app_name'] ?? 'آموزشگاه زبان';
$user     = current_user();
$flash = ''; $errors = [];

// =====================================================
// ثبت یک تماس جدید + موضوع مکالمه
// =====================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'log_call') {
    $studentId   = (int)($_POST['student_id'] ?? 0);
    $contactType = $_POST['contact_type'] ?? '';
    $topic       = trim($_POST['topic'] ?? '');

    if ($studentId <= 0 || !in_array($contactType, ['father', 'mother', 'student'], true)) {
        $errors[] = 'اطلاعات تماس نامعتبر است.';
    } else {
        $stmt = $pdo->prepare("
            INSERT INTO contact_call_logs (student_id, contact_type, topic, called_by)
            VALUES (?, ?, ?, ?)
        ");
        $stmt->execute([$studentId, $contactType, $topic ?: null, $user['id']]);
        $flash = 'تماس با موفقیت ثبت شد.';
    }
}

// =====================================================
// جستجو
// =====================================================
$search = trim($_GET['q'] ?? '');

$sql = "
    SELECT s.id, s.full_name, MAX(s.avatar) AS avatar, s.phone AS student_phone,
        u.father_phone, u.mother_phone
    FROM students s
    LEFT JOIN student_parent sp ON sp.student_id = s.id
    LEFT JOIN users u ON u.id = sp.parent_user_id
    WHERE s.is_active = 1
";
$params = [];
if ($search !== '') {
    $sql .= " AND (s.full_name LIKE ? OR s.phone LIKE ? OR u.father_phone LIKE ? OR u.mother_phone LIKE ?)";
    $like = '%' . $search . '%';
    $params = [$like, $like, $like, $like];
}
$sql .= " GROUP BY s.id ORDER BY s.full_name";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$students = $stmt->fetchAll();

// =====================================================
// واکشی آخرین موضوع مکالمه برای هر (دانش‌آموز، نوع مخاطب)
// و کل سابقه تماس‌ها گروه‌بندی‌شده بر اساس دانش‌آموز
// =====================================================
$studentIds = array_column($students, 'id');
$callLogsByStudent = []; // studentId => [ contact_type => [ 'last_topic'=>..., 'history'=>[...] ] ]

if ($studentIds) {
    $placeholders = implode(',', array_fill(0, count($studentIds), '?'));
    $logsStmt = $pdo->prepare("
        SELECT ccl.*, us.full_name AS called_by_name
        FROM contact_call_logs ccl
        LEFT JOIN users us ON us.id = ccl.called_by
        WHERE ccl.student_id IN ($placeholders)
        ORDER BY ccl.called_at DESC
    ");
    $logsStmt->execute($studentIds);
    foreach ($logsStmt->fetchAll() as $log) {
        $sid = $log['student_id'];
        $type = $log['contact_type'];
        if (!isset($callLogsByStudent[$sid][$type])) {
            $callLogsByStudent[$sid][$type] = ['last_topic' => $log['topic'], 'history' => []];
        }
        $callLogsByStudent[$sid][$type]['history'][] = $log;
    }
}

$contactLabels = ['father' => 'پدر', 'mother' => 'مادر', 'student' => 'دانش‌آموز'];
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" class="<?= html_theme_class() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>دفترچه تماس | <?= e($appName) ?></title>
    <link rel="manifest" href="<?= BASE_URL ?>/manifest.php">
    <link href="../assets/css/style.css" rel="stylesheet">
    <link href="../assets/css/admin-desktop-scale.css?v=<?= (int)filemtime(__DIR__ . '/../assets/css/admin-desktop-scale.css') ?>" rel="stylesheet">
    <script src="../assets/js/tailwind.js"></script>
    <script>tailwind.config = { darkMode: 'class' };</script>
</head>
<body class="bg-zinc-100 dark:bg-zinc-950">
    <div class="max-w-md mx-auto min-h-screen bg-white dark:bg-zinc-900 pb-10">

        <header class="bg-zinc-900 dark:bg-zinc-950 px-5 pt-12 pb-5 flex items-center gap-3 sticky top-0 z-10">
            <a href="<?= is_secretary() ? '../secretary/dashboard.php' : 'dashboard.php' ?>" class="text-zinc-400">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
            </a>
            <h1 class="text-white text-base font-medium flex-1">دفترچه تماس</h1>
        </header>

        <?php if ($flash): ?>
        <div class="mx-5 mt-4 bg-green-50 dark:bg-green-900/20 text-green-600 dark:text-green-400 text-xs rounded-xl px-4 py-3"><?= e($flash) ?></div>
        <?php endif; ?>
        <?php if ($errors): ?>
        <div class="mx-5 mt-4 bg-red-50 dark:bg-red-900/20 text-red-600 dark:text-red-400 text-xs rounded-xl px-4 py-3"><?= e(implode(' ', $errors)) ?></div>
        <?php endif; ?>

        <!-- جستجو -->
        <div class="px-5 pt-5">
            <form method="GET" class="relative">
                <input type="text" name="q" value="<?= e($search) ?>" placeholder="جستجوی نام دانش‌آموز یا شماره تماس..."
                    class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
            </form>
        </div>

        <!-- لیست مخاطبین -->
        <div class="px-5 pt-4 space-y-3">
            <?php if (!$students): ?>
            <div class="bg-zinc-50 dark:bg-zinc-800 rounded-xl px-4 py-6 text-center text-xs text-zinc-400">
                موردی یافت نشد.
            </div>
            <?php endif; ?>

            <?php foreach ($students as $s):
                $contacts = [
                    'father'  => $s['father_phone'],
                    'mother'  => $s['mother_phone'],
                    'student' => $s['student_phone'],
                ];
            ?>
            <div class="bg-white dark:bg-zinc-800 rounded-2xl border-2 border-zinc-400 dark:border-zinc-500 p-4">
                <p class="text-sm font-medium text-zinc-900 dark:text-white mb-3"><?= student_identity_html($s['avatar'] ?? null, $s['full_name'], 'sm') ?></p>

                <div class="space-y-2">
                    <?php foreach ($contacts as $type => $phone): if (!$phone) continue;
                        $log = $callLogsByStudent[$s['id']][$type] ?? null;
                        $lastTopic = $log['last_topic'] ?? null;
                        $history   = $log['history'] ?? [];
                        $rowId = 'row_' . $s['id'] . '_' . $type;
                    ?>
                    <div class="bg-zinc-50 dark:bg-zinc-900 rounded-xl p-3">
                        <div class="flex items-center justify-between gap-2">
                            <div class="flex-1 min-w-0">
                                <p class="text-[10px] text-zinc-400 mb-0.5"><?= $contactLabels[$type] ?></p>
                                <a href="tel:<?= e($phone) ?>" class="text-sm text-blue-600 dark:text-blue-400 font-medium" dir="ltr"><?= e($phone) ?></a>
                            </div>
                            <button onclick="toggleHistory('<?= $rowId ?>')" class="text-[10px] text-zinc-400 shrink-0">
                                سابقه (<?= count($history) ?>)
                            </button>
                        </div>

                        <?php if ($lastTopic): ?>
                        <p class="text-[11px] text-zinc-500 dark:text-zinc-400 mt-2 bg-white dark:bg-zinc-800 rounded-lg px-2.5 py-1.5">
                            📌 آخرین موضوع: <?= e($lastTopic) ?>
                        </p>
                        <?php endif; ?>

                        <!-- فرم ثبت تماس جدید -->
                        <form method="POST" class="flex items-center gap-2 mt-2">
                            <input type="hidden" name="action" value="log_call">
                            <input type="hidden" name="student_id" value="<?= (int)$s['id'] ?>">
                            <input type="hidden" name="contact_type" value="<?= e($type) ?>">
                            <input type="text" name="topic" placeholder="موضوع مکالمه (اختیاری)..."
                                class="flex-1 bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-lg px-3 py-1.5 text-xs text-zinc-900 dark:text-white outline-none">
                            <button type="submit" class="text-[11px] bg-zinc-900 dark:bg-white text-white dark:text-zinc-900 rounded-lg px-3 py-1.5 shrink-0">ثبت تماس</button>
                        </form>

                        <!-- سابقه تماس‌ها (مخفی، با کلیک نمایش داده می‌شود) -->
                        <?php if ($history): ?>
                        <div id="<?= $rowId ?>" class="hidden mt-2 space-y-1.5 border-t border-zinc-200 dark:border-zinc-700 pt-2">
                            <?php foreach ($history as $h): ?>
                            <div class="text-[10px] text-zinc-500 dark:text-zinc-400 flex items-start justify-between gap-2">
                                <span class="flex-1"><?= e($h['topic'] ?: 'بدون یادداشت') ?></span>
                                <span class="shrink-0 text-zinc-400" dir="ltr"><?= gregorianToJalali(substr($h['called_at'], 0, 10)) ?></span>
                            </div>
                            <?php endforeach; ?>
                        </div>
                        <?php endif; ?>
                    </div>
                    <?php endforeach; ?>

                    <?php if (!array_filter($contacts)): ?>
                    <p class="text-[11px] text-zinc-400 text-center py-2">شماره تماسی برای این دانش‌آموز ثبت نشده است.</p>
                    <?php endif; ?>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
    </div>

    <script>
        function toggleHistory(id) {
            const el = document.getElementById(id);
            if (el) el.classList.toggle('hidden');
        }
    </script>
    <?= theme_toggle_script() ?>
</body>
</html>
