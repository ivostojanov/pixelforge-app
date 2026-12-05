<?php

namespace App\Enums;

enum CreditTransactionType: string
{
    /** Fake "Buy credits" purchase. */
    case Purchase = 'purchase';

    /** The maximum price, reserved when a generation is submitted. */
    case Hold = 'hold';

    /** The hold, given back once the generation is final. */
    case Release = 'release';

    /** The actual price of a succeeded generation. Recorded exactly once. */
    case Charge = 'charge';
}
