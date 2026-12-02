<?php

declare(strict_types=1);

namespace Vlec\Verifactu\Testing;

use BcMath\Number;
use DateTimeImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;

/**
 * What the service checks in the body of an invoice before it issues or
 * corrects it, with the error code it answers for each rule. Its constants
 * are left out of mutation testing, which finds no test covering a
 * constant's line; the tests of each rule cover their values.
 *
 * @phpstan-type Error array{code: string, field: string, message: string}
 */
class InvoiceRules
{
    protected const string InvalidReferenceText = 'A reference\'s number is 1 to 60 printable characters, without " \' < = > or an XML entity such as &amp;.';

    public const string InvalidTaxId = 'The tax ID is not a valid Spanish tax ID (NIF, DNI or NIE): its format or check letter is wrong.';

    // @pest-mutate-ignore
    protected const array AssignedByService = [
        'issue_date' => 'issue_date_is_assigned_by_service',
        'series' => 'series_is_assigned_by_service',
        'number' => 'number_is_assigned_by_service',
    ];

    // @pest-mutate-ignore
    protected const array InvoiceTypes = ['F1', 'F2', 'F3', 'R1', 'R2', 'R3', 'R4', 'R5'];

    // @pest-mutate-ignore
    protected const array TypesWithoutRecipient = ['F2', 'R5'];

    /**
     * The ISO 3166-1 alpha-2 codes the service takes as a recipient's
     * country_code, as its OpenAPI lists them.
     *
     * @pest-mutate-ignore
     */
    protected const array CountryCodes = [
        'AD', 'AE', 'AF', 'AG', 'AI', 'AL', 'AM', 'AO', 'AQ', 'AR', 'AS', 'AT', 'AU', 'AW', 'AZ', 'BA',
        'BB', 'BD', 'BE', 'BF', 'BG', 'BH', 'BI', 'BJ', 'BM', 'BN', 'BO', 'BQ', 'BR', 'BS', 'BT', 'BV',
        'BW', 'BY', 'BZ', 'CA', 'CC', 'CD', 'CF', 'CG', 'CH', 'CI', 'CK', 'CL', 'CM', 'CN', 'CO', 'CR',
        'CU', 'CV', 'CW', 'CX', 'CY', 'CZ', 'DE', 'DJ', 'DK', 'DM', 'DO', 'DZ', 'EC', 'EE', 'EG', 'ER',
        'ES', 'ET', 'FI', 'FJ', 'FK', 'FM', 'FO', 'FR', 'GA', 'GB', 'GD', 'GE', 'GG', 'GH', 'GI', 'GL',
        'GM', 'GN', 'GQ', 'GR', 'GS', 'GT', 'GU', 'GW', 'GY', 'HK', 'HM', 'HN', 'HR', 'HT', 'HU', 'ID',
        'IE', 'IL', 'IM', 'IN', 'IO', 'IQ', 'IR', 'IS', 'IT', 'JE', 'JM', 'JO', 'JP', 'KE', 'KG', 'KH',
        'KI', 'KM', 'KN', 'KP', 'KR', 'KW', 'KY', 'KZ', 'LA', 'LB', 'LC', 'LI', 'LK', 'LR', 'LS', 'LT',
        'LU', 'LV', 'LY', 'MA', 'MC', 'MD', 'ME', 'MG', 'MH', 'MK', 'ML', 'MM', 'MN', 'MO', 'MP', 'MR',
        'MS', 'MT', 'MU', 'MV', 'MW', 'MX', 'MY', 'MZ', 'NA', 'NC', 'NE', 'NF', 'NG', 'NI', 'NL', 'NO',
        'NP', 'NR', 'NU', 'NZ', 'OM', 'PA', 'PE', 'PF', 'PG', 'PH', 'PK', 'PL', 'PM', 'PN', 'PR', 'PS',
        'PT', 'PW', 'PY', 'QA', 'RE', 'RO', 'RS', 'RU', 'RW', 'SA', 'SB', 'SC', 'SD', 'SE', 'SG', 'SH',
        'SI', 'SK', 'SL', 'SM', 'SN', 'SO', 'SR', 'SS', 'ST', 'SV', 'SX', 'SY', 'SZ', 'TC', 'TD', 'TF',
        'TG', 'TH', 'TJ', 'TK', 'TL', 'TM', 'TN', 'TO', 'TR', 'TT', 'TV', 'TW', 'TZ', 'UA', 'UG', 'UM',
        'US', 'UY', 'UZ', 'VA', 'VC', 'VE', 'VG', 'VI', 'VN', 'VU', 'WF', 'WS', 'YE', 'YT', 'ZA', 'ZM',
        'ZW',
    ];

