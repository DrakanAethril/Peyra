<?php

declare(strict_types=1);

namespace App\Tests\Service\Payroll\Agreement;

use App\Enum\Payroll\AgreementClauseType;
use App\Service\Payroll\Agreement\AgreementFile;
use App\Service\Regulatory\InvalidRegulatoryFile;
use App\Service\Regulatory\RegulatoryTree;
use PHPUnit\Framework\TestCase;

/** Reading a convention's file (lot 9, step 9A.1): the 3222 file whole, and a file refused at its faults. */
final class AgreementFileTest extends TestCase
{
    private const string FILE_3222 = __DIR__.'/../../../../config/regulatory/conventions/idcc-3222.yaml';

    private const string HEADER = <<<'YAML'
        idcc: '3222'
        title: Convention collective nationale des menuiseries, charpentes et constructions industrialisées et portes planes
        short_title: Menuiseries, charpentes et constructions industrialisées
        signed_on: 2017-01-19
        legifrance: https://www.legifrance.gouv.fr/conv_coll/id/KALICONT000038723112
        consulted_on: 2026-12-05
        scope: Fabrication de menuiseries industrialisées.
        scope_verified: true
        categories:
          - {code: workers, label: Ouvriers et employés, executive: false}
          - {code: executives, label: Cadres, executive: true}
        levels:
          - {code: N1, category: workers, label: 'Niveau 1, échelon unique', coefficient: 100}
          - {code: C-N8E1, category: executives, label: 'Niveau 8, échelon 1', coefficient: 345}
        YAML;

    private const string HOLIDAY_BONUS = <<<'YAML'
          - key: agreement.idcc_3222.holiday_bonus
            clause: holiday_bonus
            label: Prime de vacances
            value: {form: percent_of_leave_pay, rate: 20.00, paid_with: leave_taken}
            unit: percent
            effective_from: 2017-01-19
            source_url: https://www.legifrance.gouv.fr/conv_coll/id/KALISCTA000035512349?idConteneur=KALICONT000038723112
            consulted_on: 2026-12-05
            verified: true
        YAML;

    public function testThe3222FileIsReadWhole(): void
    {
        $agreement = AgreementFile::parse((string) file_get_contents(self::FILE_3222), 'idcc-3222.yaml');

        self::assertSame('3222', $agreement->idcc);
        self::assertSame('Menuiseries, charpentes et constructions industrialisées', $agreement->shortTitle);
        self::assertSame('2017-01-19', $agreement->signedOn?->format('Y-m-d'));
        self::assertSame('https://www.legifrance.gouv.fr/conv_coll/id/KALICONT000038723112', $agreement->legifrance);
        self::assertTrue($agreement->scopeVerified);

        self::assertCount(3, $agreement->categories);
        self::assertSame(['workers' => false, 'supervisors' => false, 'executives' => true], array_combine(
            array_map(static fn ($category): string => $category->code, $agreement->categories),
            array_map(static fn ($category): bool => $category->executive, $agreement->categories),
        ));

        self::assertCount(24, $agreement->levels);
        self::assertSame('TAM-N5E3', $agreement->levels[13]->code);
        self::assertSame('supervisors', $agreement->levels[13]->category);
        self::assertSame(210, $agreement->levels[13]->coefficient);

        self::assertCount(13, $agreement->entries);
        $types = array_map(static fn ($entry): string => $entry->clause->value, $agreement->entries);
        self::assertSame(array_map(static fn (AgreementClauseType $type): string => $type->value, array_values(array_filter(AgreementClauseType::cases(), static fn (AgreementClauseType $type): bool => !\in_array($type, [AgreementClauseType::ApprenticePay, AgreementClauseType::WorkingTimeForfaits, AgreementClauseType::Health, AgreementClauseType::MealBenefit, AgreementClauseType::PaidBreak, AgreementClauseType::AnnualBonus], true)))), array_values(array_unique($types)), 'Every type of the catalogue but the three 1486 brings, 1979’s meals and 2216’s two, in the file’s order.');
        foreach ($agreement->entries as $entry) {
            self::assertTrue($entry->entry->verified, $entry->entry->key.' was read on Légifrance.');
            self::assertNotNull($entry->entry->sourceUrl);
        }

        // The three grids of 3222 (accords of 29/01/2025, 08/04/2026, 17/06/2026): N2E2 at 1 807, 1 828, 1 872.
        $minima = array_values(array_filter($agreement->entries, static fn ($entry): bool => AgreementClauseType::MinimumWage === $entry->clause));
        self::assertSame(['2025-03-01', '2026-05-01', '2026-09-01'], array_map(static fn ($entry): string => $entry->entry->effectiveFrom->format('Y-m-d'), $minima));
        self::assertSame(['1807', '1828', '1872'], array_map(static fn ($entry): mixed => RegulatoryTree::at($entry->entry->tree, ['amounts', 'N2E2']), $minima));

        // Art. 50: 1/3 of a month per year from 10 to 20 years, written 0.333333 (computed as 1/3 at 9A.2).
        $dismissal = array_values(array_filter($agreement->entries, static fn ($entry): bool => AgreementClauseType::DismissalIndemnity === $entry->clause))[0];
        self::assertSame('0.333333', RegulatoryTree::at($dismissal->entry->tree, ['all_categories', 'bands', 1, 'months_per_year']));
    }

