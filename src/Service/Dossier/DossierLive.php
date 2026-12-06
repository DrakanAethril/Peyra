<?php

declare(strict_types=1);

namespace App\Service\Dossier;

use App\Entity\Dossier\Dossier;
use App\Service\Shared\LivePublisher;

/**
 * What a dossier's open tabs hear (design-ux.md § 6.5): one private topic per dossier, which the
 * shell subscribes to (`dossier_live_controller.js`). For now its restore points: a point ready or
 * failed (`points`), a return starting (`restoring`: every tab goes to the waiting page) and
 * ending (`restored`), a Sage deposit of the copy made or failed (`sage-deposit`), an exam candidate's
 * time moved - their start, their hand-in, their end (`exam`, step 6.1b: the page reads its state again). Publishing is a comfort: every screen reads right when reloaded.
 */
final readonly class DossierLive
{
    public const string POINTS = 'points';
    public const string RESTORING = 'restoring';
    public const string RESTORED = 'restored';
    public const string SAGE_DEPOSIT = 'sage-deposit';
    public const string EXAM = 'exam';

    public function __construct(private LivePublisher $publisher)
    {
    }

    public static function topic(int $dossierId): string
    {
        return 'peyra/dossier/'.$dossierId;
    }

    public function announce(Dossier $dossier, string $event): void
    {
        $id = $dossier->getId() ?? throw new \LogicException('A saved dossier is announced.');
        $this->publisher->publish(self::topic($id), ['event' => $event]);
    }
}