    /**
     * What identifies a foreign recipient.
     *
     * @pest-mutate-ignore
     */
    protected const array ForeignId = ['country_code', 'id_type', 'id'];

    /**
     * An amount as the service takes it: a decimal string with a dot.
     */
    protected const string Amount = '/^-?\d{1,12}(\.\d{1,2})?$/';

    // @pest-mutate-ignore
    protected const array LineAmounts = ['tax_base', 'tax_amount', 'equivalence_surcharge_amount'];

    /**
     * What a correction by replacement carries: the corrected invoices' base and tax.
     *
     * @pest-mutate-ignore
     */
    protected const array CorrectedAmounts = ['corrected_tax_base', 'corrected_tax_amount'];

    // @pest-mutate-ignore
    protected const array CorrectionMethods = ['replacement', 'difference'];

    /**
     * A rate as the service takes it: a percent with at most two decimals.
     */
    protected const string Rate = '/^\d{1,3}(\.\d{1,2})?$/';

    // @pest-mutate-ignore
    protected const array LineRates = ['tax_rate', 'equivalence_surcharge_rate'];

    // @pest-mutate-ignore
    protected const int MaxLines = 12;

    protected const string SimplifiedInvoiceLimit = '3000.00';

    /**
     * A reference's number: the invoice's number within its series and
     * year, a whole number from 1 without leading zeros, of up to 18
     * digits so that it fits an integer.
     */
    protected const string ReferencedNumber = '/^[1-9]\d{0,17}$/';

    /**
     * A reference's number or invoice_number as AEAT takes it: 1 to 60
     * printable ASCII characters other than " ' < = >.
     */
    protected const string ReferenceText = '/^[\x20\x21\x23-\x26\x28-\x3B\x3F-\x7E]{1,60}$/';

    protected const string XmlEntity = '/&(amp|lt|gt|quot|apos);/';

