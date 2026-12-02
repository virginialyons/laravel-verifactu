---
name: laravel-verifactu-development
description: >
  Issue, batch, fix and cancel Spanish VERI*FACTU invoices with the vlec/laravel-verifactu
  package: the invoice model and its tax lines, fixing a customer AEAT refused, events,
  webhooks, tax-ID checks and testing with Verifactu::fake().
license: MIT
metadata:
  author: Ilie
---

# Laravel Verifactu

Use this skill when a Laravel app issues invoices through the Verifactu service with `vlec/laravel-verifactu`: setting it up, writing the invoice model, sending, fixing or cancelling invoices, listening to AEAT's answer, validating a customer's tax ID, or testing any of it.

## Primary Goal

- Keep the app's call sites short (`$invoice->sendToVerifactu()`) and let the package handle the HTTP, retries, idempotency, webhooks and stored columns.
- Write the app's code around the package the way the package is written: Laravel's helpers and built-in solutions (`Str`, `Arr`, collections, `throw_if`, `dispatch(new …)`) over plain PHP functions and hand-rolled code.

## Workflow

### 1. Install and configure

```bash
composer require vlec/laravel-verifactu
php artisan verifactu:install   # once the invoice model's table is migrated
php artisan migrate
```

- The wizard publishes `config/verifactu.php`, adds `VERIFACTU_URL`, `VERIFACTU_TOKEN` and `VERIFACTU_WEBHOOK_SECRET` to `.env`, asks for the invoice model and its columns, and writes an add-only migration.
- The token decides the environment: `vf_test_` is Test (AEAT pre-production), `vf_prod_` is Live. Each database (each developer, staging, production) needs its own app and token on the service.
- Test checks no tax ID (checks answer `NotChecked`, invoices are never refused with `recipient_not_identified`; a malformed tax ID is still refused). Live numbers its invoices apart from Test: an app continuing another system's numbering this year asks the service's administrator to set Live's next invoice number before its first Live invoice.
- The columns (`config('verifactu.columns')`) must exist before the first send. The status column is cast to `Vlec\Verifactu\InvoiceStatus`.
- The jobs need a real queue (`database`, `redis`) outside tests.
- Schedule the catch-up for missed webhooks in `routes/console.php`: `Schedule::command('verifactu:refresh-pending')->hourly();`
- After `composer require vlec/laravel-verifactu:^X`, read the new version's notes under "Upgrading" in `vendor/vlec/laravel-verifactu/README.md` before deploying, then refresh this skill with `php artisan boost:update`.

### 2. Write the model

```php
use Illuminate\Database\Eloquent\Model;
use Vlec\Verifactu\Contracts\VerifactuInvoice;
use Vlec\Verifactu\InvoiceData;
use Vlec\Verifactu\IssuesVerifactuInvoices;
use Vlec\Verifactu\Recipient;
use Vlec\Verifactu\TaxLine;

class Invoice extends Model implements VerifactuInvoice
{
    use IssuesVerifactuInvoices;

    public function toVerifactu(): InvoiceData
    {
        return InvoiceData::make("Order $this->id")
            ->to(Recipient::spanish($this->customer_tax_id, $this->customer_name))
            ->lines(collect([
                TaxLine::exempt($this->exempt_cents),
                TaxLine::vat($this->taxable_cents, rate: 21),
            ])->reject(fn (TaxLine $line): bool => $line->baseCents === 0));
    }

    protected function casts(): array
    {
        return [
            'exempt_cents' => 'integer',
            'taxable_cents' => 'integer',
        ];
    }
}
```