    public function testAMinimalFileIsRead(): void
    {
        $agreement = AgreementFile::parse(self::HEADER."\nentries:\n".self::HOLIDAY_BONUS, 'idcc-3222.yaml');

        self::assertCount(2, $agreement->levels);
        self::assertNull($agreement->scopeSource);
        self::assertSame(AgreementClauseType::HolidayBonus, $agreement->entries[0]->clause);
        self::assertSame(['form' => 'percent_of_leave_pay', 'rate' => '20', 'paid_with' => 'leave_taken'], $agreement->entries[0]->entry->tree);
    }

    public function testAFormOfAnotherConventionRefusesTheFileWithItsKeyAndField(): void
    {
        $problems = $this->refused(self::HEADER."\nentries:\n".<<<'YAML'
              - key: agreement.idcc_3222.minimum_wage
                clause: minimum_wage
                label: Minimum horaire
                value: {form: daily_rate, reference_hours: 151.67}
                unit: EUR/an
                effective_from: 2026-03-01
                verified: false
            YAML);

        self::assertSame(['entrée 1 (agreement.idcc_3222.minimum_wage) : value.form : forme pas encore construite « daily_rate ».'], $problems);
    }

    public function testATypeNotBuiltYetRefusesTheFile(): void
    {
        $problems = $this->refused(self::HEADER."\nentries:\n".self::HOLIDAY_BONUS."\n".<<<'YAML'
              - key: agreement.idcc_3222.night_work
                clause: night_work
                label: Travail de nuit
                value: {form: percent_of_hours, rate: 5.00}
                unit: percent
                effective_from: 2017-01-19
                verified: false
            YAML);

        self::assertSame(['entrée 2 (agreement.idcc_3222.night_work) : « clause » : type pas encore construit « night_work ».'], $problems);
    }

    public function testALevelCodeUnknownToTheGridIsRefused(): void
    {
        $problems = $this->refused(self::HEADER."\nentries:\n".<<<'YAML'
              - key: agreement.idcc_3222.minimum_wage
                clause: minimum_wage
                label: Salaires minima
                value: {form: monthly_amount, reference_hours: 151.67, compared_with: [base_salary], amounts: {N1: 1868, C-N8E1: 3326, N2E2: 1872}}
                unit: EUR/mois
                effective_from: 2026-09-01
                verified: false
            YAML);

        self::assertSame(['entrée 1 (agreement.idcc_3222.minimum_wage) : value.amounts.N2E2 : niveau inconnu de la grille.'], $problems);
    }

