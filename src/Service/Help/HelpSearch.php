<?php

declare(strict_types=1);

namespace App\Service\Help;

use App\Service\Accounting\Chart\AccountSearch;
use App\Service\Dossier\Search\SearchGroup;
use App\Service\Dossier\Search\SearchItem;
use App\Service\Dossier\Search\SearchSection;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The help's search in Ctrl K (step 7.8): every word typed must be held, accents and case aside, by
 * an article's title, summary or `##` headings. The title ranks first, then a heading (the line then
 * opens the article at that heading), then the summary; the contents order between equals. No index:
 * eleven small files, read at each request like the rest of the help.
 */
final readonly class HelpSearch
{
    public const int LIMIT = 8;

    public function __construct(private HelpLibrary $library, private UrlGeneratorInterface $urls)
    {
    }

    /** @return list<SearchSection> */
    public function search(string $query): array
    {
        $words = array_values(array_filter(explode(' ', AccountSearch::fold($query))));
        $articles = $this->library->all();
        $scored = [];
        foreach ($articles as $index => $article) {
            $match = [] === $words ? [3, null] : self::match($article, $words);
            if (null !== $match) {
                $scored[] = [$match[0], $index, $article, $match[1]];
            }
        }
        usort($scored, static fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

        $items = [];
        foreach (\array_slice($scored, 0, self::LIMIT) as [, , $article, $heading]) {
            $href = $this->urls->generate('app_help_article', ['slug' => $article->slug]).(null === $heading ? '' : '#'.$heading['id']);
            $items[] = new SearchItem(
                SearchGroup::Help,
                null === $heading ? $article->title : $heading['label'],
                $href,
                null === $heading ? $article->section->label() : $article->title,
                icon: 'book-text',
            );
        }

        return [] === $items ? [] : [new SearchSection(SearchGroup::Help, $items)];
    }

    /**
     * @param non-empty-list<string> $words
     *
     * @return array{int, array{id: string, label: string}|null}|null rank (0 title, 1 heading, 2 summary) and the heading held
     */
    private static function match(HelpArticle $article, array $words): ?array
    {
        $title = AccountSearch::fold($article->title);
        if (self::holds($title, $words)) {
            return [0, null];
        }
        foreach ($article->outline as $heading) {
            if (self::holds(AccountSearch::fold($heading['label']), $words)) {
                return [1, $heading];
            }
        }
        $all = AccountSearch::fold($article->title.' '.$article->summary.' '.implode(' ', array_column($article->outline, 'label')));

        return self::holds($all, $words) ? [2, null] : null;
    }

    /** @param non-empty-list<string> $words */
    private static function holds(string $text, array $words): bool
    {
        foreach ($words as $word) {
            if (!str_contains($text, $word)) {
                return false;
            }
        }

        return true;
    }
}
