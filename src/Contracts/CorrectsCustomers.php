<?php

declare(strict_types=1);

namespace Vlec\Verifactu\Contracts;

use Illuminate\Database\Eloquent\Model;

/**
 * An invoice model whose customer verifactu:fix-customer can correct.
 */
interface CorrectsCustomers
{
    /**
     * Corrects the customer of this invoice in the app, and returns the corrective
     * invoice to them: a new row, saved and not sent, whose toVerifactu() returns
     * InvoiceData::correctingCustomer($this, ...). Called again for the same
     * invoice, it returns the row it made the first time; once that row is on
     * Verifactu, it is returned as it is, and the app's customer is left as
     * it was sent.
     */
    public function correctCustomer(string $taxId, string $name): Model&VerifactuInvoice;
}
