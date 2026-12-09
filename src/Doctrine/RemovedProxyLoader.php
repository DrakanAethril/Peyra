<?php

declare(strict_types=1);

namespace App\Doctrine;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\EntityNotFoundException;
use Doctrine\ORM\Event\PreRemoveEventArgs;
use Doctrine\ORM\Events;

/**
 * Loads a proxy before it is removed, so that Doctrine forgets it whole.
 *
 * Doctrine ORM 3.8 marks every native lazy proxy as « partially loaded », by object id, and forgets
 * that mark only when the proxy is loaded or the unit of work cleared - never when the entity is
 * removed. Once the removed proxy is freed, PHP gives its object id to the next new object: when
 * that object is an entity, persisted and flushed, its next flush reads it as a proxy loaded behind
 * Doctrine's back and schedules an UPDATE of every field. On an append-only row (`AppendOnlyGuard`)
 * that UPDATE fails the whole flush - a prolongation (step 10.10b) met it on an audit line written
 * after a template's step points and their snapshots were deleted in the same unit of work.
 *
 * A proxy whose row is already gone (deleted in SQL first) is left as it is: nothing is lost
 * by not loading it but this protection.
 */
#[AsDoctrineListener(event: Events::preRemove)]
final class RemovedProxyLoader
{
    public function preRemove(PreRemoveEventArgs $event): void
    {
        $entity = $event->getObject();
        $unitOfWork = $event->getObjectManager()->getUnitOfWork();
        if (!$unitOfWork->isUninitializedObject($entity)) {
            return;
        }
        try {
            $unitOfWork->initializeObject($entity);
        } catch (EntityNotFoundException) {
        }
    }
}
