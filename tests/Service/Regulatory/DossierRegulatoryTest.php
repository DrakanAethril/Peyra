<?php

declare(strict_types=1);

namespace App\Tests\Service\Regulatory;

use App\Entity\Dossier\Dossier;
use App\Entity\Identity\SchoolYear;
use App\Entity\Identity\User;
use App\Entity\Payroll\MonthlyPayslip;
use App\Entity\Regulatory\RegulatoryValue;
use App\Enum\Dossier\CopyKind;
use App\Enum\Dossier\DossierKind;
use App\Enum\Identity\AccountKind;
use App\Enum\Identity\EntryBasis;
use App\Repository\Payroll\MonthlyPayslipRepository;
use App\Service\Dossier\Build\Validation\BuildReferencesReader;
use App\Service\Dossier\Copy\DossierCopier;
use App\Service\Dossier\Demo\DemoInstaller;
use App\Service\Dossier\DossierContext;
use App\Service\Dossier\Source\DossierCases;
use App\Service\Dossier\Source\DossierSource;
use App\Service\Payroll\Engine\Payslip;
use App\Service\Payroll\Engine\PayslipAdjustments;
use App\Service\Payroll\Engine\ShortContractAllowance;
use App\Service\Payroll\Payslip\PayslipBook;
use App\Service\Payroll\Payslip\PayslipElements;
use App\Service\Regulatory\RegulatoryReader;
use App\Service\Regulatory\RegulatorySync;
use App\Service\Regulatory\RegulatorySyncReport;
use App\Service\Shared\Money;
use App\Tests\Support\DossierFixtures;
use App\Tests\Support\RegulatoryFixtures;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The regulatory values a dossier reads (step 9D.5b): the minimum wage of December 2026 for a new dossier, the one noted down
 * on 30/11/2026 for Peyra's three companies and every copy of them, up to the end of that year.
 */
