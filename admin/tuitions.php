<?php
require_once __DIR__ . '/../config.php';
require_role(['admin', 'secretary']);
require_once __DIR__ . '/../includes/Accounting.php';
require_once __DIR__ . '/../includes/student_avatar.php';

// طبق الزامات کسب‌وکار: منشی می‌تواند شهریه را ببیند و پرداخت ثبت کند،
// اما نمی‌تواند مبلغ شهریه/تخفیف/تنظیمات مالی را تغییر دهد.
$canManage = !is_secretary(); // مدیر: تعریف شهریه، حذف شهریه، ثبت پرداخت دستی

$settings = get_settings();
$appName  = $settings['app_name'] ?? 'آموزشگاه زبان';
$user     = current_user();
$acc      = new Accounting($pdo);
$flash = ''; $errors = [];

// نکته: $methodLabels (روش‌های پرداخت) دیگر در این صفحه لازم نیست، چون
// ثبت پرداخت به admin/accounting_search.php منتقل شد.
$categoryLabels = [
    'book' => 'شهریه کتاب', 'handout' => 'جزوه', 'makeup_exam' => 'امتحان جبرانی',
    'registration' => 'ثبت‌نام', 'other' => 'سایر',
];

// =====================================================
// ثبت ردیف صورتحساب جدید (شهریه + هر تعداد هزینه‌ی جانبی، یک‌جا)
// پیش‌فرض: برای کل دانش‌آموزان فعال کلاس انتخاب‌شده.
// حالت استثنا: فقط برای یک دانش‌آموز مشخص (تخفیف/هزینه‌ی ویژه/تنظیم فردی).
// فقط مدیر — طبق الزام کسب‌وکار.
// =====================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_billing') {
    if (!$canManage) { redirect('admin/tuitions.php'); }

    $scope       = $_POST['scope'] ?? 'class'; // class | student
    $classId     = (int)($_POST['class_id'] ?? 0);
    $studentId   = (int)($_POST['student_id'] ?? 0);
    $notes       = trim($_POST['notes'] ?? '');

    if ($classId <= 0) {
        $errors[] = 'کلاس را انتخاب کنید.';
    }
    if ($scope === 'student' && $studentId <= 0) {
        $errors[] = 'دانش‌آموز را انتخاب کنید.';
    }

    // ساخت لیست آیتم‌های صورتحساب از فرم
    $items = [];

    $includeTuition = isset($_POST['include_tuition']);
    if ($includeTuition) {
        $tuitionAmount  = (int)($_POST['tuition_amount'] ?? 0);
        $tuitionTitle   = trim($_POST['tuition_title'] ?? '');
        $startDateInput = $_POST['start_date'] ?? '';

        if ($tuitionAmount <= 0) $errors[] = 'مبلغ شهریه باید بزرگ‌تر از صفر باشد.';
        if ($tuitionTitle === '') $errors[] = 'عنوان شهریه را وارد کنید (مثلاً «ترم پاییز» یا «خانواده ۱»).';
        if (!$startDateInput || !strtotime($startDateInput)) $errors[] = 'تاریخ شهریه معتبر نیست.';

        if (!$errors) {
            $items[] = [
                'kind' => 'tuition', 'amount' => $tuitionAmount,
                'title' => $tuitionTitle, 'start_date' => $startDateInput,
            ];
        }
    }

    // ردیف‌های هزینه‌ی جانبی (کتاب/جزوه/امتحان جبرانی/سایر) — چند مورد هم‌زمان
    $feeTypeIds    = $_POST['fee_type_id'] ?? [];
    $feeAmounts    = $_POST['fee_amount'] ?? [];
    $feeDescs      = $_POST['fee_description'] ?? [];
    $feeDueDates   = $_POST['fee_due_date'] ?? [];

    foreach ($feeTypeIds as $idx => $feeTypeId) {
        $feeTypeId = (int)$feeTypeId;
        $amount    = (int)($feeAmounts[$idx] ?? 0);
        if ($feeTypeId <= 0 || $amount <= 0) continue; // ردیف خالی/ناقص را نادیده بگیر

        $items[] = [
            'kind'        => 'fee',
            'fee_type_id' => $feeTypeId,
            'amount'      => $amount,
            'description' => trim($feeDescs[$idx] ?? '') ?: null,
            'due_date'    => !empty($feeDueDates[$idx]) ? $feeDueDates[$idx] : null,
        ];
    }

    if (!$items && !$errors) {
        $errors[] = 'حداقل یک ردیف (شهریه یا هزینه‌ی جانبی) را وارد کنید.';
    }

    if (!$errors) {
        try {
            $result = $acc->createBillingEntry(
                $classId,
                $scope === 'student' ? $studentId : null,
                $items,
                $notes ?: null,
                $user['id']
            );

            $parts = [];
            if ($result['tuition_ids']) $parts[] = count($result['tuition_ids']) . ' شهریه';
            if ($result['charge_ids'])  $parts[] = count($result['charge_ids']) . ' هزینه‌ی جانبی';

            $flash = 'ثبت شد برای ' . $result['student_count'] . ' دانش‌آموز: ' . implode(' و ', $parts) . '. پیامک اطلاع‌رسانی برای والدین ارسال شد.';
            if ($result['skipped_students']) {
                $flash .= ' (' . count($result['skipped_students']) . ' دانش‌آموز از قبل دقیقاً همین عنوان شهریه را برای این کلاس داشتند و برای آن‌ها دوباره ثبت نشد؛ برای آن‌ها فقط هزینه‌های جانبی ثبت شد.)';
            }
        } catch (Throwable $e) {
            // اگر پیام خطا مربوط به UNIQUE KEY قدیمی روی tuitions باشد (رفع‌شده
            // در includes/Accounting.php)، همان پیام راهنما را مستقیماً نمایش
            // می‌دهیم تا مدیر بداند دقیقاً چه migration ای را باید اجرا کند.
            if (str_starts_with($e->getMessage(), 'DUPLICATE_KEY_CONSTRAINT:')) {
                $errors[] = trim(substr($e->getMessage(), strlen('DUPLICATE_KEY_CONSTRAINT:')));
            } else {
                $errors[] = 'خطا در ثبت صورتحساب. لطفاً دوباره تلاش کنید.';
            }
        }
    }
}

