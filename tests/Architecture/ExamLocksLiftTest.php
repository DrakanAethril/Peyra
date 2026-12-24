<?php

declare(strict_types=1);

namespace App\Tests\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * An exam that started keeps its dossiers (lot 6, step 6.1c): `ExamLocks::liftedForReleaseReset()` is the one
 * way around it, called by the release reset of step 9A.P (the user's decision of 2026-12-08) and the former versions'
 * deletion of step 9D.P (that of 2026-12-24) alone.
 */
final class ExamLocksLiftTest extends TestCase
{
    public function testOnlyTheReleasesDeletionsLiftTheExamLocks(): void
    {
        self::assertSame(['Service/Dossier/Release/FormerVersionDeletion.php', 'Service/Dossier/Release/ReleaseDossierReset.php'], self::callers(\dirname(__DIR__, 2).'/src'));
    }

    public function testFindsAnOffender(): void
    {
        $directory = sys_get_temp_dir().'/peyra-lift-'.bin2hex(random_bytes(4));
        mkdir($directory.'/Service', 0o777, true);
        file_put_contents($directory.'/Service/Offender.php', '<?php $locks->liftedForReleaseReset(fn () => null);');
        try {
            self::assertSame(['Service/Offender.php'], self::callers($directory));
        } finally {
            unlink($directory.'/Service/Offender.php');
            rmdir($directory.'/Service');
            rmdir($directory);
        }
    }

    /** @return list<string> the files that call the lift, relative to the directory, sorted */
    private static function callers(string $directory): array
    {
        $found = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file instanceof \SplFileInfo && 'php' === $file->getExtension() && str_contains((string) file_get_contents($file->getPathname()), '->liftedForReleaseReset(')) {
                $found[] = substr($file->getPathname(), \strlen($directory) + 1);
            }
        }
        sort($found);

        return $found;
    }
}
