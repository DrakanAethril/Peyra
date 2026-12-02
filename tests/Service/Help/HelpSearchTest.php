<?php

declare(strict_types=1);

namespace App\Tests\Service\Help;

use App\Service\Help\HelpSearch;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/** The help's search in Ctrl K (step 7.8): titles, headings and summaries, accents and case aside. */
final class HelpSearchTest extends KernelTestCase
{
    /** @return list<string> the addresses of the lines */
    private function hrefs(string $query): array
    {
        $sections = self::getContainer()->get(HelpSearch::class)->search($query);

        return [] === $sections ? [] : array_map(static fn ($item): string => $item->href, $sections[0]->items);
    }

    public function testATitleWordFindsItsArticleFirstWhateverTheAccentsAndTheCase(): void
    {
        $hrefs = $this->hrefs('RESTAURATION');
        self::assertSame('/teacher/help/points-de-restauration', $hrefs[0]);
        self::assertSame($hrefs, $this->hrefs('restauration'));
    }

    public function testAHeadingOpensItsArticleAtThatHeading(): void
    {
        $hrefs = $this->hrefs('passage de classe');
        self::assertContains('/teacher/help/classes#a-la-rentree-le-passage-de-classe', $hrefs);
    }

    public function testEveryWordMustBeHeldAndNothingFoundGivesNoLine(): void
    {
        self::assertSame([], $this->hrefs('xylophone'));
        self::assertSame([], $this->hrefs('restauration xylophone'));
    }

    public function testAnEmptyFieldListsTheContents(): void
    {
        self::assertCount(HelpSearch::LIMIT, $this->hrefs(''));
    }
}
