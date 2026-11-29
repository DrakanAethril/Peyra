<?php

declare(strict_types=1);

namespace App\Service\Help;

use App\Enum\Help\HelpSection;

/**
 * One article of the teachers' help, read from its Markdown file by HelpLibrary: its header, its
 * HTML (safe: raw HTML escaped, links checked), its outline (the `##` headings, « Sur cette page »)
 * and what the tests need to check it - every anchor, every link and picture as written, and those
 * the renderer refused and left as text.
 */
final readonly class HelpArticle
{
    /**
     * @param list<array{id: string, label: string}> $outline the `##` headings, in order
     * @param list<string>                            $anchors every heading id the page carries
     * @param list<string>                            $links   every link target, as written in the file
     * @param list<string>                            $images  every picture, as its public path (/aide/…)
     * @param list<string>                            $refused the link and picture targets drawn as text
     */
    public function __construct(
        public string $slug,
        public string $title,
        public string $summary,
        public HelpSection $section,
        public int $order,
        public string $html,
        public array $outline,
        public array $anchors,
        public array $links,
        public array $images,
        public array $refused,
    ) {
    }
}
