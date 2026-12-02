<?php

declare(strict_types=1);

namespace Vlec\Verifactu\Tests\Fixtures\App\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Vlec\Verifactu\Contracts\VerifactuInvoice;
use Vlec\Verifactu\InvoiceData;
use Vlec\Verifactu\IssuesVerifactuInvoices;
use Vlec\Verifactu\Recipient;
use Vlec\Verifactu\TaxLine;

/**
 * An app's invoice model that doesn't implement CorrectsCustomers.
 *
 * @property int $id
 * @property ?string $customer_tax_id
 * @property ?string $customer_name
 * @property int $exempt_cents
 */
#[Table(name: 'invoices')]
class InvoiceWithoutCustomerFix extends Model implements VerifactuInvoice
{
    use IssuesVerifactuInvoices;

    public function toVerifactu(): InvoiceData
    {
        return InvoiceData::make("Order $this->id")
            ->to(Recipient::spanish((string) $this->customer_tax_id, (string) $this->customer_name))
            ->lines([TaxLine::exempt($this->exempt_cents)]);
    }

    protected function casts(): array
    {
        return ['exempt_cents' => 'integer'];
    }
}
