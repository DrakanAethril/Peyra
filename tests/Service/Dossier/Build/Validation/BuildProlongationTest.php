<?php

declare(strict_types=1);

namespace App\Tests\Service\Dossier\Build\Validation;

use App\Enum\Dossier\BuildRefusalCode;
use App\Service\Dossier\Build\Format\BuildDocumentReader;
use App\Service\Dossier\Build\Validation\BuildBase;
use App\Service\Dossier\Build\Validation\BuildReferences;
use App\Service\Dossier\Build\Validation\BuildReferencesReader;
use App\Service\Dossier\Build\Validation\BuildValidator;
use App\Service\Regulatory\RegulatorySnapshot;
use App\Tests\Service\Tax\Vat\VatFixture;
use PHPUnit\Framework\TestCase;

/**
 * The validator of a prolongation (step 10.10b, conception § 17.5.7), on primitives: a base - the company of `mini` at
 * 28/02/2026 - prolongs when its date ends a month before the end of its exercise; its construction refuses `societe`
 * and `ouverture`, asks its scenario for the date it moves to (after the base's, within the exercise), keeps that
 * scenario's targets and events after the base's date and a statement the base leaves to reconcile unreconciled, then
 * takes the months from the day after the base's date.
 */
final class BuildProlongationTest extends TestCase
{
    use VatFixture;

    private const string MINI = __DIR__.'/../../../../Fixtures/Build/mini/';
    private const string MARS = __DIR__.'/../../../../Fixtures/Build/mini-mars/';
    private const array ACCOUNTS = ['101300', '106100', '110000', '215400', '281540', '401000', '411000', '419000', '437200', '445660', '512000', '601000', '607000', '627000', '641100', '681120', '701000'];

    public function testABaseProlongsWhenItsDateEndsAMonthBeforeTheEndOfItsExercise(): void
    {
        $validator = new BuildValidator();
        self::assertNull($validator->prolongation(self::references(self::base())));

        $refusal = $validator->prolongation(self::references(self::base(['date' => '2026-02-15'])));
        self::assertSame(BuildRefusalCode::DossierDate, $refusal?->code);
        self::assertStringContainsString('au milieu d’un mois', $refusal->message);

        $refusal = $validator->prolongation(self::references(self::base(['date' => '2026-12-31'])));
        self::assertSame(BuildRefusalCode::DossierDate, $refusal?->code);
        self::assertStringContainsString('la fin de son exercice', $refusal->message);
    }

    public function testAProlongationRefusesTheCompanyAndTheOpening(): void
    {
        foreach ([self::MINI.'societe', self::MINI.'ouverture'] as $file) {
            $refusal = (new BuildValidator())->validate(self::text($file), self::references(self::base()))->refusal;
            self::assertSame(BuildRefusalCode::OutOfOrder, $refusal?->code);
            self::assertStringContainsString('prolonge un modèle', $refusal->message);
        }
    }

    public function testItsScenarioGivesTheDateItMovesTo(): void
    {
        $scenario = self::data(self::MARS.'scenario');
        $cases = [
            'sans date' => [array_diff_key($scenario, ['dossier_date' => true]), BuildRefusalCode::DossierDate, 'dossier_date'],
            'date du modèle' => [['dossier_date' => '2026-02-28'] + $scenario, BuildRefusalCode::DossierDate, 'dossier_date'],
            'après l’exercice' => [['dossier_date' => '2027-01-31'] + $scenario, BuildRefusalCode::DossierDate, 'dossier_date'],
            'cible de février' => [['targets' => [['month' => '2026-02', 'revenue' => '1.00', 'purchases' => '1.00']]] + $scenario, BuildRefusalCode::OutsidePeriod, 'targets[0].month'],
            'événement de février' => [['events' => [['date' => '2026-02-20', 'label' => 'Trop tôt']]] + $scenario, BuildRefusalCode::OutsidePeriod, 'events[0].date'],
        ];
        foreach ($cases as $case => [$data, $code, $path]) {
            $refusal = (new BuildValidator())->validate($data, self::references(self::base()))->refusal;
            self::assertSame($code, $refusal?->code, $case);
            self::assertSame($path, $refusal->path, $case);
        }

        // A statement the base leaves to reconcile stays so.
        $open = self::references(self::base(['open_statement_end' => '2026-02-28']));
        $refusal = (new BuildValidator())->validate(array_diff_key($scenario, ['end_state' => true]), $open)->refusal;
        self::assertSame(BuildRefusalCode::UnbookedReconciled, $refusal?->code);
        self::assertSame('end_state.unreconciled_from', $refusal->path);
        self::assertTrue((new BuildValidator())->validate($scenario, $open)->isAccepted());

        // Outside a prolongation, the dossier's date is the company's.
        $mini = self::references(null);
        $accepted = [BuildDocumentReader::read(self::text(self::MINI.'societe')), BuildDocumentReader::read(self::text(self::MINI.'ouverture'))];
        $refusal = (new BuildValidator())->validate(self::text(self::MARS.'scenario'), $mini->withConstruction($accepted, 2))->refusal;
        self::assertSame(BuildRefusalCode::DossierDate, $refusal?->code);
    }

    public function testTheMonthsFollowTheBasesDate(): void
    {
        $references = self::references(self::base());
        $scenario = BuildDocumentReader::read(self::text(self::MARS.'scenario'));
        self::assertTrue((new BuildValidator())->validate(self::text(self::MARS.'scenario'), $references)->isAccepted());
        $after = $references->withConstruction([$scenario], 1);

        $refusal = (new BuildValidator())->validate(['period' => ['from' => '2026-02-01', 'to' => '2026-02-28']] + self::data(self::MARS.'operations-2026-03'), $after)->refusal;
        self::assertSame(BuildRefusalCode::PeriodStart, $refusal?->code);
        self::assertStringContainsString('le 01/03/2026', $refusal->message);
    }

    /** @param array<string, mixed> $changes */
    private static function base(array $changes = []): BuildBase
    {
        $company = self::data(self::MINI.'societe');
        unset($company['format'], $company['chunk'], $company['notes']);

        return BuildBase::fromArray($changes + [
            'version' => BuildBase::VERSION,
            'date' => '2026-02-28',
            'societe' => $company,
            'treasury' => ['512110' => 500000],
            'payroll' => null,
        ]);
    }

    private static function references(?BuildBase $base): BuildReferences
    {
        return (new BuildReferences(
            [['from' => new \DateTimeImmutable('2026-01-01'), 'accounts' => self::ACCOUNTS], ['from' => null, 'accounts' => self::ACCOUNTS]],
            [2025, 2026],
            ['3222' => ['N1', 'N2']],
            ['A1.1', 'A1.2'],
            ['1000', '3000'],
            BuildReferencesReader::phoneRoots(__DIR__.'/../../../../../config/build/fiction.yaml'),
            self::regulatoryAt(...),
        ))->withBase($base);
    }

    private static function regulatoryAt(\DateTimeImmutable $day): RegulatorySnapshot
    {
        /** @var array<string, RegulatorySnapshot> $snapshots */
        static $snapshots = [];

        return $snapshots[$day->format('Y-m-d')] ??= self::regulatoryOn($day->format('Y-m-d'));
    }

    private static function text(string $file): string
    {
        return (string) file_get_contents($file.'.json');
    }

    /** @return array<string, mixed> */
    private static function data(string $file): array
    {
        $data = json_decode(self::text($file), true, flags: \JSON_THROW_ON_ERROR);

        return \is_array($data) ? $data : throw new \LogicException('An object.');
    }
}
