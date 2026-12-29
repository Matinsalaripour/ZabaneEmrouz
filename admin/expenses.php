<?php
require_once __DIR__ . '/../config.php';
require_role(['admin']); // هزینه‌های آموزشگاه فقط توسط مدیر
require_once __DIR__ . '/../includes/Accounting.php';

$settings = get_settings();
$appName  = $settings['app_name'] ?? 'آموزشگاه زبان';
$user     = current_user();
$acc      = new Accounting($pdo);
$flash = ''; $errors = [];

$categoryLabels = [
    'rent' => 'اجاره', 'electricity' => 'برق', 'water' => 'آب', 'internet' => 'اینترنت',
    'telephone' => 'تلفن', 'advertising' => 'تبلیغات', 'books_purchase' => 'خرید کتاب', 'other' => 'سایر',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_expense') {
    $category    = $_POST['category'] ?? 'other';
    $title       = trim($_POST['title'] ?? '');
    $amount      = (int)($_POST['amount'] ?? 0);
    $expenseDate = $_POST['expense_date'] ?? '';
    $notes       = trim($_POST['notes'] ?? '');

    if (!array_key_exists($category, $categoryLabels)) $errors[] = 'دسته‌بندی نامعتبر است.';
    if ($title === '') $errors[] = 'عنوان هزینه الزامی است.';
    if ($amount <= 0) $errors[] = 'مبلغ باید بزرگ‌تر از صفر باشد.';
    if (!$expenseDate || !strtotime($expenseDate)) $errors[] = 'تاریخ معتبر نیست.';

    if (!$errors) {
        $stmt = $pdo->prepare("
            INSERT INTO expenses (category, title, amount, expense_date, notes, created_by)
            VALUES (?,?,?,?,?,?)
        ");
        $stmt->execute([$category, $title, $amount, $expenseDate, $notes ?: null, $user['id']]);
        $newId = (int)$pdo->lastInsertId();
        $acc->log('expense', $newId, 'create', $user['id'], ['category' => $category, 'amount' => $amount]);
        $flash = 'هزینه با موفقیت ثبت شد.';
    }
}

// حذف نرم (رکورد مالی هرگز واقعاً پاک نمی‌شود)
if (isset($_GET['delete'])) {
    $id = (int)$_GET['delete'];
    $pdo->prepare("UPDATE expenses SET deleted_at = NOW() WHERE id=?")->execute([$id]);
    $acc->log('expense', $id, 'delete', $user['id'], []);
    redirect('admin/expenses.php');
}

// مجموع هزینه‌های این ماه همیشه بر اساس کل رکوردها محاسبه می‌شود (مستقل
// از فیلتر جستجوی زیر) تا با فعال‌شدن جستجو تغییر نکند.
$allExpensesForTotal = $pdo->query("SELECT amount, expense_date FROM expenses WHERE deleted_at IS NULL")->fetchAll();
$totalThisMonth = 0;
$thisMonthPrefix = date('Y-m');
foreach ($allExpensesForTotal as $ex) {
    if (strpos($ex['expense_date'], $thisMonthPrefix) === 0) $totalThisMonth += (int)$ex['amount'];
}

// جستجو: بر اساس عنوان هزینه یا یادداشت — چون این لیست با گذشت زمان طولانی می‌شود
$expensesQ = trim($_GET['eq'] ?? '');
if ($expensesQ !== '') {
    $stmt = $pdo->prepare("SELECT * FROM expenses WHERE deleted_at IS NULL AND (title LIKE ? OR notes LIKE ?) ORDER BY expense_date DESC");
    $qLike = "%$expensesQ%";
    $stmt->execute([$qLike, $qLike]);
    $expenses = $stmt->fetchAll();
} else {
    $expenses = $pdo->query("SELECT * FROM expenses WHERE deleted_at IS NULL ORDER BY expense_date DESC")->fetchAll();
}
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" class="<?= html_theme_class() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>هزینه‌های آموزشگاه | <?= e($appName) ?></title>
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
            <h1 class="text-white text-base font-medium flex-1">هزینه‌های آموزشگاه</h1>
        </header>

        <?php if ($flash): ?>
        <div class="mx-5 mt-4 bg-green-50 dark:bg-green-900/20 text-green-600 dark:text-green-400 text-xs rounded-xl px-4 py-3"><?= e($flash) ?></div>
        <?php endif; ?>
        <?php if ($errors): ?>
        <div class="mx-5 mt-4 bg-red-50 dark:bg-red-900/20 text-red-600 dark:text-red-400 text-xs rounded-xl px-4 py-3"><?= e(implode(' ', $errors)) ?></div>
        <?php endif; ?>

        <div class="px-5 pt-5">
            <div class="bg-zinc-900 dark:bg-zinc-800 rounded-2xl p-4 mb-4 text-center">
                <p class="text-zinc-400 text-[11px] mb-1">مجموع هزینه‌های این ماه</p>
                <p class="text-white text-xl font-bold" dir="ltr"><?= number_format($totalThisMonth) ?> ت</p>
            </div>

            <h2 class="text-xs font-medium text-zinc-500 dark:text-zinc-400 mb-3">ثبت هزینه‌ی جدید</h2>
            <form method="POST" class="bg-white dark:bg-zinc-800 rounded-2xl border border-zinc-200 dark:border-zinc-700 p-4 space-y-3 mb-6">
                <input type="hidden" name="action" value="save_expense">
                <div>
                    <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">دسته‌بندی</label>
                    <select name="category" class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                        <?php foreach ($categoryLabels as $key => $label): ?>
                        <option value="<?= e($key) ?>"><?= e($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">عنوان</label>
                    <input type="text" name="title" required
                        class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                </div>
                <div>
                    <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">مبلغ (تومان)</label>
                    <input type="number" name="amount" min="1000" required dir="ltr"
                        class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                </div>
                <div>
                    <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">تاریخ</label>
                    <input type="date" name="expense_date" required value="<?= date('Y-m-d') ?>" dir="ltr"
                        class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                </div>
                <div>
                    <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">یادداشت (اختیاری)</label>
                    <input type="text" name="notes"
                        class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                </div>
                <button type="submit" class="w-full bg-zinc-900 dark:bg-white text-white dark:text-zinc-900 rounded-xl py-2.5 text-sm font-medium">ثبت هزینه</button>
            </form>

            <h2 class="text-xs font-medium text-zinc-500 dark:text-zinc-400 mb-3"><?= $expensesQ !== '' ? 'نتایج جستجو' : 'هزینه‌های ثبت‌شده' ?> (<?= count($expenses) ?>)</h2>
            <form method="GET" class="relative mb-3">
                <input type="text" name="eq" value="<?= e($expensesQ) ?>" placeholder="جستجو بر اساس عنوان یا یادداشت..."
                    class="w-full bg-zinc-100 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl pr-10 pl-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                <svg class="w-4 h-4 text-zinc-400 absolute right-3 top-1/2 -translate-y-1/2" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/></svg>
            </form>
            <?php if (!$expenses): ?>
            <div class="bg-zinc-50 dark:bg-zinc-800 rounded-xl px-4 py-6 text-center text-xs text-zinc-400"><?= $expensesQ !== '' ? 'موردی با این جستجو یافت نشد.' : 'هنوز هزینه‌ای ثبت نشده است.' ?></div>
            <?php endif; ?>
            <?php
            // رنگ اختصاصی هر دسته‌بندی هزینه، برای تشخیص سریع‌تر نوع هزینه در لیست
            $categoryColors = [
                'rent'           => ['badge' => 'bg-purple-50 dark:bg-purple-900/20 text-purple-600 dark:text-purple-400', 'border' => 'border-r-4 border-r-purple-500'],
                'electricity'    => ['badge' => 'bg-amber-50 dark:bg-amber-900/20 text-amber-600 dark:text-amber-400', 'border' => 'border-r-4 border-r-amber-500'],
                'water'          => ['badge' => 'bg-sky-50 dark:bg-sky-900/20 text-sky-600 dark:text-sky-400', 'border' => 'border-r-4 border-r-sky-500'],
                'internet'       => ['badge' => 'bg-indigo-50 dark:bg-indigo-900/20 text-indigo-600 dark:text-indigo-400', 'border' => 'border-r-4 border-r-indigo-500'],
                'telephone'      => ['badge' => 'bg-teal-50 dark:bg-teal-900/20 text-teal-600 dark:text-teal-400', 'border' => 'border-r-4 border-r-teal-500'],
                'advertising'    => ['badge' => 'bg-pink-50 dark:bg-pink-900/20 text-pink-600 dark:text-pink-400', 'border' => 'border-r-4 border-r-pink-500'],
                'books_purchase' => ['badge' => 'bg-orange-50 dark:bg-orange-900/20 text-orange-600 dark:text-orange-400', 'border' => 'border-r-4 border-r-orange-500'],
                'other'          => ['badge' => 'bg-zinc-100 dark:bg-zinc-700 text-zinc-500 dark:text-zinc-400', 'border' => 'border-r-4 border-r-zinc-400'],
            ];
            ?>
            <div class="space-y-2">
                <?php foreach ($expenses as $ex):
                    $catColor = $categoryColors[$ex['category']] ?? $categoryColors['other'];
                ?>
                <div class="bg-white dark:bg-zinc-800 rounded-xl border border-zinc-200 dark:border-zinc-700 <?= $catColor['border'] ?> p-3.5">
                    <div class="flex items-center justify-between">
                        <div>
                            <p class="text-sm text-zinc-900 dark:text-white"><?= e($ex['title']) ?></p>
                            <span class="text-[10px] font-medium px-2 py-0.5 rounded-full inline-block mt-1 <?= $catColor['badge'] ?>"><?= e($categoryLabels[$ex['category']] ?? $ex['category']) ?></span>
                            <p class="text-[10px] text-zinc-400 mt-1"><?= gregorianToJalali($ex['expense_date']) ?></p>
                        </div>
                        <p class="text-sm font-bold text-red-500" dir="ltr"><?= number_format((int)$ex['amount']) ?> ت</p>
                    </div>
                    <a href="?delete=<?= (int)$ex['id'] ?>" onclick="return confirm('این هزینه حذف شود؟');" class="text-red-500 text-[11px] mt-2 inline-block">حذف</a>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
    <?= theme_toggle_script() ?>
    <script src="../assets/js/date-picker.js?v=1.5"></script>
</body>
</html>
