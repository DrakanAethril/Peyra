<?php

declare(strict_types=1);

namespace App\Service\Accounting\Control;

/**
 * One anomaly a control found (step 5.7): its sentence, and what it is about so that the screen can
 * lead there - an account (its number), a third party (its code) or an entry (its id).
 */
final readonly class Anomaly
{
    public const string ACCOUNT = 'account';
    public const string THIRD_PARTY = 'third_party';
    public const string ENTRY = 'entry';

    public function __construct(
        public string $text,
        public ?string $subject = null,
        public ?string $reference = null,
    ) {
    }
}
