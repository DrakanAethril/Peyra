<?php

declare(strict_types=1);

namespace App\Tests\Service\EInvoicing;

use App\Enum\EInvoicing\CompanySize;
use App\Service\EInvoicing\EInvoicingCalendar;
use App\Service\EInvoicing\EInvoicingSettingsRules;
use PHPUnit\Framework\TestCase;

/**
 * A dossier's e-invoicing settings (step 6.3a): empty days are the legal ones, an earlier day is an
 * anticipation, a later one is refused with the legal day, and the platform is named and numbered.
 */
final class EInvoicingSettingsRulesTest extends TestCase
{
    public function testEmptyDaysKeepTheLegalOnes(): void
    {
        $errors = [];
        $fields = EInvoicingSettingsRules::check('small', '', '', 'Plateforme agréée simulée', '0238', $this->calendar(...), $errors);

        self::assertSame([], $errors);
        self::assertNotNull($fields);
        self::assertSame(CompanySize::Small, $fields->companySize);
        self::assertNull($fields->issuingFrom);
    }

    public function testAnEarlierDayIsAnAnticipation(): void
    {
        $errors = [];
        $fields = EInvoicingSettingsRules::check('small', '2027-01-01', '', 'Plateforme agréée simulée', 'ab12', $this->calendar(...), $errors);

        self::assertNotNull($fields);
        self::assertSame('AB12', $fields->platformNumber);
        self::assertTrue(EInvoicingSettingsRules::isAnticipation($fields->issuingFrom, new \DateTimeImmutable('2027-09-01')));
        self::assertFalse(EInvoicingSettingsRules::isAnticipation(null, new \DateTimeImmutable('2027-09-01')));
    }

    public function testALaterDayIsRefusedWithTheLegalOne(): void
    {
        $errors = [];
        self::assertNull(EInvoicingSettingsRules::check('small', '2027-09-02', '', 'P', '0238', $this->calendar(...), $errors));
        self::assertSame('Au plus tard le 01/09/2027, la date légale pour cette taille d’entreprise.', $errors['issuingFrom']);

        self::assertNull(EInvoicingSettingsRules::check('large', '', '2027-01-01', 'P', '0238', $this->calendar(...), $errors));
        self::assertStringContainsString('01/09/2026', $errors['eReportingFrom']);
    }

    public function testThePlatformAndTheSizeAreChecked(): void
    {
        $errors = [];
        self::assertNull(EInvoicingSettingsRules::check('huge', '', '', '', '02-8', $this->calendar(...), $errors));
        self::assertArrayHasKey('companySize', $errors);
        self::assertArrayHasKey('platformName', $errors);
        self::assertArrayHasKey('platformNumber', $errors);
    }

    public function testADayIsRefusedWhenTheCalendarIsMissing(): void
    {
        $errors = [];
        self::assertNull(EInvoicingSettingsRules::check('small', '2027-01-01', '', 'P', '0238', static fn (): ?EInvoicingCalendar => null, $errors));
        self::assertArrayHasKey('issuingFrom', $errors);
    }

    private function calendar(CompanySize $size): EInvoicingCalendar
    {
        $day = new \DateTimeImmutable(CompanySize::Large === $size ? '2026-09-01' : '2027-09-01');

        return new EInvoicingCalendar($day, $day);
    }
}
