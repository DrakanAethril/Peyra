<?php

declare(strict_types=1);

namespace App\Controller\EInvoicing;

use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Enum\EInvoicing\CompanySize;
use App\Security\Voter\DossierRightVoter;
use App\Service\EInvoicing\EInvoicingSettingsRules;
use App\Service\EInvoicing\EInvoicingSettingsSheet;
use App\Service\Shared\DateValue;
use App\Service\Shared\PostValue;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Pièces › Factures électroniques › Réglages (lot 6, step 6.3a, gabarit F): the size of the company,
 * the days the dossier enters the issuing of electronic invoices and the e-reporting - empty, the
 * legal day of its size read at the dossier's date; earlier, an anticipation the screen says -, the
 * simulated platform's name and number. Anybody who opens the dossier reads; F10 saves for whoever
 * holds the dossier's settings (DOSSIER_SETTINGS). Every save goes through EInvoicingSettingsSheet.
 */
#[Route('/d/{dossier}/documents/einvoices', requirements: ['dossier' => '\d+'])]
final class EInvoicingSettingsController extends AbstractController
{
    #[Route('/settings', name: 'app_einvoicing_settings', methods: ['GET', 'POST'])]
    public function settings(Dossier $dossier, Request $request, EInvoicingSettingsSheet $sheet, #[CurrentUser] User $me): Response
    {
        $settings = $sheet->settingsOf($dossier);
        $editable = $this->isGranted(DossierRightVoter::SETTINGS, $dossier);
        $form = [
            'companySize' => $settings->getCompanySize()->value,
            'issuingFrom' => $settings->getIssuingFrom()?->format('Y-m-d') ?? '',
            'eReportingFrom' => $settings->getEReportingFrom()?->format('Y-m-d') ?? '',
            'platformName' => $settings->getPlatformName(),
            'platformNumber' => $settings->getPlatformNumber(),
        ];
        $errors = [];
        if ($request->isMethod('POST')) {
            if (!$editable || !$this->isCsrfTokenValid('einvoicing-settings-'.$dossier->getId(), PostValue::trimmed($request, '_token'))) {
                throw new NotFoundHttpException('Not allowed by the profile.');
            }
            foreach (array_keys($form) as $field) {
                $form[$field] = PostValue::trimmed($request, $field);
            }
            $errors = $sheet->save($dossier, $form['companySize'], $form['issuingFrom'], $form['eReportingFrom'], $form['platformName'], $form['platformNumber'], $me);
            if ([] === $errors) {
                $this->addFlash('status', 'Réglages de la facture électronique enregistrés.');

                return $this->redirectToRoute('app_einvoicing_settings', ['dossier' => $dossier->getId()], Response::HTTP_SEE_OTHER);
            }
        }
        $size = CompanySize::tryFrom($form['companySize']) ?? $settings->getCompanySize();
        $legal = $sheet->calendar($dossier, $size);
        $issuing = DateValue::parse($form['issuingFrom']);
        $eReporting = DateValue::parse($form['eReportingFrom']);

        return $this->render('einvoicing/settings.html.twig', [
            'dossier' => $dossier,
            'form' => $form,
            'errors' => $errors,
            'editable' => $editable,
            'sizes' => array_map(static fn (CompanySize $s): array => ['value' => $s->value, 'label' => $s->label()], CompanySize::cases()),
            'size' => $size,
            'legal' => $legal,
            'issuing' => $issuing,
            'ereporting' => $eReporting,
            'issuing_anticipated' => null !== $legal && EInvoicingSettingsRules::isAnticipation($issuing, $legal->issuingFrom),
            'ereporting_anticipated' => null !== $legal && EInvoicingSettingsRules::isAnticipation($eReporting, $legal->eReportingFrom),
        ], new Response(status: [] === $errors ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }
}
