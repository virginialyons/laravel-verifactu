<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Vlec\Verifactu\Events\InvoiceNotIssued;
use Vlec\Verifactu\Facades\Verifactu;
use Vlec\Verifactu\InvoiceStatus;
use Vlec\Verifactu\TaxIdCheckResult;
use Vlec\Verifactu\Tests\Fixtures\App\Models\InvoiceWithoutCustomerFix;
use Workbench\App\Models\Invoice;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->travelTo('2026-11-19 10:00:00');
});

/**
 * An invoice to a wrong customer, issued on the fake Verifactu, that AEAT
 * answered with the given status and error.
 */
function invoiceAnsweredWith(?string $errorCode = '1239', InvoiceStatus $status = InvoiceStatus::Rejected): Invoice
{
    Verifactu::fake();
    $invoice = Invoice::factory()->create(['customer_tax_id' => '00000000T', 'customer_name' => 'Wrong name']);
    $invoice->sendToVerifactu();
    Verifactu::decide($invoice, $status, errorCode: $errorCode);

    return $invoice->fresh();
}

/**
 * The corrective invoices to the right customer the app holds.
 *
 * @return Collection<int, Invoice>
 */
function correctiveInvoices(): Collection
{
    return Invoice::query()->where('corrects_customer', true)->get();
}

const SaleWasReal = 'Was the sale real, and did the customer get this invoice?';
const TaxIdQuestion = 'The customer\'s Spanish tax ID (NIF)';
const NameQuestion = 'The customer\'s name, as AEAT knows it';

it('corrects the customer and issues the corrective invoice when the sale was real', function (): void {
    $invoice = invoiceAnsweredWith('1239');

    $this->artisan('verifactu:fix-invoice', ['invoice' => $invoice->verifactu_uuid])
        ->expectsOutputToContain('Wrong name (00000000T)')
        ->expectsConfirmation(SaleWasReal, 'yes')
        ->expectsQuestion(TaxIdQuestion, 'A15022510')
        ->expectsQuestion(NameQuestion, 'Acme S.L.')
        ->expectsOutputToContain('Corrected the customer to Acme S.L. (A15022510)')
        ->expectsOutputToContain('AEAT\'s answer arrives by webhook')
        ->assertSuccessful();

    $corrective = correctiveInvoices()->sole();
    expect($corrective)
        ->corrects_id->toBe($invoice->id)
        ->customer_tax_id->toBe('A15022510')
        ->customer_name->toBe('Acme S.L.')
        ->isOnVerifactu()->toBeTrue();
    Verifactu::assertIssued($corrective, fn (array $body): bool => $body['invoice_type'] === 'R4'
        && $body['recipient'] === ['tax_id' => 'A15022510', 'name' => 'Acme S.L.']
        && $body['total_amount'] === $invoice->toVerifactuRequest()['total_amount']
        && $body['correction'] === [
            'method' => 'replacement',
            'corrected_tax_base' => '0.00',
            'corrected_tax_amount' => '0.00',
            'corrected_invoices' => [['invoice_number' => 'FACT-2026-00001', 'issue_date' => '2026-11-19']],
        ]);
});

it('finds the invoice by its number, and corrects the customer on the invoices made from now on', function (): void {
    $invoice = invoiceAnsweredWith('1239');
    $next = Invoice::factory()->create(['customer_tax_id' => '00000000T', 'customer_name' => 'Wrong name']);

    $this->artisan('verifactu:fix-invoice', ['invoice' => 'FACT-2026-00001', '--tax-id' => 'A15022510', '--name' => 'Acme S.L.', '--no-interaction' => true])
        ->assertSuccessful();

    Verifactu::assertIssued(correctiveInvoices()->sole(), fn (array $body): bool => $body['invoice_type'] === 'R4');
    expect($next->fresh())->customer_tax_id->toBe('A15022510')->customer_name->toBe('Acme S.L.')
        ->and($invoice->fresh())->customer_tax_id->toBe('00000000T')->customer_name->toBe('Wrong name');
});

it('asks for the uuid when more than one invoice has the number, and changes nothing', function (): void {
    $invoice = invoiceAnsweredWith('1239');
    Invoice::factory()->create(['number' => 'FACT-2026-00001']);

    $this->artisan('verifactu:fix-invoice', ['invoice' => 'FACT-2026-00001', '--cancel' => true, '--no-interaction' => true])
        ->expectsOutputToContain('More than one invoice has the number FACT-2026-00001. Run the command with its uuid on the service instead.')
        ->assertFailed();

    expect($invoice->fresh()->aeat_status)->toBe(InvoiceStatus::Rejected);
});

