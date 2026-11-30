<?php
require_once __DIR__ . '/../config.php';
require_role(['admin']);
require_once __DIR__ . '/../includes/admin_layout.php';

ze_admin_layout_start(
    'پیش‌نمایش Design System',
    'design_preview.php',
    [['label' => 'پیش‌نمایش']],
    'نمونهٔ مستقل اجزای بصری و تعاملی پوستهٔ جدید پنل مدیریت.'
);
?>
<section class="ze-stack">
    <div class="ze-card" style="background:var(--ze-gradient-wash)">
        <div class="ze-card-body ze-grid ze-grid--2" style="align-items:center">
            <div>
                <span class="ze-badge ze-badge--info">طراحی اختصاصی زبان امروز</span>
                <h2 style="margin:12px 0 5px;font-size:clamp(20px,3vw,30px)">یک تجربهٔ مدیریتی یکپارچه</h2>
                <p style="margin:0;color:var(--ze-text-soft);font-size:12px">نمونهٔ نمایشی پوسته، توکن‌ها، کامپوننت‌ها و رفتارهای موبایل و دسکتاپ.</p>
            </div>
            <div class="ze-grid ze-grid--2">
                <div class="ze-card ze-stat-card"><div class="ze-stat-label">دانش‌آموزان فعال</div><div class="ze-stat-value">۳۵۹</div><div class="ze-stat-note">↑ ۸٪ نسبت به ترم قبل</div></div>
                <div class="ze-card ze-stat-card"><div class="ze-stat-label">کلاس‌های در حال برگزاری</div><div class="ze-stat-value">۲۹</div><div class="ze-stat-note">۱۱ کلاس امروز</div></div>
            </div>
        </div>
    </div>

    <div class="ze-grid ze-grid--3">
        <?php
        ze_admin_card_start('پالت رنگ', 'رنگ‌های هویت، مکمل و وضعیت در تم فعلی.');
        ?>
        <div class="ze-stack" style="gap:10px">
            <div style="display:flex;gap:8px;flex-wrap:wrap">
                <span class="ze-badge ze-badge--success">موفق</span>
                <span class="ze-badge ze-badge--warning">هشدار</span>
                <span class="ze-badge ze-badge--danger">خطا</span>
                <span class="ze-badge ze-badge--info">اطلاع</span>
                <span class="ze-badge ze-badge--neutral">خنثی</span>
            </div>
            <div style="height:42px;border-radius:12px;background:var(--ze-gradient-brand)"></div>
            <div style="height:30px;border-radius:10px;background:var(--ze-gradient-wash);border:1px solid var(--ze-border)"></div>
        </div>
        <?php ze_admin_card_end(); ?>

        <?php
        ze_admin_card_start('دکمه‌ها و وضعیت‌ها', 'حالت‌های اصلی و بازخوردهای سیستم.');
        ?>
        <div class="ze-stack">
            <div style="display:flex;gap:8px;flex-wrap:wrap">
                <?= ze_admin_button('عملیات اصلی') ?>
                <?= ze_admin_button('ثانویه', 'secondary') ?>
                <?= ze_admin_button('حذف', 'danger') ?>
            </div>
            <?= ze_admin_alert('اطلاعات با موفقیت ذخیره شد.', 'success') ?>
            <?= ze_admin_alert('یک مورد نیازمند بررسی است.', 'warning') ?>
        </div>
        <?php ze_admin_card_end(); ?>

        <?php
        ze_admin_card_start('ورودی‌های فرم', 'فیلدهای لمس‌پذیر با تمرکز و کنتراست مناسب.');
        ?>
        <form class="ze-stack" data-preview-form>
            <label class="ze-field">نام نمایشی<input class="ze-input" name="display_name" placeholder="مثلاً زبان امروز"></label>
            <label class="ze-field">گروه<select class="ze-select" name="group"><option>انتخاب گروه</option><option>آموزشگاه</option></select></label>
            <div style="display:flex;gap:8px;flex-wrap:wrap"><?= ze_admin_button('ذخیرهٔ نمونه', 'primary', 'submit') ?><button class="ze-button ze-button--secondary" type="button" data-modal-open="ze-preview-modal">نمایش Modal</button></div>
        </form>
        <?php ze_admin_card_end(); ?>
    </div>

    <div class="ze-grid ze-grid--2">
        <?php
        ze_admin_card_start('جدول داده', 'در موبایل درون قاب خود اسکرول می‌شود و عرض صفحه را نمی‌شکند.');
        ?>
        <div class="ze-table-wrap">
            <table class="ze-table">
                <thead><tr><th>نام</th><th>کلاس</th><th>وضعیت</th><th>عملیات</th></tr></thead>
                <tbody>
                    <tr><td><strong>نگار احمدی</strong></td><td>مکالمه ۱۰۱</td><td><?= ze_admin_badge('فعال', 'success') ?></td><td><button class="ze-button ze-button--ghost" type="button">جزئیات</button></td></tr>
                    <tr><td><strong>آرمان رضایی</strong></td><td>زبان عمومی ۲</td><td><?= ze_admin_badge('در انتظار', 'warning') ?></td><td><button class="ze-button ze-button--ghost" type="button">جزئیات</button></td></tr>
                    <tr><td><strong>سارا کریمی</strong></td><td>مکالمه ۱۰۳</td><td><?= ze_admin_badge('نیازمند پیگیری', 'danger') ?></td><td><button class="ze-button ze-button--ghost" type="button">جزئیات</button></td></tr>
                </tbody>
            </table>
        </div>
        <?php ze_admin_card_end(); ?>

        <?php
        ze_admin_card_start('تعاملات', 'Modal بومی و Toast با متن امن و دسترس‌پذیر.');
        ?>
        <div class="ze-stack">
            <p style="margin:0;color:var(--ze-text-soft);font-size:12px">نمایش پیام نمونه برای مشاهدهٔ موقعیت و سبک اعلان.</p>
            <div style="display:flex;gap:8px;flex-wrap:wrap">
                <button class="ze-button ze-button--primary" type="button" data-preview-toast="success">Toast موفقیت</button>
                <button class="ze-button ze-button--secondary" type="button" data-preview-toast="warning">Toast هشدار</button>
                <button class="ze-button ze-button--secondary" type="button" data-preview-toast="danger">Toast خطا</button>
            </div>
        </div>
        <?php ze_admin_card_end(); ?>
    </div>

    <div class="ze-empty-state ze-card">
        <?= ze_admin_icon('book') ?>
        <strong>نمونهٔ وضعیت خالی</strong>
        <span>وقتی داده‌ای وجود ندارد، راهنمای روشن و بدون فضای مرده نمایش داده می‌شود.</span>
    </div>
