<?php
require_once __DIR__ . '/config.php';

// اگر قبلاً لاگین کرده، مستقیم به داشبورد نقشش برود
if (is_logged_in()) {
    $r = $_SESSION['user']['role'];
    redirect($r . '/dashboard.php');
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';

    if ($username === '' || $password === '') {
        $error = 'نام کاربری و رمز عبور را وارد کنید.';
    } else {
        // db_query(): همان prepare+execute قبلی، با retry خودکار در برابر
        // خطای گذرای #1615 که روی هاست اشتراکی گاهی رخ می‌دهد — این
        // پرتردیدترین کوئری در کل اپلیکیشن است (هر بار ورود)، پس باید
        // در برابر این خطای گذرا محافظت شود.
        $stmt = db_query($pdo, "SELECT * FROM users WHERE username = ? AND is_active = 1 LIMIT 1", [$username]);
        $user = $stmt->fetch();

        if ($user && verify_password($password, $user['password_hash'])) {
            // اگر رمز این کاربر هنوز به صورت plaintext قدیمی ذخیره شده،
            // همین الان آن را به bcrypt ارتقا بده (مهاجرت خودکار و تدریجی)
            if (!is_hashed_password($user['password_hash'])) {
                db_query($pdo, "UPDATE users SET password_hash = ? WHERE id = ?", [hash_password($password), $user['id']]);
            }
            $_SESSION['user'] = [
                'id'        => $user['id'],
                'role'      => $user['role'],
                'full_name' => $user['full_name'],
                'avatar'    => $user['avatar'],
            ];
            redirect($user['role'] . '/dashboard.php');
        } else {
            $error = 'نام کاربری یا رمز عبور اشتباه است.';
        }
    }
}

