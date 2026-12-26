<?php

declare(strict_types=1);

namespace App\Service\EInvoicing;

use App\Entity\Dossier\Dossier;
use App\Entity\EInvoicing\EInvoicingSettings;
use App\Entity\Identity\User;
use App\Enum\Audit\AuditAction;
use App\Enum\EInvoicing\CompanySize;
use App\Repository\EInvoicing\EInvoicingSettingsRepository;
use App\Service\Audit\AuditTrail;
use App\Service\Regulatory\MissingRegulatoryValue;
use App\Service\Regulatory\RegulatoryReader;
use App\Service\Regulatory\RegulatorySnapshot;
use App\Service\Shared\FrenchFormat;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The one door of a dossier's e-invoicing settings (lot 6, step 6.3a): what they are (the row, or the
 * defaults of a dossier without one), the legal calendar of a size read at the dossier's date, the
 * days the dossier actually enters the issuing and the e-reporting, and the save - checked whole by
 * EInvoicingSettingsRules, written to the dossier's trail, flushed.
 */
final readonly class EInvoicingSettingsSheet
{
    public function __construct(
        private EInvoicingSettingsRepository $settings,
        private RegulatoryReader $regulatory,
        private AuditTrail $auditTrail,
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function settingsOf(Dossier $dossier): EInvoicingSettings
    {
        return $this->settings->findOneBy(['dossier' => $dossier]) ?? new EInvoicingSettings($dossier);
    }

    /** The legal days of a size at the dossier's date; null when the dated values are not installed. */
    public function calendar(Dossier $dossier, CompanySize $size): ?EInvoicingCalendar
    {
        return self::legal($this->regulatory->of($dossier)->at($dossier->getDossierDate()), $size);
    }

    private static function legal(RegulatorySnapshot $snapshot, CompanySize $size): ?EInvoicingCalendar
    {
        try {
            $issuing = \DateTimeImmutable::createFromFormat('!Y-m-d', $snapshot->text('fiscal.einvoicing.issuing_from', $size->value));
            $eReporting = \DateTimeImmutable::createFromFormat('!Y-m-d', $snapshot->text('fiscal.einvoicing.ereporting_from', $size->value));
        } catch (MissingRegulatoryValue) {
            return null;
        }

        return false === $issuing || false === $eReporting ? null : new EInvoicingCalendar($issuing, $eReporting);
    }

    /**
     * The days the dossier enters the reform: those of its settings, else the legal ones of its size;
     * null when neither is known.
     */
    public function effective(Dossier $dossier): ?EInvoicingCalendar
    {
        return self::entered($this->settingsOf($dossier), $this->regulatory->of($dossier)->at($dossier->getDossierDate()));
    }

    /**
     * What effective() says of several dossiers, their dated values already read (RegulatoryReader::onTheDatesOf()), in one query.
     *
     * @param list<Dossier>                  $dossiers
     * @param array<int, RegulatorySnapshot> $snapshots by dossier
     *
     * @return array<int, ?EInvoicingCalendar>
     */
    public function effectiveOf(array $dossiers, array $snapshots): array
    {
        $settings = [];
        foreach ([] === $dossiers ? [] : $this->settings->findBy(['dossier' => $dossiers]) as $row) {
            $settings[(int) $row->getDossier()->getId()] = $row;
        }
        $calendars = [];
        foreach ($dossiers as $dossier) {
            $id = (int) $dossier->getId();
            $calendars[$id] = self::entered($settings[$id] ?? new EInvoicingSettings($dossier), $snapshots[$id]);
        }

        return $calendars;
    }

    private static function entered(EInvoicingSettings $settings, RegulatorySnapshot $snapshot): ?EInvoicingCalendar
    {
        $legal = self::legal($snapshot, $settings->getCompanySize());
        $issuing = $settings->getIssuingFrom() ?? $legal?->issuingFrom;
        $eReporting = $settings->getEReportingFrom() ?? $legal?->eReportingFrom;

        return null === $issuing || null === $eReporting ? null : new EInvoicingCalendar($issuing, $eReporting);
    }

    /**
     * Saved when every field holds; the faults by field otherwise, nothing written.
     *
     * @return array<string, string>
     */
    public function save(Dossier $dossier, string $companySize, string $issuingFrom, string $eReportingFrom, string $platformName, string $platformNumber, User $actor): array
    {
        $errors = [];
        $fields = EInvoicingSettingsRules::check($companySize, $issuingFrom, $eReportingFrom, $platformName, $platformNumber, fn (CompanySize $size): ?EInvoicingCalendar => $this->calendar($dossier, $size), $errors);
        if (null === $fields) {
            return $errors;
        }
        $settings = $this->settingsOf($dossier);
        $settings->describe($fields->companySize, $fields->issuingFrom, $fields->eReportingFrom, $fields->platformName, $fields->platformNumber);
        $this->entityManager->persist($settings);
        $this->auditTrail->inDossier($dossier, AuditAction::EInvoicingSettingsChanged, $actor, \sprintf(
            'Réglages de la facture électronique : %s, émission %s, e-reporting %s, %s (%s)',
            $fields->companySize->label(),
            null === $fields->issuingFrom ? 'à la date légale' : 'dès le '.FrenchFormat::date($fields->issuingFrom),
            null === $fields->eReportingFrom ? 'à la date légale' : 'dès le '.FrenchFormat::date($fields->eReportingFrom),
            $fields->platformName,
            $fields->platformNumber,
        ));
        $this->entityManager->flush();

        return [];
    }
}
