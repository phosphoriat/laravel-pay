<?php

declare(strict_types=1);

namespace App\Enums;

enum BankResult
{
    case SETTLED;
    case REJECTED;
    case NOT_FOUND;
    case UNCONFIRMED;
}
