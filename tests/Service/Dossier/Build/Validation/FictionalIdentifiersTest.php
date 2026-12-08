<?php

declare(strict_types=1);

namespace App\Tests\Service\Dossier\Build\Validation;

use App\Enum\Payroll\Sex;
use App\Service\Dossier\Build\Validation\BuildReferencesReader;
use App\Service\Dossier\Build\Validation\FictionalIdentifiers;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * What makes an identifier fictitious (conception § 17.4.2, family 4), on primitives: the identifiers of Vasseur
 * (`fixtures/demo/`) and of the four cases of lot 9 (`plan/donnees/conventions/cas/`, copied here: `design/` is not in
 * the repository) pass, and a SIREN valid under Luhn is refused.
 */
final class FictionalIdentifiersTest extends TestCase
{
    private const string DEMO = __DIR__.'/../../../../../fixtures/demo/';

    /**
     * The four cases of lot 9: company SIREN and SIRET, IBANs, employees (sex, birth, NIR), third parties' SIRENs.
     *
     * @return iterable<string, array{string, string, list<string>, list<array{string, string, string}>, list<string>}>
     */
    public static function lotNineCases(): iterable
    {
        yield 'trois-rivieres' => ['999417336', '99941733600012', ['FR0010278073410002013456701', 'FR0014265006000800312290188'], [
            ['M', '1984-02-23', '184024219411300'], ['F', '1979-07-12', '279074220112600'], ['M', '1990-10-05', '190104220813900'],
            ['F', '1999-04-18', '299044221515200'], ['F', '1972-12-01', '272124222216500'], ['M', '1998-06-27', '198064222917800'],
            ['M', '1975-09-14', '175094223619100'], ['F', '1963-03-02', '263034224320400'], ['F', '1985-08-30', '285084225021700'],
            ['M', '2004-05-09', '104054225723000'], ['F', '2006-11-15', '206114226424300'], ['F', '1996-01-21', '296014227125600'],
        ], ['999103457', '999111376']];
        yield 'alveole' => ['999552871', '99955287100012', ['FR0030004005660001023456789', 'FR0015489002110004567812345'], [
            ['M', '1972-05-14', '172056938812100'], ['F', '1980-09-03', '280096912320400'], ['F', '1991-01-22', '291016926631700'],
            ['M', '1993-06-30', '193066929005800'], ['M', '1997-11-08', '197116938144200'], ['F', '2003-02-17', '203026938417300'],
            ['M', '1969-08-25', '169086914923600'], ['F', '1988-04-12', '288046920239100'], ['M', '1995-12-01', '195126925608700'],
            ['F', '1975-03-19', '275036929041500'], ['F', '1983-10-28', '283106912352200'], ['M', '2001-07-05', '101076938860400'],
            ['M', '2003-10-20', '103106938106600'], ['M', '1986-02-09', '186026926614900'],
        ], ['999552990', '999214573']];
        yield 'hautes-fourmes' => ['999631979', '99963197900012', ['FR0010807000630001234567801', 'FR0010278063120002045678902'], [
            ['M', '1974-03-22', '174036300611800'], ['M', '1987-07-09', '187076311320400'], ['M', '2001-11-30', '101116317831100'],
            ['M', '1966-02-14', '166026300642700'], ['M', '2009-02-02', '109026300653300'], ['M', '1979-05-17', '179056302464200'],
            ['F', '1996-08-21', '296086311375100'], ['F', '1993-12-05', '293126300686200'], ['F', '1970-10-12', '270106317897300'],
            ['M', '1990-04-28', '190046302408400'], ['F', '1984-06-03', '284066300619500'], ['F', '2005-05-19', '205056311320600'],
            ['M', '2004-09-07', '104096302431700'], ['M', '1998-01-25', '198016317842800'],
        ], ['999318407']];
        yield 'panier-des-sucs' => ['999642216', '99964221600012', ['FR0011807000432001234567801', 'FR0010278043200002045678902'], [
            ['M', '1976-04-11', '176044326711800'], ['F', '1984-09-02', '284094326720400'], ['M', '1981-01-27', '181014315731100'],
            ['F', '1968-06-15', '268064326742700'], ['M', '1999-11-20', '199114300253300'], ['M', '1973-02-08', '173024315764200'],
            ['F', '1997-05-30', '297054326775100'], ['F', '1979-12-04', '279124300286200'], ['F', '2003-03-18', '203034315797300'],
            ['F', '1988-07-23', '288074326708400'], ['M', '2002-10-09', '102104300219500'], ['M', '2006-08-14', '106084315720600'],
            ['M', '2007-03-21', '107034326731700'], ['F', '1975-11-06', '275114300242800'], ['F', '2004-01-29', '204014315753900'],
        ], ['999412217']];
    }

