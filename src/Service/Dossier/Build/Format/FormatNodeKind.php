<?php

declare(strict_types=1);

namespace App\Service\Dossier\Build\Format;

/** What a FormatNode holds. */
enum FormatNodeKind
{
    case Object;
    case List;
    case Map;
    case Union;
    case Text;
    case Code;
    case Amount;
    case SignedAmount;
    case Quantity;
    case Rate;
    case Date;
    case Month;
    case Integer;
    case Boolean;
    case Choice;
    case Account;
}
