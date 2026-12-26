<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Entity\Dossier\Dossier;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DatabaseError;
use Doctrine\ORM\Exception\ORMException;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * A dossier deleted while a request was at work in it (step 14.R): a distribution withdrawn, a delivered template replaced
 * by a release. The request opened the dossier, waited for the deletion, then found its rows gone - a broken foreign key, an
 * entity no longer there. The page answers what the next click will: a 404. The same failure in a dossier that still exists
 * stays the 500 it is. The same holds for the pages of what goes with a distribution, which name no dossier: the
 * distribution's, a mission's, an exam's (step 15.2).
 */
final readonly class DeletedDossierListener
{
    /** What the pages outside a dossier are about: the start of their address, its row's table. */
    private const array PAGES = [
        'library/distributions' => 'distribution',
        'library/missions' => 'mission',
        'missions' => 'mission_assignment',
        'exams' => 'exam_session',
    ];

    public function __construct(private Connection $connection)
    {
    }

    #[AsEventListener(event: KernelEvents::EXCEPTION, priority: 10)]
    public function onException(ExceptionEvent $event): void
    {
        $exception = $event->getThrowable();
        if ($event->isMainRequest() && self::fromTheDatabase($exception) && $this->isGone(...self::subject($event->getRequest()))) {
            $event->setThrowable(new NotFoundHttpException('What the page is about was deleted meanwhile.', $exception));
        }
    }

    /** @return array{?string, int} the table and the number of what the page is about; no table for any other page */
    private static function subject(Request $request): array
    {
        $dossier = $request->attributes->get('dossier');
        if ($dossier instanceof Dossier) {
            // Its number is forgotten once the request itself deleted it, even when that is then undone: nobody else did.
            $id = $dossier->getId();

            return [null === $id ? null : 'dossier', $id ?? 0];
        }
        if (1 !== preg_match('#^/teacher/('.implode('|', array_keys(self::PAGES)).')/(\d+)(?:/|$)#', $request->getPathInfo(), $found)) {
            return [null, 0];
        }

        return [self::PAGES[$found[1]], (int) $found[2]];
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

    /** A locking read, which waits for a deletion still going on: a request it gave a deadlock to comes here before its end. */
    private function isGone(?string $table, int $id): bool
    {
        if (null === $table) {
            return false;
        }
        $this->undo();
        try {
            return false === $this->connection->fetchOne(\sprintf('SELECT id FROM %s WHERE id = ? LOCK IN SHARE MODE WAIT 10', $table), [$id]);
        } catch (DatabaseError) {
            return false; // the database itself does not answer: the first failure is the one to tell
        }
    }

    /** What the request deleted in a transaction it left open is not gone: the read is made outside any. */
    private function undo(): void
    {
        while ($this->connection->isTransactionActive()) {
            try {
                $this->connection->rollBack();
            } catch (DatabaseError) {
                $this->connection->close(); // the database gave it up itself
            }
        }
    }
}
