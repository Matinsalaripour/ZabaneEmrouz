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
    $sharedUsername = shared_student_username();

    if ($username === '' || $password === '') {
        $error = 'نام کاربری و رمز عبور را وارد کنید.';
    } elseif (shared_student_credentials_valid($username, $password)) {
        session_regenerate_id(true);
        $_SESSION['user'] = [
            'id' => 0,
            'role' => 'parent',
            'full_name' => 'دانش‌آموز مهمان',
            'avatar' => null,
            'shared_student' => true,
        ];
        redirect('parent/dashboard.php');
    } elseif ($sharedUsername !== null && hash_equals($sharedUsername, $username)) {
        $error = 'نام کاربری یا رمز عبور اشتباه است.';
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
        .login-screen {
            position: relative;
            isolation: isolate;
            min-height: 100svh;
            display: grid;
            place-items: center;
            overflow: hidden;
            padding: 24px;
            background:
                radial-gradient(ellipse at 12% 12%, rgba(16, 185, 129, .16), transparent 34%),
                radial-gradient(ellipse at 88% 90%, rgba(239, 68, 68, .10), transparent 34%),
                linear-gradient(145deg, #f3f8ff, #f8fafc 52%, #effaf5);
        }
        .dark .login-screen {
            background:
                radial-gradient(ellipse at 12% 12%, rgba(16, 185, 129, .15), transparent 34%),
                radial-gradient(ellipse at 88% 90%, rgba(239, 68, 68, .12), transparent 34%),
                linear-gradient(145deg, #101c2c, #111827 52%, #10231e);
        }
        .login-screen::before,
        .login-screen::after {
            content: '';
            position: fixed;
            z-index: -1;
            width: 240px;
            aspect-ratio: 1;
            border-radius: 50%;
            filter: blur(70px);
            opacity: .35;
            pointer-events: none;
            animation: loginOrb 12s ease-in-out infinite alternate;
        }
        .login-screen::before {
            top: -110px;
            left: -70px;
            background: #34d399;
        }
        .login-screen::after {
            right: -80px;
            bottom: -120px;
            background: #f87171;
            animation-delay: -5s;
        }
        @keyframes loginOrb {
            to { transform: translate3d(22px, 30px, 0) scale(1.12); }
        }
        .login-card {
            position: relative;
            z-index: 2;
            width: min(100%, 900px);
            display: grid;
            grid-template-columns: minmax(0, 1fr) minmax(0, .88fr);
            direction: ltr;
            overflow: hidden;
            border: 1px solid rgba(16, 185, 129, .22);
            border-radius: 28px;
            background: rgba(255, 255, 255, .86);
            box-shadow: 0 28px 90px rgba(15, 23, 42, .14), 0 8px 32px rgba(16, 185, 129, .08);
            backdrop-filter: blur(22px);
            animation: loginCardEnter .7s cubic-bezier(.2, .8, .2, 1) both;
        }
        .dark .login-card {
            background: rgba(24, 24, 27, .88);
            box-shadow: 0 28px 90px rgba(0, 0, 0, .36);
        }
        @keyframes loginCardEnter {
            from { opacity: 0; transform: translateY(18px) scale(.985); }
            to { opacity: 1; transform: translateY(0) scale(1); }
        }
        .login-snowfall {
            position: absolute;
            z-index: 3;
            inset: 0;
            overflow: hidden;
            pointer-events: none;
        }
        .login-snowfall i {
            position: absolute;
            top: -12px;
            left: var(--snow-x);
            width: var(--snow-size);
            height: var(--snow-size);
            border-radius: 50%;
            background: rgba(255, 255, 255, .88);
            box-shadow: 0 0 8px rgba(255, 255, 255, .75);
            opacity: .7;
            animation: snowFall var(--snow-speed) linear var(--snow-delay) infinite;
        }
        @keyframes snowFall {
            to { transform: translate3d(var(--snow-drift), 110vh, 0); }
        }
        .login-main,
        .login-info {
            min-width: 0;
            direction: rtl;
        }
        .login-main {
            padding: 38px clamp(24px, 5vw, 52px) 25px;
        }
        .login-brand {
            display: flex;
            align-items: center;
            gap: 13px;
            margin-bottom: 24px;
        }
        .login-brand-logo {
            flex: 0 0 52px;
            width: 52px;
            height: 52px;
            border-radius: 17px;
            box-shadow: 0 9px 24px rgba(79, 70, 229, .2);
        }
        .login-brand h1 { margin: 0; }
        .login-brand p { margin: 2px 0 0; }
        .login-form {
            padding: 20px;
            border-radius: 20px;
        }
        .login-form input:focus {
            border-color: #16a34a;
            box-shadow: 0 0 0 3px rgba(34, 197, 94, .13);
        }
        .login-form button[type="submit"] {
            background: linear-gradient(110deg, #14532d, #166534 58%, #b91c1c);
            box-shadow: 0 8px 18px rgba(22, 101, 52, .18);
        }
        .login-form button[type="submit"]:hover {
            box-shadow: 0 10px 24px rgba(22, 101, 52, .25);
        }
        .login-form input { min-height: 44px; }
        .login-theme {
            margin: 16px auto 0;
            transition: color .2s ease, transform .2s ease;
        }
        .login-theme:hover { color: #6366f1; transform: translateY(-2px); }
        .login-info {
            position: relative;
            display: flex;
            flex-direction: column;
            justify-content: center;
            padding: 28px;
            overflow: hidden;
            background: linear-gradient(145deg, rgba(220, 252, 231, .66), rgba(254, 242, 242, .52));
            border-right: 1px solid rgba(16, 185, 129, .16);
        }
        .login-info::before,
        .login-info::after {
            content: '';
            position: absolute;
            z-index: 0;
            border: 1px solid rgba(99, 102, 241, .13);
            border-radius: 50%;
            pointer-events: none;
        }
        .login-info::before {
            width: 250px;
            height: 250px;
            top: -150px;
            right: -120px;
            box-shadow: 0 0 0 18px rgba(99, 102, 241, .035), 0 0 0 38px rgba(99, 102, 241, .025);
        }
        .login-info::after {
            width: 170px;
            height: 170px;
            bottom: -115px;
            left: -90px;
            border-color: rgba(14, 165, 233, .15);
            box-shadow: 0 0 0 18px rgba(14, 165, 233, .035), 0 0 0 38px rgba(14, 165, 233, .025);
        }
        .dark .login-info {
            background: linear-gradient(145deg, rgba(20, 83, 45, .28), rgba(127, 29, 29, .16));
        }
        .login-info-content,
        .login-credit {
            position: relative;
            z-index: 1;
        }
        .login-info-content {
            width: 100%;
            margin: auto 0;
        }
        .login-info-heading {
            display: flex;
            align-items: center;
            gap: 16px;
            margin-bottom: 22px;
        }
        .login-info-mark {
            flex: 0 0 68px;
            width: 68px;
            height: 68px;
            display: grid;
            place-items: center;
            border: 1px solid rgba(255, 255, 255, .6);
            border-radius: 22px;
            background: linear-gradient(145deg, #6366f1, #8b5cf6 55%, #0ea5e9);
            box-shadow: 0 12px 28px rgba(79, 70, 229, .25), inset 0 1px rgba(255, 255, 255, .35);
            color: #fff;
            font-size: 30px;
            font-weight: 800;
            animation: infoMarkFloat 4s ease-in-out infinite;
        }
        @keyframes infoMarkFloat {
            0%, 100% { transform: translateY(0); }
            50% { transform: translateY(-5px); }
        }
        .login-info-overline {
            color: #6366f1;
            font-size: 11px;
            font-weight: 600;
        }
        .dark .login-info-overline { color: #a5b4fc; }
        .login-info-heading h2 {
            margin: 2px 0 0;
            color: #18181b;
            font-size: 22px;
            line-height: 1.35;
        }
        .dark .login-info-heading h2 { color: #fafafa; }
        .login-info-caption {
            margin: 4px 0 0;
            color: #64748b;
            font-size: 12px;
        }
        .dark .login-info-caption { color: #a1a1aa; }
        .login-school-details {
            display: flex;
            flex-direction: column;
            gap: 9px;
            margin-top: 0;
            color: #64748b;
            font-size: 13px;
            line-height: 1.7;
        }
        .dark .login-school-details { color: #a1a1aa; }
        .login-school-details p {
            display: flex;
            align-items: center;
            min-height: 40px;
            margin: 0;
            padding: 7px 12px;
            border: 1px solid rgba(148, 163, 184, .18);
            border-radius: 14px;
            background: rgba(255, 255, 255, .52);
            box-shadow: 0 5px 16px rgba(30, 41, 59, .035);
        }
        .dark .login-school-details p { background: rgba(39, 39, 42, .48); }
        .login-school-details a {
            text-decoration: none;
            transition: color .2s ease;
        }
        .login-school-details a:hover { color: #6366f1; }
        .login-credit {
            position: relative;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
            margin: 18px 0 0;
            padding: 15px 0 0;
            border-top: 1px solid rgba(148, 163, 184, .24);
            text-align: center;
            color: #64748b;
            font-size: 13px;
            animation: creditEnter .9s .25s both;
        }
        .dark .login-credit { color: #a1a1aa; }
        .login-credit span { line-height: 1.6; }
        .login-credit br { display: none; }
        @keyframes creditEnter {
            from { opacity: 0; transform: translateY(9px); }
            to { opacity: 1; transform: translateY(0); }
        }
        .login-credit a {
            direction: ltr;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-height: 34px;
            padding: 0 15px;
            border: 1px solid rgba(99, 102, 241, .2);
            border-radius: 999px;
            background: rgba(99, 102, 241, .08);
            color: #4f46e5;
            text-decoration: none;
            transition: transform .2s ease, box-shadow .2s ease, background .2s ease;
        }
        .dark .login-credit a { color: #c4b5fd; }
        .login-credit a:hover {
            transform: translateY(-2px);
            background: rgba(99, 102, 241, .14);
            box-shadow: 0 7px 20px rgba(99, 102, 241, .18);
        }
        @media (max-width: 680px) {
            .login-screen { padding: 12px; }
            .login-card {
                width: min(100%, 440px);
                grid-template-columns: 1fr;
                border-radius: 23px;
            }
            .login-main { padding: 19px 20px 14px; }
            .login-brand { gap: 11px; margin-bottom: 15px; }
            .login-brand-logo { flex-basis: 44px; width: 44px; height: 44px; border-radius: 14px; }
            .login-form { padding: 15px; border-radius: 17px; }
            .login-info {
                display: flex;
                flex-direction: column;
                align-items: center;
                gap: 0;
                padding: 13px 16px;
                border-top: 1px solid rgba(148, 163, 184, .18);
                border-right: 0;
            }
            .login-info::before,
            .login-info::after,
            .login-info-heading { display: none; }
            .login-info > div:first-child { width: 100%; }
            .login-school-details {
                align-items: center;
                gap: 2px;
                margin: 10px 0 0;
                text-align: center;
                font-size: 11px;
                line-height: 1.65;
            }
            .login-school-details p {
                display: block;
                min-height: 0;
                padding: 0;
                border: 0;
                border-radius: 0;
                background: transparent;
                box-shadow: none;
            }
            .login-credit {
                flex-direction: row;
                justify-content: center;
                flex-wrap: wrap;
                gap: 7px;
                margin: 0;
                padding: 7px 0 0;
                border-top: 0;
                font-size: 11px;
            }
            .login-credit br { display: initial; }
            .login-credit a { min-height: 30px; }
            .login-theme { margin-top: 11px; }
        }
        @media (max-width: 360px) {
            .login-screen { padding: 8px; }
            .login-main { padding: 15px 14px 11px; }
            .login-info { gap: 0; padding: 11px; }
            .login-school-details { margin-top: 8px; font-size: 10px; }
            .login-credit { font-size: 10px; }
        }
        @media (max-height: 700px) {
            .login-screen { padding-top: 10px; padding-bottom: 10px; }
            .login-main { padding-top: 20px; padding-bottom: 15px; }
            .login-brand { margin-bottom: 12px; }
            .login-form { padding-top: 14px; padding-bottom: 14px; }
        }
        @media (max-width: 680px) and (max-height: 700px) {
            .login-main { padding-top: 12px; padding-bottom: 9px; }
            .login-brand { margin-bottom: 9px; }
            .login-info { padding-top: 9px; padding-bottom: 9px; }
            .login-credit { padding-top: 4px; }
            .login-credit a { min-height: 27px; }
        }
        @media (prefers-reduced-motion: reduce) {
            .login-screen::before,
            .login-screen::after,
            .login-card,
            .login-credit,
            .login-snowfall i {
                animation: none !important;
            }
        }
    </style>
    <link href="assets/css/login-holiday.css" rel="stylesheet">
</head>
<body class="ze-login-page bg-zinc-100 dark:bg-zinc-950">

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
                <img src="<?= e($appLogo) ?>" class="splash-logo-core" style="object-fit:cover;" alt="<?= e($appName) ?>" onerror="this.hidden=true; this.nextElementSibling.hidden=false">
                <div class="splash-logo-core" hidden><?= e(mb_substr($appName, 0, 1)) ?></div>
            <?php else: ?>
                <div class="splash-logo-core"><?= e(mb_substr($appName, 0, 1)) ?></div>
            <?php endif; ?>
        </div>
        <div class="splash-title">زبان امروز</div>
        <div class="splash-subtitle">ZABANE EMROUZ</div>
        <div class="splash-dots"><span></span><span></span><span></span></div>
    </div>

    <main class="login-screen">
      <div class="login-snowfall" aria-hidden="true">
        <i style="--snow-x: 5%; --snow-size: 4px; --snow-speed: 9s; --snow-delay: -2s; --snow-drift: 28px"></i>
        <i style="--snow-x: 14%; --snow-size: 3px; --snow-speed: 12s; --snow-delay: -7s; --snow-drift: -18px"></i>
        <i style="--snow-x: 25%; --snow-size: 5px; --snow-speed: 10s; --snow-delay: -4s; --snow-drift: 24px"></i>
        <i style="--snow-x: 38%; --snow-size: 3px; --snow-speed: 13s; --snow-delay: -9s; --snow-drift: -25px"></i>
        <i style="--snow-x: 51%; --snow-size: 4px; --snow-speed: 11s; --snow-delay: -1s; --snow-drift: 20px"></i>
        <i style="--snow-x: 63%; --snow-size: 3px; --snow-speed: 14s; --snow-delay: -6s; --snow-drift: -22px"></i>
        <i style="--snow-x: 74%; --snow-size: 5px; --snow-speed: 10s; --snow-delay: -3s; --snow-drift: 17px"></i>
        <i style="--snow-x: 86%; --snow-size: 3px; --snow-speed: 12s; --snow-delay: -8s; --snow-drift: -20px"></i>
        <i style="--snow-x: 96%; --snow-size: 4px; --snow-speed: 9s; --snow-delay: -5s; --snow-drift: 25px"></i>
      </div>
      <div class="login-card">
        <section class="login-main">
        <div class="login-brand">
            <?php if ($appLogo): ?>
                <img src="<?= e($appLogo) ?>" class="login-brand-logo object-cover" alt="<?= e($appName) ?>" onerror="this.hidden=true; this.nextElementSibling.hidden=false">
                <span class="login-brand-logo login-brand-fallback" hidden><?= e(mb_substr($appName, 0, 1)) ?></span>
            <?php else: ?>
                <div class="login-brand-logo bg-gradient-to-br from-blue-500 to-violet-600 flex items-center justify-center text-white text-xl font-bold">
                    <?= e(mb_substr($appName, 0, 1)) ?>
                </div>
            <?php endif; ?>
            <div>
                <h1 class="text-zinc-900 dark:text-white text-lg font-medium"><?= e($appName) ?></h1>
                <p class="text-zinc-500 dark:text-zinc-400 text-xs">ورود به پنل کاربری</p>
            </div>
        </div>

        <form method="POST" class="login-form bg-white dark:bg-zinc-900 border border-zinc-200 dark:border-zinc-800 space-y-4">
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

        <button onclick="toggleTheme()" class="login-theme flex items-center gap-2 text-xs text-zinc-500 dark:text-zinc-400">
            <svg class="w-4 h-4 hidden dark:block" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 3v1m0 16v1m9-9h-1M4 12H3m15.364 6.364l-.707-.707M6.343 6.343l-.707-.707m12.728 0l-.707.707M6.343 17.657l-.707.707M16 12a4 4 0 11-8 0 4 4 0 018 0z"/></svg>
            <svg class="w-4 h-4 block dark:hidden" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20.354 15.354A9 9 0 018.646 3.646 9.003 9.003 0 0012 21a9.003 9.003 0 008.354-5.646z"/></svg>
            تغییر تم
        </button>
        </section>

        <section class="login-info">
        <?php
        // اطلاعات آموزشگاه و اعتبار برنامه‌نویس در صفحه‌ی ورود
        require_once __DIR__ . '/includes/ui.php';
        $loginAbout = ui_school_info($pdo);
        ?>
            <div class="login-info-content">
                <div class="login-info-heading">
                    <div class="login-info-mark" aria-hidden="true"><?= e(mb_substr($appName, 0, 1)) ?></div>
                    <div>
                        <span class="login-info-overline">آموزشگاه زبان</span>
                        <h2><?= e($appName) ?></h2>
                        <p class="login-info-caption">راه‌های ارتباطی</p>
                    </div>
                </div>
            <div class="login-school-details">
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
            </div>
            <div class="login-credit">
                <span>
                طراحی و برنامه‌نویسی: متین سالاری‌پور<br>
                </span>
                <a href="tel:09113587730" dir="ltr">۰۹۱۱ ۳۵۸ ۷۷ ۳۰</a>
            </div>
        </section>
      </div>
    </main>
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