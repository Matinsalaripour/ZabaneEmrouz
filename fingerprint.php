<?php
// fingerprint.php — فعال‌سازی/مدیریت ورود با اثر انگشت برای کاربر واردشده (هر نقش)
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/webauthn.php';
if (!is_logged_in()) redirect('index.php');
if (is_shared_student_user()) {
    $_SESSION['shared_student_locked_notice'] = true;
    redirect('parent/dashboard.php');
}
update_last_seen();
$user = current_user();

try {
    $st = $pdo->prepare("SELECT id, label, created_at, last_used_at FROM webauthn_credentials WHERE user_id=? ORDER BY id DESC");
    $st->execute([$user['id']]);
    $creds = $st->fetchAll();
    $ready = true;
} catch (Throwable $e) { $creds = []; $ready = false; }

$settings = get_settings();
$appName  = $settings['app_name'] ?? 'آموزشگاه زبان';
$back = $user['role'] . '/dashboard.php';
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" class="<?= html_theme_class() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>ورود با اثر انگشت | <?= e($appName) ?></title>
    <link rel="manifest" href="<?= BASE_URL ?>/manifest.php">
    <link href="assets/css/style.css" rel="stylesheet">
    <script src="assets/js/tailwind.js"></script>
    <script>tailwind.config = { darkMode: 'class' };</script>
</head>
<body class="bg-zinc-100 dark:bg-zinc-950">
<div class="max-w-md mx-auto min-h-screen bg-white dark:bg-zinc-900">
    <header class="bg-zinc-900 dark:bg-zinc-950 px-5 pt-12 pb-5 flex items-center gap-3">
        <a href="<?= e($back) ?>" class="text-zinc-400"><svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg></a>
        <h1 class="text-white text-base font-medium">ورود با اثر انگشت</h1>
    </header>
    <div class="px-5 py-6 space-y-5">
        <?php if (!$ready): ?>
            <p class="text-xs text-red-500">ابتدا فایل sql_migrations/7_school_features.sql را روی دیتابیس اجرا کنید.</p>
        <?php else: ?>
        <p class="text-xs text-zinc-600 dark:text-zinc-300 leading-6">
            با فعال‌سازی، دفعه‌ی بعد می‌توانید بدون وارد کردن نام کاربری و رمز، فقط با اثر انگشت (یا قفل صفحه‌ی) گوشی وارد شوید.
            این قابلیت فقط روی گوشی/مرورگرهایی که اثر انگشت یا قفل صفحه دارند و روی HTTPS کار می‌کند.
        </p>
        <div id="msg" class="hidden text-xs rounded-xl px-4 py-3 leading-6"></div>
        <button id="regBtn" type="button" class="w-full bg-indigo-500 text-white rounded-xl py-3 text-sm font-medium">فعال‌سازی اثر انگشت روی این دستگاه</button>

        <?php if ($creds): ?>
        <div class="space-y-2 pt-2">
            <h2 class="text-xs font-medium text-zinc-500">دستگاه‌های فعال</h2>
            <?php foreach ($creds as $c): ?>
            <div class="flex items-center justify-between bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-3">
                <div>
                    <p class="text-sm text-zinc-900 dark:text-white"><?= e($c['label'] ?: 'دستگاه') ?></p>
                    <p class="text-[10px] text-zinc-400">فعال‌سازی: <?= e(gregorianToJalali(date('Y-m-d', strtotime($c['created_at'])))) ?></p>
                </div>
                <button type="button" onclick="removeCred(<?= (int)$c['id'] ?>)" class="text-[11px] text-red-500">حذف</button>
            </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
        <?php endif; ?>
    </div>
</div>
<script>
const b64uToBuf = s => { s = s.replace(/-/g, '+').replace(/_/g, '/'); s += '='.repeat((4 - s.length % 4) % 4); return Uint8Array.from(atob(s), c => c.charCodeAt(0)).buffer; };
const bufToB64u = b => btoa(String.fromCharCode(...new Uint8Array(b))).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
const post = async body => { const r = await fetch('webauthn.php', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) }); const j = await r.json(); if (!r.ok) throw new Error(j.error || 'خطا'); return j; };
function show(text, ok) { const m = document.getElementById('msg'); m.textContent = text; m.className = 'text-xs rounded-xl px-4 py-3 leading-6 ' + (ok ? 'bg-green-50 text-green-600' : 'bg-red-50 text-red-600'); }

