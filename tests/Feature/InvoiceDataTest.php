<?php

declare(strict_types=1);

use BcMath\Number;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Vlec\Verifactu\ExemptionReason;
use Vlec\Verifactu\ForeignIdType;
use Vlec\Verifactu\InvoiceData;
use Vlec\Verifactu\Recipient;
use Vlec\Verifactu\TaxLine;
use Workbench\App\Models\Invoice;

/**
 * The request body of one of the service's tested examples, with its
 * amounts written as the builder writes them ("200" becomes "200.00").
 *
 * @return array<string, mixed>
 */
function serviceExample(string $scenario): array
{
    $example = File::json(__DIR__."/../Fixtures/examples/$scenario.json");

    return withTwoDecimals($example['request']['body']);
}

/**
 * @param  array<string, mixed>  $body
 * @return array<string, mixed>
 */
function withTwoDecimals(array $body): array
{
    return Arr::undot(Arr::map(Arr::dot($body), function (mixed $value, string $key): mixed {
        if (Collection::make(['tax_base', 'tax_amount', 'total_amount'])->doesntContainStrict(Str::afterLast($key, '.'))) {
            return $value;
        }

        return new Number($value)->add(0, 2)->value;
    }));
}

/**
 * An app's invoice the service has already issued, not saved.
 */
function issuedInvoice(string $number, string $issueDate, bool $simplified = false): Invoice
{
    $factory = Invoice::factory()->issued($number, $issueDate);

    if ($simplified) {
        $factory = $factory->simplified();
    }

    return $factory->make();
}

$business = Recipient::spanish('A15022510', 'Nombre destinatario');

it('builds the body of the service example :dataset', function (Closure $build, string $scenario): void {
    expect($build()->toArray())->toEqual(serviceExample($scenario));
})->with([
    'standard' => [fn (): InvoiceData => InvoiceData::make('Factura normal')->to($business)->lines([TaxLine::vat(20000, rate: 21)]), 'standard'],
    'vat-exempt' => [fn (): InvoiceData => InvoiceData::make('Factura exenta de IVA')->to($business)->lines([TaxLine::exempt(20000)]), 'vat-exempt'],
    'several-vat-rates' => [fn (): InvoiceData => InvoiceData::make('Factura con varios IVAs')->to($business)->lines([TaxLine::vat(20000, rate: 21), TaxLine::vat(10000, rate: 10)]), 'several-vat-rates'],
    'simplified' => [fn (): InvoiceData => InvoiceData::make('Factura simplificada')->simplified()->lines([TaxLine::vat(20000, rate: 21), TaxLine::vat(10000, rate: 10)]), 'simplified'],
    'simplified-credit-note' => [fn (): InvoiceData => InvoiceData::make('Factura de canje, opción 1: abono de la simplificada')->simplified()->lines([TaxLine::vat(-20000, rate: 21)]), 'simplified-credit-note'],
    'credit-note' => [fn (): InvoiceData => InvoiceData::make('Factura de abono')->to($business)->lines([TaxLine::vat(-20000, rate: 21)]), 'credit-note'],
    'export-of-goods' => [fn (): InvoiceData => InvoiceData::make('Factura extracomunitaria - Exportación de bienes')->to(Recipient::foreign('Nombre destinatario', 'US', ForeignIdType::Passport, 'M76543210'))->lines([TaxLine::exempt(20000, ExemptionReason::Exports)]), 'export-of-goods'],
    'intra-eu-goods' => [fn (): InvoiceData => InvoiceData::make('Factura B2B intracomunitaria - Venta de bienes')->to(Recipient::foreign('Nombre destinatario', 'BE', ForeignIdType::EuVatNumber, 'BE0404621642'))->lines([TaxLine::exempt(20000, ExemptionReason::IntraEuSupplies)]), 'intra-eu-goods'],
]);

it('builds the service example of an invoice replacing a simplified one, referring to it by its full number', function (): void {
    $data = InvoiceData::make('Factura de canje, opción 2: sustitutiva (F3)')
        ->to(Recipient::spanish('A15022510', 'Nombre destinatario'))
        ->lines([TaxLine::vat(20000, rate: 21)])
        ->replacing(issuedInvoice('1', '2026-10-02', simplified: true));

    // The example refers by the number within the series and year; the
    // builder always sends the full number, and nothing else differs.
    expect($data->toArray())->toEqual([
        ...serviceExample('replaces-simplified'),
        'replaced_invoices' => [['invoice_number' => 'FACT-2026-00001', 'issue_date' => '2026-10-02']],
    ]);
});

