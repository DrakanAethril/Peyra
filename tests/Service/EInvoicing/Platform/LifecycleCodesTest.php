<?php

declare(strict_types=1);

namespace App\Tests\Service\EInvoicing\Platform;

use App\Enum\EInvoicing\LifecycleStatus;
use App\Enum\EInvoicing\StatusEmitter;
use App\Service\EInvoicing\Platform\LifecycleCodes;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * config/einvoicing/lifecycle.yaml and LifecycleStatus say the same thing (step 6.3d): the fourteen
 * codes, their labels, the four mandatory ones and who emits each; the file reads whole.
 */
final class LifecycleCodesTest extends TestCase
{
    private const string FILE = __DIR__.'/../../../../config/einvoicing/lifecycle.yaml';

    public function testTheFileReadsWhole(): void
    {
        $codes = new LifecycleCodes(self::FILE);
        $codes->check();

        self::assertSame([LifecycleStatus::Deposited, LifecycleStatus::Rejected], $codes->table()->initial);
        self::assertSame([LifecycleStatus::Issued, LifecycleStatus::Received, LifecycleStatus::MadeAvailable], $codes->table()->automatic);
        self::assertSame([LifecycleStatus::Refused, LifecycleStatus::Rejected], $codes->table()->terminal);
        self::assertSame(['DOUBLON', 'DEST_INC', 'SIRET_ERR', 'CALCUL_ERR', 'TX_TVA_ERR', 'NON_CONFORME'], array_keys($codes->rejectionReasons()));
        self::assertNotSame('', $codes->definition(LifecycleStatus::Collected));
    }

    public function testTheEnumIsTheFile(): void
    {
        /** @var array{statuses: list<array{code: int, label: string, mandatory: bool, emitted_by: string}>} $file */
        $file = Yaml::parseFile(self::FILE);
        self::assertCount(\count(LifecycleStatus::cases()), $file['statuses']);
        foreach ($file['statuses'] as $row) {
            $status = LifecycleStatus::from($row['code']);
            self::assertSame($row['label'], $status->label(), (string) $row['code']);
            self::assertSame($row['mandatory'], $status->isMandatory(), (string) $row['code']);
            $emitter = str_starts_with($row['emitted_by'], 'platform') ? StatusEmitter::Platform : (str_starts_with($row['emitted_by'], 'supplier') ? StatusEmitter::Supplier : StatusEmitter::Buyer);
            self::assertSame($emitter, $status->emitter(), (string) $row['code']);
        }
    }
}
