<?php

declare(strict_types=1);

namespace Workbench\App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Vlec\Verifactu\Contracts\CorrectsCustomers;
use Vlec\Verifactu\Contracts\VerifactuInvoice;
use Vlec\Verifactu\InvoiceData;
use Vlec\Verifactu\IssuesVerifactuInvoices;
use Vlec\Verifactu\Recipient;
use Vlec\Verifactu\TaxLine;
use Workbench\Database\Factories\InvoiceFactory;

/**
 * An order with an exempt course and a book at 21% VAT, either of which may be zero.
 *
 * @property int $id
 * @property ?string $customer_tax_id
 * @property ?string $customer_name
 * @property int $exempt_cents
 * @property int $taxable_cents
 * @property bool $is_simplified
 * @property ?int $corrects_id
 * @property bool $corrects_customer
 * @property-read ?Invoice $corrects
 */
#[Fillable(['customer_tax_id', 'customer_name', 'corrects_customer'])]
class Invoice extends Model implements CorrectsCustomers, VerifactuInvoice
{
    /** @use HasFactory<InvoiceFactory> */
    use HasFactory;

    use IssuesVerifactuInvoices;

    public function toVerifactu(): InvoiceData
    {
        if ($this->corrects_customer && $this->corrects !== null) {
            return InvoiceData::correctingCustomer($this->corrects, Recipient::spanish((string) $this->customer_tax_id, (string) $this->customer_name));
        }

        $data = InvoiceData::make("Order $this->id")
            ->lines(collect([
                TaxLine::exempt($this->exempt_cents),
                TaxLine::vat($this->taxable_cents, rate: 21),
            ])->reject(fn (TaxLine $line): bool => $line->baseCents === 0));

        if ($this->is_simplified) {
            $data = $data->simplified();
        } else {
            $data = $data->to(Recipient::spanish((string) $this->customer_tax_id, (string) $this->customer_name));
        }

        // Last, so it picks R1 or R5 from the original.
        if ($this->corrects !== null) {
            $data = $data->correcting($this->corrects);
        }

        return $data;
    }

    /**
     * The customer lives on each invoice row here, so it is corrected on this
     * customer's invoices not yet sent, the ones made from now on.
     */
    public function correctCustomer(string $taxId, string $name): void
    {
        self::query()
            ->where('is_simplified', false)
            ->where('customer_tax_id', $this->customer_tax_id)
            ->whereNull('verifactu_uuid')
            ->update(['customer_tax_id' => $taxId, 'customer_name' => $name]);
    }

    /**
     * The corrective invoice to the right customer: the one made before, or a
     * new one. Once sent, it keeps the customer it was sent to.
     */
    public function correctiveInvoiceTo(string $taxId, string $name): self
    {
        $corrective = $this->corrections()->firstOrNew(['corrects_customer' => true]);

        if ($corrective->isNotOnVerifactu()) {
            $corrective->fill(['customer_tax_id' => $taxId, 'customer_name' => $name])->save();
        }

        return $corrective;
    }

    /**
     * The invoice this one corrects, for the difference or its customer.
     *
     * @return BelongsTo<self, $this>
     */
    public function corrects(): BelongsTo
    {
        return $this->belongsTo(self::class, 'corrects_id');
    }

    /**
     * The invoices that correct this one.
     *
     * @return HasMany<self, $this>
     */
    public function corrections(): HasMany
    {
        return $this->hasMany(self::class, 'corrects_id');
    }

    protected function casts(): array
    {
        return [
            'exempt_cents' => 'integer',
            'taxable_cents' => 'integer',
            'is_simplified' => 'boolean',
            'corrects_customer' => 'boolean',
        ];
    }
}
