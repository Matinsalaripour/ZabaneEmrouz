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
// تنظیم آستانه‌ی سراسری «بدهی بالا» — فقط مدیر
// =====================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_threshold') {
    if (!$canManage) { redirect('admin/high_balance_debtors.php'); }
    $newThreshold = trim($_POST['threshold'] ?? '');
    if ($newThreshold === '') {
        $pdo->prepare("UPDATE app_settings SET high_balance_threshold = NULL WHERE id = (SELECT id FROM (SELECT id FROM app_settings ORDER BY id DESC LIMIT 1) t)")->execute();
        $flash = 'آستانه‌ی هشدار بدهی بالا غیرفعال شد.';
    } elseif (!ctype_digit($newThreshold) || (int)$newThreshold <= 0) {
        $errors[] = 'آستانه باید یک عدد صحیح مثبت باشد.';
    } else {
        $pdo->prepare("UPDATE app_settings SET high_balance_threshold = ? WHERE id = (SELECT id FROM (SELECT id FROM app_settings ORDER BY id DESC LIMIT 1) t)")->execute([(int)$newThreshold]);
        $flash = 'آستانه‌ی هشدار بدهی بالا روی ' . number_format((int)$newThreshold) . ' تومان تنظیم شد.';
    }
    clear_settings_cache();
    $settings = get_settings();
}

// =====================================================
// ارسال پیامک بدهی برای یک دانش‌آموز مشخص — فقط پس از تایید مدیر
// =====================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'send_debt_sms') {
    if (!$canManage) { redirect('admin/high_balance_debtors.php'); }
    $sid = (int)($_POST['student_id'] ?? 0);
    if ($sid > 0) {
        $acc->sendHighDebtNotification($sid, $user['id']);
        $flash = 'پیامک بدهی برای این دانش‌آموز ارسال شد.';
    }
}

$threshold = isset($settings['high_balance_threshold']) && $settings['high_balance_threshold'] !== null
    ? (int)$settings['high_balance_threshold'] : null;
$debtors = $acc->getHighBalanceDebtors($threshold);

