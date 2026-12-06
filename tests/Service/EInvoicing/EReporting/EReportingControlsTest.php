<?php

declare(strict_types=1);

namespace App\Tests\Service\EInvoicing\EReporting;

use App\Service\Document\VatLine;
use App\Service\EInvoicing\EReporting\EReportingB2cLine;
use App\Service\EInvoicing\EReporting\EReportingB2cPaymentLine;
use App\Service\EInvoicing\EReporting\EReportingContent;
use App\Service\EInvoicing\EReporting\EReportingControls;
use App\Service\EInvoicing\EReporting\EReportingFrequency;
use App\Service\EInvoicing\EReporting\EReportingInternationalLine;
use App\Service\EInvoicing\EReporting\EReportingPaymentLine;
use App\Service\EInvoicing\EReporting\EReportingPeriod;
use App\Service\EInvoicing\EReporting\EReportingPeriods;
use App\Service\Shared\Money;
use App\Service\Shared\Portal\PortalFault;
use PHPUnit\Framework\TestCase;

/**
 * What the simulated platform checks of a transmission of transactions (step 6.3h) or of payments (step 6.3i):
 * REJ_PER, REJ_UNI, REJ_SEMAN, REJ_COH, one motive per code and every finding named.
 */
final class EReportingControlsTest extends TestCase
{
    private const array REASONS = ['REJ_SEMAN' => 'Donnée obligatoire absente', 'REJ_UNI' => 'Période déjà transmise', 'REJ_COH' => 'Données incohérentes', 'REJ_PER' => 'Période non terminée'];

    public function testAWellFormedTransmissionAfterThePeriodPasses(): void
    {
        self::assertSame([], EReportingControls::check(self::content(), self::period(), new \DateTimeImmutable('2026-11-11'), null, self::REASONS));
    }

    public function testBeforeTheEndOfThePeriod(): void
    {
        $faults = EReportingControls::check(self::content(), self::period(), new \DateTimeImmutable('2026-11-10'), null, self::REASONS);

        self::assertSame(['REJ_PER'], self::codes($faults));
        self::assertSame('Période non terminée : la période du 01/11/2026 au 10/11/2026 se transmet à partir du 11/11/2026.', $faults[0]->motive);
        self::assertNotSame('', $faults[0]->explanation);
    }

    public function testAPeriodAlreadyTransmitted(): void
    {
        self::assertSame(['REJ_UNI'], self::codes(EReportingControls::check(self::content(), self::period(), new \DateTimeImmutable('2026-11-15'), 'ER-2026-000001', self::REASONS)));
    }

    public function testAMissingSirenPartyOrCategory(): void
    {
        $content = self::content('', null, null);

        $faults = EReportingControls::check($content, self::period(), new \DateTimeImmutable('2026-11-15'), null, self::REASONS);

        self::assertSame(['REJ_SEMAN'], self::codes($faults));
        self::assertStringContainsString('SIREN', $faults[0]->motive);
        self::assertStringContainsString('identifiant de Chalets Muller absent (FV-2026-0300', $faults[0]->motive);
        self::assertStringContainsString('catégorie de l’opération absente (FV-2026-0300)', $faults[0]->motive);
    }

    public function testAnIncoherentLineToTheCentPerDocument(): void
    {
        // Two documents aggregated: two cents of tolerance; three cents off is incoherent.
        $b2c = [new EReportingB2cLine(new \DateTimeImmutable('2026-11-05'), 'TLB1', '20', Money::cents(100000), Money::cents(20003), [['id' => null, 'number' => 'FV-1'], ['id' => null, 'number' => 'FV-2']])];
        $tolerated = [new EReportingB2cLine(new \DateTimeImmutable('2026-11-05'), 'TLB1', '20', Money::cents(100000), Money::cents(20002), [['id' => null, 'number' => 'FV-1'], ['id' => null, 'number' => 'FV-2']])];
        $international = [self::international('20', 10000, 2002)];

        self::assertSame(['REJ_COH'], self::codes(EReportingControls::check(new EReportingContent('552100554', true, $b2c, []), self::period(), new \DateTimeImmutable('2026-11-15'), null, self::REASONS)));
        self::assertSame([], EReportingControls::check(new EReportingContent('552100554', true, $tolerated, []), self::period(), new \DateTimeImmutable('2026-11-15'), null, self::REASONS));
        $faults = EReportingControls::check(new EReportingContent('552100554', true, [], $international), self::period(), new \DateTimeImmutable('2026-11-15'), null, self::REASONS);
        self::assertSame(['REJ_COH'], self::codes($faults));
        self::assertStringContainsString('FV-2026-0300 au taux de 20 %', $faults[0]->motive);
    }

