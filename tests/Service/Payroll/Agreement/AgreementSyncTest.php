<?php

declare(strict_types=1);

namespace App\Tests\Service\Payroll\Agreement;

use App\Entity\Audit\AuditEvent;
use App\Entity\Identity\User;
use App\Entity\Payroll\CollectiveAgreement;
use App\Entity\Regulatory\RegulatoryValue;
use App\Enum\Audit\AuditAction;
use App\Enum\Identity\AccountKind;
use App\Enum\Identity\EntryBasis;
use App\Enum\Regulatory\RegulatoryOrigin;
use App\Repository\Payroll\CollectiveAgreementRepository;
use App\Repository\Regulatory\RegulatoryValueRepository;
use App\Service\Audit\AuditTrail;
use App\Service\Payroll\Agreement\AgreementTerms;
use App\Service\Regulatory\InvalidRegulatoryFile;
use App\Service\Regulatory\RegulatoryReader;
use App\Service\Regulatory\RegulatorySync;
use App\Tests\Support\RegulatoryFixtures;
use App\Tests\Support\StartsWithoutRegulatoryValues;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * app:regulatory:sync installs a convention's file: its clauses as dated values of the domain
 * `agreement` (same history, same respect of an administrator, all or nothing with the millésimes),
 * its header, categories and grid as a CollectiveAgreement. Run on a directory of its own holding the
 * delivered idcc-3222.yaml.
 */
final class AgreementSyncTest extends KernelTestCase
{
    use StartsWithoutRegulatoryValues;

    private string $directory;

    private string $file;

    private int $trailStart = 0;

    protected function setUp(): void
    {
        self::bootKernel();
        self::forgetRegulatoryValues($this->em());
        // The test database holds the delivered conventions: this test installs them itself. The demonstration installed
        // there applies IDCC 3222 (step 9A.13): its establishments let go of it first, in the transaction rolled back.
        $this->em()->getConnection()->executeStatement('UPDATE payroll_establishment SET agreement_id = NULL');
        $this->em()->getConnection()->executeStatement('DELETE FROM collective_agreement');
        $start = $this->em()->getConnection()->fetchOne('SELECT COALESCE(MAX(id), 0) FROM audit_event');
        $this->trailStart = is_numeric($start) ? (int) $start : 0;
        $this->directory = sys_get_temp_dir().'/peyra-agreements-'.bin2hex(random_bytes(6));
        (new Filesystem())->mkdir($this->directory.'/conventions');
        $this->file = (string) file_get_contents(\dirname(__DIR__, 4).'/config/regulatory/conventions/idcc-3222.yaml');
        file_put_contents($this->directory.'/2026.yaml', "millesime: 2026\nentries: []\n");
        file_put_contents($this->directory.'/conventions/idcc-3222.yaml', $this->file);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
        parent::tearDown();
    }

    public function testInstallsTheConventionThenLeavesItAlone(): void
    {
        $reports = $this->sync()->run(new \DateTimeImmutable('2026-12-06 10:00'));

        self::assertSame(['2026.yaml', 'conventions/idcc-3222.yaml'], array_map(static fn ($r) => $r->fileName, $reports));
        self::assertSame('3222', $reports[1]->idcc);
        self::assertNull($reports[1]->millesime);
        self::assertSame('ajoutée', $reports[1]->agreement);
        self::assertCount(13, $reports[1]->added);
        self::assertSame('convention ajoutée, 13 ajoutées', $reports[1]->summary());

        $agreement = $this->agreements()->findOneByIdcc('3222');
        self::assertNotNull($agreement);
        self::assertSame('Menuiseries, charpentes et constructions industrialisées', $agreement->getShortTitle());
        self::assertSame(['workers', 'supervisors', 'executives'], $agreement->getCategoryCodes());
        self::assertCount(24, $agreement->getLevels());
        self::assertSame(['Niveau 5, échelon 3', 210, 'supervisors'], [$agreement->getLevel('TAM-N5E3')?->label, $agreement->getLevel('TAM-N5E3')?->coefficient, $agreement->getLevel('TAM-N5E3')?->category]);
        self::assertCount(11, $agreement->getClauses());

        $rows = $this->rows();
        self::assertCount(13, $rows);
        foreach ($rows as $row) {
            self::assertSame('agreement', $row->getDomain()?->value);
            self::assertSame('3222', $row->getAgreementIdcc());
            self::assertSame((int) $row->getEffectiveFrom()->format('Y'), $row->getMillesime(), 'A clause is kept under the year of its own date.');
        }

        $again = $this->sync()->run(new \DateTimeImmutable('2026-12-07 10:00'));
        self::assertSame('13 inchangées', $again[1]->summary());
        self::assertNull($again[1]->agreement);
        self::assertCount(13, $this->rows(), 'Run again, nothing is written twice.');
        self::assertCount(1, $this->agreements()->findAll());
        self::assertSame('2026-12-06', $this->agreements()->findOneByIdcc('3222')?->getSyncedAt()->format('Y-m-d'));

        $events = array_values(array_filter($this->em()->getRepository(AuditEvent::class)->findBy(['action' => AuditAction::AgreementFileInstalled]), fn (AuditEvent $e): bool => $e->getId() > $this->trailStart));
        self::assertCount(1, $events, 'The second run changed nothing: no line.');
        self::assertSame('Convention IDCC 3222 : convention ajoutée, 13 ajoutées', $events[0]->getSummary());
    }

