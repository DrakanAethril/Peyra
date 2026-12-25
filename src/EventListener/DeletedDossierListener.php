<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Entity\Dossier\Dossier;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DatabaseError;
use Doctrine\ORM\Exception\ORMException;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * A dossier deleted while a request was at work in it (step 14.R): a distribution withdrawn, a delivered template replaced
 * by a release. The request opened the dossier, waited for the deletion, then found its rows gone - a broken foreign key, an
 * entity no longer there. The page answers what the next click will: a 404. The same failure in a dossier that still exists
 * stays the 500 it is.
 */
final readonly class DeletedDossierListener
{
    public function __construct(private Connection $connection)
    {
    }

    #[AsEventListener(event: KernelEvents::EXCEPTION, priority: 10)]
    public function onException(ExceptionEvent $event): void
    {
        $dossier = $event->getRequest()->attributes->get('dossier');
        $exception = $event->getThrowable();
        if ($event->isMainRequest() && $dossier instanceof Dossier && self::fromTheDatabase($exception) && $this->isGone((int) $dossier->getId())) {
            $event->setThrowable(new NotFoundHttpException('The dossier was deleted meanwhile.', $exception));
        }
    }

    /** The exception itself, or one it hides: a page being drawn wraps it. */
    private static function fromTheDatabase(\Throwable $exception): bool
    {
        for ($cause = $exception; null !== $cause; $cause = $cause->getPrevious()) {
            if ($cause instanceof DatabaseError || $cause instanceof ORMException) {
                return true;
            }
        }

        return false;
    }

    private function isGone(int $id): bool
    {
        try {
            return false === $this->connection->fetchOne('SELECT id FROM dossier WHERE id = ?', [$id]);
        } catch (DatabaseError) {
            return false; // the database itself does not answer: the first failure is the one to tell
        }
    }
}
