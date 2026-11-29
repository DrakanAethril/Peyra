<?php

declare(strict_types=1);

namespace App\Service\Help;

use App\Enum\Help\HelpSection;
use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Block\Heading;
use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Extension\FrontMatter\Data\SymfonyYamlFrontMatterParser;
use League\CommonMark\Extension\FrontMatter\FrontMatterParser;
use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Node\StringContainerHelper;
use League\CommonMark\Parser\MarkdownParser;
use League\CommonMark\Renderer\HtmlRenderer;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\String\Slugger\AsciiSlugger;

/**
 * The teachers' help (lot 7, step 7.1): one Markdown file per article under docs/aide/enseignant/,
 * opened by a YAML header (`title`, `summary` - one sentence -, `section` - a HelpSection value -,
 * `order` - its rank in the section), the text starting at `##`. Read at each request: the files
 * are part of the release.
 *
 * The rendering is safe: raw HTML is escaped, and a link is kept only in one of four shapes - an
 * other article (`autre-article.md`, `autre-article.md#titre`), a heading of the page (`#titre`), a
 * screen of the application (`/teacher/…`) or an https address -, a picture only as a file of
 * public/aide/ (`capture.png`, served as /aide/capture.png). Anything else is drawn as its text and
 * listed in HelpArticle::$refused, which HelpLibraryTest keeps empty along with every link that
 * leads nowhere.
 */
