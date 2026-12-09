<?php

declare(strict_types=1);

namespace App\Service\Dossier\Build\Validation;

use App\Enum\Document\DocumentType;
use App\Enum\Document\SlipPlace;
use App\Enum\Dossier\BuildOperationKind;
use App\Enum\Dossier\BuildRefusalCode;
use App\Enum\Dossier\VatRegime;
use App\Enum\Mission\MissionTaskCheck;
use App\Service\Document\Generator\InvoiceCalculator;
use App\Service\Document\Preparation\AnswerKey;
use App\Service\Document\Preparation\PieceReading;
use App\Service\Document\Preparation\SlippedError;
use App\Service\Document\Preparation\SlippedErrors;
use App\Service\Document\Processing\PieceProposals;
use App\Service\Dossier\Build\Format\BuildDocument;
use App\Service\Dossier\Build\Format\BuildFault;
use App\Service\Dossier\Build\Format\BuildRecord;
use App\Service\Dossier\Build\Format\Chunk\CompanyChunk;
use App\Service\Dossier\Build\Format\Chunk\MissionsChunk;
use App\Service\Dossier\Build\Format\Chunk\OpeningChunk;
use App\Service\Dossier\Build\Format\Chunk\PayrollChunk;
use App\Service\Dossier\Build\Format\Chunk\ScenarioChunk;
use App\Service\Shared\DateValue;

/**
 * Family 7 of the validator, the missions (conception § 17.4.2, § 17.3.5, § 17.3.6): a mission dated no earlier than the
 * template's date, its pièces after that date and no later than its own; its tasks' keys unique; its gestures where
 * their prerequisites hold - `vat` on a real VAT regime, `close` last of the answer, the payroll gestures on a dossier that
 * has a payroll and each `payroll_month` on the month to pay next; the errors slipped on values the pièce has, as « Glisser
 * une erreur » takes them (SlippedErrors::refusal() on the pièce's answer key: what the generator prints and the entry
 * Peyra proposes, its expense line on the answer's account); the markers of its texts closed and resolved - a VAT to pay
 * never on a month the scenario leaves undone (`end_state.vat_left`); a `queries`
 * gesture naming the `query` tasks, each with its query. Every `intended_fault` the payroll declared names a mission of
 * the construction. Pure.
 *
 * The SQL of a `queries` gesture is not run here (the validator reads no database): its execution on the dossier's
 * pedagogical base is the installation's (step 10.9).
 */
final class BuildMissionRules
{
    /** The markers of a text (§ 17.3.6), closed list: their name and the shape of what follows. */
    private const array MARKERS = [
        'achat' => '<fournisseur>:<numéro>:ht|tva|ttc',
        'vente' => '<ref>:numero|ht|tva|ttc',
        'solde' => '<compte>[:<auxiliaire>]:<date>',
        'net' => '<matricule>:<AAAA-MM>',
        'tva' => '<AAAA-MM>:a_payer',
        'emprunt' => '<code>:capital_restant:<date>',
    ];

    private const array PAYROLL_GESTURES = ['hire', 'terms', 'exit', 'payroll_month'];

    /** @param list<string> $vatLeft the months whose return the scenario leaves to the student, « 2026-02 » */
    private function __construct(private readonly BuildIndex $index, private readonly BuildPayroll $payroll, private readonly BuildRehearsal $rehearsal, private readonly bool $franchise, private readonly array $vatLeft)
    {
    }