final class DossierRegulatoryTest extends KernelTestCase
{
    /** Every value the decree of 25/11/2026 moves, and what a dossier that noted its values on 30/11 reads instead. */
    private const array DECEMBER = [
        'social.smic_hourly' => ['12.51', '12.31'],
        'social.smic_monthly' => ['1897.35', '1867.02'],
        'social.minimum_garanti' => ['4.39', '4.35'],
    ];

    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        self::getContainer()->get(RegulatorySync::class)->run(new \DateTimeImmutable('2026-12-24 09:00'));
        $this->em->flush();
    }

    public function testANewDossierReadsDecemberAndANotedOneKeepsWhatItNoted(): void
    {
        $new = self::dossier();
        $noted = self::dossier('2026-11-30');
        $reader = self::getContainer()->get(RegulatoryReader::class);

        self::assertNull($new->getRegulatoryAsOf(), 'Un dossier créé n’a rien relevé : il lit toutes les valeurs.');
        foreach (self::DECEMBER as $key => [$december, $before]) {
            foreach (['2026-12-01', '2026-12-31'] as $day) {
                self::assertSame($december, (string) $reader->of($new)->at(new \DateTimeImmutable($day))->decimal($key), $key.' '.$day);
                self::assertSame($before, (string) $reader->of($noted)->at(new \DateTimeImmutable($day))->decimal($key), $key.' '.$day);
            }
            self::assertSame($before, (string) $reader->of($new)->at(new \DateTimeImmutable('2026-11-30'))->decimal($key));
            self::assertSame($before, (string) $reader->of($noted)->at(new \DateTimeImmutable('2026-11-30'))->decimal($key));
        }
        $minor = static fn (Dossier $dossier): array => (array) $reader->of($dossier)->at(new \DateTimeImmutable('2026-12-31'))->value('social.smic_hourly_minor')->getTree();
        self::assertSame(['age_17_to_18' => '11.26', 'under_17' => '10.01'], array_map(strval(...), $minor($new)));
        self::assertNotSame($minor($new), $minor($noted));
        // The general reduction keeps the minimum wage of the 1st of January in both (D241-7 du code de la sécurité sociale).
        self::assertSame(
            $reader->of($noted)->at(new \DateTimeImmutable('2026-12-31'))->value('social.rgdu.parameters'),
            $reader->of($new)->at(new \DateTimeImmutable('2026-12-31'))->value('social.rgdu.parameters'),
        );
    }

    public function testTheYearThatFollowsIsReadByEveryDossier(): void
    {
        $this->add(RegulatoryFixtures::fromFile('social.smic_hourly', '2027-01-01', '12.70', 2027));
        $reader = self::getContainer()->get(RegulatoryReader::class);
        $january = new \DateTimeImmutable('2027-01-01');

        foreach ([self::dossier(), self::dossier('2026-11-30')] as $dossier) {
            self::assertSame('12.70', (string) $reader->of($dossier)->at($january)->decimal('social.smic_hourly'));
            self::assertSame('4.39', (string) $reader->of($dossier)->at($january)->decimal('social.minimum_garanti'), 'Une valeur de décembre encore en vigueur se lit en janvier.');
        }
    }

    public function testAnAdministratorsValueIsReadByEveryDossier(): void
    {
        $administrator = new User('uid:reglementaire', 'prof.reglementaire', 'Prof Réglementaire', AccountKind::Teacher, EntryBasis::TeacherGroup, ['teacher', 'cg-1'], new \DateTimeImmutable('2026-12-24 09:00'));
        $this->em->persist($administrator);
        $base = $this->em->getRepository(RegulatoryValue::class)->findOneBy(['key' => 'social.smic_hourly']);
        self::assertNotNull($base);
        $this->add(RegulatoryFixtures::byAdministrator($base, '2026-12-15', '12.60', $administrator));
        $reader = self::getContainer()->get(RegulatoryReader::class);
        $noted = self::dossier('2026-11-30');

        self::assertSame('12.31', (string) $reader->of($noted)->at(new \DateTimeImmutable('2026-12-14'))->decimal('social.smic_hourly'));
        self::assertSame('12.60', (string) $reader->of($noted)->at(new \DateTimeImmutable('2026-12-31'))->decimal('social.smic_hourly'));
        self::assertSame('12.60', (string) $reader->of(self::dossier())->at(new \DateTimeImmutable('2026-12-31'))->decimal('social.smic_hourly'));
        $said = self::getContainer()->get(RegulatorySync::class)->run(new \DateTimeImmutable('2026-12-24 10:00'));
        self::assertSame([], array_merge(...array_map(static fn (RegulatorySyncReport $one): array => $one->added, $said)), 'La synchronisation ne revient pas sur la valeur saisie.');
    }

    /**
     * The allowance of the short contracts (step 14.1) takes effect before the day a dossier noted its values, but Peyra learnt it after:
     * that dossier does not read it before the next year, an administrator's amount included.
     */
    public function testARuleLearntAfterTheNotedDayWaitsForTheNextYear(): void
    {
        $administrator = new User('uid:abattement', 'prof.abattement', 'Prof Abattement', AccountKind::Teacher, EntryBasis::TeacherGroup, ['teacher', 'cg-1'], new \DateTimeImmutable('2026-12-25 09:00'));
        $this->em->persist($administrator);
        $base = $this->em->getRepository(RegulatoryValue::class)->findOneBy(['key' => ShortContractAllowance::KEY]);
        self::assertNotNull($base);
        $this->add(RegulatoryFixtures::byAdministrator($base, '2026-12-15', '800', $administrator));
        $reader = self::getContainer()->get(RegulatoryReader::class);
        [$new, $noted, $later] = [self::dossier(), self::dossier('2026-11-30'), self::dossier('2026-12-25')];

        foreach (['2025-12-31' => '739', '2026-05-31' => '748', '2026-07-31' => '766', '2026-12-31' => '800'] as $day => $amount) {
            $day = new \DateTimeImmutable($day);
            self::assertSame($amount, (string) $reader->of($new)->at($day)->decimal(ShortContractAllowance::KEY));
            self::assertSame($amount, (string) $reader->of($later)->at($day)->decimal(ShortContractAllowance::KEY));
            self::assertNotContains(ShortContractAllowance::KEY, $reader->of($noted)->at($day)->keys());
        }
        self::assertSame('800', (string) $reader->of($noted)->at(new \DateTimeImmutable('2027-01-31'))->decimal(ShortContractAllowance::KEY));
    }

    /**
     * Menuiserie Vasseur as it is installed: no payslip of the year carries the allowance, and a short contract calculated in it today gives
     * the amounts of before, with no error. Yanis Chabert (S011, no rate sent), his contract cut to April and May.
     */
    public function testAShortContractInAnInstalledDossierKeepsItsAmounts(): void
    {
        $container = self::getContainer();
        $template = $container->get(DemoInstaller::class)->findDelivered(true);
        self::assertNotNull($template);
        $container->get(DossierContext::class)->within($template, function () use ($template, $container): void {
            $book = $container->get(PayslipBook::class);
            $april = new \DateTimeImmutable('2026-04-01');
            $payslips = $container->get(MonthlyPayslipRepository::class)->findOfMonth($template, $april);
            $yanis = array_values(array_filter($payslips, static fn (MonthlyPayslip $payslip): bool => 'S011' === $payslip->getEmployee()->getRegistrationNumber()))[0];
            $validated = $yanis->getFrozen();
            $read = $book->resultOf($yanis)['payslip'];
            self::assertTrue($read?->totals->neutralRate);

            // 1 950,00 a month is under the first bracket: a bonus of 1 000,00 makes the tax show.
            $employee = $yanis->getEmployee();
            $calculate = static function () use ($book, $employee, $april, $template): Payslip {
                $result = $book->calculate($employee, $april, new PayslipElements(amounts: ['1020' => Money::euros('1000.00')]), $book->plan($template));

                return $result['payslip'] ?? throw new \LogicException((string) $result['refusal']);
            };
            $six = $calculate()->totals;
            self::assertTrue($six->withholdingTax->isPositive());
            $employee->contract($employee->getContractType(), $employee->getHiredOn(), null, null, new \DateTimeImmutable('2026-05-31'), 'Accroissement temporaire d’activité', null, null);
            self::assertEquals($six->netPay, $calculate()->totals->netPay, 'Deux mois juste, dans un dossier aux valeurs relevées le 30/11/2026.');
            self::assertNull($calculate()->totals->withholdingAllowance);

            // A dossier that noted nothing has the allowance on a new calculation, and its validated payslip does not move.
            $template->notesRegulatoryValuesOf(null);
            $new = $calculate()->totals;
            self::assertSame(74_800, $new->withholdingAllowance?->cents);
            self::assertTrue($new->withholdingTax->compareTo($six->withholdingTax) < 0);
            self::assertEquals($read->totals, $book->resultOf($yanis)['payslip']->totals);
            self::assertSame($validated, $yanis->getFrozen());
        });
    }

    /** @return iterable<string, array{?string, int, list<string>}> the case of the delivered year template (null: the demonstration), how many payslips its December has, and who would fall under the minimum wage of December without the noted day */
    public static function companies(): iterable
    {
        yield 'Menuiserie Vasseur' => [null, 10, ['Damien Fournier', 'Hugo Marchand', 'Kevin Brun']];
        yield 'Expertise Trois Rivières' => ['trois-rivieres', 10, ['Léa Chirat']];
        yield 'Alvéole Ingénierie' => ['alveole', 13, ['Yanis Belkacem']];
    }

    /**
     * A copy handed out next year: its student cancels December and validates it again, on the amounts of the answer key.
     *
     * @param list<string> $below
     */
    #[DataProvider('companies')]
    public function testDecemberValidatedInAFreshCopyIsTheTemplates(?string $case, int $expected, array $below): void
    {
        $container = self::getContainer();
        $source = null === $case ? $container->get(DossierSource::class) : $container->get(DossierCases::class)->find($case);
        self::assertNotNull($source);
        $template = $container->get(DemoInstaller::class)->from($source)->findDelivered(true);
        self::assertNotNull($template);
        self::assertSame('2026-11-30', $template->getRegulatoryAsOf()?->format('Y-m-d'));
        $december = new \DateTimeImmutable('2026-12-01');
        $written = $this->decemberOf($template);
        self::assertCount($expected, $written);

        $student = new User('uid:decembre', 'eleve.decembre', 'Élève Décembre', AccountKind::Student, EntryBasis::StudentGroup, ['student', 'cg-1'], new \DateTimeImmutable('2027-09-01'));
        $year = new SchoolYear(new \DateTimeImmutable('2027-09-01'), new \DateTimeImmutable('2028-08-31'), new \DateTimeImmutable('2027-09-01'));
        $copy = new Dossier(DossierKind::Student, $template->getCompany(), $template->getDossierDate(), $student, $year, new \DateTimeImmutable('2027-10-01 10:00'), null);
        foreach ([$student, $year, $copy] as $row) {
            $this->em->persist($row);
        }
        $this->em->flush();
        $container->get(DossierCopier::class)->copy($template, $copy, CopyKind::Template);
        $copyId = $copy->getId();
        $studentId = $student->getId();
        $this->em->clear();
        $copy = $this->em->find(Dossier::class, $copyId);
        $student = $this->em->find(User::class, $studentId);
        self::assertNotNull($copy);
        self::assertNotNull($student);
        self::assertSame('2026-11-30', $copy->getRegulatoryAsOf()?->format('Y-m-d'), 'La copie hérite du relevé.');

        $container->get(DossierContext::class)->within($copy, function () use ($copy, $student, $december, $container): void {
            $book = $container->get(PayslipBook::class);
            if ('2026-12' === $book->lastClosed($copy)?->getMonth()->format('Y-m')) {
                self::assertNull($book->reopen($copy, $student));
                $this->em->flush();
            }
            foreach ($book->payslipsOf($copy, $december) as $payslip) {
                self::assertNull($book->cancel($payslip, $student));
            }
            $this->em->flush();
            foreach ($book->payslipsOf($copy, $december) as $payslip) {
                self::assertFalse($payslip->isValidated());
                $result = $book->resultOf($payslip);
                self::assertNotNull($result['payslip'], (string) $result['refusal']);
                $elements = PayslipElements::fromArray($payslip->getElements());
                $check = $book->entryCheck($payslip->getEmployee(), $december, $elements, PayslipAdjustments::fromArray($payslip->getAdjustments()), $result['payslip'], $book->plan($copy), null);
                $controls = $book->controls($payslip->getEmployee(), $december, $elements, $result['payslip'], $check);
                self::assertSame(0, $controls->faults(), $payslip->getEmployee()->getFullName().' : '.json_encode($controls->items, \JSON_UNESCAPED_UNICODE));
                self::assertStringNotContainsString('12,51', (string) json_encode($controls->items, \JSON_UNESCAPED_UNICODE));
                self::assertNull($book->validate($payslip, $student));
            }
            $this->em->flush();
        });
        $this->em->clear();
        $copy = $this->em->find(Dossier::class, $copyId);
        self::assertNotNull($copy);
        self::assertSame($written, $this->decemberOf($copy), 'Les bulletins de décembre sont ceux du modèle, au centime.');

        // What the noted day avoids: the same payslips, read with every value, find somebody under the minimum wage.
        $copy->notesRegulatoryValuesOf(null);
        $found = $container->get(DossierContext::class)->within($copy, static function () use ($copy, $december, $container): array {
            $book = $container->get(PayslipBook::class);

            return array_values(array_map(
                static fn (MonthlyPayslip $payslip): string => $payslip->getEmployee()->getFullName(),
                array_filter($book->payslipsOf($copy, $december), static fn (MonthlyPayslip $payslip): bool => 0 < $book->standingControls($payslip)?->faults()),
            ));
        });
        sort($found);
        self::assertSame($below, $found);
    }

    /** @return array<string, mixed> the frozen payslips of December, by registration number */
    private function decemberOf(Dossier $dossier): array
    {
        return self::getContainer()->get(DossierContext::class)->within($dossier, static function () use ($dossier): array {
            $frozen = [];
            foreach (self::getContainer()->get(MonthlyPayslipRepository::class)->findOfMonth($dossier, new \DateTimeImmutable('2026-12-01')) as $payslip) {
                $frozen[$payslip->getEmployee()->getRegistrationNumber()] = $payslip->getFrozen();
            }
            ksort($frozen);

            return $frozen;
        });
    }

    public function testTheConstructionReadsTheValuesOfTheTemplateItProlongs(): void
    {
        $references = self::getContainer()->get(BuildReferencesReader::class);
        $day = new \DateTimeImmutable('2026-12-31');

        self::assertSame('12.51', (string) ($references->read()->regulatoryAt)($day)->decimal('social.smic_hourly'), 'Une construction neuve.');
        self::assertSame('12.51', (string) ($references->read(self::dossier())->regulatoryAt)($day)->decimal('social.smic_hourly'));
        self::assertSame('12.31', (string) ($references->read(self::dossier('2026-11-30'))->regulatoryAt)($day)->decimal('social.smic_hourly'), 'Le prolongement d’un dossier qui a relevé ses valeurs.');
    }

    private function add(RegulatoryValue $value): void
    {
        $this->em->persist($value);
        $this->em->flush();
    }

    private static function dossier(?string $notedOn = null): Dossier
    {
        $dossier = new Dossier(DossierKind::Template, DossierFixtures::company(), new \DateTimeImmutable('2026-12-31'), null, null, new \DateTimeImmutable('2026-12-24'), null);
        $dossier->notesRegulatoryValuesOf(null === $notedOn ? null : new \DateTimeImmutable($notedOn));

        return $dossier;
    }
}
