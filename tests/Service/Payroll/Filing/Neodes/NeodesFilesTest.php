<?php

declare(strict_types=1);

namespace App\Tests\Service\Payroll\Filing\Neodes;

use App\Entity\Dossier\Dossier;
use App\Enum\Dossier\DossierKind;
use App\Enum\Payroll\SocialFilingNature;
use App\Service\Payroll\Filing\FiledEvent;
use App\Service\Payroll\Filing\MonthlyFilingContent;
use App\Service\Payroll\Filing\Neodes\NeodesFile;
use App\Service\Payroll\Filing\Neodes\NeodesFiles;
use App\Service\Payroll\Filing\Neodes\NeodesLine;
use App\Service\Payroll\Filing\Neodes\NeodesOmission;
use App\Service\Payroll\Filing\Neodes\NeodesRubrics;
use App\Service\Payroll\Filing\Neodes\NeodesText;
use App\Service\Payroll\Filing\Neodes\NeodesWriter;
use App\Tests\Support\DossierFixtures;
use App\Tests\Support\NeodesCompany;
use App\Tests\Support\NeodesNorm;
use App\Tests\Support\SocialFilingFixtures;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The technical file of each nature of filing (lot 13, § 4; step 13.4), written from a content made by hand: four files kept
 * to the character (tests/Fixtures/Payroll/dsn, in UTF-8 with plain ends of line), each against the norm; the encoding, the
 * roundings, and that nothing makes it a real declaration.
 */
final class NeodesFilesTest extends TestCase
{
    use NeodesNorm;
    use SocialFilingFixtures;

    /** @return iterable<string, array{SocialFilingNature, MonthlyFilingContent|FiledEvent, string}> */
    public static function natures(): iterable
    {
        yield 'month' => [SocialFilingNature::Monthly, NeodesCompany::month(), '2026-04-10'];
        yield 'sick leave' => [SocialFilingNature::SickLeave, NeodesCompany::leave(), '2026-03-10'];
        yield 'early return' => [SocialFilingNature::EarlyReturn, NeodesCompany::return(), '2026-03-17'];
        yield 'end of contract' => [SocialFilingNature::ContractEnd, NeodesCompany::end(), '2026-03-31'];
    }

    #[DataProvider('natures')]
    public function testTheFileToTheCharacter(SocialFilingNature $nature, MonthlyFilingContent|FiledEvent $content, string $on): void
    {
        $file = self::write($nature, $content, $on);
        self::assertFollowsTheNorm($file, $nature, $nature->value);
        self::assertSame(file_get_contents(self::frozen($nature)), str_replace("\r\n", "\n", mb_convert_encoding($file->bytes(), 'UTF-8', 'ISO-8859-1')));
        foreach ($file->lines() as $line) {
            self::assertStringStartsWith('S', $line->rubric);
            self::assertNotSame('', NeodesRubrics::name($line->rubric));
        }
    }

    /** Whatever the nature: a trial, from a simulation. No code writes « 02 », and the value is a constant. */
    #[DataProvider('natures')]
    public function testNothingMakesItARealDeclaration(SocialFilingNature $nature, MonthlyFilingContent|FiledEvent $content, string $on): void
    {
        $head = array_map(static fn (NeodesLine $line): string => $line->text(), \array_slice(self::write($nature, $content, $on)->lines(), 0, 7));
        self::assertSame(["S10.G00.00.001,'PEYRA SIMULATION'", "S10.G00.00.002,'PEYRA'", "S10.G00.00.003,'SIMULATION'", "S10.G00.00.005,'01'", "S10.G00.00.006,'P26V01'", "S10.G00.00.007,'01'", "S10.G00.00.008,'01'"], $head);
        $source = implode('', array_map(static fn (string $path): string => (string) file_get_contents($path), glob(\dirname(__DIR__, 5).'/src/Service/Payroll/Filing/Neodes/*.php') ?: []));
        self::assertSame(1, substr_count($source, 'self::TRIAL'), 'Written in one place.');
        self::assertDoesNotMatchRegularExpression('/https?:|HttpClient|fsockopen|curl_/', $source, 'It calls nobody.');
    }

    /** A filing kept before the hours were frozen still opens: its file leaves them out, and never says « 0 ». */
    public function testAFilingFromBeforeTheHoursWereFrozen(): void
    {
        $data = NeodesCompany::month()->toArray();
        self::assertIsArray($data['items']);
        $data['items'] = array_map(static fn (mixed $item): array => array_diff_key((array) $item, ['hours' => true]), $data['items']);
        $file = self::write(SocialFilingNature::Monthly, MonthlyFilingContent::fromArray($data), '2026-04-10');
        self::assertSame([], array_values(array_filter($file->lines(), static fn (NeodesLine $line): bool => str_starts_with($line->rubric, 'S21.G00.53'))));
        self::assertNotContains("S21.G00.51.011,'003'", array_map(static fn (NeodesLine $line): string => $line->text(), $file->lines()));
        self::assertStringContainsString('Les heures payées', implode(' ', array_map(static fn (NeodesOmission $omission): string => $omission->text, $file->omissions)));
    }