it('builds the service example of a corrective invoice for the difference, as an R1', function (): void {
    $data = InvoiceData::make('Rectificación por diferencias (cambio de base)')
        ->to(Recipient::spanish('A15022510', 'Nombre destinatario'))
        ->lines([TaxLine::vat(-50000, rate: 21)])
        ->correcting(issuedInvoice('1', '2025-04-07'));

    // The example is an R4 that refers by the number within the series and
    // year; the builder issues R1, the type for refunds and discounts, and
    // sends the full number. Nothing else in the body differs.
    $example = serviceExample('corrective-difference');
    Arr::set($example, 'correction.corrected_invoices', [['invoice_number' => 'FACT-2025-00001', 'issue_date' => '2025-04-07']]);

    expect($data->toArray())->toEqual([...$example, 'invoice_type' => 'R1']);
});

it('corrects a simplified invoice with an R5', function (): void {
    $data = InvoiceData::make('Refund')
        ->lines([TaxLine::vat(-1000, rate: 21)])
        ->correcting(issuedInvoice('7', '2026-11-02', simplified: true));

    expect($data->toArray())
        ->invoice_type->toBe('R5')
        ->correction->toBe(['method' => 'difference', 'corrected_invoices' => [['invoice_number' => 'FACT-2026-00007', 'issue_date' => '2026-11-02']]]);
});

it('builds the service\'s body for fixing the customer of a rejected invoice, as an R4 by replacement', function (): void {
    $rejected = Invoice::factory()->issued('2', '2026-11-18')->make(['id' => 1045, 'exempt_cents' => 10000, 'taxable_cents' => 0, 'aeat_status' => 'rejected']);

    $data = InvoiceData::correctingCustomer($rejected, Recipient::spanish('A15022510', 'Acme S.L.'));

    // The body on the service's "Fix or cancel an invoice" page, section
    // "Fix the customer", with the original's own description.
    expect($data->toArray())->toEqual([
        'invoice_type' => 'R4',
        'description' => 'Order 1045',
        'total_amount' => '100.00',
        'recipient' => ['tax_id' => 'A15022510', 'name' => 'Acme S.L.'],
        'lines' => [
            ['tax_base' => '100.00', 'exemption_reason' => 'E1'],
        ],
        'correction' => [
            'method' => 'replacement',
            'corrected_tax_base' => '0.00',
            'corrected_tax_amount' => '0.00',
            'corrected_invoices' => [['invoice_number' => 'FACT-2026-00002', 'issue_date' => '2026-11-18']],
        ],
    ]);
});

it('corrects the customer of an invoice AEAT accepted with errors with the amounts AEAT holds for it', function (): void {
    $accepted = Invoice::factory()->issued('3', '2026-11-18')->make(['exempt_cents' => 10000, 'taxable_cents' => 5000, 'aeat_status' => 'accepted_with_errors']);

    expect(InvoiceData::correctingCustomer($accepted, Recipient::spanish('A15022510', 'Acme S.L.'))->toArray())
        ->total_amount->toBe('160.50')
        ->correction->toBe([
            'method' => 'replacement',
            'corrected_tax_base' => '150.00',
            'corrected_tax_amount' => '10.50',
            'corrected_invoices' => [['invoice_number' => 'FACT-2026-00003', 'issue_date' => '2026-11-18']],
        ]);
});

it('sends the new customer, not the one the original names', function (): void {
    $rejected = Invoice::factory()->issued()->make(['customer_tax_id' => '00000000T', 'customer_name' => 'Wrong', 'aeat_status' => 'rejected']);

    expect(InvoiceData::correctingCustomer($rejected, Recipient::spanish('A15022510', 'Acme S.L.'))->toArray())
        ->recipient->toBe(['tax_id' => 'A15022510', 'name' => 'Acme S.L.']);
});

it('reads the referenced invoice from the configured columns, with a Carbon date', function (): void {
    $original = issuedInvoice('42', '2026-11-18');

    expect($original->issued_on)->toBeInstanceOf(DateTimeInterface::class);

    $data = InvoiceData::make('Refund')->to(Recipient::spanish('A15022510', 'Acme'))->lines([TaxLine::vat(-1000, rate: 21)])->correcting($original);

    expect($data->toArray()['correction']['corrected_invoices'])->toBe([['invoice_number' => 'FACT-2026-00042', 'issue_date' => '2026-11-18']]);
});

