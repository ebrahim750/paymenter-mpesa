<?php

namespace Tests\Feature\Gateways;

use App\Exceptions\DisplayException;
use App\Helpers\ExtensionHelper;
use App\Models\Gateway;
use App\Models\Invoice;
use App\Models\InvoiceTransaction;
use App\Models\User;
use App\Models\UserSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Paymenter\Extensions\Gateways\Mpesa\Console\ReconcilePending;
use Paymenter\Extensions\Gateways\Mpesa\Mpesa;
use Paymenter\Extensions\Gateways\Mpesa\MpesaTransaction;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Tests\TestCase;

class MpesaGatewayTest extends TestCase
{
    use RefreshDatabase;

    private Gateway $gateway;

    private User $user;

    private const TOKEN = 'test-callback-token';

    protected function setUp(): void
    {
        parent::setUp();

        ExtensionHelper::runMigrations('extensions/Gateways/Mpesa/database/migrations');

        $this->gateway = Gateway::create([
            'name' => 'M-Pesa',
            'enabled' => true,
            'extension' => 'Mpesa',
            'type' => 'gateway',
        ]);

        foreach ([
            'environment' => 'sandbox',
            'consumer_key' => 'key',
            'consumer_secret' => 'secret',
            'shortcode' => '174379',
            'passkey' => 'passkey',
            'transaction_type' => 'CustomerPayBillOnline',
            'callback_token' => self::TOKEN,
        ] as $key => $value) {
            $this->gateway->settings()->create(['key' => $key, 'value' => $value]);
        }

        $this->user = User::factory()->create();
        Http::preventStrayRequests();

        // Routes live in the extension's boot(), which runs at application boot for
        // an enabled gateway. The gateway row is created here, after boot, so the
        // extension is booted explicitly to register the same routes production does.
        (new Mpesa($this->gateway->settings->pluck('value', 'key')->toArray()))->boot();
    }

    /**
     * Paymenter resolves auth from its own UserSession row, not just the guard:
     * `ResolveUserSession` logs the request out when the session has no valid token,
     * so actingAs() on its own is redirected to the login page.
     */
    private function asUser(User $user)
    {
        $session = UserSession::create([
            'user_id' => $user->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'phpunit',
            'last_activity' => now(),
            'expires_at' => now()->addDay(),
        ]);

        return $this->actingAs($user)->withSession(['user_session' => $session->ulid]);
    }

    private function invoice(float $total = 1000, string $currency = 'KES'): Invoice
    {
        $invoice = Invoice::factory()->create([
            'user_id' => $this->user->id,
            'currency_code' => $currency,
            'status' => 'pending',
        ]);

        $invoice->items()->create([
            'description' => 'Hosting',
            'quantity' => 1,
            'price' => $total,
        ]);

        return $invoice->fresh();
    }

    private function fakeDaraja(array $push = [], array $query = []): void
    {
        Http::fake([
            'sandbox.safaricom.co.ke/oauth/*' => Http::response(['access_token' => 'tok', 'expires_in' => 3599]),
            'sandbox.safaricom.co.ke/mpesa/stkpush/v1/processrequest' => Http::response(array_merge([
                'ResponseCode' => '0',
                'ResponseDescription' => 'Success. Request accepted for processing',
                'MerchantRequestID' => 'merchant-1',
                'CheckoutRequestID' => 'ws_CO_1',
            ], $push)),
            'sandbox.safaricom.co.ke/mpesa/stkpushquery/v1/query' => Http::response(array_merge([
                'ResponseCode' => '0',
                'ResultCode' => '0',
                'ResultDesc' => 'The service request is processed successfully.',
            ], $query)),
        ]);
    }

    private function callbackPayload(string $checkout = 'ws_CO_1', string $code = '0', ?string $receipt = 'QK12345678', float $amount = 1000): array
    {
        return [
            'Body' => [
                'stkCallback' => [
                    'MerchantRequestID' => 'merchant-1',
                    'CheckoutRequestID' => $checkout,
                    'ResultCode' => $code,
                    'ResultDesc' => $code === '0' ? 'The service request is processed successfully.' : 'Request cancelled by user',
                    'CallbackMetadata' => [
                        'Item' => $code === '0' ? [
                            ['Name' => 'Amount', 'Value' => $amount],
                            ['Name' => 'MpesaReceiptNumber', 'Value' => $receipt],
                            ['Name' => 'PhoneNumber', 'Value' => 254712345678],
                        ] : [],
                    ],
                ],
            ],
        ];
    }

    public function test_pay_page_is_refused_for_a_non_kes_invoice(): void
    {
        $invoice = $this->invoice(100, 'USD');
        $extension = new Mpesa;

        $this->expectException(DisplayException::class);
        $extension->pay($invoice, 100);
    }

    public function test_initiate_pushes_an_stk_request_and_records_it(): void
    {
        $this->fakeDaraja();
        $invoice = $this->invoice();

        $response = $this->asUser($this->user)
            ->postJson("/extensions/gateways/mpesa/initiate/{$invoice->id}", ['phone' => '0712345678']);

        $response->assertOk()->assertJsonPath('checkout_request_id', 'ws_CO_1');

        $transaction = MpesaTransaction::first();
        $this->assertSame('ws_CO_1', $transaction->checkout_request_id);
        $this->assertSame('254712345678', $transaction->phone);
        $this->assertTrue($transaction->isPending());

        Http::assertSent(fn ($request) => str_contains($request->url(), 'processrequest')
            && $request['PhoneNumber'] === '254712345678'
            && $request['Amount'] === 1000
            && $request['AccountReference'] === 'INV' . $invoice->id);
    }