    /** ISO/IEC 8859-1: one byte a letter, a plain equivalent for the rest; the preview keeps the words of the fiche. */
    public function testTheEncoding(): void
    {
        $file = self::write(SocialFilingNature::Monthly, NeodesCompany::month(), '2026-04-10');
        $bytes = $file->bytes();
        self::assertStringContainsString("S10.G00.01.003,'L'OEuvre d'\xC9lise - menuiserie & agencement'\r\n", $bytes);
        self::assertStringContainsString("S21.G00.30.002,'D'Arcy-Lef\xE8vre'\r\n", $bytes);
        self::assertStringContainsString("S21.G00.30.004,'\xC9lo\xEFse'\r\n", $bytes);
        self::assertStringContainsString("S21.G00.30.004,'Lukasz'\r\n", $bytes);
        self::assertStringContainsString("S21.G00.30.002,'Lecoeur'\r\n", $bytes);
        self::assertStringEndsWith("S90.G00.90.002,'1'\r\n", $bytes);
        self::assertFalse(mb_check_encoding($bytes, 'UTF-8'));
        $plain = array_map(static fn (NeodesLine $line): string => $line->name().' : '.$line->plain, $file->lines());
        self::assertContains('Nom de famille : D’Arcy–Lefèvre', $plain);
        self::assertContains('Date de début du contrat : 04/03/2019', $plain);
    }

    /** @return iterable<string, array{string, string}> */
    public static function texts(): iterable
    {
        yield 'a curly apostrophe' => ['l’Olme', "l'Olme"];
        yield 'a straight one, neither doubled nor escaped' => ["l'Olme", "l'Olme"];
        yield 'ligatures' => ['Cœur, Œuvre, Lætitia', 'Coeur, OEuvre, Laetitia'];
        yield 'long dashes' => ['pose – atelier — chantier', 'pose - atelier - chantier'];
        yield 'accents kept' => ['àâäçéèêëîïôöùûüÿÉÀÇ', 'àâäçéèêëîïôöùûüÿÉÀÇ'];
        yield 'an accent written apart' => ["e\u{301}cole", 'école'];
        yield 'letters beyond the encoding' => ['Łódź, Şahin', 'Lódz, Sahin'];
        yield 'spaces of typography' => ["12\u{202F}000\u{A0}€", '12 000 EUR'];
        yield 'no character three times, but a figure and « III »' => ['Niveau III, 1000 h.....', 'Niveau III, 1000 h..'];
        yield 'an end of line' => ["un\r\ndeux", 'un deux'];
        yield 'another alphabet' => ['Иванов', 'Ivanov'];
    }

    #[DataProvider('texts')]
    public function testATextInTheEncoding(string $typed, string $written): void
    {
        self::assertSame($written, NeodesText::free($typed, 100));
        self::assertSame($written, mb_convert_encoding(NeodesText::bytes($written), 'UTF-8', 'ISO-8859-1'));
    }

    /** To the euro for the Urssaf and the tax office only, the half up; the retirement body to the cent, no one else. */
    public function testThePaymentsAreRounded(): void
    {
        $lines = array_map(static fn (NeodesLine $line): string => $line->text(), self::write(SocialFilingNature::Monthly, NeodesCompany::month(), '2026-04-10')->lines());
        self::assertSame(["S21.G00.20.005,'812.34'", "S21.G00.20.005,'2346.00'", "S21.G00.20.005,'129.00'"], array_values(array_filter($lines, static fn (string $line): bool => str_starts_with($line, 'S21.G00.20.005'))));
    }

    /** « Montant net versé » (S21.G00.50.004) by the norm's definition, never the payslip's net to pay (1 870,50 €), and the preview says so. */
    public function testTheNetPaidFollowsTheNorm(): void
    {
        $lines = array_values(array_filter(self::write(SocialFilingNature::Monthly, NeodesCompany::month(), '2026-04-10')->lines(), static fn (NeodesLine $line): bool => 'S21.G00.50.004' === $line->rubric));
        // 1 850,00 net taxable − 66,82 CSG and CRDS not deductible − 30,00 employer's health share.
        self::assertSame('1753.18', $lines[0]->written);
        self::assertStringContainsString('Ce n’est pas le net à payer du bulletin', $lines[0]->plain);
    }

