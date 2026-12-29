<?php
require_once __DIR__ . '/../config.php';
require_role(['admin']); // حقوق معلمان فقط توسط مدیر
require_once __DIR__ . '/../includes/Accounting.php';

$settings = get_settings();
$appName  = $settings['app_name'] ?? 'آموزشگاه زبان';
$user     = current_user();
$acc      = new Accounting($pdo);
$flash = ''; $errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_salary') {
    $teacherId   = (int)($_POST['teacher_id'] ?? 0);
    $amount      = (int)($_POST['amount'] ?? 0);
    $periodLabel = trim($_POST['period_label'] ?? '');
    $payDate     = $_POST['pay_date'] ?? '';
    $notes       = trim($_POST['notes'] ?? '');

    if ($teacherId <= 0) $errors[] = 'معلم را انتخاب کنید.';
    if ($amount <= 0) $errors[] = 'مبلغ باید بزرگ‌تر از صفر باشد.';
    if ($periodLabel === '') $errors[] = 'دوره‌ی پرداخت (مثلاً نام ماه) را وارد کنید.';
    if (!$payDate || !strtotime($payDate)) $errors[] = 'تاریخ پرداخت معتبر نیست.';

    if (!$errors) {
        $stmt = $pdo->prepare("
            INSERT INTO teacher_salary_payments (teacher_id, amount, period_label, pay_date, notes, created_by)
            VALUES (?,?,?,?,?,?)
        ");
        $stmt->execute([$teacherId, $amount, $periodLabel, $payDate, $notes ?: null, $user['id']]);
        $newId = (int)$pdo->lastInsertId();
        $acc->log('salary', $newId, 'create', $user['id'], ['teacher_id' => $teacherId, 'amount' => $amount]);
        $flash = 'پرداخت حقوق با موفقیت ثبت شد.';
    }
}

if (isset($_GET['delete'])) {
    $id = (int)$_GET['delete'];
    $pdo->prepare("UPDATE teacher_salary_payments SET deleted_at = NOW() WHERE id=?")->execute([$id]);
    $acc->log('salary', $id, 'delete', $user['id'], []);
    redirect('admin/salaries.php');
}

