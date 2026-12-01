# M-Pesa Gateway for Paymenter

Lipa na M-Pesa Online (STK push) payments for [Paymenter](https://github.com/Paymenter/Paymenter) (MIT), the Laravel 13 invoicing and billing platform. Built on Paymenter's gateway contract; adds the payment rail Safaricom's Daraja API provides that Paymenter lacks.

## What it does

```
invoice (KES) ──▶ pay page ──▶ STK push ──▶ customer enters PIN
                                            │
                     callback ◀─────────────┘
                        │          │
                   ResultCode 0    │ non-zero
                        │          └──▶ mark failed, no credit
                        ▼
              idempotent credit ──▶ ExtensionHelper::addPayment (lockForUpdate)
```

- **STK push checkout** — `pay()` renders a page that captures the phone number (M-Pesa has no hosted checkout to redirect to), then pushes the prompt via Daraja. Guarded to KES invoices only.
- **Idempotent callbacks** — duplicate Daraja retries return `Already processed`; a success without an `MpesaReceiptNumber` is rejected; a receipt already used by another checkout is rejected with 409. The `ext_mpesa_transactions` table keys on unique `checkout_request_id` and unique `mpesa_receipt`.
- **Reconciliation** — `mpesa:reconcile` queries Daraja for pushes older than 2 minutes that never got a callback and settles or fails them. This is the failure mode every M-Pesa integration meets in production.
- **Phone normalisation** — accepts `0712…`, `+254712…`, `00254712…`; rejects landlines and foreign numbers with a message that says what to type.

## Configuration

Created as a Paymenter gateway (`Mpesa` extension). Settings, all required unless noted:

| Key | Purpose |
|---|---|
| `environment` | `sandbox` or `production` |
| `consumer_key` / `consumer_secret` | Daraja app credentials (secret encrypted at rest) |
| `shortcode` | Paybill or Till number |
| `passkey` | Lipa na M-Pesa passkey (encrypted) |
| `transaction_type` | `CustomerPayBillOnline` (Paybill) or `CustomerBuyGoodsOnline` (Till) |
| `callback_token` | Shared secret appended to the callback URL. Required: the callback URL is public, and without the token anyone can POST fake payment notifications. |

Daraja sandbox credentials are free at developer.safaricom.co.ke. The callback URL needs public HTTPS — a Cloudflare tunnel works for development.

## What's deliberately out of scope

- **Refunds** — `supportsRefunds()` returns `false`. Reversals need a separate B2C initiator and signed security credential, a different credential set from the C2B shortcode. The `refund()` method says so explicitly rather than failing obscurely.
- **Non-KES invoices** — refused with a clear message. M-Pesa settles in shillings; converting at checkout would invent an exchange rate.

## Validation

```bash
DB_CONNECTION=sqlite DB_DATABASE=":memory:" php artisan test --filter=Mpesa
# 25 passed
```

Tests use `Http::fake()` — no live Daraja credentials needed. What they assert:

- phone normalisation across the five ways Kenyans write a number, plus rejection of landlines and foreign numbers;
- STK push sends the right `PhoneNumber`, `Amount` and `AccountReference` (`INV{id}`);
- a successful callback credits the invoice exactly once, and a retried callback does not credit twice;
- wrong callback token → 403 with nothing written; cancelled payment → failed, nothing credited;
- reconcile settles an orphaned push, fails one Daraja reports as failed, and leaves recent pushes alone;
- KES guard on `pay()` and `initiate()`; a user cannot initiate payment on someone else's invoice;
- upstream suite unchanged: 36 pre-existing failures on SQLite both before and after this extension (upstream targets MariaDB), 60 → 85 passing with the 25 new tests.

`pint` passes. `phpstan` reports 3 remaining items in this extension, all the same class as dozens of identical upstream findings (dynamic view namespaces, Eloquent magic properties that this Larastan version does not infer); upstream has its phpstan job commented out.

## Licence

MIT, as part of the Paymenter project. Original Paymenter code © its authors; M-Pesa extension © Ebrahim Abdulrahim.