$settings = get_settings();
$appName  = $settings['app_name'] ?? 'آموزشگاه زبان';
$appLogo  = $settings['app_logo'] ?? null;
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" class="<?= html_theme_class() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>ورود | <?= e($appName) ?></title>
    <link rel="manifest" href="<?= BASE_URL ?>/manifest.php">
    <meta name="theme-color" content="#18181b">
    <link href="assets/css/style.css" rel="stylesheet">
    <script src="assets/js/tailwind.js"></script>
    <script>tailwind.config = { darkMode: 'class' };</script>
    <style>
        #app-splash {
            position: fixed;
            inset: 0;
            z-index: 9999;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            background: radial-gradient(circle at 50% 30%, #1e293b 0%, #0f172a 55%, #09090b 100%);
            overflow: hidden;
        }
        #app-splash::before,
        #app-splash::after {
            content: '';
            position: absolute;
            border-radius: 999px;
            filter: blur(60px);
            opacity: .35;
            animation: splashFloat 6s ease-in-out infinite;
        }
        #app-splash::before {
            width: 260px;
            height: 260px;
            background: #6366f1;
            top: 12%;
            left: 8%;
            animation-delay: 0s;
        }
        #app-splash::after {
            width: 220px;
            height: 220px;
            background: #3b82f6;
            bottom: 10%;
            right: 10%;
            animation-delay: 1.4s;
        }
        @keyframes splashFloat {
            0%, 100% { transform: translateY(0) scale(1); }
            50% { transform: translateY(-24px) scale(1.08); }
        }
        .splash-logo-ring {
            position: relative;
            width: 108px;
            height: 108px;
            display: flex;
            align-items: center;
            justify-content: center;
        }
        .splash-logo-ring svg {
            position: absolute;
            inset: 0;
            width: 100%;
            height: 100%;
            animation: splashSpin 2.4s linear infinite;
        }
        @keyframes splashSpin {
            to { transform: rotate(360deg); }
        }
        .splash-logo-core {
            position: relative;
            width: 76px;
            height: 76px;
            border-radius: 22px;
            background: linear-gradient(135deg, #6366f1, #8b5cf6 45%, #3b82f6);
            display: flex;
            align-items: center;
            justify-content: center;
            font-family: 'Peyda800', sans-serif;
            font-size: 30px;
            font-weight: 800;
            color: #fff;
            box-shadow: 0 0 40px rgba(99, 102, 241, .55);
            animation: splashPulse 1.8s ease-in-out infinite;
        }
        @keyframes splashPulse {
            0%, 100% { box-shadow: 0 0 30px rgba(99, 102, 241, .45); }
            50% { box-shadow: 0 0 55px rgba(139, 92, 246, .75); }
        }
        .splash-title {
            margin-top: 26px;
            font-family: 'Peyda800', sans-serif;
            font-weight: 800;
            font-size: 22px;
            letter-spacing: .5px;
            background: linear-gradient(90deg, #a5b4fc, #f0abfc 45%, #93c5fd);
            background-size: 200% auto;
            -webkit-background-clip: text;
            background-clip: text;
            color: transparent;
            animation: splashShine 2.6s linear infinite;
        }
        @keyframes splashShine {
            to { background-position: 200% center; }
        }
        .splash-subtitle {
            margin-top: 6px;
            font-family: 'Peyda300', sans-serif;
            font-size: 12px;
            color: #94a3b8;
            letter-spacing: 1px;
        }
        .splash-dots {
            margin-top: 20px;
            display: flex;
            gap: 6px;
        }
        .splash-dots span {
            width: 6px;
            height: 6px;
            border-radius: 999px;
            background: #818cf8;
            animation: splashDot 1.2s ease-in-out infinite;
        }
        .splash-dots span:nth-child(2) { animation-delay: .15s; }
        .splash-dots span:nth-child(3) { animation-delay: .3s; }
        @keyframes splashDot {
            0%, 80%, 100% { opacity: .25; transform: scale(.8); }
            40% { opacity: 1; transform: scale(1.15); }
        }
        #app-splash.splash-hide {
            animation: splashFadeOut .5s ease forwards;
            pointer-events: none;
        }
        @keyframes splashFadeOut {
            to { opacity: 0; visibility: hidden; }
        }
        @media (prefers-reduced-motion: reduce) {
            #app-splash *,
            #app-splash::before,
            #app-splash::after {
                animation: none !important;
            }
        }
    </style>
