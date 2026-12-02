<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Vlec\Verifactu\InvoiceStatus;
use Workbench\App\Models\Invoice;

uses(RefreshDatabase::class);

it('sends a new record with the new description', function (): void {
    $invoice = Invoice::factory()->issued()->create(['verifactu_uuid' => 'uuid-1', 'aeat_status' => 'accepted_with_errors']);
    Http::fake(['verifactu.test/api/v1/invoices/uuid-1/corrections' => Http::response(['data' => serviceInvoice(['status' => 'pending'])], 201)]);

    $this->artisan('verifactu:correct', ['invoice' => $invoice->id, '--description' => 'Spanish course, B2'])
        ->expectsOutputToContain('The invoice has a new record, pending at AEAT.')
        ->assertSuccessful();

    Http::assertSent(fn (Request $request): bool => $request->data() === [...$invoice->toVerifactuRequest(), 'description' => 'Spanish course, B2']);
    expect($invoice->fresh()->aeat_status)->toBe(InvoiceStatus::Pending);
});

it('resends the record unchanged without a description: :dataset', function (array $options): void {
    $invoice = Invoice::factory()->issued()->create(['verifactu_uuid' => 'uuid-1', 'aeat_status' => 'rejected']);
    Http::fake(['verifactu.test/api/v1/invoices/uuid-1/corrections' => Http::response(['data' => serviceInvoice()], 201)]);

    $this->artisan('verifactu:correct', ['invoice' => $invoice->id, ...$options])->assertSuccessful();

    Http::assertSent(fn (Request $request): bool => $request->data() === $invoice->toVerifactuRequest());
})->with([
    'an empty option' => [['--description' => '']],
    'no option, without interaction' => [['--no-interaction' => true]],
]);

it('asks for the description without the option, and sends the answer', function (): void {
    $invoice = Invoice::factory()->issued()->create(['verifactu_uuid' => 'uuid-1', 'aeat_status' => 'accepted_with_errors']);
    Http::fake(['verifactu.test/api/v1/invoices/uuid-1/corrections' => Http::response(['data' => serviceInvoice()], 201)]);

    $this->artisan('verifactu:correct', ['invoice' => $invoice->id])
        ->expectsQuestion('The record\'s new description', 'Spanish course, B2')
        ->assertSuccessful();

    Http::assertSent(fn (Request $request): bool => $request->data() === [...$invoice->toVerifactuRequest(), 'description' => 'Spanish course, B2']);
});

it('resends the record unchanged when the description is left empty', function (): void {
    $invoice = Invoice::factory()->issued()->create(['verifactu_uuid' => 'uuid-1', 'aeat_status' => 'rejected']);
    Http::fake(['verifactu.test/api/v1/invoices/uuid-1/corrections' => Http::response(['data' => serviceInvoice()], 201)]);

    $this->artisan('verifactu:correct', ['invoice' => $invoice->id])
        ->expectsQuestion('The record\'s new description', '')
        ->assertSuccessful();

    Http::assertSent(fn (Request $request): bool => $request->data() === $invoice->toVerifactuRequest());
});

it('finds the invoice by its uuid on the service', function (): void {
    $uuid = '01a23389-195a-77ce-8bb3-5091e434d749';
    // Another invoice's key is never mistaken for it.
    Invoice::factory()->create();
    $invoice = Invoice::factory()->issued()->create(['verifactu_uuid' => $uuid, 'aeat_status' => 'rejected']);
    Http::fake(["verifactu.test/api/v1/invoices/$uuid/corrections" => Http::response(['data' => serviceInvoice()], 201)]);

    $this->artisan('verifactu:correct', ['invoice' => $uuid, '--description' => ''])->assertSuccessful();

    Http::assertSent(fn (Request $request): bool => $request->data() === $invoice->toVerifactuRequest());
});

it('finds the invoice by its number as printed', function (): void {
    // Another invoice's key and uuid are never mistaken for it.
    Invoice::factory()->issued('41')->create();
    $invoice = Invoice::factory()->issued('1')->create(['verifactu_uuid' => 'uuid-1', 'aeat_status' => 'rejected']);
    Http::fake(['verifactu.test/api/v1/invoices/uuid-1/corrections' => Http::response(['data' => serviceInvoice()], 201)]);

    $this->artisan('verifactu:correct', ['invoice' => 'FACT-2026-00001', '--description' => ''])->assertSuccessful();

    Http::assertSent(fn (Request $request): bool => $request->data() === $invoice->toVerifactuRequest());
});

it('asks for the uuid when more than one invoice has the number', function (): void {
    Invoice::factory()->issued('1')->create();
    // A row from another system, with the same number and not on Verifactu.
    Invoice::factory()->create(['number' => 'FACT-2026-00001']);
    Http::fake();

    $this->artisan('verifactu:correct', ['invoice' => 'FACT-2026-00001', '--description' => ''])
        ->expectsOutputToContain('More than one invoice has the number FACT-2026-00001. Run the command with its uuid on the service instead.')
        ->assertFailed();

    Http::assertNothingSent();
});

it('fails with the service\'s message when it refuses the correction', function (): void {
    $invoice = Invoice::factory()->issued()->create(['verifactu_uuid' => 'uuid-1']);
    Http::fake(['verifactu.test/api/v1/invoices/uuid-1/corrections' => Http::response(['message' => 'AEAT has not answered yet.', 'code' => 'invoice_awaiting_aeat'], 409)]);

    $this->artisan('verifactu:correct', ['invoice' => $invoice->id, '--no-interaction' => true])
        ->expectsOutputToContain('AEAT has not answered yet.')
        ->assertFailed();
});

it('fails with what to set when the token is missing', function (): void {
    config(['verifactu.token' => null]);
    $invoice = Invoice::factory()->issued()->create();

    $this->artisan('verifactu:correct', ['invoice' => $invoice->id, '--description' => ''])
        ->expectsOutputToContain('Set VERIFACTU_TOKEN')
        ->assertFailed();
});

it('fails for an invoice not on Verifactu', function (): void {
    $invoice = Invoice::factory()->create();

    $this->artisan('verifactu:correct', ['invoice' => $invoice->id])
        ->expectsOutputToContain('The invoice is not on Verifactu yet')
        ->assertFailed();
});

it('fails for :dataset no invoice has', function (string $id): void {
    Invoice::factory()->issued()->create();

    $this->artisan('verifactu:correct', ['invoice' => $id])
        ->expectsOutputToContain('There is no invoice with that number, uuid or key.')
        ->assertFailed();

    Http::assertNothingSent();
})->with([
    'a number' => ['FACT-2026-09999'],
    'a key' => ['999'],
    'a uuid' => ['01a23389-195a-77ce-8bb3-5091e434d749'],
]);