    /**
     * The first rule the body breaks, or null when it keeps them all. The
     * series is the app's, which a reference by number belongs to.
     *
     * @param  array<mixed>  $body
     * @return Error|null
     */
    public static function firstError(array $body, string $series): ?array
    {
        foreach (self::AssignedByService as $field => $code) {
            if (Arr::exists($body, $field)) {
                return self::error($code, $field, "The service sets $field: remove it.");
            }
        }

        $description = $body['description'] ?? null;

        if (! is_string($description) || blank($description) || Str::length($description) > 500) {
            return self::error('invalid_description', 'description', 'The description is missing, too long (over 500 characters) or not text.');
        }

        $withControlCharacter = Collection::make(['description' => $description, 'recipient.name' => Arr::get($body, 'recipient.name')])
            ->search(fn (mixed $text): bool => is_string($text) && Str::isMatch('/\p{Cc}/u', $text));

        if ($withControlCharacter !== false) {
            return self::error('control_character_not_allowed', $withControlCharacter, 'The text contains a control character, such as a tab or a new line, that AEAT refuses.');
        }

        if (! Arr::exists($body, 'total_amount')) {
            return self::error('field_required', 'total_amount', 'The total_amount field is required.');
        }

        // Without lines, the service gives the invoice one exempt line for the whole total.
        if (Arr::exists($body, 'lines') && self::isInvalidLineList($body['lines'])) {
            return self::error('invalid_lines', 'lines', 'lines must be a list of 1 to 12 tax lines. Merge lines with the same tax type, regime key and rate.');
        }

        $lines = Collection::make(Arr::wrap(Arr::get($body, 'lines', [])))->filter(fn (mixed $line): bool => is_array($line));

        $lineWithoutBase = $lines->search(fn (array $line): bool => ! Arr::exists($line, 'tax_base'));

        if ($lineWithoutBase !== false) {
            return self::error('field_required', "lines.$lineWithoutBase.tax_base", "The lines.$lineWithoutBase.tax_base field is required.");
        }

        $wrongAmount = $lines
            ->flatMap(fn (array $line, int $index): array => Collection::make(Arr::only($line, self::LineAmounts))
                ->mapWithKeys(fn (mixed $amount, string $field): array => ["lines.$index.$field" => $amount])
                ->all())
            ->merge(Collection::make(self::CorrectedAmounts)->mapWithKeys(fn (string $field): array => ["correction.$field" => Arr::get($body, "correction.$field")]))
            ->filter(fn (mixed $amount): bool => $amount !== null)
            ->prepend($body['total_amount'], 'total_amount')
            ->search(fn (mixed $amount): bool => ! is_string($amount) || ! Str::isMatch(self::Amount, $amount));

        if ($wrongAmount !== false) {
            return self::error('invalid_amount', $wrongAmount, 'An amount is not a decimal string with a dot and at most two decimals, such as "121.00".');
        }

        $wrongRate = $lines
            ->flatMap(fn (array $line, int $index): array => Collection::make(Arr::only($line, self::LineRates))
                ->mapWithKeys(fn (mixed $rate, string $field): array => ["lines.$index.$field" => $rate])
                ->all())
            ->filter(fn (mixed $rate): bool => $rate !== null)
            ->search(fn (mixed $rate): bool => ! is_string($rate) || ! Str::isMatch(self::Rate, $rate));

        if ($wrongRate !== false) {
            return self::error('invalid_tax_rate', $wrongRate, 'A rate is not a decimal string with at most two decimals.');
        }

        $reference = $body['external_reference'] ?? null;

        if ($reference !== null && (! is_string($reference) || Str::length($reference) > 100)) {
            return self::error('invalid_external_reference', 'external_reference', 'The external_reference is not text or is longer than 100 characters.');
        }

        $type = $body['invoice_type'] ?? 'F1';

        if (! is_string($type) || Collection::make(self::InvoiceTypes)->doesntContainStrict($type)) {
            return self::error('invalid_invoice_type', 'invoice_type', 'The invoice_type is not one of the supported types (F1, F2, F3, R1, R2, R3, R4 or R5).');
        }

        $recipient = $body['recipient'] ?? null;

        if ($recipient === null && Collection::make(self::TypesWithoutRecipient)->doesntContainStrict($type)) {
            return self::error('recipient_required', 'recipient', "Invoices of type $type need a recipient.");
        }

        if ($recipient !== null && Collection::make(self::TypesWithoutRecipient)->containsStrict($type)) {
            return self::error('recipient_not_allowed', 'recipient', "Invoices of type $type have no recipient.");
        }

        if ($recipient !== null && self::isInvalidName(Arr::get($body, 'recipient.name'))) {
            return self::error('invalid_recipient_name', 'recipient.name', 'The recipient\'s name is missing, not text or longer than 120 characters.');
        }

        $total = Arr::string($body, 'total_amount');

        // The amount rule has checked the total; is_numeric() tells PHPStan so.
        if ($type === 'F2' && is_numeric($total) && new Number($total)->compare(self::SimplifiedInvoiceLimit) > 0) {
            return self::error('simplified_invoice_over_limit', 'total_amount', 'A simplified invoice (F2) cannot exceed 3,000.00.');
        }

        $taxId = Arr::get($body, 'recipient.tax_id');

        if (is_string($taxId) && SpanishTaxId::isInvalid($taxId)) {
            return self::error('invalid_tax_id', 'recipient.tax_id', self::InvalidTaxId);
        }

        $countryCode = Arr::get($body, 'recipient.country_code');

        if ($countryCode !== null && Collection::make(self::CountryCodes)->doesntContainStrict($countryCode)) {
            return self::error('invalid_country_code', 'recipient.country_code', 'The recipient\'s country_code is not an ISO 3166-1 alpha-2 code.');
        }

        $intraEuSupply = $lines->contains(fn (array $line): bool => Arr::get($line, 'exemption_reason') === 'E5');
        $withoutForeignId = Collection::make(self::ForeignId)->contains(fn (string $field): bool => blank(Arr::get($body, "recipient.$field")));

        if ($intraEuSupply && $withoutForeignId) {
            return self::error('exempt_intra_eu_supply_requires_foreign_recipient', 'recipient', 'Exemption E5 (exempt supply to another EU country) needs a recipient identified by a foreign ID: country_code, id_type and id.');
        }

        $method = Arr::get($body, 'correction.method');

        if ($method !== null && Collection::make(self::CorrectionMethods)->doesntContainStrict($method)) {
            return self::error('invalid_correction_method', 'correction.method', 'correction.method must be replacement (por sustitución) or difference (por diferencias).');
        }

        $missingAmount = Collection::make(self::CorrectedAmounts)->first(fn (string $field): bool => blank(Arr::get($body, "correction.$field")));

        if ($method === 'replacement' && $missingAmount !== null) {
            return self::error('corrected_amounts_required', "correction.$missingAmount", 'A correction by replacement needs corrected_tax_base and corrected_tax_amount: the amounts of the invoice being replaced.');
        }

        $presentAmount = Collection::make(self::CorrectedAmounts)->first(fn (string $field): bool => filled(Arr::get($body, "correction.$field")));

        if ($method === 'difference' && $presentAmount !== null) {
            return self::error('corrected_amounts_not_allowed', "correction.$presentAmount", 'Only a correction by replacement carries corrected_tax_base and corrected_tax_amount. Remove them from a correction for the difference.');
        }

        $references = Collection::make(Arr::wrap(Arr::get($body, 'correction.corrected_invoices', [])))
            ->mapWithKeys(fn (mixed $invoice, int $index): array => ["correction.corrected_invoices.$index" => Arr::wrap($invoice)])
            ->merge(Collection::make(Arr::wrap(Arr::get($body, 'replaced_invoices', [])))
                ->mapWithKeys(fn (mixed $invoice, int $index): array => ["replaced_invoices.$index" => Arr::wrap($invoice)]));

        // The service's field rules come first, one at a time across every reference: each number, each invoice_number, each issue_date.
        foreach ($references as $reference => $invoice) {
            $number = Arr::get($invoice, 'number');

            if (blank($number) && blank(Arr::get($invoice, 'invoice_number'))) {
                return self::error('field_required', "$reference.number", "The $reference.number field is required when $reference.invoice_number is not present.");
            }

            if (filled($number) && self::isInvalidReferenceText($number)) {
                return self::error('invalid_referenced_invoice', "$reference.number", self::InvalidReferenceText);
            }
        }

        foreach ($references as $reference => $invoice) {
            $invoiceNumber = Arr::get($invoice, 'invoice_number');

            if (filled($invoiceNumber) && self::isInvalidReferenceText($invoiceNumber)) {
                return self::error('invalid_referenced_invoice', "$reference.invoice_number", self::InvalidReferenceText);
            }
        }

        foreach ($references as $reference => $invoice) {
            $issueDate = Arr::get($invoice, 'issue_date');

            if (blank($issueDate)) {
                return self::error('field_required', "$reference.issue_date", "The $reference.issue_date field is required.");
            }

            if (self::isInvalidReferenceDate($issueDate)) {
                return self::error('invalid_referenced_invoice', "$reference.issue_date", 'The issue_date is a date such as 2026-11-02, no later than today in Madrid.');
            }
        }

        // Once those pass, each reference as a whole: by number (issued here) or by invoice_number (any invoice), never both.
        foreach ($references as $reference => $invoice) {
            $number = Arr::get($invoice, 'number');

            if (filled($number) && filled(Arr::get($invoice, 'invoice_number'))) {
                return self::error('invalid_referenced_invoice', $reference, 'A corrected or replaced invoice is referenced wrongly: send number or invoice_number, not both, with its issue_date.');
            }

            if (is_string($number) && ! Str::isMatch(self::ReferencedNumber, $number)) {
                return self::error('invalid_referenced_invoice', "$reference.number", "The number is a whole number such as 42: the invoice's number within the series $series and the year of its issue_date.");
            }
        }

        return null;
    }

    protected static function isInvalidReferenceText(mixed $text): bool
    {
        return ! is_string($text) || ! Str::isMatch(self::ReferenceText, $text) || Str::isMatch(self::XmlEntity, $text);
    }

    protected static function isInvalidReferenceDate(mixed $date): bool
    {
        if (! is_string($date)) {
            return true;
        }

        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);

        return $parsed === false || $parsed->format('Y-m-d') !== $date || $date > Date::now('Europe/Madrid')->toDateString();
    }

    /**
     * A recipient's name, or a tax-ID check's: text of 1 to 120 characters.
     */
    public static function isInvalidName(mixed $name): bool
    {
        return ! is_string($name) || blank($name) || Str::length($name) > 120;
    }

    /**
     * The service takes a list of 1 to 12 tax lines.
     */
    protected static function isInvalidLineList(mixed $lines): bool
    {
        if (! is_array($lines) || ! Arr::isList($lines)) {
            return true;
        }

        $count = Collection::make($lines)->count();

        return $count === 0 || $count > self::MaxLines;
    }

    /**
     * @return Error
     */
    protected static function error(string $code, string $field, string $message): array
    {
        return ['code' => $code, 'field' => $field, 'message' => $message];
    }
}
