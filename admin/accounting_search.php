<?php
require_once __DIR__ . '/../config.php';
require_role(['admin', 'secretary']);
require_once __DIR__ . '/../includes/Accounting.php';
require_once __DIR__ . '/../includes/student_avatar.php';

$settings = get_settings();
$appName  = $settings['app_name'] ?? 'آموزشگاه زبان';
$user     = current_user();
$acc      = new Accounting($pdo);
// طبق تصمیم کسب‌وکار (بدون تغییر): فقط مدیر می‌تواند پرداخت ثبت کند؛
// منشی همچنان فقط دسترسی خواندنی به اطلاعات مالی دارد، حتی از همین صفحه.
$canManage = $user['role'] === 'admin';

$flash = ''; $errors = [];

$methodLabels = ['cash' => 'نقدی', 'pos' => 'کارت‌خوان (POS)', 'manager_bank_card' => 'کارت بانکی مدیر', 'online_gateway' => 'پرداخت آنلاین'];
// این یکی فقط برای *نمایش* تاریخچه استفاده می‌شود (نه برای فرم ثبت پرداخت
// دستی بالا) — چون اصلاح دستی مبلغ پرداختی باید فقط از دکمه‌ی اختصاصی
// «اصلاح مبلغ پرداختی» در charges.php/tuition_edit.php انجام شود.
$methodLabelsDisplay = $methodLabels + ['manual_adjustment' => 'اصلاح دستی مدیریت'];

// =====================================================
// ثبت پرداخت روی «کل بدهی» دانش‌آموز — طبق تصمیم کسب‌وکار (به‌روزشده):
// مدیر دیگر ردیف مقصد پرداخت را دستی انتخاب نمی‌کند. یک جعبه‌ی واحد در
// بالای پروفایل مالی، کل بدهی دانش‌آموز را نشان می‌دهد و مدیر هر مبلغی
// دلخواه (کمتر، برابر، یا بیشتر از کل بدهی) در آن ثبت می‌کند. سیستم
// خودش این مبلغ را به‌ترتیب از قدیمی‌ترین بدهی باز روی ردیف‌ها اعمال
// می‌کند (Accounting::payTowardBalance). این تنها راه ثبت پرداخت دستی
// در این صفحه است.
// =====================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'pay_toward_balance') {
    if (!$canManage) { redirect('admin/accounting_search.php'); }

    $studentId = (int)($_POST['student_id'] ?? 0);
    $amount    = (int)($_POST['amount'] ?? 0);
    $method    = $_POST['method'] ?? 'cash';
    $notes     = trim($_POST['notes'] ?? '');
    // نکته: فیلد تاریخ (paid_at_date) توسط اسکریپت date-picker.js به‌صورت
    // خودکار با یک تقویم شمسی جایگزین می‌شود، اما مقدار واقعی که فرم
    // ارسال می‌کند همچنان میلادی (Y-m-d) است.
    $paidAtDate = trim($_POST['paid_at_date'] ?? '');
    $paidAtTime = trim($_POST['paid_at_time'] ?? '') ?: '00:00';
    $paidAt = null;
    if ($paidAtDate !== '') {
        $ts = strtotime("{$paidAtDate} {$paidAtTime}");
        if ($ts !== false) {
            $paidAt = date('Y-m-d H:i:s', $ts);
        } else {
            $errors[] = 'تاریخ و ساعت پرداخت نامعتبر است.';
        }
    }

    if (!array_key_exists($method, $methodLabels)) {
        $errors[] = 'روش پرداخت نامعتبر است.';
    }
    if ($amount <= 0) {
        $errors[] = 'مبلغ پرداختی باید بزرگ‌تر از صفر باشد.';
    }
    if ($studentId <= 0) {
        $errors[] = 'دانش‌آموز نامعتبر است.';
    }

    if (!$errors) {
        try {
            $result = $acc->payTowardBalance($studentId, $amount, $method, $user['id'], $notes ?: null, $paidAt);
            if ($result['overpayment_credit'] > 0) {
                $flash = 'پرداخت ثبت شد. کل بدهی تسویه شد و مبلغ ' . number_format($result['overpayment_credit']) . ' تومان به‌عنوان اعتبار (بستانکاری) ثبت شد.';
            } else {
                $flash = 'پرداخت با موفقیت ثبت شد.';
            }
        } catch (Throwable $e) {
            $errors[] = 'خطا در ثبت پرداخت: ' . $e->getMessage();
        }
    }
    // بعد از ثبت (موفق یا ناموفق)، در همان صفحه‌ی پروفایل همین دانش‌آموز بمان
    $_GET['student_id'] = $studentId;
}