</head>
<body class="bg-zinc-100 dark:bg-zinc-950 min-h-screen flex items-center justify-center px-4">

    <div id="app-splash">
        <div class="splash-logo-ring">
            <svg viewBox="0 0 100 100">
                <circle cx="50" cy="50" r="44" fill="none" stroke="url(#splashGrad)" stroke-width="4" stroke-linecap="round" stroke-dasharray="180 100" />
                <defs>
                    <linearGradient id="splashGrad" x1="0%" y1="0%" x2="100%" y2="100%">
                        <stop offset="0%" stop-color="#6366f1" />
                        <stop offset="50%" stop-color="#a855f7" />
                        <stop offset="100%" stop-color="#3b82f6" />
                    </linearGradient>
                </defs>
            </svg>
            <?php if ($appLogo): ?>
                <img src="<?= e($appLogo) ?>" class="splash-logo-core" style="object-fit:cover;" alt="<?= e($appName) ?>">
            <?php else: ?>
                <div class="splash-logo-core">ز</div>
            <?php endif; ?>
        </div>
        <div class="splash-title">زبان امروز</div>
        <div class="splash-subtitle">ZABANE EMROUZ</div>
        <div class="splash-dots"><span></span><span></span><span></span></div>
    </div>

    <div class="w-full max-w-sm">
        <div class="flex flex-col items-center mb-8">
            <?php if ($appLogo): ?>
                <img src="<?= e($appLogo) ?>" class="w-16 h-16 rounded-2xl object-cover mb-3" alt="logo">
            <?php else: ?>
                <div class="w-16 h-16 rounded-2xl bg-gradient-to-br from-blue-500 to-violet-600 flex items-center justify-center text-white text-xl font-bold mb-3">
                    <?= e(mb_substr($appName, 0, 1)) ?>
                </div>
            <?php endif; ?>
            <h1 class="text-zinc-900 dark:text-white text-lg font-medium"><?= e($appName) ?></h1>
            <p class="text-zinc-500 dark:text-zinc-400 text-xs mt-1">ورود به پنل کاربری</p>
        </div>

        <form method="POST" class="bg-white dark:bg-zinc-900 rounded-2xl shadow-lg dark:shadow-none border border-zinc-200 dark:border-zinc-800 p-6 space-y-4">
            <?php if ($error): ?>
                <div class="bg-red-50 dark:bg-red-900/20 text-red-600 dark:text-red-400 text-xs rounded-xl px-4 py-3">
                    <?= e($error) ?>
                </div>
            <?php endif; ?>

            <div>
                <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">نام کاربری</label>
                <input type="text" name="username" required autofocus
                    class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none focus:border-blue-500 dark:focus:border-blue-500 transition-colors">
            </div>
            <div>
                <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">رمز عبور</label>
                <input type="password" name="password" required
                    class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none focus:border-blue-500 dark:focus:border-blue-500 transition-colors">
            </div>
            <button type="submit"
                class="w-full bg-zinc-900 dark:bg-white text-white dark:text-zinc-900 rounded-xl py-2.5 text-sm font-medium hover:opacity-90 active:scale-95 transition-all">
                ورود
            </button>
        </form>

        <!-- ورود با اثر انگشت (فقط اگر مرورگر پشتیبانی کند نمایش داده می‌شود) -->
        <div id="fpWrap" class="hidden mt-4">
            <button type="button" id="fpBtn"
                class="w-full flex items-center justify-center gap-2 border border-zinc-300 dark:border-zinc-700 text-zinc-700 dark:text-zinc-200 rounded-xl py-2.5 text-sm font-medium active:scale-95 transition-all">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 11c0 3.517-1.009 6.799-2.753 9.571m-3.44-2.04l.054-.09A13.916 13.916 0 008 11a4 4 0 118 0c0 1.017-.07 2.019-.203 3m-2.118 6.844A21.88 21.88 0 0015.171 17m3.839 1.132c.645-2.266.99-4.659.99-7.132A8 8 0 008 4.07M3 15.364c.64-1.319 1-2.8 1-4.364 0-1.457.39-2.823 1.07-4"/></svg>
                ورود با اثر انگشت
            </button>
            <p id="fpErr" class="hidden text-xs text-red-500 text-center mt-2"></p>
        </div>

        <button onclick="toggleTheme()" class="mx-auto mt-6 flex items-center gap-2 text-xs text-zinc-500 dark:text-zinc-400">
            <svg class="w-4 h-4 hidden dark:block" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 3v1m0 16v1m9-9h-1M4 12H3m15.364 6.364l-.707-.707M6.343 6.343l-.707-.707m12.728 0l-.707.707M6.343 17.657l-.707.707M16 12a4 4 0 11-8 0 4 4 0 018 0z"/></svg>
            <svg class="w-4 h-4 block dark:hidden" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20.354 15.354A9 9 0 018.646 3.646 9.003 9.003 0 0012 21a9.003 9.003 0 008.354-5.646z"/></svg>
            تغییر تم
        </button>

        <?php
        // پایین صفحه‌ی ورود: تصویر آموزشگاه + آدرس، تلفن، اینستاگرام + اعتبار برنامه‌نویس
        require_once __DIR__ . '/includes/ui.php';
        $loginAbout = ui_school_info($pdo);
        ?>
        <div class="mt-8 pt-6 border-t border-zinc-200 dark:border-zinc-800">
            <img src="assets/images/login_banner.jpg" alt="<?= e($appName) ?>" class="w-full rounded-2xl" loading="lazy">
            <div class="mt-4 space-y-1.5 text-center text-[11px] text-zinc-500 dark:text-zinc-400 leading-6">
                <?php if (!empty($loginAbout['address'])): ?>
                <p>📍 <?= e($loginAbout['address']) ?></p>
                <?php endif; ?>
                <?php if (!empty($loginAbout['phone'])): ?>
                <p>📞 <a href="tel:<?= e(preg_replace('/\D+/', '', ui_en_digits($loginAbout['phone']))) ?>" dir="ltr" class="underline"><?= e(ui_fmt_phone($loginAbout['phone'])) ?></a></p>
                <?php endif; ?>
                <?php if (!empty($loginAbout['instagram'])): ?>
                <p>📷 <a href="<?= e($loginAbout['instagram']) ?>" target="_blank" rel="noopener" dir="ltr" class="underline"><?= e(ui_short_url($loginAbout['instagram'])) ?></a></p>
                <?php endif; ?>
            </div>
            <p class="mt-5 text-center text-[10px] text-zinc-400 dark:text-zinc-500 leading-5">
                طراحی و برنامه‌نویسی: متین سالاری‌پور<br>
                <a href="tel:09113587730" dir="ltr" class="underline">۰۹۱۱ ۳۵۸ ۷۷ ۳۰</a>
            </p>
        </div>
    </div>
    <?= theme_toggle_script() ?>
    <script>
        (function () {
            var splash = document.getElementById('app-splash');
            if (!splash) return;
            var MIN_VISIBLE_MS = 900;
            var start = Date.now();
            function hideSplash() {
                var elapsed = Date.now() - start;
                var wait = Math.max(MIN_VISIBLE_MS - elapsed, 0);
                setTimeout(function () {
                    splash.classList.add('splash-hide');
                    setTimeout(function () { splash.remove(); }, 550);
                }, wait);
            }
            if (document.readyState === 'complete') {
                hideSplash();
            } else {
                window.addEventListener('load', hideSplash);
            }
        })();
    </script>
