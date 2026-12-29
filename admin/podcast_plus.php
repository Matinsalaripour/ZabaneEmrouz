<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/podcast_functions.php';
require_role(['admin']);

$ready = podcast_ready($pdo) && podcast_plus_ready($pdo);
$errors = [];
$flash = '';
$user = current_user();
$levels = [
    'children' => 'کودکان',
    'beginner' => 'مقدماتی',
    'intermediate' => 'متوسط',
    'advanced' => 'پیشرفته',
];
$inputClass = 'w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none';

if ($ready && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    $id = (int)($_POST['id'] ?? 0);

    if ($action === 'save') {
        $title = trim((string)($_POST['title'] ?? ''));
        $level = (string)($_POST['plus_level'] ?? '');
        $description = trim((string)($_POST['description'] ?? ''));
        $lyrics = trim(str_replace("\r\n", "\n", (string)($_POST['lyrics'] ?? '')));
        $duration = max(0, min(86400, (int)($_POST['duration_seconds'] ?? 0)));
        $published = !empty($_POST['is_published']) ? 1 : 0;
        if ($title === '' || mb_strlen($title) > 200) $errors[] = 'عنوان الزامی است و باید حداکثر ۲۰۰ نویسه باشد.';
        if (!isset($levels[$level])) $errors[] = 'سطح انتخاب‌شده معتبر نیست.';
        if ($lyrics === '') $errors[] = 'متن Listening الزامی است.';
        if (mb_strlen($lyrics) > 60000) $errors[] = 'متن Listening بیش از حد طولانی است.';

        $existing = null;
        if ($id > 0) {
            $stmt = $pdo->prepare('SELECT * FROM podcast_episodes WHERE id=? AND is_plus=1');
            $stmt->execute([$id]);
            $existing = $stmt->fetch() ?: null;
            if (!$existing) $errors[] = 'Listening موردنظر پیدا نشد.';
        } elseif (empty($_FILES['audio']['name'])) {
            $errors[] = 'برای Listening جدید، فایل صوتی انتخاب کنید.';
        }

        $audio = null;
        $cover = null;
        if (!$errors && !empty($_FILES['audio']['name'])) {
            $upload = podcast_save_upload($_FILES['audio'], 'audio');
            if (!$upload['ok']) $errors[] = $upload['error'];
            else $audio = $upload;
        }
        if (!$errors && !empty($_FILES['cover']['name'])) {
            $upload = podcast_save_upload($_FILES['cover'], 'cover');
            if (!$upload['ok']) {
                $errors[] = $upload['error'];
                if ($audio) podcast_delete_file($audio['path']);
            } else $cover = $upload['path'];
        }

        if (!$errors) {
            if ($existing) {
                $pdo->prepare('UPDATE podcast_episodes SET title=?, description=?, lyrics=?, plus_level=?, is_published=? WHERE id=? AND is_plus=1')
                    ->execute([$title, $description ?: null, $lyrics ?: null, $level, $published, $id]);
                if ($audio) {
                    $pdo->prepare('UPDATE podcast_episodes SET audio_path=?, file_size=?, duration_seconds=? WHERE id=?')
                        ->execute([$audio['path'], $audio['size'], $duration, $id]);
                    podcast_delete_file($existing['audio_path']);
                } elseif ($duration > 0) {
                    $pdo->prepare('UPDATE podcast_episodes SET duration_seconds=? WHERE id=?')->execute([$duration, $id]);
                }
                if ($cover !== null) {
                    $pdo->prepare('UPDATE podcast_episodes SET cover_path=? WHERE id=?')->execute([$cover, $id]);
                    podcast_delete_file($existing['cover_path']);
                } elseif (!empty($_POST['remove_cover'])) {
                    $pdo->prepare('UPDATE podcast_episodes SET cover_path=NULL WHERE id=?')->execute([$id]);
                    podcast_delete_file($existing['cover_path']);
                }
                $flash = 'Listening ذخیره شد.';
            } else {
                $pdo->prepare("INSERT INTO podcast_episodes
                    (category_id, is_plus, plus_level, title, description, lyrics, audio_path, cover_path, duration_seconds, file_size, is_published, created_by)
                    VALUES (NULL, 1, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
                    ->execute([$level, $title, $description ?: null, $lyrics ?: null, $audio['path'], $cover, $duration, $audio['size'], $published, $user['id'] ?? null]);
                $flash = 'Listening جدید بارگذاری شد.';
            }
        }
    } elseif ($action === 'delete' || $action === 'toggle') {
        $stmt = $pdo->prepare('SELECT audio_path, cover_path, is_published FROM podcast_episodes WHERE id=? AND is_plus=1');
        $stmt->execute([$id]);
        $episode = $stmt->fetch();
        if (!$episode) {
            $errors[] = 'Listening موردنظر پیدا نشد.';
        } elseif ($action === 'delete') {
            $pdo->prepare('DELETE FROM podcast_episodes WHERE id=? AND is_plus=1')->execute([$id]);
            podcast_delete_file($episode['audio_path']);
            podcast_delete_file($episode['cover_path']);
            $flash = 'Listening حذف شد.';
        } else {
            $pdo->prepare('UPDATE podcast_episodes SET is_published=1-is_published WHERE id=? AND is_plus=1')->execute([$id]);
            $flash = 'وضعیت انتشار تغییر کرد.';
        }
    }
}

$editing = null;
$editId = (int)($_GET['edit'] ?? 0);
$episodes = [];
if ($ready) {
    if ($editId > 0) {
        $stmt = $pdo->prepare('SELECT * FROM podcast_episodes WHERE id=? AND is_plus=1');
        $stmt->execute([$editId]);
        $editing = $stmt->fetch() ?: null;
    }
    $episodes = $pdo->query("SELECT * FROM podcast_episodes WHERE is_plus=1 ORDER BY FIELD(plus_level, 'children', 'beginner', 'intermediate', 'advanced'), created_at DESC, id DESC")->fetchAll();
}
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" class="<?= html_theme_class() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>مدیریت پادکست پلاس</title>
    <link rel="manifest" href="<?= BASE_URL ?>/manifest.php">
    <link href="../assets/css/style.css" rel="stylesheet">
    <link href="../assets/css/admin-desktop-scale.css?v=<?= (int)filemtime(__DIR__ . '/../assets/css/admin-desktop-scale.css') ?>" rel="stylesheet">
    <script src="../assets/js/tailwind.js"></script>
    <script>tailwind.config = { darkMode: 'class' };</script>
</head>
<body class="bg-zinc-100 dark:bg-zinc-950">
<div class="max-w-md mx-auto min-h-screen bg-white dark:bg-zinc-900 pb-12">
    <header class="bg-zinc-900 dark:bg-zinc-950 px-5 pt-12 pb-5 flex items-center gap-3 sticky top-0 z-10">
        <a href="dashboard.php" class="text-zinc-400" aria-label="بازگشت">
            <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
        </a>
        <h1 class="text-white text-base font-medium flex-1">مدیریت پادکست پلاس</h1>
        <a href="podcast.php" class="text-xs text-zinc-300">پادکست عادی</a>
    </header>

    <?php if (!$ready): ?>
        <p class="mx-5 mt-5 rounded-xl bg-amber-50 dark:bg-amber-900/20 p-4 text-xs leading-6 text-amber-700 dark:text-amber-300">برای فعال‌سازی پادکست پلاس، migration شماره ۱۰ را از پوشه sql_migrations اجرا کنید.</p>
    <?php else: ?>
        <?php if ($flash): ?><p class="mx-5 mt-4 rounded-xl bg-green-50 dark:bg-green-900/20 p-3 text-xs text-green-700 dark:text-green-300"><?= e($flash) ?></p><?php endif; ?>
        <?php foreach ($errors as $error): ?><p class="mx-5 mt-4 rounded-xl bg-red-50 dark:bg-red-900/20 p-3 text-xs text-red-700 dark:text-red-300"><?= e($error) ?></p><?php endforeach; ?>

        <form method="post" enctype="multipart/form-data" class="mx-5 mt-5 space-y-3 rounded-2xl border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-800 p-4">
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="id" value="<?= (int)($editing['id'] ?? 0) ?>">
            <input type="hidden" name="duration_seconds" id="duration" value="<?= (int)($editing['duration_seconds'] ?? 0) ?>">
            <h2 class="text-sm font-bold text-zinc-900 dark:text-white"><?= $editing ? 'ویرایش Listening' : 'بارگذاری Listening جدید' ?></h2>
            <input name="title" required maxlength="200" value="<?= e($editing['title'] ?? '') ?>" placeholder="عنوان Listening" class="<?= $inputClass ?>">
            <select name="plus_level" required class="<?= $inputClass ?>">
                <option value="">انتخاب سطح...</option>
                <?php foreach ($levels as $key => $label): ?>
                    <option value="<?= e($key) ?>" <?= ($editing['plus_level'] ?? '') === $key ? 'selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
            </select>
            <textarea name="description" rows="2" dir="auto" placeholder="توضیحات (اختیاری)" class="<?= $inputClass ?>"><?= e($editing['description'] ?? '') ?></textarea>
            <textarea name="lyrics" rows="7" dir="auto" required placeholder="متن Listening" class="<?= $inputClass ?>"><?= e($editing['lyrics'] ?? '') ?></textarea>
            <label class="block text-xs text-zinc-500 dark:text-zinc-400">فایل صوتی <?= $editing ? '(در صورت نیاز برای جایگزینی انتخاب کنید)' : '(الزامی)' ?>
                <input type="file" name="audio" accept="audio/*,.mp3,.m4a,.aac,.wav,.ogg,.opus,.flac" <?= $editing ? '' : 'required' ?> class="mt-1 block w-full text-xs">
            </label>
            <label class="block text-xs text-zinc-500 dark:text-zinc-400">کاور (اختیاری)
                <input type="file" name="cover" accept="image/jpeg,image/png,image/webp" class="mt-1 block w-full text-xs">
            </label>
            <?php if (!empty($editing['cover_path'])): ?><label class="flex items-center gap-2 text-xs text-zinc-500"><input type="checkbox" name="remove_cover" value="1"> حذف کاور فعلی</label><?php endif; ?>
            <label class="flex items-center gap-2 text-xs text-zinc-600 dark:text-zinc-300"><input type="checkbox" name="is_published" value="1" <?= !$editing || $editing['is_published'] ? 'checked' : '' ?>> برای اولیا و معلمان منتشر شود</label>
            <div class="flex gap-2">
                <button class="flex-1 rounded-xl bg-zinc-900 dark:bg-white py-3 text-sm font-medium text-white dark:text-zinc-900"><?= $editing ? 'ذخیره تغییرات' : 'بارگذاری' ?></button>
                <?php if ($editing): ?><a href="podcast_plus.php" class="rounded-xl border border-zinc-300 dark:border-zinc-600 px-4 py-3 text-xs text-zinc-600 dark:text-zinc-300">انصراف</a><?php endif; ?>
            </div>
        </form>

        <div class="mx-5 mt-6 space-y-3">
            <h2 class="text-sm font-bold text-zinc-900 dark:text-white">Listeningهای بارگذاری‌شده</h2>
            <?php foreach ($episodes as $episode): ?>
                <article class="rounded-2xl border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-800 p-4">
                    <div class="flex items-start justify-between gap-3">
                        <div class="min-w-0">
                            <h3 class="text-sm font-medium text-zinc-900 dark:text-white"><?= e($episode['title']) ?></h3>
                            <p class="mt-1 text-[11px] text-violet-600 dark:text-violet-300"><?= e($levels[$episode['plus_level']] ?? '') ?> · <?= $episode['is_published'] ? 'منتشرشده' : 'پیش‌نویس' ?></p>
                        </div>
                        <a href="?edit=<?= (int)$episode['id'] ?>" class="text-xs text-blue-600">ویرایش</a>
                    </div>
                    <?php if (trim((string)$episode['lyrics']) !== ''): ?><details class="mt-3"><summary class="cursor-pointer text-xs text-zinc-500">نمایش متن</summary><p dir="auto" class="mt-2 whitespace-pre-wrap text-xs leading-6 text-zinc-700 dark:text-zinc-300"><?= e($episode['lyrics']) ?></p></details><?php endif; ?>
                    <audio controls preload="none" class="mt-3 h-9 w-full" src="../podcast/media.php?type=audio&id=<?= (int)$episode['id'] ?>"></audio>
                    <div class="mt-2 flex gap-4 text-xs">
                        <form method="post"><input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="<?= (int)$episode['id'] ?>"><button class="text-amber-600"><?= $episode['is_published'] ? 'مخفی‌کردن' : 'انتشار' ?></button></form>
                        <form method="post" onsubmit="return confirm('این Listening حذف شود؟')"><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int)$episode['id'] ?>"><button class="text-red-500">حذف</button></form>
                    </div>
                </article>
            <?php endforeach; ?>
            <?php if (!$episodes): ?><p class="py-6 text-center text-xs text-zinc-400">هنوز Listening بارگذاری نشده است.</p><?php endif; ?>
        </div>
    <?php endif; ?>
</div>
<?php if ($ready): ?>
<script>
document.querySelector('input[name="audio"]').addEventListener('change', function () {
    const file = this.files && this.files[0];
    if (!file) return;
    const url = URL.createObjectURL(file);
    const audio = new Audio();
    audio.preload = 'metadata';
    audio.onloadedmetadata = () => {
        if (Number.isFinite(audio.duration) && audio.duration > 0) document.getElementById('duration').value = Math.round(audio.duration);
        URL.revokeObjectURL(url);
    };
    audio.onerror = () => URL.revokeObjectURL(url);
    audio.src = url;
});
</script>
<?php endif; ?>
<?= theme_toggle_script() ?>
</body>
</html>
