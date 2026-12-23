<?php

declare(strict_types=1);

namespace App\Tests\Service\Dossier\TakeAway;

use App\Service\Dossier\TakeAway\TakeAwayPlan;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/** A pièce copied to the disk an archive is made on is whole, or the archive says it lacks it. */
final class TakeAwayPlanTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/peyra-plan-'.bin2hex(random_bytes(6));
        (new Filesystem())->mkdir($this->directory.'/files');
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    public function testAFileIsCopiedWhole(): void
    {
        $plan = $this->plan();
        $bytes = random_bytes(600_000);
        $plan->copy('pieces/fa-1.pdf', self::stream($bytes));
        self::assertSame($bytes, file_get_contents($plan->onDisk('pieces/fa-1.pdf')));
    }

    public function testAFullDiskIsToldRatherThanAPieceCutShort(): void
    {
        if (!file_exists('/dev/full')) {
            self::markTestSkipped('/dev/full is Linux’s.');
        }
        $plan = $this->plan();
        symlink('/dev/full', $plan->onDisk('pieces/fa-1.pdf'));
        $this->expectExceptionMessage('The disk of the archive takes no more.');
        $plan->copy('pieces/fa-1.pdf', self::stream('%PDF-1.7'));
    }

    private function plan(): TakeAwayPlan
    {
        return new TakeAwayPlan($this->directory, 'Atelier fictif', 'Inès', new \DateTimeImmutable('2026-01-15 10:00'), new \DateTimeImmutable('2026-01-15'));
    }

    /** @return resource */
    private static function stream(string $bytes)
    {
        $stream = fopen('php://memory', 'w+') ?: throw new \LogicException('Memory.');
        fwrite($stream, $bytes);
        rewind($stream);

        return $stream;
    }
}
