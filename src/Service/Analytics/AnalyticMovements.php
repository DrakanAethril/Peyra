<?php

declare(strict_types=1);

namespace App\Service\Analytics;

use App\Entity\Analytics\AnalyticMovement;
use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Enum\Analytics\AnalyticMovementKind;
use App\Enum\Audit\AuditAction;
use App\Repository\Accounting\AccountRepository;
use App\Repository\Analytics\AnalyticSectionRepository;
use App\Repository\Dossier\PeriodRepository;
use App\Service\Audit\AuditTrail;
use App\Service\Shared\AmountParseError;
use App\Service\Shared\AmountParser;
use App\Service\Shared\DateValue;
use App\Service\Shared\FrenchFormat;
use App\Service\Shared\Money;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The one door of the analytic operations (lot 5, step 5.1), the analytic accounting's own: a
 * reventilation (charges of a class-6 account moved between the sections of one axis, its lines
 * summing to zero), a charge supplétive (positive charges on sections), a difference of
 * incorporation (charges added, or taken away when negative). The general accounting never sees
 * them. Each is checked whole, its faults by field; recorded or deleted in the dossier's trail.
 */
final readonly class AnalyticMovements
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private AnalyticSectionRepository $sections,
        private AccountRepository $accounts,
        private PeriodRepository $periods,
        private AuditTrail $auditTrail,
    ) {
    }

    /**
     * @param list<array<string, string>> $rows each `section` (a code) and `amount` (as typed); empty rows skipped
     *
     * @return array<string, string> faults by field (`date`, `label`, `account`, `lines`, `line.<i>`), empty when recorded
     */
    public function record(Dossier $dossier, AnalyticMovementKind $kind, string $dateIso, string $label, string $accountNumber, array $rows, User|string $actor): array
    {
        $errors = [];
        $date = DateValue::parse($dateIso);
        if (null === $date) {
            $errors['date'] = 'Indiquez la date de l’opération.';
        } elseif (null === $this->periods->findAt($dossier, $date)) {
            $errors['date'] = \sprintf('Le %s n’est dans aucun exercice du dossier.', $date->format('d/m/Y'));
        }
        $label = trim($label);
        if ('' === $label) {
            $errors['label'] = 'Indiquez le libellé.';
        } elseif (mb_strlen($label) > 200) {
            $errors['label'] = 'Un libellé tient en 200 caractères.';
        }

        $account = null;
        $accountNumber = trim($accountNumber);
        if ('' !== $accountNumber) {
            $account = $this->accounts->findOneByNumber($dossier, $accountNumber);
            if (null === $account) {
                $errors['account'] = \sprintf('Le compte %s n’est pas dans le plan du dossier.', $accountNumber);
            } elseif (6 !== $account->getClassDigit()) {
                $errors['account'] = 'Une opération analytique porte sur un compte de charges (classe 6).';
            } elseif (AnalyticMovementKind::Supplementary === $kind) {
                $errors['account'] = 'Une charge supplétive n’est dans aucun compte de la comptabilité générale : laissez le compte vide.';
            }
        } elseif ($kind->needsAccount()) {
            $errors['account'] = 'Indiquez le compte de charges dont les montants changent de section.';
        }

        $lines = [];
        $axes = [];
        $seen = [];
        foreach ($rows as $index => $row) {
            $code = mb_strtoupper($row['section'] ?? '');
            $typed = $row['amount'] ?? '';
            if ('' === $code && '' === $typed) {
                continue;
            }
            $section = '' === $code ? null : $this->sections->findOneBy(['dossier' => $dossier, 'code' => $code]);
            if (null === $section) {
                $errors['line.'.$index] = '' === $code ? 'Choisissez la section.' : \sprintf('%s n’est pas une section du dossier.', $code);
                continue;
            }
            try {
                $amount = AmountParser::parse($typed);
            } catch (AmountParseError $error) {
                $errors['line.'.$index] = $error->getMessage();
                continue;
            }
            if ($amount->isZero()) {
                $errors['line.'.$index] = 'Indiquez un montant.';
            } elseif ($amount->isNegative() && AnalyticMovementKind::Supplementary === $kind) {
                $errors['line.'.$index] = 'Une charge supplétive s’ajoute aux sections : son montant est positif.';
            } elseif (isset($seen[$code])) {
                $errors['line.'.$index] = \sprintf('La section %s est nommée deux fois.', $code);
            }
            $seen[$code] = true;
            $axes[$section->getAxis()->getCode()] = true;
            $lines[] = ['section' => $section, 'amount' => $amount];
        }

        $lineFaults = [] !== array_filter(array_keys($errors), static fn (string $key): bool => str_starts_with($key, 'line.'));
        if ([] === $lines && !$lineFaults) {
            $errors['lines'] = 'Indiquez au moins une section et son montant.';
        } elseif (\count($axes) > 1) {
            $errors['lines'] = 'Une opération analytique porte sur les sections d’un seul axe.';
        } elseif (AnalyticMovementKind::Reallocation === $kind && [] !== $lines) {
            $total = Money::sum(array_map(static fn (array $line): Money => $line['amount'], $lines));
            if (\count($lines) < 2) {
                $errors['lines'] = 'Une reventilation retire d’une section ce qu’elle porte à d’autres : deux lignes au moins.';
            } elseif (!$total->isZero()) {
                $errors['lines'] = \sprintf('Une reventilation déplace des charges sans en créer : ses lignes font %s au lieu de 0.', FrenchFormat::amount($total));
            }
        }
        if ([] === $errors && null !== $date) {
            $movement = new AnalyticMovement($dossier, $kind, $date, $label, $account, $lines);
            $this->entityManager->persist($movement);
            $this->entityManager->flush();
            $this->auditTrail->inDossier($dossier, AuditAction::AnalyticMovementRecorded, $actor, \sprintf('%s du %s : %s', $kind->label(), $date->format('d/m/Y'), $label), ['dossier' => $dossier->getId(), 'movement' => $movement->getId()]);
            $this->entityManager->flush();
        }

        return $errors;
    }

    public function delete(AnalyticMovement $movement, User|string $actor): void
    {
        $dossier = $movement->getDossier();
        $this->auditTrail->inDossier($dossier, AuditAction::AnalyticMovementDeleted, $actor, \sprintf('%s du %s supprimée : %s', $movement->getKind()->label(), $movement->getMovementDate()->format('d/m/Y'), $movement->getLabel()), ['dossier' => $dossier->getId(), 'movement' => $movement->getId()]);
        $this->entityManager->remove($movement);
        $this->entityManager->flush();
    }
}