- `lines()` takes an array or a collection: build optional lines as a collection and `reject()` the empty ones, never with `$lines[] =`.
- Amounts are whole cents, cast to `integer`. `TaxLine::vat($cents, rate: 21)` (rate in percent, an `int` or a numeric string); `TaxLine::exempt($cents)` uses `config('verifactu.exemption_reason')` (`E1`), or pass an `ExemptionReason` (`Exports`, `IntraEuSupplies`…).
- Pass the app's items as they are: same-rate lines are grouped and the tax is worked out once per group, rounded half away from zero.
- The package doesn't validate the invoice: the service does. Its refusals (`invalid_lines`, `recipient_not_allowed`, `invalid_referenced_invoice`…) arrive as `InvoiceNotIssued` with the service's `errorCode`, one invoice at a time, also in a batch. Don't add checks that copy the service's rules.
- `Recipient::spanish($taxId, $name)` or `Recipient::foreign($name, $countryCode, ForeignIdType::Passport, $id)`.
- `->simplified()` (F2, no recipient), `->replacing(...$simplifiedInvoices)` (F3), `->correcting($original)` (a corrective invoice for the difference, R1 or R5, with negative lines to lower the original; a new row of the model). `InvoiceData::correctingCustomer($original, $recipient)` is the corrective invoice to the right customer (R4, by replacement, the original's lines and total): see step 4. Send it after the original's `InvoiceAccepted`, `InvoiceAcceptedWithErrors` or `InvoiceRejected`; sent before, the service refuses it with `invoice_awaiting_aeat` (`InvoiceNotIssued`), and it is sent again once that event has arrived.
- `replacing()` and `correcting()` refer to each original by its full number and issue date, read from the columns mapped as `invoice_number` and `issue_date` in `config('verifactu.columns')`. So they also take an invoice the app issued from another system before the service, once its row holds those two values.
- `$invoice->toVerifactu()->taxLines()` (a collection of `TaxLine`) and `->totalCents()` give what AEAT receives, for printing.

### 3. Issue, fix and cancel

```php
use Vlec\Verifactu\Facades\Verifactu;

$invoice->sendToVerifactu();          // queued, after commit
Verifactu::sendBatch($invoices);      // one batch, queued
$invoice->correctOnVerifactu('Spanish course, B2'); // new record: description only, or none to resend
$invoice->cancelOnVerifactu();        // issued by mistake through the service; a refund is a corrective invoice instead
```

- `correctOnVerifactu()` and `cancelOnVerifactu()` call the service directly: call them after the transaction commits, and catch `Vlec\Verifactu\Exceptions\VerifactuException`. Branch on `$exception->errorCode` (`invoice_awaiting_aeat`, `invoice_cancelled`…) and show `getMessage()`.
- Print `invoice_number`, `issue_date` and `qr_code` (a base64 PNG: `<img src="data:image/png;base64,{{ $invoice->qr_code }}">`) from the configured columns.
- `correctOnVerifactu()` can't change amounts, rates or the customer: those need a corrective invoice.

### 4. Fix an invoice AEAT refused, or its customer

When AEAT rejects an invoice, or accepts it with errors, because of its customer, the operator runs `php artisan verifactu:fix-invoice FACT-2026-00001`. The command shows the invoice's status and, for AEAT's code, the meaning and fix the service gives (`Verifactu::listAeatErrorCodes()`), as information only: it stops for no status or code of its own. A cancellation the service refuses is shown; a corrective invoice it refuses fires `InvoiceNotIssued`. It asks whether the sale was real: if so, it asks for the right tax ID and name, calls the model's `correctCustomer()`, then sends the row `correctiveInvoiceTo()` returns; if not, it cancels and leaves the customer as it is. `--tax-id`, `--name` and `--cancel` with `--no-interaction` run it without questions; from a script or `Artisan::call()`, always pass `--no-interaction`.

`php artisan verifactu:fix-customer FACT-2026-00001` only calls `correctCustomer()`, so the invoices made from now on go out to the right customer. It sends nothing, and the invoice need not be on Verifactu.

Both commands, and `verifactu:correct`, take the invoice number as printed, its uuid on the service, or its model key. When more than one row has that number, they ask for the uuid.

The app's part is `Vlec\Verifactu\Contracts\CorrectsCustomers`:

```php
use Vlec\Verifactu\Contracts\CorrectsCustomers;

class Invoice extends Model implements CorrectsCustomers, VerifactuInvoice
{
    use IssuesVerifactuInvoices;

    public function toVerifactu(): InvoiceData
    {
        $customer = Recipient::spanish($this->customer->tax_id, $this->customer->name);

        if ($this->correctsCustomerOf !== null) {
            return InvoiceData::correctingCustomer($this->correctsCustomerOf, $customer);
        }

        return InvoiceData::make("Order $this->id")->to($customer)->lines([TaxLine::vat($this->subtotal_cents, rate: 21)]);
    }

    public function correctCustomer(string $taxId, string $name): void
    {
        $this->customer->update(['tax_id' => $taxId, 'name' => $name]);
    }

    public function correctiveInvoiceTo(string $taxId, string $name): self
    {
        // Its customer is the one correctCustomer() has just corrected.
        return self::query()->firstOrCreate(
            ['corrects_customer_of_id' => $this->id],
            ['customer_id' => $this->customer_id, 'subtotal_cents' => $this->subtotal_cents],
        );
    }
}
```

- `customer()` and `correctsCustomerOf()` are `BelongsTo` relations, and `customer_id`, `subtotal_cents` and `corrects_customer_of_id` are fillable, for `firstOrCreate()`. Fill every column the table requires.
- `correctCustomer()` corrects the customer wherever the app keeps it. An app that copies the customer onto each invoice row corrects the rows not yet on Verifactu too; rows already on Verifactu stay as they were sent.
- `correctiveInvoiceTo()` returns the corrective invoice: a new row, saved and not sent. Find it by its link to the original (`firstOrCreate()`), so a second run returns the same row and one sale never gets two corrective invoices; the command never sends a row already on Verifactu again.
- Pass the right customer to `correctingCustomer()`: a model that keeps the customer on the invoice row would otherwise send the refused one again.
- The original keeps its number and the status AEAT gave it; nothing more is sent for it. AEAT's answer to the corrective invoice arrives by webhook, as for any invoice.

### 5. Listen to the outcome

Events in `Vlec\Verifactu\Events`, each with `$event->invoice`:

- `InvoiceIssued`: number, date and QR code are stored. Send the PDF here.
- `InvoiceNotIssued` (`errorCode`, `message`): the service refused it, or never answered (null `errorCode`); nothing was issued.
- `InvoiceAccepted` and `InvoiceCancelled`; `InvoiceAcceptedWithErrors` and `InvoiceRejected` also carry `errorCode` and `errorMessage` from AEAT.
- `InvoiceBatchCompleted` (`batch`, `total`, `succeeded`, `failed`).

Make listeners `ShouldQueue` and safe to run twice. A status event fires only when the stored status changes.

The webhook route (`POST /verifactu/webhook`, named `verifactu.webhook`) is registered by the package outside the `web` group, with its signature checked. Don't add a route, CSRF exemption or controller for it.

### 6. Check a customer's tax ID

```php
use Vlec\Verifactu\Rules\KnownToAeat;

$request->validate([
    'legal_name' => ['required', 'string', 'max:120'],
    'tax_id' => ['bail', 'required', 'string', new KnownToAeat(nameField: 'legal_name')],
]);
```

Put the rule last, after `bail`. The name field is top-level or a fixed dotted path, never a wildcard. For a direct check: `Verifactu::checkTaxId($taxId, $name)` returns a `TaxIdCheck` (`result`, `officialName`). In Test a well-formed tax ID answers `NotChecked` and the rule passes it.

### 7. Test

```php
use Vlec\Verifactu\Facades\Verifactu;
use Vlec\Verifactu\InvoiceStatus;

Verifactu::fake();
$invoice = Invoice::factory()->create();

$invoice->sendToVerifactu();
Verifactu::decide($invoice, InvoiceStatus::Accepted);

Verifactu::assertIssued($invoice, fn (array $body): bool => $body['total_amount'] === '121.00');
expect($invoice->fresh()->verifactu_status)->toBe(InvoiceStatus::Accepted);
```

- Run the jobs on the `sync` queue; don't `Queue::fake()` them. Call `Verifactu::fake()` before any catch-all `Http::fake()`.
- `decide($invoice, InvoiceStatus::Rejected, errorCode: '1105')` plays AEAT's answer.
- By default a tax-ID check answers as the service does in the token's environment: `NotChecked` with a `vf_test_` token, `Identified` with a `vf_prod_` one.
- `taxIdCheck(TaxIdCheckResult::NotIdentified)` makes tax-ID checks, and issuing to a Spanish tax ID, fail as the service does in Live. It works with any token, so a Test token can still try a refused customer.
- `decide($invoice, InvoiceStatus::Rejected, errorCode: '1239')` then `$this->artisan('verifactu:fix-invoice', ['invoice' => 'FACT-2026-00001', '--tax-id' => 'A15022510', '--name' => 'Acme S.L.', '--no-interaction' => true])` tests the app's `correctCustomer()` and `correctiveInvoiceTo()`; the fake answers `listAeatErrorCodes()` with the service's list.
- Assertions: `assertIssued`, `assertNothingIssued`, `assertBatchSent`, `assertCorrected`, `assertCancelled`.

## Rules, References, and Templates

- The package's `README.md` holds the full guide, with every config key and command.
- Commands: `verifactu:install`, `verifactu:status`, `verifactu:refresh-pending`, `verifactu:correct {invoice} {--description=}`, `verifactu:fix-invoice {invoice} {--tax-id=} {--name=} {--cancel}`, `verifactu:fix-customer {invoice} {--tax-id=} {--name=}`. They take the invoice number as printed, its uuid on the service, or its model key.
- `Verifactu::listAeatErrorCodes()` returns the service's answer: `data` (each AEAT code's `fix` and `meaning`) and `default_fix` for a code it doesn't list.
- Endpoints without a facade method: `Verifactu::http()->get('exports/xml', ['year' => 2026, 'month' => 11])->throw()->json('data')`.

