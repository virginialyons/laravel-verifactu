<?php

declare(strict_types=1);

namespace Vlec\Verifactu\Console\Commands\Concerns;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\MultipleRecordsFoundException;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Vlec\Verifactu\Contracts\VerifactuInvoice;

trait FindsInvoices
{
    /**
     * The invoice with this uuid on the service, or else with this number as
     * printed, or else with this model key.
     *
     * @throws InvalidArgumentException when no invoice has it, or more than one has the number
     */
    protected function findInvoice(string $id): Model&VerifactuInvoice
    {
        /** @var class-string<Model&VerifactuInvoice> $model */
        $model = config()->string('verifactu.model');

        // Only a uuid is looked up in the uuid column, which some databases type as one.
        if (Str::isUuid($id)) {
            $invoice = $model::query()->firstWhere(config()->string('verifactu.columns.uuid'), $id);

            if ($invoice !== null) {
                return $invoice;
            }
        }

        try {
            return $model::query()->where(config()->string('verifactu.columns.invoice_number'), $id)->sole();
        } catch (ModelNotFoundException) {
            // Not a number the app holds: it may be a key.
        } catch (MultipleRecordsFoundException) {
            throw new InvalidArgumentException("More than one invoice has the number $id. Run the command with its uuid on the service instead.");
        }

        // MySQL would read "1993c4e-…" as key 1993: an integer key is only ever digits.
        $isKey = Collection::make(['int', 'integer'])->doesntContainStrict(new $model()->getKeyType()) || Str::isMatch('/\A\d+\z/', $id);

        if ($isKey) {
            $invoice = $model::query()->find($id);

            if ($invoice !== null) {
                return $invoice;
            }
        }

        throw new InvalidArgumentException('There is no invoice with that number, uuid or key.');
    }
}