it('sends the customer as typed, passes on the service\'s refusal of it, and sends the right one on the next run', function (): void {
    Event::fake([InvoiceNotIssued::class]);
    $invoice = invoiceAnsweredWith('1239');
    Verifactu::taxIdCheck(TaxIdCheckResult::NotIdentified);

    $this->artisan('verifactu:fix-invoice', ['invoice' => $invoice->id, '--tax-id' => '00000000T', '--name' => 'Still wrong', '--no-interaction' => true]);

    Event::assertDispatched(fn (InvoiceNotIssued $event): bool => $event->invoice->is(correctiveInvoices()->sole())
        && $event->errorCode === 'recipient_not_identified');

    Verifactu::taxIdCheck(TaxIdCheckResult::Identified);
    $this->artisan('verifactu:fix-invoice', ['invoice' => $invoice->id, '--tax-id' => 'A15022510', '--name' => 'Acme S.L.', '--no-interaction' => true])
        ->assertSuccessful();

    expect(correctiveInvoices()->sole())->customer_tax_id->toBe('A15022510')->isOnVerifactu()->toBeTrue();
});

it('passes on the service\'s wait for AEAT\'s answer on the original, and sends the corrective invoice after it', function (): void {
    Event::fake([InvoiceNotIssued::class]);
    Verifactu::fake();
    $invoice = Invoice::factory()->create(['customer_tax_id' => '00000000T', 'customer_name' => 'Wrong name']);
    $invoice->sendToVerifactu();
    $options = ['invoice' => $invoice->id, '--tax-id' => 'A15022510', '--name' => 'Acme S.L.', '--no-interaction' => true];

    $this->artisan('verifactu:fix-invoice', $options);

    Event::assertDispatched(fn (InvoiceNotIssued $event): bool => $event->errorCode === 'invoice_awaiting_aeat');

    Verifactu::decide($invoice, InvoiceStatus::Rejected, errorCode: '1239');
    $this->artisan('verifactu:fix-invoice', $options)->assertSuccessful();

    Verifactu::assertIssued(correctiveInvoices()->sole(), fn (array $body): bool => $body['correction']['corrected_tax_base'] === '0.00');
});

it('corrects the amounts AEAT holds after it accepted the invoice with the customer\'s error', function (): void {
    $invoice = invoiceAnsweredWith('2001', InvoiceStatus::AcceptedWithErrors);

    $this->artisan('verifactu:fix-invoice', ['invoice' => $invoice->verifactu_uuid, '--tax-id' => 'A15022510', '--name' => 'Acme S.L.', '--no-interaction' => true])
        ->assertSuccessful();

    // The factory's 300.00 exempt and 20.00 at 21%.
    Verifactu::assertIssued(correctiveInvoices()->sole(), fn (array $body): bool => $body['correction']['corrected_tax_base'] === '320.00'
        && $body['correction']['corrected_tax_amount'] === '4.20');
});

it('cancels the invoice when it never reached a real customer, and leaves the customer as it is', function (): void {
    $invoice = invoiceAnsweredWith('1239');
    $next = Invoice::factory()->create(['customer_tax_id' => '00000000T', 'customer_name' => 'Wrong name']);

    $this->artisan('verifactu:fix-invoice', ['invoice' => $invoice->verifactu_uuid])
        ->expectsConfirmation(SaleWasReal, 'no')
        ->expectsConfirmation('Cancel FACT-2026-00001 at AEAT? This can\'t be undone.', 'yes')
        ->expectsOutputToContain('Cancelled FACT-2026-00001')
        ->expectsOutputToContain('If there was a sale, correct the customer with php artisan verifactu:fix-customer FACT-2026-00001, then issue a new invoice')
        ->assertSuccessful();

    Verifactu::assertCancelled($invoice);
    expect(correctiveInvoices())->toBeEmpty()
        ->and($next->fresh())->customer_tax_id->toBe('00000000T')->customer_name->toBe('Wrong name');
});

