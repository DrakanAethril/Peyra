<?php

declare(strict_types=1);

namespace App\Command\Shared;

use App\Service\EInvoicing\Cii\CiiReadRefused;
use App\Service\EInvoicing\FacturXReader;
use App\Service\Shared\Pdf\PdfRenderer;
use App\Service\Shared\Pdf\PdfRenderingFailed;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Diagnostic, never scheduled (docs/production.md): does Gotenberg answer, does it print with
 * the document fonts, and does it embed a Factur-X's XML so that it reads back. It makes a one-page document the way every printable document is made, reads
 * its page count back through Gotenberg, and keeps nothing. A random line in the page keeps the
 * render memo from answering in Gotenberg's place.
 */
#[AsCommand(name: 'app:pdf:check', description: 'Dit si Gotenberg répond et produit un PDF')]
final class PdfCheckCommand extends Command
{
    public function __construct(private readonly PdfRenderer $renderer, private readonly FacturXReader $facturXReader)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $nonce = bin2hex(random_bytes(8));
        $html = '<!doctype html><html lang="fr"><head><meta charset="utf-8"><link rel="stylesheet" href="doc-fonts.css"><link rel="stylesheet" href="doc.css"><link rel="stylesheet" href="doc-print.css"></head>'
            .'<body class="px-docbody"><p>Contrôle de Peyra · 1 234,56 € · '.$nonce.'</p></body></html>';

        try {
            $pdf = $this->renderer->render($html);
            $pages = $this->renderer->pageCount($pdf);
        } catch (PdfRenderingFailed $failure) {
            $io->error([$failure->getMessage(), 'Voir « dc logs gotenberg » et la ligne « Gotenberg failed on … » des journaux de php (docs/production.md).']);

            return Command::FAILURE;
        }
        if (1 !== $pages) {
            $io->error(\sprintf('Gotenberg a produit %d pages au lieu d’une.', $pages));

            return Command::FAILURE;
        }

        // A Factur-X comes out and reads back: the embedding of factur-x.xml is what the platform relies on.
        $xml = '<?xml version="1.0" encoding="UTF-8"?><check>'.$nonce.'</check>';
        try {
            $facturX = $this->renderer->facturXFromHtml($html, $xml);
            $back = $this->facturXReader->extract($facturX);
        } catch (PdfRenderingFailed|CiiReadRefused $failure) {
            $io->error(['Gotenberg ne produit pas de Factur-X relisible : '.$failure->getMessage(), 'Il faut Gotenberg 8.34 au moins (l’image est épinglée dans compose.yaml).']);

            return Command::FAILURE;
        }
        if ($back !== $xml) {
            $io->error('La Factur-X produite ne rend pas le XML qu’on y a mis.');

            return Command::FAILURE;
        }
        $io->success(\sprintf('Gotenberg répond et produit un PDF (%d octets, 1 page) et une Factur-X qui se relit.', \strlen($pdf)));

        return Command::SUCCESS;
    }
}