it('refers to an invoice another system issued before the service by the full number and date its row holds', function (): void {
    $original = Invoice::factory()->make(['number' => 'OLD-2025-00118', 'issued_on' => '2025-12-30']);
    $simplified = Invoice::factory()->simplified()->make(['number' => 'T-2025-00031', 'issued_on' => '2025-12-29']);

    $correction = InvoiceData::make('Refund')->to(Recipient::spanish('A15022510', 'Acme'))->lines([TaxLine::vat(-1000, rate: 21)])->correcting($original);
    $replacement = InvoiceData::make('Exchange')->to(Recipient::spanish('A15022510', 'Acme'))->lines([TaxLine::vat(1000, rate: 21)])->replacing($simplified, issuedInvoice('8', '2026-11-03', simplified: true));

    expect($correction->toArray())
        ->invoice_type->toBe('R1')
        ->correction->corrected_invoices->toBe([['invoice_number' => 'OLD-2025-00118', 'issue_date' => '2025-12-30']])
        ->and($replacement->toArray()['replaced_invoices'])->toBe([
            ['invoice_number' => 'T-2025-00031', 'issue_date' => '2025-12-29'],
            ['invoice_number' => 'FACT-2026-00008', 'issue_date' => '2026-11-03'],
        ]);
});

it('corrects a simplified invoice another system issued with an R5', function (): void {
    $original = Invoice::factory()->simplified()->make(['number' => 'T-2025-00031', 'issued_on' => '2025-12-29']);

    $data = InvoiceData::make('Refund')->lines([TaxLine::vat(-1000, rate: 21)])->correcting($original);

    expect($data->toArray())->invoice_type->toBe('R5');
});

it('leaves the number and date out of a reference to an invoice not issued yet, for the service to refuse', function (): void {
    $data = InvoiceData::make('Refund')->to(Recipient::spanish('A15022510', 'Acme'))->lines([TaxLine::vat(-1000, rate: 21)])->correcting(Invoice::factory()->make());

    expect($data->toArray()['correction']['corrected_invoices'])->toBe([[]]);
});

it('groups lines with the same rate or exemption reason and adds up their bases', function (): void {
    $data = InvoiceData::make('Order 1')->to(Recipient::spanish('A15022510', 'Acme'))->lines([
        TaxLine::vat(10000, rate: 21),
        TaxLine::exempt(30000),
        TaxLine::vat(5000, rate: '21.00'),
    ]);

    expect($data->toArray())
        ->lines->toBe([
            ['tax_base' => '150.00', 'operation_qualification' => 'S1', 'tax_rate' => '21', 'tax_amount' => '31.50'],
            ['tax_base' => '300.00', 'exemption_reason' => 'E1'],
        ])
        ->total_amount->toBe('481.50');
});

it('gives the grouped lines back as a collection, to print on the invoice', function (): void {
    $data = InvoiceData::make('Order 1')->lines([TaxLine::vat(10000, rate: 21), TaxLine::exempt(30000), TaxLine::vat(5000, rate: 21)]);

    expect($data->taxLines())
        ->toBeInstanceOf(Collection::class)
        ->toHaveCount(2)
        ->each->toBeInstanceOf(TaxLine::class)
        ->and($data->taxLines()->first())
        ->baseCents->toBe(15000)
        ->taxCents()->toBe(3150);
});

it('keeps lines exempt for different reasons apart', function (): void {
    $data = InvoiceData::make('Exports')->lines([TaxLine::exempt(1000, ExemptionReason::Exports), TaxLine::exempt(2000, ExemptionReason::IntraEuSupplies)]);

    expect($data->toArray()['lines'])->toBe([
        ['tax_base' => '10.00', 'regime_key' => '02', 'exemption_reason' => 'E2'],
        ['tax_base' => '20.00', 'exemption_reason' => 'E5'],
    ]);
});

it('works the tax out once per grouped line', function (): void {
    $data = InvoiceData::make('Two pens')->lines([TaxLine::vat(25, rate: 10), TaxLine::vat(25, rate: 10)]);

    // Each 0.25 alone would round 0.025 up to 0.03; together 0.50 makes 0.05.
    expect($data->taxLines()->first()->taxCents())->toBe(5)
        ->and($data->totalCents())->toBe(55);
});

it('rounds half a cent of tax away from zero', function (int $baseCents, int $taxCents): void {
    expect(TaxLine::vat($baseCents, rate: 21)->taxCents())->toBe($taxCents);
})->with([
    '0.50 at 21% is 0.105' => [50, 11],
    '-0.50 at 21% is -0.105' => [-50, -11],
    '0.10 at 21% is 0.021' => [10, 2],
]);