// =====================================================
// آخرین تاریخ ارسال پیامک بدهی برای هر دانش‌آموز از این لیست
// (فقط پیامک‌های نوع high_debt — یعنی همان‌هایی که از همین صفحه
// ارسال شده‌اند، نه سایر انواع پیامک مثل غیبت یا تایید پرداخت)
// =====================================================
$lastDebtSmsMap = [];
$debtorIds = array_column($debtors, 'id');
if ($debtorIds) {
    $placeholders = implode(',', array_fill(0, count($debtorIds), '?'));
    $lastSmsStmt = $pdo->prepare("
        SELECT student_id, MAX(created_at) AS last_sent
        FROM sms_logs
        WHERE type = 'high_debt' AND student_id IN ($placeholders)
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
    <title>بدهکاران با بدهی بالا | <?= e($appName) ?></title>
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
            <h1 class="text-white text-base font-medium flex-1">بدهکاران با بدهی بالا</h1>
        </header>

        <?php if ($flash): ?>
        <div class="mx-5 mt-4 bg-green-50 dark:bg-green-900/20 text-green-600 dark:text-green-400 text-xs rounded-xl px-4 py-3"><?= e($flash) ?></div>
        <?php endif; ?>
        <?php if ($errors): ?>
        <div class="mx-5 mt-4 bg-red-50 dark:bg-red-900/20 text-red-600 dark:text-red-400 text-xs rounded-xl px-4 py-3"><?= e(implode(' ', $errors)) ?></div>
        <?php endif; ?>

        <?php if ($canManage): ?>
        <div class="px-5 pt-5">
            <h2 class="text-xs font-medium text-zinc-500 dark:text-zinc-400 mb-2">آستانه‌ی هشدار (تومان)</h2>
            <form method="POST" class="flex items-center gap-2">
                <input type="hidden" name="action" value="save_threshold">
                <input type="number" name="threshold" min="1" step="1000" dir="ltr" value="<?= $threshold ? (int)$threshold : '' ?>" placeholder="مثلاً 10000000 (خالی = غیرفعال)"
                    class="flex-1 bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                <button type="submit" class="bg-zinc-900 dark:bg-white text-white dark:text-zinc-900 rounded-xl px-4 py-2.5 text-sm font-medium shrink-0">ذخیره</button>
            </form>
            <p class="text-[10px] text-zinc-400 mt-2 leading-5">
                وقتی مانده‌حساب (شهریه کل باقیمانده) یک دانش‌آموز از این مبلغ بیشتر شود، نام و اطلاعات تماس او در لیست زیر نمایش داده می‌شود.
            </p>
        </div>
        <?php endif; ?>

        <div class="px-5 pt-6">
            <h2 class="text-xs font-medium text-zinc-500 dark:text-zinc-400 mb-3">
                دانش‌آموزان بدهکار (<?= count($debtors) ?>)
            </h2>

            <?php if ($threshold && $debtors): ?>
            <div class="relative mb-3">
                <input type="text" id="debtorSearchBox" placeholder="جستجوی نام دانش‌آموز..." autocomplete="off"
                    class="w-full bg-zinc-100 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl pr-10 pl-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                <svg class="w-4 h-4 text-zinc-400 absolute right-3 top-1/2 -translate-y-1/2" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/></svg>
            </div>
            <p id="debtorNoResults" class="hidden bg-zinc-50 dark:bg-zinc-800 rounded-xl px-4 py-8 text-center text-xs text-zinc-400 mb-3">موردی با این جستجو یافت نشد.</p>
            <?php endif; ?>

            <?php if (!$threshold): ?>
            <div class="bg-zinc-50 dark:bg-zinc-800 rounded-xl px-4 py-8 text-center text-xs text-zinc-400">
                آستانه‌ی هشدار هنوز تنظیم نشده است.
            </div>
            <?php elseif (!$debtors): ?>
            <div class="bg-zinc-50 dark:bg-zinc-800 rounded-xl px-4 py-8 text-center text-xs text-zinc-400">
                در حال حاضر هیچ دانش‌آموزی بدهی بالای <?= number_format($threshold) ?> تومان ندارد.
            </div>
            <?php endif; ?>

            <div class="space-y-3" id="debtorList">
                <?php foreach ($debtors as $s): ?>
                <div class="bg-white dark:bg-zinc-800 rounded-2xl border border-zinc-200 dark:border-zinc-700 p-4 debtor-card" data-name="<?= e(mb_strtolower($s['full_name'])) ?>">
                    <div class="flex items-center justify-between mb-2">
                        <h3 class="text-sm font-medium text-zinc-900 dark:text-white"><?= student_identity_html($s['avatar'] ?? null, $s['full_name'], 'sm') ?></h3>
                        <span class="text-sm font-bold text-red-500" dir="ltr"><?= number_format($s['balance']) ?> ت</span>
                    </div>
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
                        <p class="pt-1 border-t border-zinc-200 dark:border-zinc-700 mt-1">
                            آخرین پیامک بدهی:
                            <?php if (!empty($lastDebtSmsMap[$s['id']])): ?>
                                <span class="text-zinc-700 dark:text-zinc-300"><?= e(gregorianToJalali($lastDebtSmsMap[$s['id']], true)) ?></span>
                            <?php else: ?>
                                <span class="text-zinc-400">هنوز ارسال نشده</span>
                            <?php endif; ?>
                        </p>
                    </div>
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
                </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
    <?= theme_toggle_script() ?>
    <script>
        // فیلتر لحظه‌ای لیست بدهکاران بر اساس نام (بدون رفرش صفحه)
        var debtorSearchBox = document.getElementById('debtorSearchBox');
        if (debtorSearchBox) {
            debtorSearchBox.addEventListener('input', function () {
                var q = this.value.trim().toLowerCase();
                var cards = document.querySelectorAll('#debtorList .debtor-card');
                var visibleCount = 0;
                cards.forEach(function (card) {
                    var match = card.getAttribute('data-name').indexOf(q) !== -1;
                    card.classList.toggle('hidden', !match);
                    if (match) visibleCount++;
                });
                var noResults = document.getElementById('debtorNoResults');
                if (noResults) noResults.classList.toggle('hidden', visibleCount !== 0 || cards.length === 0);
            });
        }
    </script>
</body>
</html>
