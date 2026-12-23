<?php

declare(strict_types=1);

namespace App\Tests\Service\Help;

use App\Enum\Help\HelpSection;
use App\Service\Dossier\Source\DossierCases;
use App\Service\Dossier\Source\DossierSource;
use App\Service\Help\HelpArticle;
use App\Service\Help\HelpLibrary;
use App\Service\Mission\AnswerKey\DeliveredMissions;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Routing\Exception\ExceptionInterface as RoutingException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RouterInterface;

/**
 * The teachers' help (step 7.1): every article of docs/aide/enseignant/ reads, and every link it
 * holds leads somewhere - another article and its heading, a heading of the page, a screen of the
 * teacher space, a picture of public/aide/. Then the rendering's safety, on files written here.
 */
final class HelpLibraryTest extends KernelTestCase
{
    private const string ROOT = __DIR__.'/../../..';

    /** @var list<string> */
    private array $directories = [];

    protected function tearDown(): void
    {
        foreach ($this->directories as $directory) {
            array_map(unlink(...), glob($directory.'/*') ?: []);
            rmdir($directory);
        }
        parent::tearDown();
    }

    public function testEveryArticleReadsAndEveryLinkLeadsSomewhere(): void
    {
        $articles = $this->library()->all();
        self::assertNotEmpty($articles);
        $bySlug = [];
        $places = [];
        foreach ($articles as $article) {
            $bySlug[$article->slug] = $article;
            $place = $article->section->value.'#'.$article->order;
            self::assertNotContains($place, $places, \sprintf('%s: another article has this section and order.', $article->slug));
            $places[] = $place;
        }

        $router = self::getContainer()->get(RouterInterface::class);
        foreach ($articles as $article) {
            self::assertSame([], $article->refused, \sprintf('%s: links or pictures in no allowed shape.', $article->slug));
            self::assertNotEmpty($article->outline, \sprintf('%s: an article has at least one « ## » heading.', $article->slug));
            foreach ($article->links as $link) {
                $where = \sprintf('%s: « %s »', $article->slug, $link);
                if (str_starts_with($link, 'https://')) {
                    continue;
                }
                if (str_starts_with($link, '#')) {
                    self::assertContains(substr($link, 1), $article->anchors, $where.' names no heading of the page.');
                } elseif (1 === preg_match('/^([a-z0-9-]+)\.md(?:#(.+))?$/', $link, $m)) {
                    self::assertArrayHasKey($m[1], $bySlug, $where.' names no article.');
                    if (isset($m[2])) {
                        self::assertContains($m[2], $bySlug[$m[1]]->anchors, $where.' names no heading of that article.');
                    }
                } else {
                    try {
                        $route = $router->match((string) strtok($link, '?'));
                    } catch (RoutingException) {
                        $route = null;
                    }
                    self::assertNotNull($route, $where.' leads to no screen.');
                }
            }
            foreach ($article->images as $image) {
                self::assertFileExists(self::ROOT.'/public'.$image, \sprintf('%s: the picture %s is missing; bin/doc-shots makes it.', $article->slug, $image));
            }
        }
    }

    /** A « mission livrée » is cited by the name read in Bibliothèque › Missions (step 12.4), and each of them is somewhere. */
    public function testEveryDeliveredMissionTheHelpNamesExistsAndEachIsNamed(): void
    {
        $cases = self::getContainer()->get(DossierCases::class);
        $titles = [];
        foreach ([self::getContainer()->get(DossierSource::class), ...array_map(static fn (string $slug): ?DossierSource => $cases->find($slug), $cases->slugs())] as $source) {
            self::assertNotNull($source);
            $titles = [...$titles, ...array_column(self::getContainer()->get(DeliveredMissions::class)->of($source), 'title')];
        }
        $cited = [];
        foreach (glob(self::ROOT.'/docs/aide/enseignant/*.md') ?: [] as $file) {
            $text = (string) file_get_contents($file);
            foreach (preg_split('/\n\n|\n(?=- )/', $text) ?: [] as $paragraph) {
                preg_match_all('/« ([^»]+) »/u', $paragraph, $quotes);
                foreach ($quotes[1] as $quote) {
                    if (\in_array($quote, $titles, true)) {
                        $cited[$quote] = true;
                    } elseif (str_contains($paragraph, 'livrée') && !\in_array($quote, ['(version corrigée)', 'bon', 'mauvais'], true)) {
                        self::fail(\sprintf('%s nomme « %s » parmi les missions livrées : aucune ne porte ce nom.', basename($file), $quote));
                    }
                }
            }
        }
        self::assertSame([], array_values(array_diff(array_unique($titles), array_keys($cited))));
    }

