<?php

declare(strict_types=1);

namespace App\Service\Tax\Liasse;

use App\Entity\Dossier\Dossier;
use App\Entity\Dossier\Exercise;
use App\Entity\Identity\User;
use App\Entity\Tax\CorporateTaxReturn;
use App\Entity\Tax\LiasseFiling;
use App\Enum\Audit\AuditAction;
use App\Enum\Dossier\ProfitTaxRegime;
use App\Repository\Tax\CorporateTaxReturnRepository;
use App\Repository\Tax\LiasseFilingRepository;
use App\Service\Audit\AuditTrail;
use App\Service\Regulatory\RegulatoryReader;
use App\Service\Shared\Portal\PortalFault;
use App\Service\Tax\Corporate\CorporateTaxBooks;
use App\Service\Tax\Corporate\CorporateTaxReturns;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The one door of the tax return of the régime réel normal (step 3.7b; design-ux.md § 3.2 « Liasse
 * fiscale »): the 2065, 2050, 2051, 2052 and 2053 of the corporate tax's exercise (CorporateTaxReturns,
 * the inventory's), fed from its financial statements through the chart's correspondence (LiasseFeed)
 * at G, B and A, typed at « Aucun filet »; a case typed keeps its justification on the exercise's
 * CorporateTaxReturn; the 2058-A, B and C are the corporate tax's, taken up whole. « Télédéclarer » files
 * it on the simulated portal (LiasseFilingControls), which freezes what it declared (LiasseFiling).
 * Runs inside the dossier's context; the caller flushes. Nothing leaves Peyra.
 */