// =====================================================
// حذف کامل یک «پرداخت» — طبق الزام کسب‌وکار: بخش پرداختی‌ها در پنل
// مدیر باید قابل حذف باشد. حذف یک پرداخت، اثرش را از روی قسط شهریه یا
// هزینه‌ی جانبی مربوطه برمی‌گردارد (بدهی دوباره باز می‌شود) و کاملاً از
// جدول payments پاک می‌شود. اگر این پرداخت پشت‌صحنه روی چند ردیف بدهی
// اعمال شده بود (یک «پرداخت» با چند ردیف داخلی)، همه‌ی آن ردیف‌ها با هم
// حذف می‌شوند — چون در پنل هم به‌صورت یک ردیف واحد نمایش داده می‌شوند.
// فقط مدیر (نه منشی) و فقط با تایید صریح.
// =====================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_payment') {
    if (!$canManage) { redirect('admin/accounting_search.php'); }
    $paymentId = (int)($_POST['payment_id'] ?? 0);
    $reason    = trim($_POST['reason'] ?? '');
    $backStudentId = (int)($_POST['student_id'] ?? 0);

    try {
        $result = $acc->deletePaymentBatch($paymentId, $reason ?: null, $user['id']);
        $flash = 'پرداخت به مبلغ ' . number_format($result['total_amount']) . ' تومان با موفقیت حذف شد و بدهی مربوطه دوباره باز شد.';
    } catch (Throwable $e) {
        $errors[] = 'خطا در حذف پرداخت: ' . $e->getMessage();
    }

    if ($backStudentId > 0) { $_GET['student_id'] = $backStudentId; }
}

// =====================================================
// ویرایش مانده‌ی اعتباری (بستانکاری) دانش‌آموز — طبق الزام کسب‌وکار:
// «بستانکاری باید در پنل مدیر قابل ویرایش و حذف باشد». فقط مدیر.
// =====================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'adjust_credit_balance') {
    if (!$canManage) { redirect('admin/accounting_search.php'); }
    $studentId  = (int)($_POST['student_id'] ?? 0);
    $newBalance = (int)($_POST['new_balance'] ?? -1);
    $reason     = trim($_POST['reason'] ?? '');

    if ($studentId <= 0) {
        $errors[] = 'دانش‌آموز نامعتبر است.';
    } elseif ($newBalance < 0) {
        $errors[] = 'مانده‌ی اعتباری نمی‌تواند منفی باشد.';
    } else {
        try {
            $acc->adjustStudentCreditBalance($studentId, $newBalance, $reason ?: null, $user['id']);
            $flash = 'مانده‌ی اعتباری (بستانکاری) با موفقیت ویرایش شد.';
        } catch (Throwable $e) {
            $errors[] = 'خطا در ویرایش مانده‌ی اعتباری: ' . $e->getMessage();
        }
    }
    if ($studentId > 0) { $_GET['student_id'] = $studentId; }
}

// =====================================================
// حذف کامل مانده‌ی اعتباری (بستانکاری) دانش‌آموز — صفر کردن آن. فقط مدیر.
// =====================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'remove_credit_balance') {
    if (!$canManage) { redirect('admin/accounting_search.php'); }
    $studentId = (int)($_POST['student_id'] ?? 0);
    $reason    = trim($_POST['reason'] ?? '');

    if ($studentId <= 0) {
        $errors[] = 'دانش‌آموز نامعتبر است.';
    } else {
        try {
            $removed = $acc->removeStudentCreditBalance($studentId, $reason ?: null, $user['id']);
            $flash = 'مانده‌ی اعتباری (بستانکاری) به مبلغ ' . number_format($removed) . ' تومان حذف شد.';
        } catch (Throwable $e) {
            $errors[] = 'خطا در حذف مانده‌ی اعتباری: ' . $e->getMessage();
        }
    }
    if ($studentId > 0) { $_GET['student_id'] = $studentId; }
}

$q = trim($_GET['q'] ?? '');
$selectedStudentId = (int)($_GET['student_id'] ?? 0);
$results = [];
$profile = null;

