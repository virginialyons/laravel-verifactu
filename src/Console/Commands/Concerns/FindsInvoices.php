<?php

declare(strict_types=1);

namespace Vlec\Verifactu\Console\Commands\Concerns;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Vlec\Verifactu\Contracts\VerifactuInvoice;

trait FindsInvoices
{
    /**
     * The invoice with this uuid on the service, as the service shows it,
     * or else with this model key.
     */
    protected function findInvoice(string $id): (Model&VerifactuInvoice)|null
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

        // MySQL would read "1993c4e-…" as key 1993: an integer key is only ever digits.
        if (Collection::make(['int', 'integer'])->containsStrict(new $model()->getKeyType()) && ! Str::isMatch('/\A\d+\z/', $id)) {
            return null;
        }

        return $model::query()->find($id);
    }
}
