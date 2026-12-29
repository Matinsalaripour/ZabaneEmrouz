<?php
require_once __DIR__ . '/../config.php';
require_role(['admin']);

$settings = get_settings();
$appName  = $settings['app_name'] ?? 'آموزشگاه زبان';

$errors = [];
$flash  = '';

// ذخیره / ویرایش کتاب
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_book') {
    $id     = (int)($_POST['id'] ?? 0);
    $title  = trim($_POST['title'] ?? '');
    $author = trim($_POST['author'] ?? '');
    $level  = trim($_POST['level'] ?? '');

    if ($title === '') {
        $errors[] = 'نام کتاب الزامی است.';
    }

    if (!$errors) {
        if ($id > 0) {
            $stmt = $pdo->prepare("UPDATE books SET title=?, author=?, level=? WHERE id=?");
            $stmt->execute([$title, $author, $level, $id]);
        } else {
            $stmt = $pdo->prepare("INSERT INTO books (title, author, level) VALUES (?,?,?)");
            $stmt->execute([$title, $author, $level]);
        }
        $flash = 'کتاب با موفقیت ذخیره شد.';
    }
}

// حذف کتاب
if (isset($_GET['delete'])) {
    $pdo->prepare("DELETE FROM books WHERE id=?")->execute([(int)$_GET['delete']]);
    redirect('admin/books.php');
}

$books = $pdo->query("SELECT * FROM books ORDER BY created_at DESC")->fetchAll();
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" class="<?= html_theme_class() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>مدیریت کتاب‌ها | <?= e($appName) ?></title>
    <link rel="manifest" href="<?= BASE_URL ?>/manifest.php">
    <link href="../assets/css/style.css" rel="stylesheet">
    <link href="../assets/css/admin-desktop-scale.css?v=<?= (int)filemtime(__DIR__ . '/../assets/css/admin-desktop-scale.css') ?>" rel="stylesheet">
    <script src="../assets/js/tailwind.js"></script>
    <script>tailwind.config = { darkMode: 'class' };</script>
</head>
<body class="bg-zinc-100 dark:bg-zinc-950">
    <div class="max-w-md mx-auto min-h-screen bg-white dark:bg-zinc-900 pb-24">

        <header class="bg-zinc-900 dark:bg-zinc-950 px-5 pt-12 pb-5 flex items-center gap-3 sticky top-0 z-10">
            <a href="dashboard.php" class="text-zinc-400">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
            </a>
            <h1 class="text-white text-base font-medium flex-1">مدیریت کتاب‌ها</h1>
            <button onclick="document.getElementById('newBookModal').classList.remove('hidden')" class="w-9 h-9 rounded-full bg-blue-500 flex items-center justify-center text-white">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"/></svg>
            </button>
        </header>

        <?php if ($flash): ?>
        <div class="mx-5 mt-4 bg-green-50 dark:bg-green-900/20 text-green-600 dark:text-green-400 text-xs rounded-xl px-4 py-3"><?= e($flash) ?></div>
        <?php endif; ?>
        <?php if ($errors): ?>
        <div class="mx-5 mt-4 bg-red-50 dark:bg-red-900/20 text-red-600 dark:text-red-400 text-xs rounded-xl px-4 py-3"><?= e(implode(' ', $errors)) ?></div>
        <?php endif; ?>

        <div class="px-5 py-5 space-y-3">
            <?php if (!$books): ?>
                <p class="text-center text-sm text-zinc-400 py-10">هنوز کتابی ثبت نشده است.</p>
            <?php endif; ?>

            <?php foreach ($books as $b): ?>
            <div class="bg-white dark:bg-zinc-800 rounded-2xl border border-zinc-200 dark:border-zinc-700 p-4 flex items-start justify-between">
                <div>
                    <h3 class="text-sm font-medium text-zinc-900 dark:text-white"><?= e($b['title']) ?></h3>
                    <?php if ($b['author']): ?>
                    <p class="text-[11px] text-zinc-500 dark:text-zinc-400 mt-0.5">نویسنده: <?= e($b['author']) ?></p>
                    <?php endif; ?>
                    <?php if ($b['level']): ?>
                    <span class="inline-block mt-1 text-[10px] bg-blue-50 dark:bg-blue-900/30 text-blue-600 dark:text-blue-400 px-2 py-0.5 rounded-full"><?= e($b['level']) ?></span>
                    <?php endif; ?>
                </div>
                <div class="flex items-center gap-1">
                    <button onclick='openEdit(<?= json_encode($b, JSON_UNESCAPED_UNICODE) ?>)' class="w-7 h-7 rounded-lg bg-zinc-100 dark:bg-zinc-700 flex items-center justify-center text-zinc-500">
                        <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"/></svg>
                    </button>
                    <a href="?delete=<?= $b['id'] ?>" onclick="return confirm('حذف این کتاب قطعی است. ادامه می‌دهید؟')" class="w-7 h-7 rounded-lg bg-red-50 dark:bg-red-900/20 flex items-center justify-center text-red-500">
                        <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/></svg>
                    </a>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
    </div>

    <div id="newBookModal" class="hidden fixed inset-0 bg-black/50 z-50 flex items-end sm:items-center justify-center">
        <div class="bg-white dark:bg-zinc-900 w-full max-w-md rounded-t-3xl sm:rounded-3xl p-5 max-h-[90vh] overflow-y-auto">
            <div class="flex items-center justify-between mb-4">
                <h2 id="modalTitle" class="text-sm font-medium text-zinc-900 dark:text-white">کتاب جدید</h2>
                <button onclick="closeModal()" class="text-zinc-400">✕</button>
            </div>
            <form method="POST" class="space-y-3">
                <input type="hidden" name="action" value="save_book">
                <input type="hidden" name="id" id="f_id" value="">
                <div>
                    <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">نام کتاب</label>
                    <input type="text" name="title" id="f_title" required
                        class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                </div>
                <div>
                    <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">نویسنده</label>
                    <input type="text" name="author" id="f_author"
                        class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                </div>
                <div>
                    <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">سطح</label>
                    <input type="text" name="level" id="f_level" placeholder="A1, A2, B1..."
                        class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                </div>
                <button type="submit" class="w-full bg-zinc-900 dark:bg-white text-white dark:text-zinc-900 rounded-xl py-3 text-sm font-medium mt-2">ذخیره کتاب</button>
            </form>
        </div>
    </div>

    <?= theme_toggle_script() ?>
    <script>
        function closeModal() {
            document.getElementById('newBookModal').classList.add('hidden');
            document.getElementById('modalTitle').textContent = 'کتاب جدید';
            document.querySelector('#newBookModal form').reset();
            document.getElementById('f_id').value = '';
        }
        function openEdit(b) {
            document.getElementById('modalTitle').textContent = 'ویرایش کتاب';
            document.getElementById('f_id').value = b.id;
            document.getElementById('f_title').value = b.title;
            document.getElementById('f_author').value = b.author || '';
            document.getElementById('f_level').value = b.level || '';
            document.getElementById('newBookModal').classList.remove('hidden');
        }
    </script>
</body>
</html>
