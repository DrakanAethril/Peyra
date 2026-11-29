<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Service\Dossier\Copy\DossierEraser;
use App\Service\Dossier\Demo\DemoInstaller;

/**
 * For a test about an empty library: the test database is prepared with the demonstration
 * installed (tests/README.md), and this test starts without it. Its two templates are deleted
 * inside the test's transaction (DAMA brings the rows back) and their files come back after the
 * test (DemoFilesGuard). In a file of its own: ParaTest hands out files.
 */
trait StartsWithoutDemonstration
{
    private static function forgetDemonstration(DemoInstaller $installer, DossierEraser $eraser): void
    {
        foreach ([$installer->findTemplate(), $installer->findYearTemplate()] as $template) {
            if (null !== $template) {
                $eraser->deleteDossier($template);
            }
        }
    }
}
