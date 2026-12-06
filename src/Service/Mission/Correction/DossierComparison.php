<?php

declare(strict_types=1);

namespace App\Service\Mission\Correction;

use App\Entity\Mission\SageDeposit;

/**
 * A student's dossier compared with the answer key of the mission it plays (step 2.11a): the
 * entries' gaps, the pièces' findings and gaps, whether it was read at the « Rendu » point (else as
 * it stands now), and the student's entries the comparison read, by id, for the screen to show
 * what was entered against what was expected.
 *
 * A copy of a mission played on Sage (step 8.7) is read in its latest deposit made (`sageDeposit`),
 * which stands for its « Rendu »; its pièces are not compared, and a third party counts on the
 * collective accounts only (`thirdPartyAccounts`): Peyra's FEC names none on a general account, so
 * the dossier Sage was prepared from lacks them there.
 *
 * @phpstan-import-type EntryRow from \App\Service\Mission\AnswerKey\AnswerKeyReading
 */
final readonly class DossierComparison
{
    /**
     * @param array<int, EntryRow> $submittedEntries
     * @param list<string>|null    $thirdPartyAccounts the accounts on which a third party counts; null: all
     */
    public function __construct(
        public EntryComparison $entries,
        public PieceComparison $pieces,
        public bool $submitted,
        public array $submittedEntries,
        public ?SageDeposit $sageDeposit = null,
        public ?array $thirdPartyAccounts = null,
    ) {
    }

    /** Nothing to say: no gap on the entries nor on the pièces, and every error to find was found. */
    public function isClean(): bool
    {
        return [] === $this->entries->gaps && [] === $this->pieces->gaps && $this->pieces->spotted() === $this->pieces->toFind();
    }

    /**
     * Lines as this comparison read them: the third party dropped where it does not count.
     *
     * @template L of array{account: string, thirdParty: ?string, ...}
     *
     * @param list<L> $lines
     *
     * @return list<L>
     */
    public function comparedLines(array $lines): array
    {
        return self::thirdPartiesOn($lines, $this->thirdPartyAccounts);
    }

    /**
     * Each line's third party kept on the accounts named, dropped elsewhere; every line as it is when
     * no account is named.
     *
     * @template L of array{account: string, thirdParty: ?string, ...}
     *
     * @param list<L>           $lines
     * @param list<string>|null $accounts
     *
     * @return list<L>
     */
    public static function thirdPartiesOn(array $lines, ?array $accounts): array
    {
        if (null === $accounts) {
            return $lines;
        }
        foreach ($lines as $i => $line) {
            if (!\in_array($line['account'], $accounts, true)) {
                $line['thirdParty'] = null;
                $lines[$i] = $line;
            }
        }

        return $lines;
    }
}
