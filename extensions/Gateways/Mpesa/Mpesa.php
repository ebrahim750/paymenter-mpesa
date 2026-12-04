<?php

namespace Paymenter\Extensions\Gateways\Mpesa;

use App\Attributes\ExtensionMeta;
use App\Classes\Extension\Gateway;
use App\Exceptions\DisplayException;
use App\Helpers\ExtensionHelper;
use App\Models\Invoice;
use App\Models\InvoiceTransaction;
use Illuminate\Console\Application as ArtisanApplication;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\View;
use Paymenter\Extensions\Gateways\Mpesa\Console\ReconcilePending;

#[ExtensionMeta(
    name: 'M-Pesa Gateway',
    description: 'Accept payments via Safaricom M-Pesa (Lipa na M-Pesa Online).',
    version: '0.1.0',
    author: 'Ebrahim Abdulrahim',
    url: 'https://github.com/ebrahim750/paymenter-mpesa',
)]
class Mpesa extends Gateway
{
    public function boot()
    {
        require __DIR__ . '/routes.php';

        View::addNamespace('gateways.mpesa', __DIR__ . '/resources/views');

        // Registered here rather than in the kernel so the extension stays a
        // self-contained folder: removing it removes its command too.
        //
        // `starting()` lives on Illuminate\Console\Application (static), not on the
        // console Kernel facade — calling it through the facade throws undefined method.
        if (app()->runningInConsole()) {
            ArtisanApplication::starting(function ($artisan) {
                $artisan->resolve(ReconcilePending::class);
            });
        }
    }

    public function installed()
    {
        ExtensionHelper::runMigrations('extensions/Gateways/Mpesa/database/migrations');
    }

    public function uninstalled()
    {
        ExtensionHelper::rollbackMigrations('extensions/Gateways/Mpesa/database/migrations');
    }

    public function getConfig($values = [])
    {
        return [
            [
                'name' => 'environment',
                'label' => 'Environment',
                'type' => 'select',
                'options' => ['sandbox' => 'Sandbox', 'production' => 'Production'],
                'default' => 'sandbox',
                'required' => true,
            ],
            [
                'name' => 'consumer_key',
                'label' => 'Consumer key',
                'type' => 'text',
                'required' => true,
            ],
            [
                'name' => 'consumer_secret',
                'label' => 'Consumer secret',
                'type' => 'text',
                'encrypted' => true,
                'required' => true,
            ],
            [
                'name' => 'shortcode',
                'label' => 'Business shortcode (Paybill or Till)',
                'type' => 'text',
                'required' => true,
            ],
            [
                'name' => 'passkey',
                'label' => 'Lipa na M-Pesa passkey',
                'type' => 'text',
                'encrypted' => true,
                'required' => true,
            ],
            [
                'name' => 'transaction_type',
                'label' => 'Transaction type',
                'type' => 'select',
                'options' => [
                    'CustomerPayBillOnline' => 'Paybill',
                    'CustomerBuyGoodsOnline' => 'Buy goods (Till)',
                ],
                'default' => 'CustomerPayBillOnline',
                'required' => true,
            ],
            [
                'name' => 'callback_token',
                'label' => 'Callback token',
                'type' => 'text',
                'encrypted' => true,
                'required' => true,
                'help' => 'Shared secret appended to the callback URL. Required: the callback URL is public.',
            ],
        ];
    }

    public function client(): DarajaClient
    {
        return new DarajaClient(
            consumerKey: (string) $this->config('consumer_key'),
            consumerSecret: (string) $this->config('consumer_secret'),
            shortcode: (string) $this->config('shortcode'),
            passkey: (string) $this->config('passkey'),
            environment: (string) ($this->config('environment') ?: 'sandbox'),
        );
    }

    /**
     * The callback URL, built from the path rather than the route name.
     *
     * `route()` resolves through the named-route index, and this application's index
     * does not pick up routes registered by an extension after boot — the routes
     * exist and match by URI, but name lookup throws. Building from the path is
     * immune to that and produces the same URL.
     */
    public function callbackUrl(): string
    {
        return url('/extensions/gateways/mpesa/webhook')
            . '?token=' . urlencode((string) $this->config('callback_token'));
    }

