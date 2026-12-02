# Laravel Verifactu

Issue VERI*FACTU invoices from a Laravel app through the Verifactu service.

Your invoice model describes the sale. The package sends it to the service, which numbers it and sends its record to AEAT, and keeps the model's table up to date with AEAT's answer through signed webhooks. It also issues batches, fixes and cancels invoices, and checks a customer's tax ID.

This package is built for the company's own apps.

- [Requirements](#requirements)
- [Installation](#installation)
- [Configuration](#configuration)
- [The invoice model](#the-invoice-model)
- [Issuing invoices](#issuing-invoices)
- [Batches](#batches)
- [Fixing and cancelling](#fixing-and-cancelling)
- [Events](#events)
- [Webhooks](#webhooks)
- [Tax-ID checks](#tax-id-checks)
- [Calling the API directly](#calling-the-api-directly)
- [Testing](#testing)
- [Commands](#commands)
- [AI agents](#ai-agents)
- [Upgrading](#upgrading)

## Requirements

- PHP 8.4+ with `ext-bcmath`
- Laravel 13.43+
- A queue worker on a real queue connection, such as `database` or `redis`
- An app on the Verifactu service: its API token and webhook signing secret

## Installation

```bash
composer require vlec/laravel-verifactu
php artisan verifactu:install
```

Run the wizard once the invoice model's table is migrated:

1. Publishes `config/verifactu.php`.
2. Adds `VERIFACTU_URL`, `VERIFACTU_TOKEN` and `VERIFACTU_WEBHOOK_SECRET`, empty, to `.env` and `.env.example`. A key already set keeps its value.
3. Asks which model is the invoice, and which of its columns already hold each of the seven [fields](#configuration): the uuid, status, invoice number, number, issue date, verification URL and QR code.
4. Writes those choices into the config, and a migration that adds only the missing columns. It also publishes the migration of the package's own `verifactu_invoice_batches` table.
5. Lists the columns of an earlier AEAT setup of your own (a hash, a chain, XML), which the service keeps now, and prints a migration to drop them if you want to. It never drops anything.
6. Prints the lines to add to the model, the schedule line and the webhook URL.

Then fill the three keys and run the migrations:

```bash
php artisan migrate
```

The wizard's migration runs on the default database connection, as every app's own migrations do. If the invoice model lives on another connection, move the columns there by hand.

## Configuration

```ini
VERIFACTU_URL=https://verifactu.example.com
VERIFACTU_TOKEN=vf_test_...
VERIFACTU_WEBHOOK_SECRET=whsec_...
```

An administrator of the service gives you these on your app's page, under Apps. The token decides the environment: a `vf_test_` token works in Test (AEAT's pre-production), a `vf_prod_` token in Live.

The same code runs in both, but two things differ:

- **Test checks no tax ID.** AEAT has no checker in pre-production, so a [tax-ID check](#tax-id-checks) answers `NotChecked` and an invoice is never refused as unknown to AEAT (`recipient_not_identified`). A tax ID AEAT doesn't know under that name shows up only in Live. A malformed one is refused in both.
- **Live has its own numbering.** Test and Live number their invoices apart. If your app already issued invoices this year from another system, ask the administrator to set Live's next invoice number before your first Live invoice, so the numbering carries on.

Give each database its own app and token on the service: each developer, staging and production. The package finds an invoice on the service by its model key (`invoice:42`), so two databases sharing a token would both claim `invoice:1`.

Everything else lives in `config/verifactu.php`:

| Key                | Default               | What it does                                                                 |
| ------------------ | --------------------- | ---------------------------------------------------------------------------- |
| `model`            | `App\Models\Invoice`  | The invoice model                                                            |
| `columns`          | `verifactu_*`         | The model's columns for the service's answer (below)                         |
| `exemption_reason` | `E1`                  | The reason `TaxLine::exempt()` uses when given none                          |
| `webhook_path`     | `verifactu/webhook`   | The path the service posts its webhooks to                                   |
| `queue`            | `null`                | The queue of the package's jobs; `null` for the default one                 |
| `retries`          | `2`                   | Retries of a direct call after no answer, a `429`, a `5xx`                   |
| `connect_timeout`  | `5`                   | Seconds to wait for a connection                                             |
| `timeout`          | `30`                  | Seconds to wait for the whole answer                                         |

The columns, each of which you may rename:

| Field              | Column                      | Holds                                                         |
| ------------------ | --------------------------- | ------------------------------------------------------------- |
| `uuid`             | `verifactu_uuid`            | The invoice's id on the service                               |
| `status`           | `verifactu_status`          | Its status at AEAT, cast to `Vlec\Verifactu\InvoiceStatus`    |
| `invoice_number`   | `verifactu_invoice_number`  | The number to print, such as `FACT-2026-00042`                |
| `number`           | `verifactu_number`          | The number within the series and year, such as `42`           |
| `issue_date`       | `verifactu_issue_date`      | The issue date, cast to a date unless the model casts it      |
| `verification_url` | `verifactu_url`             | AEAT's verification URL                                       |
| `qr_code`          | `qr_code`                   | The QR code, a base64 PNG without a `data:` prefix            |

Every column must exist before the first invoice is sent: the package stores the service's answer the moment it arrives.

## The invoice model

The model implements `VerifactuInvoice`, uses `IssuesVerifactuInvoices`, and describes the sale in `toVerifactu()`. Amounts are whole cents, never floats.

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
            ->lines([TaxLine::vat($this->subtotal_cents, rate: 21)]);
    }
}
```

### Tax lines

A line subject to VAT takes its base in cents and the rate in percent, as an `int` or a numeric string:

```php
TaxLine::vat(10000, rate: 21);
```

An exempt line takes its base and, optionally, the reason. Without one it uses `config('verifactu.exemption_reason')`, `E1` (article 20 of the VAT law: education, health…):

```php
use Vlec\Verifactu\ExemptionReason;

TaxLine::exempt(30000);
TaxLine::exempt(20000, ExemptionReason::Exports);
```

The reasons are `InternalOperations` (`E1`), `Exports` (`E2`), `ExportLikeOperations` (`E3`), `CustomsAndTaxWarehouses` (`E4`), `IntraEuSupplies` (`E5`) and `Other` (`E6`).

An invoice may mix VAT and exempt lines. An order with an exempt course and a book at 21% VAT, either of which may be zero:

```php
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
```

`lines()` takes an array or a collection. `reject()` drops a line whose amount is zero, so an order with only a course or only a book sends one line. Cast the cent columns to `integer`, so a `0` read from the database or a request is the integer `0`.

Pass your own items as they are: lines with the same VAT rate, or the same exemption reason, become one line with their bases added up. The tax is worked out once per grouped line, rounded half away from zero to the cent (-52.5 cents is -53). The service takes 1 to 12 grouped lines.

`taxLines()` and `totalCents()` give back exactly what AEAT receives, to print on the invoice. `taxLines()` is a collection of the grouped `TaxLine`s:

```php
$data = $invoice->toVerifactu();

foreach ($data->taxLines() as $line) {
    $line->baseCents;
    $line->rate;            // a BcMath\Number, or null for an exempt line
    $line->exemptionReason; // an ExemptionReason, or null
    $line->taxCents();
}

$data->totalCents();
```

### The recipient

A Spanish customer goes by their tax ID (NIF) and the name AEAT knows. A foreign one goes by a document:

```php
use Vlec\Verifactu\ForeignIdType;

Recipient::spanish('A15022510', 'Acme S.L.');
Recipient::foreign('Jean Dupont', 'FR', ForeignIdType::EuVatNumber, 'FR40303265045');
```

The document types are `EuVatNumber`, `Passport`, `NationalId`, `ResidenceCertificate`, `OtherDocument` and `NotRegistered`.

### Other kinds of invoice

```php
// A simplified invoice (F2): no recipient.
InvoiceData::make('Coffee')->simplified()->lines([TaxLine::vat(150, rate: 10)]);

// A full invoice (F3) that replaces simplified invoices already issued.
InvoiceData::make('Order 7, with your details')
    ->to(Recipient::spanish('A15022510', 'Acme S.L.'))
    ->lines([TaxLine::vat(20000, rate: 21)])
    ->replacing($simplifiedInvoice);

// A corrective invoice for the difference: R1, or R5 when the original is simplified.
InvoiceData::make('Refund of 10.00 on order 42')
    ->to(Recipient::spanish('A15022510', 'Acme S.L.'))
    ->lines([TaxLine::vat(-1000, rate: 21)])
    ->correcting($original);

// A corrective invoice to the right customer: R4, by replacement, with the original's description and lines.
InvoiceData::correctingCustomer($original, Recipient::spanish('A15022510', 'Acme S.L.'));
```

A corrective invoice is a new invoice: a new row of your invoice model whose `toVerifactu()` calls `correcting()` or `correctingCustomer()`. For the difference, its lines are the change, negative to lower the original. To the right customer, it repeats the original's lines and total; [Fix a customer AEAT refused](#fix-a-customer-aeat-refused) shows when. A corrective invoice to the right customer waits for AEAT's answer on the original: send it after the original's `InvoiceAccepted`, `InvoiceAcceptedWithErrors` or `InvoiceRejected` event. Sent before, it fires `InvoiceNotIssued` with `invoice_awaiting_aeat`; send it again once that event has arrived.

`replacing()` and `correcting()` take your invoice models and refer to each by its full number and issue date, read from the columns of the `invoice_number` and `issue_date` fields (`verifactu_invoice_number` and `verifactu_issue_date` by default). So they also take an invoice your app issued from another system before the service, as long as its row holds its number (`OLD-2025-00118`) and date in those columns. Its `toVerifactu()` must still describe it, because `correcting()` reads from it whether the original was simplified (R5) or not (R1). Never send that row itself: it would be issued as a new invoice.

The package doesn't judge the invoice: the service does. It sends what `toVerifactu()` describes, and whatever the service refuses comes back with the service's error code: an invoice with no lines or more than 12 (`invalid_lines`), a recipient on a simplified invoice (`recipient_not_allowed`), a reference to an original not issued yet… Sent with `sendToVerifactu()`, that is `InvoiceNotIssued` with the code; from a direct call, a `VerifactuException`.

## Issuing invoices

```php
$invoice->sendToVerifactu();
```

The invoice is sent from a queued job once the database transaction around the call commits, so it carries everything the transaction saved. When the service answers, the job stores the number, date, QR code and verification URL in the model's columns, sets the status to `pending` and fires `InvoiceIssued`. AEAT's answer arrives later by webhook.

The job retries a service that is down or busy for up to 24 hours, with the same `Idempotency-Key`, so an invoice is never issued twice. Sending an invoice that is already on the service stores the invoice the service holds instead of issuing a second one. If the service refuses the invoice, the job fires `InvoiceNotIssued` with the service's error code and message.

Run the jobs on a real queue. On the `sync` queue a job can't wait to retry, so a failure is lost.

```php
$invoice->isOnVerifactu();   // issued on the service
$invoice->isNotOnVerifactu(); // not issued yet
$invoice->verifactu_status;  // InvoiceStatus::Pending, Accepted, AcceptedWithErrors, Rejected or Cancelled
$invoice->refreshFromVerifactu(); // reads the invoice from the service and stores it
```

To print the QR code in HTML:

```blade
<img src="data:image/png;base64,{{ $invoice->qr_code }}" alt="QR">
```

## Batches

```php
use Vlec\Verifactu\Facades\Verifactu;

Verifactu::sendBatch($invoices);
```

Sends the invoices as one batch from a queued job, after the transaction commits. Invoices already on the service, and an invoice passed twice, are left out. When the batch is done, each issued invoice is stored and fires `InvoiceIssued`, each one the service refused fires `InvoiceNotIssued` with its error code, and the batch fires `InvoiceBatchCompleted`.

The service judges each invoice on its own: one it refuses doesn't stop the others.

Don't change the invoices while their batch is being sent. If the first answer is lost and an invoice changed before the retry, the service refuses the retry, and every invoice of the batch fires `InvoiceNotIssued`. Sending them again stores the invoices the service did issue.

A batch whose completion webhook is missed, or arrives before the job has stored the batch, is applied by the next `verifactu:refresh-pending`.

## Fixing and cancelling

```php
$invoice->correctOnVerifactu('Spanish course, B2');
$invoice->cancelOnVerifactu();
```

`correctOnVerifactu()` sends AEAT a new record of the same invoice, which keeps its number, date and amounts. It fixes the description after a rejection or an acceptance with errors. Without a description it sends the same record again, after a technical rejection. Wrong amounts, a wrong rate or the wrong customer need a [corrective invoice](#other-kinds-of-invoice) instead.

`cancelOnVerifactu()` tells AEAT the invoice should never have been issued, such as a duplicate. Only an invoice issued through the service can be cancelled. A refunded sale is not cancelled: it needs a corrective invoice.

Both call the service at once, not from a queue, and store the status `pending`. AEAT's answer arrives by webhook. Call them after your database transaction commits: a call inside a transaction that rolls back would leave the service changed and your app not.

A refusal throws a `VerifactuException`. Branch on its `errorCode`, never on the message:

```php
use Vlec\Verifactu\Exceptions\VerifactuException;

try {
    $invoice->cancelOnVerifactu();
} catch (VerifactuException $exception) {
    // invoice_awaiting_aeat: AEAT has not answered for the last record yet; try again later.
    // invoice_cancelled: the invoice is cancelled already.
    return back()->withErrors(['invoice' => $exception->getMessage()]);
}
```

The exception carries `status`, `errorCode`, `errors` (the fields the service refused) and `retryAfter`. A service that doesn't answer throws too, after the configured retries, and the stored status stays as it was. The next webhook settles what happened, or call `$invoice->refreshFromVerifactu()`.

### Fix an invoice AEAT refused

AEAT rejects an invoice whose customer it doesn't know, or registers it with an error, such as a tax ID that isn't in its census. A correction can't change the customer, because the customer is printed on the invoice. Run this in your app's folder for each such invoice:

```bash
php artisan verifactu:fix-invoice FACT-2026-00001
```

It takes the invoice number as printed, its uuid on the service, or its model key. If more than one row of your invoice model has that number, such as rows from another system, it asks for the uuid instead. It reads the invoice from the service and shows its status at AEAT. When AEAT answered with an error, it also shows what the code means and the service's fix for it, from the service's [list of AEAT error codes](#calling-the-api-directly), and, when the fix is a correction, the `verifactu:correct` line. This is information only: the command stops for no status or error of its own, and the service decides whether it takes the corrective invoice or the cancellation. A cancellation it refuses is shown, and the command fails; a corrective invoice it refuses fires `InvoiceNotIssued`, as for any invoice. Then it asks whether the sale was real and the customer got the invoice:

- **Yes:** it asks for the right Spanish tax ID and name and corrects the customer in your app through your model's `correctCustomer()`, so the invoices made from now on go out right. Then it issues the corrective invoice your model's `correctiveInvoiceTo()` returns: an R4 by replacement, with the original's lines and total. Its corrected amounts are `0.00` after a rejection, since AEAT holds nothing of the original, or the original's own once AEAT accepted it, with or without errors. The service checks the customer as it does for any invoice; if it refuses them, `InvoiceNotIssued` fires with its error code, and you run the command again with the right customer.
- **No:** it cancels the invoice, after you confirm, and leaves the customer as it is. If there was a sale, [correct the customer](#fix-a-customer-for-the-next-invoices) and issue a new invoice to them.

The original keeps its number and the status AEAT gave it; nothing more is sent for it. AEAT's answer to the corrective invoice arrives by webhook, as for any invoice.

From a script or `Artisan::call()`, always pass `--no-interaction`: `--tax-id=A15022510 --name="Acme S.L." --no-interaction` corrects the customer and issues the corrective invoice, and `--cancel --no-interaction` cancels.

### Fix a customer for the next invoices

To correct a customer in your app without sending anything, name one of their invoices:

```bash
php artisan verifactu:fix-customer FACT-2026-00001
```

It takes the same number, uuid or key, shows the customer your app holds for that invoice, asks for the right Spanish tax ID and name, and calls your model's `correctCustomer()`. The invoice need not be on Verifactu. Invoices already on Verifactu stay as they were sent; to fix one of them, use `verifactu:fix-invoice`. Without a terminal, pass `--tax-id`, `--name` and `--no-interaction`.

### The customer hook

Both commands need your model to implement `CorrectsCustomers`. Only your app knows where its customers live and how it makes an invoice row:

```php
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Vlec\Verifactu\Contracts\CorrectsCustomers;
use Vlec\Verifactu\Contracts\VerifactuInvoice;
use Vlec\Verifactu\InvoiceData;
use Vlec\Verifactu\IssuesVerifactuInvoices;
use Vlec\Verifactu\Recipient;
use Vlec\Verifactu\TaxLine;

#[Fillable(['customer_id', 'subtotal_cents', 'corrects_customer_of_id'])]
class Invoice extends Model implements CorrectsCustomers, VerifactuInvoice
{
    use IssuesVerifactuInvoices;

    public function toVerifactu(): InvoiceData
    {
        $customer = Recipient::spanish($this->customer->tax_id, $this->customer->name);

        if ($this->correctsCustomerOf !== null) {
            return InvoiceData::correctingCustomer($this->correctsCustomerOf, $customer);
        }

        return InvoiceData::make("Order $this->id")
            ->to($customer)
            ->lines([TaxLine::vat($this->subtotal_cents, rate: 21)]);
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

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /**
     * @return BelongsTo<self, $this>
     */
    public function correctsCustomerOf(): BelongsTo
    {
        return $this->belongsTo(self::class, 'corrects_customer_of_id');
    }
}
```

`correctCustomer()` corrects the customer wherever your app keeps it. An app that copies the customer onto each invoice row corrects the rows not yet on Verifactu as well. `correctiveInvoiceTo()` returns the corrective invoice: a new row, saved and not sent. Find it by its link to the original, with `firstOrCreate()`, so that running the command again returns the same row and the sale never gets two corrective invoices; once that row is on the service, the command doesn't send it again. A model without `CorrectsCustomers` can still `verifactu:fix-invoice --cancel`.

## Events

| Event                        | Fires when                                                          | Carries                                  |
| ---------------------------- | ------------------------------------------------------------------- | ---------------------------------------- |
| `InvoiceIssued`              | The service issued the invoice and its columns are stored           | `invoice`                                |
| `InvoiceNotIssued`           | The service refused the invoice, or never answered in 24 hours      | `invoice`, `errorCode`, `message`        |
| `InvoiceAccepted`            | AEAT accepted it                                                    | `invoice`                                |
| `InvoiceAcceptedWithErrors`  | AEAT registered it with errors: it counts, but needs a fix          | `invoice`, `errorCode`, `errorMessage`   |
| `InvoiceRejected`            | AEAT rejected it: fix it, or issue it again                         | `invoice`, `errorCode`, `errorMessage`   |
| `InvoiceCancelled`           | AEAT registered its cancellation                                    | `invoice`                                |
| `InvoiceBatchCompleted`      | A batch is done and each of its invoices was stored                 | `batch`, `total`, `succeeded`, `failed`  |

They live in `Vlec\Verifactu\Events`. A status event fires only when the stored status changes. AEAT's error code and message (in Spanish) stay on the event, not in a column.

```php
use Illuminate\Support\Facades\Event;
use Vlec\Verifactu\Events\InvoiceIssued;
use Vlec\Verifactu\Events\InvoiceRejected;

Event::listen(InvoiceIssued::class, SendInvoicePdf::class);
Event::listen(InvoiceRejected::class, NotifyAccounts::class);
```

Make listeners queued (`ShouldQueue`), so one that fails doesn't stop the events after it, and safe to run twice:

- When an invoice sent again is already decided by AEAT, its status event (`InvoiceAccepted`…) fires before `InvoiceIssued`.
- If storing a batch's results fails halfway, the batch is applied again later, and its refused invoices fire `InvoiceNotIssued` a second time.
- If storing an issued invoice keeps failing for 24 hours (a missing column), `InvoiceNotIssued` fires for an invoice AEAT has. Running the migration before sending avoids it.

## Webhooks

The package registers `POST /verifactu/webhook` (`config('verifactu.webhook_path')`), named `verifactu.webhook`. Give its full URL to an administrator of the service, who sets it on your app's page. `verifactu:install` and `php artisan about` print it.

The route is outside the `web` group, so it needs no CSRF exemption. Each delivery's signature is checked against `VERIFACTU_WEBHOOK_SECRET`; a wrong or stale one gets `403`. For each invoice in the delivery, the package reads the invoice from the service and stores it, so the newest state always wins, whatever order deliveries arrive in. Invoices it doesn't know are skipped.

A webhook can be missed, such as while the app is down. Schedule the catch-up in `routes/console.php`:

```php
use Illuminate\Support\Facades\Schedule;

Schedule::command('verifactu:refresh-pending')->hourly();
```

## Tax-ID checks

Check a Spanish customer's tax ID and name with AEAT before issuing to them:

```php
use Vlec\Verifactu\TaxIdCheckResult;

$check = Verifactu::checkTaxId('A15022510', 'Acme S.L.');

$check->result;       // TaxIdCheckResult::Identified, Similar, NotIdentified, Deregistered, Revoked, NotProcessed or NotChecked
$check->officialName; // the name AEAT holds, when the result is Similar
```

In Test a well-formed tax ID always answers `NotChecked`: AEAT has no checker in pre-production, so invoices skip the check too.

Or validate a form with the `KnownToAeat` rule, naming the field that holds the customer's name:

```php
use Vlec\Verifactu\Rules\KnownToAeat;

$request->validate([
    'legal_name' => ['required', 'string', 'max:120'],
    'tax_id' => ['bail', 'required', 'string', new KnownToAeat(nameField: 'legal_name')],
]);
```

- It refuses a tax ID AEAT doesn't know under that name, or knows as deregistered or revoked, and one the service finds malformed.
- When AEAT holds a similar name, it fails on the name field, with the official name.
- When AEAT or the service can't answer, it passes: the invoice is checked again when it is issued. In Test, where AEAT checks nothing, it passes any well-formed tax ID. A refusal that isn't an outage, such as a refused token, passes too, and is reported.
- Put it last, after `bail`, so it calls the service only once the rest of the field is valid. Other fields' rules don't stop it.
- The name field is a top-level field, or a fixed dotted one (`customer.legal_name`). A wildcard (`customers.*.legal_name`) checks nothing.

Its messages go through Laravel's translator. For Spanish, add them to `lang/es.json`:

```json
{
    "AEAT does not accept this tax ID with this name.": "AEAT no acepta este NIF con este nombre.",
    "AEAT holds this tax ID as: :name": "AEAT tiene este NIF como: :name",
    "This is not a valid Spanish tax ID.": "Este NIF no es válido.",
    "AEAT does not take this name.": "AEAT no admite este nombre."
}
```

## Calling the API directly

The `Verifactu` facade has a method for each operation the package uses. They take the API's arrays, retry as the config says, and throw `VerifactuException`. An invoice or a batch comes back as the resource itself (`['uuid' => …, 'status' => …]`); `listInvoices()` and `listInvoiceBatchItems()` return the page, with `data` and `meta`; `checkTaxId()` returns a `TaxIdCheck`; `listAeatErrorCodes()` returns the service's answer, with `data` (each AEAT error code's `fix` and `meaning`) and `default_fix`, the fix for a code it doesn't list.

```php
Verifactu::createInvoice($body);
Verifactu::getInvoice($uuid);
Verifactu::listInvoices(['filter' => ['external_reference' => 'invoice:42']]);
Verifactu::correctInvoice($uuid, $body);
Verifactu::cancelInvoice($uuid);
Verifactu::createInvoiceBatch($body);
Verifactu::getInvoiceBatch($uuid);
Verifactu::listInvoiceBatchItems($uuid, page: 2);
Verifactu::checkTaxId($taxId, $name);
Verifactu::listAeatErrorCodes();
```

For the other endpoints, such as a month's AEAT XML, `Verifactu::http()` gives Laravel's HTTP client with the base URL, token, timeouts and retries set. It doesn't throw on its own:

```php
$submissions = Verifactu::http()
    ->get('exports/xml', ['year' => 2026, 'month' => 11])
    ->throw()
    ->json('data');
```

## Testing

`Verifactu::fake()` replaces the service with an in-memory one that answers as the service does: it numbers invoices in order within each issue year (`FACT-2026-00001`, `FACT-2026-00002`…, then `FACT-2027-00001`), completes batches at once, and refuses what the service refuses. Your tests run the package's real jobs, model methods and events, with no HTTP.

```php
use Illuminate\Support\Facades\Event;
use Vlec\Verifactu\Events\InvoiceAccepted;
use Vlec\Verifactu\Facades\Verifactu;
use Vlec\Verifactu\InvoiceStatus;

it('issues the invoice and stores AEAT\'s acceptance', function () {
    Event::fake([InvoiceAccepted::class]);
    Verifactu::fake();
    $invoice = Invoice::factory()->create();

    $invoice->sendToVerifactu();
    Verifactu::decide($invoice, InvoiceStatus::Accepted);

    Verifactu::assertIssued($invoice);
    Event::assertDispatched(InvoiceAccepted::class);
    expect($invoice->fresh()->verifactu_status)->toBe(InvoiceStatus::Accepted);
});
```

- The jobs must run inside the test, on the `sync` queue (the default in `phpunit.xml`), not with `Queue::fake()`. Call `Verifactu::fake()` before any catch-all `Http::fake()`.
- `decide($invoice, $status, errorCode: '1105', errorMessage: '…')` plays AEAT's answer, as a webhook would: `Accepted`, `AcceptedWithErrors` or `Rejected`, or `Cancelled` after `cancelOnVerifactu()`.
- A tax-ID check answers as the service does in the token's environment: `NotChecked` with a `vf_test_` token (the fake's own token, used when none is set), `Identified` with a `vf_prod_` one. Issuing is never refused with `recipient_not_identified`.
- `taxIdCheck(TaxIdCheckResult::NotIdentified)` sets the answer to every later tax-ID check (`Similar` takes the official name too). With `NotIdentified`, issuing to a Spanish tax ID is refused with `recipient_not_identified`, as the service does in Live. It works with any token, so your tests can try a refused customer without a Live token, although the service in Test never gives that answer.
- `listAeatErrorCodes()` answers the service's list as it was when this version of the package was released.
- Assertions: `assertIssued($invoice, ?fn (array $body): bool)`, `assertNothingIssued()`, `assertBatchSent()`, `assertCorrected($invoice)` and `assertCancelled($invoice)`.

```php
Verifactu::assertIssued($invoice, fn (array $body): bool => $body['total_amount'] === '300.00');
```

## Commands

| Command                                              | What it does                                                                                     |
| ---------------------------------------------------- | ------------------------------------------------------------------------------------------------ |
| `verifactu:install`                                  | The install wizard. Running it again adds no second set of keys or migration                     |
| `verifactu:status`                                   | Checks the connection and the token's environment, and counts the invoices by status             |
| `verifactu:refresh-pending`                          | Refreshes invoices `pending` for over an hour, and applies batches not applied yet. Schedule it hourly |
| `verifactu:correct {invoice} {--description=}`       | `correctOnVerifactu()` from the command line, by the invoice number as printed, its uuid on the service or its key. Without `--description` it asks for one; left empty, the record is sent again unchanged |
| `verifactu:fix-invoice {invoice} {--tax-id=} {--name=} {--cancel}` | [Fixes an invoice AEAT refused for its customer](#fix-an-invoice-aeat-refused), by its number, uuid or key: a corrective invoice to the right customer, or a cancellation |
| `verifactu:fix-customer {invoice} {--tax-id=} {--name=}` | [Corrects an invoice's customer in your app](#fix-a-customer-for-the-next-invoices), so the invoices made from now on go out right. Sends nothing |

`php artisan about` shows the service's URL, the environment, the invoice model and the webhook URL. It never shows the token or the secret.

## AI agents

The package ships a [Laravel Boost](https://laravel.com/docs/boost) guideline and a skill, `laravel-verifactu-development`, that teach your app's AI agent the invoice model, tax lines, references, events and fake. Install Boost and run its installer. When it asks which third-party AI guidelines and skills to install, pick `vlec/laravel-verifactu`:

```bash
composer require laravel/boost --dev
php artisan boost:install
```

After upgrading the package, refresh them:

```bash
php artisan boost:update
```

If Boost was installed before the package, `boost:update` finds the package and offers to add its guideline and skill. Run it yourself: from Composer's scripts it doesn't ask.

## Upgrading

Until `1.0.0`, a minor version (`0.3` → `0.4`) may change the public API: require `^0.4` and read the [changelog](CHANGELOG.md) before moving up. When a release adds a migration or a config key, its changelog entry says how to add it. Don't publish `verifactu-migrations` again: publishing renames the migration to the time it runs, so it would add a second copy of the batches table.

### From 0.3 to 0.4

0.4 adds no migration and no config key.

1. **Require the package:**

    ```bash
    composer require vlec/laravel-verifactu:^0.4
    ```

2. **`verifactu:fix-customer` is now `verifactu:fix-invoice`**, with the same options. A script or schedule that runs `verifactu:fix-customer` to issue a corrective invoice or cancel must use the new name: `verifactu:fix-customer` now only [corrects the customer in your app](#fix-a-customer-for-the-next-invoices), and has no `--cancel`.
3. **`CorrectsCustomers` has two methods.** 0.3's `correctCustomer()` corrected the customer and returned the corrective invoice. Split it: `correctCustomer(string $taxId, string $name): void` corrects the customer, and `correctiveInvoiceTo(string $taxId, string $name)` returns the corrective invoice (see [The customer hook](#the-customer-hook)).
4. **All three commands take the invoice number as printed** (`FACT-2026-00001`), as well as the uuid and the model key.
5. **Refresh the AI agent's guideline and skill** with `php artisan boost:update`, if you use [Laravel Boost](#ai-agents).

### From 0.2 to 0.3

0.3 adds no migration and no config key, and changes no method you already call. `InvoiceType` has a new case, `CorrectiveOther` (R4): a `match` on it without a `default` needs an arm for it.

1. **Require the package:**

    ```bash
    composer require vlec/laravel-verifactu:^0.3
    ```

2. **To fix customers with `verifactu:fix-customer`** (`verifactu:fix-invoice` since 0.4), implement `CorrectsCustomers` on your invoice model (see [The customer hook](#the-customer-hook)). Its corrective invoices need a column that links them to the original, in a migration of your own. Without it, the command can still cancel.
3. **`verifactu:correct` asks for the description** when you run it without `--description`. Leave the answer empty to send the record again unchanged, as before. A script that runs it without a terminal, or with `--no-interaction`, isn't asked.
4. **Refresh the AI agent's guideline and skill** with `php artisan boost:update`, if you use [Laravel Boost](#ai-agents).

### From 0.1 to 0.2

0.2 adds no migration and no config key.

1. **Let the queue run dry first.** A job queued under 0.1 carries no backoff, and its retries keep it. After the upgrade, it would retry a failing service at once, again and again, for up to 24 hours. So before you deploy 0.2:
    - Stop sending invoices, and pause the scheduled `verifactu:refresh-pending`. Webhooks still queue `RefreshInvoice` and `ApplyInvoiceBatch`, so keep the gap short.
    - Let your workers finish the package's jobs (`IssueInvoice`, `SendInvoiceBatch`, `RefreshInvoice`, `ApplyInvoiceBatch`), including the ones released to wait for a retry. Do it before `php artisan down`: in maintenance mode, workers take no jobs unless they run with `--force`.
    - Retry or delete the package's failed jobs before the upgrade. A 0.1 job retried with `queue:retry` afterwards keeps its old payload.
2. **Laravel 13.43 or later.** Upgrade Laravel, then require the package:

    ```bash
    composer require vlec/laravel-verifactu:^0.2
    ```

3. **`taxLines()` returns a collection** of `TaxLine`, not an array. `foreach` and `count()` work as before. Where you used an array function on it, use the collection's own method, such as `->sum(...)` or `->first()`, or `->all()` for the array. Check emptiness with `->isEmpty()`: `=== []` and `empty()` are now always false.
4. **The jobs retry through Laravel's `$backoff`.** The jobs' `$releaseDelays` property is gone. They wait 10, 30, 60, then 300 seconds, as before, from Laravel's `$backoff` property. A `Retry-After` from the service still wins.
5. **Corrective and replacing invoices refer to the original by its full number.** `correcting()` and `replacing()` send the original's `invoice_number` with its `issue_date`, never its `number`, so they also take an invoice from another system (see [Other kinds of invoice](#other-kinds-of-invoice)). Nothing changes for an invoice issued through the service. A test that checks the reference in the request body should expect `invoice_number`.
6. **Refresh the AI agent's guideline and skill** with `php artisan boost:update`, if you use [Laravel Boost](#ai-agents).

## License

The MIT License (MIT). Please see [License File](LICENSE.md) for more information.