it('writes negative bases and their tax as negative amounts', function (): void {
    $data = InvoiceData::make('Refund')->lines([TaxLine::vat(-1050, rate: 21), TaxLine::exempt(-2000)]);

    expect($data->toArray())
        ->lines->toBe([
            ['tax_base' => '-10.50', 'operation_qualification' => 'S1', 'tax_rate' => '21', 'tax_amount' => '-2.21'],
            ['tax_base' => '-20.00', 'exemption_reason' => 'E1'],
        ])
        ->total_amount->toBe('-32.71');
});

it('takes the default exemption reason from the config', function (): void {
    config(['verifactu.exemption_reason' => 'E2']);

    expect(TaxLine::exempt(100)->exemptionReason)->toBe(ExemptionReason::Exports)
        ->and(TaxLine::exempt(100, ExemptionReason::IntraEuSupplies)->toArray())
        ->toBe(['tax_base' => '1.00', 'exemption_reason' => 'E5']);
});

it('sends an invoice without lines as it is, for the service to judge', function (): void {
    expect(InvoiceData::make('Empty order')->to(Recipient::spanish('A15022510', 'Acme'))->toArray())
        ->lines->toBe([])
        ->total_amount->toBe('0.00');
});

it('takes 12 tax lines', function (): void {
    $lines = Collection::range(1, 12)->map(fn (int $rate): TaxLine => TaxLine::vat(100, rate: $rate));

    expect(InvoiceData::make('Twelve rates')->to(Recipient::spanish('A15022510', 'Acme'))->lines($lines)->toArray()['lines'])->toHaveCount(12);
});

it('sends more than 12 tax lines as they are, for the service to judge', function (): void {
    $lines = Collection::range(1, 13)->map(fn (int $rate): TaxLine => TaxLine::vat(100, rate: $rate));

    expect(InvoiceData::make('Too many rates')->lines($lines)->toArray()['lines'])->toHaveCount(13);
});

it('sends the recipient the app sets on a :dataset, for the service to judge', function (Closure $data, string $type): void {
    expect($data()->toArray())
        ->invoice_type->toBe($type)
        ->recipient->toBe(['tax_id' => 'A15022510', 'name' => 'Acme']);
})->with([
    'simplified invoice' => [fn (): InvoiceData => InvoiceData::make('Coffee')->to(Recipient::spanish('A15022510', 'Acme'))->simplified()->lines([TaxLine::vat(100, rate: 10)]), 'F2'],
    'corrective invoice of a simplified one' => [fn (): InvoiceData => InvoiceData::make('Refund')->to(Recipient::spanish('A15022510', 'Acme'))->lines([TaxLine::vat(-1000, rate: 21)])->correcting(issuedInvoice('7', '2026-11-02', simplified: true)), 'R5'],
]);

it('sends a rate as given and groups only the same rate', function (): void {
    $data = InvoiceData::make('Two rates')->lines([TaxLine::vat(1000, rate: '21.001'), TaxLine::vat(1000, rate: 21)]);

    expect($data->toArray()['lines'])->sequence(
        fn ($line) => $line->tax_rate->toBe('21.001'),
        fn ($line) => $line->tax_rate->toBe('21'),
    );
});

it('sends an exemption reason as given: :dataset', function (?ExemptionReason $reason, string $default): void {
    config(['verifactu.exemption_reason' => $default]);

    expect(TaxLine::exempt(1000, $reason)->toArray())->toBe(['tax_base' => '10.00', 'exemption_reason' => 'E3']);
})->with([
    'given' => [ExemptionReason::ExportLikeOperations, 'E1'],
    'from the config' => [null, 'E3'],
]);

it('describes a foreign customer by their document', function (): void {
    expect(Recipient::foreign('Jean Dupont', 'FR', ForeignIdType::EuVatNumber, 'FR40303265045')->toArray())
        ->toBe(['name' => 'Jean Dupont', 'country_code' => 'FR', 'id_type' => '02', 'id' => 'FR40303265045']);
});

it('leaves the builder it starts from unchanged', function (): void {
    $sale = InvoiceData::make('Order 1')->lines([TaxLine::vat(1000, rate: 21)]);

    $sale->simplified();
    $sale->lines([]);

    expect($sale->isSimplified())->toBeFalse()
        ->and($sale->totalCents())->toBe(1210);
});