<script>
(function () {
    if (!window.PublicKeyCredential || location.protocol !== 'https:') return;
    document.getElementById('fpWrap').classList.remove('hidden');
    const b64uToBuf = s => { s = s.replace(/-/g, '+').replace(/_/g, '/'); s += '='.repeat((4 - s.length % 4) % 4); return Uint8Array.from(atob(s), c => c.charCodeAt(0)).buffer; };
    const bufToB64u = b => btoa(String.fromCharCode(...new Uint8Array(b))).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
    const post = async body => { const r = await fetch('webauthn.php', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) }); const j = await r.json(); if (!r.ok) throw new Error(j.error || 'خطا'); return j; };
    document.getElementById('fpBtn').addEventListener('click', async () => {
        const err = document.getElementById('fpErr'); err.classList.add('hidden');
        try {
            const o = await post({ action: 'login_options' });
            o.challenge = b64uToBuf(o.challenge);
            const a = await navigator.credentials.get({ publicKey: o });
            const res = await post({ action: 'login_verify', id: bufToB64u(a.rawId),
                clientDataJSON: bufToB64u(a.response.clientDataJSON), authenticatorData: bufToB64u(a.response.authenticatorData), signature: bufToB64u(a.response.signature) });
            location.href = res.redirect;
        } catch (e) {
            err.textContent = e.name === 'NotAllowedError'
                ? 'ورود لغو شد یا هنوز اثر انگشتی برای این سایت روی این دستگاه فعال نشده است. ابتدا با رمز وارد شوید و از «ورود با اثر انگشت» در داشبورد آن را فعال کنید.'
                : 'ورود با اثر انگشت انجام نشد. دوباره تلاش کنید یا با نام کاربری و رمز وارد شوید.';
            err.classList.remove('hidden');
        }
    });
})();
</script>
</body>
</html>