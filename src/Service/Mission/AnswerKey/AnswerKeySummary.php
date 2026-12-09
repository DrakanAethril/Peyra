<?php

declare(strict_types=1);

namespace App\Service\Mission\AnswerKey;

use App\Entity\Mission\Mission;
use App\Enum\Mission\BuiltMissionPlay;
use App\Repository\Mission\MissionAnswerKeyRepository;
use App\Service\Shared\Money;

/**
 * A mission's answer key as the connector's `mission_get` reads it (conception § 17.13.1, step 10.16a), for the mission's
 * author alone (the caller asks MissionVoter::EDIT): where it stands (`playing` or `failed` while Peyra plays the gestures of a
 * mission `mission_create` wrote, `none`, `in_progress`, `to_review` - recorded by Peyra, waiting for « J'ai relu le
 * corrigé » -, `reviewed`), and once recorded what the Corrigé tab shows - each pièce with the state it was left in and the entry expected for it, the
 * entries no pièce carries, the tolerances. Amounts as texts of euros. Never a student's dossier.
 */
final readonly class AnswerKeySummary
{
    /** The entries listed at most; the count says how many there are. */
    public const int ENTRIES = 60;

    public function __construct(private MissionAnswerKeyRepository $answerKeys)
    {
    }

    /** @return array<string, mixed> */
    public function of(Mission $mission): array
    {
        if (BuiltMissionPlay::Waiting === $mission->getBuiltPlay()) {
            return ['state' => 'playing', 'stateLabel' => 'Peyra joue le corrigé à partir des gestes (`answer`) ; relis `mission_get` dans un moment'];
        }
        if (BuiltMissionPlay::Failed === $mission->getBuiltPlay()) {
            return ['state' => 'failed', 'stateLabel' => 'Le jeu du corrigé s’est arrêté sur un refus : corrige la mission (`mission_update`)', 'errors' => $mission->getBuiltFailure()];
        }
        $answerKey = $this->answerKeys->findOneByMission($mission);
        if (null === $answerKey) {
            return ['state' => 'none', 'stateLabel' => 'Pas de corrigé'];
        }
        if (!$answerKey->isRecorded()) {
            return ['state' => 'in_progress', 'stateLabel' => 'Corrigé en cours, pas encore enregistré'];
        }
        $entries = $answerKey->getEntries();
        $entry = static fn (array $one): array => [
            'journal' => $one['journal'],
            'date' => $one['date'],
            'document' => $one['document'],
            'label' => $one['label'],
            'lines' => array_map(static fn (array $line): array => array_filter([
                'account' => $line['account'],
                'thirdParty' => $line['thirdParty'],
                'debit' => 0 === $line['debit'] ? null : (string) Money::cents($line['debit'])->toDecimal(),
                'credit' => 0 === $line['credit'] ? null : (string) Money::cents($line['credit'])->toDecimal(),
                'optional' => $line['optional'] ? true : null,
            ], static fn (mixed $value): bool => null !== $value), $one['lines']),
        ];
        $carried = [];
        $pieces = [];
        foreach ($answerKey->getPieces() as $piece) {
            $expected = null === $piece['entry'] ? null : ($entries[$piece['entry']] ?? null);
            if (null !== $piece['entry']) {
                $carried[$piece['entry']] = true;
            }
            $pieces[] = [
                'number' => $piece['number'],
                'thirdParty' => $piece['thirdParty'],
                'duplicate' => $piece['duplicate'],
                'state' => $piece['state'],
                'entry' => null === $expected ? null : $entry($expected),
            ];
        }
        $others = [];
        foreach ($entries as $index => $one) {
            if (!isset($carried[$index])) {
                $others[] = $entry($one);
            }
        }

        return [
            'state' => $answerKey->awaitsReview() ? 'to_review' : 'reviewed',
            'stateLabel' => $answerKey->awaitsReview() ? 'Corrigé enregistré par Peyra à partir des gestes de Claude, à relire par l’enseignant dans Peyra (« J’ai relu le corrigé ») avant le don' : 'Corrigé enregistré et relu',
            'recordedAt' => $answerKey->getRecordedAt()?->format(\DATE_ATOM),
            'reviewedAt' => $answerKey->getReviewedAt()?->format(\DATE_ATOM),
            'entries' => \count($entries),
            'pieces' => $pieces,
            'otherEntries' => \array_slice($others, 0, self::ENTRIES),
            'queries' => array_keys($answerKey->getQueries()),
            'tolerances' => ['equivalentAccounts' => $answerKey->getEquivalentAccounts(), 'dateWindowDays' => $answerKey->getDateWindowDays()],
        ];
    }
}
