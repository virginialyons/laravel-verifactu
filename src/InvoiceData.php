<?php

declare(strict_types=1);

namespace Vlec\Verifactu;

use DateTimeInterface;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Date;
use Vlec\Verifactu\Contracts\VerifactuInvoice;

/**
 * What an invoice says, built from the app's sale. It turns into the
 * body of POST /invoices and nothing else: the service judges it.
 *
 * @implements Arrayable<string, mixed>
 */
class InvoiceData implements Arrayable
{
    protected InvoiceType $type = InvoiceType::Full;

    protected ?Recipient $recipient = null;

    /** @var array<int, TaxLine> */
    protected array $lines = [];

    /** @var array<int, array<string, string>> */
    protected array $references = [];

    /**
     * On a replacement (R4), the base and tax AEAT holds for the original.
     */
    protected int $correctedBaseCents = 0;

    protected int $correctedTaxCents = 0;

    final public function __construct(protected string $description) {}

    public static function make(string $description): static
    {
        return new static($description);
    }

    public function to(Recipient $recipient): static
    {
        $data = clone $this;
        $data->recipient = $recipient;

        return $data;
    }

    /**
     * @param  iterable<array-key, TaxLine>  $lines
     */
    public function lines(iterable $lines): static
    {
        $data = clone $this;
        $data->lines = Collection::make($lines)->values()->all();

        return $data;
    }

    /**
     * A simplified invoice (F2), with no recipient.
     */
    public function simplified(): static
    {
        $data = clone $this;
        $data->type = InvoiceType::Simplified;

        return $data;
    }

    /**
     * A full invoice (F3) that replaces simplified invoices already issued,
     * through the service or by another system before it.
     */
    public function replacing(Model&VerifactuInvoice ...$simplifiedInvoices): static
    {
        $data = clone $this;
        $data->type = InvoiceType::ReplacesSimplified;
        $data->references = Collection::make($simplifiedInvoices)->values()->map($this->reference(...))->all();

        return $data;
    }

    /**
     * A corrective invoice for the difference: its lines are the change,
     * negative to lower the original. R1, or R5 for a simplified original.
     * The original may be one the service issued, or one another system
     * issued before it, whose row holds its full number and issue date.
     */
    public function correcting(Model&VerifactuInvoice $original): static
    {
        $data = clone $this;
        $data->type = InvoiceType::Corrective;
        $data->references = [$this->reference($original)];

        if ($original->toVerifactu()->isSimplified()) {
            $data->type = InvoiceType::CorrectiveOfSimplified;
        }

        return $data;
    }

    /**
     * A corrective invoice that gives the original the right customer: R4,
     * by replacement, with the original's description and lines, so the
     * same total. AEAT holds nothing of a rejected original, so the
     * corrected amounts are 0.00; otherwise they are the original's own.
     */
    public static function correctingCustomer(Model&VerifactuInvoice $original, Recipient $recipient): static
    {
        $sale = $original->toVerifactu();

        $data = static::make($sale->description)->to($recipient)->lines($sale->lines);
        $data->type = InvoiceType::CorrectiveOther;
        $data->references = [$data->reference($original)];

        if ($original->getAttribute(config()->string('verifactu.columns.status')) !== InvoiceStatus::Rejected) {
            $data->correctedBaseCents = $sale->taxLines()->sum(fn (TaxLine $line): int => $line->baseCents);
            $data->correctedTaxCents = $sale->taxLines()->sum(fn (TaxLine $line): int => $line->taxCents());
        }

        return $data;
    }

    public function isSimplified(): bool
    {
        return $this->type === InvoiceType::Simplified;
    }

    /**
     * The lines as AEAT receives them: the lines with the same VAT rate, or
     * the same exemption reason, become one line with their bases added up.
     *
     * @return Collection<int, TaxLine>
     */
    public function taxLines(): Collection
    {
        return Collection::make($this->lines)
            ->groupBy(fn (TaxLine $line): string => $line->groupKey())
            ->map(fn (Collection $lines): TaxLine => $lines->firstOrFail()->withBaseCents($lines->sum(fn (TaxLine $line): int => $line->baseCents)))
            ->values();
    }

    public function totalCents(): int
    {
        return $this->taxLines()->sum(fn (TaxLine $line): int => $line->totalCents());
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $body = ['description' => $this->description];

        if ($this->type !== InvoiceType::Full) {
            $body['invoice_type'] = $this->type->value;
        }

        if ($this->recipient instanceof Recipient) {
            $body['recipient'] = $this->recipient->toArray();
        }

        $body['lines'] = $this->taxLines()->toArray();

        if ($this->type === InvoiceType::ReplacesSimplified) {
            $body['replaced_invoices'] = $this->references;
        }

        $body['total_amount'] = TaxLine::decimal($this->totalCents());

        if ($this->type->isCorrective()) {
            $body['correction'] = $this->correction();
        }

        return $body;
    }

    /**
     * How a corrective invoice corrects: by replacement for an R4, whose
     * amounts are the new totals; for the difference otherwise.
     *
     * @return array<string, mixed>
     */
    protected function correction(): array
    {
        if ($this->type === InvoiceType::CorrectiveOther) {
            return [
                'method' => 'replacement',
                'corrected_tax_base' => TaxLine::decimal($this->correctedBaseCents),
                'corrected_tax_amount' => TaxLine::decimal($this->correctedTaxCents),
                'corrected_invoices' => $this->references,
            ];
        }

        return ['method' => 'difference', 'corrected_invoices' => $this->references];
    }

    /**
     * An issued invoice as the API refers to it: its full number and issue
     * date, which AEAT needs, whichever system issued it. An invoice not
     * issued yet has neither, and the service refuses the reference.
     *
     * @return array<string, string>
     */
    protected function reference(Model&VerifactuInvoice $invoice): array
    {
        $invoiceNumber = $invoice->getAttribute(config()->string('verifactu.columns.invoice_number'));
        $issueDate = $invoice->getAttribute(config()->string('verifactu.columns.issue_date'));

        $reference = [];

        if (is_string($invoiceNumber)) {
            $reference['invoice_number'] = $invoiceNumber;
        }

        if (is_string($issueDate)) {
            $issueDate = Date::parse($issueDate);
        }

        if ($issueDate instanceof DateTimeInterface) {
            $reference['issue_date'] = $issueDate->format('Y-m-d');
        }

        return $reference;
    }
}
