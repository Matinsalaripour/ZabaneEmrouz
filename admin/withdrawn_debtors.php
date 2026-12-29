<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/student_avatar.php';
require_role(['admin', 'secretary']);
require_once __DIR__ . '/../includes/Accounting.php';

$settings = get_settings();
$appName  = $settings['app_name'] ?? 'آموزشگاه زبان';
$user     = current_user();
$acc      = new Accounting($pdo);
$canManage = !is_secretary();

$flash = ''; $errors = [];

// =====================================================
// حذف کامل و دائمی یک دانش‌آموز ترک‌تحصیل‌کرده، فقط پس از تسویه‌ی کامل
// بدهی. طبق الزام کسب‌وکار: عملی دستی و فقط با تایید صریح مدیر.
// =====================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'permanent_delete') {
    if (!$canManage) { redirect('admin/withdrawn_debtors.php'); }
    $studentId = (int)($_POST['student_id'] ?? 0);
    try {
        $acc->permanentlyDeleteStudent($studentId, $user['id']);
        $flash = 'دانش‌آموز به‌طور کامل و دائمی حذف شد.';
    } catch (Throwable $e) {
        $errors[] = $e->getMessage();
    }
}

// =====================================================
// ارسال پیامک یادآوری بدهی برای یک دانش‌آموز انصرافی مشخص — فقط پس از تایید مدیر
// =====================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'send_debt_sms') {
    if (!$canManage) { redirect('admin/withdrawn_debtors.php'); }
    $sid = (int)($_POST['student_id'] ?? 0);
    if ($sid > 0) {
        $acc->sendWithdrawnDebtNotification($sid, $user['id']);
        $flash = 'پیامک بدهی برای این دانش‌آموز ارسال شد.';
    }
}

$q = trim($_GET['q'] ?? '');
$debtors = $acc->getWithdrawnDebtors($q);