    public function testEveryFaultOfTheHeaderTheGridAndTheEntriesIsNamed(): void
    {
        $yaml = <<<'YAML'
            idcc: 3222
            title: ''
            short_title: Menuiseries
            legifrance: legifrance.gouv.fr
            consulted_on: 5 décembre 2026
            scope: Fabrication.
            scope_verified: oui
            levels_verified: false
            categories:
              - {code: workers, label: Ouvriers et employés, executive: false}
              - {code: workers, label: Employés, executive: false}
              - {code: Cadres, label: Cadres, executive: true}
            levels:
              - {code: N1, category: workers, label: Niveau 1, coefficient: 100}
              - {code: N1, category: workers, label: Niveau 1 bis, coefficient: 100}
              - {code: N2, category: apprentices, label: Niveau 2, coefficient: 115}
              - {code: N3, category: workers, label: Niveau 3, coefficient: -5}
              - {code: N4, category: workers, label: Niveau 4}
              - {code: n5, category: workers, label: Niveau 5, coefficient: null, next: N6}
            entries:
              - key: agreement.idcc_0787.holiday_bonus
                clause: holiday_bonus
                label: Prime de vacances
                value: {form: percent_of_leave_pay, rate: 20.00, paid_with: leave_taken}
                unit: percent
                effective_from: 2017-01-19
                verified: true
              - key: agreement.idcc_3222.notice
                label: Préavis
                value: {rule: longest_with_legal}
                unit: mois
                effective_from: 2017-01-19
                verified: false
            YAML;

        $problems = $this->refused($yaml);

        $expected = [
            'champ inconnu en tête de fichier : « levels_verified ».',
            '« idcc » : quatre chiffres, entre guillemets',
            '« title » est obligatoire.',
            '« legifrance » : une adresse http(s).',
            '« consulted_on » : une date AAAA-MM-JJ.',
            '« scope_verified » : true ou false.',
            'catégorie 2 (workers) : code déjà employé.',
            'catégorie 3 : « code » en snake_case.',
            'niveau 2 (N1) : code déjà employé.',
            'niveau 3 (N2) : « category » doit être une des catégories du fichier.',
            'niveau 4 (N3) : « coefficient » est un entier positif, ou null.',
            'niveau 5 (N4) : « coefficient » est obligatoire',
            'niveau 6 : les champs « code », « category », « label », « coefficient », et « becomes » s’il y a lieu, sans autre.',
            'entrée 1 (agreement.idcc_0787.holiday_bonus) : une valeur vérifiée dit où',
            'entrée 2 (agreement.idcc_3222.notice) : « clause » est obligatoire',
        ];
        $all = implode("\n", $problems);
        foreach ($expected as $fault) {
            self::assertStringContainsString($fault, $all);
        }
    }

    public function testAKeyMustNameTheFilesConvention(): void
    {
        $problems = $this->refused(self::HEADER."\nentries:\n".str_replace('idcc_3222', 'idcc_0787', self::HOLIDAY_BONUS));

        self::assertSame(['entrée 1 (agreement.idcc_0787.holiday_bonus) : « key » doit être de la forme agreement.idcc_3222.<nom>.'], $problems);
    }

    public function testTheFileNameNamesTheConvention(): void
    {
        $problems = $this->refused(self::HEADER."\nentries:\n".self::HOLIDAY_BONUS, 'idcc-0787.yaml');

        self::assertSame(['« idcc » doit valoir « 0787 », comme le nom du fichier.'], $problems);
    }

    public function testAKeyKeepsItsTypeAndADateIsWrittenOnce(): void
    {
        $twice = self::HEADER."\nentries:\n".self::HOLIDAY_BONUS."\n".self::HOLIDAY_BONUS;
        self::assertSame(['entrée 2 (agreement.idcc_3222.holiday_bonus) : même clé et même date d’effet que l’entrée 1.'], $this->refused($twice));

        $otherType = self::HEADER."\nentries:\n".self::HOLIDAY_BONUS."\n".str_replace(
            ['clause: holiday_bonus', 'effective_from: 2017-01-19', 'value: {form: percent_of_leave_pay, rate: 20.00, paid_with: leave_taken}'],
            ['clause: provident', 'effective_from: 2026-01-01', 'value: {branch_regime: false, company_contract: required}'],
            self::HOLIDAY_BONUS,
        );
        self::assertSame(['entrée 2 (agreement.idcc_3222.holiday_bonus) : la même clé porte un autre type de clause plus haut.'], $this->refused($otherType));
    }

    public function testAnUnreadableFileIsRefused(): void
    {
        self::assertStringContainsString('YAML illisible', $this->refused("idcc: '3222'\n  entries: [")[0]);
        self::assertSame(['le fichier ne contient pas d’en-tête « idcc », « categories », « levels », « entries ».'], $this->refused('- 3222'));
    }

    /** @return list<string> */
    private function refused(string $yaml, string $fileName = 'idcc-3222.yaml'): array
    {
        try {
            AgreementFile::parse($yaml, $fileName);
        } catch (InvalidRegulatoryFile $refusal) {
            self::assertSame($fileName, $refusal->fileName);

            return $refusal->problems;
        }
        self::fail('The file is refused.');
    }
}
