<?php

declare(strict_types=1);

namespace Vlec\Verifactu\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use InvalidArgumentException;
use Vlec\Verifactu\Console\Commands\Concerns\FindsInvoices;
use Vlec\Verifactu\Exceptions\VerifactuException;

use function Laravel\Prompts\text;

#[Signature('verifactu:correct {invoice : The invoice\'s uuid on the service, or its model key} {--description= : The record\'s new description}')]
#[Description('Send AEAT a new record of an invoice: with a new description, or unchanged after a technical rejection')]
class CorrectCommand extends Command
{
    use FindsInvoices;

    public function handle(): int
    {
        $invoice = $this->findInvoice($this->input()->string('invoice')->toString());

        if ($invoice === null) {
            $this->components->error('There is no invoice with that uuid or key.');

            return self::FAILURE;
        }

        if ($invoice->isNotOnVerifactu()) {
            $this->components->error('The invoice is not on Verifactu yet: send it with sendToVerifactu() first.');

            return self::FAILURE;
        }

        $description = $this->input()->string('description')->toString();

        // An empty --description= answers the question: send the record unchanged.
        if ($this->option('description') === null && $this->input->isInteractive()) {
            $description = text('The record\'s new description', hint: 'Leave it empty to send the record again unchanged.');
        }

        // Without a description, the record is sent again unchanged.
        if (blank($description)) {
            $description = null;
        }

        try {
            $invoice->correctOnVerifactu($description);
        } catch (VerifactuException|InvalidArgumentException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->components->info('The invoice has a new record, pending at AEAT.');

        return self::SUCCESS;
    }
}
