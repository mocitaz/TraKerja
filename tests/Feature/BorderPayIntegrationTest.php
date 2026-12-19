<?php

namespace Tests\Feature;

use App\Models\Payment;
use App\Models\PaymentGrant;
use App\Models\Setting;
use App\Models\User;
use App\Services\BorderPayService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class BorderPayIntegrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Mail::fake();
        Http::preventStrayRequests();

        config([
            'borderpay.base_url' => 'https://borderpay.id/api/v1',
            'borderpay.api_key' => 'bp_test_example_key_12345',
            'borderpay.webhook_token' => 'bpt_test_webhook_secret',
            'borderpay.slug' => 'trakerja-test',
            'borderpay.premium_price' => 9999,
            'borderpay.premium_duration_days' => 365,
        ]);

        Setting::set('premium_price', 9999);
    }

    public function test_checkout_creates_borderpay_qris_payment_and_redirects_to_pay_url(): void
    {
        $user = User::factory()->create(['email_verified_at' => now()]);

        Http::fake([
            'https://borderpay.id/api/v1/payments' => function ($request) {
                $this->assertSame('Bearer bp_test_example_key_12345', $request->header('Authorization')[0] ?? null);
                $this->assertSame(9999, $request['amount']);
                $this->assertSame('qris', $request['method']);
                $this->assertStringStartsWith('TRAKERJA-', $request['reference_id']);

                return Http::response([
                    'reference_id' => $request['reference_id'],
                    'status' => 'pending',
                    'amount' => 9999,
                    'customer_pays' => 9999,
                    'merchant_receives' => 9629,
                    'fee' => 370,
                    'fee_borne_by' => 'merchant',
                    'pay_url' => 'https://borderpay.id/pay/'.$request['reference_id'],
                    'expires_at' => now()->addHour()->toIso8601String(),
                ], 201);
            },
        ]);

        $response = $this->actingAs($user)->post(route('payment.checkout'), [
            'payment_channel_code' => 'qris',
            'package_type' => 'premium',
        ]);

        $payment = Payment::where('user_id', $user->id)->firstOrFail();
        $response->assertRedirect('https://borderpay.id/pay/'.$payment->order_id);
        $this->assertSame('WAITING', $payment->status);
        $this->assertSame('borderpay', $payment->metadata['provider']);
        $this->assertSame('test', $payment->metadata['borderpay_mode']);
        $this->assertTrue($payment->pakasir_is_sandbox);
    }

    public function test_checkout_rejects_non_qris_methods_and_renders_qris_only_page(): void
    {
        $user = User::factory()->create(['email_verified_at' => now()]);

        $this->actingAs($user)
            ->get(route('payment.premium'))
            ->assertOk()
            ->assertSee('Rp 9.999')
            ->assertSee('QRIS')
            ->assertSee('BorderPay')
            ->assertDontSee('Bank transfer');

        $this->actingAs($user)
            ->post(route('payment.checkout'), [
                'payment_channel_code' => 'bank_transfer',
                'package_type' => 'premium',
            ])
            ->assertSessionHasErrors('payment_channel_code');
    }

    public function test_service_rejects_untrusted_pay_url_and_blocks_live_simulation(): void
    {
        Http::fake([
            'https://borderpay.id/api/v1/payments' => Http::response([
                'reference_id' => 'ORD-BAD-URL',
                'status' => 'pending',
                'amount' => 15000,
                'pay_url' => 'https://evil.example/pay/ORD-BAD-URL',
            ], 201),
        ]);

        $service = app(BorderPayService::class);
        $result = $service->createPayment('ORD-BAD-URL', 15000, 'qris');
        $this->assertFalse($result['success']);

        config(['borderpay.api_key' => 'bp_live_example_key_12345']);
        $sim = $service->simulatePayment('ORD-BAD-URL');
        $this->assertFalse($sim['success']);
    }

    public function test_webhook_requires_configured_valid_token_and_matching_mode(): void
    {
        config(['borderpay.webhook_token' => '']);
        $this->postJson(route('payment.webhook'), [])->assertStatus(503);

        config(['borderpay.webhook_token' => 'bpt_test_webhook_secret']);
        $this->postJson(route('payment.webhook'), [], ['x-borderpay-token' => 'wrong'])->assertStatus(401);

        $payment = $this->makeBorderPayPayment();
        $this->postJson(route('payment.webhook'), [
            'event' => 'payment.paid',
            'mode' => 'live',
            'data' => [
                'slug' => 'trakerja-test',
                'reference_id' => $payment->order_id,
                'status' => 'paid',
                'amount' => 15000,
            ],
        ], ['x-borderpay-token' => 'bpt_test_webhook_secret'])->assertStatus(400);
    }

    public function test_webhook_settles_using_order_amount_even_when_customer_bears_fee_and_is_idempotent(): void
    {
        $user = User::factory()->create(['email_verified_at' => now(), 'is_premium' => false]);
        $payment = $this->makeBorderPayPayment($user, 15000);

        Http::fake([
            'https://borderpay.id/api/v1/payments/'.$payment->order_id => Http::response([
                'reference_id' => $payment->order_id,
                'amount' => 18500, // customer_pays includes VA fee
                'order_amount' => 15000,
                'customer_pays' => 18500,
                'merchant_receives' => 15000,
                'fee' => 3500,
                'fee_borne_by' => 'customer',
                'method' => 'va',
                'status' => 'paid',
                'paid_at' => now()->toIso8601String(),
            ], 200),
        ]);

        $payload = [
            'event' => 'payment.paid',
            'mode' => 'test',
            'data' => [
                'slug' => 'trakerja-test',
                'reference_id' => $payment->order_id,
                'order_id' => $payment->order_id,
                'status' => 'paid',
                'amount' => 18500,
                'fee' => 3500,
                'merchant_receives' => 15000,
                'method' => 'va',
            ],
        ];

        $this->postJson(route('payment.webhook'), $payload, [
            'x-borderpay-token' => 'bpt_test_webhook_secret',
            'x-borderpay-event' => 'payment.paid',
            'x-borderpay-mode' => 'test',
        ])->assertOk();

        $this->postJson(route('payment.webhook'), $payload, [
            'x-borderpay-token' => 'bpt_test_webhook_secret',
            'x-borderpay-event' => 'payment.paid',
            'x-borderpay-mode' => 'test',
        ])->assertOk();

        $payment->refresh();
        $user->refresh();

        $this->assertSame('SUCCESS', $payment->status);
        $this->assertTrue($user->is_premium);
        $this->assertSame(1, PaymentGrant::where('payment_id', $payment->id)->where('benefit', 'premium')->count());
        $this->assertDatabaseHas('webhook_logs', [
            'provider' => 'borderpay',
            'reference_id' => $payment->order_id,
            'status' => 'processed',
        ]);
    }

    public function test_webhook_returns_503_when_paid_webhook_sees_pending_from_provider(): void
    {
        $payment = $this->makeBorderPayPayment();

        Http::fake([
            'https://borderpay.id/api/v1/payments/'.$payment->order_id => Http::response([
                'reference_id' => $payment->order_id,
                'amount' => 15000,
                'order_amount' => 15000,
                'status' => 'pending',
            ], 200),
        ]);

        $this->postJson(route('payment.webhook'), [
            'event' => 'payment.paid',
            'mode' => 'test',
            'data' => [
                'slug' => 'trakerja-test',
                'reference_id' => $payment->order_id,
                'status' => 'paid',
                'amount' => 15000,
            ],
        ], ['x-borderpay-token' => 'bpt_test_webhook_secret'])->assertStatus(503);

        $this->assertSame('WAITING', $payment->fresh()->status);
    }

    public function test_admin_can_cancel_borderpay_payment_and_sync_command_updates_expired(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'email_verified_at' => now()]);
        $payment = $this->makeBorderPayPayment();
        $expiredPayment = $this->makeBorderPayPayment(null, 15000, 'TRAKERJA-EXPIRED-001');

        Http::fake([
            'https://borderpay.id/api/v1/payments/'.$payment->order_id.'/cancel' => Http::response([
                'reference_id' => $payment->order_id,
                'status' => 'expired',
            ], 200),
            'https://borderpay.id/api/v1/payments/'.$expiredPayment->order_id => Http::response([
                'reference_id' => $expiredPayment->order_id,
                'amount' => 15000,
                'order_amount' => 15000,
                'status' => 'expired',
            ], 200),
        ]);

        $this->actingAs($admin)
            ->postJson(route('admin.payments.cancel', $payment->id))
            ->assertOk()
            ->assertJson(['success' => true]);

        $this->assertSame('EXPIRED', $payment->fresh()->status);

        $this->artisan('payments:sync-pending')->assertExitCode(0);
        $this->assertSame('EXPIRED', $expiredPayment->fresh()->status);
    }

    public function test_waiting_page_renders_borderpay_resume_link_without_review_warning(): void
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $payment = $this->makeBorderPayPayment($user);

        $this->actingAs($user)
            ->get(route('payment.waiting', $payment->order_id))
            ->assertOk()
            ->assertSee('https://borderpay.id/pay/'.$payment->order_id)
            ->assertSee('BorderPay')
            ->assertDontSee('Payment needs review');
    }

    private function makeBorderPayPayment(?User $user = null, int $amount = 15000, ?string $orderId = null): Payment
    {
        $user ??= User::factory()->create(['email_verified_at' => now()]);
        $orderId ??= 'TRAKERJA-TEST-'.strtoupper(substr(uniqid(), -6));

        return Payment::create([
            'user_id' => $user->id,
            'order_id' => $orderId,
            'amount' => $amount,
            'payment_channel_code' => 'qris',
            'customer_name' => $user->name,
            'customer_email' => $user->email,
            'customer_phone' => '081234567890',
            'status' => 'WAITING',
            'request_at' => now(),
            'redirect_url' => 'https://borderpay.id/pay/'.$orderId,
            'callback_url' => route('payment.callback', ['order_id' => $orderId]),
            'notification_url' => route('payment.webhook'),
            'notes' => 'premium',
            'pakasir_is_sandbox' => true,
            'metadata' => [
                'package_type' => 'premium',
                'provider' => 'borderpay',
                'borderpay_mode' => 'test',
            ],
        ]);
    }
}
