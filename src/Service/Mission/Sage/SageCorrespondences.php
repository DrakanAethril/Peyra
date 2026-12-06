<?php

declare(strict_types=1);

namespace App\Service\Mission\Sage;

use App\Entity\Identity\User;
use App\Entity\Mission\Mission;
use App\Entity\Mission\SageMissionCorrespondence;
use App\Enum\Audit\AuditAction;
use App\Enum\Mission\SageCodeKind;
use App\Repository\Mission\SageDepositRepository;
use App\Repository\Mission\SageMissionCorrespondenceRepository;
use App\Service\Accounting\Chart\AccountNumber;
use App\Service\Audit\AuditTrail;
use App\Service\Mission\MissionRefused;
use Doctrine\ORM\EntityManagerInterface;

/**
 * « Correspondances Sage » of a mission (lot 8, step 8.5; conception § 15): the board of the codes
 * met in its deposits, and the teacher's decisions - a code of Sage given another code of the
 * mission's template, or given back to the rule. A decision is remembered for the mission and read
 * by every deposit made after it (SageDeposits); « Réimporter » makes the deposits already received
 * again. The whole form is read before anything is written.
 */
final readonly class SageCorrespondences
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private SageMissionCorrespondenceRepository $rows,
        private SageDepositRepository $deposits,
        private DossierPlanReader $reader,
        private AuditTrail $auditTrail,
    ) {
    }

    public function reading(Mission $mission): SageCorrespondenceReading
    {
        $reports = array_map(static fn ($deposit): array => $deposit->getReport(), $this->deposits->findLatestOfMission((int) $mission->getId()));

        return SageCorrespondenceBoard::of($reports, $this->rows->decisionsFor($mission));
    }

    /** The mission's template as the decisions are chosen on, or null when it was deleted. */
    public function modelPlan(Mission $mission): ?DossierPlan
    {
        $template = $mission->getTemplate();

        return null === $template ? null : $this->reader->read($template)[0];
    }

    /**
     * @param array<string, array<string, string>> $typed by kind then code of Sage: the code of the template, or '' for the rule
     *
     * @return int how many decisions changed
     *
     * @throws MissionRefused a code the template does not hold, every fault under its row (« kind:code »), nothing written
     */
    public function save(Mission $mission, array $typed, User $by, \DateTimeImmutable $now): int
    {
        $plan = $this->modelPlan($mission);
        $lines = [];
        foreach ($this->reading($mission)->lines as $line) {
            $lines[$line->kind->value.':'.$line->code] = $line;
        }
        $existing = [];
        foreach ($this->rows->findOfMission($mission) as $row) {
            $existing[$row->getKind()->value.':'.$row->getCode()] = $row;
        }

        $errors = [];
        /** @var array<string, string> $wanted by « kind:code », '' for the rule */
        $wanted = [];
        foreach ($lines as $key => $line) {
            if (!isset($typed[$line->kind->value][$line->code])) {
                continue;
            }
            $text = trim($typed[$line->kind->value][$line->code]);
            if ('' === $text) {
                $wanted[$key] = '';
                continue;
            }
            $target = self::target($line->kind, $text, $plan);
            if (null === $target) {
                $errors[$key] = match ($line->kind) {
                    SageCodeKind::Account => 'Ce compte n’est pas dans le dossier modèle.',
                    SageCodeKind::ThirdParty => 'Ce tiers n’est pas dans le dossier modèle.',
                    SageCodeKind::Journal => 'Ce journal n’est pas dans le dossier modèle.',
                };
                continue;
            }
            $wanted[$key] = $target;
        }
        if ([] !== $errors) {
            throw MissionRefused::of($errors);
        }

        $changed = 0;
        foreach ($wanted as $key => $target) {
            $line = $lines[$key];
            $row = $existing[$key] ?? null;
            if ('' === $target) {
                if (null === $row) {
                    continue;
                }
                $this->entityManager->remove($row);
            } elseif (null === $row) {
                $this->entityManager->persist(new SageMissionCorrespondence($mission, $line->kind, $line->code, $target, $by, $now));
            } elseif ($row->getTarget() !== $target) {
                $row->retarget($target, $by, $now);
            } else {
                continue;
            }
            ++$changed;
            $this->auditTrail->record(AuditAction::SageCorrespondenceDecided, $by, 'mission', (string) $mission->getId(), \sprintf(
                'Mission « %s » : %s « %s » de Sage %s',
                $mission->getTitle(),
                mb_strtolower($line->kind->label()),
                $line->code,
                '' === $target ? 'rendu à la règle' : 'imposé sur '.$target,
            ), ['kind' => $line->kind->value, 'code' => $line->code, 'target' => '' === $target ? null : $target]);
        }
        $this->entityManager->flush();

        return $changed;
    }

    /** The code as the template holds it, or null when it does not. */
    private static function target(SageCodeKind $kind, string $text, ?DossierPlan $plan): ?string
    {
        if (null === $plan) {
            return null;
        }

        return match ($kind) {
            SageCodeKind::Account => null !== $plan->account($number = AccountNumber::normalize($text)) ? $number : null,
            SageCodeKind::ThirdParty => null !== $plan->thirdParty($code = mb_strtoupper($text)) ? $code : null,
            SageCodeKind::Journal => null !== $plan->journal($code = mb_strtoupper($text)) ? $code : null,
        };
    }
}