    public function testEveryPictureTheCapturesListNamesIsOneAnArticleShows(): void
    {
        $shown = [];
        foreach ($this->library()->all() as $article) {
            $shown = [...$shown, ...$article->images];
        }
        $captures = json_decode((string) file_get_contents(self::ROOT.'/docs/aide/captures.json'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($captures);
        foreach ($captures as $capture) {
            self::assertIsArray($capture);
            self::assertIsString($capture['file'] ?? null);
            self::assertContains('/aide/'.$capture['file'], $shown, \sprintf('docs/aide/captures.json: %s is shown by no article.', $capture['file']));
        }
    }

    public function testTheRenderingEscapesHtmlAndKeepsOnlyTheFourShapesOfLink(): void
    {
        $directory = $this->directory([
            'essai.md' => <<<'MD'
                ---
                title: Essai
                summary: Un essai.
                section: conduire-la-classe
                order: 2
                ---

                ## Premier titre

                Texte <script>alert(1)</script> et <b>gras</b>.
                [classes](/teacher/classes), [autre](autre.md#suite), [ici](#premier-titre), [loin](https://example.org/x),
                [piège](javascript:alert(1)), [ailleurs](http://example.org), [relatif](../config.yaml).

                ## Premier titre

                ![Capture](essai-1.png) ![Distante](https://example.org/x.png)
                MD,
            'autre.md' => "---\ntitle: Autre\nsummary: Un autre.\nsection: prise-en-main\norder: 1\n---\n\n## Suite\n",
        ]);
        $articles = $this->library($directory)->all();

        self::assertSame(['autre', 'essai'], array_map(static fn (HelpArticle $a): string => $a->slug, $articles));
        $essai = $articles[1];
        self::assertSame(HelpSection::Classroom, $essai->section);
        self::assertSame([['id' => 'premier-titre', 'label' => 'Premier titre'], ['id' => 'premier-titre-2', 'label' => 'Premier titre']], $essai->outline);
        self::assertStringNotContainsString('<script', $essai->html);
        self::assertStringNotContainsString('<b>', $essai->html);
        self::assertStringContainsString('&lt;script&gt;', $essai->html);
        self::assertStringContainsString('<a href="/teacher/classes">classes</a>', $essai->html);
        self::assertStringContainsString('<a href="/teacher/help/autre#suite">autre</a>', $essai->html);
        self::assertStringContainsString('<a href="#premier-titre">ici</a>', $essai->html);
        self::assertStringContainsString('<a rel="noopener noreferrer" href="https://example.org/x">loin</a>', $essai->html);
        self::assertStringContainsString('<img src="/aide/essai-1.png" alt="Capture" />', $essai->html);
        self::assertStringNotContainsString('javascript', $essai->html);
        self::assertStringNotContainsString('http://example.org', $essai->html);
        self::assertStringNotContainsString('config.yaml', $essai->html);
        self::assertStringContainsString('piège', $essai->html);
        self::assertSame(['javascript:alert(1)', 'http://example.org', '../config.yaml', 'https://example.org/x.png'], $essai->refused);
        self::assertSame(['/aide/essai-1.png'], $essai->images);

        self::assertSame($essai, HelpLibrary::after($articles, $articles[0]));
        self::assertNull(HelpLibrary::after($articles, $essai));
        $sections = HelpLibrary::bySection($articles);
        self::assertSame([HelpSection::GettingStarted, HelpSection::FirstResources, HelpSection::Classroom, HelpSection::Processes, HelpSection::AccountingPayroll, HelpSection::Administration, HelpSection::Sharing, HelpSection::Troubleshooting], array_column($sections, 'section'));
        self::assertSame([], $sections[1]['articles']);
    }

    /** @return iterable<string, array{string, string}> */
    public static function badFiles(): iterable
    {
        yield 'header missing' => ['essai.md', "## Titre\n"];
        yield 'header out of order' => ['essai.md', "---\nsummary: Un essai.\ntitle: Essai\nsection: prise-en-main\norder: 1\n---\n"];
        yield 'unknown section' => ['essai.md', "---\ntitle: Essai\nsummary: Un essai.\nsection: divers\norder: 1\n---\n"];
        yield 'order as text' => ['essai.md', "---\ntitle: Essai\nsummary: Un essai.\nsection: prise-en-main\norder: premier\n---\n"];
        yield 'a second title' => ['essai.md', "---\ntitle: Essai\nsummary: Un essai.\nsection: prise-en-main\norder: 1\n---\n\n# Titre\n"];
        yield 'file name' => ['Essai_1.md', "---\ntitle: Essai\nsummary: Un essai.\nsection: prise-en-main\norder: 1\n---\n"];
    }

    #[DataProvider('badFiles')]
    public function testAFileOutOfTheConventionIsRefused(string $name, string $content): void
    {
        $library = $this->library($this->directory([$name => $content]));

        $this->expectException(\UnexpectedValueException::class);
        $library->all();
    }

    private function library(?string $directory = null): HelpLibrary
    {
        return new HelpLibrary($directory ?? self::ROOT.'/docs/aide/enseignant', self::getContainer()->get(UrlGeneratorInterface::class));
    }

    /** @param array<string, string> $files */
    private function directory(array $files): string
    {
        $directory = sys_get_temp_dir().'/peyra-help-'.bin2hex(random_bytes(4));
        mkdir($directory);
        $this->directories[] = $directory;
        foreach ($files as $name => $content) {
            file_put_contents($directory.'/'.$name, $content);
        }

        return $directory;
    }
}
