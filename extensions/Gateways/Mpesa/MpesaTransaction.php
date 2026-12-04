<?php

namespace Paymenter\Extensions\Gateways\Mpesa;

use App\Models\Invoice;
use Illuminate\Database\Eloquent\Model;

/**
 * One STK push attempt and its outcome.
 *
 * Kept in the extension's own table rather than on the invoice: a checkout can be
 * retried several times (customer cancels, wrong PIN, timeout), and every attempt
 * needs its own CheckoutRequestID for reconciliation and support.
 *
 * @property int $id
 * @property int $invoice_id
 * @property string $checkout_request_id
 * @property string|null $merchant_request_id
 * @property string $phone
 * @property string $amount
 * @property string $status
 * @property string|null $mpesa_receipt
 * @property string|null $result_code
 * @property string|null $result_description
 * @property array|null $raw
 */
class MpesaTransaction extends Model
{
    protected $table = 'ext_mpesa_transactions';

    public const STATUS_PENDING = 'pending';

    public const STATUS_SUCCESS = 'success';

    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'invoice_id',
        'checkout_request_id',
        'merchant_request_id',
        'phone',
        'amount',
        'status',
        'mpesa_receipt',
        'result_code',
        'result_description',
        'raw',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'raw' => 'array',
    ];

    public function invoice()
    {
        return $this->belongsTo(Invoice::class);
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    public function isSuccessful(): bool
    {
        return $this->status === self::STATUS_SUCCESS;
    }
}
