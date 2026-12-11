<?php
// admin/icons.php — چیدمان آیکون‌های پنل اولیا
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/ui.php';
require_once __DIR__ . '/../includes/admin_icons.php';
require_role(['admin']);

$flash = ''; $errors = [];
$ready = true;
try { $pdo->query("SELECT admin_tile_icons FROM app_settings LIMIT 1"); } catch (Throwable $e) { $ready = false; }
$cfg = $ready ? admin_icons_load($pdo) : [];
$parentIconPreviewTiles = admin_parent_icon_preview_tiles();
$parentIconOrder = admin_parent_icon_resolve_order(is_array($cfg['_parent_order'] ?? null) ? $cfg['_parent_order'] : []);

if ($ready && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_parent_order') {
    $requestedParentOrder = json_decode((string)($_POST['parent_tile_order'] ?? ''), true);
    if (!is_array($requestedParentOrder) || !admin_parent_icon_order_is_valid($requestedParentOrder)) {
        $errors[] = 'چیدمان آیکون‌های پنل اولیا معتبر نیست؛ صفحه را تازه‌سازی و دوباره ذخیره کنید.';
    } else {
        $cfg['_parent_order'] = $requestedParentOrder;
        admin_icons_save($pdo, $cfg);
        $parentIconOrder = admin_parent_icon_resolve_order($requestedParentOrder);
        $flash = 'چیدمان آیکون‌های پنل اولیا ذخیره شد.';
    }
}

ui_page_start('چیدمان آیکون‌های پنل اولیا', 'dashboard.php', '../', true);
ui_flash($flash, $errors);
if (!$ready): ui_flash('', ['ابتدا فایل sql_migrations/11_sms_shad_quiz_leitner_extras.sql را روی دیتابیس اجرا کنید.']); ui_page_end(); exit; endif;
?>
<section id="parentIconSettings" class="px-5 pb-8">
    <div class="rounded-2xl border border-zinc-200 dark:border-zinc-700 bg-zinc-50 dark:bg-zinc-800/60 p-4">
        <h2 class="text-sm font-bold text-zinc-900 dark:text-white mb-1">پیش‌نمایش چیدمان پنل اولیا</h2>
        <p class="text-xs text-zinc-500 dark:text-zinc-400 leading-6 mb-4">کارت‌ها را مثل صفحه‌ی اولیا بکشید و روی کارت دیگر رها کنید تا جایشان عوض شود؛ روی خانه‌ی خالی رها کنید تا کارت به آنجا منتقل شود. تغییرات پس از ذخیره برای همه‌ی اولیا اعمال می‌شود.</p>
        <form id="parentIconOrderForm" method="POST" class="space-y-3">
            <input type="hidden" name="action" value="save_parent_order">
            <input id="parentIconOrderValue" type="hidden" name="parent_tile_order" value="<?= e(json_encode($parentIconOrder, JSON_UNESCAPED_UNICODE | JSON_HEX_APOS | JSON_HEX_QUOT)) ?>">
            <div class="parent-preview-heading mb-3">
                <strong class="text-sm text-zinc-900 dark:text-white">همه‌ی بخش‌ها</strong>
                <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">برای پیگیری و همراهی، انتخاب کنید</p>
            </div>
            <div id="parentIconPreview" class="parent-icon-preview-grid"
                 data-max-empty-slots="<?= ADMIN_PARENT_ICON_MAX_EMPTY_SLOTS ?>">
                <?php foreach ($parentIconOrder as $href): ?>
                    <?php if ($href === null): ?>
                        <div class="parent-icon-preview-slot parent-icon-preview-empty" data-parent-order-slot data-parent-empty="1" aria-label="خانه‌ی خالی">
                            <span>خانه‌ی خالی</span>
                        </div>
                    <?php else: ?>
                        <div class="parent-icon-preview-slot parent-icon-preview-tile" data-parent-order-slot data-parent-href="<?= e($href) ?>" draggable="true" tabindex="0" aria-label="کشیدن <?= e($parentIconPreviewTiles[$href]['label']) ?>">
                            <?= $parentIconPreviewTiles[$href]['icon'] ?>
                            <span class="text-xs font-medium"><?= e($parentIconPreviewTiles[$href]['label']) ?></span>
                        </div>
                    <?php endif; ?>
                <?php endforeach; ?>
            </div>
            <div class="flex flex-wrap gap-2">
                <button id="addParentEmptySlot" type="button" class="rounded-xl border border-zinc-200 dark:border-zinc-600 px-3 py-2 text-xs text-zinc-700 dark:text-zinc-300">افزودن خانه‌ی خالی</button>
                <button type="submit" class="<?= UI_BTN ?> sm:w-auto sm:px-6">ذخیره‌ی چیدمان اولیا</button>
            </div>
        </form>
    </div>
