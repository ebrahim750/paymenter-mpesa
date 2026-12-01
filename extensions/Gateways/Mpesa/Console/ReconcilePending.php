<?php

namespace Paymenter\Extensions\Gateways\Mpesa\Console;

use App\Helpers\ExtensionHelper;
use App\Models\Gateway;
use Illuminate\Console\Command;
use Paymenter\Extensions\Gateways\Mpesa\Mpesa;
use Paymenter\Extensions\Gateways\Mpesa\MpesaTransaction;

/**
 * Settle STK pushes that never got a callback.
 *
 * This is the failure mode every M-Pesa integration meets: the prompt is accepted,
 * the customer pays, and the callback is lost to a timeout, a wrong URL or an
 * outage. Without this command the invoice stays unpaid and the customer is
 * debited with no record — the worst possible outcome for a billing system.
 */
class ReconcilePending extends Command
{
    protected $signature = 'mpesa:reconcile
                            {--minutes=2 : Only consider pushes older than this}
                            {--dry-run : Report what would change without writing}';

    protected $description = 'Query Daraja for pending M-Pesa pushes and settle the ones that succeeded';

    public function handle(): int
    {
        $gateway = Gateway::where('extension', 'Mpesa')->first();

        if (!$gateway) {
            $this->error('No M-Pesa gateway is configured.');

            return self::FAILURE;
        }

        /** @var Mpesa $extension */
        $extension = ExtensionHelper::getExtension('gateway', 'Mpesa', $gateway->settings);
        $client = $extension->client();
        $cutoff = now()->subMinutes((int) $this->option('minutes'));
        $dryRun = (bool) $this->option('dry-run');

        $pending = MpesaTransaction::where('status', MpesaTransaction::STATUS_PENDING)
            ->where('created_at', '<=', $cutoff)
            ->get();

        if ($pending->isEmpty()) {
            $this->info('No pending M-Pesa transactions to reconcile.');

            return self::SUCCESS;
        }

        $settled = 0;
        $failed = 0;

        foreach ($pending as $transaction) {
            $result = $client->query($transaction->checkout_request_id);
            $code = (string) ($result['ResultCode'] ?? '');
            $description = (string) ($result['ResultDesc'] ?? '');

            if ($code === '0') {
                // Success without a receipt: Daraja's query endpoint does not return
                // MpesaReceiptNumber, so the payment is credited against the
                // checkout id and the callback (if it ever arrives) is a no-op.
                if ($dryRun) {
                    $this->line("would settle {$transaction->checkout_request_id} (invoice {$transaction->invoice_id})");

                    continue;
                }

                $transaction->update([
                    'status' => MpesaTransaction::STATUS_SUCCESS,
                    'result_code' => $code,
                    'result_description' => $description ?: 'settled by reconciliation',
                ]);

                ExtensionHelper::addPayment(
                    $transaction->invoice_id,
                    'Mpesa',
                    (float) $transaction->amount,
                    transactionId: 'STK-' . $transaction->checkout_request_id,
                );

                $settled++;
                $this->info("settled {$transaction->checkout_request_id}");

                continue;
            }

            // ResultCode 1032 is "cancelled by user", 1037 "timeout", 1 "insufficient
            // funds". Anything non-zero means no money moved, so failing it is safe.
            if ($dryRun) {
                $this->line("would fail {$transaction->checkout_request_id} ({$code} {$description})");

                continue;
            }

            $transaction->update([
                'status' => MpesaTransaction::STATUS_FAILED,
                'result_code' => $code,
                'result_description' => $description ?: 'no callback, query returned no result',
            ]);

            $failed++;
        }

        $this->info("reconciled: {$settled} settled, {$failed} failed, " . ($dryRun ? 'dry run' : 'written'));

        return self::SUCCESS;
    }
}
