<?php

declare(strict_types=1);

namespace App\Service\Help;

use App\Enum\Accounting\EntryState;
use App\Twig\Shortcut;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * What the student's aide-mémoire (step 7.3) is generated from, so that it never drifts: the
 * keyboard shortcuts are read from the browser's own registry (assets/shortcuts/registry.js,
 * GLOBAL_SHORTCUTS - the one list the « ? » sheet and the shortcuts answer from), and the states
 * of an entry from EntryState, by their label as the screens print it.
 */
final readonly class StudentMemo
{
    public function __construct(
        #[Autowire('%kernel.project_dir%/assets/shortcuts/registry.js')]
        private string $registryFile,
    ) {
    }

    /**
     * The global shortcuts, in the registry's order.
     *
     * @return list<array{combo: string, key: string, label: string}>
     */
    public function shortcuts(): array
    {
        return $this->readList('GLOBAL_SHORTCUTS');
    }

    /**
     * The keys of the entry grid and the payslip, from the same file (GRID_SHORTCUTS).
     *
     * @return list<array{combo: string, key: string, label: string}>
     */
    public function gridShortcuts(): array
    {
        return $this->readList('GRID_SHORTCUTS');
    }

    /** @return list<array{combo: string, key: string, label: string}> */
    private function readList(string $name): array
    {
        $source = @file_get_contents($this->registryFile);
        if (false === $source || 1 !== preg_match('/'.$name.'\s*=\s*\[(.*?)\n\];/s', $source, $block)) {
            throw new \RuntimeException('The shortcut registry cannot be read.');
        }
        preg_match_all("/combo:\s*'((?:[^'\\\\]|\\\\.)*)',\s*label:\s*'((?:[^'\\\\]|\\\\.)*)'/", $block[1], $found, \PREG_SET_ORDER);

        $rows = [];
        foreach ($found as $match) {
            $rows[] = [
                'combo' => $match[1],
                'key' => Shortcut::label($match[1]),
                'label' => stripslashes($match[2]),
            ];
        }
        if ([] === $rows) {
            throw new \RuntimeException('The shortcut registry holds no shortcut.');
        }

        return $rows;
    }

    /** @return list<EntryState> */
    public function entryStates(): array
    {
        return EntryState::cases();
    }
}
