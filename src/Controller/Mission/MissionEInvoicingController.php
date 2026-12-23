<?php

declare(strict_types=1);

namespace App\Controller\Mission;

use App\Entity\Document\Document;
use App\Entity\Identity\User;
use App\Entity\ThirdParty\ThirdParty;
use App\Enum\EInvoicing\LifecycleStatus;
use App\Enum\EInvoicing\StatusEmitter;
use App\Enum\ThirdParty\ThirdPartyKind;
use App\Repository\Document\DocumentRepository;
use App\Repository\Mission\MissionRepository;
use App\Repository\Tax\VatSettingsRepository;
use App\Repository\ThirdParty\ThirdPartyRepository;
use App\Security\Voter\DossierVoter;
use App\Service\Dossier\DossierContext;
use App\Service\EInvoicing\EInvoicingSettingsSheet;
use App\Service\EInvoicing\Platform\CustomerResponse;
use App\Service\EInvoicing\Platform\CustomerResponseJournal;
use App\Service\EInvoicing\Platform\LifecycleCodes;
use App\Service\Mission\MissionRefused;
use App\Service\Mission\MissionSheet;
use App\Service\Shared\PostValue;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Mission › Facture électronique (lot 6, step 6.3j1): the customers' answers the simulated platform writes on the
 * invoices the students deposit (a customer or all, a buyer's status, its motive or comment, a delay in days,
 * how many invoices; F10 saves, a row whose status is cleared goes, the empty row adds one), and what the
 * platform did with them in the dossiers the mission was given to (written, set aside and why); the suppliers'
 * invoices the template makes arrive as Factur-X (set on Mission › Pièces and the generator); a reminder of the
 * template's e-invoicing and VAT settings, with a link to change them in the template. The level of assistance is
 * the mission's own (Réglages). Its author's alone (MissionVoter), like every tab: part of the answer key.
 */
#[Route('/teacher/library/missions/{id}/einvoicing', requirements: ['id' => '\d+'])]
final class MissionEInvoicingController extends AbstractController
{
    use MissionControllerTrait;

    #[Route('', name: 'app_mission_einvoicing', methods: ['GET', 'POST'])]
    public function index(int $id, Request $request, MissionRepository $missions, MissionSheet $sheet, ThirdPartyRepository $thirdParties, DocumentRepository $documents, VatSettingsRepository $vatSettings, EInvoicingSettingsSheet $settings, LifecycleCodes $lifecycle, CustomerResponseJournal $journal, DossierContext $context, #[CurrentUser] User $me): Response
    {
        $mission = $this->tabMission($id, $missions, $request);
        $template = $mission->getTemplate();
        $customers = [];
        $arrivals = [];
        $reminder = null;
        if (null !== $template && $this->isGranted(DossierVoter::VIEW, $template)) {
            $context->within($template, function () use ($template, $thirdParties, $documents, $vatSettings, $settings, &$customers, &$arrivals, &$reminder): void {
                $customers = array_values(array_filter($thirdParties->findByDossier($template), static fn (ThirdParty $one): bool => ThirdPartyKind::Customer === $one->getKind()));
                $arrivals = array_values(array_filter(array_reverse($documents->findByDossier($template)), static fn (Document $piece): bool => $piece->isEInvoice()));
                $own = $settings->settingsOf($template);
                $legal = $settings->calendar($template, $own->getCompanySize());
                $effective = $settings->effective($template);
                $reminder = [
                    'size' => $own->getCompanySize(),
                    'issuingFrom' => $effective?->issuingFrom,
                    'eReportingFrom' => $effective?->eReportingFrom,
                    'issuingAnticipated' => null !== $legal && null !== $own->getIssuingFrom() && $own->getIssuingFrom() < $legal->issuingFrom,
                    'eReportingAnticipated' => null !== $legal && null !== $own->getEReportingFrom() && $own->getEReportingFrom() < $legal->eReportingFrom,
                    'debits' => $vatSettings->findOneBy(['dossier' => $template])?->isServicesOnDebits() ?? false,
                ];
            });
        }
        $codes = array_map(static fn (ThirdParty $one): string => $one->getCode(), $customers);
        $rows = array_map(self::row(...), $mission->getCustomerResponses());
        $errors = [];
        $status = Response::HTTP_OK;
        if ($request->isMethod('POST')) {
            $this->refuseBadToken($mission, $request);
            $rows = [];
            foreach (PostValue::rows($request, 'responses') as $posted) {
                $row = [];
                foreach (['key', 'customer', 'status', 'reason', 'comment', 'delay', 'count'] as $field) {
                    $row[$field] = str_replace("\r\n", "\n", $posted[$field] ?? '');
                }
                // A row whose status is cleared is taken away; the empty row at the end adds nothing.
                if ('' !== $row['status']) {
                    $rows[] = $row;
                }
            }
            try {
                $sheet->respondAsCustomers($mission, $rows, $codes, $me);
                $this->addFlash('status', 'Mission enregistrée.');

                return $this->redirectToRoute('app_mission_einvoicing', ['id' => $id], Response::HTTP_SEE_OTHER);
            } catch (MissionRefused $refused) {
                $errors = $refused->errors;
                $status = Response::HTTP_UNPROCESSABLE_ENTITY;
            }
        }

        return $this->render('mission/einvoicing.html.twig', [
            'mission' => $mission,
            'mission_tab' => 'einvoicing',
            'response_rows' => $rows,
            'errors' => $errors,
            'customer_options' => self::customerOptions($customers, $rows),
            'status_options' => array_map(static fn (LifecycleStatus $one): array => ['value' => (string) $one->value, 'label' => $one->value.' '.$one->label()], array_values(array_filter(LifecycleStatus::cases(), static fn (LifecycleStatus $one): bool => StatusEmitter::Buyer === $one->emitter()))),
            'reason_options' => array_map(static fn (string $code, string $label): array => ['value' => $code, 'label' => $code.' · '.$label], array_keys($lifecycle->refusalReasons()), array_values($lifecycle->refusalReasons())),
            'journal' => $journal->of($mission),
            'arrivals' => $arrivals,
            'reminder' => $reminder,
            'template_editable' => null !== $template && $this->isGranted(DossierVoter::EDIT, $template),
        ], new Response(status: $status));
    }

    /**
     * The template's customers, and a code an answer names that is no longer there: shown as it is, so that saving
     * refuses it rather than turning it silently into « Tous les clients ».
     *
     * @param list<ThirdParty>                          $customers
     * @param list<array{customer: string, ...<mixed>}> $rows
     *
     * @return list<array{value: string, label: string}>
     */
    private static function customerOptions(array $customers, array $rows): array
    {
        $options = [];
        foreach ($customers as $one) {
            $options[$one->getCode()] = ['value' => $one->getCode(), 'label' => $one->getCode().' · '.$one->getName()];
        }
        foreach ($rows as $row) {
            if ('' !== $row['customer'] && !isset($options[$row['customer']])) {
                $options[$row['customer']] = ['value' => $row['customer'], 'label' => $row['customer'].' · plus dans le modèle'];
            }
        }

        return array_values($options);
    }

    /** @return array{key: string, customer: string, status: string, reason: string, comment: string, delay: string, count: string} */
    private static function row(CustomerResponse $response): array
    {
        return [
            'key' => $response->key,
            'customer' => $response->customer ?? '',
            'status' => (string) $response->status->value,
            'reason' => $response->reason ?? '',
            'comment' => $response->comment ?? '',
            'delay' => (string) $response->delayDays,
            'count' => null === $response->count ? '' : (string) $response->count,
        ];
    }
}
