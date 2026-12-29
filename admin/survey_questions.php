<?php
require_once __DIR__ . '/../config.php';
require_role(['admin']);

$settings = get_settings();
$appName  = $settings['app_name'] ?? 'آموزشگاه زبان';

$errors = [];
$flash  = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_question') {
    $id       = (int)($_POST['id'] ?? 0);
    $text     = trim($_POST['question_text'] ?? '');
    $type     = $_POST['question_type'] ?? 'rating';
    $options  = trim($_POST['options'] ?? '');
    $sort     = (int)($_POST['sort_order'] ?? 0);
    $isActive = isset($_POST['is_active']) ? 1 : 0;

    if ($text === '') {
        $errors[] = 'متن سوال نمی‌تواند خالی باشد.';
    }
    if (!in_array($type, ['rating','text','choice'])) {
        $type = 'rating';
    }

    if (!$errors) {
        if ($id > 0) {
            $stmt = $pdo->prepare("UPDATE survey_questions SET question_text=?, question_type=?, options=?, sort_order=?, is_active=? WHERE id=?");
            $stmt->execute([$text, $type, $options ?: null, $sort, $isActive, $id]);
        } else {
            $stmt = $pdo->prepare("INSERT INTO survey_questions (question_text, question_type, options, sort_order, is_active) VALUES (?,?,?,?,?)");
            $stmt->execute([$text, $type, $options ?: null, $sort, $isActive]);
        }
        $flash = 'سوال با موفقیت ذخیره شد.';
    }
}

if (isset($_GET['delete'])) {
    $pdo->prepare("DELETE FROM survey_questions WHERE id=?")->execute([(int)$_GET['delete']]);
    redirect('admin/survey_questions.php');
}

if (isset($_GET['toggle'])) {
    $pdo->prepare("UPDATE survey_questions SET is_active = NOT is_active WHERE id=?")->execute([(int)$_GET['toggle']]);
    redirect('admin/survey_questions.php');
}

