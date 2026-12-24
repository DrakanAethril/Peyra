<?php

declare(strict_types=1);

namespace App\Service\Payroll\Filing;

use App\Repository\Payroll\SocialFilingRepository;
use App\Service\Dossier\ClassDossierRow;
use App\Service\Dossier\DossierContext;

/**
 * Classe › Déclarations' social filings (lot 13, § 6.8, step 13.5): what the class's dossiers filed on the simulated
 * social portal, read across the dossiers the caller may see (DossierVoter::VIEW and PAYROLL_READ are the caller's to
 * ask), in one query, those that filed nothing left out.
 */
final readonly class ClassSocialFilings
{
    public function __construct(private SocialFilingRepository $filings, private DossierContext $context)
    {
    }

    /**
     * @param list<ClassDossierRow> $rows the dossiers the person may see
     *
     * @return list<array{row: ClassDossierRow, monthly: ?SocialFilingHead, events: list<SocialFilingHead>, rejected: list<SocialFilingHead>}>
     */
    public function of(array $rows): array
    {
        $dossiers = array_map(static fn (ClassDossierRow $row) => $row->dossier, $rows);
        $byDossier = [] === $dossiers ? [] : $this->context->across($dossiers, fn (): array => $this->filings->findHeads($dossiers));
        $lines = [];
        foreach ($rows as $row) {
            $filings = $byDossier[(int) $row->dossier->getId()] ?? null;
            if (null !== $filings) {
                $lines[] = ['row' => $row, 'monthly' => $filings->lastMonthly(), 'events' => $filings->eventsInForce(), 'rejected' => $filings->leftRejected()];
            }
        }

        return $lines;
    }
}
