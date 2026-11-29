<?php
// =====================================================================
// includes/webauthn.php — ورود با اثر انگشت / قفل صفحه‌ی گوشی (WebAuthn / Passkey)
// پیاده‌سازی سبک و بدون کتابخانه‌ی خارجی (attestation = none، الگوریتم‌های ES256 و RS256).
//
// امنیت:
//  • challenge یک‌بارمصرف است، در سشن نگه‌داری می‌شود و ۵ دقیقه اعتبار دارد.
//  • origin و rpId با دامنه‌ی فعلی سایت (HTTPS) مطابقت داده می‌شود.
//  • امضای اثر انگشت با کلید عمومیِ ذخیره‌شده راستی‌آزمایی می‌شود؛ userVerification
//    اجباری است (یعنی واقعاً اثر انگشت/PIN گوشی لازم است).
//  • شمارنده‌ی امضا (signCount) برای تشخیص کلون‌شدن کلید بررسی می‌شود.
// =====================================================================

function wa_b64u_enc(string $bin): string { return rtrim(strtr(base64_encode($bin), '+/', '-_'), '='); }
function wa_b64u_dec(string $s): string   { return (string)base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4), true); }

function wa_rp_id(): string
{
    $host = $_SERVER['HTTP_HOST'] ?? '';
    return strtolower(preg_replace('/:\d+$/', '', $host));
}
function wa_origin(): string
{
    return 'https://' . strtolower($_SERVER['HTTP_HOST'] ?? '');
}

// ---------------------------- CBOR (حداقل لازم) ----------------------------
function wa_cbor_decode(string $data, int &$pos = 0)
{
    $b = ord($data[$pos++]);
    $major = $b >> 5; $ai = $b & 31;
    $len = function () use (&$data, &$pos, $ai) {
        if ($ai < 24) return $ai;
        $n = match ($ai) { 24 => 1, 25 => 2, 26 => 4, 27 => 8, default => throw new RuntimeException('cbor') };
        $v = 0; for ($i = 0; $i < $n; $i++) $v = ($v << 8) | ord($data[$pos++]);
        return $v;
    };
    switch ($major) {
        case 0: return $len();
        case 1: return -1 - $len();
        case 2: $l = $len(); $s = substr($data, $pos, $l); $pos += $l; return $s;
        case 3: $l = $len(); $s = substr($data, $pos, $l); $pos += $l; return $s;
        case 4: $l = $len(); $a = []; for ($i = 0; $i < $l; $i++) $a[] = wa_cbor_decode($data, $pos); return $a;
        case 5: $l = $len(); $m = []; for ($i = 0; $i < $l; $i++) { $k = wa_cbor_decode($data, $pos); $m[$k] = wa_cbor_decode($data, $pos); } return $m;
        case 7: return match ($ai) { 20 => false, 21 => true, 22, 23 => null, default => throw new RuntimeException('cbor simple') };
    }
    throw new RuntimeException('cbor');
}

// ---------------------------- تبدیل کلید COSE به PEM ----------------------------
function wa_der_len(int $n): string { return $n < 128 ? chr($n) : ($n < 256 ? "\x81" . chr($n) : "\x82" . chr($n >> 8) . chr($n & 255)); }
function wa_der(int $tag, string $c): string { return chr($tag) . wa_der_len(strlen($c)) . $c; }
function wa_der_uint(string $b): string { $b = ltrim($b, "\x00"); if ($b === '' || ord($b[0]) > 127) $b = "\x00" . $b; return wa_der(0x02, $b); }

function wa_cose_to_pem(array $cose): string
{
    $kty = $cose[1] ?? null; $alg = $cose[3] ?? null;
    if ($kty === 2 && $alg === -7) {                      // EC2 / ES256 (P-256)
        if (($cose[-1] ?? null) !== 1) throw new RuntimeException('منحنی پشتیبانی نمی‌شود.');
        $x = $cose[-2] ?? ''; $y = $cose[-3] ?? '';
        if (strlen($x) !== 32 || strlen($y) !== 32) throw new RuntimeException('کلید نامعتبر.');
        $der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . "\x04" . $x . $y;
    } elseif ($kty === 3 && $alg === -257) {              // RSA / RS256
        $rsa = wa_der(0x30, wa_der_uint($cose[-1] ?? '') . wa_der_uint($cose[-2] ?? ''));
        $algId = hex2bin('300d06092a864886f70d0101010500');
        $der = wa_der(0x30, $algId . wa_der(0x03, "\x00" . $rsa));
    } else {
        throw new RuntimeException('الگوریتم کلید پشتیبانی نمی‌شود.');
    }
    return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
}

