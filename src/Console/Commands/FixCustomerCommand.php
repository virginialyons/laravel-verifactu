<?php

declare(strict_types=1);

namespace Vlec\Verifactu\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use Vlec\Verifactu\Console\Commands\Concerns\FindsInvoices;
use Vlec\Verifactu\Contracts\CorrectsCustomers;
use Vlec\Verifactu\Contracts\VerifactuInvoice;
use Vlec\Verifactu\Exceptions\VerifactuException;
use Vlec\Verifactu\Facades\Verifactu;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\text;

#[Signature('verifactu:fix-customer
    {invoice : The invoice\'s uuid on the service, or its model key}
    {--tax-id= : The customer\'s right Spanish tax ID: the sale was real}
    {--name= : The customer\'s right name, as AEAT knows it}
    {--cancel : Cancel the invoice: it never reached a real customer}')]
#[Description('Fix an invoice AEAT refused for its customer: issue a corrective invoice to the right customer, or cancel it')]
class FixCustomerCommand extends Command
{
    use FindsInvoices;

    public function handle(): int
    {
        if ($this->option('cancel') && $this->givesCustomer()) {
            $this->components->error('Choose one: --tax-id and --name to correct the customer, or --cancel to cancel the invoice.');

            return self::FAILURE;
        }

        $invoice = $this->findInvoice($this->input()->string('invoice')->toString());

        if ($invoice === null) {
            $this->components->error('There is no invoice with that uuid or key.');

            return self::FAILURE;
        }

        if ($invoice->isNotOnVerifactu()) {
            $this->components->error('The invoice is not on Verifactu yet: send it with sendToVerifactu() first.');

            return self::FAILURE;
        }

        try {
            return $this->fix($invoice);
        } catch (VerifactuException|InvalidArgumentException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }
    }

    protected function fix(Model&VerifactuInvoice $invoice): int
    {
        // Refreshed here, not with refreshFromVerifactu(), to read AEAT's error code.
        $answer = Verifactu::getInvoice($invoice->verifactuUuid());
        $invoice->storeVerifactuInvoice($answer);

        $number = Arr::string($answer, 'invoice_number');
        $errorCode = Arr::get($answer, 'aeat.error_code');

        $this->components->twoColumnDetail('Invoice', $number);
        $this->components->twoColumnDetail('Customer', $this->customer($invoice));
        $this->components->twoColumnDetail('Status at AEAT', Arr::string($answer, 'status'));

        if (is_string($errorCode)) {
            $this->showAeatError($invoice, $errorCode);
        }

        if ($this->option('cancel')) {
            return $this->cancel($invoice, $number);
        }

        if ($this->givesCustomer()) {
            return $this->correct($invoice, $number);
        }

        if (! $this->input->isInteractive()) {
            $this->components->error('Without interaction, give --tax-id and --name to correct the customer, or --cancel to cancel the invoice.');

            return self::FAILURE;
        }

        if (confirm('Was the sale real, and did the customer get this invoice?')) {
            return $this->correct($invoice, $number);
        }

        if (! confirm("Cancel $number at AEAT? This can't be undone.", default: false)) {
            $this->components->warn('Nothing was sent.');

            return self::FAILURE;
        }

        return $this->cancel($invoice, $number);
    }

    /**
     * Corrects the customer through the app's hook, then issues the
     * corrective invoice, unless it was issued on an earlier run.
     */
    protected function correct(Model&VerifactuInvoice $invoice, string $number): int
    {
        if (! $invoice instanceof CorrectsCustomers) {
            $this->components->error('Implement '.CorrectsCustomers::class.' on '.$invoice::class.' to correct a customer, or cancel the invoice with --cancel.');

            return self::FAILURE;
        }

        $taxId = $this->input()->string('tax-id')->toString();
        $name = $this->input()->string('name')->toString();

        if (! $this->input->isInteractive() && (blank($taxId) || blank($name))) {
            $this->components->error('Without interaction, give both --tax-id and --name.');

            return self::FAILURE;
        }

        if (blank($taxId)) {
            $taxId = text('The customer\'s Spanish tax ID (NIF)', required: true);
        }

        if (blank($name)) {
            $name = text('The customer\'s name, as AEAT knows it', required: true);
        }

        $corrective = $invoice->correctCustomer($taxId, $name);

        if ($corrective->isOnVerifactu()) {
            $this->components->info("The corrective invoice (R4) of $number was already sent.");
            $this->components->bulletList(['AEAT\'s answer arrives by webhook']);

            return self::SUCCESS;
        }

        $corrective->sendToVerifactu();

        $this->components->info("Corrected the customer to $name ($taxId) and queued the corrective invoice (R4) of $number.");
        $this->components->bulletList(['AEAT\'s answer arrives by webhook']);

        return self::SUCCESS;
    }

    protected function cancel(Model&VerifactuInvoice $invoice, string $number): int
    {
        $invoice->cancelOnVerifactu();

        $this->components->info("Cancelled $number: the cancellation is pending at AEAT.");
        $this->components->bulletList([
            'AEAT\'s answer arrives by webhook',
            'If there was a sale, issue a new invoice to the right customer',
        ]);

        return self::SUCCESS;
    }

    /**
     * Shows AEAT's error with the service's meaning and fix for it, or its
     * default fix for a code it doesn't list, as information only: the
     * service judges what the command sends.
     */
    protected function showAeatError(Model&VerifactuInvoice $invoice, string $code): void
    {
        /** @var array{data: list<array{code: string, fix: ?string, meaning: string}>, default_fix: string} $codes */
        $codes = Verifactu::listAeatErrorCodes();

        $entry = Collection::make($codes['data'])->firstWhere('code', $code);
        $detail = $code;
        $fix = $codes['default_fix'];

        if ($entry !== null) {
            $detail .= ": {$entry['meaning']}";
            $fix = $entry['fix'];
        }

        $this->components->twoColumnDetail('AEAT\'s error', $detail);

        if ($fix !== null) {
            $this->components->twoColumnDetail('The service\'s fix', $fix);
        }

        if ($fix === 'correction') {
            $this->components->bulletList(["To correct it instead: php artisan verifactu:correct {$invoice->verifactuUuid()}"]);
        }
    }

    /**
     * The customer the app holds for the invoice, as it was sent.
     */
    protected function customer(Model&VerifactuInvoice $invoice): string
    {
        $request = $invoice->toVerifactuRequest();

        // A Spanish customer goes by tax ID, a foreign one by their document.
        $id = Arr::string($request, 'recipient.tax_id', Arr::string($request, 'recipient.id', ''));

        return Arr::string($request, 'recipient.name', '')." ($id)";
    }

    protected function givesCustomer(): bool
    {
        return $this->input()->anyFilled(['tax-id', 'name']);
    }
}
