<?php

declare(strict_types=1);

namespace App\Tests\Service\Payroll\Agreement;

use App\Entity\Identity\User;
use App\Entity\Payroll\PayrollEstablishment;
use App\Enum\Dossier\DossierKind;
use App\Enum\Identity\AccountKind;
use App\Enum\Identity\EntryBasis;
use App\Repository\Payroll\CollectiveAgreementRepository;
use App\Repository\Payroll\PayrollEstablishmentRepository;
use App\Service\Dossier\DossierContext;
use App\Service\Payroll\Agreement\AgreementLevelChoices;
use App\Service\Payroll\Employee\EmployeeDraft;
use App\Service\Payroll\Employee\EmployeeSheet;
use App\Service\Payroll\Settings\PayrollEstablishmentDraft;
use App\Service\Payroll\Settings\PayrollEstablishmentRules;
use App\Service\Payroll\Settings\PayrollEstablishmentSheet;
use App\Service\Regulatory\RegulatorySync;
use App\Tests\Support\SavesDossiers;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A dossier and its employees attached to IDCC 3222 (step 9A.3): the establishment's agreement, the
 * level of each terms row (grid of the file: N3E1 coefficient 135, N3E2 140, C-N8E1 executive 345).
 */
final class AgreementAttachmentTest extends KernelTestCase
{
    use SavesDossiers;

    public function testADossierWithoutAgreementIsAsBefore(): void
    {
        [$dossier, $student] = $this->setUpDossier();
        $sheet = self::getContainer()->get(EmployeeSheet::class);

        $establishment = self::getContainer()->get(PayrollEstablishmentRepository::class)->findOfDossier($dossier);
        self::assertNull($establishment?->getAgreement());

        // A level typed for a dossier with no agreement is dropped, never kept.
        $draft = self::julien();
        $draft->agreementLevel = 'N3E2';
        $fields = $sheet->check($draft, $dossier);
        self::assertNotNull($fields, implode(' ', $draft->errors));
        self::assertNull($fields->agreementLevel);
        self::assertSame('Ouvrier qualifié', $fields->classification);
        $julien = $sheet->create($dossier, $fields, $student);
        self::assertNull($julien->getTerms()[0]->getAgreementLevel());
    }

    public function testTheAgreementOfTheEstablishmentIsChosenAmongTheCatalogue(): void
    {
        [$dossier, $student] = $this->setUpDossier();
        $establishments = self::getContainer()->get(PayrollEstablishmentSheet::class);

        $unknown = self::establishmentDraft('9999');
        self::assertNull(PayrollEstablishmentRules::check($unknown, ['3222']));
        self::assertSame('Cette convention collective n’est pas dans le catalogue.', $unknown->error('agreement'));

        $draft = self::establishmentDraft('3222');
        $fields = PayrollEstablishmentRules::check($draft, ['3222']);
        self::assertNotNull($fields, implode(' ', $draft->errors));
        self::assertTrue($establishments->save($dossier, $fields, $student));
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $establishment = self::getContainer()->get(PayrollEstablishmentRepository::class)->findOfDossier($dossier);
        self::assertSame('3222', $establishment?->getAgreement()?->getIdcc());
        self::assertFalse($establishments->save($dossier, $fields, $student), 'Nothing changed: nothing written.');

        $none = PayrollEstablishmentRules::check(self::establishmentDraft(''), ['3222']);
        self::assertNotNull($none);
        self::assertTrue($establishments->save($dossier, $none, $student));
        self::assertNull($establishment->getAgreement(), 'Back to no agreement.');
    }

    public function testTheLevelIsOneOfTheGridAndFillsTheClassification(): void
    {
        [$dossier, $student] = $this->setUpDossier('3222');
        $sheet = self::getContainer()->get(EmployeeSheet::class);

        $draft = self::julien();
        $draft->agreementLevel = 'N9E9';
        self::assertNull($sheet->check($draft, $dossier));
        self::assertSame('Ce niveau n’existe pas dans la grille de la convention.', $draft->error('agreementLevel'));

        $draft = self::julien();
        [$draft->agreementLevel, $draft->classification] = ['N3E2', ''];
        $fields = $sheet->check($draft, $dossier);
        self::assertNotNull($fields, implode(' ', $draft->errors));
        self::assertSame('N3E2', $fields->agreementLevel);
        self::assertSame('Niveau 3, échelon 2 (coefficient 140)', $fields->classification, 'The free text stays when typed, the level’s when empty.');
        $julien = $sheet->create($dossier, $fields, $student);
        self::assertSame('N3E2', $julien->getTerms()[0]->getAgreementLevel());

        $typed = self::julien();
        [$typed->registrationNumber, $typed->agreementLevel] = ['S006', 'N3E1'];
        self::assertSame('Ouvrier qualifié', $sheet->check($typed, $dossier)?->classification);
    }