// ---------------------------- challenge ----------------------------
function wa_new_challenge(string $purpose, array $extra = []): string
{
    $ch = random_bytes(32);
    $_SESSION['wa_challenge'] = ['c' => wa_b64u_enc($ch), 'p' => $purpose, 't' => time()] + $extra;
    return wa_b64u_enc($ch);
}
function wa_take_challenge(string $purpose): array
{
    $c = $_SESSION['wa_challenge'] ?? null;
    unset($_SESSION['wa_challenge']);                      // یک‌بارمصرف
    if (!$c || $c['p'] !== $purpose || time() - $c['t'] > 300) throw new RuntimeException('درخواست منقضی شده؛ دوباره تلاش کنید.');
    return $c;
}

/** بررسی clientDataJSON مشترک بین ثبت و ورود */
function wa_check_client_data(string $json, string $type, string $challenge): void
{
    $cd = json_decode($json, true);
    if (!is_array($cd) || ($cd['type'] ?? '') !== $type) throw new RuntimeException('داده‌ی نامعتبر.');
    if (!hash_equals($challenge, (string)($cd['challenge'] ?? ''))) throw new RuntimeException('challenge نامعتبر.');
    if (!hash_equals(wa_origin(), (string)($cd['origin'] ?? ''))) throw new RuntimeException('دامنه نامعتبر.');
}

/** ثبت اثر انگشت جدید برای کاربر وارد‌شده */
function wa_register(PDO $pdo, int $userId, array $in, string $label): void
{
    $ch = wa_take_challenge('register');
    if ((int)$ch['uid'] !== $userId) throw new RuntimeException('نشست نامعتبر.');
    $clientData = wa_b64u_dec($in['clientDataJSON'] ?? '');
    wa_check_client_data($clientData, 'webauthn.create', $ch['c']);

    $att = wa_cbor_decode(wa_b64u_dec($in['attestationObject'] ?? ''));
    $auth = $att['authData'] ?? '';
    if (strlen($auth) < 55) throw new RuntimeException('داده‌ی نامعتبر.');
    if (!hash_equals(hash('sha256', wa_rp_id(), true), substr($auth, 0, 32))) throw new RuntimeException('rpId نامعتبر.');
    $flags = ord($auth[32]);
    if (!($flags & 0x01) || !($flags & 0x04) || !($flags & 0x40)) throw new RuntimeException('تأیید هویت (اثر انگشت/قفل صفحه) انجام نشد.');

    $signCount = unpack('N', substr($auth, 33, 4))[1];
    $credLen   = unpack('n', substr($auth, 53, 2))[1];
    $credId    = substr($auth, 55, $credLen);
    $pos = 55 + $credLen;
    $cose = wa_cbor_decode($auth, $pos);
    $pem  = wa_cose_to_pem($cose);

    $pdo->prepare("INSERT INTO webauthn_credentials (user_id, credential_id, public_key_pem, sign_count, label) VALUES (?,?,?,?,?)")
        ->execute([$userId, wa_b64u_enc($credId), $pem, $signCount, mb_substr($label, 0, 100)]);
}

/** تأیید ورود؛ در صورت موفقیت ردیف کاربر را برمی‌گرداند */
function wa_login(PDO $pdo, array $in): array
{
    $ch = wa_take_challenge('login');
    $credIdB64 = (string)($in['id'] ?? '');
    $st = $pdo->prepare("SELECT * FROM webauthn_credentials WHERE credential_id=?");
    $st->execute([$credIdB64]);
    $cred = $st->fetch();
    if (!$cred) throw new RuntimeException('این اثر انگشت برای هیچ حسابی ثبت نشده است.');

    $clientData = wa_b64u_dec($in['clientDataJSON'] ?? '');
    $authData   = wa_b64u_dec($in['authenticatorData'] ?? '');
    $sig        = wa_b64u_dec($in['signature'] ?? '');
    wa_check_client_data($clientData, 'webauthn.get', $ch['c']);

    if (strlen($authData) < 37 || !hash_equals(hash('sha256', wa_rp_id(), true), substr($authData, 0, 32))) throw new RuntimeException('rpId نامعتبر.');
    $flags = ord($authData[32]);
    if (!($flags & 0x01) || !($flags & 0x04)) throw new RuntimeException('تأیید هویت (اثر انگشت/قفل صفحه) انجام نشد.');

    $signed = $authData . hash('sha256', $clientData, true);
    if (openssl_verify($signed, $sig, $cred['public_key_pem'], OPENSSL_ALGO_SHA256) !== 1) throw new RuntimeException('امضا نامعتبر است.');

    $count = unpack('N', substr($authData, 33, 4))[1];
    if (($count > 0 || (int)$cred['sign_count'] > 0) && $count <= (int)$cred['sign_count']) throw new RuntimeException('کلید امنیتی معتبر نیست (احتمال کپی‌شدن).');
    $pdo->prepare("UPDATE webauthn_credentials SET sign_count=?, last_used_at=NOW() WHERE id=?")->execute([$count, $cred['id']]);

    $st = $pdo->prepare("SELECT * FROM users WHERE id=? AND is_active=1");
    $st->execute([$cred['user_id']]);
    $user = $st->fetch();
    if (!$user) throw new RuntimeException('حساب کاربری غیرفعال است.');
    return $user;
}
