<?php
require_once __DIR__ . '/../config.php';
require_role(['admin', 'secretary']);
require_once __DIR__ . '/../includes/Accounting.php';
require_once __DIR__ . '/../includes/student_avatar.php';

// منشی فقط می‌تواند مشاهده کند؛ ثبت هزینه‌ی جدید فقط توسط مدیر مجاز است
// (چون معادل تغییر تنظیمات مالی دانش‌آموزان است).
$canManage = !is_secretary();

$settings = get_settings();
$appName  = $settings['app_name'] ?? 'آموزشگاه زبان';
$user     = current_user();
$acc      = new Accounting($pdo);

$flash = ''; $errors = [];

// =====================================================
// ثبت هزینه‌ی جدید برای کل کلاس یا یک دانش‌آموز
// =====================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'assign_charge') {
    if (!$canManage) { redirect('admin/charges.php'); }

    $target      = $_POST['target'] ?? 'class'; // class | student
    $classId     = (int)($_POST['class_id'] ?? 0);
    $studentId   = (int)($_POST['student_id'] ?? 0);
    $feeTypeId   = (int)($_POST['fee_type_id'] ?? 0);
    $amount      = (int)($_POST['amount'] ?? 0);
    $description = trim($_POST['description'] ?? '');
    $dueDate     = $_POST['due_date'] ?: null;

    if ($feeTypeId <= 0) $errors[] = 'نوع هزینه را انتخاب کنید.';
    if ($amount <= 0) $errors[] = 'مبلغ باید بزرگ‌تر از صفر باشد.';
    if ($target === 'class' && $classId <= 0) $errors[] = 'کلاس را انتخاب کنید.';
    if ($target === 'student' && $studentId <= 0) $errors[] = 'دانش‌آموز را انتخاب کنید.';

    if (!$errors) {
        try {
            if ($target === 'class') {
                $createdIds = $acc->chargeWholeClass($classId, $feeTypeId, $amount, $description, $dueDate, $user['id']);
                $flash = 'هزینه برای ' . count($createdIds) . ' دانش‌آموز فعال این کلاس ثبت شد و پیامک اطلاع‌رسانی برای والدین ارسال شد.';
            } else {
                $acc->chargeStudent($studentId, null, $feeTypeId, $amount, $description, $dueDate, $user['id']);
                $flash = 'هزینه برای دانش‌آموز ثبت شد و پیامک اطلاع‌رسانی برای والدین ارسال شد.';
            }
        } catch (Throwable $e) {
            $errors[] = 'خطا در ثبت هزینه. لطفاً دوباره تلاش کنید.';
        }
    }
}

// =====================================================
// ویرایش مبلغ کل یک هزینه‌ی جانبی موجود (کتاب/جزوه/...) — طبق الزام
// کسب‌وکار: «شهریه جانبی باید قابل ویرایش باشد». فقط مدیر.
// =====================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'edit_charge') {
    if (!$canManage) { redirect('admin/charges.php'); }
    $chargeId  = (int)($_POST['charge_id'] ?? 0);
    $newAmount = (int)($_POST['amount'] ?? 0);
    $reason    = trim($_POST['reason'] ?? '');

    if ($newAmount <= 0) {
        $errors[] = 'مبلغ باید بزرگ‌تر از صفر باشد.';
    } else {
        try {
            $acc->updateCharge($chargeId, ['amount' => $newAmount], $reason ?: null, $user['id']);
            $flash = 'مبلغ هزینه با موفقیت ویرایش شد.';
        } catch (Throwable $e) {
            $errors[] = 'خطا در ویرایش هزینه: ' . $e->getMessage();
        }
    }
}

// =====================================================
// حذف کامل و همیشگی یک هزینه‌ی جانبی — طبق الزام کسب‌وکار: «هزینه‌های
// جانبی باید قابل حذف کامل باشند». فقط مدیر و فقط با تایید صریح.
// =====================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_charge') {
    if (!$canManage) { redirect('admin/charges.php'); }
    $chargeId = (int)($_POST['charge_id'] ?? 0);
    $reason   = trim($_POST['reason'] ?? '');

    try {
        $acc->deleteCharge($chargeId, $reason ?: null, $user['id']);
        $flash = 'هزینه با موفقیت و به‌طور کامل حذف شد.';
    } catch (Throwable $e) {
        $errors[] = 'خطا در حذف هزینه: ' . $e->getMessage();
    }
}

