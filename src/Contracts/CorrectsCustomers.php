<?php

declare(strict_types=1);

namespace Vlec\Verifactu\Contracts;

use Illuminate\Database\Eloquent\Model;

/**
 * An invoice model whose customer verifactu:fix-customer and
 * verifactu:fix-invoice can correct.
 */
interface CorrectsCustomers
{
    /**
     * Corrects this invoice's customer in the app, wherever the app keeps it,
     * so the invoices made from now on go out to them. Invoices already on
     * Verifactu stay as they were sent.
     */
    public function correctCustomer(string $taxId, string $name): void;

    /**
     * The corrective invoice of this one to the right customer: a new row,
     * saved and not sent, whose toVerifactu() returns
     * InvoiceData::correctingCustomer($this, ...). Called again for the same
     * invoice, it returns the row it made the first time; once that row is on
     * Verifactu, it is returned as it is.
     */
    public function correctiveInvoiceTo(string $taxId, string $name): Model&VerifactuInvoice;
}
