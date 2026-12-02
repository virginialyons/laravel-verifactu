<?php

declare(strict_types=1);

namespace Vlec\Verifactu\Console\Commands\Concerns;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use InvalidArgumentException;
use Vlec\Verifactu\Contracts\VerifactuInvoice;

use function Laravel\Prompts\text;

trait AsksForCustomers
{
    /**
     * The right customer's tax ID and name, from --tax-id and --name or asked
     * for.
     *
     * @return array{string, string}
     *
     * @throws InvalidArgumentException when they are missing and can't be asked for
     */
    protected function askForCustomer(): array
    {
        $taxId = $this->input()->string('tax-id')->toString();
        $name = $this->input()->string('name')->toString();

        throw_if(! $this->input->isInteractive() && (blank($taxId) || blank($name)), InvalidArgumentException::class, 'Without interaction, give both --tax-id and --name.');

        if (blank($taxId)) {
            $taxId = text('The customer\'s Spanish tax ID (NIF)', required: true);
        }

        if (blank($name)) {
            $name = text('The customer\'s name, as AEAT knows it', required: true);
        }

        return [$taxId, $name];
    }

    /**
     * The customer the app holds for the invoice.
     */
    protected function customer(Model&VerifactuInvoice $invoice): string
    {
        $request = $invoice->toVerifactuRequest();

        // A Spanish customer goes by tax ID, a foreign one by their document.
        $id = Arr::string($request, 'recipient.tax_id', Arr::string($request, 'recipient.id', ''));

        return Arr::string($request, 'recipient.name', '')." ($id)";
    }
}