final readonly class HelpLibrary
{
    private const string FILE = '/^[a-z0-9]+(?:-[a-z0-9]+)*\.md$/';
    private const array HEADER = ['title', 'summary', 'section', 'order'];

    public function __construct(
        #[Autowire('%kernel.project_dir%/docs/aide/enseignant')]
        private string $directory,
        private UrlGeneratorInterface $urls,
    ) {
    }

    /** @return list<HelpArticle> every article, by section then by rank */
    public function all(): array
    {
        $files = glob($this->directory.'/*.md') ?: [];
        $articles = array_map(fn (string $file): HelpArticle => $this->read($file), $files);
        usort($articles, static fn (HelpArticle $a, HelpArticle $b): int => [self::rank($a->section), $a->order, $a->slug] <=> [self::rank($b->section), $b->order, $b->slug]);

        return $articles;
    }

    /**
     * @param list<HelpArticle> $articles as all() gives them
     *
     * @return list<array{section: HelpSection, articles: list<HelpArticle>}> the three sections, even an empty one
     */
    public static function bySection(array $articles): array
    {
        return array_map(static fn (HelpSection $section): array => [
            'section' => $section,
            'articles' => array_values(array_filter($articles, static fn (HelpArticle $a): bool => $a->section === $section)),
        ], HelpSection::cases());
    }

    /**
     * @param list<HelpArticle> $articles as all() gives them
     */
    public static function after(array $articles, HelpArticle $article): ?HelpArticle
    {
        foreach ($articles as $i => $candidate) {
            if ($candidate->slug === $article->slug) {
                return $articles[$i + 1] ?? null;
            }
        }

        return null;
    }

    private static function rank(HelpSection $section): int
    {
        return (int) array_search($section, HelpSection::cases(), true);
    }

    private function read(string $file): HelpArticle
    {
        $name = basename($file);
        if (1 !== preg_match(self::FILE, $name)) {
            throw new \UnexpectedValueException(\sprintf('docs/aide/enseignant/%s: a help file is named in lower case, words joined by hyphens.', $name));
        }
        $input = (new FrontMatterParser(new SymfonyYamlFrontMatterParser()))->parse((string) file_get_contents($file));
        $header = $input->getFrontMatter();
        if (!\is_array($header) || array_keys($header) !== self::HEADER) {
            throw new \UnexpectedValueException(\sprintf('docs/aide/enseignant/%s: the header holds title, summary, section and order, in that order.', $name));
        }
        $title = $header['title'];
        $summary = $header['summary'];
        $section = \is_string($header['section']) ? HelpSection::tryFrom($header['section']) : null;
        $order = $header['order'];
        if (!\is_string($title) || '' === trim($title) || !\is_string($summary) || '' === trim($summary) || null === $section || !\is_int($order)) {
            throw new \UnexpectedValueException(\sprintf('docs/aide/enseignant/%s: a title and a summary as text, a section among %s, an order as a whole number.', $name, implode(', ', array_map(static fn (HelpSection $s): string => $s->value, HelpSection::cases()))));
        }

        $environment = new Environment(['html_input' => 'escape', 'allow_unsafe_links' => false, 'max_nesting_level' => 20]);
        $environment->addExtension(new CommonMarkCoreExtension());
        $document = (new MarkdownParser($environment))->parse($input->getContent());

        $slugger = new AsciiSlugger('fr');
        $outline = [];
        $anchors = [];
        $links = [];
        $images = [];
        $refused = [];
        $headings = [];
        $resources = [];
        foreach ($document->iterator() as $node) {
            if ($node instanceof Heading) {
                $headings[] = $node;
            } elseif ($node instanceof Link || $node instanceof Image) {
                $resources[] = $node;
            }
        }
        foreach ($headings as $heading) {
            if (1 === $heading->getLevel()) {
                throw new \UnexpectedValueException(\sprintf('docs/aide/enseignant/%s: the title is the header\'s; the text starts at « ## ».', $name));
            }
            $label = trim(StringContainerHelper::getChildText($heading));
            $base = $slugger->slug($label)->lower()->toString();
            $id = $base;
            for ($n = 2; \in_array($id, $anchors, true); ++$n) {
                $id = $base.'-'.$n;
            }
            $anchors[] = $id;
            $heading->data->set('attributes/id', $id);
            if (2 === $heading->getLevel()) {
                $outline[] = ['id' => $id, 'label' => $label];
            }
        }
        foreach ($resources as $resource) {
            $target = $resource->getUrl();
            if ($resource instanceof Image) {
                $path = $this->picture($target);
                if (null !== $path) {
                    $images[] = $path;
                    $resource->setUrl($path);
                    continue;
                }
            } else {
                $links[] = $target;
                $href = $this->link($target);
                if (null !== $href) {
                    $resource->setUrl($href);
                    if (str_starts_with($href, 'https://')) {
                        $resource->data->set('attributes/rel', 'noopener noreferrer');
                    }
                    continue;
                }
            }
            $refused[] = $target;
            $text = $resource instanceof Image ? [new Text(StringContainerHelper::getChildText($resource))] : $resource->children();
            foreach ($text as $child) {
                $resource->insertBefore($child);
            }
            $resource->detach();
        }

        return new HelpArticle(
            slug: substr($name, 0, -3),
            title: trim($title),
            summary: trim($summary),
            section: $section,
            order: $order,
            html: (new HtmlRenderer($environment))->renderDocument($document)->getContent(),
            outline: $outline,
            anchors: $anchors,
            links: $links,
            images: $images,
            refused: $refused,
        );
    }

    /** The address a link is drawn with, or null when its shape is not one of the four. */
    private function link(string $target): ?string
    {
        if (1 === preg_match('~^https://[^\s<>"]+$~', $target) || 1 === preg_match('~^#[a-z0-9-]+$~', $target)) {
            return $target;
        }
        if (1 === preg_match('~^([a-z0-9]+(?:-[a-z0-9]+)*)\.md(#[a-z0-9-]+)?$~', $target, $m)) {
            return $this->urls->generate('app_help_article', ['slug' => $m[1]]).($m[2] ?? '');
        }
        if (1 === preg_match('~^/teacher(?:/[A-Za-z0-9._-]+)*/?(?:\?[A-Za-z0-9=&%._-]*)?$~', $target)) {
            return $target;
        }

        return null;
    }

    /** The public path of a picture of public/aide/, or null when the target is not one. */
    private function picture(string $target): ?string
    {
        return 1 === preg_match('~^[a-z0-9]+(?:[-_/][a-z0-9]+)*\.(?:png|jpg|webp)$~', $target) ? '/aide/'.$target : null;
    }
}