// =====================================================
// حذف شهریه — فقط مدیر (رکورد مالی هرگز حذف نمی‌شود مگر توسط مدیر و با ثبت در لاگ)
// =====================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_tuition') {
    if (!$canManage) { redirect('admin/tuitions.php'); }
    $tuitionId = (int)($_POST['tuition_id'] ?? 0);
    if ($tuitionId > 0) {
        $acc->log('tuition', $tuitionId, 'delete', $user['id'], []);
        $pdo->exec("DELETE FROM tuitions WHERE id=" . $tuitionId);
        $flash = 'شهریه حذف شد.';
    }
}

// =====================================================
// نکته: بخش «ثبت پرداخت دستی» طبق تصمیم کسب‌وکار از این صفحه حذف و به
// admin/accounting_search.php منتقل شد (پروفایل مالی متمرکز هر دانش‌آموز).
// این صفحه (شهریه) اکنون فقط برای تعریف/ویرایش/حذف رکوردهای شهریه است،
// نه ثبت پرداخت. محدودیت دسترسی قبلی حفظ شده: فقط مدیر می‌تواند پرداخت
// ثبت کند؛ منشی همچنان فقط دسترسی خواندنی مالی دارد.
// =====================================================

// =====================================================
// داده‌های مورد نیاز فرم
// =====================================================
$classes  = $pdo->query("SELECT id, name FROM classes WHERE is_active=1 ORDER BY name")->fetchAll();
$feeTypesAll = $pdo->query("SELECT * FROM fee_types WHERE is_active=1 ORDER BY name")->fetchAll();

