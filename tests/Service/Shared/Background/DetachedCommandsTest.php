<?php

declare(strict_types=1);

namespace App\Tests\Service\Shared\Background;

use App\Service\Shared\Background\DetachedCommands;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The command really runs, beside: started by the worker, and by a web request, which has no PHP_BINARY. */
final class DetachedCommandsTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/peyra-detached-'.bin2hex(random_bytes(6));
        mkdir($this->dir.'/bin', recursive: true);
        file_put_contents($this->dir.'/bin/console', '<?php file_put_contents(__DIR__."/out.tmp", implode(" ", array_slice($argv, 1)).ini_get("memory_limit")); rename(__DIR__."/out.tmp", __DIR__."/out");');
    }

    protected function tearDown(): void
    {
        @unlink($this->dir.'/bin/out');
        unlink($this->dir.'/bin/console');
        rmdir($this->dir.'/bin');
        rmdir($this->dir);
    }

    /** @return iterable<string, array{string}> */
    public static function binaries(): iterable
    {
        yield 'from a console' => [\PHP_BINARY];
        yield 'from a web request' => [''];
    }

    #[DataProvider('binaries')]
    public function testTheCommandRunsBeside(string $php): void
    {
        new DetachedCommands($this->dir, $php)->start('app:one:command');

        for ($i = 0; $i < 100 && !is_file($this->dir.'/bin/out'); ++$i) {
            usleep(50_000);
        }
        self::assertSame('app:one:command --no-interaction256M', file_get_contents($this->dir.'/bin/out'));
    }
}