    /**
     * @param list<string>                             $ibans
     * @param list<array{string, string, string}>      $employees
     * @param list<string>                             $sirens
     */
    #[DataProvider('lotNineCases')]
    public function testTheLotNineCasesAreFictitious(string $siren, string $siret, array $ibans, array $employees, array $sirens): void
    {
        $this->assertCompany($siren, $siret, $ibans);
        foreach ($employees as [$sex, $birth, $nir]) {
            self::assertNull(FictionalIdentifiers::nirFault($nir, Sex::from($sex), new \DateTimeImmutable($birth)), $nir);
        }
        foreach ($sirens as $thirdParty) {
            self::assertNull(FictionalIdentifiers::sirenFault($thirdParty), $thirdParty);
        }
    }

    public function testVasseurIsFictitious(): void
    {
        $company = self::yaml('company.yaml')['company'];
        self::assertIsArray($company);
        $siret = $company['siret'];
        $iban = $company['iban'];
        self::assertIsString($siret);
        self::assertIsString($iban);
        $this->assertCompany(substr($siret, 0, 9), $siret, [$iban]);

        $employees = self::yaml('employees.yaml')['employees'];
        self::assertIsArray($employees);
        self::assertCount(11, $employees);
        // S012, hired by a mission (payroll_missions.yaml).
        $employees[] = ['number' => 'S012', 'sex' => 'F', 'birth_date' => '1998-10-22', 'nir' => '298104214740200'];
        foreach ($employees as $employee) {
            self::assertIsArray($employee);
            [$sex, $birth, $nir] = [$employee['sex'], $employee['birth_date'], $employee['nir']];
            self::assertIsString($sex);
            self::assertIsString($birth);
            self::assertIsString($nir);
            self::assertNull(FictionalIdentifiers::nirFault($nir, Sex::from($sex), new \DateTimeImmutable($birth)), $nir);
        }

        // Every third party's SIREN is fictitious but the Scierie's, from mock-up 1: the corpus vasseur-janvier (step
        // 10.4) gives it another (A-VERIFIER).
        $refused = [];
        $thirdParties = self::yaml('third_parties.yaml')['third_parties'];
        self::assertIsArray($thirdParties);
        foreach ($thirdParties as $thirdParty) {
            self::assertIsArray($thirdParty);
            $siren = $thirdParty['siren'] ?? null;
            if (\is_string($siren) && null !== FictionalIdentifiers::sirenFault($siren)) {
                $refused[] = $siren;
            }
            $vat = $thirdParty['vat'] ?? null;
            $country = $thirdParty['country'] ?? null;
            if (\is_string($vat) && \is_string($country) && 'FR' !== $country) {
                self::assertNull(FictionalIdentifiers::vatFault($vat, $country), $vat);
            }
        }
        self::assertSame(['512904337'], $refused);
    }

    public function testASirenValidUnderLuhnIsRefused(): void
    {
        self::assertTrue(FictionalIdentifiers::luhn('999300122'));
        self::assertNotNull(FictionalIdentifiers::sirenFault('999300122'));
        self::assertNull(FictionalIdentifiers::sirenFault('999300125'));
        self::assertNotNull(FictionalIdentifiers::sirenFault('123456782'), 'not starting with 999');
        self::assertNotNull(FictionalIdentifiers::sirenFault('99930012'), 'eight digits');
    }

    public function testASiretValidUnderLuhnIsRefused(): void
    {
        self::assertNull(FictionalIdentifiers::siretFault('999300125', '00017'));
        self::assertNotNull(FictionalIdentifiers::siretFault('999300125', '00005'));
        self::assertNotNull(FictionalIdentifiers::siretFault('999300125', '017'));
    }

