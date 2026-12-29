<?php
declare(strict_types=1);
require_once __DIR__ . '/../config.php';
require_role(['admin']);

$settings = get_settings();
$appName  = $settings['app_name'] ?? 'آموزشگاه زبان';

// ---- CSRF ----
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];

function check_csrf(): void
{
    if (!isset($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'] ?? '', $_POST['csrf_token'])) {
        http_response_code(400);
        die('درخواست نامعتبر است.');
    }
}

// متغیرهای نمونه برای پیش‌نمایش
$sampleVars = [
    'student_name'       => 'علی رضایی',
    'class_name'         => 'زبان پایه ۱',
    'date'               => '۱۴۰۵/۰۴/۲۱',
    'minutes'            => '۱۰',
    'app_name'           => $appName,
    'book_title'         => 'English Result',
    'midterm_score'      => '۱۸.۵',
    'final_score'        => '۱۹',
    'class_activity_score' => '۲۰',
    'total_score'        => '۱۹.۲',
];

$errors  = [];
$success = null;

// ---- ذخیره ویرایش ----
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'update') {
    check_csrf();

    $id    = (int)($_POST['id'] ?? 0);
    $title = trim((string)($_POST['title'] ?? ''));
    $body  = trim((string)($_POST['body'] ?? ''));

    if ($id <= 0) {
        $errors[] = 'قالب نامعتبر است.';
    }
    if ($title === '') {
        $errors[] = 'عنوان الزامی است.';
    }
    if ($body === '') {
        $errors[] = 'متن پیامک نمی‌تواند خالی باشد.';
    }
    if (mb_strlen($body) > 2000) {
        $errors[] = 'متن پیامک بیش از حد طولانی است.';
    }

    if (!$errors) {
        $stmt = $pdo->prepare("UPDATE sms_templates SET title = ?, body = ? WHERE id = ?");
        $stmt->execute([$title, $body, $id]);
        header('Location: sms_templates.php?updated=1');
        exit;
    }
}

// ---- افزودن قالب جدید (اختیاری) ----
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'create') {
    check_csrf();

    $key       = trim((string)($_POST['key'] ?? ''));
    $title     = trim((string)($_POST['title'] ?? ''));
    $body      = trim((string)($_POST['body'] ?? ''));
    $variables = trim((string)($_POST['variables'] ?? ''));

    if (!preg_match('/^[a-z0-9_]{2,50}$/', $key)) {
        $errors[] = 'کلید قالب باید فقط شامل حروف انگلیسی کوچک، عدد و آندرلاین باشد.';
    }
    if ($title === '') $errors[] = 'عنوان الزامی است.';
    if ($body === '')  $errors[] = 'متن پیامک الزامی است.';

    if (!$errors) {
        $check = $pdo->prepare("SELECT COUNT(*) FROM sms_templates WHERE `key` = ?");
        $check->execute([$key]);
        if ((int)$check->fetchColumn() > 0) {
            $errors[] = 'این کلید قبلاً استفاده شده است.';
        }
    }

    if (!$errors) {
        $stmt = $pdo->prepare("INSERT INTO sms_templates (`key`, title, body, variables) VALUES (?, ?, ?, ?)");
        $stmt->execute([$key, $title, $body, $variables]);
        header('Location: sms_templates.php?created=1');
        exit;
    }
}

// ---- حذف قالب سفارشی ----
$protectedKeys = ['absence', 'lateness', 'midterm', 'final', 'birthday'];
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete') {
    check_csrf();
    $id = (int)($_POST['id'] ?? 0);

    $stmt = $pdo->prepare("SELECT `key` FROM sms_templates WHERE id = ?");
    $stmt->execute([$id]);
    $key = $stmt->fetchColumn();

    if ($key && !in_array($key, $protectedKeys, true)) {
        $pdo->prepare("DELETE FROM sms_templates WHERE id = ?")->execute([$id]);
        header('Location: sms_templates.php?deleted=1');
        exit;
    } else {
        $errors[] = 'این قالب سیستمی است و قابل حذف نیست.';
    }
}