## Examples

- "Send the invoice when the order is paid": in the payment handler's transaction, save the invoice row and call `$invoice->sendToVerifactu()`; listen to `InvoiceIssued` to email the PDF.
- "Refund part of an order": create a new invoice row whose `toVerifactu()` returns negative lines with `->correcting($original)`, then `sendToVerifactu()` it.
- "Refund an invoice issued before the app used the service":
    - Keep the old invoice as a row of the model, with its number (such as `OLD-2025-00118`) and issue date in the columns mapped as `invoice_number` and `issue_date` (`verifactu_invoice_number` and `verifactu_issue_date` by default).
    - Its `toVerifactu()` must still call `->simplified()` if it was simplified: `correcting()` picks R5 or R1 from it.
    - Never send the old row, alone, in a batch or in a query for unsent invoices: it has no uuid, so it would be issued as a new invoice.
    - Create a new row whose `toVerifactu()` returns the negative lines with `->correcting($oldInvoice)`, and `sendToVerifactu()` it.
    - The old invoice can't be cancelled: only invoices issued through the service can.
- "Show AEAT's rejection to the accounts team": listen to `InvoiceRejected` and notify with `$event->errorCode` and `$event->errorMessage`; include the line `php artisan verifactu:fix-invoice {invoice number}` when the code's fix on `Verifactu::listAeatErrorCodes()` is `corrective_invoice`.

## Anti-patterns

- Floats or decimal strings for money; computing VAT in the app.
- Writing `external_reference`, `Idempotency-Key`s, HTTP calls or webhook handling by hand.
- Calling `Verifactu::createInvoice()` by hand to correct an invoice from another system: a new row whose `toVerifactu()` calls `->correcting($oldInvoice)` does it.
- Editing or deleting an issued invoice's row, or cancelling a refunded sale (issue a corrective invoice).
- Calling `correctOnVerifactu()` or `cancelOnVerifactu()` inside a transaction that may roll back.
- Branching on an exception's message; logging the token or the webhook secret.
- Hard-coding AEAT's error codes (`1239`…) to choose a fix; read it from `Verifactu::listAeatErrorCodes()`.
- Correcting a customer with `correctOnVerifactu()`, a `correctiveInvoiceTo()` that makes a new row on every call, or a `correctCustomer()` that changes invoices already on Verifactu.
- `Queue::fake()` or `Http::fake()` in place of `Verifactu::fake()` in feature tests.
