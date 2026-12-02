<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Vlec\Verifactu\Tests\Fixtures\App\Models\InvoiceWithoutCustomerFix;
use Workbench\App\Models\Invoice;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Http::fake();
});

it('corrects the customer of an invoice found by its number, and sends nothing', function (): void {
    $issued = Invoice::factory()->issued('1')->create(['customer_tax_id' => '00000000T', 'customer_name' => 'Wrong name']);
    $next = Invoice::factory()->create(['customer_tax_id' => '00000000T', 'customer_name' => 'Wrong name']);

    $this->artisan('verifactu:fix-customer', ['invoice' => 'FACT-2026-00001'])
        ->expectsOutputToContain('Wrong name (00000000T)')
        ->expectsQuestion('The customer\'s Spanish tax ID (NIF)', 'A15022510')
        ->expectsQuestion('The customer\'s name, as AEAT knows it', 'Acme S.L.')
        ->expectsOutputToContain('Corrected the customer of FACT-2026-00001 to Acme S.L. (A15022510). Invoices made from now on go out to them.')
        ->expectsOutputToContain('php artisan verifactu:fix-invoice FACT-2026-00001')
        ->assertSuccessful();

    expect($next->fresh())->customer_tax_id->toBe('A15022510')->customer_name->toBe('Acme S.L.')
        ->and($issued->fresh())->customer_tax_id->toBe('00000000T');
    Http::assertNothingSent();
});

it('corrects the customer of an invoice not on Verifactu, by its key, without a question', function (): void {
    $invoice = Invoice::factory()->create(['customer_tax_id' => '00000000T', 'customer_name' => 'Wrong name']);

    $this->artisan('verifactu:fix-customer', ['invoice' => $invoice->id, '--tax-id' => 'A15022510', '--name' => 'Acme S.L.', '--no-interaction' => true])
        ->doesntExpectOutputToContain('verifactu:fix-invoice')
        ->assertSuccessful();

    expect($invoice->fresh())->customer_tax_id->toBe('A15022510')->customer_name->toBe('Acme S.L.');
    Http::assertNothingSent();
});

it('fails without interaction unless it has both the tax ID and the name', function (): void {
    $invoice = Invoice::factory()->create(['customer_tax_id' => '00000000T']);

    $this->artisan('verifactu:fix-customer', ['invoice' => $invoice->id, '--tax-id' => 'A15022510', '--no-interaction' => true])
        ->expectsOutputToContain('Without interaction, give both --tax-id and --name.')
        ->assertFailed();

    expect($invoice->fresh()->customer_tax_id)->toBe('00000000T');
});

it('needs the hook to correct the customer', function (): void {
    $invoice = Invoice::factory()->create(['customer_tax_id' => '00000000T']);
    config(['verifactu.model' => InvoiceWithoutCustomerFix::class]);

    $this->artisan('verifactu:fix-customer', ['invoice' => $invoice->id])
        ->expectsOutputToContain('Implement Vlec\Verifactu\Contracts\CorrectsCustomers on '.InvoiceWithoutCustomerFix::class.' to correct a customer.')
        ->assertFailed();

    expect($invoice->fresh()->customer_tax_id)->toBe('00000000T');
});

it('fails for :dataset', function (string $id, string $message): void {
    Invoice::factory()->issued('1')->create();
    Invoice::factory()->create(['number' => 'FACT-2026-00001']);

    $this->artisan('verifactu:fix-customer', ['invoice' => $id])
        ->expectsOutputToContain($message)
        ->assertFailed();
})->with([
    'a number two invoices have' => ['FACT-2026-00001', 'More than one invoice has the number FACT-2026-00001. Run the command with its uuid on the service instead.'],
    'an id no invoice has' => ['FACT-2026-09999', 'There is no invoice with that number, uuid or key.'],
]);