// =====================================================
// نگاشت کلاس -> دانش‌آموزان عضو آن (برای فیلتر کردن لیست دانش‌آموز در
// حالت «فقط یک دانش‌آموز» بر اساس کلاس انتخاب‌شده، بدون نیاز به بارگذاری
// مجدد صفحه؛ فقط دانش‌آموزان فعالِ همان کلاس نمایش داده می‌شوند)
// =====================================================
$classStudentsMap = []; // classId => [ [id, full_name], ... ]
$csStmt = $pdo->query("
    SELECT cs.class_id, s.id, s.full_name
    FROM class_students cs
    JOIN students s ON s.id = cs.student_id
    WHERE cs.is_active = 1 AND s.is_active = 1
    ORDER BY s.full_name
");
foreach ($csStmt->fetchAll() as $row) {
    $classStudentsMap[(int)$row['class_id']][] = ['id' => (int)$row['id'], 'name' => $row['full_name']];
}

$pdo->exec("UPDATE tuition_installments SET status='overdue' WHERE status='pending' AND due_date < CURDATE()");

// توجه: از این پس هر شهریه دقیقاً یک ردیف قسط دارد (بدون مفهوم قسط‌بندی
// در تجربه‌ی کاربری). اگر شهریه‌ای از قبل (پیش از این تغییر) چند قسط
// داشته باشد، اینجا فقط اولین قسط آن را برای نمایش یک‌جا در نظر می‌گیریم
// تا نمایش تکراری نشود؛ سایر اقساط قدیمی همچنان در دیتابیس محفوظ می‌مانند.
$tuitions = $pdo->query("
    SELECT t.*, s.full_name AS student_name, s.avatar AS student_avatar, c.name AS class_name,
        ti.id AS installment_id, ti.amount AS installment_amount, ti.amount_paid, ti.discount_amount, ti.status AS installment_status, ti.due_date
    FROM tuitions t
    JOIN students s ON s.id = t.student_id
    JOIN classes c ON c.id = t.class_id
    LEFT JOIN tuition_installments ti ON ti.id = (
        SELECT ti2.id FROM tuition_installments ti2 WHERE ti2.tuition_id = t.id ORDER BY ti2.installment_number LIMIT 1
    )
    ORDER BY t.created_at DESC
")->fetchAll();
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" class="<?= html_theme_class() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>حسابداری و شهریه | <?= e($appName) ?></title>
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
            <a href="<?= is_secretary() ? '../secretary/dashboard.php' : 'dashboard.php' ?>" class="text-zinc-400">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
            </a>
            <h1 class="text-white text-base font-medium flex-1">حسابداری و شهریه</h1>
        </header>

        <!-- میانبرهای زیرماژول‌های حسابداری -->
        <div class="px-5 pt-5 grid grid-cols-2 gap-2">
            <a href="charges.php" class="bg-white dark:bg-zinc-800 rounded-xl border border-zinc-200 dark:border-zinc-700 px-3 py-2.5 text-xs text-zinc-700 dark:text-zinc-300 text-center">هزینه‌های جانبی</a>
            <a href="fee_types.php" class="bg-white dark:bg-zinc-800 rounded-xl border border-zinc-200 dark:border-zinc-700 px-3 py-2.5 text-xs text-zinc-700 dark:text-zinc-300 text-center">انواع هزینه</a>
            <?php if ($canManage): ?>
            <a href="discounts.php" class="bg-white dark:bg-zinc-800 rounded-xl border border-zinc-200 dark:border-zinc-700 px-3 py-2.5 text-xs text-zinc-700 dark:text-zinc-300 text-center">تخفیف‌ها</a>
            <a href="student_discounts.php" class="bg-white dark:bg-zinc-800 rounded-xl border border-zinc-200 dark:border-zinc-700 px-3 py-2.5 text-xs text-zinc-700 dark:text-zinc-300 text-center">تخفیف دائمی دانش‌آموز</a>
            <a href="book_discounts.php" class="bg-white dark:bg-zinc-800 rounded-xl border border-zinc-200 dark:border-zinc-700 px-3 py-2.5 text-xs text-zinc-700 dark:text-zinc-300 text-center">تخفیف دائمی شهریه کتاب</a>
            <?php endif; ?>
            <a href="cash_register.php" class="bg-white dark:bg-zinc-800 rounded-xl border border-zinc-200 dark:border-zinc-700 px-3 py-2.5 text-xs text-zinc-700 dark:text-zinc-300 text-center">گزارش صندوق</a>
            <a href="withdrawn_debtors.php" class="bg-white dark:bg-zinc-800 rounded-xl border border-zinc-200 dark:border-zinc-700 px-3 py-2.5 text-xs text-zinc-700 dark:text-zinc-300 text-center">بدهکاران انصرافی</a>
            <a href="accounting_search.php" class="bg-white dark:bg-zinc-800 rounded-xl border border-zinc-200 dark:border-zinc-700 px-3 py-2.5 text-xs text-zinc-700 dark:text-zinc-300 text-center">جستجوی حسابداری</a>
            <?php if ($canManage): ?>
            <a href="expenses.php" class="bg-white dark:bg-zinc-800 rounded-xl border border-zinc-200 dark:border-zinc-700 px-3 py-2.5 text-xs text-zinc-700 dark:text-zinc-300 text-center">هزینه‌های آموزشگاه</a>
            <a href="salaries.php" class="bg-white dark:bg-zinc-800 rounded-xl border border-zinc-200 dark:border-zinc-700 px-3 py-2.5 text-xs text-zinc-700 dark:text-zinc-300 text-center">حقوق معلمان</a>
            <a href="financial_reports.php" class="col-span-2 bg-zinc-900 dark:bg-white text-white dark:text-zinc-900 rounded-xl px-3 py-2.5 text-xs text-center font-medium">گزارش‌های مالی و خروجی اکسل/PDF</a>
            <a href="backup.php" class="col-span-2 bg-red-600 text-white rounded-xl px-3 py-2.5 text-xs text-center font-medium">بک‌آپ و بازیابی حسابداری</a>
            <?php endif; ?>
        </div>

        <?php if ($flash): ?>
        <div class="mx-5 mt-4 bg-green-50 dark:bg-green-900/20 text-green-600 dark:text-green-400 text-xs rounded-xl px-4 py-3"><?= e($flash) ?></div>
        <?php endif; ?>
        <?php if ($errors): ?>
        <div class="mx-5 mt-4 bg-red-50 dark:bg-red-900/20 text-red-600 dark:text-red-400 text-xs rounded-xl px-4 py-3"><?= e(implode(' ', $errors)) ?></div>
        <?php endif; ?>

        <?php if (!$canManage): ?>
        <div class="mx-5 mt-4 bg-amber-50 dark:bg-amber-900/20 text-amber-600 dark:text-amber-400 text-xs rounded-xl px-4 py-3">
            شما به‌عنوان منشی فقط دسترسی خواندنی به بخش مالی دارید. برای مشاهده‌ی مانده‌حساب و تاریخچه‌ی پرداخت‌ها به <a href="accounting_search.php" class="underline">جستجوی حسابداری</a> بروید. ثبت شهریه‌ی جدید، ثبت پرداخت، ویرایش، و حذف رکوردهای مالی فقط توسط مدیر انجام می‌شود.
        </div>
        <?php endif; ?>

        <?php if ($canManage): ?>
        <!-- فرم ثبت صورتحساب جدید (شهریه + هزینه‌های جانبی، به‌صورت گروهی برای کل کلاس) -->
        <div class="px-5 pt-5">
            <h2 class="text-xs font-medium text-zinc-500 dark:text-zinc-400 mb-3">ثبت صورتحساب جدید</h2>
            <form method="POST" id="billingForm" class="bg-white dark:bg-zinc-800 rounded-2xl border border-zinc-200 dark:border-zinc-700 p-4 space-y-4">
                <input type="hidden" name="action" value="save_billing">

                <!-- انتخاب دامنه: کل کلاس (پیش‌فرض) یا یک دانش‌آموز خاص (استثنا) -->
                <div>
                    <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">این صورتحساب برای چه کسی ثبت شود؟</label>
                    <div class="flex gap-2 bg-zinc-100 dark:bg-zinc-900 rounded-xl p-1">
                        <label class="flex-1 text-center text-xs rounded-lg py-2 cursor-pointer text-zinc-500 dark:text-zinc-400 transition-colors
                            has-[:checked]:bg-blue-500 has-[:checked]:text-white has-[:checked]:font-medium has-[:checked]:shadow-sm">
                            <input type="radio" name="scope" value="class" checked class="hidden" onclick="toggleScope('class')"> کل یک کلاس (پیش‌فرض)
                        </label>
                        <label class="flex-1 text-center text-xs rounded-lg py-2 cursor-pointer text-zinc-500 dark:text-zinc-400 transition-colors
                            has-[:checked]:bg-blue-500 has-[:checked]:text-white has-[:checked]:font-medium has-[:checked]:shadow-sm">
                            <input type="radio" name="scope" value="student" class="hidden" onclick="toggleScope('student')"> فقط یک دانش‌آموز (استثنا)
                        </label>
                    </div>
                    <p class="text-[10px] text-zinc-400 mt-1">حالت «کل کلاس» به‌صورت خودکار برای همه‌ی دانش‌آموزان فعال آن کلاس ثبت می‌شود؛ نیازی به انتخاب تک‌تک دانش‌آموزان نیست. از حالت «فقط یک دانش‌آموز» برای تخفیف یا هزینه‌ی ویژه‌ی یک نفر استفاده کنید.</p>
                </div>

                <div id="classField">
                    <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5" id="classFieldLabel">کلاس</label>
                    <input type="text" id="classSearchBox" placeholder="جستجوی کلاس..." autocomplete="off"
                        class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2 text-sm text-zinc-900 dark:text-white outline-none mb-1.5">
                    <select name="class_id" id="classSelect" onchange="onClassChange()"
                        class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                        <option value="">انتخاب کنید</option>
                        <?php foreach ($classes as $c): ?>
                        <option value="<?= (int)$c['id'] ?>" data-name="<?= e($c['name']) ?>"><?= e($c['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div id="studentField" class="hidden">
                    <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">دانش‌آموز</label>
                    <input type="text" id="studentSearchBox" placeholder="جستجوی دانش‌آموز..." autocomplete="off"
                        class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2 text-sm text-zinc-900 dark:text-white outline-none mb-1.5">
                    <select name="student_id" id="studentSelect"
                        class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                        <option value="">ابتدا کلاس را از بالا انتخاب کنید</option>
                    </select>
                    <p class="text-[10px] text-zinc-400 mt-1" id="studentFieldHint">فقط دانش‌آموزان فعالِ همان کلاسی که در فیلد «کلاس» بالا انتخاب کرده‌اید نمایش داده می‌شوند.</p>
                </div>

                <p class="text-[10px] text-zinc-400">اگر دانش‌آموزی تخفیف دائمی در پروفایلش داشته باشد، آن تخفیف به‌طور خودکار روی شهریه‌ی تازه‌ساخته‌شده اعمال می‌شود؛ نیازی به وارد کردن دوباره‌ی تخفیف نیست. برای تنظیم تخفیف دائمی به <a href="student_discounts.php" class="underline">تخفیف‌های دائمی دانش‌آموزان</a> بروید.</p>

                <hr class="border-zinc-100 dark:border-zinc-700">

                <!-- ردیف شهریه (اختیاری در همین فرم) -->
                <div class="bg-zinc-50 dark:bg-zinc-900 rounded-xl p-3">
                    <label class="flex items-center gap-2 text-xs font-medium text-zinc-700 dark:text-zinc-300 mb-2">
                        <input type="checkbox" name="include_tuition" id="includeTuition" onclick="toggleTuitionFields(this.checked)">
                        افزودن ردیف شهریه
                    </label>
                    <div id="tuitionFields" class="hidden space-y-3">
                        <div>
                            <label class="block text-[11px] text-zinc-500 dark:text-zinc-400 mb-1">عنوان شهریه</label>
                            <input type="text" name="tuition_title" placeholder="مثلاً «ترم پاییز»، «خانواده ۱»، «دوره مکالمه»"
                                class="w-full bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-lg px-3 py-2 text-sm text-zinc-900 dark:text-white outline-none">
                        </div>
                        <div>
                            <label class="block text-[11px] text-zinc-500 dark:text-zinc-400 mb-1">مبلغ شهریه (تومان)</label>
                            <input type="number" name="tuition_amount" min="1000" dir="ltr" placeholder="مثلاً 3000000"
                                class="w-full bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-lg px-3 py-2 text-sm text-zinc-900 dark:text-white outline-none">
                        </div>
                        <div>
                            <label class="block text-[11px] text-zinc-500 dark:text-zinc-400 mb-1">تاریخ</label>
                            <input type="date" name="start_date" dir="ltr"
                                class="w-full bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-lg px-3 py-2 text-sm text-zinc-900 dark:text-white outline-none">
                        </div>
                    </div>
                </div>

                <!-- ردیف‌های هزینه‌ی جانبی (کتاب، جزوه، امتحان جبرانی، سایر) — چند مورد هم‌زمان -->
                <div>
                    <div class="flex items-center justify-between mb-2">
                        <label class="text-xs font-medium text-zinc-700 dark:text-zinc-300">هزینه‌های جانبی (کتاب، جزوه، امتحان جبرانی، سایر)</label>
                        <button type="button" onclick="addFeeRow()" class="text-[11px] text-blue-500">+ افزودن ردیف</button>
                    </div>
                    <div id="feeRows" class="space-y-2"></div>
                    <template id="feeRowTemplate">
                        <div class="fee-row bg-zinc-50 dark:bg-zinc-900 rounded-xl p-3 space-y-2 relative">
                            <button type="button" onclick="this.closest('.fee-row').remove()" class="absolute left-2 top-2 text-red-400 text-xs">حذف</button>
                            <div>
                                <label class="block text-[11px] text-zinc-500 dark:text-zinc-400 mb-1">نوع هزینه</label>
                                <select name="fee_type_id[]" class="w-full bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-lg px-3 py-2 text-sm text-zinc-900 dark:text-white outline-none">
                                    <option value="">انتخاب کنید</option>
                                    <?php foreach ($feeTypesAll as $ft): ?>
                                    <option value="<?= (int)$ft['id'] ?>" data-amount="<?= (int)($ft['default_amount'] ?? 0) ?>"><?= e($ft['name']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div>
                                <label class="block text-[11px] text-zinc-500 dark:text-zinc-400 mb-1">مبلغ (تومان)</label>
                                <input type="number" name="fee_amount[]" min="0" dir="ltr"
                                    class="w-full bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-lg px-3 py-2 text-sm text-zinc-900 dark:text-white outline-none">
                            </div>
                            <div>
                                <label class="block text-[11px] text-zinc-500 dark:text-zinc-400 mb-1">توضیحات (اختیاری)</label>
                                <input type="text" name="fee_description[]"
                                    class="w-full bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-lg px-3 py-2 text-sm text-zinc-900 dark:text-white outline-none">
                            </div>
                            <div>
                                <label class="block text-[11px] text-zinc-500 dark:text-zinc-400 mb-1">سررسید (اختیاری)</label>
                                <input type="date" name="fee_due_date[]" dir="ltr"
                                    class="w-full bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-lg px-3 py-2 text-sm text-zinc-900 dark:text-white outline-none">
                            </div>
                        </div>
                    </template>
                    <p class="text-[10px] text-zinc-400 mt-1">برای تعریف نوع هزینه‌ی جدید به صفحه‌ی <a href="fee_types.php" class="underline">انواع هزینه</a> بروید.</p>
                </div>

                <div>
                    <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">یادداشت کلی (اختیاری)</label>
                    <input type="text" name="notes"
                        class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                </div>

                <button type="submit" class="w-full bg-zinc-900 dark:bg-white text-white dark:text-zinc-900 rounded-xl py-2.5 text-sm font-medium">
                    ثبت صورتحساب و ارسال پیامک به والدین
                </button>
            </form>
        </div>
        <?php endif; ?>

        <!-- لیست شهریه‌های ثبت‌شده -->
        <div class="px-5 pt-6">
            <h2 class="text-xs font-medium text-zinc-500 dark:text-zinc-400 mb-3">شهریه‌های ثبت‌شده (<?= count($tuitions) ?>)</h2>

            <?php if ($tuitions): ?>
            <div class="relative mb-3">
                <input type="text" id="tuitionSearchBox" placeholder="جستجوی نام دانش‌آموز یا کلاس..." autocomplete="off"
                    class="w-full bg-zinc-100 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl pr-10 pl-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                <svg class="w-4 h-4 text-zinc-400 absolute right-3 top-1/2 -translate-y-1/2" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/></svg>
            </div>
            <p id="tuitionNoResults" class="hidden bg-zinc-50 dark:bg-zinc-800 rounded-xl px-4 py-8 text-center text-xs text-zinc-400 mb-3">موردی با این جستجو یافت نشد.</p>
            <?php else: ?>
            <div class="bg-zinc-50 dark:bg-zinc-800 rounded-xl px-4 py-6 text-center text-xs text-zinc-400">
                هنوز شهریه‌ای ثبت نشده است.
            </div>
            <?php endif; ?>

            <div class="space-y-3" id="tuitionList">
                <?php foreach ($tuitions as $t):
                    $statusLabel = ['pending' => 'پرداخت‌نشده', 'partial' => 'پرداخت جزئی', 'paid' => 'پرداخت‌شده', 'overdue' => 'معوق'][$t['installment_status'] ?? 'pending'] ?? 'پرداخت‌نشده';
                    $statusColor = ['pending' => 'text-red-500', 'partial' => 'text-amber-500', 'paid' => 'text-green-500', 'overdue' => 'text-red-500'][$t['installment_status'] ?? 'pending'] ?? 'text-red-500';
                    $originalAmount = (int)($t['installment_amount'] ?? $t['total_amount']);
                    $discountAmount = (int)($t['discount_amount'] ?? 0);
                    $finalAmount    = max(0, $originalAmount - $discountAmount);
                    $paidAmount     = (int)($t['amount_paid'] ?? 0);
                    $remaining      = max(0, $finalAmount - $paidAmount);
                    $displayTitle   = $t['title'] ?: ('شهریه — ' . $t['class_name']);
                ?>
                <div class="bg-white dark:bg-zinc-800 rounded-2xl border border-zinc-200 dark:border-zinc-700 p-4 tuition-card"
                    data-name="<?= e(mb_strtolower($t['student_name'] . ' ' . $t['class_name'])) ?>">
                    <div class="flex items-center justify-between mb-2">
                        <div>
                            <p class="text-sm font-medium text-zinc-900 dark:text-white"><?= e($displayTitle) ?></p>
                            <p class="text-xs text-zinc-500 dark:text-zinc-400"><?= student_identity_html($t['student_avatar'] ?? null, $t['student_name'], 'sm') ?> · <?= e($t['class_name']) ?></p>
                            <p class="text-[10px] text-zinc-400">ثبت‌شده در <?= gregorianToJalali($t['created_at']) ?></p>
                        </div>
                        <div class="text-left">
                            <p class="text-sm font-bold text-zinc-900 dark:text-white" dir="ltr"><?= number_format($finalAmount) ?> ت</p>
                            <p class="text-[10px] <?= $statusColor ?>">(<?= $statusLabel ?>)</p>
                        </div>
                    </div>

                    <?php if ($discountAmount > 0): ?>
                    <div class="bg-green-50 dark:bg-green-900/20 rounded-lg px-3 py-2 text-[11px] mb-2 space-y-0.5">
                        <div class="flex items-center justify-between text-zinc-600 dark:text-zinc-300">
                            <span>مبلغ اصلی شهریه</span>
                            <span dir="ltr"><?= number_format($originalAmount) ?> ت</span>
                        </div>
                        <div class="flex items-center justify-between text-green-600 dark:text-green-400">
                            <span>تخفیف اعمال‌شده</span>
                            <span dir="ltr">-<?= number_format($discountAmount) ?> ت</span>
                        </div>
                        <div class="flex items-center justify-between text-zinc-800 dark:text-white font-medium">
                            <span>مبلغ نهایی شهریه</span>
                            <span dir="ltr"><?= number_format($finalAmount) ?> ت</span>
                        </div>
                    </div>
                    <?php endif; ?>

                    <?php if (($t['installment_status'] ?? 'pending') !== 'paid'): ?>
                    <p class="text-[10px] text-zinc-400 mt-2">
                        برای ثبت پرداخت، به <a href="accounting_search.php?q=<?= urlencode($t['student_name']) ?>" class="underline text-blue-500">جستجوی حسابداری</a> بروید.
                    </p>
                    <?php endif; ?>

                    <?php if ($canManage): ?>
                    <div class="flex items-center gap-3 mt-3">
                        <a href="tuition_edit.php?tuition_id=<?= (int)$t['id'] ?>" class="text-blue-500 text-xs">ویرایش شهریه</a>
                        <form method="POST" onsubmit="return confirm('حذف این شهریه؟ این عمل قابل بازگشت نیست.');">
                            <input type="hidden" name="action" value="delete_tuition">
                            <input type="hidden" name="tuition_id" value="<?= (int)$t['id'] ?>">
                            <button type="submit" class="text-red-500 text-xs">حذف شهریه</button>
                        </form>
                    </div>
                    <?php endif; ?>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
    <?= theme_toggle_script() ?>
    <script src="../assets/js/date-picker.js?v=1.5"></script>
    <script>
        // نکته: از (object) روی PHP array به‌جای JSON_FORCE_OBJECT استفاده
        // می‌شود تا فقط سطح بیرونی (نگاشت کلاس->دانش‌آموزان) به‌صورت آبجکت
        // جاوااسکریپت درآید، ولی لیست داخلی دانش‌آموزان هر کلاس همچنان یک
        // آرایه‌ی واقعی (برای کارکرد صحیح .forEach) باقی بماند.
        const CLASS_STUDENTS_MAP = <?= json_encode((object)$classStudentsMap, JSON_UNESCAPED_UNICODE) ?>;

        function toggleScope(scope) {
            document.getElementById('studentField').classList.toggle('hidden', scope !== 'student');
            document.getElementById('classFieldLabel').textContent = scope === 'student' ? 'کلاس (که این دانش‌آموز عضو آن است)' : 'کلاس';
            if (scope === 'student') onClassChange();
        }

        function toggleTuitionFields(checked) {
            document.getElementById('tuitionFields').classList.toggle('hidden', !checked);
        }

        function addFeeRow() {
            const tpl = document.getElementById('feeRowTemplate');
            const clone = tpl.content.cloneNode(true);
            document.getElementById('feeRows').appendChild(clone);
        }
        document.addEventListener('DOMContentLoaded', () => addFeeRow());

        // وقتی کلاس تغییر می‌کند: در حالت «فقط یک دانش‌آموز»، لیست دانش‌آموز
        // را فقط با اعضای فعال همین کلاس پر می‌کند (رفع باگ: پیش از این،
        // لیست دانش‌آموز شامل همه‌ی دانش‌آموزان سیستم بود، نه فقط اعضای کلاس)
        function onClassChange() {
            const classId = document.getElementById('classSelect').value;
            const studentSelect = document.getElementById('studentSelect');
            const hint = document.getElementById('studentFieldHint');
            studentSelect.innerHTML = '';

            if (!classId) {
                studentSelect.appendChild(new Option('ابتدا کلاس را از بالا انتخاب کنید', ''));
                return;
            }

            const members = CLASS_STUDENTS_MAP[classId] || [];
            if (members.length === 0) {
                studentSelect.appendChild(new Option('این کلاس هیچ دانش‌آموز فعالی ندارد', ''));
                if (hint) hint.textContent = 'این کلاس در حال حاضر هیچ عضو فعالی ندارد؛ ابتدا دانش‌آموز را از صفحه‌ی «کلاس‌ها» به این کلاس اضافه کنید.';
                return;
            }

            studentSelect.appendChild(new Option('انتخاب کنید', ''));
            members.forEach(m => studentSelect.appendChild(new Option(m.name, m.id)));
            if (hint) hint.textContent = 'فقط دانش‌آموزان فعالِ همین کلاس نمایش داده می‌شوند (' + members.length + ' نفر).';

            filterSelectOptions('studentSearchBox', 'studentSelect');
        }

        // فیلتر عمومی: با تایپ در جعبه‌ی جستجو، گزینه‌های select که شامل
        // متن تایپ‌شده نیستند مخفی می‌شوند
        function filterSelectOptions(searchBoxId, selectId) {
            const box = document.getElementById(searchBoxId);
            const select = document.getElementById(selectId);
            if (!box || !select) return;
            const q = box.value.trim().toLowerCase();

            Array.from(select.options).forEach(opt => {
                if (opt.value === '') { opt.hidden = false; return; }
                opt.hidden = !opt.text.toLowerCase().includes(q);
            });
        }

        document.getElementById('classSearchBox').addEventListener('input', () => filterSelectOptions('classSearchBox', 'classSelect'));
        document.getElementById('studentSearchBox').addEventListener('input', () => filterSelectOptions('studentSearchBox', 'studentSelect'));

        // جستجوی سریع در لیست شهریه‌های ثبت‌شده (بر اساس نام دانش‌آموز یا کلاس)
        var tuitionSearchBox = document.getElementById('tuitionSearchBox');
        if (tuitionSearchBox) {
            tuitionSearchBox.addEventListener('input', function () {
                var q = this.value.trim().toLowerCase();
                var cards = document.querySelectorAll('#tuitionList .tuition-card');
                var visibleCount = 0;
                cards.forEach(function (card) {
                    var match = card.getAttribute('data-name').indexOf(q) !== -1;
                    card.classList.toggle('hidden', !match);
                    if (match) visibleCount++;
                });
                var noResults = document.getElementById('tuitionNoResults');
                if (noResults) noResults.classList.toggle('hidden', visibleCount !== 0 || cards.length === 0);
            });
        }
    </script>
</body>
</html>