    public static function check(BuildDocument $document, BuildIndex $index, BuildReferences $references, BuildPayroll $payroll): void
    {
        if (!$document->chunk instanceof MissionsChunk) {
            return;
        }
        // A prolonged construction's company is its copy's (BuildBase).
        $company = $references->base?->company->chunk;
        $company = $company instanceof CompanyChunk ? $company : null;
        $intended = [];
        $vatLeft = [];
        foreach ($references->accepted as $accepted) {
            $chunk = $accepted->chunk;
            if ($chunk instanceof ScenarioChunk) {
                // A list of months has no getter of its own: its raw texts are read, the shape having checked each one.
                $left = $chunk->endState()?->raw()['vat_left'] ?? [];
                $vatLeft = array_values(array_filter(\is_array($left) ? $left : [], 'is_string'));
            } elseif ($chunk instanceof CompanyChunk) {
                $company = $chunk;
            } elseif ($chunk instanceof OpeningChunk || $chunk instanceof PayrollChunk) {
                $intended[] = $chunk->intendedFaults;
            }
        }
        if (null === $company) {
            throw new \LogicException('A construction with missions has its company.');
        }
        $rehearsal = new BuildRehearsal($company, $index->accounts);
        foreach ($company->thirdParties->drafts as $i => $draft) {
            $rehearsal->addThirdParty($draft, 'third_parties['.$i.']');
        }
        $rules = new self($index, $payroll, $rehearsal, VatRegime::Franchise === $company->company->company->getVatRegime(), $vatLeft);

        foreach ($document->record->records('missions') as $i => $mission) {
            $rules->mission($mission, 'missions['.$i.']');
        }
        foreach ($intended as $faults) {
            foreach ($faults as $month => $byEmployee) {
                foreach ($byEmployee as $number => $key) {
                    if (!isset($index->missions[$key])) {
                        throw new BuildFault(BuildRefusalCode::IntendedFaultUnknown, 'missions', \sprintf('La carte de %s (%s) déclare un écart voulu par la mission « %s », qu’aucune mission de la construction ne porte.', $number, $month, $key), 'Ajoute la mission qui fait trouver cet écart, avec cette clé, au premier morceau `missions` ; ou reviens au mois de paie (dossier_rewind) pour retirer `intended_fault`.');
                    }
                }
            }
        }
    }

    private function mission(BuildRecord $mission, string $at): void
    {
        $date = $mission->date('date');
        $templateDate = $this->index->dossierDate ?? throw new \LogicException('A dossier date.');
        if ($date < $templateDate) {
            $this->fault(BuildRefusalCode::MissionDate, $at.'.date', \sprintf('La mission se joue le %s, avant la date du modèle (%s).', $date->format('d/m/Y'), $templateDate->format('d/m/Y')), 'Date la mission au jour du modèle ou après : l’enseignant avance la date pour la donner.');
        }
        $pieces = $mission->records('pieces');
        foreach ($pieces as $j => $piece) {
            $day = $piece->date('date');
            if ($day <= $templateDate || $day > $date) {
                $this->fault(BuildRefusalCode::MissionPieceDate, $at.'.pieces['.$j.'].date', \sprintf('La pièce %s est datée du %s : une pièce de mission arrive après la date du modèle (%s) et au plus tard le jour de la mission (%s).', $piece->text('number'), $day->format('d/m/Y'), $templateDate->format('d/m/Y'), $date->format('d/m/Y')), 'Date la pièce entre le lendemain de la date du modèle et la date de la mission.');
            }
        }

        $tasks = [];
        $queryTasks = [];
        foreach ($mission->records('tasks') as $j => $task) {
            $key = $task->text('key');
            if (isset($tasks[$key])) {
                $this->fault(BuildRefusalCode::TaskDuplicate, $at.'.tasks['.$j.'].key', \sprintf('Deux tâches de la mission portent la clé « %s ».', $key), 'Donne à chaque tâche de la mission sa clé.');
            }
            $tasks[$key] = true;
            if (MissionTaskCheck::Query->value === $task->text('check')) {
                $queryTasks[$key] = $j;
            }
        }

        $this->gestures($mission, $at, $queryTasks);
        $this->errors($mission, $at);
        $this->markers($mission, $at, $date);
    }

