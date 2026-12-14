<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/ui.php';
require_once __DIR__ . '/../includes/educational_features.php';
require_role(['admin']);

$ready = educational_features_ready($pdo);
$flash = '';
$errors = [];

if ($ready && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    if ($action === 'save_link') {
        $classId = (int)($_POST['class_id'] ?? 0);
        $title = mb_substr(trim((string)($_POST['title'] ?? '')), 0, 150);
        $url = trim((string)($_POST['room_url'] ?? ''));
        $unlocked = !empty($_POST['is_unlocked']) ? 1 : 0;
        if ($classId < 1) $errors[] = 'کلاس معتبر نیست.';
        if (!filter_var($url, FILTER_VALIDATE_URL) || !preg_match('#^https?://#i', $url)) $errors[] = 'لینک کلاس معتبر نیست.';
        if (!$errors) {
            $exists = $pdo->prepare("SELECT COUNT(*) FROM classes WHERE id=?");
            $exists->execute([$classId]);
            if (!(int)$exists->fetchColumn()) $errors[] = 'کلاس پیدا نشد.';
        }
        if (!$errors) {
            $pdo->prepare("
                INSERT INTO virtual_class_links (class_id, title, room_url, is_unlocked, updated_by)
                VALUES (?, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE title=VALUES(title), room_url=VALUES(room_url),
                    is_unlocked=VALUES(is_unlocked), updated_by=VALUES(updated_by)
            ")->execute([$classId, $title ?: null, $url, $unlocked, (int)current_user()['id']]);
            $flash = 'لینک و وضعیت قفل کلاس ذخیره شد.';
        }
    }
    if ($action === 'toggle_unlock') {
        $classId = (int)($_POST['class_id'] ?? 0);
        $pdo->prepare("UPDATE virtual_class_links SET is_unlocked=1-is_unlocked, updated_by=? WHERE class_id=?")
            ->execute([(int)current_user()['id'], $classId]);
        $flash = 'وضعیت دسترسی کلاس تغییر کرد.';
    }
}

$classes = [];
$links = [];
if ($ready) {
    $classes = $pdo->query("
        SELECT c.id, c.name, u.full_name AS teacher_name
        FROM classes c
        LEFT JOIN teachers t ON t.id=c.teacher_id
        LEFT JOIN users u ON u.id=t.user_id
        WHERE c.is_active=1
        ORDER BY c.name
    ")->fetchAll();
    foreach ($pdo->query("SELECT * FROM virtual_class_links")->fetchAll() as $link) {
        $links[(int)$link['class_id']] = $link;
    }
}

ui_page_start('کلاس مجازی', 'dashboard.php', '../', true);
ui_flash($flash, $errors);
if (!$ready) {
    ui_flash('', ['ابتدا migration 14 را اجرا کنید.']);
    ui_page_end();
    exit;
}
?>
<section class="px-5 py-5 space-y-4">
    <div class="rounded-2xl border border-zinc-200 dark:border-zinc-700 p-4 bg-zinc-50 dark:bg-zinc-800">
        <p class="text-xs text-zinc-500 dark:text-zinc-400 leading-6">برای هر کلاس لینک اسکای‌روم را ثبت کنید و سپس با دکمه قفل، دسترسی اولیا و معلمان را فعال یا غیرفعال کنید. منشی‌ها همیشه به همه کلاس‌ها دسترسی دارند.</p>
    </div>
    <?php foreach ($classes as $class): ?>
        <?php $link = $links[(int)$class['id']] ?? null; ?>
        <article class="rounded-2xl border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-800 p-4 space-y-3">
            <div class="flex items-center justify-between gap-3">
                <div>
                    <h2 class="text-sm font-bold text-zinc-900 dark:text-white"><?= e($class['name']) ?></h2>
                    <p class="text-[11px] text-zinc-500 mt-1"><?= e($class['teacher_name'] ?: 'معلم تعیین نشده') ?></p>
                </div>
                <?php if ($link): ?>
                <form method="POST">
                    <input type="hidden" name="action" value="toggle_unlock">
                    <input type="hidden" name="class_id" value="<?= (int)$class['id'] ?>">
                    <button type="submit" class="rounded-xl px-3 py-2 text-xs <?= $link['is_unlocked'] ? 'bg-green-500 text-white' : 'bg-zinc-100 dark:bg-zinc-700 text-zinc-600 dark:text-zinc-300' ?>">
                        <?= $link['is_unlocked'] ? 'باز — بستن قفل' : 'قفل — باز کردن' ?>
                    </button>
                </form>
                <?php endif; ?>
            </div>
            <form method="POST" class="space-y-2">
                <input type="hidden" name="action" value="save_link">
                <input type="hidden" name="class_id" value="<?= (int)$class['id'] ?>">
                <input type="text" name="title" maxlength="150" value="<?= e((string)($link['title'] ?? '')) ?>" placeholder="عنوان اختیاری کلاس" class="<?= UI_INPUT ?>">
                <input type="url" name="room_url" required value="<?= e((string)($link['room_url'] ?? '')) ?>" placeholder="https://www.skyroom.online/ch/..." dir="ltr" class="<?= UI_INPUT ?>">
                <label class="flex items-center gap-2 text-xs text-zinc-600 dark:text-zinc-300">
                    <input type="checkbox" name="is_unlocked" value="1" <?= $link && $link['is_unlocked'] ? 'checked' : '' ?>>
                    دسترسی والدین و معلمان باز باشد
                </label>
                <button type="submit" class="<?= UI_BTN ?>">ذخیره لینک کلاس</button>
            </form>
        </article>
    <?php endforeach; ?>
</section>
<?php ui_page_end(); ?>