    public function initiateUrl(Invoice $invoice): string
    {
        return url('/extensions/gateways/mpesa/initiate/' . $invoice->id);
    }

    public function statusUrl(Invoice $invoice): string
    {
        return url('/extensions/gateways/mpesa/status/' . $invoice->id);
    }

    /**
     * Render the payment page.
     *
     * M-Pesa has no hosted checkout to redirect to: the prompt is pushed to a
     * phone, so the phone number has to be captured here rather than assumed from
     * the account.
     *
     * @param  float  $total
     * @return \Illuminate\Contracts\View\View|string
     */
    public function pay(Invoice $invoice, $total)
    {
        if (strtoupper((string) $invoice->currency_code) !== 'KES') {
            throw new DisplayException('M-Pesa can only be used for invoices in KES.');
        }

        $pending = MpesaTransaction::where('invoice_id', $invoice->id)
            ->where('status', MpesaTransaction::STATUS_PENDING)
            ->latest()
            ->first();

        return View::make('gateways.mpesa::pay', [
            'invoice' => $invoice,
            'total' => $total,
            'gateway' => $this,
            'pending' => $pending,
            'initiateUrl' => $this->initiateUrl($invoice),
            'statusUrl' => $this->statusUrl($invoice),
            'invoiceUrl' => route('invoices.show', $invoice),
        ]);
    }