    public function test_initiate_rejects_an_unusable_number(): void
    {
        $this->fakeDaraja();
        $invoice = $this->invoice();

        $this->asUser($this->user)
            ->postJson("/extensions/gateways/mpesa/initiate/{$invoice->id}", ['phone' => '12345'])
            ->assertStatus(422);

        $this->assertSame(0, MpesaTransaction::count());
    }

    public function test_initiate_cannot_be_used_on_someone_elses_invoice(): void
    {
        $this->fakeDaraja();
        $invoice = $this->invoice();
        $stranger = User::factory()->create();

        $this->asUser($stranger)
            ->postJson("/extensions/gateways/mpesa/initiate/{$invoice->id}", ['phone' => '0712345678'])
            ->assertForbidden();
    }

    public function test_a_successful_callback_credits_the_invoice(): void
    {
        $this->fakeDaraja();
        $invoice = $this->invoice();
        $this->asUser($this->user)
            ->postJson("/extensions/gateways/mpesa/initiate/{$invoice->id}", ['phone' => '0712345678']);

        $this->postJson('/extensions/gateways/mpesa/webhook?token=' . self::TOKEN, $this->callbackPayload())
            ->assertOk();

        $transaction = MpesaTransaction::first();
        $this->assertTrue($transaction->isSuccessful());
        $this->assertSame('QK12345678', $transaction->mpesa_receipt);

        $payment = InvoiceTransaction::where('transaction_id', 'QK12345678')->first();
        $this->assertNotNull($payment, 'a completed callback must create an invoice transaction');
        $this->assertEquals(1000, (float) $payment->amount);
    }

    public function test_a_repeated_callback_does_not_credit_twice(): void
    {
        $this->fakeDaraja();
        $invoice = $this->invoice();
        $this->asUser($this->user)
            ->postJson("/extensions/gateways/mpesa/initiate/{$invoice->id}", ['phone' => '0712345678']);

        $url = '/extensions/gateways/mpesa/webhook?token=' . self::TOKEN;
        $this->postJson($url, $this->callbackPayload())->assertOk();
        $this->postJson($url, $this->callbackPayload())->assertOk();

        $this->assertSame(1, InvoiceTransaction::where('transaction_id', 'QK12345678')->count());
    }

    public function test_a_callback_with_the_wrong_token_is_rejected(): void
    {
        $this->fakeDaraja();
        $invoice = $this->invoice();
        $this->asUser($this->user)
            ->postJson("/extensions/gateways/mpesa/initiate/{$invoice->id}", ['phone' => '0712345678']);

        $this->postJson('/extensions/gateways/mpesa/webhook?token=wrong', $this->callbackPayload())
            ->assertForbidden();

        $this->assertTrue(MpesaTransaction::first()->isPending());
    }

    public function test_a_cancelled_payment_is_recorded_as_failed_without_crediting(): void
    {
        $this->fakeDaraja();
        $invoice = $this->invoice();
        $this->asUser($this->user)
            ->postJson("/extensions/gateways/mpesa/initiate/{$invoice->id}", ['phone' => '0712345678']);

        $this->postJson(
            '/extensions/gateways/mpesa/webhook?token=' . self::TOKEN,
            $this->callbackPayload(code: '1032', receipt: null)
        )->assertOk();

        $transaction = MpesaTransaction::first();
        $this->assertSame(MpesaTransaction::STATUS_FAILED, $transaction->status);
        $this->assertSame('1032', $transaction->result_code);
        $this->assertSame(0, InvoiceTransaction::count());
    }

    public function test_reconciliation_settles_a_push_whose_callback_never_arrived(): void
    {
        $this->fakeDaraja();
        $invoice = $this->invoice();
        $this->asUser($this->user)
            ->postJson("/extensions/gateways/mpesa/initiate/{$invoice->id}", ['phone' => '0712345678']);

        MpesaTransaction::query()->update(['created_at' => now()->subMinutes(10)]);

        $this->runReconcile();

        $transaction = MpesaTransaction::first();
        $this->assertTrue($transaction->isSuccessful());
        $this->assertSame(1, InvoiceTransaction::where('transaction_id', 'STK-ws_CO_1')->count());
    }

    public function test_reconciliation_fails_a_push_that_was_never_paid(): void
    {
        $this->fakeDaraja(query: ['ResultCode' => '1037', 'ResultDesc' => 'DS timeout user cannot be reached']);
        $invoice = $this->invoice();
        $this->asUser($this->user)
            ->postJson("/extensions/gateways/mpesa/initiate/{$invoice->id}", ['phone' => '0712345678']);

        MpesaTransaction::query()->update(['created_at' => now()->subMinutes(10)]);

        $this->runReconcile();

        $this->assertSame(MpesaTransaction::STATUS_FAILED, MpesaTransaction::first()->status);
        $this->assertSame(0, InvoiceTransaction::count());
    }

    public function test_reconciliation_leaves_recent_pushes_alone(): void
    {
        $this->fakeDaraja();
        $invoice = $this->invoice();
        $this->asUser($this->user)
            ->postJson("/extensions/gateways/mpesa/initiate/{$invoice->id}", ['phone' => '0712345678']);

        $this->runReconcile();

        $this->assertTrue(MpesaTransaction::first()->isPending());
    }

    private function runReconcile(): void
    {
        $command = new ReconcilePending;
        $command->setLaravel($this->app);
        $command->run(new ArrayInput(['--minutes' => 2]), new NullOutput);
    }
}