// وضعیت دستگاه/مرورگر؛ برای پیدا کردن دقیق علتِ خطا
const env = { https: location.protocol === 'https:', webauthn: !!window.PublicKeyCredential, platformAuth: null,
    inApp: (document.referrer || '').startsWith('android-app://') || window.matchMedia('(display-mode: standalone)').matches || navigator.standalone === true,
    webview: /; wv\)|Version\/[\d.]+ Chrome/.test(navigator.userAgent) };
async function checkEnv() {
    try { env.platformAuth = window.PublicKeyCredential && PublicKeyCredential.isUserVerifyingPlatformAuthenticatorAvailable ? await PublicKeyCredential.isUserVerifyingPlatformAuthenticatorAvailable() : false; }
    catch (e) { env.platformAuth = false; }
    return env;
}
function explain(e) {
    if (!env.https) return 'ورود با اثر انگشت فقط روی HTTPS کار می‌کند.';
    if (!env.webauthn) return 'این مرورگر/برنامه از ورود با اثر انگشت (WebAuthn) پشتیبانی نمی‌کند. سایت را در Chrome باز کنید.';
    if (env.platformAuth === false) return 'این دستگاه قفل صفحه/اثر انگشتِ قابل‌استفاده برای مرورگر ندارد. در تنظیمات گوشی یک قفل صفحه (الگو، پین یا اثر انگشت) فعال کنید، Google Play Services را به‌روز کنید و دوباره تلاش کنید.';
    switch (e.name) {
        case 'NotAllowedError': return 'مرورگر اجازه‌ی ثبت نداد: یا پنجره‌ی اثر انگشت بسته/لغو شد، یا زمان تمام شد، یا این برنامه (اپ نصب‌شده) اجازه‌ی Passkey ندارد. یک‌بار همین صفحه را مستقیم در Chrome باز کنید و آنجا فعال کنید.';
        case 'InvalidStateError': return 'اثر انگشت برای این حساب روی همین دستگاه قبلاً ثبت شده است.';
        case 'SecurityError': return 'دامنه‌ی سایت با تنظیمات امنیتی مرورگر هم‌خوانی ندارد (آدرس باید همان دامنه‌ی اصلی HTTPS باشد).';
        case 'NotSupportedError': return 'این دستگاه از نوع کلید درخواستی (Passkey) پشتیبانی نمی‌کند.';
        case 'AbortError': return 'عملیات قطع شد؛ دوباره تلاش کنید.';
    }
    return e.message || 'خطای ناشناخته';
}
checkEnv();

document.getElementById('regBtn')?.addEventListener('click', async () => {
    await checkEnv();
    if (!window.PublicKeyCredential) { show(explain({name: ''}), false); return; }
    try {
        const o = await post({ action: 'register_options' });
        o.challenge = b64uToBuf(o.challenge); o.user.id = b64uToBuf(o.user.id);
        o.excludeCredentials = o.excludeCredentials.map(c => ({ ...c, id: b64uToBuf(c.id) }));
        const cred = await navigator.credentials.create({ publicKey: o });
        await post({ action: 'register_verify', label: (navigator.userAgentData?.platform || 'گوشی') + ' — ' + new Date().toLocaleDateString('fa-IR'),
            clientDataJSON: bufToB64u(cred.response.clientDataJSON), attestationObject: bufToB64u(cred.response.attestationObject) });
        show('اثر انگشت فعال شد.', true); setTimeout(() => location.reload(), 900);
    } catch (e) { await checkEnv(); show(explain(e), false); }
});
async function removeCred(id) { if (!confirm('این دستگاه حذف شود؟')) return; try { await post({ action: 'delete', id }); location.reload(); } catch (e) { show(e.message, false); } }
</script>
</body>
</html>
