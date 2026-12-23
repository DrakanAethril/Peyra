<?php

declare(strict_types=1);

namespace App\Service\Payroll\Filing;

use App\Entity\Payroll\Employee;
use App\Entity\Payroll\SocialFiling;
use App\Enum\Payroll\SocialFilingNature;

/**
 * An event about to be reported (lot 13, §§ 2.2 and 6.6), as SocialEventReader reads it at the dossier's date: whose, what
 * Peyra knows of it, why nothing leaves - at every assistance level -, and once the form is right what the filing would
 * say, by when it was expected and what the portal would answer.
 */
final readonly class EventSheet
{
    /**
     * @param ?SocialFiling       $replaces  the filing in force this one takes the place of
     * @param ?SocialFiling       $last      the last filing of that nature about that employee
     * @param list<SocialAnomaly> $anomalies
     */
    public function __construct(
        public SocialFilingNature $nature,
        public \DateTimeImmutable $today,
        public ?Employee $employee = null,
        public ?ReportedLeave $leave = null,
        public ?SocialFiling $replaces = null,
        public ?SocialFiling $last = null,
        public ?string $impediment = null,
        public ?FiledEvent $content = null,
        public ?\DateTimeImmutable $dueOn = null,
        public array $anomalies = [],
    ) {
    }

    /** Whether the form is right and nothing stands in the way: what the portal answers is another matter. */
    public function isReady(): bool
    {
        return null === $this->impediment && null !== $this->content && null !== $this->dueOn;
    }
}
