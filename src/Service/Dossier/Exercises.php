<?php

declare(strict_types=1);

namespace App\Service\Dossier;

use App\Entity\Dossier\Dossier;
use App\Entity\Dossier\Exercise;
use App\Entity\Dossier\Period;
use App\Repository\Dossier\ExerciseRepository;
use App\Service\Dossier\Library\TemplateFactory;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The one door that opens an exercise in a dossier: its periods with it (PeriodPlan), never over
 * another exercise. Works inside the dossier's context; the caller flushes.
 *
 * The exercise that follows the last one opens, empty and for twelve months, as soon as the dossier's
 * date enters it (`openFollowing()`, review 3.9): the next exercise takes its entries - January's VAT
 * payment, a supplier paid - while the previous one is still open, and its closing then adds the
 * à-nouveaux to it. Only that one: a date further on stays « Hors exercice ».
 */
final readonly class Exercises
{
    public function __construct(private EntityManagerInterface $entityManager, private ExerciseRepository $exercises, private DossierContext $context)
    {
    }

    /**
     * `$closed`: an exercise already over when the dossier is made (the installation of a dossier
     * that starts after a closed year) - itself and every period closed.
     *
     * @throws \InvalidArgumentException when the bounds make no exercise or meet another one
     */
    public function open(Dossier $dossier, string $code, \DateTimeImmutable $start, \DateTimeImmutable $end, bool $closed = false): Exercise
    {
        $plan = PeriodPlan::monthly($start, $end);

        return $this->context->within($dossier, function () use ($dossier, $code, $start, $end, $plan, $closed): Exercise {
            if (null !== $this->exercises->findOverlapping($dossier, $start, $end)) {
                throw new \InvalidArgumentException('Exercises of a dossier do not overlap.');
            }
            foreach ($this->pending($dossier) as $pending) {
                if ($pending->getStartsOn() <= $end && $pending->getEndsOn() >= $start) {
                    throw new \InvalidArgumentException('Exercises of a dossier do not overlap.');
                }
            }
            $exercise = new Exercise($dossier, $code, $start, $end);
            if ($closed) {
                $exercise->close();
            }
            $this->entityManager->persist($exercise);
            foreach ($plan as [$first, $last]) {
                $period = new Period($exercise, $first, $last);
                if ($closed) {
                    $period->close();
                }
                $this->entityManager->persist($period);
            }

            return $exercise;
        });
    }

    /**
     * The exercise that follows the dossier's last one, opened when the day falls in it; null when the
     * day already has its exercise, or falls before, between or beyond.
     */
    public function openFollowing(Dossier $dossier, \DateTimeImmutable $day): ?Exercise
    {
        $last = null;
        foreach ([...$this->context->within($dossier, fn (): array => $this->exercises->findByDossier($dossier)), ...$this->pending($dossier)] as $exercise) {
            if (null === $last || $exercise->getEndsOn() > $last->getEndsOn()) {
                $last = $exercise;
            }
        }
        if (null === $last) {
            return null;
        }
        $bounds = self::followingBounds($last);
        $day = $day->setTime(0, 0);
        if ($day < $bounds['start'] || $day > $bounds['end']) {
            return null;
        }

        return $this->open($dossier, $bounds['code'], $bounds['start'], $bounds['end']);
    }

    /** @return array{code: string, start: \DateTimeImmutable, end: \DateTimeImmutable} the exercise after this one: the next day, twelve months */
    public static function followingBounds(Exercise $exercise): array
    {
        $start = $exercise->getEndsOn()->modify('+1 day')->setTime(0, 0);
        $end = $start->modify('+1 year')->modify('-1 day');

        return ['code' => TemplateFactory::exerciseCode($start, $end), 'start' => $start, 'end' => $end];
    }

    /** @return list<Exercise> exercises of the dossier persisted but not flushed yet */
    private function pending(Dossier $dossier): array
    {
        $pending = [];
        foreach ($this->entityManager->getUnitOfWork()->getScheduledEntityInsertions() as $entity) {
            if ($entity instanceof Exercise && $entity->getDossier() === $dossier) {
                $pending[] = $entity;
            }
        }

        return $pending;
    }
}