final readonly class Liasses
{
    public function __construct(
        private CorporateTaxReturns $corporate,
        private CorporateTaxBooks $books,
        private CorporateTaxReturnRepository $returns,
        private LiasseFilingRepository $filings,
        private LiasseMappings $mappings,
        private LiasseAnnexBooks $annex,
        private RegulatoryReader $regulatory,
        private AuditTrail $audit,
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function exercise(Dossier $dossier): ?Exercise
    {
        return $this->corporate->exercise($dossier);
    }

    /** The liasse of the régime réel normal at the corporate tax only: the others (2031, 2033) are not built. */
    public function isBuiltFor(Dossier $dossier): bool
    {
        return ProfitTaxRegime::CorporateRealNormal === $dossier->getCompany()->getProfitTaxRegime();
    }

    /**
     * The exercise's tax return at the dossier's date; null when its chart has no financial statements or
     * no correspondence. `$feeds`: the cases start from the books (G, B, A); `$prefill2058`: the corporate
     * tax's own level (CorporateTaxReturns).
     */
    public function workbench(Dossier $dossier, Exercise $exercise, bool $feeds, bool $prefill2058): ?LiasseWorkbench
    {
        $corporate = $this->corporate->workbench($dossier, $exercise, $prefill2058);
        $mapping = $this->mappings->for($dossier->getChartCode());
        $report = null === $corporate || null === $mapping ? null : $this->books->report($dossier, $exercise);
        if (null === $corporate || null === $mapping || null === $report) {
            return null;
        }
        $filing = $this->filings->findOne($dossier, $exercise);
        $disposals = $this->annex->disposals($dossier, $exercise);
        $lines2059 = [];
        foreach ($disposals as $disposal) {
            $lines2059[$disposal->code] = ['key' => $disposal->code, 'label' => $disposal->label];
        }
        if (null !== $filing) {
            // A filed return keeps the 2059-A it declared, whatever the register says since.
            $declared2059 = [];
            foreach (LiasseForms::disposalsIn($filing->getDeclared()) as $line) {
                $declared2059[$line['key']] = $lines2059[$line['key']] ?? $line;
            }
            $lines2059 = $declared2059;
        }
        $forms = LiasseForms::of($this->regulatory->of($dossier)->at($exercise->getEndsOn()), array_values($lines2059));
        $fedDisposals = array_values(array_filter($disposals, static fn (LiasseDisposal $disposal): bool => isset($lines2059[$disposal->code])));
        $annex = null === $mapping->annex ? null : $this->annex->feed($dossier, $exercise, $mapping->annex, $report, $fedDisposals);
        $feed = LiasseFeed::compute($forms, $mapping, $report, $annex);
        $typed = $this->returns->findOne($dossier, $exercise)?->getLiasseLines() ?? [];

        $fed2065 = [
            'normal' => $corporate->tax->normalBase,
            'reduced' => $corporate->tax->reducedBase,
            'loss' => $corporate->result->result('to_carry'),
        ];
        if (null !== $filing) {
            $values = $filing->getDeclared();
            $declared = array_intersect_key($values, array_flip($forms->enteredCodes()));
        } else {
            $declared = [];
            foreach ($forms->enteredCodes() as $code) {
                $declared[$code] = $typed[$code]['amount'] ?? ($feeds ? ($feed->values[$code] ?? 0) : 0);
            }
            $given = $declared + $corporate->result->values;
            foreach ($fed2065 as $role => $amount) {
                $key = LiasseWorkbench::key2065($role);
                $given[$key] = $feeds ? $amount : ($typed[$key]['amount'] ?? 0);
            }
            $values = LiasseCalculator::complete($forms, $given);
        }

        return new LiasseWorkbench($exercise, $corporate, $forms, $mapping, $feed, $feeds, $typed, $declared, $fed2065, $values, LiasseCalculator::checks($forms, $values), $filing);
    }

    /**
     * « Enregistrer » (F10): the cases a view sent, read whole - each amount in whole euros (signed but on
     * the 2065), each line's justification -; nothing is kept while one is wrong. Where the cases are fed,
     * a case set back to the books' amount (or emptied) is no longer typed, and a line that departs from
     * the books must say why. A filed return is not changed.
     *
     * @param array<string, string> $amounts case => text typed
     * @param array<string, string> $notes   a line's first case => its justification
     *
     * @return array<string, string> the faults by field; empty when saved
     */
    public function save(Dossier $dossier, LiasseWorkbench $bench, array $amounts, array $notes, User|string $actor): array
    {
        if ($bench->isFiled()) {
            throw new \LogicException('A filed tax return is not changed.');
        }
        $errors = [];
        $lines = [];
        foreach ($bench->forms->lines() as $line) {
            $key = $line->presentCodes()[0];
            $note = trim($notes[$key] ?? '');
            $departs = false;
            foreach ($line->enteredCodes() as $code) {
                if (!\array_key_exists($code, $amounts)) {
                    continue;
                }
                $amount = self::euros($amounts[$code], true);
                if (false === $amount) {
                    $errors['amount_'.$code] = 'Un montant en euros entiers.';
                    continue;
                }
                $books = $bench->feed->values[$code] ?? 0;
                if ($bench->fed && (null === $amount || $amount === $books)) {
                    $lines[$code] = null;
                } elseif (!$bench->fed && null === $amount) {
                    $lines[$code] = null;
                } else {
                    $lines[$code] = ['amount' => (int) $amount, 'note' => $note];
                    $departs = $departs || $bench->fed;
                }
            }
            if (mb_strlen($note) > 255) {
                $errors['note_'.$key] = 'La justification tient en 255 caractères.';
            } elseif ($departs && '' === $note) {
                $errors['note_'.$key] = 'Une case qui s’écarte de la comptabilité se justifie.';
            }
        }
        if (!$bench->fed) {
            foreach (LiasseForms::RESULT_2065 as $role) {
                $key = LiasseWorkbench::key2065($role);
                if (\array_key_exists($key, $amounts)) {
                    $amount = self::euros($amounts[$key], false);
                    if (false === $amount) {
                        $errors['amount_'.$key] = 'Un montant en euros entiers, positif ou nul.';
                    } else {
                        $lines[$key] = null === $amount ? null : ['amount' => $amount, 'note' => ''];
                    }
                }
            }
        }
        if ([] !== $errors) {
            return $errors;
        }

        $this->returnOf($dossier, $bench)->recordLiasseLines($lines);
        $this->audit->inDossier($dossier, AuditAction::LiasseChanged, $actor, \sprintf('Liasse fiscale de l’exercice %s enregistrée.', $bench->exercise->getCode()), ['dossier' => $dossier->getId(), 'exercise' => $bench->exercise->getCode(), 'cases' => array_keys(array_filter($lines))]);

        return [];
    }

    /**
     * « Télédéclarer »: the return checked by the portal on the dossier's date.
     *
     * @return LiasseFiling|list<PortalFault> the acknowledgement, or the motives of the rejection (nothing written)
     */
    public function file(Dossier $dossier, LiasseWorkbench $bench, User|string $by): LiasseFiling|array
    {
        if ($bench->isFiled()) {
            throw new \LogicException('This tax return is already filed.');
        }
        $on = $dossier->getDossierDate();
        $faults = LiasseFilingControls::check($bench->forms, $bench->values, $bench->exercise->getEndsOn(), $on);
        if ([] !== $faults) {
            return $faults;
        }
        $notes = [];
        foreach ($bench->typed as $code => $line) {
            if ('' !== $line['note']) {
                $notes[$code] = $line['note'];
            }
        }
        $number = \sprintf('2065-%s-%06d', $on->format('Y'), $this->filings->countOfDossier($dossier) + 1);
        $filing = new LiasseFiling($this->returnOf($dossier, $bench), $number, $on, $bench->values, $notes);
        $this->entityManager->persist($filing);
        $this->audit->inDossier($dossier, AuditAction::LiasseFiled, $by, \sprintf('Liasse fiscale de l’exercice %s déposée sur le portail fiscal (accusé %s)', $bench->exercise->getCode(), $number), ['exercise' => $bench->exercise->getCode(), 'receipt' => $number]);

        return $filing;
    }

    /** @return list<LiasseFiling> the dossier's filings, the latest first */
    public function history(Dossier $dossier): array
    {
        return $this->filings->findOfDossier($dossier);
    }

    private function returnOf(Dossier $dossier, LiasseWorkbench $bench): CorporateTaxReturn
    {
        $return = $bench->corporate->return ?? $this->returns->findOne($dossier, $bench->exercise);
        if (null === $return) {
            $return = new CorporateTaxReturn($dossier, $bench->exercise);
            $this->entityManager->persist($return);
        }

        return $return;
    }

    /** Whole euros typed (spaces and the narrow no-break space allowed, « − » or « - » when signed): null when empty, false when not an amount. */
    private static function euros(string $text, bool $signed): int|false|null
    {
        $text = trim(str_replace([' ', "\u{202F}", "\u{00A0}", "\u{2212}"], ['', '', '', '-'], $text));
        if ('' === $text) {
            return null;
        }

        return 1 === preg_match($signed ? '/^-?\d{1,12}$/' : '/^\d{1,12}$/', $text) ? (int) $text : false;
    }
}
