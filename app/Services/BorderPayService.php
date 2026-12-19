<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;

class BorderPayService
{
    private const TRUSTED_HOST = 'borderpay.id';
    private const METHODS = ['qris', 'va', 'ewallet'];
    private const STATUSES = ['pending', 'paid', 'expired', 'failed'];

    public function mode(): ?string
    {
        $apiKey = (string) config('borderpay.api_key');

        if (str_starts_with($apiKey, 'bp_test_')) {
            return 'test';
        }

        if (str_starts_with($apiKey, 'bp_live_')) {
            return 'live';
        }

        return null;
    }

    public function isSandbox(): ?bool
    {
        return match ($this->mode()) {
            'test' => true,
            'live' => false,
            default => null,
        };
    }

    public function isValidReferenceId(mixed $referenceId): bool
    {
        return is_string($referenceId) && preg_match('/\A[A-Za-z0-9._-]{1,64}\z/', $referenceId) === 1;
    }

    public function isValidPayUrl(mixed $url): bool
    {
        if (! is_string($url) || ! filter_var($url, FILTER_VALIDATE_URL)) {
            return false;
        }

        $parts = parse_url($url);

        return ($parts['scheme'] ?? null) === 'https'
            && ($parts['host'] ?? null) === self::TRUSTED_HOST
            && ! isset($parts['user'])
            && ! isset($parts['pass'])
            && ! isset($parts['port']);
    }

    public function getPaymentMethods(): array
    {
        $key = 'borderpay:v1:methods:'.hash('sha256', (string) config('borderpay.api_key'));

        return Cache::remember($key, now()->addMinutes(5), function () {
            $result = $this->request('GET', 'payment-methods');

            return $result['success'] ? $result['data'] : [];
        });
    }

    public function createPayment(
        string $referenceId,
        int $amount,
        ?string $method = null,
        ?string $bankCode = null,
        ?string $returnUrl = null,
        ?string $customerPhone = null
    ): array {
        if (! $this->isValidReferenceId($referenceId)) {
            return $this->failure('Invalid reference identifier');
        }

        if ($amount < 1000) {
            return $this->failure('Amount is below the minimum supported value');
        }

        if ($method !== null && ! in_array($method, self::METHODS, true)) {
            return $this->failure('Unsupported payment method');
        }

        if ($method === 'va' && $amount < 10000) {
            return $this->failure('Virtual account minimum amount is Rp 10.000');
        }

        $payload = [
            'amount' => $amount,
            'reference_id' => $referenceId,
        ];

        if ($method !== null) {
            $payload['method'] = $method;
        }

        if ($bankCode !== null && $bankCode !== '') {
            $payload['bank_code'] = strtoupper($bankCode);
        }

        if ($returnUrl !== null && $returnUrl !== '') {
            $payload['return_url'] = $returnUrl;
        }

        if ($customerPhone !== null && $customerPhone !== '') {
            $payload['customer_phone'] = $customerPhone;
        }

        $result = $this->request('POST', 'payments', $payload);
        if (! $result['success']) {
            return $result;
        }

        $data = $result['data'];
        if (($data['reference_id'] ?? null) !== $referenceId) {
            return $this->failure('Payment reference does not match order');
        }

        $payUrl = $data['pay_url'] ?? ('https://'.self::TRUSTED_HOST.'/pay/'.$referenceId);
        if (! $this->isValidPayUrl($payUrl)) {
            return $this->failure('Invalid payment link returned by provider');
        }

        $data['pay_url'] = $payUrl;
        $data['mode'] = $this->mode();

        return ['success' => true, 'data' => $data];
    }

    public function checkPaymentStatus(string $referenceId): array
    {
        if (! $this->isValidReferenceId($referenceId)) {
            return $this->failure('Invalid reference identifier');
        }

        $expectedMode = $this->mode();
        if ($expectedMode === null) {
            return $this->failure('BorderPay configuration is incomplete');
        }

        $cacheKey = 'borderpay:v1:status:'.hash('sha256', $expectedMode.'|'.$referenceId);

        try {
            $result = Cache::lock($cacheKey.':lock', 40)->block(3, function () use ($cacheKey, $referenceId) {
                if (($cached = Cache::get($cacheKey)) !== null) {
                    return $cached;
                }

                $response = $this->request('GET', 'payments/'.rawurlencode($referenceId));
                Cache::put($cacheKey, $response, now()->addSeconds(4));

                return $response;
            });
        } catch (\Throwable $e) {
            Log::warning('BorderPay: Status lookup unavailable', ['reference_id' => $referenceId]);

            return $this->failure('Payment status temporarily unavailable');
        }

        if (! $result['success']) {
            return $result;
        }

        $data = $result['data'];
        if (! $this->matchesStatus($data, $referenceId)) {
            return $this->failure('Transaction does not match order');
        }

        $data['mode'] = $expectedMode;

        return ['success' => true, 'data' => $data];
    }

    public function cancelPayment(string $referenceId): array
    {
        if (! $this->isValidReferenceId($referenceId)) {
            return $this->failure('Invalid reference identifier');
        }

        return $this->request('POST', 'payments/'.rawurlencode($referenceId).'/cancel');
    }

    public function simulatePayment(string $referenceId): array
    {
        if ($this->mode() !== 'test' || ! $this->isValidReferenceId($referenceId)) {
            return $this->failure('Payment simulation is only available in test mode');
        }

        return $this->request('POST', 'payments/'.rawurlencode($referenceId).'/simulate');
    }

    private function matchesStatus(array $data, string $referenceId): bool
    {
        $validator = Validator::make($data, [
            'reference_id' => 'required|string',
            'status' => 'required|in:'.implode(',', self::STATUSES),
            'order_amount' => 'sometimes|required|integer|min:1',
            'amount' => 'required|integer|min:1',
        ]);

        return ! $validator->fails() && $data['reference_id'] === $referenceId;
    }

    private function request(string $method, string $path, array $body = []): array
    {
        $apiKey = (string) config('borderpay.api_key');
        $baseUrl = rtrim((string) config('borderpay.base_url', 'https://borderpay.id/api/v1'), '/');

        if ($apiKey === '' || $this->mode() === null) {
            return $this->failure('BorderPay configuration is incomplete');
        }

        if ($method === 'POST') {
            $limitKey = 'borderpay:v1:write:'.hash('sha256', $this->mode().'|'.$path);
            if (RateLimiter::tooManyAttempts($limitKey, 5)) {
                return $this->failure('Payment provider rate limit reached; retry shortly');
            }
            RateLimiter::hit($limitKey, 1);
        }

        try {
            $response = Http::acceptJson()
                ->asJson()
                ->withToken($apiKey)
                ->timeout(30)
                ->withOptions(['allow_redirects' => false])
                ->send($method, $baseUrl.'/'.ltrim($path, '/'), $method === 'POST' ? ['json' => $body] : []);

            $data = $response->json();
            if (! $response->successful() || ! is_array($data) || $data === []) {
                Log::warning('BorderPay: Request failed', [
                    'path' => $path,
                    'http_status' => $response->status(),
                    'error' => is_array($data) ? ($data['error'] ?? $data['message'] ?? null) : null,
                ]);

                return $this->failure(is_array($data) ? ($data['message'] ?? $data['error'] ?? 'Payment provider request failed') : 'Payment provider request failed');
            }

            return ['success' => true, 'data' => $data];
        } catch (\Throwable $e) {
            Log::warning('BorderPay: Connection failed', ['path' => $path]);

            return $this->failure('Payment provider temporarily unavailable');
        }
    }

    private function failure(string $message): array
    {
        return ['success' => false, 'error' => $message];
    }
}
