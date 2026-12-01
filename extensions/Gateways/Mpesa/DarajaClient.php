<?php

namespace Paymenter\Extensions\Gateways\Mpesa;

use App\Exceptions\DisplayException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Thin client for the Safaricom Daraja API.
 *
 * Only three endpoints are used: OAuth, Lipa na M-Pesa Online (STK push) and the
 * STK query that makes reconciliation possible. Requests go through Laravel's HTTP
 * client so the whole gateway can be tested with Http::fake() — no live sandbox
 * credentials needed in CI.
 */
class DarajaClient
{
    private const SANDBOX = 'https://sandbox.safaricom.co.ke';

    private const PRODUCTION = 'https://api.safaricom.co.ke';

    public function __construct(
        private readonly string $consumerKey,
        private readonly string $consumerSecret,
        private readonly string $shortcode,
        private readonly string $passkey,
        private readonly string $environment = 'sandbox',
    ) {}

    public function baseUrl(): string
    {
        return $this->environment === 'production' ? self::PRODUCTION : self::SANDBOX;
    }

    /**
     * OAuth token, cached for 50 minutes.
     *
     * Daraja tokens last an hour and rate-limit aggressively; requesting one per
     * checkout works in a demo and falls over under load.
     */
    public function token(): string
    {
        $key = 'mpesa:token:' . sha1($this->consumerKey . $this->environment);

        $cached = Cache::get($key);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $response = Http::withBasicAuth($this->consumerKey, $this->consumerSecret)
            ->acceptJson()
            ->get($this->baseUrl() . '/oauth/v1/generate?grant_type=client_credentials');

        if (!$response->successful() || !$response->json('access_token')) {
            Log::error('M-Pesa OAuth failed', ['status' => $response->status(), 'body' => $response->body()]);
            throw new DisplayException('M-Pesa is unavailable right now. Please try again shortly.');
        }

        $token = (string) $response->json('access_token');
        Cache::put($key, $token, now()->addMinutes(50));

        return $token;
    }

    public function timestamp(): string
    {
        return now()->format('YmdHis');
    }

    public function password(): string
    {
        return base64_encode($this->shortcode . $this->passkey . $this->timestamp());
    }

    /**
     * Lipa na M-Pesa Online: push a payment prompt to the customer's phone.
     *
     * @return array{checkout_request_id: string, merchant_request_id: string, response: array}
     */
    public function stkPush(
        string $phone,
        int $amount,
        string $accountReference,
        string $description,
        string $callbackUrl,
        string $transactionType = 'CustomerPayBillOnline',
    ): array {
        $response = Http::withToken($this->token())
            ->acceptJson()
            ->post($this->baseUrl() . '/mpesa/stkpush/v1/processrequest', [
                'BusinessShortCode' => $this->shortcode,
                'Password' => $this->password(),
                'Timestamp' => $this->timestamp(),
                'TransactionType' => $transactionType,
                'Amount' => $amount,
                'PartyA' => $phone,
                'PartyB' => $this->shortcode,
                'PhoneNumber' => $phone,
                'CallBackURL' => $callbackUrl,
                'AccountReference' => mb_substr($accountReference, 0, 12),
                'TransactionDesc' => mb_substr($description, 0, 13),
            ]);

        if (!$response->successful()) {
            Log::warning('M-Pesa STK push rejected', ['status' => $response->status(), 'body' => $response->body()]);
            throw new DisplayException(
                $response->json('errorMessage') ?? 'M-Pesa rejected the payment request. Please try again.'
            );
        }

        $body = (array) $response->json();

        // ResultCode 0 here means "request accepted for processing", not "paid".
        if ((string) ($body['ResponseCode'] ?? '') !== '0' || empty($body['CheckoutRequestID'])) {
            throw new DisplayException(
                $body['ResponseDescription'] ?? 'M-Pesa did not accept the payment request.'
            );
        }

        return [
            'checkout_request_id' => (string) $body['CheckoutRequestID'],
            'merchant_request_id' => (string) ($body['MerchantRequestID'] ?? ''),
            'response' => $body,
        ];
    }

    /**
     * Ask Daraja what happened to a checkout request.
     *
     * This is the recovery path for a callback that never arrived — the failure
     * mode every M-Pesa integration hits in production and most never handle.
     */
    public function query(string $checkoutRequestId): array
    {
        $response = Http::withToken($this->token())
            ->acceptJson()
            ->post($this->baseUrl() . '/mpesa/stkpushquery/v1/query', [
                'BusinessShortCode' => $this->shortcode,
                'Password' => $this->password(),
                'Timestamp' => $this->timestamp(),
                'CheckoutRequestID' => $checkoutRequestId,
            ]);

        if (!$response->successful()) {
            Log::warning('M-Pesa STK query failed', [
                'status' => $response->status(),
                'body' => $response->body(),
            ]);

            return ['ResultCode' => null, 'ResultDesc' => 'query failed'];
        }

        return (array) $response->json();
    }
}