    /** @param array<array-key, int> $queryTasks the `query` tasks' keys, with their rank */
    private function gestures(BuildRecord $mission, string $at, array $queryTasks): void
    {
        $next = null === $this->index->payrollTo ? $this->index->openStart : $this->index->payrollTo->modify('first day of next month');
        $answered = [];
        foreach (['setup', 'answer'] as $key) {
            $gestures = $mission->records($key);
            foreach ($gestures as $j => $gesture) {
                $here = $at.'.'.$key.'['.$j.']';
                $kind = $gesture->text('gesture');
                if ('vat' === $kind && $this->franchise) {
                    $this->fault(BuildRefusalCode::MissionGesture, $here, 'Le geste `vat` prépare une déclaration de TVA : la société est en franchise en base.', 'Retire `vat` : une société en franchise ne déclare pas de TVA.');
                }
                if ('close' === $kind && ('answer' !== $key || $j !== array_key_last($gestures))) {
                    $this->fault(BuildRefusalCode::MissionGesture, $here, 'Le geste `close` clôt l’exercice : aucun geste ne le suit, et la mise en place (`setup`) ne clôt pas.', 'Mets `close` en dernier du corrigé (`answer`).');
                }
                if (\in_array($kind, self::PAYROLL_GESTURES, true) && !$this->index->hasPayroll) {
                    $this->fault(BuildRefusalCode::MissionGesture, $here, \sprintf('Le geste `%s` est un geste de paie : le dossier n’a pas de paie.', $kind), 'Retire ce geste, ou donne une paie au dossier (`payroll` de l’ouverture).');
                }
                if ('payroll_month' === $kind && null !== $next) {
                    $month = $gesture->date('month');
                    if ($month->format('Y-m') !== $next->format('Y-m')) {
                        $this->fault(BuildRefusalCode::MissionGesture, $here.'.month', \sprintf('Le mois de paie %s n’est pas le mois ouvert : la paie de la construction attend %s.', $month->format('Y-m'), $next->format('Y-m')), 'Un mois de paie de mission suit le dernier mois fait, sans en sauter ; les mois déjà faits sont clos.');
                    }
                    $next = $next->modify('first day of next month');
                }
                if ('queries' === $kind) {
                    foreach (array_keys($gesture->table('queries')) as $task) {
                        if (!isset($queryTasks[(string) $task])) {
                            $this->fault(BuildRefusalCode::MissionQuery, $here.'.queries.'.$task, \sprintf('« %s » n’est pas une tâche `query` de la mission.', $task), 'Une requête du corrigé se range sous la clé d’une tâche dont `check` est `query`.');
                        }
                        $answered[(string) $task] = true;
                    }
                }
            }
        }
        foreach ($queryTasks as $task => $rank) {
            if (!isset($answered[(string) $task])) {
                $this->fault(BuildRefusalCode::MissionQuery, $at.'.tasks['.$rank.']', \sprintf('La tâche « %s » se corrige par une requête, que le corrigé ne donne pas.', $task), 'Ajoute au corrigé un geste `queries` qui donne la requête de cette tâche.');
            }
        }
    }

