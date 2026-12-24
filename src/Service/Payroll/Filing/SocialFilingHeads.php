<?php

declare(strict_types=1);

namespace App\Service\Payroll\Filing;

use App\Enum\Payroll\SocialFilingNature;

/**
 * The filings of one dossier, pure (lot 13, step 13.5): those in force - accepted, and not replaced by another accepted
 * one -, what each took the place of, and the rejections left without a follow-up. One reading for the correction, the
 * tasks a mission ticks and Classe › Déclarations.
 */
final readonly class SocialFilingHeads
{
    /** @param list<SocialFilingHead> $filings oldest first */
    public function __construct(public array $filings)
    {
    }

    /** @return list<SocialFilingHead> */
    public function inForce(): array
    {
        $replaced = [];
        foreach ($this->filings as $filing) {
            if ($filing->accepted && null !== $filing->replacesNumber) {
                $replaced[$filing->replacesNumber] = true;
            }
        }

        return array_values(array_filter($this->filings, static fn (SocialFilingHead $filing): bool => $filing->accepted && !isset($replaced[$filing->number])));
    }

    /** The DSN in force of the latest month declared. */
    public function lastMonthly(): ?SocialFilingHead
    {
        $last = null;
        foreach ($this->inForce() as $filing) {
            if (SocialFilingNature::Monthly === $filing->nature && (null === $last || $filing->periodStart > $last->periodStart)) {
                $last = $filing;
            }
        }

        return $last;
    }

    /** @return list<SocialFilingHead> the events in force, as they were reported */
    public function eventsInForce(): array
    {
        return array_values(array_filter($this->inForce(), static fn (SocialFilingHead $filing): bool => SocialFilingNature::Monthly !== $filing->nature));
    }

    /** @return list<SocialFilingHead> the filings that one took the place of, one after the other, oldest first */
    public function replacedBy(SocialFilingHead $filing): array
    {
        $byNumber = array_column($this->filings, null, 'number');
        $replaced = [];
        while (null !== $filing->replacesNumber && isset($byNumber[$filing->replacesNumber]) && !isset($replaced[$filing->replacesNumber])) {
            $filing = $byNumber[$filing->replacesNumber];
            $replaced[$filing->number] = $filing;
        }

        return array_reverse(array_values($replaced));
    }

    /** Whether an event of the same nature, of whichever employee, was accepted after that one: the wrong employee named first is no report to make. */
    public function isTakenUp(SocialFilingHead $rejected): bool
    {
        $after = \array_slice($this->filings, 1 + (int) array_search($rejected, $this->filings, true));

        return SocialFilingNature::Monthly !== $rejected->nature && array_any($after, static fn (SocialFilingHead $filing): bool => $filing->accepted && $filing->nature === $rejected->nature);
    }

    /** @return list<SocialFilingHead> the rejections no later filing of the same thing, accepted, answered */
    public function leftRejected(): array
    {
        $left = [];
        foreach ($this->filings as $filing) {
            if ($filing->accepted) {
                unset($left[$filing->subject()]);
            } else {
                $left[$filing->subject()][] = $filing;
            }
        }

        return array_merge(...array_values($left));
    }
}