    /** Push the STK prompt. Called by the payment page over XHR. */
    public function initiate(Request $request, Invoice $invoice)
    {
        if ($invoice->user_id !== auth()->id()) {
            abort(403);
        }

        if (strtoupper((string) $invoice->currency_code) !== 'KES') {
            return response()->json(['error' => 'M-Pesa can only be used for invoices in KES.'], 422);
        }

        $remaining = (float) $invoice->remaining;
        if ($remaining <= 0) {
            return response()->json(['error' => 'This invoice is already paid.'], 422);
        }

        $validated = $request->validate([
            'phone' => ['required', 'string', 'max:20'],
        ]);

        try {
            $phone = PhoneNumber::normalise($validated['phone']);
        } catch (DisplayException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        // M-Pesa charges whole shillings only. Round up so the invoice is never
        // left with a few cents outstanding, and record what was actually charged.
        $amount = (int) ceil($remaining);

        try {
            $push = $this->client()->stkPush(
                phone: $phone,
                amount: $amount,
                accountReference: 'INV' . $invoice->id,
                description: 'Invoice ' . $invoice->id,
                callbackUrl: $this->callbackUrl(),
                transactionType: (string) ($this->config('transaction_type') ?: 'CustomerPayBillOnline'),
            );
        } catch (DisplayException $e) {
            return response()->json(['error' => $e->getMessage()], 502);
        }

        $transaction = MpesaTransaction::create([
            'invoice_id' => $invoice->id,
            'checkout_request_id' => $push['checkout_request_id'],
            'merchant_request_id' => $push['merchant_request_id'],
            'phone' => $phone,
            'amount' => $amount,
            'status' => MpesaTransaction::STATUS_PENDING,
            'raw' => $push['response'],
        ]);

        return response()->json([
            'checkout_request_id' => $transaction->checkout_request_id,
            'phone' => PhoneNumber::mask($phone),
            'amount' => $amount,
        ]);
    }

    /** Polled by the payment page. */
    public function status(Request $request, Invoice $invoice)
    {
        if ($invoice->user_id !== auth()->id()) {
            abort(403);
        }

        $transaction = MpesaTransaction::where('invoice_id', $invoice->id)->latest()->first();

        if (!$transaction) {
            return response()->json(['status' => 'none']);
        }

        return response()->json([
            'status' => $transaction->status,
            'receipt' => $transaction->mpesa_receipt,
            'amount' => $transaction->amount,
            'description' => $transaction->result_description,
            'redirect' => $transaction->isSuccessful() ? route('invoices.show', $invoice) : null,
        ]);
    }

    /**
     * Safaricom's callback.
     *
     * Must be idempotent: Daraja retries, and a retry that credits an invoice twice
     * is worse than a payment that needs reconciliation.
     */
    public function webhook(Request $request)
    {
        $expected = (string) $this->config('callback_token');
        $given = (string) $request->query('token', '');

        if ($expected === '' || !hash_equals($expected, $given)) {
            Log::warning('M-Pesa callback with a bad token', ['ip' => $request->ip()]);

            return response()->json(['ResultCode' => 1, 'ResultDesc' => 'Rejected'], 403);
        }

        $callback = $request->input('Body.stkCallback', []);
        $checkoutId = (string) ($callback['CheckoutRequestID'] ?? '');

        if ($checkoutId === '') {
            return response()->json(['ResultCode' => 0, 'ResultDesc' => 'Ignored']);
        }

        $transaction = MpesaTransaction::where('checkout_request_id', $checkoutId)->first();

        if (!$transaction) {
            // Unknown checkout: acknowledge so Safaricom stops retrying, but keep
            // the payload so it can be matched by hand.
            Log::warning('M-Pesa callback for an unknown checkout', ['checkout' => $checkoutId, 'body' => $request->all()]);

            return response()->json(['ResultCode' => 0, 'ResultDesc' => 'Unknown checkout']);
        }

        if ($transaction->isSuccessful()) {
            return response()->json(['ResultCode' => 0, 'ResultDesc' => 'Already processed']);
        }

        $resultCode = (string) ($callback['ResultCode'] ?? '');
        $resultDesc = (string) ($callback['ResultDesc'] ?? '');

        if ($resultCode !== '0') {
            $transaction->update([
                'status' => MpesaTransaction::STATUS_FAILED,
                'result_code' => $resultCode,
                'result_description' => $resultDesc,
                'raw' => $request->all(),
            ]);

            return response()->json(['ResultCode' => 0, 'ResultDesc' => 'Recorded']);
        }

        $items = [];
        foreach ((array) data_get($callback, 'CallbackMetadata.Item', []) as $item) {
            if (isset($item['Name'])) {
                $items[(string) $item['Name']] = $item['Value'] ?? null;
            }
        }

        $receipt = (string) ($items['MpesaReceiptNumber'] ?? '');
        $amount = (float) ($items['Amount'] ?? $transaction->amount);

        if ($receipt === '') {
            Log::error('M-Pesa success callback without a receipt', ['checkout' => $checkoutId]);

            return response()->json(['ResultCode' => 1, 'ResultDesc' => 'No receipt'], 422);
        }

        $alreadyUsed = MpesaTransaction::where('mpesa_receipt', $receipt)
            ->where('id', '!=', $transaction->id)
            ->exists();

        if ($alreadyUsed) {
            Log::error('M-Pesa receipt replayed against another checkout', ['receipt' => $receipt]);

            return response()->json(['ResultCode' => 1, 'ResultDesc' => 'Duplicate receipt'], 409);
        }

        $transaction->update([
            'status' => MpesaTransaction::STATUS_SUCCESS,
            'mpesa_receipt' => $receipt,
            'result_code' => $resultCode,
            'result_description' => $resultDesc,
            'raw' => $request->all(),
        ]);

        // addPayment locks the invoice row and is safe to call once; the status
        // check above is what stops the second call from arriving.
        ExtensionHelper::addPayment(
            $transaction->invoice_id,
            'Mpesa',
            $amount,
            transactionId: $receipt,
        );

        return response()->json(['ResultCode' => 0, 'ResultDesc' => 'Accepted']);
    }

    public function supportsRefunds(): bool
    {
        // Reversals need a B2C initiator and a signed security credential, which is
        // a separate credential set from the C2B shortcode above.
        return false;
    }

    public function refund(InvoiceTransaction $transaction, $amount): bool
    {
        throw new DisplayException('M-Pesa reversals are not configured for this gateway.');
    }
}
