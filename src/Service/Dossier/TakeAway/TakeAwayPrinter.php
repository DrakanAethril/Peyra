<?php

declare(strict_types=1);

namespace App\Service\Dossier\TakeAway;

use App\Service\Shared\Pdf\PdfRenderer;
use App\Service\Shared\Pdf\PdfRenderingFailed;

/**
 * Prints the pages of a plan, one at a time (Gotenberg serves the whole class's screens meanwhile), after the reading
 * is over. A page already printed - by this work before it stopped, or for a classmate - is taken from the workshop. A
 * page Gotenberg refuses is tried once more after the others; once it refused three in a row it is down, and
 * the pages left are given up: the archive comes out all the same, its LISEZ-MOI names the PDFs it lacks.
 */
final readonly class TakeAwayPrinter
{
    private const int DOWN_AFTER = 3;

    public function __construct(private PdfRenderer $renderer, private TakeAwayWorkshop $workshop)
    {
    }

    /**
     * @param \Closure(int): bool $progress told the pages done; false gives the work up
     *
     * @return list<string>|null the labels of the PDFs not made, null when the work was given up
     */
    public function print(TakeAwayPlan $plan, \Closure $progress): ?array
    {
        $dress = $this->renderer->dressVersion();
        $queue = array_values(array_filter($plan->files, static fn (array $file): bool => null !== $file['page'] && !is_file($plan->onDisk($file['path']))));
        $done = \count(array_filter($plan->files, static fn (array $file): bool => null !== $file['page'])) - \count($queue);
        $failed = [];
        $inARow = 0;
        foreach ([false, true] as $again) {
            foreach ($again ? $failed : $queue as $rank => $file) {
                if ($inARow >= self::DOWN_AFTER) {
                    $failed[$rank] = $file;
                    continue;
                }
                if (0 === $done % 5 && !$progress($done)) {
                    return null;
                }
                try {
                    $this->page($plan, $file['path'], (string) $file['page'], $dress);
                    unset($failed[$rank]);
                    $inARow = 0;
                    ++$done;
                } catch (PdfRenderingFailed) {
                    $failed[$rank] = $file;
                    ++$inARow;
                }
            }
        }
        ksort($failed);
        $this->workshop->trimPrints();

        return array_column($failed, 'label');
    }

    private function page(TakeAwayPlan $plan, string $path, string $page, string $dress): void
    {
        $kept = $this->workshop->print($page, $dress);
        if (is_file($kept)) {
            touch($kept);
        } else {
            $written = file_put_contents($kept.'.tmp', $this->renderer->render((string) file_get_contents($plan->pagePath($page))));
            if (false === $written || 0 === $written) {
                @unlink($kept.'.tmp');
                throw new \RuntimeException('The disk of the archive takes no more.');
            }
            rename($kept.'.tmp', $kept);
        }
        copy($kept, $plan->onDisk($path)) ?: throw new \RuntimeException('The disk of the archive takes no more.');
    }
}