</section>

<dialog class="ze-modal" id="ze-preview-modal" aria-labelledby="ze-preview-modal-title">
    <div class="ze-modal-head"><h2 id="ze-preview-modal-title">جزئیات نمونه</h2><button class="ze-icon-button" type="button" data-modal-close aria-label="بستن"><?= ze_admin_icon('close') ?></button></div>
    <div class="ze-modal-body"><p style="margin:0;color:var(--ze-text-soft);font-size:12px">این Modal صرفاً برای نمایش Design System است و هیچ داده‌ای را ذخیره نمی‌کند.</p></div>
    <div class="ze-modal-foot"><button class="ze-button ze-button--secondary" type="button" data-modal-close>بستن</button><button class="ze-button ze-button--primary" type="button" data-modal-close>متوجه شدم</button></div>
</dialog>
<script>
document.querySelector('[data-preview-form]')?.addEventListener('submit', (event) => {
    event.preventDefault();
    window.ZabaneAdmin.toast('فرم نمایشی است؛ تغییری در اطلاعات ثبت نشد.', 'info');
});
document.querySelectorAll('[data-preview-toast]').forEach((button) => {
    button.addEventListener('click', () => window.ZabaneAdmin.toast(`اعلان نمونه: ${button.textContent.trim()}`, button.dataset.previewToast));
});
</script>
<?php ze_admin_layout_end(); ?>
