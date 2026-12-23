<?php

declare(strict_types=1);

namespace App\Service\Dossier\TakeAway;

use App\Entity\Dossier\TakeAway;
use App\Repository\Dossier\DossierRestorationRepository;
use App\Repository\Dossier\TakeAwayRepository;
use App\Service\Shared\Storage\DossierFiles;
use Psr\Log\LoggerInterface;

/**
 * Makes one archive asked for (step 6.4a), start to finish: the reading, the printing, the archive, its place in the
 * storage, and the dossier's archives nobody holds any more deleted, the previous one first. Called by `app:take-away:prepare`, one at a time. Stopped in the middle, it goes on where it was when
 * the directory of the asking is still there, else starts again; stopped too many times, or failing, it is « En
 * échec » and waits for « Réessayer ». What it writes is guarded by the asking's token (TakeAwayRepository), so an
 * asking replaced or a dossier deleted meanwhile leaves neither a row nor a file.
 */
final readonly class TakeAwayPreparation
{
    public const string FAILED = 'La préparation s’est arrêtée sur une erreur. Réessayez ; si l’erreur revient, signalez-la.';
    public const string STOPPED = 'La préparation a été interrompue plusieurs fois. Réessayez plus tard.';
    public const string CLOSED = 'Vous n’avez plus accès à ce dossier.';

    public function __construct(
        private TakeAwayRepository $repository,
        private DossierRestorationRepository $restorations,
        private TakeAwayAccess $access,
        private TakeAwayWorkshop $workshop,
        private TakeAwayReader $reader,
        private TakeAwayPrinter $printer,
        private TakeAwayAssembler $assembler,
        private DossierFiles $files,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param \Closure(): \DateTimeImmutable $now the real time, read when it is needed
     *
     * @return bool whether an archive was made
     */
    public function serve(int $id, \Closure $now): bool
    {
        $takeAway = $this->repository->find($id);
        // A dossier going back to a restore point is read once it is back: the next pass finds it.
        if (null === $takeAway || !$takeAway->isPending() || null !== $this->restorations->findRunning($takeAway->getDossier())) {
            return false;
        }
        $token = $takeAway->getToken();
        try {
            $made = $this->make($takeAway, $id, $token, $now);
        } catch (\Throwable $error) {
            $this->logger->error('Take away {id}: {message}', ['id' => $id, 'message' => $error->getMessage(), 'exception' => $error]);
            $this->repository->fail($id, $token, self::FAILED);
            $made = false;
        }
        $this->workshop->close($token);

        return $made;
    }

    /** @param \Closure(): \DateTimeImmutable $now */
    private function make(TakeAway $takeAway, int $id, string $token, \Closure $now): bool
    {
        if ($takeAway->getAttempts() >= TakeAway::ATTEMPTS) {
            $this->repository->fail($id, $token, self::STOPPED);

            return false;
        }
        if (!$this->repository->start($id, $token, $takeAway->getAttempts() + 1)) {
            return false;
        }
        $dossier = $takeAway->getDossier();
        $dossierId = (int) $dossier->getId();
        $directory = $this->workshop->open($token);
        $plan = TakeAwayPlan::load($directory);
        if (null === $plan) {
            $plan = $this->reader->read($dossier, $takeAway->getPerson(), $directory, $now(), fn (): ?string => $this->access->mayRead($dossier) ? $this->access->refusal($dossier, $takeAway->getPerson(), $now()) : self::CLOSED);
            if (\is_string($plan)) {
                $this->repository->fail($id, $token, $plan);

                return false;
            }
            $plan->save();
        }
        $total = \count($plan->files);
        $others = \count(array_filter($plan->files, static fn (array $file): bool => null === $file['page']));
        $unprinted = $this->printer->print($plan, fn (int $pages): bool => $this->repository->progress($id, $token, $others + $pages, $total));
        if (null === $unprinted) {
            return false;
        }

        $archive = $this->assembler->assemble($plan, $unprinted);
        $key = $this->files->storeArchive($dossierId, $archive);
        if (!$this->repository->finish($id, $token, $key, (int) filesize($archive), $plan->readAt, $plan->dossierDate, $now(), \count($plan->missing) + \count($unprinted))) {
            $this->files->deleteArchive($dossierId, $key);

            return false;
        }
        // One preparation at a time (PrepareTakeAwaysCommand's lock): no archive is on its way that no row names yet.
        try {
            $this->files->sweepArchives($dossierId, $this->repository->findKeysOf($dossierId));
        } catch (\Throwable $error) {
            // The archive is there all the same; the next one of the dossier sweeps again.
            $this->logger->warning('Take away {id}, archives left: {message}', ['id' => $id, 'message' => $error->getMessage(), 'exception' => $error]);
        }

        return true;
    }
}
