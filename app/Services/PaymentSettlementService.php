<?php

namespace App\Services;

use App\Mail\PaymentSuccessMail;
use App\Models\Payment;
use App\Models\PaymentGrant;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;

class PaymentSettlementService
{
    public function settle(Payment $payment, array $verifiedTransaction): bool
    {
        return DB::transaction(function () use ($payment, $verifiedTransaction) {
            $locked = Payment::whereKey($payment->id)->lockForUpdate()->firstOrFail();
            if (Validator::make($verifiedTransaction, [
                'project' => 'required|string', 'order_id' => 'required|string',
                'amount' => 'required|integer|min:1', 'status' => 'required|in:completed',
                'txn_id' => 'required|string', 'is_sandbox' => 'required|boolean',
            ])->fails()
                || $verifiedTransaction['project'] !== config('pakasir.slug')
                || $verifiedTransaction['order_id'] !== $locked->order_id
                || (int) $verifiedTransaction['amount'] !== $locked->amount
                || $verifiedTransaction['txn_id'] !== $locked->pakasir_txn_id
                || ! is_bool($verifiedTransaction['is_sandbox'])
                || $verifiedTransaction['is_sandbox'] !== $locked->pakasir_is_sandbox
                || $verifiedTransaction['is_sandbox'] !== (bool) config('pakasir.sandbox')) {
                throw new InvalidArgumentException('Verified transaction does not match payment');
            }

            return $this->finalizeLockedPayment($locked, $verifiedTransaction, 'Pakasir');
        });
    }

    public function settleBorderPay(Payment $payment, array $verifiedTransaction): bool
    {
        return DB::transaction(function () use ($payment, $verifiedTransaction) {
            $locked = Payment::whereKey($payment->id)->lockForUpdate()->firstOrFail();
            $expectedMode = app(BorderPayService::class)->mode();
            $storedMode = $locked->metadata['borderpay_mode'] ?? ($locked->pakasir_is_sandbox === null ? null : ($locked->pakasir_is_sandbox ? 'test' : 'live'));
            $orderAmount = isset($verifiedTransaction['order_amount'])
                ? (int) $verifiedTransaction['order_amount']
                : (int) ($verifiedTransaction['amount'] ?? -1);

            if (Validator::make($verifiedTransaction, [
                'reference_id' => 'required|string',
                'status' => 'required|in:paid',
                'amount' => 'required|integer|min:1',
                'order_amount' => 'sometimes|required|integer|min:1',
                'mode' => 'required|in:live,test',
            ])->fails()
                || $expectedMode === null
                || $verifiedTransaction['reference_id'] !== $locked->order_id
                || $orderAmount !== $locked->amount
                || $verifiedTransaction['mode'] !== $expectedMode
                || ($storedMode !== null && $storedMode !== $verifiedTransaction['mode'])) {
                throw new InvalidArgumentException('Verified BorderPay transaction does not match payment');
            }

            return $this->finalizeLockedPayment($locked, $verifiedTransaction, 'BorderPay');
        });
    }

    private function finalizeLockedPayment(Payment $locked, array $verifiedTransaction, string $providerLabel): bool
    {
        $hasGrant = PaymentGrant::where('payment_id', $locked->id)->exists();
        if ($locked->isSuccess() || $hasGrant || $locked->paid_at !== null) {
            if (! $hasGrant) {
                PaymentGrant::create(['payment_id' => $locked->id, 'benefit' => 'legacy_settlement',
                    'quantity' => 0, 'granted_at' => $locked->paid_at ?? now()]);
            }
            if (! $locked->isSuccess()) {
                $locked->markAsSuccess();
            }

            return false;
        }

        $user = User::whereKey($locked->user_id)->lockForUpdate()->firstOrFail();
        $package = $locked->notes ?? ($locked->metadata['package_type'] ?? 'premium');
        $isAddon = in_array($package, ['addon_10', 'cl_addon_15'], true);
        if ($isAddon) {
            $benefits = \App\Support\PaymentPackages::ADDON_BENEFITS;
            foreach ($benefits as $field => $quantity) {
                $user->increment($field, $quantity);
            }
        } else {
            $startsAt = $user->isPremium() && $user->premium_until !== null
                ? $user->premium_until->copy()
                : now();
            $durationDays = (int) config('borderpay.premium_duration_days', config('pakasir.premium_duration_days', 365));
            $user->forceFill([
                'is_premium' => true, 'payment_status' => 'paid',
                'premium_until' => $startsAt->addDays($durationDays),
                'premium_purchased_at' => now(),
            ])->save();
            $benefits = ['premium' => 1];
            foreach (['ai_credits' => 'ai_analyzer', 'cl_credits' => 'cover_letters', 'photo_credits' => 'ai_photo'] as $field => $feature) {
                $limit = Setting::getLimit($feature, $user);
                $benefits[$field] = $limit === 'unlimited' ? 9999 : (int) $limit;
                $user->setAttribute($field, $benefits[$field]);
            }
            $user->save();
        }

        foreach ($benefits as $benefit => $quantity) {
            PaymentGrant::create(['payment_id' => $locked->id, 'benefit' => $benefit,
                'quantity' => $quantity, 'granted_at' => now()]);
        }
        $locked->update(['webhook_data' => $verifiedTransaction, 'status' => 'SUCCESS', 'paid_at' => now()]);

        DB::afterCommit(function () use ($locked, $user, $isAddon, $providerLabel) {
            ActivityLogger::log($isAddon ? 'top_up' : 'premium_upgrade',
                $isAddon ? 'User melakukan Top Up Add-On' : 'User upgrade ke akun Premium',
                'success', ['order_id' => $locked->order_id, 'amount' => $locked->amount], $user->id);
            rescue(fn () => $user->notify(new \App\Notifications\ActivityNotice($isAddon ? 'payment_topup' : 'payment_premium', 'ph-seal-check', 'green',
                $isAddon ? 'Top-up successful' : 'Premium is active', [], 'Payment :order received.', ['order' => $locked->order_id], route('profile.edit'))), null, false);
            try {
                Mail::to($user)->send(new PaymentSuccessMail($locked));
            } catch (\Exception $e) {
                Log::error($providerLabel.': Failed to send success email', ['error' => $e->getMessage()]);
            }

            try {
                app(\App\Services\TelegramService::class)->sendPaymentSuccess($locked, $user, $isAddon);
            } catch (\Throwable $e) {
                Log::error($providerLabel.': Failed to send Telegram alert', ['error' => $e->getMessage()]);
            }
        });

        return true;
    }
}