    /**
     * The errors slipped into each pièce, as « Glisser une erreur » takes them, in their order: on the pièce's answer key -
     * the read data the generator prints, the entry Peyra proposes, its expense line on the account the answer files it to.
     */
    private function errors(BuildRecord $mission, string $at): void
    {
        $accounts = [];
        foreach ($mission->records('answer') as $gesture) {
            if ('process_pieces' === $gesture->text('gesture')) {
                foreach ($gesture->records('pieces') as $row) {
                    $key = $row->text('supplier').'|'.$row->text('number');
                    $accounts[$key] ??= $row->texts('accounts')[0] ?? null;
                }
            }
        }
        $partyOf = $this->rehearsal->partyOf(...);
        foreach ($mission->records('pieces') as $j => $piece) {
            $errors = $piece->records('errors');
            if ([] === $errors) {
                continue;
            }
            $here = $at.'.pieces['.$j.']';
            $supplier = $piece->text('supplier');
            $invoice = $this->rehearsal->checkInvoice($piece, $piece->date('date'), false, [], $here);
            $printed = InvoiceCalculator::print($invoice, $invoice->dueDate);
            $reading = new PieceReading(DocumentType::PurchaseInvoice->value, $supplier, $invoice->number, $invoice->date->format('Y-m-d'), $printed->dueDate?->format('Y-m-d'), $printed->orderReference, $printed->vatLines, $printed->totalExcludingTax, $printed->totalVat, $printed->totalIncludingTax);
            $proposal = PieceProposals::propose(DocumentType::PurchaseInvoice, $partyOf($supplier), $invoice->number, $invoice->date, $printed->dueDate, $printed->vatLines, $printed->totalExcludingTax, $printed->totalIncludingTax, 'AC', $accounts[$supplier.'|'.$piece->text('number')] ?? null);
            $key = new AnswerKey($reading, $proposal);
            foreach ($errors as $k => $error) {
                $target = $error->text('target');
                $place = SlipPlace::from($error->text('place'));
                $refusal = SlippedErrors::refusal($key, $target, $place, $error->text('wrong'), fn (string $number): bool => isset($this->index->accounts[$number]), $partyOf);
                $nature = SlippedErrors::nature($target, $key->proposal);
                if (null !== $refusal || null === $nature) {
                    $this->fault(BuildRefusalCode::ErrorTarget, $here.'.errors['.$k.']', \sprintf('L’erreur sur « %s » ne se glisse pas dans la pièce %s : %s', $target, $piece->text('number'), $refusal ?? 'Cette valeur ne reçoit pas d’erreur.'), 'Cibles : `thirdParty`, `totalExcludingTax`, `totalVat`, `totalIncludingTax`, `vat.<i>.rate` (lecture), `line.<i>.account`, `line.<i>.amount` (écriture proposée, la ligne 0 est la charge, son compte celui du corrigé) ; un montant faux s’écrit en centimes.');
                }
                $key = $key->with(new SlippedError($target, $nature, $place, $error->text('wrong')));
            }
        }
    }

    /** Every marker of the mission's texts is closed, of the list, and names what the construction has. */
    private function markers(BuildRecord $mission, string $at, \DateTimeImmutable $date): void
    {
        $texts = ['title' => $mission->text('title'), 'statement' => $mission->text('statement')];
        foreach ($mission->records('tasks') as $j => $task) {
            $texts['tasks['.$j.'].title'] = $task->text('title');
            $texts['tasks['.$j.'].instruction'] = $task->text('instruction');
        }
        $pieces = [];
        foreach ($mission->records('pieces') as $piece) {
            $pieces[$piece->text('supplier').'|'.$piece->text('number')] = true;
        }
        $months = [];
        foreach ($mission->records('setup') as $gesture) {
            if ('payroll_month' === $gesture->text('gesture')) {
                $months[$gesture->date('month')->format('Y-m')] = true;
            }
        }
        foreach ($texts as $field => $text) {
            $open = substr_count($text, '{{');
            $count = preg_match_all('/\{\{([^{}]*)\}\}/u', $text, $matches);
            if ($open !== $count || substr_count($text, '}}') !== $count) {
                $this->fault(BuildRefusalCode::Marker, $at.'.'.$field, 'Un marqueur n’est pas fermé : « {{ » et « }} » vont par paire, sans accolade entre eux.', 'Écris chaque marqueur entier, `{{achat:F0001:MV-26-0031:ttc}}`.');
            }
            foreach ($matches[1] as $marker) {
                $why = $this->unresolved(explode(':', $marker), $pieces, $months, $date);
                if (null !== $why) {
                    $this->fault(BuildRefusalCode::Marker, $at.'.'.$field, \sprintf('Le marqueur « {{%s}} » ne se résout pas : %s', $marker, $why), 'Marqueurs permis : '.implode(', ', array_map(static fn (string $name, string $shape): string => '`{{'.$name.':'.$shape.'}}`', array_keys(self::MARKERS), self::MARKERS)).'.');
                }
            }
        }
    }

