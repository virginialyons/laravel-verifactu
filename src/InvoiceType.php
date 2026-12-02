<?php

declare(strict_types=1);

namespace Vlec\Verifactu;

/**
 * The AEAT invoice types the builder issues.
 */
enum InvoiceType: string
{
    case Full = 'F1';
    case Simplified = 'F2';
    case ReplacesSimplified = 'F3';
    case Corrective = 'R1';

    /**
     * Any other correction, such as the customer.
     */
    case CorrectiveOther = 'R4';

    case CorrectiveOfSimplified = 'R5';

    public function isCorrective(): bool
    {
        return match ($this) {
            self::Corrective, self::CorrectiveOther, self::CorrectiveOfSimplified => true,
            default => false,
        };
    }
}
