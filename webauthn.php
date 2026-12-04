<?php
// webauthn.php — endpoint JSON برای ثبت و ورود با اثر انگشت
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/webauthn.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function wa_out(array $d, int $code = 200): never { http_response_code($code); echo json_encode($d, JSON_UNESCAPED_UNICODE); exit; }

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== 0) {
    wa_out(['error' => 'درخواست نامعتبر.'], 400);          // جلوگیری از CSRF با فرم ساده
}
if (empty($_SERVER['HTTPS']) && (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') !== 'https')) {
    wa_out(['error' => 'ورود با اثر انگشت فقط روی HTTPS کار می‌کند.'], 400);
}
$in = json_decode(file_get_contents('php://input'), true);
if (!is_array($in)) wa_out(['error' => 'درخواست نامعتبر.'], 400);
$action = $in['action'] ?? '';

try {
    switch ($action) {
        // ---------- ثبت (کاربر باید وارد شده باشد) ----------
        case 'register_options':
            if (!is_logged_in()) wa_out(['error' => 'ابتدا وارد حساب شوید.'], 401);
            if (is_shared_student_user()) wa_out(['error' => 'این بخش برای حساب مهمان در دسترس نیست.'], 403);
            $uid = (int)$_SESSION['user']['id'];
            $ch  = wa_new_challenge('register', ['uid' => $uid]);
            $st = $pdo->prepare("SELECT credential_id FROM webauthn_credentials WHERE user_id=?");
            $st->execute([$uid]);
            wa_out([
                'challenge' => $ch,
                'rp'   => ['name' => (get_settings()['app_name'] ?? 'آموزشگاه'), 'id' => wa_rp_id()],
                'user' => ['id' => wa_b64u_enc('u' . $uid), 'name' => 'user' . $uid, 'displayName' => $_SESSION['user']['full_name'] ?? 'کاربر'],
                'pubKeyCredParams' => [['type' => 'public-key', 'alg' => -7], ['type' => 'public-key', 'alg' => -257]],
                'authenticatorSelection' => ['authenticatorAttachment' => 'platform', 'residentKey' => 'required', 'requireResidentKey' => true, 'userVerification' => 'required'],
                'excludeCredentials' => array_map(fn($r) => ['type' => 'public-key', 'id' => $r['credential_id']], $st->fetchAll()),
                'attestation' => 'none', 'timeout' => 60000,
            ]);

        case 'register_verify':
            if (!is_logged_in()) wa_out(['error' => 'ابتدا وارد حساب شوید.'], 401);
            if (is_shared_student_user()) wa_out(['error' => 'این بخش برای حساب مهمان در دسترس نیست.'], 403);
            wa_register($pdo, (int)$_SESSION['user']['id'], $in, trim((string)($in['label'] ?? 'گوشی من')) ?: 'گوشی من');
            wa_out(['ok' => true]);

        // ---------- ورود (بدون نیاز به نام کاربری؛ کلید در گوشی ذخیره است) ----------
        case 'login_options':
            $ch = wa_new_challenge('login');
            wa_out(['challenge' => $ch, 'rpId' => wa_rp_id(), 'userVerification' => 'required', 'timeout' => 60000, 'allowCredentials' => []]);

        case 'login_verify':
            $user = wa_login($pdo, $in);
            session_regenerate_id(true);
            $_SESSION['user'] = ['id' => $user['id'], 'role' => $user['role'], 'full_name' => $user['full_name'], 'avatar' => $user['avatar']];
            wa_out(['ok' => true, 'redirect' => BASE_URL . '/' . $user['role'] . '/dashboard.php']);

        // ---------- حذف ----------
        case 'delete':
            if (!is_logged_in()) wa_out(['error' => 'ابتدا وارد حساب شوید.'], 401);
            if (is_shared_student_user()) wa_out(['error' => 'این بخش برای حساب مهمان در دسترس نیست.'], 403);
            $pdo->prepare("DELETE FROM webauthn_credentials WHERE id=? AND user_id=?")->execute([(int)($in['id'] ?? 0), $_SESSION['user']['id']]);
            wa_out(['ok' => true]);
    }
    wa_out(['error' => 'درخواست نامعتبر.'], 400);
} catch (RuntimeException $e) {
    wa_out(['error' => $e->getMessage()], 400);
} catch (Throwable $e) {
    wa_out(['error' => 'خطای سرور. مطمئن شوید migration دیتابیس اجرا شده است.'], 500);
}