    /**
     * Why a marker does not resolve, or null when it does.
     *
     * @param list<string>           $parts
     * @param array<array-key, true> $pieces the mission's pièces, « supplier|number »
     * @param array<array-key, true> $months the months of pay the mission's setup plays
     */
    private function unresolved(array $parts, array $pieces, array $months, \DateTimeImmutable $date): ?string
    {
        $name = array_shift($parts);
        $index = $this->index;
        $day = static fn (string $text): ?\DateTimeImmutable => 1 === preg_match('/^\d{4}-\d{2}-\d{2}$/', $text) ? DateValue::parse($text) : null;

        return match ($name) {
            'achat' => match (true) {
                3 !== \count($parts) || !\in_array($parts[2], ['ht', 'tva', 'ttc'], true) => 'la forme est `{{achat:<fournisseur>:<numéro>:ht|tva|ttc}}`.',
                !isset($index->purchases[$parts[0].'|'.$parts[1]]) && !isset($pieces[$parts[0].'|'.$parts[1]]) => \sprintf('aucun achat « %s » du fournisseur %s, ni dans les opérations ni dans la mission.', $parts[1], $parts[0]),
                default => null,
            },
            'vente' => match (true) {
                2 !== \count($parts) || !\in_array($parts[1], ['numero', 'ht', 'tva', 'ttc'], true) => 'la forme est `{{vente:<ref>:numero|ht|tva|ttc}}`.',
                !\in_array($index->refs[$parts[0]]['kind'] ?? null, [BuildOperationKind::Sale->value, BuildOperationKind::SaleCredit->value], true) => \sprintf('« %s » n’est la `ref` d’aucune vente.', $parts[0]),
                default => null,
            },
            'solde' => match (true) {
                !\in_array(\count($parts), [2, 3], true) || null === $day($parts[\count($parts) - 1]) => 'la forme est `{{solde:<compte>[:<auxiliaire>]:<AAAA-MM-JJ>}}`.',
                !isset($index->accounts[$parts[0]]) => \sprintf('le compte %s n’est pas au plan du dossier.', $parts[0]),
                3 === \count($parts) && !isset($index->thirdParties[$parts[1]]) => \sprintf('aucun tiers « %s ».', $parts[1]),
                $day($parts[\count($parts) - 1]) > $date => 'la date suit celle de la mission.',
                default => null,
            },
            'net' => match (true) {
                2 !== \count($parts) || 1 !== preg_match('/^\d{4}-\d{2}$/', $parts[1]) => 'la forme est `{{net:<matricule>:<AAAA-MM>}}`.',
                !isset($this->payroll->nets[$parts[0].'|'.$parts[1]]) && !(isset($months[$parts[1]]) && isset($index->employees[$parts[0]])) => \sprintf('aucun bulletin de %s en %s, ni dans la paie de la construction ni dans la mise en place de la mission.', $parts[0], $parts[1]),
                default => null,
            },
            'tva' => match (true) {
                2 !== \count($parts) || 'a_payer' !== $parts[1] || 1 !== preg_match('/^\d{4}-\d{2}$/', $parts[0]) => 'la forme est `{{tva:<AAAA-MM>:a_payer}}`.',
                $this->franchise => 'la société est en franchise en base : elle ne déclare pas de TVA.',
                null === $index->openStart || null === $index->operationsTo || $parts[0] < $index->openStart->format('Y-m') || $parts[0] > $index->operationsTo->format('Y-m') => \sprintf('le mois %s n’est pas un mois saisi de l’exercice.', $parts[0]),
                \in_array($parts[0], $this->vatLeft, true) => \sprintf('la déclaration de %s est laissée à faire par le scénario (`end_state.vat_left`) : aucune TVA à payer ne s’y lit.', $parts[0]),
                default => null,
            },
            'emprunt' => match (true) {
                3 !== \count($parts) || 'capital_restant' !== $parts[1] || null === $day($parts[2]) => 'la forme est `{{emprunt:<code>:capital_restant:<AAAA-MM-JJ>}}`.',
                !isset($index->loans[$parts[0]]) => \sprintf('aucun emprunt « %s ».', $parts[0]),
                default => null,
            },
            default => \sprintf('« %s » n’est pas un marqueur de la liste.', $name),
        };
    }

    private function fault(BuildRefusalCode $code, string $path, string $message, string $fix): never
    {
        throw new BuildFault($code, $path, $message, $fix);
    }
}
