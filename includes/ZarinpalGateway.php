<?php
declare(strict_types=1);

/**
 * کلاس اتصال به درگاه پرداخت زرین‌پال
 * مستندات: https://docs.zarinpal.com
 */
class ZarinpalGateway
{
    private string $merchantId;
    private bool $sandbox;

    // آدرس‌های API زرین‌پال
    private const REQUEST_URL_LIVE  = 'https://api.zarinpal.com/pg/v4/payment/request.json';
    private const VERIFY_URL_LIVE   = 'https://api.zarinpal.com/pg/v4/payment/verify.json';
    private const STARTPAY_URL_LIVE = 'https://www.zarinpal.com/pg/StartPay/';

    private const REQUEST_URL_SANDBOX  = 'https://sandbox.zarinpal.com/pg/v4/payment/request.json';
    private const VERIFY_URL_SANDBOX   = 'https://sandbox.zarinpal.com/pg/v4/payment/verify.json';
    private const STARTPAY_URL_SANDBOX = 'https://sandbox.zarinpal.com/pg/StartPay/';

    public function __construct(string $merchantId, bool $sandbox = true)
    {
        $this->merchantId = $merchantId;
        $this->sandbox    = $sandbox;
    }

    private function requestUrl(): string
    {
        return $this->sandbox ? self::REQUEST_URL_SANDBOX : self::REQUEST_URL_LIVE;
    }

    private function verifyUrl(): string
    {
        return $this->sandbox ? self::VERIFY_URL_SANDBOX : self::VERIFY_URL_LIVE;
    }

    private function startPayUrl(): string
    {
        return $this->sandbox ? self::STARTPAY_URL_SANDBOX : self::STARTPAY_URL_LIVE;
    }

    /**
     * شروع یک تراکنش پرداخت — کاربر باید به لینک نتیجه هدایت شود
     *
     * @param int    $amountRial مبلغ به ریال
     * @param string $description توضیح تراکنش
     * @param string $callbackUrl آدرس بازگشت بعد از پرداخت
     * @param string $mobile شماره موبایل پرداخت‌کننده (اختیاری)
     * @return array{success:bool, authority?:string, pay_url?:string, error?:string}
     */
    public function requestPayment(int $amountRial, string $description, string $callbackUrl, string $mobile = ''): array
    {
        $payload = [
            'merchant_id'  => $this->merchantId,
            'amount'       => $amountRial,
            'description'  => $description,
            'callback_url' => $callbackUrl,
        ];
        if ($mobile !== '') {
            $payload['metadata'] = ['mobile' => $mobile];
        }

        $result = $this->postJson($this->requestUrl(), $payload);

        if ($result === null) {
            return ['success' => false, 'error' => 'خطا در ارتباط با درگاه پرداخت.'];
        }

        $data   = $result['data'] ?? null;
        $errors = $result['errors'] ?? null;

        if (!empty($errors)) {
            $msg = is_array($errors) ? ($errors['message'] ?? 'خطای نامشخص از درگاه') : (string)$errors;
            return ['success' => false, 'error' => $msg];
        }

        if (empty($data['code']) || (int)$data['code'] !== 100 || empty($data['authority'])) {
            return ['success' => false, 'error' => 'درگاه پرداخت تراکنش را تایید نکرد.'];
        }

        return [
            'success'   => true,
            'authority' => $data['authority'],
            'pay_url'   => $this->startPayUrl() . $data['authority'],
        ];
    }

    /**
     * تایید نهایی یک تراکنش پس از بازگشت کاربر از درگاه
     *
     * @return array{success:bool, ref_id?:string, error?:string, raw?:array}
     */
    public function verifyPayment(int $amountRial, string $authority): array
    {
        $payload = [
            'merchant_id' => $this->merchantId,
            'amount'      => $amountRial,
            'authority'   => $authority,
        ];

        $result = $this->postJson($this->verifyUrl(), $payload);

        if ($result === null) {
            return ['success' => false, 'error' => 'خطا در ارتباط با درگاه پرداخت.'];
        }

        $data   = $result['data'] ?? null;
        $errors = $result['errors'] ?? null;

        if (!empty($errors)) {
            $msg = is_array($errors) ? ($errors['message'] ?? 'خطای نامشخص از درگاه') : (string)$errors;
            return ['success' => false, 'error' => $msg, 'raw' => $result];
        }

        // کد ۱۰۰ یعنی تایید موفق، کد ۱۰۱ یعنی تراکنش قبلا تایید شده (نباید دوباره مبلغ را واریز تلقی کرد ولی خطا هم نیست)
        $code = (int)($data['code'] ?? 0);
        if (($code === 100 || $code === 101) && !empty($data['ref_id'])) {
            return ['success' => true, 'ref_id' => (string)$data['ref_id'], 'raw' => $result];
        }

        return ['success' => false, 'error' => 'پرداخت تایید نشد.', 'raw' => $result];
    }

    private function postJson(string $url, array $payload): ?array
    {
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL            => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_UNICODE),
            CURLOPT_HTTPHEADER     => [
                'Content-Type: application/json',
                'Accept: application/json',
            ],
            CURLOPT_TIMEOUT        => 20,
            CURLOPT_SSL_VERIFYPEER => true,
        ]);

        $response = curl_exec($ch);
        $error    = curl_error($ch);
        curl_close($ch);

        if ($error || $response === false) {
            return null;
        }

        $decoded = json_decode($response, true);
        return is_array($decoded) ? $decoded : null;
    }
}