    /** « Annule et remplace »: a month says so by its type, an event names the day and the rank of what it replaces. */
    public function testAReplacement(): void
    {
        $dossier = new Dossier(DossierKind::Template, DossierFixtures::company(), new \DateTimeImmutable('2026-03-15'), null, null, new \DateTimeImmutable('2026-11-28'), null);
        $month = NeodesFiles::write(SocialFilingNature::Monthly, NeodesCompany::month(), 3, new \DateTimeImmutable('2026-04-12'), self::monthlyFiling($dossier, '2026-04-10'), '');
        self::assertSame(["S20.G00.05.001,'01'", "S20.G00.05.002,'03'", "S20.G00.05.003,'11'", "S20.G00.05.004,'3'", "S20.G00.05.005,'01032026'", "S20.G00.05.007,'12042026'"], \array_slice(self::block($month, 'S20.G00.05'), 0, 6));
        $event = NeodesFiles::write(SocialFilingNature::SickLeave, NeodesCompany::leave(), 2, new \DateTimeImmutable('2026-03-12'), self::leaveFiling($dossier), '');
        self::assertContains("S20.G00.05.006,'100320261'", self::block($event, 'S20.G00.05'));
        self::assertFollowsTheNorm($month, SocialFilingNature::Monthly, 'month');
        self::assertFollowsTheNorm($event, SocialFilingNature::SickLeave, 'leave');
    }

    /** One employee at a time: their blocks with the employer's, each line at its place in the file. */
    public function testThePreviewHasTheLinesOfTheFile(): void
    {
        $file = self::write(SocialFilingNature::Monthly, NeodesCompany::month(), '2026-04-10');
        $written = explode("\r\n", rtrim($file->bytes(), "\r\n"));
        $seen = [];
        foreach (['S001', 'S002', 'S003'] as $number) {
            foreach ($file->blocksOf($number) as $block) {
                foreach ($block->lines as $index => $line) {
                    self::assertSame($written[$block->first + $index - 1], NeodesText::bytes($line->text()));
                    $seen[$block->first + $index] = true;
                }
                self::assertNotSame('', $block->name());
                self::assertNotSame('', $block->purpose());
            }
        }
        self::assertCount(\count($written), $seen);
    }

    /** What is missing is said, in words and with its number, and is not in the file. */
    public function testWhatTheFileLeavesOut(): void
    {
        $file = self::write(SocialFilingNature::Monthly, NeodesCompany::month(), '2026-04-10');
        $rubrics = array_merge(...array_map(static fn (NeodesOmission $omission): array => $omission->rubrics, $file->omissions));
        foreach (['S21.G00.40.004', 'S21.G00.40.040', 'S21.G00.50.008', 'S21.G00.22', 'S21.G00.23', 'S21.G00.79', 'S21.G00.81', 'S21.G00.15', 'S21.G00.70', 'S21.G00.55', 'S21.G00.65'] as $expected) {
            self::assertContains($expected, $rubrics);
        }
        $written = $file->bytes();
        $named = [];
        foreach ($file->omissions as $omission) {
            self::assertDoesNotMatchRegularExpression('/S\d\d\.|rubrique/', $omission->text, 'Plain words; the number is beside.');
            foreach ($omission->rubrics as $rubric) {
                self::assertMatchesRegularExpression('/^S\d\d\.G00\.\d\d/', $rubric);
                if ([] === $omission->names && !str_contains($rubric, 'type')) {
                    self::assertStringNotContainsString($rubric, $written);
                }
            }
            $named = [...$named, ...$omission->names];
        }
        self::assertSame(['Nowak Łukasz'], array_values(array_unique($named)));
        self::assertSame([], self::write(SocialFilingNature::SickLeave, NeodesCompany::leave(), '2026-03-10')->omissions);
    }

    /** @return iterable<string, array{SocialFilingNature, string, string, string}> */
    public static function refusals(): iterable
    {
        yield 'outside the list' => [SocialFilingNature::Monthly, 'S21.G00.40', '004', 'x'];
        yield 'forbidden for that nature' => [SocialFilingNature::SickLeave, 'S21.G00.40', '002', '06'];
        yield 'too long' => [SocialFilingNature::Monthly, 'S21.G00.40', '002', '006'];
    }

    #[DataProvider('refusals')]
    public function testARubricTheNormRefusesIsNotWritten(SocialFilingNature $nature, string $block, string $rubric, string $value): void
    {
        $writer = new NeodesWriter($nature);
        $writer->open($block);
        $this->expectException(\LogicException::class);
        $writer->put($rubric, $value);
    }

    private static function write(SocialFilingNature $nature, MonthlyFilingContent|FiledEvent $content, string $on): NeodesFile
    {
        return NeodesFiles::write($nature, $content, 1, new \DateTimeImmutable($on), null, 'SIMULATION.txt');
    }

    /** @return list<string> */
    private static function block(NeodesFile $file, string $name): array
    {
        foreach ($file->blocks as $block) {
            if ($block->block === $name) {
                return array_map(static fn (NeodesLine $line): string => $line->text(), $block->lines);
            }
        }

        return [];
    }

    private static function frozen(SocialFilingNature $nature): string
    {
        return \dirname(__DIR__, 4).'/Fixtures/Payroll/dsn/'.$nature->value.'.txt';
    }
}