$teachers = $pdo->query("
    SELECT t.id, u.full_name FROM teachers t JOIN users u ON u.id = t.user_id WHERE u.is_active = 1 ORDER BY u.full_name
")->fetchAll();

// جستجو: بر اساس نام معلم یا عنوان دوره (مثلاً «بهمن ۱۴۰۳»)
$salariesQ = trim($_GET['sq'] ?? '');
if ($salariesQ !== '') {
    $stmt = $pdo->prepare("
        SELECT sp.*, u.full_name AS teacher_name
        FROM teacher_salary_payments sp
        JOIN teachers t ON t.id = sp.teacher_id
        JOIN users u ON u.id = t.user_id
        WHERE sp.deleted_at IS NULL AND (u.full_name LIKE ? OR sp.period_label LIKE ?)
        ORDER BY sp.pay_date DESC
    ");
    $qLike = "%$salariesQ%";
    $stmt->execute([$qLike, $qLike]);
    $payments = $stmt->fetchAll();
} else {
    $payments = $pdo->query("
        SELECT sp.*, u.full_name AS teacher_name
        FROM teacher_salary_payments sp
        JOIN teachers t ON t.id = sp.teacher_id
        JOIN users u ON u.id = t.user_id
        WHERE sp.deleted_at IS NULL
        ORDER BY sp.pay_date DESC
    ")->fetchAll();
}
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" class="<?= html_theme_class() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>حقوق معلمان | <?= e($appName) ?></title>
    <link rel="manifest" href="<?= BASE_URL ?>/manifest.php">
    <meta name="theme-color" content="#18181b">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <link rel="apple-touch-icon" href="<?= BASE_URL ?>/assets/images/icon-192.png">
    <link href="../assets/css/style.css" rel="stylesheet">
    <link href="../assets/css/admin-desktop-scale.css?v=<?= (int)filemtime(__DIR__ . '/../assets/css/admin-desktop-scale.css') ?>" rel="stylesheet">
    <script src="../assets/js/tailwind.js"></script>
    <script>tailwind.config = { darkMode: 'class' };</script>
</head>
<body class="bg-zinc-100 dark:bg-zinc-950">
    <div class="max-w-md mx-auto min-h-screen bg-white dark:bg-zinc-900 pb-10">

        <header class="bg-zinc-900 dark:bg-zinc-950 px-5 pt-12 pb-5 flex items-center gap-3 sticky top-0 z-10">
            <a href="tuitions.php" class="text-zinc-400">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
            </a>
            <h1 class="text-white text-base font-medium flex-1">حقوق و دستمزد معلمان</h1>
        </header>

        <?php if ($flash): ?>
        <div class="mx-5 mt-4 bg-green-50 dark:bg-green-900/20 text-green-600 dark:text-green-400 text-xs rounded-xl px-4 py-3"><?= e($flash) ?></div>
        <?php endif; ?>
        <?php if ($errors): ?>
        <div class="mx-5 mt-4 bg-red-50 dark:bg-red-900/20 text-red-600 dark:text-red-400 text-xs rounded-xl px-4 py-3"><?= e(implode(' ', $errors)) ?></div>
        <?php endif; ?>

        <div class="px-5 pt-5">
            <h2 class="text-xs font-medium text-zinc-500 dark:text-zinc-400 mb-3">ثبت پرداخت حقوق</h2>
            <form method="POST" class="bg-white dark:bg-zinc-800 rounded-2xl border border-zinc-200 dark:border-zinc-700 p-4 space-y-3 mb-6">
                <input type="hidden" name="action" value="save_salary">
                <div>
                    <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">معلم</label>
                    <select name="teacher_id" required class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                        <option value="">انتخاب کنید</option>
                        <?php foreach ($teachers as $t): ?>
                        <option value="<?= (int)$t['id'] ?>"><?= e($t['full_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">دوره (مثلاً «بهمن ۱۴۰۳»)</label>
                    <input type="text" name="period_label" required
                        class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                </div>
                <div>
                    <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">مبلغ (تومان)</label>
                    <input type="number" name="amount" min="1000" required dir="ltr"
                        class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                </div>
                <div>
                    <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">تاریخ پرداخت</label>
                    <input type="date" name="pay_date" required value="<?= date('Y-m-d') ?>" dir="ltr"
                        class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                </div>
                <div>
                    <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">یادداشت (اختیاری)</label>
                    <input type="text" name="notes"
                        class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                </div>
                <button type="submit" class="w-full bg-zinc-900 dark:bg-white text-white dark:text-zinc-900 rounded-xl py-2.5 text-sm font-medium">ثبت پرداخت</button>
            </form>

            <h2 class="text-xs font-medium text-zinc-500 dark:text-zinc-400 mb-3"><?= $salariesQ !== '' ? 'نتایج جستجو' : 'سوابق پرداخت' ?> (<?= count($payments) ?>)</h2>
            <form method="GET" class="relative mb-3">
                <input type="text" name="sq" value="<?= e($salariesQ) ?>" placeholder="جستجو بر اساس نام معلم یا دوره..."
                    class="w-full bg-zinc-100 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl pr-10 pl-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                <svg class="w-4 h-4 text-zinc-400 absolute right-3 top-1/2 -translate-y-1/2" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/></svg>
            </form>
            <?php if (!$payments): ?>
            <div class="bg-zinc-50 dark:bg-zinc-800 rounded-xl px-4 py-6 text-center text-xs text-zinc-400"><?= $salariesQ !== '' ? 'موردی با این جستجو یافت نشد.' : 'هنوز پرداختی ثبت نشده است.' ?></div>
            <?php endif; ?>
            <div class="space-y-2">
                <?php foreach ($payments as $p): ?>
                <div class="bg-white dark:bg-zinc-800 rounded-xl border border-zinc-200 dark:border-zinc-700 border-r-4 border-r-fuchsia-500 p-3.5">
                    <div class="flex items-center justify-between">
                        <div>
                            <p class="text-sm text-zinc-900 dark:text-white"><?= e($p['teacher_name']) ?></p>
                            <span class="text-[10px] font-medium px-2 py-0.5 rounded-full inline-block mt-1 bg-fuchsia-50 dark:bg-fuchsia-900/20 text-fuchsia-600 dark:text-fuchsia-400"><?= e($p['period_label']) ?></span>
                            <p class="text-[10px] text-zinc-400 mt-1"><?= gregorianToJalali($p['pay_date']) ?></p>
                        </div>
                        <p class="text-sm font-bold text-zinc-900 dark:text-white" dir="ltr"><?= number_format((int)$p['amount']) ?> ت</p>
                    </div>
                    <?php if ($p['notes']): ?><p class="text-[11px] text-zinc-400 mt-1"><?= e($p['notes']) ?></p><?php endif; ?>
                    <a href="?delete=<?= (int)$p['id'] ?>" onclick="return confirm('این رکورد پرداخت حذف شود؟');" class="text-red-500 text-[11px] mt-2 inline-block">حذف</a>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
    <?= theme_toggle_script() ?>
    <script src="../assets/js/date-picker.js?v=1.5"></script>
</body>
</html>