// =====================================================
// اصلاح دستی مبلغ «پرداخت‌شده» یک هزینه‌ی جانبی — برای رفع اشتباهات
// ثبتی، بدون ثبت یک تراکنش پرداخت جدید. طبق الزام کسب‌وکار: «شهریه
// پرداخت‌شده باید قابل ویرایش باشد و روی بدهی کل هم اثر بگذارد» (که
// به‌طور خودکار اتفاق می‌افتد چون مانده همیشه از پرداختی محاسبه می‌شود).
// =====================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'adjust_charge_paid') {
    if (!$canManage) { redirect('admin/charges.php'); }
    $chargeId      = (int)($_POST['charge_id'] ?? 0);
    $newPaidAmount = (int)($_POST['new_paid_amount'] ?? -1);
    $reason        = trim($_POST['reason'] ?? '');

    if ($newPaidAmount < 0) {
        $errors[] = 'مبلغ پرداختی نامعتبر است.';
    } else {
        try {
            $acc->adjustChargePaidAmount($chargeId, $newPaidAmount, $reason ?: null, $user['id']);
            $flash = 'مبلغ پرداخت‌شده اصلاح شد.';
        } catch (Throwable $e) {
            $errors[] = 'خطا در اصلاح مبلغ پرداختی: ' . $e->getMessage();
        }
    }
}

$classes     = $pdo->query("SELECT id, name FROM classes WHERE is_active=1 ORDER BY name")->fetchAll();
$students    = $pdo->query("SELECT id, full_name FROM students WHERE is_active=1 ORDER BY full_name")->fetchAll();
$feeTypesAll = $pdo->query("SELECT * FROM fee_types WHERE is_active=1 ORDER BY name")->fetchAll();

