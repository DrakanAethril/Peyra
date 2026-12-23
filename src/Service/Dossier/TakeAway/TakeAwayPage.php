<?php

declare(strict_types=1);

namespace App\Service\Dossier\TakeAway;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Twig\Environment;

/**
 * The page an archive opens by itself, `index.html` and `peyra/` (step 6.4b), written beside the files it reads. It
 * runs on file://, where a browser refuses `fetch`, ES modules and the fonts of another file: the script is one classic
 * file, the stylesheets carry their fonts and drawings, sql.js, its WebAssembly and the base arrive as scripts of data.
 *
 * It brings nothing of the dossier that the archive does not already hold (step 6.4, rule 2): `base.js` is
 * `base/dossier.sqlite` byte for byte, `donnees.js` the manifest and the text of `requetes/`. Whatever is added here
 * must first be in one of them, hence through TakeAwayScope (TakeAwaySecretsTest reads these files like the others).
 */
final readonly class TakeAwayPage
{
    /** The icons page.js draws, each a <template> of index.html. */
    private const array ICONS = ['house', 'scale', 'book-text', 'book-copy', 'users', 'files', 'file-text', 'database', 'search', 'sheet', 'play', 'chevron-left', 'chevron-right'];

    private const array LICENCES = [
        'sql.js 1.13.0 (peyra/sqlite.js, peyra/moteur.js)' => 'assets/sqljs/LICENSE-sqljs.txt',
        'Inter (peyra/page.css)' => 'assets/fonts/OFL-Inter.txt',
        'IBM Plex Mono (peyra/page.css)' => 'assets/fonts/OFL-IBMPlexMono.txt',
        'Spectral (peyra/page.css)' => 'assets/fonts/OFL-Spectral.txt',
        'Lucide (index.html)' => 'assets/icons/LICENSE-lucide.txt',
    ];

    /** Read before anything else and without `peyra/`: hence in the page, and named by their hash in its policy. */
    private const string STYLE = <<<'CSS'
        .boot{max-width:34rem;margin:12vh auto;padding:0 1.5rem;font:1rem/1.5 system-ui,"Segoe UI",sans-serif;color:#14202b}.boot h1{margin:0 0 .75rem;font-size:1.375rem}.boot p,.boot ol{margin:0 0 .75rem}.boot ol{padding-left:1.25rem}
        .boot-incomplete,.boot-broken,.px-shell,.px-skip,.is-incomplete .boot-wait,.is-broken .boot-wait{display:none}.is-incomplete .boot-incomplete,.is-broken:not(.is-incomplete) .boot-broken{display:block}
        .is-drawn:not(.is-incomplete,.is-broken) .boot{display:none}.is-drawn:not(.is-incomplete,.is-broken) :is(.px-shell,.px-skip){display:revert-layer}
        CSS;

    /** A file of `peyra/` that does not load: the archive is not extracted. An error before the first screen: the browser cannot run the page. */
    private const string GUARD = <<<'JS'
        (function(){var root=document.documentElement;function broken(){if(!root.classList.contains('is-ready')){root.classList.add('is-broken')}}
        addEventListener('error',function(event){var name=event.target&&event.target.tagName;if(name==='SCRIPT'||name==='LINK'){root.classList.add('is-incomplete')}else{broken()}},true);
        addEventListener('unhandledrejection',broken)})();
        JS;

    public function __construct(
        private Environment $twig,
        #[Autowire('%kernel.project_dir%')]
        private string $projectDir,
    ) {
    }

    /**
     * Writes the page's files where the archive takes its own from (TakeAwayPlan::onDisk()).
     *
     * @param array<string, mixed> $manifest what `manifeste.json` will say, less the page's own files
     *
     * @return list<array{path: string, label: string, kind: string, page: null}>
     */
    public function write(TakeAwayPlan $plan, array $manifest): array
    {
        $files = [
            'index.html' => ['Le dossier à consulter dans un navigateur', $this->index()],
            'peyra/page.css' => ['Consultation : habillage', self::uncommented($this->stylesheet('px.css').$this->read('assets/take_away/page.css'))],
            'peyra/impression.css' => ['Consultation : impression', self::uncommented($this->stylesheet('print.css'))],
            'peyra/page.js' => ['Consultation : écrans', $this->script()],
            'peyra/sqlite.js' => ['Consultation : moteur SQL (sql.js)', $this->read('assets/sqljs/sql-wasm.js')],
            'peyra/moteur.js' => ['Consultation : moteur SQL (WebAssembly)', self::data('moteur', self::encoded($this->projectDir.'/assets/sqljs/sql-wasm.wasm'))],
            'peyra/base.js' => ['Consultation : copie de base/dossier.sqlite', self::data('base', self::encoded($plan->onDisk('base/dossier.sqlite')))],
            'peyra/donnees.js' => ['Consultation : copie du manifeste et des requêtes', self::data('archive', $this->archive($plan, $manifest))],
            'peyra/LICENCES.txt' => ['Consultation : licences', $this->licences()],
        ];
        $written = [];
        foreach ($files as $path => [$label, $bytes]) {
            if (\strlen($bytes) !== file_put_contents($plan->onDisk($path), $bytes)) {
                throw new \RuntimeException('The disk of the archive takes no more.');
            }
            $written[] = ['path' => $path, 'label' => $label, 'kind' => 'consultation', 'page' => null];
        }

        return $written;
    }

    private function index(): string
    {
        return $this->twig->render('dossier/take_away_page.html.twig', [
            'icons' => self::ICONS,
            'icon' => $this->drawing('assets/brand/favicon.svg'),
            'seal' => $this->drawing('assets/brand/seal-mini.svg'),
            'style' => self::STYLE,
            'guard' => self::GUARD,
            // `file:` is the disk, `'self'` the archive put on a site, `blob:` the worker page.js makes of its own texts:
            // nothing else is reachable, no request leaves.
            'policy' => \sprintf(
                "default-src 'none'; script-src 'self' file: 'wasm-unsafe-eval' '%s'; style-src 'self' file: '%s'; font-src data:; img-src data:; worker-src blob:; connect-src 'none'; base-uri 'none'; form-action 'none'",
                self::hash(self::GUARD),
                self::hash(self::STYLE),
            ),
        ]);
    }

    private function drawing(string $path): string
    {
        return 'data:image/svg+xml;base64,'.base64_encode($this->read($path));
    }

    /** page.js and what it shares with the Requêteur, as one classic script: their import and export words are taken off. */
    private function script(): string
    {
        $shared = (string) preg_replace('/^export (?=const |function )/m', '', $this->read('assets/sql_lab/text.js'));
        $page = (string) preg_replace('/^import .*;\n/m', '', $this->read('assets/take_away/page.js'));

        return "/* Peyra, GNU AGPL 3.0 ou ultérieure : voir LICENCES.txt */\n'use strict';\n(() => {\n".self::uncommented($shared."\n".$page)."})();\n";
    }

    /** Less its comments, written for whoever maintains Peyra: those that hold whole lines, the only ones these files have. */
    private static function uncommented(string $code): string
    {
        return (string) preg_replace(['#^\s*/\*.*?\*/\n#ms', '#^\s*//.*\n#m', '#\n{2,}#'], ['', '', "\n"], $code);
    }

    /** A stylesheet of assets/styles/ with the files it imports in their place, and what it links as data. */
    private function stylesheet(string $name): string
    {
        $css = $this->read('assets/styles/'.$name);
        $css = (string) preg_replace_callback('/^@import url\("([a-z\/-]+\.css)"\);$/m', fn (array $match): string => $this->stylesheet($match[1]), $css);
        $directory = \dirname('assets/styles/'.$name);

        return (string) preg_replace_callback('/url\("(\.[a-zA-Z0-9.\/_-]+\.(woff2|svg))"\)/', fn (array $match): string => \sprintf(
            'url("data:%s;base64,%s")',
            'svg' === $match[2] ? 'image/svg+xml' : 'font/woff2',
            base64_encode($this->read($directory.'/'.$match[1])),
        ), $css);
    }

    /**
     * What the page reads beside the base. `</script>` in a label or a query stays a text whatever the script is put in: `<` and `>` are escaped.
     *
     * @param array<string, mixed> $manifest
     */
    private function archive(TakeAwayPlan $plan, array $manifest): string
    {
        $manifest['requetes'] = array_map(static fn (array $query): array => [...$query, 'texte' => self::queryText($plan, $query['fichier'])], $plan->contents['requetes']);

        return json_encode($manifest, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_HEX_TAG);
    }

    /** The query of a file of `requetes/`, less its first line, which repeats its title (TakeAwayReader). */
    private static function queryText(TakeAwayPlan $plan, string $path): string
    {
        return rtrim(explode("\n", (string) file_get_contents($plan->onDisk($path)), 2)[1] ?? '');
    }

    /** A script that hands one thing to page.js. */
    private static function data(string $name, string $expression): string
    {
        return \sprintf("(window.peyra ??= {}).%s = %s;\n", $name, $expression);
    }

    private static function encoded(string $path): string
    {
        $bytes = file_get_contents($path);
        if (false === $bytes) {
            throw new \RuntimeException(\sprintf('« %s » cannot be read.', basename($path)));
        }

        return '"'.base64_encode($bytes).'"';
    }

    private function licences(): string
    {
        $parts = ["PEYRA\n\nCette page de consultation (index.html, peyra/page.js, peyra/page.css, peyra/impression.css) fait partie de Peyra,\nlogiciel libre sous licence GNU AGPL, version 3 ou ultérieure, sans aucune garantie.\nCode source : https://github.com/DrakanAethril/Peyra\nTexte de la licence : https://www.gnu.org/licenses/agpl-3.0.html\n\nLes données du dossier ne sont pas concernées par cette licence.\n"];
        foreach (self::LICENCES as $what => $path) {
            $parts[] = str_repeat('-', 72)."\n".$what."\n\n".trim($this->read($path))."\n";
        }

        return "\u{FEFF}".str_replace("\n", "\r\n", str_replace("\r\n", "\n", implode("\n", $parts)));
    }

    private static function hash(string $text): string
    {
        return 'sha256-'.base64_encode(hash('sha256', $text, true));
    }

    private function read(string $path): string
    {
        $text = file_get_contents($this->projectDir.'/'.$path);
        if (false === $text) {
            throw new \RuntimeException(\sprintf('« %s » cannot be read.', $path));
        }

        return $text;
    }
}
