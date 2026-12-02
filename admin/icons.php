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
$tilesByHref = [];
foreach ($tiles as $tile) $tilesByHref[$tile['href']] = $tile;
$savedOrder = $cfg['_order'] ?? [];
$orderedHrefs = admin_icons_resolve_order(is_array($savedOrder) ? $savedOrder : [], $known);
$tiles = array_map(static function (string $href) use ($tilesByHref): array {
    return $tilesByHref[$href];
}, $orderedHrefs);

if ($ready && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (($_POST['action'] ?? '') === 'reset_all') {
        foreach ($cfg as $c) if (is_array($c) && !empty($c['img'])) @unlink(__DIR__ . '/../' . $c['img']);
        $cfg = []; admin_icons_save($pdo, $cfg); $flash = 'همه‌ی آیکون‌ها به حالت پیش‌فرض برگشت.';
    } else {
        $dir = __DIR__ . '/../assets/uploads/tile_icons';
        foreach (($_POST['tile_href'] ?? []) as $i => $href) {
            $href = (string)$href;
            if (!isset($tilesByHref[$href])) continue;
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
        $requestedOrder = json_decode((string)($_POST['tile_order'] ?? ''), true);
        if (!is_array($requestedOrder)) {
            $errors[] = 'ترتیب آیکون‌ها معتبر نیست؛ دوباره صفحه را بارگذاری و ذخیره کنید.';
        } else {
            $cfg['_order'] = admin_icons_resolve_order($requestedOrder, $known);
        }
        admin_icons_save($pdo, $cfg);
        if (!$errors) $flash = 'آیکون‌ها ذخیره شد.';
    }
}

ui_page_start('ویرایش آیکون‌های پنل', 'dashboard.php', '../', true);
ui_flash($flash, $errors);
if (!$ready): ui_flash('', ['ابتدا فایل sql_migrations/11_sms_shad_quiz_leitner_extras.sql را روی دیتابیس اجرا کنید.']); ui_page_end(); exit; endif;
?>
<form id="tileIconForm" method="POST" enctype="multipart/form-data" class="px-5 py-5 space-y-3">
    <p class="text-xs text-zinc-500 dark:text-zinc-400 leading-6">برای جابه‌جایی، از دکمه‌های بالا/پایین یا دستگیره‌ی کشیدن استفاده کنید. ترتیب میانبرهای صفحه‌ی اصلی را می‌توانید مستقیماً از خود داشبورد هم با کشیدن آیکون‌ها تغییر دهید. برای هر بخش می‌توانید ایموجی/تصویر و رنگ را هم تغییر دهید.</p>
    <input id="tileOrder" type="hidden" name="tile_order" value="<?= e(json_encode($orderedHrefs, JSON_UNESCAPED_UNICODE | JSON_HEX_APOS | JSON_HEX_QUOT)) ?>">
    <div id="tileIconList" class="space-y-3">
    <?php foreach ($tiles as $i => $t): $c = $cfg[$t['href']] ?? []; $col = $c['color'] ?? $t['color']; ?>
    <div class="tile-icon-card bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-2xl p-3" data-tile-href="<?= e($t['href']) ?>">
        <input type="hidden" name="tile_href[<?= $i ?>]" value="<?= e($t['href']) ?>">
        <div class="flex items-center gap-3 mb-2">
            <?php if (!empty($c['img'])): ?><img src="../<?= e($c['img']) ?>" class="w-10 h-10 rounded-xl object-cover border border-zinc-200" alt="">
            <?php else: ?><span class="w-10 h-10 rounded-xl bg-<?= e($col) ?>-500 flex items-center justify-center text-xl text-white"><?= !empty($c['emoji']) ? e($c['emoji']) : '●' ?></span><?php endif; ?>
            <span class="text-sm font-medium text-zinc-900 dark:text-white flex-1"><?= e($t['label']) ?></span>
            <button type="button" data-move="up" class="rounded-lg border border-zinc-200 dark:border-zinc-600 px-2 py-1 text-xs text-zinc-600 dark:text-zinc-300" aria-label="انتقال به بالا">↑</button>
            <button type="button" data-move="down" class="rounded-lg border border-zinc-200 dark:border-zinc-600 px-2 py-1 text-xs text-zinc-600 dark:text-zinc-300" aria-label="انتقال به پایین">↓</button>
            <button type="button" data-drag-handle draggable="true" class="cursor-grab rounded-lg border border-zinc-200 dark:border-zinc-600 px-2 py-1 text-xs text-zinc-600 dark:text-zinc-300" aria-label="کشیدن برای جابه‌جایی">↕</button>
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
    </div>
    <datalist id="emojiList"><?php foreach (ADMIN_ICON_EMOJIS as $em): ?><option value="<?= e($em) ?>"><?php endforeach; ?></datalist>
    <button type="submit" class="<?= UI_BTN ?>">ذخیره‌ی آیکون‌ها</button>
</form>
<script>
(() => {
    const list = document.getElementById('tileIconList');
    const form = document.getElementById('tileIconForm');
    const order = document.getElementById('tileOrder');
    let dragged = null;
    const cards = () => Array.from(list.querySelectorAll('.tile-icon-card'));
    const saveOrder = () => { order.value = JSON.stringify(cards().map(card => card.dataset.tileHref)); };

    list.addEventListener('click', event => {
        const button = event.target.closest('[data-move]');
        if (!button) return;
        const card = button.closest('.tile-icon-card');
        if (button.dataset.move === 'up' && card.previousElementSibling) {
            list.insertBefore(card, card.previousElementSibling);
        } else if (button.dataset.move === 'down' && card.nextElementSibling) {
            list.insertBefore(card.nextElementSibling, card);
        }
        saveOrder();
    });
    list.addEventListener('dragstart', event => {
        if (!event.target.closest('[data-drag-handle]')) { event.preventDefault(); return; }
        dragged = event.target.closest('.tile-icon-card');
        event.dataTransfer.effectAllowed = 'move';
    });
    list.addEventListener('dragover', event => {
        if (dragged && event.target.closest('.tile-icon-card')) event.preventDefault();
    });
    list.addEventListener('drop', event => {
        const target = event.target.closest('.tile-icon-card');
        if (!dragged || !target || dragged === target) return;
        event.preventDefault();
        const bounds = target.getBoundingClientRect();
        list.insertBefore(dragged, event.clientY < bounds.top + bounds.height / 2 ? target : target.nextElementSibling);
        saveOrder();
    });
    list.addEventListener('dragend', () => { dragged = null; });
    form.addEventListener('submit', saveOrder);
})();
</script>
<form method="POST" class="px-5 pb-8" onsubmit="return confirm('همه‌ی آیکون‌ها به حالت پیش‌فرض برگردد؟')">
    <input type="hidden" name="action" value="reset_all"><button type="submit" class="text-xs text-red-500">بازگشت همه به پیش‌فرض</button>
</form>
<?php ui_page_end(); ?>