// ---- گرفتن لیست قالب‌ها ----
$templates = $pdo->query("SELECT * FROM sms_templates ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);

// ---- حالت ویرایش ----
$editId = isset($_GET['edit']) ? (int)$_GET['edit'] : null;
$editTemplate = null;
if ($editId) {
    foreach ($templates as $t) {
        if ((int)$t['id'] === $editId) {
            $editTemplate = $t;
            break;
        }
    }
}
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" class="<?= html_theme_class() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>قالب‌های پیامک | <?= e($appName) ?></title>
    <link href="../assets/css/style.css" rel="stylesheet">
    <link href="../assets/css/admin-desktop-scale.css?v=<?= (int)filemtime(__DIR__ . '/../assets/css/admin-desktop-scale.css') ?>" rel="stylesheet">
    <script src="../assets/js/tailwind.js"></script>
    <script>tailwind.config = { darkMode: 'class' };</script>
</head>
<body class="bg-zinc-100 dark:bg-zinc-950">
    <div class="max-w-md mx-auto min-h-screen bg-white dark:bg-zinc-900 pb-24">

        <!-- Header -->
        <header class="bg-gradient-to-b from-zinc-900 to-zinc-800 dark:from-zinc-950 dark:to-zinc-900 px-5 pt-12 pb-6 flex items-center gap-3">
            <a href="dashboard.php" class="w-9 h-9 rounded-full bg-zinc-800 flex items-center justify-center text-zinc-300 hover:text-white transition-colors shrink-0">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7"/></svg>
            </a>
            <div>
                <h1 class="text-white text-sm font-medium">قالب‌های پیامک</h1>
                <p class="text-zinc-400 text-xs mt-0.5">مدیریت متن پیامک‌های سیستمی</p>
            </div>
        </header>

        <div class="px-5 mt-5 space-y-4">

            <?php if (isset($_GET['updated'])): ?>
                <div class="bg-green-50 dark:bg-green-900/20 border border-green-200 dark:border-green-800 text-green-700 dark:text-green-400 text-sm rounded-xl px-4 py-3">قالب با موفقیت به‌روزرسانی شد.</div>
            <?php endif; ?>
            <?php if (isset($_GET['created'])): ?>
                <div class="bg-green-50 dark:bg-green-900/20 border border-green-200 dark:border-green-800 text-green-700 dark:text-green-400 text-sm rounded-xl px-4 py-3">قالب جدید ایجاد شد.</div>
            <?php endif; ?>
            <?php if (isset($_GET['deleted'])): ?>
                <div class="bg-green-50 dark:bg-green-900/20 border border-green-200 dark:border-green-800 text-green-700 dark:text-green-400 text-sm rounded-xl px-4 py-3">قالب حذف شد.</div>
            <?php endif; ?>
            <?php foreach ($errors as $err): ?>
                <div class="bg-red-50 dark:bg-red-900/20 border border-red-200 dark:border-red-800 text-red-600 dark:text-red-400 text-sm rounded-xl px-4 py-3"><?= e($err) ?></div>
            <?php endforeach; ?>

            <?php if ($editTemplate): ?>
                <!-- ===== فرم ویرایش ===== -->
                <div class="bg-white dark:bg-zinc-800 rounded-2xl border border-zinc-200 dark:border-zinc-700 p-4">
                    <div class="flex items-center justify-between mb-4">
                        <h2 class="text-sm font-medium text-zinc-800 dark:text-zinc-200">ویرایش قالب: <?= e($editTemplate['title']) ?></h2>
                        <span class="text-[11px] font-mono bg-zinc-100 dark:bg-zinc-700 text-zinc-500 dark:text-zinc-400 px-2 py-1 rounded-lg"><?= e($editTemplate['key']) ?></span>
                    </div>

                    <form method="POST" class="space-y-4">
                        <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                        <input type="hidden" name="action" value="update">
                        <input type="hidden" name="id" value="<?= (int)$editTemplate['id'] ?>">

                        <div>
                            <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">عنوان</label>
                            <input type="text" name="title" value="<?= e($editTemplate['title']) ?>" required maxlength="100"
                                class="w-full bg-zinc-100 dark:bg-zinc-900 border border-zinc-200 dark:border-zinc-700 rounded-xl px-3 py-2.5 text-sm text-zinc-900 dark:text-white outline-none focus:border-sky-500 transition-colors">
                        </div>

                        <?php if (!empty($editTemplate['variables'])): ?>
                        <div>
                            <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">متغیرهای قابل استفاده (برای درج، لمس کنید)</label>
                            <div class="flex flex-wrap gap-2">
                                <?php foreach (explode(',', $editTemplate['variables']) as $v): $v = trim($v); if ($v === '') continue; ?>
                                <button type="button" onclick="insertVar('<?= e($v) ?>')"
                                    class="text-[11px] font-mono bg-sky-50 dark:bg-sky-900/20 text-sky-600 dark:text-sky-400 border border-sky-200 dark:border-sky-800 rounded-lg px-2.5 py-1 hover:bg-sky-100 dark:hover:bg-sky-900/40 transition-colors">
                                    {<?= e($v) ?>}
                                </button>
                                <?php endforeach; ?>
                            </div>
                        </div>
                        <?php endif; ?>

                        <div>
                            <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">متن پیامک</label>
                            <textarea id="bodyInput" name="body" rows="5" required maxlength="2000" oninput="updatePreview()"
                                class="w-full bg-zinc-100 dark:bg-zinc-900 border border-zinc-200 dark:border-zinc-700 rounded-xl px-3 py-2.5 text-sm text-zinc-900 dark:text-white outline-none focus:border-sky-500 transition-colors leading-6"><?= e($editTemplate['body']) ?></textarea>
                            <p class="text-[11px] text-zinc-400 mt-1"><span id="charCount">0</span>/2000 کاراکتر</p>
                        </div>

                        <div>
                            <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">پیش‌نمایش با داده نمونه</label>
                            <div id="previewBox" class="bg-amber-50 dark:bg-amber-900/10 border border-amber-200 dark:border-amber-900/40 rounded-xl px-3 py-3 text-sm text-zinc-700 dark:text-zinc-300 leading-6 whitespace-pre-wrap min-h-[3rem]"></div>
                        </div>

                        <div class="flex gap-2 pt-2">
                            <button type="submit" class="flex-1 bg-sky-500 hover:bg-sky-600 text-white text-sm font-medium rounded-xl py-2.5 transition-colors">ذخیره تغییرات</button>
                            <a href="sms_templates.php" class="flex-1 text-center bg-zinc-100 dark:bg-zinc-700 text-zinc-600 dark:text-zinc-300 text-sm font-medium rounded-xl py-2.5 transition-colors">انصراف</a>
                        </div>
                    </form>
                </div>

                <script>
                    const sampleVars = <?= json_encode($sampleVars, JSON_UNESCAPED_UNICODE) ?>;

                    function updatePreview() {
                        const textarea = document.getElementById('bodyInput');
                        let text = textarea.value;
                        document.getElementById('charCount').textContent = text.length;
                        for (const key in sampleVars) {
                            text = text.split('{' + key + '}').join(sampleVars[key]);
                        }
                        document.getElementById('previewBox').textContent = text || '—';
                    }

                    function insertVar(name) {
                        const textarea = document.getElementById('bodyInput');
                        const start = textarea.selectionStart;
                        const end = textarea.selectionEnd;
                        const insertion = '{' + name + '}';
                        textarea.value = textarea.value.slice(0, start) + insertion + textarea.value.slice(end);
                        textarea.focus();
                        textarea.selectionStart = textarea.selectionEnd = start + insertion.length;
                        updatePreview();
                    }

                    updatePreview();
                </script>

            <?php else: ?>
                <!-- ===== لیست قالب‌ها ===== -->
                <div class="space-y-3">
                    <?php foreach ($templates as $t): ?>
                    <div class="bg-white dark:bg-zinc-800 rounded-2xl border border-zinc-200 dark:border-zinc-700 p-4">
                        <div class="flex items-start justify-between gap-2 mb-2">
                            <div>
                                <h3 class="text-sm font-medium text-zinc-800 dark:text-zinc-200"><?= e($t['title']) ?></h3>
                                <span class="text-[10px] font-mono text-zinc-400"><?= e($t['key']) ?></span>
                            </div>
                            <div class="flex gap-2 shrink-0">
                                <a href="?edit=<?= (int)$t['id'] ?>"
                                    class="text-[11px] bg-sky-50 dark:bg-sky-900/20 text-sky-600 dark:text-sky-400 border border-sky-200 dark:border-sky-800 rounded-lg px-3 py-1.5 hover:bg-sky-100 dark:hover:bg-sky-900/40 transition-colors">
                                    ویرایش
                                </a>
                                <?php if (!in_array($t['key'], $protectedKeys, true)): ?>
                                <form method="POST" onsubmit="return confirm('حذف این قالب؟');">
                                    <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                                    <input type="hidden" name="action" value="delete">
                                    <input type="hidden" name="id" value="<?= (int)$t['id'] ?>">
                                    <button type="submit" class="text-[11px] bg-red-50 dark:bg-red-900/20 text-red-500 dark:text-red-400 border border-red-200 dark:border-red-800 rounded-lg px-3 py-1.5 hover:bg-red-100 dark:hover:bg-red-900/40 transition-colors">
                                        حذف
                                    </button>
                                </form>
                                <?php endif; ?>
                            </div>
                        </div>
                        <p class="text-xs text-zinc-500 dark:text-zinc-400 leading-6 line-clamp-3"><?= e($t['body']) ?></p>
                        <?php if (!empty($t['variables'])): ?>
                        <div class="flex flex-wrap gap-1.5 mt-2">
                            <?php foreach (explode(',', $t['variables']) as $v): $v = trim($v); if ($v === '') continue; ?>
                            <span class="text-[10px] font-mono bg-zinc-100 dark:bg-zinc-700 text-zinc-500 dark:text-zinc-400 rounded px-1.5 py-0.5">{<?= e($v) ?>}</span>
                            <?php endforeach; ?>
                        </div>
                        <?php endif; ?>
                    </div>
                    <?php endforeach; ?>
                </div>

                <!-- افزودن قالب سفارشی -->
                <details class="bg-white dark:bg-zinc-800 rounded-2xl border border-zinc-200 dark:border-zinc-700 p-4">
                    <summary class="text-sm font-medium text-zinc-700 dark:text-zinc-300 cursor-pointer">+ افزودن قالب سفارشی</summary>
                    <form method="POST" class="space-y-4 mt-4">
                        <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                        <input type="hidden" name="action" value="create">

                        <div>
                            <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">کلید (انگلیسی، بدون فاصله)</label>
                            <input type="text" name="key" pattern="[a-z0-9_]{2,50}" required placeholder="مثال: welcome"
                                class="w-full bg-zinc-100 dark:bg-zinc-900 border border-zinc-200 dark:border-zinc-700 rounded-xl px-3 py-2.5 text-sm text-zinc-900 dark:text-white outline-none focus:border-sky-500 transition-colors font-mono" dir="ltr">
                        </div>
                        <div>
                            <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">عنوان</label>
                            <input type="text" name="title" required maxlength="100"
                                class="w-full bg-zinc-100 dark:bg-zinc-900 border border-zinc-200 dark:border-zinc-700 rounded-xl px-3 py-2.5 text-sm text-zinc-900 dark:text-white outline-none focus:border-sky-500 transition-colors">
                        </div>
                        <div>
                            <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">متغیرها (جدا با کاما)</label>
                            <input type="text" name="variables" placeholder="student_name,class_name"
                                class="w-full bg-zinc-100 dark:bg-zinc-900 border border-zinc-200 dark:border-zinc-700 rounded-xl px-3 py-2.5 text-sm text-zinc-900 dark:text-white outline-none focus:border-sky-500 transition-colors font-mono" dir="ltr">
                        </div>
                        <div>
                            <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">متن پیامک</label>
                            <textarea name="body" rows="4" required maxlength="2000"
                                class="w-full bg-zinc-100 dark:bg-zinc-900 border border-zinc-200 dark:border-zinc-700 rounded-xl px-3 py-2.5 text-sm text-zinc-900 dark:text-white outline-none focus:border-sky-500 transition-colors leading-6"></textarea>
                        </div>
                        <button type="submit" class="w-full bg-sky-500 hover:bg-sky-600 text-white text-sm font-medium rounded-xl py-2.5 transition-colors">ایجاد قالب</button>
                    </form>
                </details>
            <?php endif; ?>
        </div>
    </div>

    <?= theme_toggle_script() ?>
</body>
</html>