// آخرین تاریخ ارسال پیامک بدهیِ انصرافی برای هر دانش‌آموز از این لیست
$lastDebtSmsMap = [];
$debtorIds = array_column($debtors, 'id');
if ($debtorIds) {
    $placeholders = implode(',', array_fill(0, count($debtorIds), '?'));
    $lastSmsStmt = $pdo->prepare("
        SELECT student_id, MAX(created_at) AS last_sent
        FROM sms_logs
        WHERE type = 'withdrawn_debt' AND student_id IN ($placeholders)
        GROUP BY student_id
    ");
    $lastSmsStmt->execute($debtorIds);
    $lastDebtSmsMap = $lastSmsStmt->fetchAll(PDO::FETCH_KEY_PAIR);
}
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" class="<?= html_theme_class() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>بدهکاران انصرافی | <?= e($appName) ?></title>
    <link rel="manifest" href="<?= BASE_URL ?>/manifest.php">
    <meta name="theme-color" content="#18181b">
    <link href="../assets/css/style.css" rel="stylesheet">
    <link href="../assets/css/admin-desktop-scale.css?v=<?= (int)filemtime(__DIR__ . '/../assets/css/admin-desktop-scale.css') ?>" rel="stylesheet">
    <script src="../assets/js/tailwind.js"></script>
    <script>tailwind.config = { darkMode: 'class' };</script>
</head>
<body class="bg-zinc-100 dark:bg-zinc-950">
    <div class="max-w-md mx-auto min-h-screen bg-white dark:bg-zinc-900 pb-10">

        <header class="bg-zinc-900 dark:bg-zinc-950 px-5 pt-12 pb-5 flex items-center gap-3 sticky top-0 z-10">
            <a href="students.php" class="text-zinc-400">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
            </a>
            <h1 class="text-white text-base font-medium flex-1">بدهکاران انصرافی</h1>
        </header>

        <div class="px-5 pt-4">
            <form method="GET" class="relative">
                <input type="text" name="q" value="<?= e($q) ?>" placeholder="جستجوی نام یا کد ملی..."
                    class="w-full bg-zinc-100 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl pr-10 pl-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                <svg class="w-4 h-4 text-zinc-400 absolute right-3 top-1/2 -translate-y-1/2" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/></svg>
            </form>
        </div>

        <?php if ($flash): ?>
        <div class="mx-5 mt-4 bg-green-50 dark:bg-green-900/20 text-green-600 dark:text-green-400 text-xs rounded-xl px-4 py-3"><?= e($flash) ?></div>
        <?php endif; ?>
        <?php if ($errors): ?>
        <div class="mx-5 mt-4 bg-red-50 dark:bg-red-900/20 text-red-600 dark:text-red-400 text-xs rounded-xl px-4 py-3"><?= e(implode(' ', $errors)) ?></div>
        <?php endif; ?>

        <p class="px-5 pt-4 text-xs text-zinc-500 dark:text-zinc-400 leading-6">
            دانش‌آموزانی که وضعیت «ترک تحصیل» دارند و هنوز مانده‌حساب بدهکار دارند، اینجا نمایش داده می‌شوند. پس از دریافت کامل شهریه، می‌توانید دانش‌آموز را به‌طور کامل حذف کنید.
        </p>

        <div class="px-5 pt-4 space-y-3">
            <?php if (!$debtors): ?>
            <div class="bg-zinc-50 dark:bg-zinc-800 rounded-xl px-4 py-8 text-center text-xs text-zinc-400">هیچ بدهکار انصرافی‌ای یافت نشد.</div>
            <?php endif; ?>

            <?php foreach ($debtors as $s): ?>
            <div class="bg-white dark:bg-zinc-800 rounded-2xl border border-zinc-200 dark:border-zinc-700 p-4">
                <div class="flex items-center justify-between mb-2">
                    <h3 class="text-sm font-medium text-zinc-900 dark:text-white"><?= student_identity_html($s['avatar'] ?? null, $s['full_name'], 'sm') ?></h3>
                    <span class="text-sm font-bold text-red-500" dir="ltr"><?= number_format($s['balance']) ?> ت</span>
                </div>

                <!-- اطلاعات تماس دانش‌آموز و والدین -->
                <div class="bg-zinc-50 dark:bg-zinc-900 rounded-xl p-3 space-y-1 text-[11px] text-zinc-500 dark:text-zinc-400">
                    <?php if ($s['national_code']): ?><p>کد ملی: <span dir="ltr"><?= e($s['national_code']) ?></span></p><?php endif; ?>
                    <?php if ($s['phone']): ?><p>موبایل دانش‌آموز: <span dir="ltr"><?= e($s['phone']) ?></span></p><?php endif; ?>
                    <?php if (!empty($s['parents'])): foreach ($s['parents'] as $p): ?>
                        <p class="pt-1 border-t border-zinc-200 dark:border-zinc-700 mt-1">ولی: <?= e($p['full_name']) ?></p>
                        <?php if ($p['father_phone']): ?><p>پدر: <span dir="ltr"><?= e($p['father_phone']) ?></span></p><?php endif; ?>
                        <?php if ($p['mother_phone']): ?><p>مادر: <span dir="ltr"><?= e($p['mother_phone']) ?></span></p><?php endif; ?>
                    <?php endforeach; else: ?>
                        <p class="text-zinc-400 pt-1">اطلاعات ولی ثبت نشده است.</p>
                    <?php endif; ?>
                </div>

                <p class="text-[10px] text-zinc-400 mt-2">
                    آخرین پیامک بدهی:
                    <?php if (!empty($lastDebtSmsMap[$s['id']])): ?>
                        <span class="text-zinc-700 dark:text-zinc-300"><?= e(gregorianToJalali($lastDebtSmsMap[$s['id']], true)) ?></span>
                    <?php else: ?>
                        <span class="text-zinc-400">هنوز ارسال نشده</span>
                    <?php endif; ?>
                </p>

                <div class="flex items-center gap-3 mt-3">
                    <a href="../parent/statement.php?admin_view_student=<?= (int)$s['id'] ?>" class="text-blue-500 text-xs underline">مشاهده صورتحساب کامل</a>
                    <a href="accounting_search.php?student_id=<?= (int)$s['id'] ?>" class="text-blue-500 text-xs underline">ثبت پرداخت</a>
                    <?php if ($canManage): ?>
                    <form method="POST" class="inline" onsubmit="return confirm('ارسال پیامک بدهی برای «<?= e($s['full_name']) ?>»؟');">
                        <input type="hidden" name="action" value="send_debt_sms">
                        <input type="hidden" name="student_id" value="<?= (int)$s['id'] ?>">
                        <button type="submit" class="text-red-500 text-xs underline">ارسال پیامک بدهی</button>
                    </form>
                    <?php endif; ?>
                </div>
                <p class="text-[10px] text-amber-500 mt-2">این دانش‌آموز هنوز بدهی تسویه‌نشده دارد؛ پس از دریافت کامل شهریه، خودکار از این لیست خارج می‌شود و امکان حذف کامل آن در تب «ترک تحصیل» صفحه‌ی دانش‌آموزان فراهم می‌شود.</p>
            </div>
            <?php endforeach; ?>
        </div>

        <?php
        // دانش‌آموزان ترک‌تحصیل‌کرده‌ای که بدهی‌شان صفر شده (تسویه‌شده) —
        // این‌ها دیگر «بدهکار» نیستند، پس در getWithdrawnDebtors نمی‌آیند،
        // اما طبق الزام کسب‌وکار («بعد از دریافت شهریه، بتوانیم حذف کنیم»)
        // اینجا با دکمه‌ی حذف کامل نمایش داده می‌شوند.
        $settledStmt = $pdo->query("SELECT * FROM students WHERE is_active = 0 ORDER BY full_name");
        $settledWithdrawn = [];
        foreach ($settledStmt->fetchAll() as $s2) {
            if ($acc->getStudentBalance((int)$s2['id']) <= 0) {
                $settledWithdrawn[] = $s2;
            }
        }
        ?>
        <?php if ($settledWithdrawn): ?>
        <div class="px-5 pt-8">
            <h2 class="text-xs font-medium text-zinc-500 dark:text-zinc-400 mb-3">تسویه‌شده — آماده‌ی حذف کامل</h2>
            <div class="space-y-3">
                <?php foreach ($settledWithdrawn as $s): ?>
                <div class="bg-white dark:bg-zinc-800 rounded-2xl border border-zinc-200 dark:border-zinc-700 p-4">
                    <div class="flex items-center justify-between mb-2">
                        <h3 class="text-sm font-medium text-zinc-900 dark:text-white"><?= student_identity_html($s['avatar'] ?? null, $s['full_name'], 'sm') ?></h3>
                        <span class="text-[10px] font-medium px-2 py-0.5 rounded-full bg-green-50 dark:bg-green-900/20 text-green-600 dark:text-green-400">تسویه‌شده</span>
                    </div>
                    <?php if ($canManage): ?>
                    <form method="POST" onsubmit="return confirm('این دانش‌آموز به‌طور کامل و دائمی حذف شود؟ این عمل قابل بازگشت نیست.');">
                        <input type="hidden" name="action" value="permanent_delete">
                        <input type="hidden" name="student_id" value="<?= (int)$s['id'] ?>">
                        <button type="submit" class="w-full bg-red-50 dark:bg-red-900/20 text-red-500 rounded-lg py-2 text-xs font-medium">
                            حذف کامل و دائمی
                        </button>
                    </form>
                    <?php endif; ?>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>
    </div>
    <?= theme_toggle_script() ?>
</body>
</html>