    public function testTheGridOfTheDayIsReadFromTheInstalledValues(): void
    {
        $this->sync()->run(new \DateTimeImmutable('2026-12-06 10:00'));
        $agreement = $this->agreements()->findOneByIdcc('3222');
        self::assertNotNull($agreement);
        $reader = new RegulatoryReader(self::getContainer()->get(RegulatoryValueRepository::class));

        // Accords du 29 janvier 2025 (1er mars 2025) et du 8 avril 2026 (1er mai 2026) : N3E2 1 830 puis 1 848.
        self::assertSame('1830.00', (string) AgreementTerms::at($agreement, $reader->at(new \DateTimeImmutable('2026-04-30')))->minimumWage()?->amountFor('N3E2')?->toDecimal());
        self::assertSame('1848.00', (string) AgreementTerms::at($agreement, $reader->at(new \DateTimeImmutable('2026-05-01')))->minimumWage()?->amountFor('N3E2')?->toDecimal());
        self::assertNull(AgreementTerms::at($agreement, $reader->at(new \DateTimeImmutable('2025-02-28')))->minimumWage());
    }

    public function testAFileChangeFollowsButNeverOverwritesAnAdministrator(): void
    {
        $this->sync()->run(new \DateTimeImmutable('2026-12-06 10:00'));
        $installed = array_values(array_filter($this->rows(), static fn (RegulatoryValue $row): bool => 'agreement.idcc_3222.holiday_bonus' === $row->getKey()))[0];
        $this->em()->persist(RegulatoryFixtures::byAdministrator($installed, '2017-01-19', ['form' => 'percent_of_leave_pay', 'rate' => '25', 'paid_with' => 'leave_taken'], $this->administrator()));
        $this->em()->flush();

        file_put_contents($this->directory.'/conventions/idcc-3222.yaml', str_replace(
            ['value: {form: percent_of_leave_pay, rate: 20.00, paid_with: leave_taken}', "{code: N1, category: workers, label: 'Niveau 1, échelon unique', coefficient: 100}"],
            ['value: {form: percent_of_leave_pay, rate: 22.00, paid_with: leave_taken}', "{code: N1, category: workers, label: 'Niveau 1', coefficient: 100}"],
            $this->file,
        ));
        $reports = $this->sync()->run(new \DateTimeImmutable('2026-12-07 10:00'));

        self::assertSame(['agreement.idcc_3222.holiday_bonus au 19/01/2017'], $reports[1]->kept);
        self::assertSame('mise à jour', $reports[1]->agreement, 'The grid follows the file: nobody edits it.');
        self::assertSame('Niveau 1', $this->agreements()->findOneByIdcc('3222')?->getLevel('N1')?->label);
        $reader = new RegulatoryReader(self::getContainer()->get(RegulatoryValueRepository::class));
        self::assertSame(RegulatoryOrigin::Administrator, $reader->at(new \DateTimeImmutable('2026-08-01'))->value('agreement.idcc_3222.holiday_bonus')->getOrigin());
        self::assertSame('25', $reader->at(new \DateTimeImmutable('2026-08-01'))->decimal('agreement.idcc_3222.holiday_bonus', 'rate')->toString());
    }

    public function testAConventionWithAFaultInstallsNothingAtAll(): void
    {
        file_put_contents($this->directory.'/2026.yaml', "millesime: 2026\nentries:\n  - {key: social.smic_hourly, label: SMIC horaire, value: 12.02, unit: EUR/heure, effective_from: 2026-01-01, verified: false}\n");
        file_put_contents($this->directory.'/conventions/idcc-3222.yaml', str_replace('form: monthly_amount', 'form: annual_points', $this->file));

        try {
            $this->sync()->run(new \DateTimeImmutable('2026-12-06 10:00'));
            self::fail('The convention carries a form not built yet.');
        } catch (InvalidRegulatoryFile $error) {
            self::assertSame('idcc-3222.yaml', $error->fileName);
            self::assertStringContainsString('forme pas encore construite « annual_points »', $error->getMessage());
        }
        self::assertSame([], $this->rows(), 'Not even the valid millésime.');
        self::assertSame([], $this->agreements()->findAll());
    }

    public function testAMillesimeCannotWriteAClause(): void
    {
        file_put_contents($this->directory.'/2026.yaml', "millesime: 2026\nentries:\n  - {key: agreement.idcc_3222.notice, label: Préavis, value: 2, unit: mois, effective_from: 2026-01-01, verified: false}\n");

        $this->expectException(InvalidRegulatoryFile::class);
        $this->expectExceptionMessage('une clause de convention s’écrit dans config/regulatory/conventions/idcc-<idcc>.yaml');
        $this->sync()->run(new \DateTimeImmutable('2026-12-06 10:00'));
    }

    public function testADryRunWritesNothing(): void
    {
        $reports = $this->sync()->run(new \DateTimeImmutable('2026-12-06 10:00'), dryRun: true);

        self::assertSame('ajoutée', $reports[1]->agreement);
        self::assertCount(13, $reports[1]->added);
        self::assertSame([], $this->rows());
        self::assertSame([], $this->agreements()->findAll());
    }

    private function sync(): RegulatorySync
    {
        $container = self::getContainer();

        return new RegulatorySync($container->get(RegulatoryValueRepository::class), $this->em(), $container->get(AuditTrail::class), $this->directory);
    }

    private function agreements(): CollectiveAgreementRepository
    {
        return self::getContainer()->get(CollectiveAgreementRepository::class);
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    /** @return list<RegulatoryValue> */
    private function rows(): array
    {
        return self::getContainer()->get(RegulatoryValueRepository::class)->findAllInReadingOrder();
    }

    private function administrator(): User
    {
        $user = new User('uidNumber:901', 'prof.conventions', 'Prof Conventions', AccountKind::Teacher, EntryBasis::TeacherGroup, ['teacher'], new \DateTimeImmutable('2026-01-01'));
        $this->em()->persist($user);

        return $user;
    }
}
