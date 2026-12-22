<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Repository\Dossier\DossierRepository;
use App\Service\Dossier\Copy\DossierEraser;

/**
 * For a test about an empty library: the test database is prepared with the demonstration
 * and the cases installed (tests/README.md), and this test starts without them. Their templates are
 * deleted inside the test's transaction (DAMA brings the rows back) and their files come back after the
 * test (DemoFilesGuard). In a file of its own: ParaTest hands out files.
 */
trait StartsWithoutDemonstration
{
    private static function forgetDemonstration(DossierRepository $dossiers, DossierEraser $eraser): void
    {
        foreach ($dossiers->findCommonTemplates() as $template) {
            $eraser->deleteDossier($template);
        }
    }
}
