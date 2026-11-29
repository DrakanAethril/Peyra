<?php

declare(strict_types=1);

namespace App\Service\Dossier\Demo;

use App\Entity\Analytics\CostStudy;
use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Repository\Analytics\AnalyticAxisRepository;
use App\Service\Analytics\Costs\CostStudies;
use App\Service\Shared\Money;

/**
 * A cost study of the demonstration written through the screen's own door (CostStudies): created,
 * its full-cost hypotheses saved, then its partial ones (steps 5.2a and 5.2b) - the template's
 * study (analytics.yaml) and a mission's answer (second_year_missions.yaml, review 5.8). A refusal
 * names its place and writes nothing more. Called inside the dossier's context.
 *
 * @phpstan-import-type DemoCostStudy from DemoAnalyticsFile
 */
final readonly class DemoCostStudies
{
    public function __construct(private CostStudies $costStudies, private AnalyticAxisRepository $axes)
    {
    }

    /** @param DemoCostStudy $study */
    public function write(Dossier $dossier, array $study, User|string $actor, string $where): CostStudy
    {
        $fail = static fn (array $errors) => [] === $errors ? null : throw new \InvalidArgumentException($where.' : '.implode(' ', array_map(static fn (string $field, string $error): string => $field.' : '.$error, array_keys($errors), $errors)));
        $created = $this->costStudies->create($dossier, $study['label'], $this->axes->findOneBy(['dossier' => $dossier, 'code' => $study['axis']]), $study['start'], $study['end'], $actor);
        $fail($created['errors']);
        $entity = $created['study'] ?? throw new \LogicException('Created.');
        $products = array_map(static fn (array $row): array => [...$row, 'price' => (string) Money::euros($row['price'] ?? '0')->cents], $study['products']);
        $fail($this->costStudies->save($entity, [
            'label' => $study['label'], 'start' => $study['start'], 'end' => $study['end'], 'directAccounts' => $study['directAccounts'],
            'labourRate' => Money::euros($study['labourRate'])->cents, 'comment' => '',
        ], $study['centres'], $products, $actor));
        $fail($this->costStudies->savePartial(
            $entity,
            $study['centres'],
            array_map(static fn (array $row): array => ['article' => mb_strtoupper($row['article'] ?? ''), 'specific' => '' === ($row['specific'] ?? '') ? '' : (string) Money::euros($row['specific'])->cents], $study['products']),
            '',
            $actor,
        ));

        return $entity;
    }
}
