<?php

namespace App\Console\Commands;

use App\Models\Payment;
use App\Services\BorderPayService;
use App\Services\PakasirService;
use App\Services\PaymentSettlementService;
use Illuminate\Console\Command;

class SyncPendingPayments extends Command
{
    protected $signature = 'payments:sync-pending';
    protected $description = 'Sync all pending or waiting BorderPay (and legacy Pakasir) payments with the provider API status';

    public function handle(): int
    {
        $this->info('Starting sync for pending/waiting payments...');

        $payments = Payment::whereIn('status', ['PENDING', 'WAITING'])->get();

        if ($payments->isEmpty()) {
            $this->info('No pending or waiting payments found.');

            return 0;
        }

        $this->info("Found {$payments->count()} payments to check.");
        $borderPay = app(BorderPayService::class);
        $pakasir = app(PakasirService::class);
        $settlement = app(PaymentSettlementService::class);

        foreach ($payments as $payment) {
            $this->info("Checking Order ID: {$payment->order_id} (Amount: Rp ".number_format($payment->amount).')...');

            try {
                if (($payment->metadata['provider'] ?? null) === 'borderpay') {
                    $statusCheck = $borderPay->checkPaymentStatus($payment->order_id);

                    if ($statusCheck['success']) {
                        $apiStatus = $statusCheck['data']['status'] ?? null;
                        $this->line("-> BorderPay API Status: {$apiStatus}");

                        if ($apiStatus === 'paid') {
                            $granted = $settlement->settleBorderPay($payment, $statusCheck['data']);
                            $this->info($granted
                                ? '-> SUCCESS: Payment synchronized and benefits granted.'
                                : '-> SUCCESS: Payment already settled; no duplicate benefits.');
                        } elseif ($apiStatus === 'expired') {
                            $payment->markAsExpired();
                            $this->warn('-> EXPIRED: Provider expired this payment.');
                        } elseif ($apiStatus === 'failed') {
                            $payment->markAsFailed();
                            $this->warn('-> FAILED: Provider marked this payment as failed.');
                        } else {
                            $this->line('-> No change: Payment remains in pending/waiting status.');
                        }
                    } else {
                        $this->error('-> Failed to check status from BorderPay API: '.($statusCheck['error'] ?? 'Unknown Error'));
                    }
                } else {
                    $statusCheck = $pakasir->checkTransactionStatus(
                        $payment->order_id, $payment->amount, $payment->pakasir_txn_id, $payment->pakasir_is_sandbox
                    );

                    if ($statusCheck['success']) {
                        $apiStatus = $statusCheck['data']['status'] ?? null;
                        $this->line("-> Pakasir API Status: {$apiStatus}");

                        if ($apiStatus === 'completed') {
                            $granted = $settlement->settle($payment, $statusCheck['data']);
                            $this->info($granted
                                ? '-> SUCCESS: Payment synchronized and benefits granted.'
                                : '-> SUCCESS: Payment already settled; no duplicate benefits.');
                        } elseif ($apiStatus === 'canceled') {
                            $payment->markAsCanceled();
                            $this->warn('-> CANCELED: Provider canceled or expired this payment.');
                        } else {
                            $this->line('-> No change: Payment remains in pending/waiting status.');
                        }
                    } else {
                        $this->error('-> Failed to check status from Pakasir API: '.($statusCheck['error'] ?? 'Unknown Error'));
                    }
                }
            } catch (\Throwable $e) {
                $this->error("-> Error processing Order ID {$payment->order_id}: ".$e->getMessage());
            }

            usleep(200000);
        }

        $this->info('Payment sync complete.');

        return 0;
    }
}