it('sends nothing when the cancellation is not confirmed', function (): void {
    $invoice = invoiceAnsweredWith('1239');

    $this->artisan('verifactu:fix-invoice', ['invoice' => $invoice->verifactu_uuid])
        ->expectsConfirmation(SaleWasReal, 'no')
        ->expectsConfirmation('Cancel FACT-2026-00001 at AEAT? This can\'t be undone.', 'no')
        ->expectsOutputToContain('Nothing was sent.')
        ->assertFailed();

    expect($invoice->fresh()->aeat_status)->toBe(InvoiceStatus::Rejected);
});

it('shows AEAT\'s error with the service\'s meaning and fix, then goes on: :dataset', function (string $errorCode, array $shown, array $hidden): void {
    $invoice = invoiceAnsweredWith($errorCode);

    $command = $this->artisan('verifactu:fix-invoice', ['invoice' => $invoice->verifactu_uuid, '--cancel' => true, '--no-interaction' => true]);

    foreach ($shown as $text) {
        $command->expectsOutputToContain($text);
    }

    foreach ($hidden as $text) {
        $command->doesntExpectOutputToContain($text);
    }

    $command->assertSuccessful()->run();

    Verifactu::assertCancelled($invoice);
})->with([
    'a corrective invoice' => ['1239', ['rejected', '1239: The customer\'s tax ID isn\'t in AEAT\'s census', 'corrective_invoice'], []],
    'a new invoice' => ['3000', ['3000: AEAT holds another record', 'new_invoice'], []],
    'a code the service does not list' => ['1100', ['1100', 'correction'], ['1100:']],
    'a code the service gives no fix for' => ['2004', ['2004: '], ['The service\'s fix']],
]);

it('points to verifactu:correct for an error a correction fixes, and still issues the corrective invoice', function (): void {
    $invoice = invoiceAnsweredWith('1100');

    $this->artisan('verifactu:fix-invoice', ['invoice' => $invoice->id, '--tax-id' => 'A15022510', '--name' => 'Acme S.L.', '--no-interaction' => true])
        ->expectsOutputToContain('php artisan verifactu:correct FACT-2026-00001')
        ->assertSuccessful();

    Verifactu::assertIssued(correctiveInvoices()->sole(), fn (array $body): bool => $body['invoice_type'] === 'R4');
});

it('goes on for an invoice AEAT accepted, with no error to show', function (): void {
    $invoice = invoiceAnsweredWith(null, InvoiceStatus::Accepted);

    $this->artisan('verifactu:fix-invoice', ['invoice' => $invoice->verifactu_uuid])
        ->expectsOutputToContain('accepted')
        ->doesntExpectOutputToContain('AEAT\'s error')
        ->expectsConfirmation(SaleWasReal, 'yes')
        ->expectsQuestion(TaxIdQuestion, 'A15022510')
        ->expectsQuestion(NameQuestion, 'Acme S.L.')
        ->assertSuccessful();

    Verifactu::assertIssued(correctiveInvoices()->sole(), fn (array $body): bool => $body['invoice_type'] === 'R4');
});

it('shows the service\'s refusal to cancel an invoice AEAT has not answered for yet', function (): void {
    Verifactu::fake();
    $invoice = Invoice::factory()->create();
    $invoice->sendToVerifactu();

    $this->artisan('verifactu:fix-invoice', ['invoice' => $invoice->fresh()->verifactu_uuid, '--cancel' => true, '--no-interaction' => true])
        ->expectsOutputToContain('AEAT has not answered for the invoice\'s last record yet.')
        ->assertFailed();

    expect($invoice->fresh()->aeat_status)->toBe(InvoiceStatus::Pending);
});

it('fails for :dataset', function (Closure $id, string $message): void {
    Verifactu::fake();

    $this->artisan('verifactu:fix-invoice', ['invoice' => $id()])
        ->expectsOutputToContain($message)
        ->assertFailed();
})->with([
    'an invoice not on Verifactu' => [fn (): int => Invoice::factory()->create()->id, 'The invoice is not on Verifactu yet'],
    'an id no invoice has' => [fn (): string => '01a23389-195a-77ce-8bb3-5091e434d749', 'There is no invoice with that number, uuid or key.'],
]);

it('fails with what to set when the token is missing', function (): void {
    config(['verifactu.token' => null]);
    $invoice = Invoice::factory()->issued()->create();

    $this->artisan('verifactu:fix-invoice', ['invoice' => $invoice->id, '--cancel' => true, '--no-interaction' => true])
        ->expectsOutputToContain('Set VERIFACTU_TOKEN')
        ->assertFailed();
});