    public function testAnIbanIsFrZeroZero(): void
    {
        self::assertNull(FictionalIdentifiers::ibanFault('FR0012345000010000000000099'));
        self::assertNotNull(FictionalIdentifiers::ibanFault('FR7612345000010000000000099'));
        self::assertNotNull(FictionalIdentifiers::ibanFault('FR00 1234 5000 0100 0000 0000 099'));
    }

    public function testANirHasTheKeyZeroZeroAndAgreesWithThePerson(): void
    {
        $birth = new \DateTimeImmutable('1985-04-12');
        self::assertNull(FictionalIdentifiers::nirFault('185044218700100', Sex::from('M'), $birth));
        self::assertNotNull(FictionalIdentifiers::nirFault('185044218700157', Sex::from('M'), $birth), 'a valid-looking key');
        self::assertNotNull(FictionalIdentifiers::nirFault('285044218700100', Sex::from('M'), $birth), 'the sex');
        self::assertNotNull(FictionalIdentifiers::nirFault('185054218700100', Sex::from('M'), $birth), 'the month');
    }

    public function testAVatNumberIsAForeignOneMadeOfNines(): void
    {
        self::assertNull(FictionalIdentifiers::vatFault('IT99999999999', 'IT'));
        self::assertNull(FictionalIdentifiers::vatFault('CHE999999999TVA', 'CH'));
        self::assertNotNull(FictionalIdentifiers::vatFault('FR36999412736', 'FR'), 'a French third party');
        self::assertNotNull(FictionalIdentifiers::vatFault('IT99999999999', null), 'no country is France');
        self::assertNotNull(FictionalIdentifiers::vatFault('IT12345678901', 'IT'));
        self::assertNotNull(FictionalIdentifiers::vatFault('IT9999', 'IT'), 'too short');
    }

    public function testAnEmailIsInDotExample(): void
    {
        self::assertNull(FictionalIdentifiers::emailFault('compta@cafe-des-arts.example'));
        self::assertNotNull(FictionalIdentifiers::emailFault('compta@cafe-des-arts.fr'));
        self::assertNotNull(FictionalIdentifiers::emailFault('compta@example.com'));
    }

    public function testATelephoneIsInTheRangesTheArcepReserves(): void
    {
        $roots = BuildReferencesReader::phoneRoots(__DIR__.'/../../../../../config/build/fiction.yaml');

        self::assertNull(FictionalIdentifiers::phoneFault('04 65 71 12 34', $roots));
        self::assertNull(FictionalIdentifiers::phoneFault('+33 1 99 00 12 34', $roots));
        self::assertNull(FictionalIdentifiers::phoneFault('06.39.98.00.01', $roots));
        self::assertNotNull(FictionalIdentifiers::phoneFault('04 77 00 00 31', $roots));
        self::assertNotNull(FictionalIdentifiers::phoneFault('04 65 71 12', $roots), 'too short');
    }

    public function testASocialBodyIsNamedFictitious(): void
    {
        self::assertNull(FictionalIdentifiers::bodyFault('Urssaf Loire (simulée)'));
        self::assertNull(FictionalIdentifiers::bodyFault('Caisse de retraite du Forez (fictive)'));
        self::assertNotNull(FictionalIdentifiers::bodyFault('Urssaf Loire'));
    }

    /** @param list<string> $ibans */
    private function assertCompany(string $siren, string $siret, array $ibans): void
    {
        self::assertNull(FictionalIdentifiers::sirenFault($siren), $siren);
        self::assertSame($siren, substr($siret, 0, 9));
        self::assertNull(FictionalIdentifiers::siretFault($siren, substr($siret, 9)), $siret);
        foreach ($ibans as $iban) {
            self::assertNull(FictionalIdentifiers::ibanFault($iban), $iban);
        }
    }

    /** @return array<array-key, mixed> */
    private static function yaml(string $file): array
    {
        $data = Yaml::parseFile(self::DEMO.$file);
        self::assertIsArray($data);

        return $data;
    }
}