</section>
<style>
    .parent-icon-preview-grid {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: .75rem;
    }

    .parent-icon-preview-slot {
        position: relative;
        min-height: 7rem;
        overflow: hidden;
        border-radius: 1.25rem;
    }

    .parent-icon-preview-tile {
        display: flex;
        flex-direction: column;
        align-items: center;
        justify-content: center;
        gap: .7rem;
        padding: 1rem .65rem;
        border: 1px solid color-mix(in srgb, var(--tile-accent, #94a3b8) 22%, white);
        background: linear-gradient(145deg, var(--tile-tint, #fff), #fff 78%);
        box-shadow: 0 7px 18px color-mix(in srgb, var(--tile-accent, #94a3b8) 10%, transparent);
        cursor: grab;
        user-select: none;
        -webkit-tap-highlight-color: transparent;
        transition: transform .2s ease, box-shadow .2s ease, border-color .2s ease;
    }

    .parent-icon-preview-tile:active { cursor: grabbing; }
    .parent-icon-preview-tile.is-dragging { opacity: .42; }
    .parent-icon-preview-tile.is-drop-target { transform: translateY(-2px); border-color: var(--tile-accent, #818cf8); }
    .parent-icon-preview-drag-handle { cursor: grab; touch-action: none; }

    .parent-icon-preview-tile::before {
        position: absolute;
        z-index: 0;
        top: -1.7rem;
        right: -1.7rem;
        width: 5.2rem;
        height: 5.2rem;
        border-radius: 50%;
        background: var(--tile-accent, #94a3b8);
        content: "";
        opacity: .13;
        pointer-events: none;
    }

    .parent-icon-preview-tile > div,
    .parent-icon-preview-tile > span { position: relative; z-index: 1; }
    .parent-icon-preview-tile > span:last-child {
        color: color-mix(in srgb, var(--tile-accent, #64748b) 60%, #1e293b);
    }

    .parent-icon-preview-empty {
        display: grid;
        place-items: center;
        border: 1px dashed rgba(148, 163, 184, .48);
        background: rgba(148, 163, 184, .035);
        color: #94a3b8;
        font-size: .72rem;
    }

    .parent-icon-preview-tile:nth-child(1) { --tile-accent: #3b82f6; --tile-tint: #eff6ff; }
    .parent-icon-preview-tile:nth-child(2) { --tile-accent: #14b8a6; --tile-tint: #f0fdfa; }
    .parent-icon-preview-tile:nth-child(3) { --tile-accent: #22c55e; --tile-tint: #f0fdf4; }
    .parent-icon-preview-tile:nth-child(4) { --tile-accent: #a855f7; --tile-tint: #faf5ff; }
    .parent-icon-preview-tile:nth-child(5) { --tile-accent: #f59e0b; --tile-tint: #fffbeb; }
    .parent-icon-preview-tile:nth-child(6) { --tile-accent: #84cc16; --tile-tint: #f7fee7; }
    .parent-icon-preview-tile:nth-child(7) { --tile-accent: #06b6d4; --tile-tint: #ecfeff; }
    .parent-icon-preview-tile:nth-child(8) { --tile-accent: #d946ef; --tile-tint: #fdf4ff; }
    .parent-icon-preview-tile:nth-child(9) { --tile-accent: #ec4899; --tile-tint: #fdf2f8; }
    .parent-icon-preview-tile:nth-child(10) { --tile-accent: #6366f1; --tile-tint: #eef2ff; }
    .parent-icon-preview-tile:nth-child(11) { --tile-accent: #f97316; --tile-tint: #fff7ed; }
    .parent-icon-preview-tile:nth-child(12) { --tile-accent: #8b5cf6; --tile-tint: #f5f3ff; }
    .parent-icon-preview-tile:nth-child(13) { --tile-accent: #0ea5e9; --tile-tint: #f0f9ff; }
    .parent-icon-preview-tile:nth-child(14) { --tile-accent: #fb923c; --tile-tint: #fff7ed; }

    html.dark .parent-icon-preview-tile {
        border-color: rgba(63, 63, 70, .8);
        background: linear-gradient(145deg, #27272a, #18181b 82%);
        box-shadow: 0 8px 22px rgba(0, 0, 0, .18);
    }

    html.dark .parent-icon-preview-tile > span:last-child {
        color: color-mix(in srgb, var(--tile-accent, #a1a1aa) 52%, #f4f4f5);
    }

    html.dark .parent-icon-preview-empty {
        border-color: rgba(148, 163, 184, .2);
        background: rgba(148, 163, 184, .025);
        color: #717b91;
    }

    @media (min-width: 640px) {
        .parent-icon-preview-grid { grid-template-columns: repeat(3, minmax(0, 1fr)); gap: .9rem; }
        .parent-icon-preview-slot { min-height: 8rem; }
    }
</style>
<script>
(() => {
    const list = document.getElementById('parentIconPreview');
    const form = document.getElementById('parentIconOrderForm');
    const orderInput = document.getElementById('parentIconOrderValue');
    const addEmptyButton = document.getElementById('addParentEmptySlot');
    const maxEmptySlots = Number(list.dataset.maxEmptySlots);
    let draggedSlot = null;
    let pointerDrag = null;
    const slots = () => Array.from(list.querySelectorAll('[data-parent-order-slot]'));
    const emptySlotCount = () => list.querySelectorAll('[data-parent-empty]').length;
    const updateOrder = () => {
        orderInput.value = JSON.stringify(slots().map(slot => slot.dataset.parentHref || null));
        addEmptyButton.disabled = emptySlotCount() >= maxEmptySlots;
    };
    const swapSlots = (first, second) => {
        if (!first || !second || first === second) return;
        const marker = document.createComment('');
        list.replaceChild(marker, first);
        list.replaceChild(first, second);
        list.replaceChild(second, marker);
        updateOrder();
    };
    const createEmptySlot = () => {
        const slot = document.createElement('div');
        slot.className = 'parent-icon-preview-slot parent-icon-preview-empty';
        slot.dataset.parentOrderSlot = '';
        slot.dataset.parentEmpty = '1';
        slot.setAttribute('aria-label', 'خانه‌ی خالی');
        const label = document.createElement('span');
        label.textContent = 'خانه‌ی خالی';
        slot.appendChild(label);
        return slot;
    };

    list.addEventListener('dragstart', event => {
        const tile = event.target.closest('.parent-icon-preview-tile');
        if (!tile) { event.preventDefault(); return; }
        draggedSlot = tile;
        tile.classList.add('is-dragging');
        event.dataTransfer.effectAllowed = 'move';
        event.dataTransfer.setData('text/plain', 'parent-icon');
    });
    list.addEventListener('dragover', event => {
        const target = event.target.closest('[data-parent-order-slot]');
        if (!draggedSlot || !target || draggedSlot === target) return;
        event.preventDefault();
        slots().forEach(slot => slot.classList.remove('is-drop-target'));
        target.classList.add('is-drop-target');
    });
    list.addEventListener('drop', event => {
        const target = event.target.closest('[data-parent-order-slot]');
        if (!draggedSlot || !target || draggedSlot === target) return;
        event.preventDefault();
        swapSlots(draggedSlot, target);
    });
    list.addEventListener('dragend', () => {
        if (draggedSlot) draggedSlot.classList.remove('is-dragging');
        slots().forEach(slot => slot.classList.remove('is-drop-target'));
        draggedSlot = null;
    });
    list.addEventListener('pointerdown', event => {
        if (event.pointerType !== 'touch' && event.pointerType !== 'pen') return;
        const handle = event.target.closest('.parent-icon-preview-drag-handle');
        const tile = handle && handle.closest('.parent-icon-preview-tile');
        if (!tile) return;
        pointerDrag = { tile, pointerId: event.pointerId, startX: event.clientX, startY: event.clientY, started: false };
    });
    document.addEventListener('pointermove', event => {
        if (!pointerDrag || event.pointerId !== pointerDrag.pointerId) return;
        if (!pointerDrag.started && Math.hypot(event.clientX - pointerDrag.startX, event.clientY - pointerDrag.startY) < 8) return;
        pointerDrag.started = true;
        event.preventDefault();
        pointerDrag.tile.classList.add('is-dragging');
        slots().forEach(slot => slot.classList.remove('is-drop-target'));
        const target = document.elementFromPoint(event.clientX, event.clientY)?.closest('[data-parent-order-slot]');
        if (target && target !== pointerDrag.tile) target.classList.add('is-drop-target');
    }, {passive: false});
    const finishPointerDrag = (event, shouldDrop) => {
        if (!pointerDrag || event.pointerId !== pointerDrag.pointerId) return;
        if (shouldDrop && pointerDrag.started) {
            const target = document.elementFromPoint(event.clientX, event.clientY)?.closest('[data-parent-order-slot]');
            if (target && target !== pointerDrag.tile) swapSlots(pointerDrag.tile, target);
        }
        pointerDrag.tile.classList.remove('is-dragging');
        slots().forEach(slot => slot.classList.remove('is-drop-target'));
        pointerDrag = null;
    };
    document.addEventListener('pointerup', event => finishPointerDrag(event, true));
    document.addEventListener('pointercancel', event => finishPointerDrag(event, false));
    addEmptyButton.addEventListener('click', () => {
        if (emptySlotCount() >= maxEmptySlots) return;
        list.appendChild(createEmptySlot());
        updateOrder();
    });
    form.addEventListener('submit', updateOrder);
    updateOrder();
})();
</script>
<?php ui_page_end(); ?>
