<?php

declare(strict_types=1);

namespace App\Controller\EInvoicing;

use App\Entity\Dossier\Dossier;
use App\Entity\EInvoicing\EInvoice;
use App\Entity\EInvoicing\EInvoiceStatus;
use App\Enum\EInvoicing\LifecycleStatus;
use App\Security\Voter\DossierRightVoter;
use App\Service\Accounting\Entry\AssistanceLevels;
use App\Service\EInvoicing\Cii\CiiInvoiceReader;
use App\Service\EInvoicing\Platform\EInvoicePlatform;
use App\Service\Shared\Assistance\Assistance;
use App\Service\Shared\Storage\DossierFiles;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Plateforme agréée (simulée) › Facture émise (lot 6, step 6.3d; design-ux.md A13, the portal's
 * frame): an invoice deposited by the dossier, as the platform holds it - the timeline of its
 * lifecycle statuses (at level G, each one's definition), what the administration received (the
 * regulatory data of flow 1, read back from the XML deposited), the XML itself and the Factur-X kept.
 * Deposited from the invoice's fiche (« Déposer sur la plateforme », Ventes); reading: SALES_READ.
 * Nothing leaves Peyra.
 */
#[Route('/d/{dossier}/documents/platform', requirements: ['dossier' => '\d+'])]
final class EInvoicePlatformController extends AbstractController
{
    /** The Factur-X the platform received, as it was deposited - never rendered again. */
    #[Route('/issued/{number}/facturx', name: 'app_einvoice_issued_facturx', requirements: ['number' => '.+'], methods: ['GET'])]
    public function facturX(Dossier $dossier, string $number, EInvoicePlatform $platform, DossierFiles $files): Response
    {
        $einvoice = $this->issued($dossier, $number, $platform);
        $dossierId = (int) $dossier->getId();
        if (!$files->exists($dossierId, $einvoice->getPdfKey())) {
            throw new NotFoundHttpException('The Factur-X is missing.');
        }
        $stream = $files->readStream($dossierId, $einvoice->getPdfKey());
        $response = new StreamedResponse(static function () use ($stream): void {
            fpassthru($stream);
            fclose($stream);
        });
        $response->headers->set('Content-Type', 'application/pdf');
        $response->headers->set('Content-Length', (string) $files->size($dossierId, $einvoice->getPdfKey()));
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Cache-Control', 'private, no-store');
        $fallback = (string) preg_replace('/[^A-Za-z0-9._-]+/', '-', $einvoice->getNumber());
        $response->headers->set('Content-Disposition', HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $einvoice->getNumber().'.pdf', ('' === trim($fallback, '-.') ? 'facturx' : $fallback).'.pdf'));

        return $response;
    }

    #[Route('/issued/{number}', name: 'app_einvoice_issued', requirements: ['number' => '.+'], methods: ['GET'])]
    public function issuedInvoice(Dossier $dossier, string $number, EInvoicePlatform $platform, AssistanceLevels $levels): Response
    {
        $einvoice = $this->issued($dossier, $number, $platform);
        $statuses = $platform->statusesOf($einvoice);
        $explained = Assistance::at($levels->for($dossier))->explainsLifecycleStatuses();
        $definitions = [];
        if ($explained) {
            foreach ($statuses as $status) {
                $definitions[$status->getCode()->value] = $platform->definition($status->getCode());
            }
        }
        $latest = [] === $statuses ? null : $statuses[\count($statuses) - 1];

        return $this->render('einvoicing/platform/issued.html.twig', [
            'dossier' => $dossier,
            'einvoice' => $einvoice,
            'statuses' => array_reverse($statuses),
            'latest' => $latest,
            'rejected' => LifecycleStatus::Rejected === $latest?->getCode(),
            'definitions' => $definitions,
            'transmitted' => array_values(array_filter($statuses, static fn (EInvoiceStatus $status): bool => $status->isTransmitted())),
            'received' => CiiInvoiceReader::read($einvoice->getXml()),
            'xml' => self::readable($einvoice->getXml()),
        ]);
    }

    /** The XML deposited, indented for reading (the stored text is left as it is). */
    private static function readable(string $xml): string
    {
        $dom = new \DOMDocument();
        $dom->preserveWhiteSpace = false;
        if (!$dom->loadXML($xml, \LIBXML_NONET)) {
            return $xml;
        }
        $dom->formatOutput = true;

        return (string) $dom->saveXML();
    }

    private function issued(Dossier $dossier, string $number, EInvoicePlatform $platform): EInvoice
    {
        if (!$this->isGranted(DossierRightVoter::SALES_READ, $dossier)) {
            throw new NotFoundHttpException('Not allowed by the profile.');
        }

        return $platform->issued($dossier, $number) ?? throw new NotFoundHttpException('No such invoice on the platform.');
    }
}
