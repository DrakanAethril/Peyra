<?php

declare(strict_types=1);

namespace App\Doctrine;

use App\Entity\Accounting\Account;
use App\Entity\Analytics\AnalyticAccountSetting;
use App\Entity\Analytics\AnalyticAxis;
use App\Entity\Analytics\AnalyticKey;
use App\Entity\Analytics\AnalyticSection;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;
use Symfony\Contracts\Service\ResetInterface;

/**
 * What the Ledger reads again and again while it writes a dossier's entries - an account by its
 * number, a journal by its code, the period of a day, a third party, an analytic section, the
 * analytic catalogue - kept for the time of a request or a command batch. A dossier's demonstration
 * wrote 1 150 entries with 38 000 SELECTs, two thirds of them these lookups; a distribution copies
 * the same work once a student.
 *
 * Two kinds of memory, both safe to be wrong about:
 *
 * - **an entity** is answered again only while Doctrine still manages that very object and it still
 *   fits what was asked (same number, same code, the day inside the period): the object is the one
 *   the identity map would give, so its state is never staler than Doctrine's. A miss is never
 *   kept: an account created afterwards is found;
 * - **a value** built from several rows (the analytic catalogue) is forgotten as soon as a flush
 *   touches what it was built from.
 *
 * Everything is forgotten when the entity manager is cleared (a command's batches, a restore point
 * that rewrote the rows) and between two requests of the worker.
 */
#[AsDoctrineListener(event: Events::onClear)]
#[AsDoctrineListener(event: Events::onFlush)]
final class ReferenceMemo implements ResetInterface
{
    /** The entities a value may be built from: a flush that writes one of them forgets the values. */
    private const array VALUE_SOURCES = [Account::class, AnalyticAxis::class, AnalyticSection::class, AnalyticKey::class, AnalyticAccountSetting::class];

    /** @var array<string, object> */
    private array $entities = [];

    /** @var array<string, mixed> */
    private array $values = [];

    public function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    /**
     * The entity kept under this key while Doctrine manages it and `$stillFits` says it still
     * answers the question, else what `$load` finds (kept when found).
     *
     * @template T of object
     *
     * @param callable(): ?T    $load
     * @param callable(T): bool $stillFits
     *
     * @return T|null
     */
    public function entity(string $key, callable $load, callable $stillFits): ?object
    {
        $known = $this->entities[$key] ?? null;
        if (null !== $known && $this->entityManager->contains($known)) {
            /** @var T $known */
            if ($stillFits($known)) {
                return $known;
            }
        }
        unset($this->entities[$key]);
        $found = $load();
        if (null !== $found) {
            $this->entities[$key] = $found;
        }

        return $found;
    }

    /**
     * The value kept under this key, else what `$compute` makes (kept).
     *
     * @template T
     *
     * @param callable(): T $compute
     *
     * @return T
     */
    public function value(string $key, callable $compute): mixed
    {
        if (!\array_key_exists($key, $this->values)) {
            $this->values[$key] = $compute();
        }

        /* @var T */
        return $this->values[$key];
    }

    public function onClear(): void
    {
        $this->reset();
    }

    public function onFlush(OnFlushEventArgs $args): void
    {
        if ([] === $this->values) {
            return;
        }
        $unitOfWork = $args->getObjectManager()->getUnitOfWork();
        foreach ([$unitOfWork->getScheduledEntityInsertions(), $unitOfWork->getScheduledEntityUpdates(), $unitOfWork->getScheduledEntityDeletions()] as $entities) {
            foreach ($entities as $entity) {
                foreach (self::VALUE_SOURCES as $source) {
                    if ($entity instanceof $source) {
                        $this->values = [];

                        return;
                    }
                }
            }
        }
    }

    public function reset(): void
    {
        $this->entities = [];
        $this->values = [];
    }
}
