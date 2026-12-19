<?php

namespace App\Http\Controllers;

use App\Models\Payment;
use App\Models\User;
use App\Services\BorderPayService;
use App\Services\PakasirService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class PaymentController extends Controller
{
    private ?BorderPayService $borderPayService = null;
    private ?PakasirService $pakasirService = null;

    public function __construct()
    {
        // Controller initialization
    }

    /**
     * Get BorderPayService instance (lazy loaded)
     */
    private function getBorderPayService(): BorderPayService
    {
        if ($this->borderPayService === null) {
            $this->borderPayService = app(BorderPayService::class);
        }

        return $this->borderPayService;
    }

    /**
     * Get PakasirService instance (lazy loaded for legacy v2 orders)
     */
    private function getPakasirService(): PakasirService
    {
        if ($this->pakasirService === null) {
            $this->pakasirService = app(PakasirService::class);
        }

        return $this->pakasirService;
    }

    private function isBorderPayPayment(Payment $payment): bool
    {
        return ($payment->metadata['provider'] ?? null) === 'borderpay';
    }

    /**
     * Show premium landing page
     */
    public function premium()
    {
        return $this->index();
    }

    /**
     * Show top up add-on page (for premium users)
     */
    public function topup()
    {
        $user = Auth::user();

        // ONLY allow premium users to top-up!
        if (!$user->isPremium()) {
            return redirect()->route('payment.premium')
                ->with('error', __('Silakan upgrade ke Premium terlebih dahulu untuk membeli Add-On!'));
        }

        $package = request()->query('package', 'analyzer');

        if ($package === 'cover_letter') {
            $packageType = 'cl_addon_15';
            $packageName = 'TraKerja Add-On Pack';
            $packageSubtitle = '15 Kredit Cover Letter + 10 Kredit AI Analyzer + 5 Kredit AI Photo';
            $addonPrice = \App\Support\PaymentPackages::ADDON_PRICE;
        } else {
            $packageType = 'addon_10';
            $packageName = 'TraKerja Add-On Pack';
            $packageSubtitle = '10 Kredit AI Analyzer + 15 Kredit Cover Letter + 5 Kredit AI Photo';
            $addonPrice = \App\Support\PaymentPackages::ADDON_PRICE;
        }

        // QRIS-only payment channel
        $groupedChannels = collect([
            'E_WALLET' => [
                [
                    'code' => 'qris',
                    'name' => 'QRIS (BCA, OVO, Dana, dll)',
                    'image_url' => asset('images/qris.png'),
                    'category' => ['code' => 'E_WALLET', 'name' => 'Digital Wallet']
                ]
            ],
        ])->map(function ($items) {
            return collect($items);
        });

        return view('payment.topup', compact('groupedChannels', 'addonPrice', 'user', 'packageType', 'packageName', 'packageSubtitle'));
    }

    /**
     * Show payment index page
     */
    public function index()
    {
        $user = Auth::user();

        // Check if user is already premium
        if ($user->isPremium()) {
            return redirect()->route('profile.edit', ['tab' => 'membership']);
        }

        $premiumPrice = (int) \App\Models\Setting::get('premium_price', config('borderpay.premium_price', 9999));
        $premiumDuration = (int) config('borderpay.premium_duration_days', config('pakasir.premium_duration_days', 365));

        // QRIS-only payment channel
        $groupedChannels = collect([
            'E_WALLET' => [
                [
                    'code' => 'qris',
                    'name' => 'QRIS (BCA, OVO, Dana, dll)',
                    'image_url' => asset('images/qris.png'),
                    'category' => ['code' => 'E_WALLET', 'name' => 'Digital Wallet']
                ]
            ],
        ])->map(function ($items) {
            return collect($items);
        });

        return view('payment.index', compact('groupedChannels', 'premiumPrice', 'premiumDuration'));
    }

    /**
     * Create payment and redirect to BorderPay hosted checkout page
     */
    public function checkout(Request $request)
    {
        $request->validate([
            'payment_channel_code' => 'required|string|in:qris',
            'package_type' => 'nullable|string|in:premium,addon_10,cl_addon_15',
        ]);

        $user = Auth::user();
        $packageType = $request->input('package_type', 'premium');

        // Check if package is premium and user is already premium
        if ($packageType === 'premium' && $user->isPremium()) {
            return redirect()->route('profile.edit', ['tab' => 'membership']);
        }

        // Check if package is an add-on and user is NOT premium
        if (in_array($packageType, ['addon_10', 'cl_addon_15']) && !$user->isPremium()) {
            return redirect()->route('payment.premium')
                ->with('error', __('Silakan upgrade ke Premium terlebih dahulu untuk membeli Add-On!'));
        }

        try {
            DB::beginTransaction();

            // Generate unique order ID (max 64 chars, matches BorderPay [A-Za-z0-9._-])
            $orderId = 'TRAKERJA-' . strtoupper(Str::random(10)) . '-' . time();

            // Determine amount based on package type
            if ($packageType === 'addon_10' || $packageType === 'cl_addon_15') {
                $amount = \App\Support\PaymentPackages::ADDON_PRICE;
            } else {
                $amount = (int) \App\Models\Setting::get('premium_price', config('borderpay.premium_price', 9999));
            }

            $borderPay = $this->getBorderPayService();
            $mode = $borderPay->mode();
            if ($mode === null) {
                throw new \RuntimeException('BorderPay configuration is incomplete');
            }

            $returnUrl = route('payment.callback', ['order_id' => $orderId]);
            $selectedChannel = $request->payment_channel_code;

            // Create payment record
            $payment = Payment::create([
                'user_id' => $user->id,
                'order_id' => $orderId,
                'amount' => $amount,
                'payment_channel_code' => $selectedChannel,
                'customer_name' => $user->name,
                'customer_email' => $user->email,
                'customer_phone' => $user->phone ?? '0000000000',
                'status' => 'PENDING',
                'request_at' => now(),
                'callback_url' => $returnUrl,
                'notification_url' => route('payment.webhook'),
                'notes' => $packageType,
                'pakasir_is_sandbox' => ($mode === 'test'),
                'metadata' => [
                    'package_type' => $packageType,
                    'provider' => 'borderpay',
                    'borderpay_mode' => $mode,
                ],
            ]);

            // QRIS-only checkout via BorderPay
            $created = $borderPay->createPayment(
                referenceId: $orderId,
                amount: $amount,
                method: 'qris',
                returnUrl: $returnUrl,
            );
            if (! $created['success']) {
                throw new \RuntimeException($created['error']);
            }

            $paymentUrl = $created['data']['pay_url'];
            $expiresAt = ! empty($created['data']['expires_at'])
                ? \Illuminate\Support\Carbon::parse($created['data']['expires_at'])
                : null;

            $payment->update([
                'redirect_url' => $paymentUrl,
                'expired_at' => $expiresAt,
                'status' => 'WAITING',
                'metadata' => array_merge($payment->metadata ?? [], array_filter([
                    'fee' => $created['data']['fee'] ?? null,
                    'fee_borne_by' => $created['data']['fee_borne_by'] ?? null,
                    'customer_pays' => $created['data']['customer_pays'] ?? null,
                    'merchant_receives' => $created['data']['merchant_receives'] ?? null,
                ], fn ($value) => $value !== null)),
            ]);

            DB::commit();

            Log::info('BorderPay: Payment created successfully', [
                'order_id' => $orderId,
                'user_id' => $user->id,
                'package_type' => $packageType,
                'mode' => $mode,
            ]);

            return redirect($paymentUrl);

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('BorderPay: Payment checkout failed', [
                'error' => $e->getMessage(),
                'user_id' => $user->id,
            ]);

            return back()->withErrors([
                'payment_error' => __('Terjadi kesalahan saat memproses pembayaran. Silakan coba lagi.')
            ]);
        }
    }

    /**
     * Handle browser return callback from payment page
     */
    public function callback(Request $request)
    {
        Log::info('Payment callback received (Redirect)', [
            'params' => $request->all(),
        ]);

        $orderId = $request->input('order_id') ?? $request->input('order');

        if (! $orderId) {
            return redirect()->route('tracker')
                ->with('error', __('Data pembayaran tidak valid.'));
        }

        $payment = Payment::where('order_id', $orderId)->first();

        if (! $payment) {
            return redirect()->route('tracker')
                ->with('error', __('Pembayaran tidak ditemukan.'));
        }

        if ($this->isBorderPayPayment($payment)) {
            $statusCheck = $this->getBorderPayService()->checkPaymentStatus($orderId);

            if ($statusCheck['success']) {
                $status = $statusCheck['data']['status'] ?? 'pending';

                if ($status === 'paid') {
                    $this->handleSuccessfulBorderPayPayment($payment, $statusCheck['data']);
                    return redirect()->route('payment.success', ['orderId' => $orderId]);
                }
                if ($status === 'expired') {
                    $payment->markAsExpired();
                    return redirect()->route('payment.failed', ['orderId' => $orderId]);
                }
                if ($status === 'failed') {
                    $payment->markAsFailed();
                    return redirect()->route('payment.failed', ['orderId' => $orderId]);
                }
            }

            return redirect()->route('payment.waiting', ['orderId' => $orderId]);
        }

        // Legacy Pakasir v2 fallback for existing in-flight orders
        $statusCheck = $this->getPakasirService()->checkTransactionStatus(
            $orderId, $payment->amount, $payment->pakasir_txn_id, $payment->pakasir_is_sandbox
        );

        if ($statusCheck['success']) {
            $status = $statusCheck['data']['status'] ?? 'pending';

            if ($status === 'completed') {
                $this->handleSuccessfulPayment($payment, $statusCheck['data']);
                return redirect()->route('payment.success', ['orderId' => $orderId]);
            }
            if ($status === 'canceled') {
                $payment->markAsCanceled();
                return redirect()->route('payment.failed', ['orderId' => $orderId]);
            }
        }

        return redirect()->route('payment.waiting', ['orderId' => $orderId]);
    }

    /**
     * Handle webhook notification from BorderPay
     */
    public function webhook(Request $request)
    {
        $token = (string) config('borderpay.webhook_token');
        if ($token === '') {
            return response()->json(['message' => 'Webhook configuration unavailable'], 503);
        }

        $headerToken = (string) $request->header('x-borderpay-token', '');
        if (! hash_equals($token, $headerToken)) {
            return response()->json(['message' => 'Invalid webhook token'], 401);
        }

        if (! $request->isJson() && is_array($json = json_decode($request->getContent(), true))) {
            $request->merge($json);
        }

        $validated = $request->validate([
            'event' => 'sometimes|required|string|max:100',
            'mode' => 'sometimes|required|in:live,test',
            'data' => 'required|array',
            'data.reference_id' => 'required|string|max:64|regex:/\A[A-Za-z0-9._-]+\z/',
            'data.order_id' => 'sometimes|nullable|string|max:64',
            'data.slug' => 'sometimes|nullable|string|max:255',
            'data.status' => 'required|in:pending,paid,expired,failed',
            'data.amount' => 'sometimes|required|integer|min:1',
            'data.mode' => 'sometimes|nullable|in:live,test',
        ]);

        $data = $validated['data'];
        $referenceId = $data['reference_id'];
        $expectedMode = $this->getBorderPayService()->mode();
        $payloadMode = $validated['mode'] ?? $data['mode'] ?? $request->header('x-borderpay-mode');

        if ($expectedMode === null) {
            return response()->json(['message' => 'Payment configuration unavailable'], 503);
        }

        if ($payloadMode !== null && $payloadMode !== $expectedMode) {
            return response()->json(['message' => 'Environment mismatch'], 400);
        }

        $configuredSlug = (string) config('borderpay.slug');
        if ($configuredSlug !== '' && ! empty($data['slug']) && $data['slug'] !== $configuredSlug) {
            return response()->json(['message' => 'Project mismatch'], 400);
        }

        $payment = Payment::where('order_id', $referenceId)->first();
        if (! $payment) {
            return response()->json(['message' => __('Payment not found')], 404);
        }

        $payload = $request->all();
        $event = $validated['event'] ?? (string) $request->header('x-borderpay-event', 'payment.update');
        $transactionId = hash('sha256', json_encode($payload));

        $webhookLog = \App\Models\WebhookLog::create([
            'provider' => 'borderpay',
            'transaction_id' => $transactionId,
            'reference_id' => $referenceId,
            'event_type' => $event,
            'payload' => $payload,
            'status' => 'received',
        ]);

        try {
            $verification = $this->getBorderPayService()->checkPaymentStatus($referenceId);
            if (! $verification['success']) {
                $webhookLog->update(['status' => 'failed', 'notes' => 'Provider verification failed']);

                return response()->json(['message' => __('Unable to verify payment')], 503);
            }

            $transaction = $verification['data'];
            $verifiedStatus = $transaction['status'];

            if ($data['status'] === 'paid' && $verifiedStatus === 'pending') {
                $webhookLog->update(['status' => 'failed', 'notes' => 'Provider paid status not yet visible']);

                return response()->json(['message' => 'Payment confirmation pending; retry shortly'], 503);
            }

            if ($verifiedStatus === 'paid') {
                $this->handleSuccessfulBorderPayPayment($payment, $transaction);
            } elseif ($verifiedStatus === 'expired') {
                $payment->markAsExpired();
            } elseif ($verifiedStatus === 'failed') {
                $payment->markAsFailed();
            }

            $webhookLog->update(['status' => 'processed']);

            return response()->json(['message' => __('Webhook processed successfully')], 200);
        } catch (\Throwable $e) {
            Log::error('BorderPay: Webhook processing failed', [
                'error' => $e->getMessage(),
                'order_id' => $referenceId,
            ]);
            $webhookLog->update(['status' => 'failed', 'notes' => $e->getMessage()]);

            return response()->json(['message' => __('Processing failed')], 500);
        }
    }

    /**
     * Common logic for successful legacy Pakasir payment
     */
    private function handleSuccessfulPayment(Payment $payment, array $data): void
    {
        app(\App\Services\PaymentSettlementService::class)->settle($payment, $data);
    }

    /**
     * Common logic for successful BorderPay payment
     */
    private function handleSuccessfulBorderPayPayment(Payment $payment, array $data): void
    {
        app(\App\Services\PaymentSettlementService::class)->settleBorderPay($payment, $data);
    }

    /**
     * Show payment success page
     */
    public function success(string $orderId)
    {
        // SECURITY: Scope to authenticated user to prevent IDOR
        $payment = Payment::where('order_id', $orderId)
            ->where('user_id', Auth::id())
            ->first();

        if (!$payment) {
            return redirect()->route('tracker')
                ->with('error', __('Pembayaran tidak ditemukan.'));
        }

        return view('payment.success', compact('payment'));
    }

    /**
     * Show payment failed page
     */
    public function failed(string $orderId)
    {
        // SECURITY: Scope to authenticated user to prevent IDOR
        $payment = Payment::where('order_id', $orderId)
            ->where('user_id', Auth::id())
            ->first();

        if (!$payment) {
            return redirect()->route('tracker')
                ->with('error', __('Pembayaran tidak ditemukan.'));
        }

        return view('payment.failed', compact('payment'));
    }

    /**
     * Show payment waiting page
     */
    public function waiting(string $orderId)
    {
        // SECURITY: Scope to authenticated user to prevent IDOR
        $payment = Payment::where('order_id', $orderId)
            ->where('user_id', Auth::id())
            ->first();

        if (!$payment) {
            return redirect()->route('tracker')
                ->with('error', __('Pembayaran tidak ditemukan.'));
        }

        return view('payment.waiting', compact('payment'));
    }

    /**
     * Show payment history page
     */
    public function history()
    {
        $user = Auth::user();

        $payments = Payment::where('user_id', $user->id)
            ->orderBy('created_at', 'desc')
            ->paginate(10);

        $orders = Payment::where('user_id', $user->id);
        $now = now();
        $pending = (clone $orders)->whereIn('status', ['PENDING', 'WAITING'])
            ->where(function ($query) use ($now) {
                $query->where('expired_at', '>', $now)
                    ->orWhere(function ($query) use ($now) {
                        $query->whereNull('expired_at')->where(function ($query) use ($now) {
                            $query->whereNull('va_expired_at')->orWhere('va_expired_at', '>', $now);
                        });
                    });
            })->count();
        $expired = (clone $orders)->whereIn('status', ['PENDING', 'WAITING'])
            ->where(function ($query) use ($now) {
                $query->where('expired_at', '<=', $now)
                    ->orWhere(function ($query) use ($now) {
                        $query->whereNull('expired_at')->where('va_expired_at', '<=', $now);
                    });
            })->count();
        $stats = [
            'total' => (clone $orders)->count(),
            'success' => (clone $orders)->where('status', 'SUCCESS')->count(),
            'pending' => $pending,
            'failed' => (clone $orders)->whereIn('status', ['FAILED', 'CANCELED', 'EXPIRED'])->count() + $expired,
        ];

        return view('payment.history', compact('payments', 'stats'));
    }

    /**
     * Check payment status (AJAX)
     */
    public function checkStatus(string $orderId)
    {
        // SECURITY: Scope to authenticated user to prevent IDOR
        $payment = Payment::where('order_id', $orderId)
            ->where('user_id', Auth::id())
            ->first();

        if (!$payment) {
            return response()->json(['success' => false, 'message' => __('Payment not found')], 404);
        }

        if ($this->isBorderPayPayment($payment)) {
            $statusCheck = $this->getBorderPayService()->checkPaymentStatus($orderId);

            if (! ($statusCheck['success'] ?? false)) {
                return response()->json([
                    'success' => false,
                    'message' => __('Status pembayaran belum dapat diverifikasi. Silakan coba lagi.'),
                ], 503);
            }

            $status = $statusCheck['data']['status'] ?? null;
            if ($status === 'paid' && $payment->status !== 'SUCCESS') {
                $this->handleSuccessfulBorderPayPayment($payment, $statusCheck['data']);
                $payment->refresh();
            } elseif ($status === 'expired') {
                $payment->markAsExpired();
            } elseif ($status === 'failed') {
                $payment->markAsFailed();
            }
        } else {
            $statusCheck = $this->getPakasirService()->checkTransactionStatus(
                $orderId, $payment->amount, $payment->pakasir_txn_id, $payment->pakasir_is_sandbox
            );

            if (! ($statusCheck['success'] ?? false)) {
                return response()->json([
                    'success' => false,
                    'message' => __('Status pembayaran belum dapat diverifikasi. Silakan coba lagi.'),
                ], 503);
            }

            $status = $statusCheck['data']['status'] ?? null;
            if ($status === 'completed' && $payment->status !== 'SUCCESS') {
                $this->handleSuccessfulPayment($payment, $statusCheck['data']);
                $payment->refresh();
            }
            if ($status === 'canceled') {
                $payment->markAsCanceled();
            }
        }

        return response()->json([
            'success' => true,
            'status' => $payment->status,
            'payment' => [
                'order_id' => $payment->order_id,
                'amount' => $payment->formatted_amount,
                'status' => $payment->status,
            ],
        ]);
    }
}
