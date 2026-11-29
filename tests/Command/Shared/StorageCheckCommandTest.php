<?php

declare(strict_types=1);

namespace App\Tests\Command\Shared;

use App\Command\Shared\StorageCheckCommand;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\UnableToWriteFile;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/** `app:storage:check` goes through the storage the dossiers\' files use, and leaves nothing behind. */
final class StorageCheckCommandTest extends KernelTestCase
{
    public function testTheConfiguredStorageWritesReadsListsAndDeletes(): void
    {
        $tester = new CommandTester(new Application(self::bootKernel())->find('app:storage:check'));

        self::assertSame(0, $tester->execute([]));
        self::assertStringContainsString('Le stockage écrit, lit, liste et supprime.', $tester->getDisplay());
        self::assertSame([], self::getContainer()->get('documents.storage')->listContents('healthcheck', true)->toArray(), 'The probe file is deleted.');
    }

    public function testAStorageThatRefusesAWriteFailsAndSaysWhichStep(): void
    {
        $storage = $this->createStub(FilesystemOperator::class);
        $storage->method('write')->willThrowException(UnableToWriteFile::atLocation('healthcheck/x.txt', 'AccessDenied'));
        $tester = new CommandTester(new StorageCheckCommand($storage, 's3', 'peyra-documents', ''));

        self::assertSame(1, $tester->execute([]));
        $display = $tester->getDisplay();
        self::assertStringContainsString('Échec à l’étape « écrire »', $display);
        self::assertStringContainsString('AccessDenied', $display);
        self::assertStringContainsString('peyra-documents', $display);
    }

    public function testAStorageThatReadsBackAnotherFileFails(): void
    {
        $storage = $this->createStub(FilesystemOperator::class);
        $storage->method('read')->willReturn('autre chose');
        $tester = new CommandTester(new StorageCheckCommand($storage, 'local', '', ''));

        self::assertSame(1, $tester->execute([]));
        self::assertStringContainsString('Échec à l’étape « lire »', $tester->getDisplay());
    }
}
