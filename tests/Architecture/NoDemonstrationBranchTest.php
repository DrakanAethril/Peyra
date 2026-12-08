<?php

declare(strict_types=1);

namespace App\Tests\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * The installer reads a source, not Menuiserie Vasseur (conception § 17.5.8, step 10.1): no code names the
 * demonstration's company nor its folder, so that no branch « if it is Vasseur » can hide in what installs a dossier.
 * Comments may cite them; code may not, outside DirectorySource (the one place the folder is named), the commands that
 * install and distribute the demonstration (their descriptions and messages name it) and the design gallery's sample.
 */
final class NoDemonstrationBranchTest extends TestCase
{
    private const array NAMES = ['Vasseur', 'fixtures/demo'];

    /** Relative to the project. */
    private const array ALLOWED = [
        'src/Service/Dossier/Source/DirectorySource.php',
        'src/Command/Dossier/DemoInstallCommand.php',
        'src/Command/Dossier/DevDossiersCommand.php',
        'src/Command/Dossier/ReleaseResetDossiersCommand.php',
        // A company drawn in the development gallery of components (/_design), never read by an installer.
        'src/Controller/Shared/DesignGalleryController.php',
    ];

    public function testNoCodeNamesTheDemonstration(): void
    {
        $root = \dirname(__DIR__, 2);
        $offenders = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root.'/src', \FilesystemIterator::SKIP_DOTS)) as $file) {
            if (!$file instanceof \SplFileInfo || 'php' !== $file->getExtension()) {
                continue;
            }
            $relative = substr($file->getPathname(), \strlen($root) + 1);
            $source = file_get_contents($file->getPathname());
            self::assertIsString($source);
            if (!\in_array($relative, self::ALLOWED, true) && self::namesTheDemonstration($source)) {
                $offenders[] = $relative;
            }
        }
        sort($offenders);

        self::assertSame([], $offenders, 'Le code ne nomme pas la démonstration : il lit sa source (DossierSource).');
    }

    public function testTheTestFindsAnOffender(): void
    {
        self::assertTrue(self::namesTheDemonstration("<?php\nif ('Menuiserie Vasseur' === \$name) {}\n"));
        self::assertTrue(self::namesTheDemonstration("<?php\n\$path = \$dir.'/fixtures/demo/company.yaml';\n"));
        self::assertFalse(self::namesTheDemonstration("<?php\n/** « Menuiserie Vasseur SARL », fixtures/demo/ */\n// Vasseur\n\$name = 'Fournil';\n"));
    }

    /** Whether the code - comments apart - names the demonstration's company or folder. */
    private static function namesTheDemonstration(string $source): bool
    {
        foreach (\PhpToken::tokenize($source) as $token) {
            if ($token->is([\T_COMMENT, \T_DOC_COMMENT])) {
                continue;
            }
            foreach (self::NAMES as $name) {
                if (str_contains($token->text, $name)) {
                    return true;
                }
            }
        }

        return false;
    }
}
