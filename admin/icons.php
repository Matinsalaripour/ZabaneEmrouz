<?php
// admin/icons.php — ویرایش آیکون‌های پنل مدیر (ایموجی یا تصویر دلخواه + رنگ برای هر کاشی)
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/ui.php';
require_once __DIR__ . '/../includes/admin_icons.php';
require_role(['admin']);

$flash = ''; $errors = [];
$ready = true;
try { $pdo->query("SELECT admin_tile_icons FROM app_settings LIMIT 1"); } catch (Throwable $e) { $ready = false; }
$cfg = $ready ? admin_icons_load($pdo) : [];
$tiles = admin_icons_tiles();
$known = array_column($tiles, 'href');

if ($ready && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (($_POST['action'] ?? '') === 'reset_all') {
        foreach ($cfg as $c) if (!empty($c['img'])) @unlink(__DIR__ . '/../' . $c['img']);
        $cfg = []; admin_icons_save($pdo, $cfg); $flash = 'همه‌ی آیکون‌ها به حالت پیش‌فرض برگشت.';
    } else {
        $dir = __DIR__ . '/../assets/uploads/tile_icons';
        foreach ($known as $i => $href) {
            $emoji = trim((string)($_POST['emoji'][$i] ?? ''));
            $color = (string)($_POST['color'][$i] ?? '');
            $remove = !empty($_POST['remove'][$i]);
            $old = $cfg[$href] ?? [];
            if ($remove) { if (!empty($old['img'])) @unlink(__DIR__ . '/../' . $old['img']); unset($cfg[$href]); continue; }
            $entry = [];
            if (in_array($color, ADMIN_ICON_COLORS, true)) $entry['color'] = $color;
            if ($emoji !== '' && mb_strlen($emoji) <= 8) $entry['emoji'] = $emoji;
            $img = $old['img'] ?? null;
            $f = $_FILES['img']['name'][$i] ?? '';
            if ($f !== '' && ($_FILES['img']['error'][$i] ?? 4) === UPLOAD_ERR_OK) {
                $tmp = $_FILES['img']['tmp_name'][$i]; $size = (int)$_FILES['img']['size'][$i];
                $info = @getimagesize($tmp);
                $ext = $info ? ([IMAGETYPE_PNG => 'png', IMAGETYPE_JPEG => 'jpg', IMAGETYPE_WEBP => 'webp'][$info[2]] ?? null) : null;
                if (!$ext || $size > 300 * 1024) { $errors[] = 'تصویر «' . $tiles[$i]['label'] . '»: فقط PNG/JPG/WEBP تا ۳۰۰ کیلوبایت.'; }
                else {
                    if (!is_dir($dir)) @mkdir($dir, 0755, true);
                    $name = 'tile_' . substr(md5($href), 0, 8) . '_' . time() . '.' . $ext;
                    if (@move_uploaded_file($tmp, $dir . '/' . $name)) { if ($img) @unlink(__DIR__ . '/../' . $img); $img = 'assets/uploads/tile_icons/' . $name; }
                    else $errors[] = 'ذخیره‌ی تصویر «' . $tiles[$i]['label'] . '» ممکن نشد (دسترسی نوشتن به پوشه‌ی assets/uploads).';
                }
            }
            if ($img) $entry['img'] = $img;
            if ($entry) $cfg[$href] = $entry; else unset($cfg[$href]);
        }
        admin_icons_save($pdo, $cfg);
        if (!$errors) $flash = 'آیکون‌ها ذخیره شد.';
    }
}

ui_page_start('ویرایش آیکون‌های پنل', 'dashboard.php', '../', true);
ui_flash($flash, $errors);
if (!$ready): ui_flash('', ['ابتدا فایل sql_migrations/11_sms_shad_quiz_leitner_extras.sql را روی دیتابیس اجرا کنید.']); ui_page_end(); exit; endif;
?>
<form method="POST" enctype="multipart/form-data" class="px-5 py-5 space-y-3">
    <p class="text-xs text-zinc-500 dark:text-zinc-400 leading-6">برای هر بخش می‌توانید یک ایموجی (یا هر نماد دلخواه) یا یک تصویر کوچک انتخاب و رنگ را عوض کنید. اگر چیزی انتخاب نکنید، آیکون پیش‌فرض می‌ماند.</p>
    <?php foreach ($tiles as $i => $t): $c = $cfg[$t['href']] ?? []; $col = $c['color'] ?? $t['color']; ?>
    <div class="bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-2xl p-3">
        <div class="flex items-center gap-3 mb-2">
            <?php if (!empty($c['img'])): ?><img src="../<?= e($c['img']) ?>" class="w-10 h-10 rounded-xl object-cover border border-zinc-200" alt="">
            <?php else: ?><span class="w-10 h-10 rounded-xl bg-<?= e($col) ?>-500 flex items-center justify-center text-xl text-white"><?= !empty($c['emoji']) ? e($c['emoji']) : '●' ?></span><?php endif; ?>
            <span class="text-sm font-medium text-zinc-900 dark:text-white flex-1"><?= e($t['label']) ?></span>
            <label class="text-[10px] text-red-500 flex items-center gap-1"><input type="checkbox" name="remove[<?= $i ?>]" value="1"> پیش‌فرض</label>
        </div>
        <div class="grid grid-cols-2 gap-2">
            <input type="text" name="emoji[<?= $i ?>]" value="<?= e($c['emoji'] ?? '') ?>" maxlength="8" list="emojiList" placeholder="ایموجی (مثلاً 📚)" class="<?= UI_INPUT ?>">
            <select name="color[<?= $i ?>]" class="<?= UI_INPUT ?>">
                <?php foreach (ADMIN_ICON_COLORS as $cc): ?><option value="<?= $cc ?>" <?= $col === $cc ? 'selected' : '' ?>><?= $cc ?></option><?php endforeach; ?>
            </select>
        </div>
        <input type="file" name="img[<?= $i ?>]" accept="image/png,image/jpeg,image/webp" class="mt-2 block w-full text-[11px] text-zinc-500">
    </div>
    <?php endforeach; ?>
    <datalist id="emojiList"><?php foreach (ADMIN_ICON_EMOJIS as $em): ?><option value="<?= e($em) ?>"><?php endforeach; ?></datalist>
    <button type="submit" class="<?= UI_BTN ?>">ذخیره‌ی آیکون‌ها</button>
</form>
<form method="POST" class="px-5 pb-8" onsubmit="return confirm('همه‌ی آیکون‌ها به حالت پیش‌فرض برگردد؟')">
    <input type="hidden" name="action" value="reset_all"><button type="submit" class="text-xs text-red-500">بازگشت همه به پیش‌فرض</button>
</form>
<?php ui_page_end(); ?>
