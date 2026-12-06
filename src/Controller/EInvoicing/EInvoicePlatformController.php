<?php

declare(strict_types=1);

namespace App\Controller\EInvoicing;

use App\Entity\Dossier\Dossier;
use App\Entity\EInvoicing\EInvoice;
use App\Entity\EInvoicing\EInvoiceStatus;
use App\Entity\Identity\User;
use App\Enum\EInvoicing\LifecycleStatus;
use App\Enum\EInvoicing\StatusEmitter;
use App\Security\Voter\DossierRightVoter;
use App\Security\Voter\DossierVoter;
use App\Service\Accounting\Entry\AssistanceLevels;
use App\Service\EInvoicing\Cii\CiiInvoiceReader;
use App\Service\EInvoicing\Platform\EInvoicePlatform;
use App\Service\EInvoicing\Platform\IssuedEInvoices;
use App\Service\EInvoicing\Platform\LifecycleCodes;
use App\Service\EInvoicing\Platform\LifecycleRules;
use App\Service\Shared\Assistance\Assistance;
use App\Service\Shared\DateValue;
use App\Service\Shared\Money;
use App\Service\Shared\Portal\PortalFault;
use App\Service\Shared\PostValue;
use App\Service\Shared\Storage\DossierFiles;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Plateforme agréée (simulée) › Facture émise (lot 6, step 6.3d; design-ux.md A13, the portal's
 * frame): an invoice deposited by the dossier, as the platform holds it - the timeline of its
 * lifecycle statuses (at level G, each one's definition), what the administration received (the
 * regulatory data of flow 1, read back from the XML deposited), the XML itself and the Factur-X kept.
 * Deposited from the invoice's fiche (« Déposer sur la plateforme », Ventes); reading: SALES_READ.
 * Nothing leaves Peyra.
 *
 * Step 6.3e adds the supplier's gestures under the timeline (SALES_VALIDATE): 209 Complétée after a 208, 212
 * Encaissée on an invoice whose VAT is due on receipt (proposed at levels G and B from the payments allocated to
 * it); « Établir l'avoir d'annulation » once refused or rejected (SALES_ENTER); and the teacher's buyer's status
 * set by hand in a student's dossier (DossierVoter::SET_DATE), signed with their name. A status the platform
 * refuses comes back as its motive on the page, nothing written.
 *
 * Step 6.3g: › Facture reçue, an invoice the platform made available to the dossier, and the buyer's answer.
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

    /** 209 Complétée (step 6.3e): the supplier answers a 208 Suspendue, saying in a comment what is attached. */
    #[Route('/issued/{number}/complete', name: 'app_einvoice_issued_complete', requirements: ['number' => '.+'], methods: ['POST'])]
    public function complete(Dossier $dossier, string $number, Request $request, EInvoicePlatform $platform, #[CurrentUser] User $me): Response
    {
        $einvoice = $this->gesture($dossier, $number, $request, $platform, DossierRightVoter::SALES_VALIDATE, 'einvoice-complete-');
        $fault = $platform->complete($einvoice, PostValue::trimmed($request, 'comment'), $me);

        return $this->answered($dossier, $einvoice, $fault, 'Statut 209 Complétée transmis au client.');
    }

    /** 212 Encaissée (step 6.3e): the day of the payment and its amounts by VAT rate (`collected-{index}`, in cents). */
    #[Route('/issued/{number}/collect', name: 'app_einvoice_issued_collect', requirements: ['number' => '.+'], methods: ['POST'])]
    public function collect(Dossier $dossier, string $number, Request $request, EInvoicePlatform $platform, #[CurrentUser] User $me): Response
    {
        $einvoice = $this->gesture($dossier, $number, $request, $platform, DossierRightVoter::SALES_VALIDATE, 'einvoice-collect-');
        $paidOn = DateValue::parse(PostValue::trimmed($request, 'paidOn'));
        $collected = [];
        foreach (array_keys($platform->totalsByRate($einvoice)) as $index => $rate) {
            $cents = PostValue::cents($request, 'collected-'.$index);
            if (null !== $cents) {
                $collected[$rate] = Money::cents($cents);
            }
        }
        $fault = null === $paidOn
            ? new PortalFault('REJ_INEX', 'La date de l’encaissement manque.', 'Un statut « Encaissée » porte la date du règlement reçu.')
            : ([] === array_filter($collected, static fn (Money $amount): bool => $amount->isPositive())
                ? new PortalFault('REJ_INEX', 'Le montant encaissé manque.', 'Un statut « Encaissée » porte le montant reçu, réparti par taux de TVA.')
                : $platform->collect($einvoice, $paidOn, $collected, $me));

        return $this->answered($dossier, $einvoice, $fault, 'Statut 212 Encaissée transmis : il part aussi à l’administration.');
    }

    /** A buyer's status the teacher sets by hand in a student's dossier (step 6.3e), signed with their name. */
    #[Route('/issued/{number}/buyer-status', name: 'app_einvoice_issued_buyer_status', requirements: ['number' => '.+'], methods: ['POST'])]
    public function buyerStatus(Dossier $dossier, string $number, Request $request, EInvoicePlatform $platform, #[CurrentUser] User $me): Response
    {
        $einvoice = $this->gesture($dossier, $number, $request, $platform, DossierVoter::SET_DATE, 'einvoice-buyer-');
        $status = LifecycleStatus::tryFrom(PostValue::nullableInt($request, 'status') ?? 0);
        if (null === $status || StatusEmitter::Buyer !== $status->emitter()) {
            throw new NotFoundHttpException('A buyer’s status only.');
        }
        $reason = PostValue::trimmed($request, 'reason');
        $fault = $platform->respondAsBuyer($einvoice, $status, '' === $reason ? null : $reason, PostValue::trimmed($request, 'comment'), $me);

        return $this->answered($dossier, $einvoice, $fault, \sprintf('Statut %d %s posé au nom du client.', $status->value, $status->label()));
    }

    /** « Établir l'avoir d'annulation » (step 6.3e): the internal credit note of a refused or rejected invoice, then its fiche. */
    #[Route('/issued/{number}/cancel', name: 'app_einvoice_issued_cancel', requirements: ['number' => '.+'], methods: ['POST'])]
    public function cancel(Dossier $dossier, string $number, Request $request, EInvoicePlatform $platform, #[CurrentUser] User $me): Response
    {
        $einvoice = $this->gesture($dossier, $number, $request, $platform, DossierRightVoter::SALES_ENTER, 'einvoice-cancel-');
        $credit = $platform->cancel($einvoice, $me);
        if (\is_string($credit)) {
            $this->addFlash('einvoice_refusal', $credit);

            return $this->redirectToRoute('app_einvoice_issued', ['dossier' => $dossier->getId(), 'number' => $einvoice->getNumber()], Response::HTTP_SEE_OTHER);
        }
        $this->addFlash('status', \sprintf('Avoir d’annulation de la facture %s établi en brouillon : validez-le pour l’enregistrer dans les comptes. Il ne part pas sur la plateforme.', $einvoice->getNumber()));

        return $this->redirectToRoute('app_sales_document', ['dossier' => $dossier->getId(), 'side' => 'sales', 'id' => $credit->getId()], Response::HTTP_SEE_OTHER);
    }

    #[Route('/issued/{number}', name: 'app_einvoice_issued', requirements: ['number' => '.+'], methods: ['GET'])]
    public function issuedInvoice(Dossier $dossier, string $number, EInvoicePlatform $platform, IssuedEInvoices $issued, LifecycleCodes $lifecycle, AssistanceLevels $levels): Response
    {
        $einvoice = $this->issued($dossier, $number, $platform);
        $statuses = $platform->statusesOf($einvoice);
        $assistance = Assistance::at($levels->for($dossier));
        $explained = $assistance->explainsLifecycleStatuses();
        $definitions = [];
        if ($explained) {
            foreach ($statuses as $status) {
                $definitions[$status->getCode()->value] = $platform->definition($status->getCode());
            }
        }
        $latest = [] === $statuses ? null : $statuses[\count($statuses) - 1];
        $posted = array_map(static fn (EInvoiceStatus $status): LifecycleStatus => $status->getCode(), $statuses);
        $table = $lifecycle->table();
        $allowed = static fn (LifecycleStatus $next): bool => null === LifecycleRules::refusal($table, $posted, $next);
        $document = $einvoice->getSalesDocument();
        $supplier = $this->isGranted(DossierRightVoter::SALES_VALIDATE, $dossier);
        $rates = array_keys($platform->totalsByRate($einvoice));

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
            'awaits_cancellation' => $platform->awaitsCancellation($einvoice),
            'cancellation' => null === $document ? null : $platform->cancellationOf($document),
            'can_cancel' => $this->isGranted(DossierRightVoter::SALES_ENTER, $dossier),
            'can_complete' => $supplier && $allowed(LifecycleStatus::Completed),
            'can_collect' => $supplier && !EInvoicePlatform::isClosed($statuses) && $allowed(LifecycleStatus::Collected),
            'on_receipts' => true === $document?->isVatOnReceipts(),
            'rates' => $rates,
            'to_declare' => $issued->toDeclare($einvoice),
            'proposal' => $assistance->proposesPaymentStatus() ? $issued->proposedCollection($einvoice) : null,
            'buyer_statuses' => $this->isGranted(DossierVoter::SET_DATE, $dossier) ? array_values(array_map(static fn (LifecycleStatus $status): array => ['value' => (string) $status->value, 'label' => $status->value.' '.$status->label()], array_filter(LifecycleStatus::cases(), static fn (LifecycleStatus $status): bool => StatusEmitter::Buyer === $status->emitter() && $allowed($status)))) : [],
            'refusal_options' => array_map(static fn (string $code, string $label): array => ['value' => $code, 'label' => $code.' · '.$label], array_keys($lifecycle->refusalReasons()), $lifecycle->refusalReasons()),
            'platform_explained' => $assistance->explainsPortalRejections(),
        ]);
    }

    /**
     * Plateforme agréée (simulée) › Facture reçue (step 6.3g): an invoice the platform made available to the dossier -
     * the timeline of its statuses (at level G, each one's definition), the buyer's answer (PURCHASES_VALIDATE), what
     * the supplier does after a suspension or a dispute, its XML. Reading: PURCHASES_READ. `{id}` is its pièce.
     */
    #[Route('/received/{id}', name: 'app_einvoice_received', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function receivedInvoice(Dossier $dossier, int $id, EInvoicePlatform $platform, LifecycleCodes $lifecycle, AssistanceLevels $levels): Response
    {
        $einvoice = $this->received($dossier, $id, $platform);
        $statuses = $platform->statusesOf($einvoice);
        $definitions = [];
        if (Assistance::at($levels->for($dossier))->explainsLifecycleStatuses()) {
            foreach ($statuses as $status) {
                $definitions[$status->getCode()->value] = $platform->definition($status->getCode());
            }
        }
        $posted = array_map(static fn (EInvoiceStatus $status): LifecycleStatus => $status->getCode(), $statuses);
        $table = $lifecycle->table();
        $answers = $this->isGranted(DossierRightVoter::PURCHASES_VALIDATE, $dossier)
            ? array_values(array_filter(LifecycleStatus::cases(), static fn (LifecycleStatus $status): bool => StatusEmitter::Buyer === $status->emitter() && null === LifecycleRules::refusal($table, $posted, $status)))
            : [];

        return $this->render('einvoicing/platform/received.html.twig', [
            'dossier' => $dossier,
            'einvoice' => $einvoice,
            'document' => $einvoice->getDocument(),
            'statuses' => array_reverse($statuses),
            'latest' => [] === $statuses ? null : $statuses[\count($statuses) - 1],
            'definitions' => $definitions,
            'received' => CiiInvoiceReader::read($einvoice->getXml()),
            'xml' => self::readable($einvoice->getXml()),
            'answer_options' => array_map(static fn (LifecycleStatus $status): array => ['value' => (string) $status->value, 'label' => $status->value.' '.$status->label()], $answers),
            'refusal_options' => array_map(static fn (string $code, string $label): array => ['value' => $code, 'label' => $code.' · '.$label], array_keys($lifecycle->refusalReasons()), $lifecycle->refusalReasons()),
            'platform_explained' => Assistance::at($levels->for($dossier))->explainsPortalRejections(),
        ]);
    }

    /** The buyer's answer to a received invoice (step 6.3g): a status 204 to 208, 210 with its motive, 211. */
    #[Route('/received/{id}/status', name: 'app_einvoice_received_status', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function answer(Dossier $dossier, int $id, Request $request, EInvoicePlatform $platform, #[CurrentUser] User $me): Response
    {
        $einvoice = $this->received($dossier, $id, $platform);
        if (!$this->isGranted(DossierRightVoter::PURCHASES_VALIDATE, $dossier) || !$this->isCsrfTokenValid('einvoice-answer-'.$einvoice->getId(), PostValue::trimmed($request, '_token'))) {
            throw new NotFoundHttpException('Not allowed by the profile.');
        }
        $status = LifecycleStatus::tryFrom(PostValue::nullableInt($request, 'status') ?? 0);
        if (null === $status || StatusEmitter::Buyer !== $status->emitter()) {
            $fault = new PortalFault('REJ_INEX', 'Choisissez le statut à envoyer au fournisseur.', 'L’acheteur répond à une facture reçue par un statut de 204 à 211.');
        } else {
            $reason = PostValue::trimmed($request, 'reason');
            $fault = $platform->answer($einvoice, $status, '' === $reason ? null : $reason, PostValue::trimmed($request, 'comment'), $me);
            if (null === $fault) {
                $this->addFlash('status', LifecycleStatus::Refused === $status
                    ? \sprintf('Statut 210 Refusée envoyé au fournisseur : la pièce %s est écartée, rien n’est comptabilisé.', $einvoice->getNumber())
                    : \sprintf('Statut %d %s envoyé au fournisseur.', $status->value, $status->label()));
            }
        }
        if (null !== $fault) {
            $this->addFlash('einvoice_fault', ['code' => $fault->code, 'motive' => $fault->motive, 'explanation' => $fault->explanation]);
        }

        return $this->redirectToRoute('app_einvoice_received', ['dossier' => $dossier->getId(), 'id' => $id], Response::HTTP_SEE_OTHER);
    }

    /** After a status: the page again, with the platform's motive when it refused one. */
    private function answered(Dossier $dossier, EInvoice $einvoice, ?PortalFault $fault, string $done): Response
    {
        if (null === $fault) {
            $this->addFlash('status', $done);
        } else {
            $this->addFlash('einvoice_fault', ['code' => $fault->code, 'motive' => $fault->motive, 'explanation' => $fault->explanation]);
        }

        return $this->redirectToRoute('app_einvoice_issued', ['dossier' => $dossier->getId(), 'number' => $einvoice->getNumber()], Response::HTTP_SEE_OTHER);
    }

    /** A gesture on an issued invoice: the right asked (404 without it) and the form's token. */
    private function gesture(Dossier $dossier, string $number, Request $request, EInvoicePlatform $platform, string $right, string $tokenPrefix): EInvoice
    {
        $einvoice = $this->issued($dossier, $number, $platform);
        if (!$this->isGranted($right, $dossier) || !$this->isCsrfTokenValid($tokenPrefix.$einvoice->getId(), PostValue::trimmed($request, '_token'))) {
            throw new NotFoundHttpException('Not allowed by the profile.');
        }

        return $einvoice;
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

    private function received(Dossier $dossier, int $id, EInvoicePlatform $platform): EInvoice
    {
        if (!$this->isGranted(DossierRightVoter::PURCHASES_READ, $dossier)) {
            throw new NotFoundHttpException('Not allowed by the profile.');
        }

        return $platform->received($dossier, $id) ?? throw new NotFoundHttpException('No such invoice on the platform.');
    }

    private function issued(Dossier $dossier, string $number, EInvoicePlatform $platform): EInvoice
    {
        if (!$this->isGranted(DossierRightVoter::SALES_READ, $dossier)) {
            throw new NotFoundHttpException('Not allowed by the profile.');
        }

        return $platform->issued($dossier, $number) ?? throw new NotFoundHttpException('No such invoice on the platform.');
    }
}
