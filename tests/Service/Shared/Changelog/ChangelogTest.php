<?php

declare(strict_types=1);

namespace App\Tests\Service\Shared\Changelog;

use App\Service\Shared\Changelog\Changelog;
use App\Service\Shared\Changelog\ReleaseEntryType;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

final class ChangelogTest extends TestCase
{
    public function testReleasesAreSortedNewestFirstAndTheVersionBreaksATie(): void
    {
        $releases = Changelog::parse(['releases' => [
            ['version' => '2026.12.01', 'date' => '2026-12-01'],
            ['version' => '2026.12.01.2', 'date' => '2026-12-01'],
            ['version' => '2026.11.30', 'date' => '2026-11-30'],
            ['version' => '2027.01.09', 'date' => '2027-01-09'],
        ]]);

        self::assertSame(['2027.01.09', '2026.12.01.2', '2026.12.01', '2026.11.30'], array_map(static fn ($r) => $r->version, $releases));
    }

    public function testAMalformedReleaseOrLineIsDroppedAndTheRestKept(): void
    {
        $releases = Changelog::parse(['releases' => [
            'not a mapping',
            ['version' => '', 'date' => '2026-12-01'],
            ['version' => '2026.12.02', 'date' => 'hier'],
            ['version' => '2026.12.03', 'date' => '2026-12-03', 'summary' => ' Résumé ', 'entries' => [
                ['type' => 'fix', 'title' => 'Un correctif', 'detail' => 'Précis'],
                ['type' => 'inconnu', 'title' => 'Type inconnu'],
                ['type' => 'nouveaute', 'title' => ''],
                'pas une ligne',
            ]],
        ]]);

        self::assertCount(1, $releases);
        self::assertSame('Résumé', $releases[0]->summary);
        self::assertCount(1, $releases[0]->entries);
        self::assertSame(ReleaseEntryType::Fix, $releases[0]->entries[0]->type);
    }

    public function testAMissingFileOrAnEmptyOneIsNoRelease(): void
    {
        self::assertSame([], (new Changelog('/nowhere', '/nowhere/changelog.yaml'))->releases());
        self::assertSame([], Changelog::parse([]));
    }

    public function testTheShippedFileIsWellFormed(): void
    {
        $path = \dirname(__DIR__, 4).'/config/changelog.yaml';
        $raw = Yaml::parseFile($path);
        $declared = \is_array($raw) && \is_array($raw['releases'] ?? null) ? \count($raw['releases']) : 0;
        $changelog = new Changelog(\dirname($path, 2), $path);

        self::assertGreaterThan(0, $declared);
        self::assertCount($declared, $changelog->releases(), 'Every release of the file is read: none is dropped as malformed.');
        foreach ($changelog->releases() as $release) {
            self::assertMatchesRegularExpression('/^\d{4}\.\d{2}\.\d{2}(\.\d+)?$/', $release->version);
            self::assertSame(substr($release->version, 0, 10), $release->date->format('Y.m.d'), 'The version is the date of the release.');
        }
    }
}