if ($selectedStudentId > 0) {
    $profile = $acc->getStudentFinancialProfile($selectedStudentId);
    if (!$profile) {
        $errors[] = 'دانش‌آموز یافت نشد.';
        $selectedStudentId = 0;
    }
} elseif ($q !== '') {
    $stmt = $pdo->prepare("
        SELECT DISTINCT s.*
        FROM students s
        LEFT JOIN student_parent sp ON sp.student_id = s.id
        LEFT JOIN users u ON u.id = sp.parent_user_id
        LEFT JOIN class_students cs ON cs.student_id = s.id AND cs.is_active = 1
        LEFT JOIN classes c ON c.id = cs.class_id
        WHERE s.full_name LIKE ?
           OR s.national_code LIKE ?
           OR u.father_phone LIKE ?
           OR u.mother_phone LIKE ?
           OR c.name LIKE ?
        ORDER BY s.full_name
        LIMIT 30
    ");
    $like = "%$q%";
    $stmt->execute([$like, $like, $like, $like, $like]);
    $students = $stmt->fetchAll();

    foreach ($students as $s) {
        // خلاصه‌ی مالی «کارتی» (یک کارت به‌ازای هر شهریه) را می‌خوانیم تا در
        // نتیجه‌ی جستجو معلوم باشد این دانش‌آموز چند رکورد شهریه‌ی فعال دارد
        // و مانده‌ی کل چقدر است.
        $cardsData = $acc->getStudentTuitionCards((int)$s['id']);
        $s['cards_data'] = $cardsData;
        $s['balance'] = $cardsData['total_balance'];
        $results[] = $s;
    }
}
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" class="<?= html_theme_class() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>جستجوی حسابداری | <?= e($appName) ?></title>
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
            <a href="<?= $selectedStudentId ? 'accounting_search.php' : 'tuitions.php' ?>" class="text-zinc-400">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
            </a>
            <h1 class="text-white text-base font-medium flex-1"><?= $selectedStudentId ? 'پروفایل مالی دانش‌آموز' : 'جستجوی حسابداری' ?></h1>
        </header>

        <?php if ($flash): ?>
        <div class="mx-5 mt-4 bg-green-50 dark:bg-green-900/20 text-green-600 dark:text-green-400 text-xs rounded-xl px-4 py-3"><?= e($flash) ?></div>
        <?php endif; ?>
        <?php if ($errors): ?>
        <div class="mx-5 mt-4 bg-red-50 dark:bg-red-900/20 text-red-600 dark:text-red-400 text-xs rounded-xl px-4 py-3"><?= e(implode(' ', $errors)) ?></div>
        <?php endif; ?>

        <?php if (!$selectedStudentId): ?>
        <!-- ==================== حالت جستجو ==================== -->
        <div class="px-5 pt-5">
            <form method="GET" class="relative mb-4">
                <input type="text" name="q" value="<?= e($q) ?>" placeholder="نام دانش‌آموز، کلاس، شماره موبایل والد یا کد ملی..."
                    class="w-full bg-zinc-100 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl pr-10 pl-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                <svg class="w-4 h-4 text-zinc-400 absolute right-3 top-1/2 -translate-y-1/2" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/></svg>
            </form>

            <?php if ($q && !$results): ?>
            <div class="bg-zinc-50 dark:bg-zinc-800 rounded-xl px-4 py-6 text-center text-xs text-zinc-400">موردی یافت نشد.</div>
            <?php endif; ?>

            <div class="space-y-2">
                <?php foreach ($results as $r): $cd = $r['cards_data']; $cardCount = count($cd['cards']); ?>
                <a href="accounting_search.php?student_id=<?= (int)$r['id'] ?>" class="block bg-white dark:bg-zinc-800 rounded-xl border border-zinc-200 dark:border-zinc-700 p-3.5">
                    <div class="flex items-center justify-between mb-2">
                        <div>
                            <p class="text-sm text-zinc-900 dark:text-white"><?= student_identity_html($r['avatar'] ?? null, $r['full_name'], 'sm') ?></p>
                            <p class="text-[11px] text-zinc-500 dark:text-zinc-400">
                                <?= e($r['national_code'] ?: '—') ?>
                                <?php if (!$r['is_active']): ?><span class="text-amber-500">· انصرافی</span><?php endif; ?>
                            </p>
                        </div>
                        <p class="text-sm font-bold <?= (int)$r['balance'] > 0 ? 'text-red-500' : 'text-green-500' ?>" dir="ltr">
                            <?= number_format((int)$r['balance']) ?> ت
                        </p>
                    </div>
                    <?php if ($cardCount > 0): ?>
                    <div class="flex flex-wrap gap-1.5">
                        <?php foreach ($cd['cards'] as $card): ?>
                        <span class="text-[10px] px-2 py-1 rounded-lg bg-zinc-50 dark:bg-zinc-900 text-zinc-600 dark:text-zinc-300">
                            <?= e($card['title']) ?>
                            <span class="<?= $card['payment_status'] === 'paid' ? 'text-green-500' : ($card['payment_status'] === 'partial' ? 'text-amber-500' : 'text-red-500') ?>">
                                · <?= $card['payment_status'] === 'paid' ? 'تسویه' : ($card['payment_status'] === 'partial' ? 'جزئی' : 'مانده‌دار') ?>
                            </span>
                        </span>
                        <?php endforeach; ?>
                        <?php if ($cd['other_charges']['items']): ?>
                        <span class="text-[10px] px-2 py-1 rounded-lg bg-zinc-50 dark:bg-zinc-900 text-zinc-600 dark:text-zinc-300">سایر هزینه‌ها</span>
                        <?php endif; ?>
                    </div>
                    <?php else: ?>
                    <p class="text-[10px] text-zinc-400">هنوز هیچ شهریه‌ای برای این دانش‌آموز ثبت نشده است.</p>
                    <?php endif; ?>
                </a>
                <?php endforeach; ?>
            </div>
        </div>

        <?php else: ?>
        <!-- ==================== پروفایل مالی متمرکز دانش‌آموز ==================== -->
        <div class="px-5 pt-5">
            <div class="flex items-center justify-between mb-1">
                <p class="text-base font-medium text-zinc-900 dark:text-white"><?= student_identity_html($profile['student']['avatar'] ?? null, $profile['student']['full_name'], 'sm') ?></p>
                <p class="text-lg font-bold <?= $profile['total_balance'] > 0 ? 'text-red-500' : 'text-green-500' ?>" dir="ltr">
                    <?= number_format($profile['total_balance']) ?> ت
                </p>
            </div>
            <p class="text-xs text-zinc-500 dark:text-zinc-400 mb-4">
                <?= e($profile['student']['national_code'] ?: '—') ?>
                <?php if ($profile['classes']): ?>
                · <?= implode('، ', array_map(fn($c) => e($c['name']) . ($c['term_title'] ? ' (' . e($c['term_title']) . ')' : ''), $profile['classes'])) ?>
                <?php endif; ?>
            </p>

            <?php if ($profile['credit_balance'] > 0): ?>
            <!-- مانده‌ی اعتباری (بستانکاری): وقتی پرداختی بیش از بدهی باشد،
                 مازاد اینجا نمایش داده می‌شود و خودکار روی بدهی‌های بعدی
                 اعمال می‌شود. طبق الزام کسب‌وکار، مدیر می‌تواند این مانده
                 را ویرایش یا کامل حذف کند. -->
            <div class="bg-blue-50 dark:bg-blue-900/20 text-blue-600 dark:text-blue-400 text-xs rounded-xl px-4 py-3 mb-4">
                <div class="flex items-center justify-between">
                    <span>مانده‌ی اعتباری (بستانکاری) این دانش‌آموز</span>
                    <span class="font-bold" dir="ltr"><?= number_format($profile['credit_balance']) ?> ت</span>
                </div>
                <?php if ($canManage): ?>
                <div class="flex items-center gap-3 mt-2 pt-2 border-t border-blue-100 dark:border-blue-900/40">
                    <button type="button"
                        onclick="openEditCredit(<?= (int)$profile['student']['id'] ?>, <?= (int)$profile['credit_balance'] ?>)"
                        class="text-blue-600 dark:text-blue-400 text-[11px] underline">ویرایش مانده</button>
                    <button type="button"
                        onclick="openDeleteCredit(<?= (int)$profile['student']['id'] ?>, <?= (int)$profile['credit_balance'] ?>)"
                        class="text-red-500 text-[11px] underline">حذف مانده</button>
                </div>
                <?php endif; ?>
            </div>
            <?php endif; ?>

            <?php if ($canManage): ?>
            <!-- =====================================================
                 جعبه‌ی واحد ثبت پرداخت — طبق تصمیم کسب‌وکار: تنها راه ثبت
                 پرداخت دستی توسط مدیر. کل بدهی دانش‌آموز اینجا نمایش داده
                 می‌شود و مدیر هر مبلغی دلخواه وارد می‌کند؛ سیستم خودش این
                 مبلغ را از قدیمی‌ترین بدهی باز شروع کرده و به‌ترتیب روی
                 ردیف‌ها اعمال می‌کند. دیگر نیازی به انتخاب دستی ردیف نیست.

                 نکته‌ی مهم: این فرم حتی وقتی دانش‌آموز هیچ بدهی بازی ندارد
                 (یا اصلاً هیچ شهریه/هزینه‌ای برایش ثبت نشده) هم نمایش داده
                 می‌شود — چون در عمل ممکن است والدی شهریه بپردازد پیش از
                 آن‌که مدیر شهریه را در سیستم ثبت کرده باشد. در این حالت،
                 چون هیچ ردیف بدهکاری برای اعمال‌شدن وجود ندارد، کل مبلغ
                 پرداختی مستقیماً به‌عنوان اعتبار (بستانکاری) دانش‌آموز در
                 جدول student_credits ثبت می‌شود (منطق آن از قبل در
                 Accounting::payTowardBalance وجود داشت) و بعداً که شهریه‌ی
                 واقعی ثبت شد، به‌طور خودکار از همین اعتبار کسر خواهد شد.
                 ===================================================== -->
            <div class="bg-zinc-900 dark:bg-zinc-800 rounded-2xl p-4 mb-6">
                <div class="flex items-center justify-between mb-3">
                    <span class="text-zinc-400 text-xs">کل بدهی این دانش‌آموز</span>
                    <span class="font-bold text-lg <?= $profile['total_balance'] > 0 ? 'text-red-400' : 'text-green-400' ?>" dir="ltr">
                        <?= number_format($profile['total_balance']) ?> ت
                    </span>
                </div>
                <form method="POST" class="space-y-2" onsubmit="return confirm('این پرداخت ثبت شود؟');">
                    <input type="hidden" name="action" value="pay_toward_balance">
                    <input type="hidden" name="student_id" value="<?= (int)$profile['student']['id'] ?>">
                    <div class="flex items-center gap-2">
                        <input type="number" name="amount" min="1" required dir="ltr"
                            value="<?= $profile['total_balance'] > 0 ? (int)$profile['total_balance'] : '' ?>" placeholder="مبلغ پرداختی (تومان)"
                            class="flex-1 bg-zinc-800 dark:bg-zinc-900 border border-zinc-700 rounded-xl px-3 py-2.5 text-sm text-white outline-none">
                        <select name="method" class="bg-zinc-800 dark:bg-zinc-900 border border-zinc-700 rounded-xl px-2 py-2.5 text-xs text-white outline-none shrink-0">
                            <?php foreach ($methodLabels as $mk => $ml): ?>
                            <option value="<?= e($mk) ?>"><?= e($ml) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="flex items-center gap-2">
                        <input type="date" name="paid_at_date" dir="ltr" placeholder="تاریخ (اختیاری، پیش‌فرض اکنون)"
                            class="flex-1 bg-zinc-800 dark:bg-zinc-900 border border-zinc-700 rounded-xl px-3 py-2 text-xs text-white outline-none">
                        <input type="time" name="paid_at_time" dir="ltr"
                            class="w-24 bg-zinc-800 dark:bg-zinc-900 border border-zinc-700 rounded-xl px-3 py-2 text-xs text-white outline-none">
                    </div>
                    <input type="text" name="notes" placeholder="یادداشت (اختیاری)"
                        class="w-full bg-zinc-800 dark:bg-zinc-900 border border-zinc-700 rounded-xl px-3 py-2 text-xs text-white outline-none">
                    <button type="submit" class="w-full bg-white text-zinc-900 rounded-xl py-2.5 text-sm font-medium">
                        ثبت پرداخت
                    </button>
                    <?php if ($profile['total_balance'] > 0): ?>
                    <p class="text-[10px] text-zinc-500 leading-5">
                        مبلغ وارد‌شده به‌طور خودکار از قدیمی‌ترین بدهی باز این دانش‌آموز شروع شده و به‌ترتیب اعمال می‌شود. اگر مبلغ از کل بدهی بیشتر باشد، مازاد به‌عنوان اعتبار (بستانکاری) ثبت می‌شود.
                    </p>
                    <?php else: ?>
                    <p class="text-[10px] text-zinc-500 leading-5">
                        این دانش‌آموز در حال حاضر بدهی باز ندارد. هر مبلغی اینجا ثبت شود، به‌طور کامل به‌عنوان اعتبار (بستانکاری) برای این دانش‌آموز ذخیره می‌شود و در پرداخت‌های بعدی (مثلاً وقتی شهریه‌ی جدید ثبت شود) خودکار کسر خواهد شد.
                    </p>
                    <?php endif; ?>
                </form>
            </div>
            <?php endif; ?>

            <!-- کارت‌های شهریه (یک کارت به‌ازای هر رکورد شهریه، شامل هزینه‌های
                 جانبی همان شهریه) — فقط نمایشی؛ ثبت پرداخت فقط از جعبه‌ی
                 بالا (کل بدهی) انجام می‌شود، نه به‌صورت دستی روی هر ردیف -->
            <div class="space-y-3 mb-6">
                <?php foreach ($profile['cards'] as $card): ?>
                <div class="bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-2xl p-4">
                    <div class="flex items-center justify-between mb-1">
                        <p class="text-sm font-medium text-zinc-900 dark:text-white"><?= e($card['title']) ?></p>
                        <span class="text-[10px] font-medium px-2 py-0.5 rounded-full <?= $card['payment_status'] === 'paid' ? 'bg-green-50 dark:bg-green-900/20 text-green-600 dark:text-green-400' : ($card['payment_status'] === 'partial' ? 'bg-amber-50 dark:bg-amber-900/20 text-amber-600 dark:text-amber-400' : 'bg-red-50 dark:bg-red-900/20 text-red-600 dark:text-red-400') ?>">
                            <?= $card['payment_status'] === 'paid' ? 'تسویه‌شده' : ($card['payment_status'] === 'partial' ? 'پرداخت جزئی' : 'پرداخت‌نشده') ?>
                        </span>
                    </div>
                    <p class="text-[10px] text-zinc-400 mb-3">
                        کلاس: <?= e($card['class_name']) ?> · تاریخ ثبت: <?= $card['created_at'] ? gregorianToJalali($card['created_at']) : '—' ?>
                    </p>

                    <!-- ردیف شهریه‌ی پایه + دکمه‌ی ثبت پرداخت -->
                    <div class="border border-zinc-100 dark:border-zinc-700 rounded-xl p-3 mb-2">
                        <div class="flex items-center justify-between text-xs mb-1">
                            <span class="text-zinc-600 dark:text-zinc-300">شهریه‌ی پایه</span>
                            <span dir="ltr" class="font-medium text-zinc-900 dark:text-white"><?= number_format($card['base_tuition']['net']) ?> ت</span>
                        </div>
                        <div class="flex items-center justify-between text-[11px] text-zinc-400">
                            <span>پرداخت‌شده: <span dir="ltr"><?= number_format($card['base_tuition']['paid']) ?></span> · مانده: <span dir="ltr"><?= number_format($card['base_tuition']['remaining']) ?></span></span>
                        </div>
                    </div>

                    <!-- هزینه‌های جانبی همین شهریه -->
                    <?php foreach ($card['fees'] as $fee): ?>
                    <div class="border border-zinc-100 dark:border-zinc-700 rounded-xl p-3 mb-2">
                        <div class="flex items-center justify-between text-xs mb-1">
                            <span class="text-zinc-600 dark:text-zinc-300"><?= e($fee['title']) ?></span>
                            <span dir="ltr" class="font-medium text-zinc-900 dark:text-white"><?= number_format($fee['net']) ?> ت</span>
                        </div>
                        <div class="flex items-center justify-between text-[11px] text-zinc-400">
                            <span>پرداخت‌شده: <span dir="ltr"><?= number_format($fee['paid']) ?></span> · مانده: <span dir="ltr"><?= number_format($fee['remaining']) ?></span></span>
                        </div>
                    </div>
                    <?php endforeach; ?>

                    <div class="flex items-center justify-between text-xs font-medium pt-2 border-t border-zinc-100 dark:border-zinc-700">
                        <span class="text-zinc-900 dark:text-white">جمع کل این شهریه</span>
                        <span dir="ltr" class="<?= $card['total_remaining'] > 0 ? 'text-red-500' : 'text-green-600' ?>">
                            مانده: <?= number_format($card['total_remaining']) ?> ت
                        </span>
                    </div>
                </div>
                <?php endforeach; ?>

                <?php if ($profile['other_charges']['items']): ?>
                <div class="bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-2xl p-4">
                    <p class="text-sm font-medium text-zinc-900 dark:text-white mb-3">سایر هزینه‌ها</p>
                    <?php foreach ($profile['other_charges']['items'] as $fee): ?>
                    <div class="border border-zinc-100 dark:border-zinc-700 rounded-xl p-3 mb-2">
                        <div class="flex items-center justify-between text-xs mb-1">
                            <span class="text-zinc-600 dark:text-zinc-300"><?= e($fee['title']) ?></span>
                            <span dir="ltr" class="font-medium text-zinc-900 dark:text-white"><?= number_format($fee['net']) ?> ت</span>
                        </div>
                        <div class="flex items-center justify-between text-[11px] text-zinc-400">
                            <span>پرداخت‌شده: <span dir="ltr"><?= number_format($fee['paid']) ?></span> · مانده: <span dir="ltr"><?= number_format($fee['remaining']) ?></span></span>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>

                <?php if (!$profile['cards'] && !$profile['other_charges']['items']): ?>
                <div class="bg-zinc-50 dark:bg-zinc-800 rounded-xl px-4 py-6 text-center text-xs text-zinc-400">هنوز هیچ هزینه‌ای برای این دانش‌آموز ثبت نشده است.</div>
                <?php endif; ?>
            </div>

            <!-- تاریخچه‌ی کامل پرداخت -->
            <h2 class="text-xs font-medium text-zinc-500 dark:text-zinc-400 mb-3">تاریخچه‌ی پرداخت (<?= count($profile['payment_history']) ?>)</h2>
            <?php if (!$profile['payment_history']): ?>
            <div class="bg-zinc-50 dark:bg-zinc-800 rounded-xl px-4 py-6 text-center text-xs text-zinc-400">هنوز پرداختی ثبت نشده است.</div>
            <?php endif; ?>
            <div class="space-y-2">
                <?php foreach ($profile['payment_history'] as $p):
                    $isAdjustment = $p['method'] === 'manual_adjustment';
                    $amountColor = $isAdjustment ? ((int)$p['amount'] < 0 ? 'text-red-500' : 'text-amber-500') : 'text-green-600 dark:text-green-400';
                    $itemCount = (int)($p['item_count'] ?? 1);
                ?>
                <div class="bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl p-3.5 <?= $isAdjustment ? 'bg-zinc-50 dark:bg-zinc-800/60 border-dashed' : '' ?>">
                    <div class="flex items-center justify-between">
                        <?php if ($isAdjustment): ?>
                        <div>
                        <?php else: ?>
                        <a href="../parent/receipt.php?payment_id=<?= (int)$p['id'] ?>&admin_view_student=<?= (int)$profile['student']['id'] ?>" class="block">
                        <?php endif; ?>
                            <p class="text-xs text-zinc-900 dark:text-white">
                                <?= e($methodLabelsDisplay[$p['method']] ?? $p['method']) ?>
                                <?php if (!$isAdjustment && $itemCount > 1): ?>
                                <span class="text-[10px] text-blue-500 font-normal">(<?= $itemCount ?> ردیف — یک رسید)</span>
                                <?php endif; ?>
                            </p>
                            <p class="text-[10px] text-zinc-400 mt-0.5"><?= gregorianToJalali(date('Y-m-d', strtotime($p['paid_at'])), true) ?><?php if ($p['operator_name']): ?> · <?= e($p['operator_name']) ?><?php endif; ?></p>
                            <?php if ($isAdjustment && $p['notes']): ?><p class="text-[10px] text-zinc-400"><?= e($p['notes']) ?></p><?php endif; ?>
                        <?php if ($isAdjustment): ?>
                        </div>
                        <?php else: ?>
                        </a>
                        <?php endif; ?>
                        <p class="text-sm font-bold <?= $amountColor ?>" dir="ltr"><?= number_format((int)$p['amount']) ?> ت</p>
                    </div>
                    <?php if ($canManage && !$isAdjustment): ?>
                    <div class="flex justify-end mt-2 pt-2 border-t border-zinc-100 dark:border-zinc-700">
                        <button type="button"
                            onclick="openDeletePayment(<?= (int)$p['id'] ?>, <?= (int)$profile['student']['id'] ?>, '<?= e(addslashes($methodLabelsDisplay[$p['method']] ?? $p['method'])) ?>', <?= (int)$p['amount'] ?>)"
                            class="text-red-500 text-[11px] underline">حذف این پرداخت</button>
                    </div>
                    <?php endif; ?>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>
    </div>

    <!-- مودال حذف کامل یک پرداخت -->
    <?php if ($canManage): ?>
    <div id="deletePaymentModal" class="hidden fixed inset-0 bg-black/50 z-50 flex items-end sm:items-center justify-center">
        <div class="bg-white dark:bg-zinc-900 w-full max-w-md rounded-t-3xl sm:rounded-3xl p-5">
            <div class="flex items-center justify-between mb-4">
                <h2 class="text-sm font-medium text-red-500">حذف کامل پرداخت</h2>
                <button onclick="document.getElementById('deletePaymentModal').classList.add('hidden')" class="text-zinc-400">✕</button>
            </div>
            <div class="bg-red-50 dark:bg-red-900/20 text-red-600 dark:text-red-400 text-xs rounded-xl px-4 py-3 mb-4 leading-6">
                این پرداخت کاملاً از سیستم حذف می‌شود و مبلغ آن دوباره به‌عنوان بدهی باز روی ردیف مربوطه (شهریه/هزینه) برمی‌گردد. قابل بازگشت نیست.
            </div>
            <form method="POST" class="space-y-3" onsubmit="return confirm('آیا از حذف کامل این پرداخت مطمئن هستید؟ این عمل قابل بازگشت نیست.');">
                <input type="hidden" name="action" value="delete_payment">
                <input type="hidden" name="payment_id" id="dp_payment_id">
                <input type="hidden" name="student_id" id="dp_student_id">
                <p class="text-xs text-zinc-500 dark:text-zinc-400" id="dp_info"></p>
                <div>
                    <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">دلیل حذف (اختیاری)</label>
                    <input type="text" name="reason" placeholder="مثلاً: ثبت اشتباهی"
                        class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                </div>
                <button type="submit" class="w-full bg-red-500 text-white rounded-xl py-2.5 text-sm font-medium">حذف کامل این پرداخت</button>
            </form>
        </div>
    </div>
    <?php endif; ?>

    <!-- مودال ویرایش مانده‌ی اعتباری (بستانکاری) -->
    <?php if ($canManage): ?>
    <div id="editCreditModal" class="hidden fixed inset-0 bg-black/50 z-50 flex items-end sm:items-center justify-center">
        <div class="bg-white dark:bg-zinc-900 w-full max-w-md rounded-t-3xl sm:rounded-3xl p-5">
            <div class="flex items-center justify-between mb-4">
                <h2 class="text-sm font-medium text-blue-600 dark:text-blue-400">ویرایش مانده‌ی اعتباری (بستانکاری)</h2>
                <button onclick="document.getElementById('editCreditModal').classList.add('hidden')" class="text-zinc-400">✕</button>
            </div>
            <div class="bg-blue-50 dark:bg-blue-900/20 text-blue-600 dark:text-blue-400 text-xs rounded-xl px-4 py-3 mb-4 leading-6">
                مانده‌ی فعلی: <span id="ec_current" class="font-bold" dir="ltr"></span> تومان. مقدار جدید را وارد کنید — یک ردیف اصلاحی در تاریخچه ثبت می‌شود تا سابقه حفظ بماند.
            </div>
            <form method="POST" class="space-y-3" onsubmit="return confirm('مانده‌ی اعتباری این دانش‌آموز ویرایش شود؟');">
                <input type="hidden" name="action" value="adjust_credit_balance">
                <input type="hidden" name="student_id" id="ec_student_id">
                <div>
                    <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">مانده‌ی جدید (تومان)</label>
                    <input type="number" name="new_balance" id="ec_new_balance" min="0" required dir="ltr"
                        class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                </div>
                <div>
                    <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">دلیل ویرایش (اختیاری)</label>
                    <input type="text" name="reason" placeholder="مثلاً: اصلاح ثبت اشتباهی"
                        class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                </div>
                <button type="submit" class="w-full bg-blue-600 text-white rounded-xl py-2.5 text-sm font-medium">ذخیره‌ی مانده‌ی جدید</button>
            </form>
        </div>
    </div>

    <!-- مودال حذف کامل مانده‌ی اعتباری (بستانکاری) -->
    <div id="deleteCreditModal" class="hidden fixed inset-0 bg-black/50 z-50 flex items-end sm:items-center justify-center">
        <div class="bg-white dark:bg-zinc-900 w-full max-w-md rounded-t-3xl sm:rounded-3xl p-5">
            <div class="flex items-center justify-between mb-4">
                <h2 class="text-sm font-medium text-red-500">حذف مانده‌ی اعتباری (بستانکاری)</h2>
                <button onclick="document.getElementById('deleteCreditModal').classList.add('hidden')" class="text-zinc-400">✕</button>
            </div>
            <div class="bg-red-50 dark:bg-red-900/20 text-red-600 dark:text-red-400 text-xs rounded-xl px-4 py-3 mb-4 leading-6" id="dc_info"></div>
            <form method="POST" class="space-y-3" onsubmit="return confirm('مانده‌ی اعتباری این دانش‌آموز کاملاً صفر شود؟ این عمل قابل بازگشت نیست.');">
                <input type="hidden" name="action" value="remove_credit_balance">
                <input type="hidden" name="student_id" id="dc_student_id">
                <div>
                    <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">دلیل حذف (اختیاری)</label>
                    <input type="text" name="reason" placeholder="مثلاً: ثبت اشتباهی"
                        class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                </div>
                <button type="submit" class="w-full bg-red-500 text-white rounded-xl py-2.5 text-sm font-medium">حذف کامل مانده‌ی اعتباری</button>
            </form>
        </div>
    </div>
    <?php endif; ?>

    <?= theme_toggle_script() ?>
    <script src="../assets/js/date-picker.js?v=1.5"></script>
    <script>
        function openDeletePayment(paymentId, studentId, methodLabel, amount) {
            document.getElementById('dp_payment_id').value = paymentId;
            document.getElementById('dp_student_id').value = studentId;
            document.getElementById('dp_info').textContent = methodLabel + ' — مبلغ ' + amount.toLocaleString() + ' تومان';
            document.getElementById('deletePaymentModal').classList.remove('hidden');
        }

        function openEditCredit(studentId, currentBalance) {
            document.getElementById('ec_student_id').value = studentId;
            document.getElementById('ec_current').textContent = currentBalance.toLocaleString();
            document.getElementById('ec_new_balance').value = currentBalance;
            document.getElementById('editCreditModal').classList.remove('hidden');
        }

        function openDeleteCredit(studentId, currentBalance) {
            document.getElementById('dc_student_id').value = studentId;
            document.getElementById('dc_info').textContent = 'مانده‌ی فعلی ' + currentBalance.toLocaleString() + ' تومان کاملاً صفر می‌شود. یک ردیف اصلاحی در تاریخچه ثبت می‌شود.';
            document.getElementById('deleteCreditModal').classList.remove('hidden');
        }
    </script>
</body>
</html>