it('cancels without a question with --cancel and --no-interaction', function (): void {
    $invoice = invoiceAnsweredWith('1239');

    $this->artisan('verifactu:fix-invoice', ['invoice' => $invoice->id, '--cancel' => true, '--no-interaction' => true])
        ->assertSuccessful();

    Verifactu::assertCancelled($invoice);
});

it('fails without interaction when it is not told what to do: :dataset', function (array $options, string $message): void {
    $invoice = invoiceAnsweredWith('1239');

    $this->artisan('verifactu:fix-invoice', ['invoice' => $invoice->id, '--no-interaction' => true, ...$options])
        ->expectsOutputToContain($message)
        ->assertFailed();

    expect(correctiveInvoices())->toBeEmpty()
        ->and($invoice->fresh()->aeat_status)->toBe(InvoiceStatus::Rejected);
})->with([
    'no option' => [[], 'Without interaction, give --tax-id and --name to correct the customer, or --cancel to cancel the invoice.'],
    'only the tax ID' => [['--tax-id' => 'A15022510'], 'Without interaction, give both --tax-id and --name.'],
]);

it('refuses both a customer and --cancel before it asks the service anything', function (): void {
    Http::fake();
    $invoice = Invoice::factory()->issued()->create();

    $this->artisan('verifactu:fix-invoice', ['invoice' => $invoice->id, '--tax-id' => 'A15022510', '--name' => 'Acme S.L.', '--cancel' => true])
        ->expectsOutputToContain('Choose one')
        ->assertFailed();

    Http::assertNothingSent();
});

it('works out the amounts from the status the service holds, not the one the app stored', function (): void {
    $invoice = invoiceAnsweredWith(null, InvoiceStatus::Accepted);
    $invoice->update(['aeat_status' => InvoiceStatus::Rejected]);

    $this->artisan('verifactu:fix-invoice', ['invoice' => $invoice->id, '--tax-id' => 'A15022510', '--name' => 'Acme S.L.', '--no-interaction' => true])
        ->assertSuccessful();

    Verifactu::assertIssued(correctiveInvoices()->sole(), fn (array $body): bool => $body['correction']['corrected_tax_base'] === '320.00');
});

it('issues one corrective invoice when it runs twice', function (): void {
    $invoice = invoiceAnsweredWith('1239');
    $options = ['invoice' => $invoice->id, '--tax-id' => 'A15022510', '--name' => 'Acme S.L.', '--no-interaction' => true];

    $this->artisan('verifactu:fix-invoice', $options)->assertSuccessful();
    $this->artisan('verifactu:fix-invoice', $options)
        ->expectsOutputToContain('The corrective invoice (R4) of FACT-2026-00001 was already sent.')
        ->assertSuccessful();

    expect(correctiveInvoices())->toHaveCount(1)
        ->and(Verifactu::listInvoices(['filter' => ['invoice_type' => 'R4']])['data'])->toHaveCount(1);
});

it('needs the hook to correct the customer, and still cancels without it', function (): void {
    $invoice = invoiceAnsweredWith('1239');
    config(['verifactu.model' => InvoiceWithoutCustomerFix::class]);

    $this->artisan('verifactu:fix-invoice', ['invoice' => $invoice->id])
        ->expectsConfirmation(SaleWasReal, 'yes')
        ->expectsOutputToContain('Implement Vlec\Verifactu\Contracts\CorrectsCustomers on '.InvoiceWithoutCustomerFix::class)
        ->assertFailed();

    expect($invoice->fresh()->aeat_status)->toBe(InvoiceStatus::Rejected);

    $this->artisan('verifactu:fix-invoice', ['invoice' => $invoice->id, '--cancel' => true])->assertSuccessful();

    Verifactu::assertCancelled($invoice);
});

it('reads the fix from the service\'s list', function (): void {
    Http::fake(['verifactu.test/api/v1/aeat-error-codes' => Http::response([
        'data' => [['code' => '1100', 'fix' => 'corrective_invoice', 'meaning' => 'A value is wrong.']],
        'default_fix' => 'correction',
    ])]);
    $invoice = invoiceAnsweredWith('1100');

    $this->artisan('verifactu:fix-invoice', ['invoice' => $invoice->id, '--tax-id' => 'A15022510', '--name' => 'Acme S.L.', '--no-interaction' => true])
        ->expectsOutputToContain('1100: A value is wrong.')
        ->doesntExpectOutputToContain('verifactu:correct')
        ->assertSuccessful();

    expect(correctiveInvoices())->toHaveCount(1);
});
