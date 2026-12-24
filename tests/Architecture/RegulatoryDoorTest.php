<?php

declare(strict_types=1);

namespace App\Tests\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * A dossier's regulatory values have one door (step 9D.5b): `RegulatoryReader::of($dossier)->at($day)`. Some dossiers keep the
 * values noted down on a day; read around that door, one of their screens would show the minimum wage of December beside a
 * payslip calculated with November's. The common reading, `RegulatoryReader::at($day)`, belongs to what has no dossier.
 */
final class RegulatoryDoorTest extends TestCase
{
    /** The classes that read the values without a dossier: what the connector says to someone preparing a new one. */
    private const array WITHOUT_DOSSIER = [
        'Service/Connector/Mcp/Reading/McpReferences.php',
        'Service/Dossier/Build/Validation/BuildReferencesReader.php',
    ];

    public function testADossierReadsItsRegulatoryValuesByTheDossiersDoor(): void
    {
        $root = \dirname(__DIR__, 2).'/src';
        $common = [];
        $rows = [];
        $noted = [];
        $readers = 0;
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if (!$file instanceof \SplFileInfo || 'php' !== $file->getExtension()) {
                continue;
            }
            $relative = substr($file->getPathname(), \strlen($root) + 1);
            $source = php_strip_whitespace($file->getPathname());
            if (str_contains($source, 'findEffectiveOn(') && !str_contains($source, 'function findEffectiveOn(')) {
                $rows[] = $relative;
            }
            if ('Service/Regulatory/DossierRegulatory.php' === $relative || 0 === preg_match_all('/RegulatoryReader \$(\w+)/', $source, $found)) {
                continue;
            }
            ++$readers;
            $name = '(?:'.implode('|', array_unique($found[1])).')';
            if (1 === preg_match('/(?:\$this->|\$)'.$name.'->at\(/', $source)) {
                $common[] = $relative;
            }
            if (1 === preg_match('/(?:\$this->|\$)'.$name.'->read\(/', $source)) {
                $noted[] = $relative;
            }
        }
        sort($common);

        self::assertSame(['Service/Regulatory/RegulatoryReader.php'], $rows, 'Les valeurs en vigueur se lisent par RegulatoryReader seul.');
        self::assertSame(self::WITHOUT_DOSSIER, $common, 'Un dossier lit ses valeurs par RegulatoryReader::of($dossier)->at().');
        self::assertSame([], $noted, 'RegulatoryReader::read() n’est appelé que par DossierRegulatory.');
        self::assertGreaterThan(20, $readers, 'Le scanner doit voir les lecteurs.');
    }
}
