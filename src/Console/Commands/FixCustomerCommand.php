<?php

declare(strict_types=1);

namespace Vlec\Verifactu\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use InvalidArgumentException;
use Vlec\Verifactu\Console\Commands\Concerns\AsksForCustomers;
use Vlec\Verifactu\Console\Commands\Concerns\FindsInvoices;
use Vlec\Verifactu\Contracts\CorrectsCustomers;

#[Signature('verifactu:fix-customer
    {invoice : An invoice of the customer\'s: its number as printed, its uuid on the service, or its model key}
    {--tax-id= : The customer\'s right Spanish tax ID}
    {--name= : The customer\'s right name, as AEAT knows it}')]
#[Description('Correct an invoice\'s customer in the app, so the invoices made from now on go out to them')]
class FixCustomerCommand extends Command
{
    use AsksForCustomers;
    use FindsInvoices;

    public function handle(): int
    {
        try {
            return $this->fix();
        } catch (InvalidArgumentException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }
    }

    protected function fix(): int
    {
        $id = $this->input()->string('invoice')->toString();
        $invoice = $this->findInvoice($id);

        if (! $invoice instanceof CorrectsCustomers) {
            $this->components->error('Implement '.CorrectsCustomers::class.' on '.$invoice::class.' to correct a customer.');

            return self::FAILURE;
        }

        $this->components->twoColumnDetail('Invoice', $id);
        $this->components->twoColumnDetail('Customer', $this->customer($invoice));

        [$taxId, $name] = $this->askForCustomer();

        $invoice->correctCustomer($taxId, $name);

        $this->components->info("Corrected the customer of $id to $name ($taxId). Invoices made from now on go out to them.");

        if ($invoice->isOnVerifactu()) {
            $this->components->bulletList(["To fix the invoice itself: php artisan verifactu:fix-invoice $id"]);
        }

        return self::SUCCESS;
    }
}