$questions = $pdo->query("SELECT * FROM survey_questions ORDER BY sort_order ASC, id ASC")->fetchAll();
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" class="<?= html_theme_class() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>سوالات نظرسنجی | <?= e($appName) ?></title>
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
            <h1 class="text-white text-base font-medium flex-1">سوالات نظرسنجی</h1>
            <a href="survey_reports.php" class="text-zinc-400 text-xs border border-zinc-700 rounded-lg px-2 py-1.5">گزارش‌ها</a>
            <button onclick="document.getElementById('qModal').classList.remove('hidden')" class="w-9 h-9 rounded-full bg-blue-500 flex items-center justify-center text-white">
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
            <?php if (!$questions): ?>
                <p class="text-center text-sm text-zinc-400 py-10">هنوز سوالی ثبت نشده است.</p>
            <?php endif; ?>

            <?php foreach ($questions as $q): ?>
            <div class="bg-white dark:bg-zinc-800 rounded-2xl border border-zinc-200 dark:border-zinc-700 p-4">
                <div class="flex items-start justify-between mb-2">
                    <div class="flex-1 pl-2">
                        <p class="text-sm text-zinc-900 dark:text-white"><?= e($q['question_text']) ?></p>
                        <div class="flex items-center gap-2 mt-1.5">
                            <span class="text-[10px] bg-blue-50 dark:bg-blue-900/30 text-blue-600 dark:text-blue-400 px-2 py-0.5 rounded-full">
                                <?= ['rating'=>'امتیازی','text'=>'متنی','choice'=>'چندگزینه‌ای'][$q['question_type']] ?>
                            </span>
                            <?php if (!$q['is_active']): ?>
                            <span class="text-[10px] bg-zinc-100 dark:bg-zinc-700 text-zinc-500 px-2 py-0.5 rounded-full">غیرفعال</span>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="flex items-center gap-1 shrink-0">
                        <button onclick='openEdit(<?= json_encode($q, JSON_UNESCAPED_UNICODE) ?>)' class="w-7 h-7 rounded-lg bg-zinc-100 dark:bg-zinc-700 flex items-center justify-center text-zinc-500">
                            <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"/></svg>
                        </button>
                        <a href="?toggle=<?= $q['id'] ?>" class="w-7 h-7 rounded-lg bg-amber-50 dark:bg-amber-900/20 flex items-center justify-center text-amber-500 text-[10px]">
                            <?= $q['is_active'] ? 'خاموش' : 'روشن' ?>
                        </a>
                        <a href="?delete=<?= $q['id'] ?>" onclick="return confirm('حذف این سوال؟')" class="w-7 h-7 rounded-lg bg-red-50 dark:bg-red-900/20 flex items-center justify-center text-red-500">
                            <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/></svg>
                        </a>
                    </div>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
    </div>

    <div id="qModal" class="hidden fixed inset-0 bg-black/50 z-50 flex items-end sm:items-center justify-center">
        <div class="bg-white dark:bg-zinc-900 w-full max-w-md rounded-t-3xl sm:rounded-3xl p-5 max-h-[90vh] overflow-y-auto">
            <div class="flex items-center justify-between mb-4">
                <h2 id="qModalTitle" class="text-sm font-medium text-zinc-900 dark:text-white">سوال جدید</h2>
                <button onclick="closeQModal()" class="text-zinc-400">✕</button>
            </div>
            <form method="POST" class="space-y-3">
                <input type="hidden" name="action" value="save_question">
                <input type="hidden" name="id" id="q_id" value="">

                <div>
                    <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">متن سوال</label>
                    <textarea name="question_text" id="q_text" required rows="2"
                        class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none resize-none"></textarea>
                </div>
                <div>
                    <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">نوع سوال</label>
                    <select name="question_type" id="q_type" onchange="toggleOptions()"
                        class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                        <option value="rating">امتیازی (۱ تا ۵)</option>
                        <option value="text">متنی (پاسخ آزاد)</option>
                        <option value="choice">چندگزینه‌ای</option>
                    </select>
                </div>
                <div id="optionsWrapper" class="hidden">
                    <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">گزینه‌ها (با کاما جدا کنید)</label>
                    <input type="text" name="options" id="q_options" placeholder="عالی, خوب, متوسط, ضعیف"
                        class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                </div>
                <div>
                    <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">ترتیب نمایش</label>
                    <input type="number" name="sort_order" id="q_sort" value="0"
                        class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                </div>
                <label class="flex items-center gap-2 text-xs text-zinc-500 dark:text-zinc-400">
                    <input type="checkbox" name="is_active" id="q_active" checked class="rounded"> فعال باشد
                </label>
                <button type="submit" class="w-full bg-zinc-900 dark:bg-white text-white dark:text-zinc-900 rounded-xl py-3 text-sm font-medium mt-2">ذخیره سوال</button>
            </form>
        </div>
    </div>

    <?= theme_toggle_script() ?>
    <script>
        function toggleOptions() {
            document.getElementById('optionsWrapper').classList.toggle('hidden', document.getElementById('q_type').value !== 'choice');
        }
        function closeQModal() {
            document.getElementById('qModal').classList.add('hidden');
            document.getElementById('qModalTitle').textContent = 'سوال جدید';
            document.querySelector('#qModal form').reset();
            document.getElementById('q_id').value = '';
            toggleOptions();
        }
        function openEdit(q) {
            document.getElementById('qModalTitle').textContent = 'ویرایش سوال';
            document.getElementById('q_id').value = q.id;
            document.getElementById('q_text').value = q.question_text;
            document.getElementById('q_type').value = q.question_type;
            document.getElementById('q_options').value = q.options || '';
            document.getElementById('q_sort').value = q.sort_order;
            document.getElementById('q_active').checked = q.is_active == 1;
            toggleOptions();
            document.getElementById('qModal').classList.remove('hidden');
        }
    </script>
</body>
</html>