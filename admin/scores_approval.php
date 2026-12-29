<?php
// admin/scores_approval.php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/SmsProvider.php';
require_once __DIR__ . '/../includes/student_avatar.php';
require_role(['admin']);

$settings = get_settings();
$appName  = $settings['app_name'] ?? 'آموزشگاه زبان';
$user     = current_user();
$flash    = '';

// یک نمونه واحد از پروایدر برای کل درخواست
$smsProvider = new SmsProvider($pdo, $settings);

// =====================================================
// تایید نمرات و ارسال پیامک
// =====================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['approve_score'])) {
    $scoreId = (int)$_POST['score_id'];
    $type    = $_POST['type']; // 'midterm' or 'final'

    $stmt = $pdo->prepare("
        SELECT ts.*, s.full_name, s.avatar, s.phone, c.name AS class_name, t.title AS term_title
        FROM term_scores ts
        JOIN students s ON s.id = ts.student_id
        JOIN classes c ON c.id = ts.class_id
        JOIN terms t ON t.id = ts.term_id
        WHERE ts.id = ?
    ");
    $stmt->execute([$scoreId]);
    $score = $stmt->fetch();

    if ($score) {
        // دریافت شماره والدین
        $parentStmt = $pdo->prepare("
            SELECT u.father_phone, u.mother_phone 
            FROM student_parent sp 
            JOIN users u ON u.id = sp.parent_user_id
            WHERE sp.student_id = ?
            LIMIT 1
        ");
        $parentStmt->execute([$score['student_id']]);
        $parentData = $parentStmt->fetch(PDO::FETCH_ASSOC);

        $phones = array_filter([
            $score['phone'],
            $parentData['father_phone'] ?? null,
            $parentData['mother_phone'] ?? null
        ]);

        if ($type === 'midterm' && $score['midterm_score'] !== null && !$score['midterm_sms_sent']) {

            $message = $smsProvider->renderTemplate('midterm', [
                'student_name'  => $score['full_name'],
                'book_title'    => $score['book_title_snapshot'] ?? 'بدون کتاب',
                'midterm_score' => $score['midterm_score'],
            ]);

            foreach ($phones as $phone) {
                $logStmt = $pdo->prepare("
                    INSERT INTO sms_logs (student_id, recipient_phone, type, message_text, status, related_score_id)
                    VALUES (?, ?, 'midterm_score', ?, 'pending', ?)
                ");
                $logStmt->execute([$score['student_id'], $phone, $message, $scoreId]);
                $logId = (int)$pdo->lastInsertId();

                if (!empty($settings['sms_enabled']) && !empty($settings['sms_provider'])) {
                    $result = $smsProvider->sendScoreSms($phone, $message);

                    $status = $result['success'] ? 'sent' : 'failed';
                    $pdo->prepare("UPDATE sms_logs SET status=?, provider_response=? WHERE id=?")
                        ->execute([$status, $result['raw'] ?? null, $logId]);
                }
            }

            $pdo->prepare("UPDATE term_scores SET midterm_sms_sent=1, midterm_sms_sent_at=NOW() WHERE id=?")
                ->execute([$scoreId]);

            $flash = "نمره میان‌ترم تایید و پیامک ارسال شد.";

        } elseif ($type === 'final' && $score['final_score'] !== null && !$score['final_sms_sent']) {

            $message = $smsProvider->renderTemplate('final', [
                'student_name'         => $score['full_name'],
                'book_title'           => $score['book_title_snapshot'] ?? 'بدون کتاب',
                'midterm_score'        => $score['midterm_score'],
                'final_score'          => $score['final_score'],
                'class_activity_score' => $score['class_activity_score'],
                'total_score'          => $score['total_score'],
            ]);

            foreach ($phones as $phone) {
                $logStmt = $pdo->prepare("
                    INSERT INTO sms_logs (student_id, recipient_phone, type, message_text, status, related_score_id)
                    VALUES (?, ?, 'final_score', ?, 'pending', ?)
                ");
                $logStmt->execute([$score['student_id'], $phone, $message, $scoreId]);
                $logId = (int)$pdo->lastInsertId();

                if (!empty($settings['sms_enabled']) && !empty($settings['sms_provider'])) {
                    $result = $smsProvider->sendScoreSms($phone, $message);

                    $status = $result['success'] ? 'sent' : 'failed';
                    $pdo->prepare("UPDATE sms_logs SET status=?, provider_response=? WHERE id=?")
                        ->execute([$status, $result['raw'] ?? null, $logId]);
                }
            }

            $pdo->prepare("UPDATE term_scores SET final_sms_sent=1, final_sms_sent_at=NOW(), admin_approved=1, approved_at=NOW(), approved_by=? WHERE id=?")
                ->execute([$user['id'], $scoreId]);

            $flash = "نمرات پایانی تایید و پیامک ارسال شد.";
        }
    }

    // حفظ فیلترهای فعلی هنگام ریدایرکت
    $redirectParams = http_build_query([
        'class_id' => $_POST['redirect_class_id'] ?? '',
        'term_id'  => $_POST['redirect_term_id'] ?? '',
        'book_id'  => $_POST['redirect_book_id'] ?? '',
        'flash'    => $flash,
    ]);
    redirect('scores_approval.php?' . $redirectParams);
}

// فیلتر کلاس، ترم و کتاب
$classId = (int)($_GET['class_id'] ?? 0);
$termId  = (int)($_GET['term_id'] ?? 0);
$bookIdRaw = $_GET['book_id'] ?? ''; // ممکن است '' (همه کتاب‌ها) یا 'none' (بدون کتاب) یا عدد باشد

$classes = $pdo->query("SELECT id, name FROM classes ORDER BY name")->fetchAll();
$terms   = $pdo->query("SELECT id, title FROM terms ORDER BY id DESC")->fetchAll();

$booksAvailable = [];
if ($classId && $termId) {
    $stmt = $pdo->prepare("
        SELECT DISTINCT book_id, book_title_snapshot
        FROM term_scores
        WHERE class_id = ? AND term_id = ?
        ORDER BY book_title_snapshot
    ");
    $stmt->execute([$classId, $termId]);
    $booksAvailable = $stmt->fetchAll();
}

$scores = [];
if ($classId && $termId) {
    if ($bookIdRaw === '') {
        $stmt = $pdo->prepare("
            SELECT ts.*, s.full_name, s.avatar, c.name AS class_name, t.title AS term_title
            FROM term_scores ts
            JOIN students s ON s.id = ts.student_id
            JOIN classes c ON c.id = ts.class_id
            JOIN terms t ON t.id = ts.term_id
            WHERE ts.class_id = ? AND ts.term_id = ?
            ORDER BY s.full_name
        ");
        $stmt->execute([$classId, $termId]);
    } else {
        $bookIdParam = $bookIdRaw === 'none' ? null : (int)$bookIdRaw;
        $stmt = $pdo->prepare("
            SELECT ts.*, s.full_name, s.avatar, c.name AS class_name, t.title AS term_title
            FROM term_scores ts
            JOIN students s ON s.id = ts.student_id
            JOIN classes c ON c.id = ts.class_id
            JOIN terms t ON t.id = ts.term_id
            WHERE ts.class_id = ? AND ts.term_id = ? AND ts.book_id <=> ?
            ORDER BY s.full_name
        ");
        $stmt->execute([$classId, $termId, $bookIdParam]);
    }
    $scores = $stmt->fetchAll();
}

if (isset($_GET['flash'])) {
    $flash = $_GET['flash'];
}
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" class="<?= html_theme_class() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>تایید نمرات | <?= e($appName) ?></title>
    <link rel="manifest" href="<?= BASE_URL ?>/manifest.php">
    <link href="../assets/css/style.css" rel="stylesheet">
    <link href="../assets/css/admin-desktop-scale.css?v=<?= (int)filemtime(__DIR__ . '/../assets/css/admin-desktop-scale.css') ?>" rel="stylesheet">
    <script src="../assets/js/tailwind.js"></script>
    <script>tailwind.config = { darkMode: 'class' };</script>
</head>
<body class="bg-zinc-100 dark:bg-zinc-950">
    <div class="max-w-md mx-auto min-h-screen bg-white dark:bg-zinc-900 pb-10">

        <header class="bg-zinc-900 dark:bg-zinc-950 px-5 pt-12 pb-5 flex items-center gap-3 sticky top-0 z-10">
            <a href="dashboard.php" class="text-zinc-400">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
            </a>
            <h1 class="text-white text-base font-medium flex-1">تایید و ارسال نمرات</h1>
        </header>

        <?php if ($flash): ?>
        <div class="mx-5 mt-4 bg-green-50 dark:bg-green-900/20 text-green-600 dark:text-green-400 text-xs rounded-xl px-4 py-3"><?= e($flash) ?></div>
        <?php endif; ?>

        <form method="GET" class="px-5 pt-5 space-y-3">
            <select name="class_id" onchange="this.form.submit()" class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                <option value="">انتخاب کلاس</option>
                <?php foreach ($classes as $c): ?>
                <option value="<?= $c['id'] ?>" <?= $classId==$c['id']?'selected':'' ?>><?= e($c['name']) ?></option>
                <?php endforeach; ?>
            </select>

            <?php if ($classId): ?>
            <select name="term_id" onchange="this.form.submit()" class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                <option value="">انتخاب ترم</option>
                <?php foreach ($terms as $t): ?>
                <option value="<?= $t['id'] ?>" <?= $termId==$t['id']?'selected':'' ?>><?= e($t['title']) ?></option>
                <?php endforeach; ?>
            </select>
            <?php endif; ?>

            <?php if ($classId && $termId && count($booksAvailable) > 1): ?>
            <select name="book_id" onchange="this.form.submit()" class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                <option value="">همه کتاب‌ها</option>
                <?php foreach ($booksAvailable as $b): ?>
                <option value="<?= $b['book_id'] ?? 'none' ?>" <?= $bookIdRaw==($b['book_id'] ?? 'none') ?'selected':'' ?>>
                    <?= e($b['book_title_snapshot'] ?? 'بدون کتاب') ?>
                </option>
                <?php endforeach; ?>
            </select>
            <?php endif; ?>
        </form>

        <?php if ($scores): ?>
        <div class="px-5 py-5 space-y-3">
            <?php foreach ($scores as $sc): ?>
            <div class="bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-2xl p-4">
                <div class="flex items-center justify-between mb-1">
                    <span class="text-sm font-medium text-zinc-900 dark:text-white"><?= student_identity_html($sc['avatar'] ?? null, $sc['full_name'], 'sm') ?></span>
                    <span class="text-xs font-bold text-blue-500"><?= $sc['total_score'] ?? '—' ?> / 100</span>
                </div>
                <?php if ($sc['book_title_snapshot']): ?>
                <p class="text-[10px] text-zinc-400 mb-3">کتاب: <?= e($sc['book_title_snapshot']) ?></p>
                <?php else: ?>
                <p class="text-[10px] text-zinc-400 mb-3">بدون کتاب</p>
                <?php endif; ?>

                <div class="grid grid-cols-3 gap-2 mb-3 text-center">
                    <div>
                        <div class="text-xs font-bold text-zinc-700 dark:text-zinc-300"><?= $sc['midterm_score'] ?? '—' ?></div>
                        <div class="text-[9px] text-zinc-400">میان‌ترم</div>
                    </div>
                    <div>
                        <div class="text-xs font-bold text-zinc-700 dark:text-zinc-300"><?= $sc['final_score'] ?? '—' ?></div>
                        <div class="text-[9px] text-zinc-400">پایان‌ترم</div>
                    </div>
                    <div>
                        <div class="text-xs font-bold text-zinc-700 dark:text-zinc-300"><?= $sc['class_activity_score'] ?? '—' ?></div>
                        <div class="text-[9px] text-zinc-400">کلاسی</div>
                    </div>
                </div>

                <div class="flex gap-2">
                    <?php if ($sc['midterm_score'] !== null && !$sc['midterm_sms_sent']): ?>
                    <form method="POST" class="flex-1">
                        <input type="hidden" name="score_id" value="<?= $sc['id'] ?>">
                        <input type="hidden" name="type" value="midterm">
                        <input type="hidden" name="redirect_class_id" value="<?= $classId ?>">
                        <input type="hidden" name="redirect_term_id" value="<?= $termId ?>">
                        <input type="hidden" name="redirect_book_id" value="<?= e($bookIdRaw) ?>">
                        <button type="submit" name="approve_score" class="w-full bg-blue-50 dark:bg-blue-900/20 text-blue-600 dark:text-blue-400 rounded-xl py-2 text-xs font-medium">
                            تایید میان‌ترم
                        </button>
                    </form>
                    <?php elseif ($sc['midterm_sms_sent']): ?>
                    <div class="flex-1 text-center bg-green-50 dark:bg-green-900/20 text-green-600 dark:text-green-400 rounded-xl py-2 text-xs">
                        ✓ میان‌ترم ارسال شد
                    </div>
                    <?php endif; ?>

                    <?php if ($sc['final_score'] !== null && $sc['midterm_score'] !== null && !$sc['final_sms_sent']): ?>
                    <form method="POST" class="flex-1">
                        <input type="hidden" name="score_id" value="<?= $sc['id'] ?>">
                        <input type="hidden" name="type" value="final">
                        <input type="hidden" name="redirect_class_id" value="<?= $classId ?>">
                        <input type="hidden" name="redirect_term_id" value="<?= $termId ?>">
                        <input type="hidden" name="redirect_book_id" value="<?= e($bookIdRaw) ?>">
                        <button type="submit" name="approve_score" class="w-full bg-zinc-900 dark:bg-white text-white dark:text-zinc-900 rounded-xl py-2 text-xs font-medium">
                            تایید پایانی
                        </button>
                    </form>
                    <?php elseif ($sc['final_sms_sent'] && $sc['admin_approved']): ?>
                    <div class="flex-1 text-center bg-green-50 dark:bg-green-900/20 text-green-600 dark:text-green-400 rounded-xl py-2 text-xs">
                        ✓ پایانی ارسال شد
                    </div>
                    <?php endif; ?>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
        <?php elseif ($classId && $termId): ?>
        <p class="text-sm text-zinc-400 text-center py-10">نمره‌ای برای این فیلتر ثبت نشده.</p>
        <?php endif; ?>
    </div>
    <?= theme_toggle_script() ?>
    <script src="../assets/js/date-picker.js?v=1.4"></script>

</body>
</html>