    public function testAChangeOfLevelIsANewRowOfTheHistory(): void
    {
        [$dossier, $student] = $this->setUpDossier('3222');
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $sheet = self::getContainer()->get(EmployeeSheet::class);
        $draft = self::julien();
        $draft->agreementLevel = 'N3E1';
        $fields = $sheet->check($draft, $dossier);
        self::assertNotNull($fields);
        $julien = $sheet->create($dossier, $fields, $student);
        $entityManager->flush();

        $draft = EmployeeDraft::of($julien, $julien->termsAt($dossier->getDossierDate()));
        self::assertSame('N3E1', $draft->agreementLevel);
        [$draft->termsFrom, $draft->agreementLevel] = ['2026-09-01', 'N3E2'];
        $fields = $sheet->check($draft, $dossier, $julien);
        self::assertNotNull($fields, implode(' ', $draft->errors));
        self::assertTrue($sheet->update($julien, $fields, $student));
        $entityManager->flush();

        self::assertCount(2, $julien->getTerms());
        self::assertSame('N3E1', $julien->termsAt(new \DateTimeImmutable('2026-08-31'))->getAgreementLevel());
        self::assertSame('N3E2', $julien->termsAt(new \DateTimeImmutable('2026-09-01'))->getAgreementLevel());
    }

    public function testAnApprenticeGetsTheLevelOfTheTargetedJob(): void
    {
        [$dossier, $student] = $this->setUpDossier('3222');
        $sheet = self::getContainer()->get(EmployeeSheet::class);
        $draft = self::julien();
        [$draft->contractType, $draft->contractEndsOn, $draft->diploma, $draft->agreementLevel] = ['apprenticeship', '2027-08-31', 'CAP menuisier fabricant', 'N3E1'];
        $draft->hiredOn = '2025-09-01';
        $fields = $sheet->check($draft, $dossier);
        self::assertNotNull($fields, implode(' ', $draft->errors));
        self::assertSame('N3E1', $fields->agreementLevel);
        self::assertFalse($fields->executive);
    }

    public function testAnExecutiveStatusAgainstTheCategoryIsSignalled(): void
    {
        $agreement = $this->agreement();

        self::assertNull(AgreementLevelChoices::statusWarning($agreement, 'N3E2', false));
        self::assertNull(AgreementLevelChoices::statusWarning($agreement, 'C-N8E1', true));
        self::assertNull(AgreementLevelChoices::statusWarning($agreement, null, true), 'No level: nothing to compare.');
        self::assertStringContainsString('catégorie « Ouvriers et employés », non-cadre : le statut choisi est cadre', (string) AgreementLevelChoices::statusWarning($agreement, 'N3E2', true));
        self::assertStringContainsString('catégorie « Cadres », cadre : le statut choisi est non-cadre', (string) AgreementLevelChoices::statusWarning($agreement, 'C-N8E1', false));
    }

    public function testTheLevelsAreGroupedByCategory(): void
    {
        $options = AgreementLevelChoices::options($this->agreement());

        self::assertCount(24, $options);
        self::assertSame(['value' => 'N1', 'label' => 'N1 · Niveau 1, échelon unique', 'group' => 'Ouvriers et employés'], $options[0]);
        self::assertSame(['Ouvriers et employés', 'Techniciens et agents de maîtrise', 'Cadres'], array_values(array_unique(array_column($options, 'group'))));
    }

    private static function establishmentDraft(string $idcc): PayrollEstablishmentDraft
    {
        $draft = new PayrollEstablishmentDraft();
        [$draft->headcount, $draft->workAccidentRate, $draft->monthlyHours, $draft->agreement] = ['8,69', '2,1', '151,67', $idcc];

        return $draft;
    }

    private function agreement(): \App\Entity\Payroll\CollectiveAgreement
    {
        self::bootKernel();
        self::getContainer()->get(RegulatorySync::class)->run(new \DateTimeImmutable('2026-12-06 10:00'));
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        return self::getContainer()->get(CollectiveAgreementRepository::class)->findOneByIdcc('3222') ?? throw new \LogicException('3222 is installed by the sync.');
    }

    /** @return array{0: \App\Entity\Dossier\Dossier, 1: User} */
    private function setUpDossier(?string $idcc = null): array
    {
        $agreement = null === $idcc ? null : $this->agreement();
        if (null === $agreement) {
            self::bootKernel();
        }
        $student = new User('uid:ines', 'ines.morel', 'Inès Morel', AccountKind::Student, EntryBasis::StudentGroup, ['student', 'cg-1'], new \DateTimeImmutable('2026-01-01'));
        self::getContainer()->get(EntityManagerInterface::class)->persist($student);
        $dossier = $this->savedDossier(DossierKind::Student, $student);
        self::getContainer()->get(DossierContext::class)->enter($dossier);
        $establishment = new PayrollEstablishment($dossier, '8.69', '2.1', null, '151.67');
        $establishment->applyAgreement($agreement);
        self::getContainer()->get(EntityManagerInterface::class)->persist($establishment);
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        return [$dossier, $student];
    }

    private static function julien(): EmployeeDraft
    {
        $draft = new EmployeeDraft();
        [$draft->registrationNumber, $draft->lastName, $draft->firstName, $draft->sex, $draft->birthDate, $draft->nir] = ['S005', 'Roche', 'Julien', 'M', '1990-09-05', '190094214723300'];
        [$draft->contractType, $draft->hiredOn] = ['permanent', '2015-03-02'];
        [$draft->jobTitle, $draft->classification, $draft->status, $draft->workingTime] = ['Menuisier d’atelier qualifié', 'Ouvrier qualifié', 'non_executive', 'full_time'];
        $draft->baseSalary = 225_000;

        return $draft;
    }
}
