<?php

declare(strict_types=1);

namespace App\Service\Dossier\TakeAway;

use App\Entity\Dossier\Dossier;
use App\Entity\Dossier\TakeAway;
use App\Entity\Identity\User;
use App\Repository\Dossier\TakeAwayRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * « Préparer l'archive » (step 6.4a): one asking per person and dossier - pressed twice, it is the same one -, and so
 * many an hour per person whatever the dossier (limiter `take_away`). The work itself is the background's.
 */
final readonly class TakeAways
{
    public function __construct(
        private TakeAwayRepository $repository,
        private EntityManagerInterface $entityManager,
        #[Target('take_away')]
        private RateLimiterFactoryInterface $limiter,
    ) {
    }

    /** @return string|null the sentence that refuses it, null once asked */
    public function ask(Dossier $dossier, User $person, \DateTimeImmutable $now): ?string
    {
        $takeAway = $this->repository->findOneOf($dossier, $person);
        if (true === $takeAway?->isPending()) {
            return null;
        }
        $limit = $this->limiter->create('user:'.$person->getId())->consume();
        if (!$limit->isAccepted()) {
            return \sprintf('Vous avez demandé %d archives en une heure. Vous pourrez en demander une autre à %s.', $limit->getLimit(), $limit->getRetryAfter()->setTimezone($now->getTimezone())->format('H:i'));
        }
        if (null === $takeAway) {
            $this->entityManager->persist(new TakeAway($dossier, $person, $now));
        } else {
            $takeAway->ask($now);
        }
        try {
            $this->entityManager->flush();
        } catch (UniqueConstraintViolationException) {
            // The same button pressed twice at once: the other request asked.
        }

        return null;
    }
}