    public function testEveryCodeInItsOrder(): void
    {
        $faults = EReportingControls::check(self::content(''), self::period(), new \DateTimeImmutable('2026-11-01'), 'ER-2026-000001', self::REASONS);

        self::assertSame(['REJ_PER', 'REJ_UNI', 'REJ_SEMAN'], self::codes($faults));
    }

    public function testPaymentsAreCheckedTooAnInternationalOneAgainstTheInvoicesTotal(): void
    {
        $period = EReportingPeriods::containing(new \DateTimeImmutable('2026-12-01'), new EReportingFrequency(EReportingFrequency::MONTH, [10]));
        $b2c = new EReportingB2cPaymentLine(new \DateTimeImmutable('2026-12-05'), '20', Money::cents(34857), [['id' => null, 'number' => 'FV-2026-0300']]);
        // 1 500,00 received on an invoice of 4 000,00 at 0 %: coherent.
        $legno = new EReportingPaymentLine(null, 'FV-2026-0310', new \DateTimeImmutable('2026-11-20'), new \DateTimeImmutable('2026-12-10'), 'Legno Design', 'IT', 'IT99999999999', ['0' => Money::cents(150000)], ['0' => Money::cents(400000)]);
        self::assertSame([], EReportingControls::check(new EReportingContent('552100554', false, [], [], [], [$b2c], [$legno]), $period, new \DateTimeImmutable('2027-01-04'), null, self::REASONS));

        // Without its identifier, and 4 500,00 received on 4 000,00; a rate the invoice does not carry.
        $over = new EReportingPaymentLine(null, 'FV-2026-0311', new \DateTimeImmutable('2026-11-20'), new \DateTimeImmutable('2026-12-10'), 'Chalets Muller', 'CH', null, ['0' => Money::cents(450000), '20' => Money::cents(100)], ['0' => Money::cents(400000)]);
        $faults = EReportingControls::check(new EReportingContent('552100554', false, [], [], [], [$b2c], [$over]), $period, new \DateTimeImmutable('2027-01-04'), null, self::REASONS);

        self::assertSame(['REJ_SEMAN', 'REJ_COH'], self::codes($faults));
        self::assertSame('Donnée obligatoire absente : identifiant de Chalets Muller absent (encaissement de FV-2026-0311, fiche du tiers).', $faults[0]->motive);
        self::assertStringContainsString('FV-2026-0311 au taux de 0 % : 4 500,00', self::flat($faults[1]->motive));
        self::assertStringContainsString('pour un total de 4 000,00', self::flat($faults[1]->motive));
        self::assertStringContainsString('FV-2026-0311 au taux de 20 % : 1,00', self::flat($faults[1]->motive));
    }

    private static function flat(string $text): string
    {
        return str_replace(["\u{202F}", "\u{A0}"], ' ', $text);
    }

    private static function period(): EReportingPeriod
    {
        return EReportingPeriods::containing(new \DateTimeImmutable('2026-11-05'), new EReportingFrequency(EReportingFrequency::DECADE, [20, 30, 10]));
    }

    private static function content(string $siren = '552100554', ?string $partyId = 'CHE-999.999.999', ?string $category = 'LB'): EReportingContent
    {
        return new EReportingContent($siren, true, [
            new EReportingB2cLine(new \DateTimeImmutable('2026-11-05'), 'TPS1', '10', Money::cents(130000), Money::cents(13000), [['id' => null, 'number' => 'FV-2026-0258']]),
        ], [self::international('0', 1135000, 0, $partyId, $category)]);
    }

    private static function international(string $rate, int $base, int $vat, ?string $partyId = 'CHE-999.999.999', ?string $category = 'LB'): EReportingInternationalLine
    {
        return new EReportingInternationalLine(EReportingInternationalLine::SALE, null, 'invoice', 'FV-2026-0300', new \DateTimeImmutable('2026-11-06'), 'Chalets Muller', 'CH', $partyId, $category, null, null, [new VatLine($rate, Money::cents($base), Money::cents($vat))]);
    }

    /**
     * @param list<PortalFault> $faults
     *
     * @return list<string>
     */
    private static function codes(array $faults): array
    {
        return array_map(static fn (PortalFault $fault): string => $fault->code, $faults);
    }
}