// آخرین هزینه‌های ثبت‌شده (برای مرور سریع) — به همراه مجموع پرداختی هرکدام
// (برای نمایش در فرم ویرایش مبلغ پرداختی)
//
// جستجو: بر اساس نام دانش‌آموز، نوع هزینه یا نام کلاس. وقتی جستجو فعال
// است، محدودیت ۲۵ رکورد برداشته می‌شود تا نتیجه‌ی جستجو در کل تاریخچه انجام شود.
$chargesQ = trim($_GET['cq'] ?? '');
if ($chargesQ !== '') {
    $stmt = $pdo->prepare("
        SELECT sc.*, s.full_name AS student_name, s.avatar AS student_avatar, ft.name AS fee_name, c.name AS class_name,
               (SELECT COALESCE(SUM(amount),0) FROM payments WHERE charge_id = sc.id) AS paid_amount
        FROM student_charges sc
        JOIN students s ON s.id = sc.student_id
        JOIN fee_types ft ON ft.id = sc.fee_type_id
        LEFT JOIN classes c ON c.id = sc.class_id
        WHERE s.full_name LIKE ? OR ft.name LIKE ? OR c.name LIKE ?
        ORDER BY sc.created_at DESC LIMIT 100
    ");
    $qLike = "%$chargesQ%";
    $stmt->execute([$qLike, $qLike, $qLike]);
    $recentCharges = $stmt->fetchAll();
} else {
    $recentCharges = $pdo->query("
        SELECT sc.*, s.full_name AS student_name, s.avatar AS student_avatar, ft.name AS fee_name, c.name AS class_name,
               (SELECT COALESCE(SUM(amount),0) FROM payments WHERE charge_id = sc.id) AS paid_amount
        FROM student_charges sc
        JOIN students s ON s.id = sc.student_id
        JOIN fee_types ft ON ft.id = sc.fee_type_id
        LEFT JOIN classes c ON c.id = sc.class_id
        ORDER BY sc.created_at DESC LIMIT 25
    ")->fetchAll();
}
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" class="<?= html_theme_class() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>ثبت هزینه‌ی جدید | <?= e($appName) ?></title>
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
            <h1 class="text-white text-base font-medium flex-1">هزینه‌های جانبی (کتاب، جزوه، ...)</h1>
        </header>

        <?php if ($flash): ?>
        <div class="mx-5 mt-4 bg-green-50 dark:bg-green-900/20 text-green-600 dark:text-green-400 text-xs rounded-xl px-4 py-3"><?= e($flash) ?></div>
        <?php endif; ?>
        <?php if ($errors): ?>
        <div class="mx-5 mt-4 bg-red-50 dark:bg-red-900/20 text-red-600 dark:text-red-400 text-xs rounded-xl px-4 py-3"><?= e(implode(' ', $errors)) ?></div>
        <?php endif; ?>

        <?php if (!$canManage): ?>
        <div class="mx-5 mt-4 bg-amber-50 dark:bg-amber-900/20 text-amber-600 dark:text-amber-400 text-xs rounded-xl px-4 py-3">
            شما فقط اجازه‌ی مشاهده‌ی هزینه‌های ثبت‌شده را دارید.
        </div>
        <?php endif; ?>

        <?php if ($canManage): ?>
        <div class="px-5 pt-5">
            <h2 class="text-xs font-medium text-zinc-500 dark:text-zinc-400 mb-3">ثبت هزینه‌ی جدید</h2>
            <form method="POST" class="bg-white dark:bg-zinc-800 rounded-2xl border border-zinc-200 dark:border-zinc-700 p-4 space-y-3">
                <input type="hidden" name="action" value="assign_charge">

                <div class="flex gap-2 bg-zinc-100 dark:bg-zinc-900 rounded-xl p-1">
                    <label class="flex-1 text-center text-xs rounded-lg py-2 cursor-pointer has-[:checked]:bg-white dark:has-[:checked]:bg-zinc-700 has-[:checked]:font-medium">
                        <input type="radio" name="target" value="class" checked class="hidden" onclick="toggleTarget('class')"> کل یک کلاس
                    </label>
                    <label class="flex-1 text-center text-xs rounded-lg py-2 cursor-pointer has-[:checked]:bg-white dark:has-[:checked]:bg-zinc-700 has-[:checked]:font-medium">
                        <input type="radio" name="target" value="student" class="hidden" onclick="toggleTarget('student')"> یک دانش‌آموز
                    </label>
                </div>

                <div id="classField">
                    <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">کلاس (به همه‌ی اعضای فعال اضافه می‌شود)</label>
                    <select name="class_id" class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                        <option value="">انتخاب کنید</option>
                        <?php foreach ($classes as $c): ?>
                        <option value="<?= (int)$c['id'] ?>"><?= e($c['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div id="studentField" class="hidden">
                    <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">دانش‌آموز</label>
                    <input type="text" id="chargeStudentSearchBox" placeholder="جستجوی نام دانش‌آموز..." autocomplete="off"
                        class="w-full bg-zinc-100 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none mb-2">
                    <select name="student_id" id="chargeStudentSelect" class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                        <option value="">انتخاب کنید</option>
                        <?php foreach ($students as $s): ?>
                        <option value="<?= (int)$s['id'] ?>"><?= e($s['full_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div>
                    <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">نوع هزینه</label>
                    <select name="fee_type_id" required onchange="fillDefaultAmount(this)"
                        class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                        <option value="">انتخاب کنید</option>
                        <?php foreach ($feeTypesAll as $ft): ?>
                        <option value="<?= (int)$ft['id'] ?>" data-amount="<?= (int)($ft['default_amount'] ?? 0) ?>"><?= e($ft['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <p class="text-[10px] text-zinc-400 mt-1">برای تعریف نوع هزینه‌ی جدید به صفحه‌ی <a href="fee_types.php" class="underline">انواع هزینه</a> بروید.</p>
                </div>

                <div>
                    <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">مبلغ (تومان)</label>
                    <input type="number" name="amount" id="amountField" min="1000" required dir="ltr"
                        class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                </div>

                <div>
                    <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">توضیحات (اختیاری)</label>
                    <input type="text" name="description"
                        class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                </div>

                <div>
                    <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">سررسید (اختیاری)</label>
                    <input type="date" name="due_date" dir="ltr"
                        class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                </div>

                <button type="submit" class="w-full bg-zinc-900 dark:bg-white text-white dark:text-zinc-900 rounded-xl py-2.5 text-sm font-medium">
                    ثبت هزینه و ارسال پیامک به والدین
                </button>
            </form>
        </div>
        <?php endif; ?>

        <div class="px-5 pt-6">
            <h2 class="text-xs font-medium text-zinc-500 dark:text-zinc-400 mb-3"><?= $chargesQ !== '' ? 'نتایج جستجو' : 'آخرین هزینه‌های ثبت‌شده' ?> (<?= count($recentCharges) ?>)</h2>
            <form method="GET" class="relative mb-3">
                <input type="text" name="cq" value="<?= e($chargesQ) ?>" placeholder="جستجو بر اساس نام دانش‌آموز، نوع هزینه یا کلاس..."
                    class="w-full bg-zinc-100 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl pr-10 pl-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                <svg class="w-4 h-4 text-zinc-400 absolute right-3 top-1/2 -translate-y-1/2" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/></svg>
            </form>
            <?php if (!$recentCharges): ?>
            <div class="bg-zinc-50 dark:bg-zinc-800 rounded-xl px-4 py-6 text-center text-xs text-zinc-400"><?= $chargesQ !== '' ? 'موردی با این جستجو یافت نشد.' : 'هنوز هزینه‌ای ثبت نشده است.' ?></div>
            <?php endif; ?>
            <div class="space-y-2">
                <?php foreach ($recentCharges as $ch):
                    $statusLabel = ['unpaid'=>'پرداخت‌نشده','partial'=>'پرداخت جزئی','paid'=>'پرداخت‌شده'][$ch['status']];
                    // پیل رنگی وضعیت + نوار کناری رنگی روی کارت، برای تشخیص سریع‌تر وضعیت پرداخت
                    $statusPillClass = ['unpaid'=>'bg-red-50 dark:bg-red-900/20 text-red-600 dark:text-red-400','partial'=>'bg-amber-50 dark:bg-amber-900/20 text-amber-600 dark:text-amber-400','paid'=>'bg-green-50 dark:bg-green-900/20 text-green-600 dark:text-green-400'][$ch['status']];
                    $cardBorderAccent = ['unpaid'=>'border-r-4 border-r-red-500','partial'=>'border-r-4 border-r-amber-500','paid'=>'border-r-4 border-r-green-500'][$ch['status']];
                ?>
                <div class="bg-white dark:bg-zinc-800 rounded-xl border border-zinc-200 dark:border-zinc-700 <?= $cardBorderAccent ?> p-3.5">
                    <div class="flex items-center justify-between">
                        <div>
                            <p class="text-sm text-zinc-900 dark:text-white"><?= student_identity_html($ch['student_avatar'] ?? null, $ch['student_name'], 'sm') ?></p>
                            <p class="text-[11px] text-zinc-500 dark:text-zinc-400">
                                <?= e($ch['fee_name']) ?><?= $ch['class_name'] ? ' · ' . e($ch['class_name']) : '' ?>
                            </p>
                            <p class="text-[10px] text-zinc-400 mt-0.5"><?= gregorianToJalali($ch['created_at']) ?></p>
                        </div>
                        <div class="text-left">
                            <p class="text-sm font-bold text-zinc-900 dark:text-white" dir="ltr"><?= number_format((int)$ch['amount']) ?> ت</p>
                            <span class="text-[10px] font-medium px-2 py-0.5 rounded-full inline-block mt-1 <?= $statusPillClass ?>"><?= $statusLabel ?></span>
                        </div>
                    </div>
                    <?php if ($canManage): ?>
                    <div class="flex items-center gap-3 mt-2 pt-2 border-t border-zinc-100 dark:border-zinc-700">
                        <button type="button" onclick="openEditCharge(<?= (int)$ch['id'] ?>, <?= (int)$ch['amount'] ?>, <?= (int)$ch['paid_amount'] ?>, '<?= e(addslashes($ch['fee_name'])) ?>')" class="text-blue-500 text-[11px] underline">ویرایش مبلغ</button>
                        <button type="button" onclick="openAdjustPaid(<?= (int)$ch['id'] ?>, <?= (int)$ch['paid_amount'] ?>, '<?= e(addslashes($ch['fee_name'])) ?>')" class="text-amber-500 text-[11px] underline">اصلاح پرداخت‌شده</button>
                        <button type="button" onclick="openDeleteCharge(<?= (int)$ch['id'] ?>, '<?= e(addslashes($ch['fee_name'])) ?>', <?= (int)$ch['paid_amount'] ?>)" class="text-red-500 text-[11px] underline mr-auto">حذف کامل</button>
                    </div>
                    <?php endif; ?>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>

    <!-- مودال ویرایش مبلغ کل هزینه -->
    <?php if ($canManage): ?>
    <div id="editChargeModal" class="hidden fixed inset-0 bg-black/50 z-50 flex items-end sm:items-center justify-center">
        <div class="bg-white dark:bg-zinc-900 w-full max-w-md rounded-t-3xl sm:rounded-3xl p-5">
            <div class="flex items-center justify-between mb-4">
                <h2 class="text-sm font-medium text-zinc-900 dark:text-white">ویرایش مبلغ هزینه</h2>
                <button onclick="document.getElementById('editChargeModal').classList.add('hidden')" class="text-zinc-400">✕</button>
            </div>
            <form method="POST" class="space-y-3">
                <input type="hidden" name="action" value="edit_charge">
                <input type="hidden" name="charge_id" id="ec_charge_id">
                <p class="text-xs text-zinc-500 dark:text-zinc-400" id="ec_fee_name"></p>
                <div>
                    <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">مبلغ جدید (تومان)</label>
                    <input type="number" name="amount" id="ec_amount" min="1" required dir="ltr"
                        class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                </div>
                <p id="ec_paid_note" class="text-[11px] text-amber-600 dark:text-amber-400 hidden"></p>
                <div>
                    <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">دلیل ویرایش (اختیاری)</label>
                    <input type="text" name="reason" placeholder="مثلاً: اصلاح مبلغ اشتباه"
                        class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                </div>
                <button type="submit" class="w-full bg-zinc-900 dark:bg-white text-white dark:text-zinc-900 rounded-xl py-2.5 text-sm font-medium">ذخیره</button>
            </form>
        </div>
    </div>

    <!-- مودال اصلاح دستی مبلغ پرداخت‌شده -->
    <div id="adjustPaidModal" class="hidden fixed inset-0 bg-black/50 z-50 flex items-end sm:items-center justify-center">
        <div class="bg-white dark:bg-zinc-900 w-full max-w-md rounded-t-3xl sm:rounded-3xl p-5">
            <div class="flex items-center justify-between mb-4">
                <h2 class="text-sm font-medium text-zinc-900 dark:text-white">اصلاح مبلغ پرداخت‌شده</h2>
                <button onclick="document.getElementById('adjustPaidModal').classList.add('hidden')" class="text-zinc-400">✕</button>
            </div>
            <div class="bg-amber-50 dark:bg-amber-900/20 text-amber-700 dark:text-amber-400 text-xs rounded-xl px-4 py-3 mb-4 leading-6">
                این عملیات مستقیماً مبلغ پرداخت‌شده را روی مقدار جدید تنظیم می‌کند (بدون ثبت یک تراکنش پرداخت عادی) و روی بدهی کل دانش‌آموز نیز اثر می‌گذارد. فقط برای رفع اشتباهات ثبتی استفاده کنید.
            </div>
            <form method="POST" class="space-y-3">
                <input type="hidden" name="action" value="adjust_charge_paid">
                <input type="hidden" name="charge_id" id="ap_charge_id">
                <p class="text-xs text-zinc-500 dark:text-zinc-400" id="ap_fee_name"></p>
                <div>
                    <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">مبلغ پرداخت‌شده‌ی جدید (تومان)</label>
                    <input type="number" name="new_paid_amount" id="ap_amount" min="0" required dir="ltr"
                        class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                </div>
                <div>
                    <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">دلیل اصلاح (اختیاری)</label>
                    <input type="text" name="reason" placeholder="مثلاً: اصلاح اشتباه ثبتی"
                        class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                </div>
                <button type="submit" class="w-full bg-amber-500 text-white rounded-xl py-2.5 text-sm font-medium">اصلاح مبلغ پرداختی</button>
            </form>
        </div>
    </div>

    <!-- مودال حذف کامل هزینه -->
    <div id="deleteChargeModal" class="hidden fixed inset-0 bg-black/50 z-50 flex items-end sm:items-center justify-center">
        <div class="bg-white dark:bg-zinc-900 w-full max-w-md rounded-t-3xl sm:rounded-3xl p-5">
            <div class="flex items-center justify-between mb-4">
                <h2 class="text-sm font-medium text-red-500">حذف کامل هزینه</h2>
                <button onclick="document.getElementById('deleteChargeModal').classList.add('hidden')" class="text-zinc-400">✕</button>
            </div>
            <div class="bg-red-50 dark:bg-red-900/20 text-red-600 dark:text-red-400 text-xs rounded-xl px-4 py-3 mb-4 leading-6">
                این عملیات این هزینه را کاملاً و برای همیشه از سیستم حذف می‌کند و قابل بازگشت نیست.
                <span id="dc_paid_note"></span>
            </div>
            <form method="POST" class="space-y-3" onsubmit="return confirm('آیا از حذف کامل و همیشگی این هزینه مطمئن هستید؟ این عمل قابل بازگشت نیست.');">
                <input type="hidden" name="action" value="delete_charge">
                <input type="hidden" name="charge_id" id="dc_charge_id">
                <p class="text-xs text-zinc-500 dark:text-zinc-400" id="dc_fee_name"></p>
                <div>
                    <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">دلیل حذف (اختیاری)</label>
                    <input type="text" name="reason" placeholder="مثلاً: ثبت اشتباهی"
                        class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                </div>
                <button type="submit" class="w-full bg-red-500 text-white rounded-xl py-2.5 text-sm font-medium">حذف کامل این هزینه</button>
            </form>
        </div>
    </div>
    <?php endif; ?>

    <?= theme_toggle_script() ?>
    <script src="../assets/js/date-picker.js?v=1.5"></script>
    <script>
        function toggleTarget(target) {
            document.getElementById('classField').classList.toggle('hidden', target !== 'class');
            document.getElementById('studentField').classList.toggle('hidden', target !== 'student');
        }
        function fillDefaultAmount(select) {
            const opt = select.options[select.selectedIndex];
            const amt = opt ? parseInt(opt.dataset.amount || '0', 10) : 0;
            if (amt > 0) document.getElementById('amountField').value = amt;
        }
        // جستجوی دانش‌آموز در فرم ثبت هزینه‌ی جانبی (فیلتر <option>های select)
        var chargeStudentSearchBox = document.getElementById('chargeStudentSearchBox');
        if (chargeStudentSearchBox) {
            chargeStudentSearchBox.addEventListener('input', function () {
                var q = this.value.trim().toLowerCase();
                var select = document.getElementById('chargeStudentSelect');
                Array.from(select.options).forEach(function (opt) {
                    if (opt.value === '') { opt.hidden = false; return; }
                    opt.hidden = !opt.text.toLowerCase().includes(q);
                });
            });
        }
        function openEditCharge(id, amount, paid, feeName) {
            document.getElementById('ec_charge_id').value = id;
            document.getElementById('ec_amount').value = amount;
            document.getElementById('ec_fee_name').textContent = feeName;
            const note = document.getElementById('ec_paid_note');
            if (paid > 0) {
                note.textContent = 'توجه: این هزینه ' + paid.toLocaleString() + ' تومان پرداختی دارد؛ فقط مانده بر اساس مبلغ جدید دوباره محاسبه می‌شود.';
                note.classList.remove('hidden');
            } else {
                note.classList.add('hidden');
            }
            document.getElementById('editChargeModal').classList.remove('hidden');
        }
        function openAdjustPaid(id, paid, feeName) {
            document.getElementById('ap_charge_id').value = id;
            document.getElementById('ap_amount').value = paid;
            document.getElementById('ap_fee_name').textContent = feeName + ' — پرداختی فعلی: ' + paid.toLocaleString() + ' تومان';
            document.getElementById('adjustPaidModal').classList.remove('hidden');
        }
        function openDeleteCharge(id, feeName, paid) {
            document.getElementById('dc_charge_id').value = id;
            document.getElementById('dc_fee_name').textContent = feeName;
            const note = document.getElementById('dc_paid_note');
            if (paid > 0) {
                note.textContent = ' مبلغ ' + paid.toLocaleString() + ' تومان پرداخت‌شده‌ی این هزینه، به‌صورت اعتبار (بستانکاری) به حساب دانش‌آموز برگردانده می‌شود.';
            } else {
                note.textContent = '';
            }
            document.getElementById('deleteChargeModal').classList.remove('hidden');
        }
    </script>
</body>
</html>
