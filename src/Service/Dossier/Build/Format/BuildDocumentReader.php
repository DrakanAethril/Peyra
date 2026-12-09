<?php

declare(strict_types=1);

namespace App\Service\Dossier\Build\Format;

use App\Enum\Accounting\AccountingBehaviour;
use App\Enum\Dossier\BuildChunkKind;
use App\Enum\Dossier\BuildGestureKind;
use App\Enum\Dossier\BuildOperationKind;
use App\Enum\Dossier\BuildRefusalCode;
use App\Service\Dossier\Build\Format\Chunk\BuildGesture;
use App\Service\Dossier\Build\Format\Chunk\BuildMission;
use App\Service\Dossier\Build\Format\Chunk\BuildOperation;
use App\Service\Dossier\Build\Format\Chunk\CompanyChunk;
use App\Service\Dossier\Build\Format\Chunk\MissionsChunk;
use App\Service\Dossier\Build\Format\Chunk\OpeningChunk;
use App\Service\Dossier\Build\Format\Chunk\OperationsChunk;
use App\Service\Dossier\Build\Format\Chunk\PayrollChunk;
use App\Service\Dossier\Build\Format\Chunk\ScenarioChunk;
use App\Service\Dossier\Demo\DemoAnalyticsFile;
use App\Service\Dossier\Demo\DemoChartFile;
use App\Service\Dossier\Demo\DemoCompanyFile;
use App\Service\Dossier\Demo\DemoDocumentFile;
use App\Service\Dossier\Demo\DemoEmployeeFile;
use App\Service\Dossier\Demo\DemoFixedAssetFile;
use App\Service\Dossier\Demo\DemoPayrollFile;
use App\Service\Dossier\Demo\DemoPayrollMissionFile;
use App\Service\Dossier\Demo\DemoSalesFile;
use App\Service\Dossier\Demo\DemoThirdPartyFile;

/**
 * Reads one chunk of `peyra-dossier/1` (conception § 17.3), received as the JSON argument of a connector's tool: its
 * envelope (`format`, its version, `chunk`), then its shape (BuildFormat through FormatReader), then the typed chunk -
 * through the readers of `fixtures/demo/` wherever the shape is theirs (DemoCompanyFile, DemoChartFile,
 * DemoThirdPartyFile, DemoSalesFile, DemoAnalyticsFile, DemoFixedAssetFile, DemoPayrollFile, DemoEmployeeFile,
 * DemoPayrollMissionFile, DemoDocumentFile). The first fault of shape is thrown with its path (BuildShapeError): the
 * document is refused whole and nothing has been written. Pure: it checks a chunk alone - its place in a construction,
 * its references and the rest are the validator's.
 *
 * @phpstan-import-type PayrollMonth from DemoPayrollMissionFile
 */
final class BuildDocumentReader
{
    public static function read(string $json): BuildDocument
    {
        if (\strlen($json) > BuildFormat::MAX_BYTES) {
            throw new BuildShapeError(BuildRefusalCode::TooLarge, '', \sprintf('Le document pèse %d octets ; %d au plus sont permis.', \strlen($json), BuildFormat::MAX_BYTES), 'Découpe-le : un mois d’opérations par morceau `operations`.');
        }
        try {
            $data = json_decode($json, true, 64, \JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            throw new BuildShapeError(BuildRefusalCode::Json, '', 'Le document n’est pas du JSON lisible : '.$error->getMessage().'.', 'Renvoie le morceau entier, en JSON seul, sans texte autour ni commentaire ; un morceau coupé par la fin d’une réponse se renvoie en entier.');
        }

        return self::fromData($data);
    }

    /** A chunk already decoded (the connector's argument as the JSON-RPC body gave it). */
    public static function fromData(mixed $data): BuildDocument
    {
        if (!\is_array($data) || array_is_list($data)) {
            throw new BuildShapeError(BuildRefusalCode::NotObject, '', 'Le document n’est pas un objet JSON.', 'Un morceau est un objet : {"format": "'.BuildFormat::current().'", "chunk": "societe", …}.');
        }
        $version = self::version($data['format'] ?? null);
        $chunk = $data['chunk'] ?? null;
        if (null === $chunk) {
            throw new BuildShapeError(BuildRefusalCode::MissingKey, 'chunk', 'La clé « chunk » est obligatoire.', 'Nomme la nature du morceau : '.implode(', ', array_map(static fn (BuildChunkKind $kind): string => $kind->value, BuildChunkKind::cases())).'.');
        }
        $kind = \is_string($chunk) ? BuildChunkKind::tryFrom($chunk) : null;
        if (null === $kind) {
            throw new BuildShapeError(BuildRefusalCode::ChunkUnknown, 'chunk', \sprintf('« %s » n’est pas une nature de morceau.', \is_scalar($chunk) ? (string) $chunk : '?'), 'Natures : '.implode(', ', array_map(static fn (BuildChunkKind $kind): string => $kind->value, BuildChunkKind::cases())).'.');
        }
        unset($data['format'], $data['chunk']);
        $record = FormatReader::read(BuildFormat::chunk($kind), $data);
        if (!$record instanceof BuildRecord) {
            throw new \LogicException('A chunk reads as a record.');
        }

        return new BuildDocument($kind, $version, $record->optionalText('notes'), $record, self::typed($kind, $record));
    }

    /** A mission alone, as the connector's `mission_create` receives it (conception § 17.13.2): the part « Missions ». */
    public static function mission(mixed $data): BuildMission
    {
        $record = FormatReader::read(BuildFormat::mission(), $data);
        if (!$record instanceof BuildRecord) {
            throw new \LogicException('A mission reads as a record.');
        }

        return self::guarded('', static fn (): BuildMission => self::missionOf($record, ''));
    }

    private static function version(mixed $format): int
    {
        if (null === $format) {
            throw new BuildShapeError(BuildRefusalCode::MissingKey, 'format', 'La clé « format » est obligatoire.', 'Commence le morceau par "format": "'.BuildFormat::current().'".');
        }
        if (!\is_string($format) || 1 !== preg_match('#^'.BuildFormat::FORMAT.'/(\d+)$#', $format, $match)) {
            throw new BuildShapeError(BuildRefusalCode::FormatUnknown, 'format', \sprintf('« %s » n’est pas un format de Peyra.', \is_scalar($format) ? (string) $format : '?'), 'Écris "format": "'.BuildFormat::current().'".');
        }
        if (BuildFormat::VERSION !== (int) $match[1]) {
            throw new BuildShapeError(BuildRefusalCode::VersionUnknown, 'format', \sprintf('Peyra ne connaît pas la version %s du format.', $match[1]), 'La version courante est '.BuildFormat::current().' : relis format_guide.');
        }

        return BuildFormat::VERSION;
    }

    private static function typed(BuildChunkKind $kind, BuildRecord $record): CompanyChunk|OpeningChunk|ScenarioChunk|OperationsChunk|PayrollChunk|MissionsChunk
    {
        return match ($kind) {
            BuildChunkKind::Company => self::company($record),
            BuildChunkKind::Opening => self::opening($record),
            BuildChunkKind::Scenario => new ScenarioChunk($record),
            BuildChunkKind::Operations => self::operations($record),
            BuildChunkKind::Payroll => self::payroll($record),
            BuildChunkKind::Missions => new MissionsChunk(self::missions($record)),
        };
    }

    private static function company(BuildRecord $record): CompanyChunk
    {
        $raw = $record->raw();
        $company = self::map($raw['company'] ?? null);
        $company['siret'] = $record->record('company')->text('siren').$record->record('company')->text('nic');
        unset($company['siren'], $company['nic']);
        $analytics = $record->optionalRecord('analytics');

        return new CompanyChunk(
            self::guarded('company', static fn (): DemoCompanyFile => DemoCompanyFile::fromArray(['company' => $company] + array_intersect_key($raw, array_flip(['exercises', 'dossier_date', 'library'])), 'societe')),
            self::guarded('journals', static fn (): DemoChartFile => DemoChartFile::fromArray(['accounts' => $raw['chart'] ?? []], 'societe', ['journals' => $raw['journals'] ?? []], 'societe')),
            $record->records('banks'),
            null === $analytics ? null : self::guarded('analytics', static fn (): DemoAnalyticsFile => DemoAnalyticsFile::fromArray($analytics->raw() + ['axes' => [], 'keys' => [], 'accounts' => [], 'movements' => []], 'societe')),
            self::guarded('third_parties', static fn (): DemoThirdPartyFile => DemoThirdPartyFile::fromArray(['third_parties' => $raw['third_parties'] ?? []], 'societe')),
            self::guarded('articles', static fn (): array => DemoSalesFile::fromArray(['articles' => $raw['articles'] ?? [], 'numbering' => [], 'documents' => []], 'societe')->articles),
        );
    }

    private static function opening(BuildRecord $record): OpeningChunk
    {
        $raw = $record->raw();
        $payroll = $record->optionalRecord('payroll');
        [$months, $faults] = self::months($record->records('payroll_months'), 'payroll_months');

        return new OpeningChunk(
            $record->record('previous_exercise'),
            self::guarded('fixed_assets', static fn (): DemoFixedAssetFile => DemoFixedAssetFile::fromArray(['fixed_assets' => $raw['fixed_assets'] ?? []], 'ouverture')),
            $record->records('loans'),
            $record->records('stock'),
            $record->records('open_invoices'),
            $record->records('subscriptions'),
            null === $payroll ? null : self::guarded('payroll', static fn (): DemoPayrollFile => DemoPayrollFile::fromArray($payroll->raw() + ['items' => []], 'ouverture')),
            self::guarded('employees', static fn (): DemoEmployeeFile => DemoEmployeeFile::fromArray(['employees' => $raw['employees'] ?? []], 'ouverture')),
            $months,
            $faults,
            $record->record('opening'),
        );
    }

    private static function operations(BuildRecord $record): OperationsChunk
    {
        $period = self::period($record);
        $operations = [];
        foreach ($record->records('operations') as $operation) {
            $operations[] = new BuildOperation(
                BuildOperationKind::from($operation->text('kind')),
                $operation->date('date'),
                $operation->optionalText('ref'),
                $operation,
            );
        }

        return new OperationsChunk($period[0], $period[1], $operations);
    }

    private static function payroll(BuildRecord $record): PayrollChunk
    {
        $period = self::period($record);
        $gesture = static fn (string $kind, BuildRecord $row, string $where): array => self::guarded($where, static fn (): array => DemoPayrollMissionFile::gesture($kind, $row->raw(), AccountingBehaviour::Propose, $where));
        $hires = [];
        foreach ($record->records('hires') as $index => $row) {
            $hire = $gesture('hire', $row, 'hires['.$index.']');
            $hires[] = 'hire' === $hire['kind'] ? $hire : throw new \LogicException('A hire.');
        }
        $terms = [];
        foreach ($record->records('terms') as $index => $row) {
            $row = $gesture('terms', $row, 'terms['.$index.']');
            $terms[] = 'terms' === $row['kind'] ? $row : throw new \LogicException('Terms.');
        }
        $exits = [];
        foreach ($record->records('exits') as $index => $row) {
            $exit = $gesture('exit', $row, 'exits['.$index.']');
            $exits[] = 'exit' === $exit['kind'] ? $exit : throw new \LogicException('An exit.');
        }
        [$months, $faults] = self::months($record->records('months'), 'months');

        return new PayrollChunk($period[0], $period[1], $hires, $terms, $exits, $months, $faults);
    }

    /**
     * The months of pay, each card's `intended_fault` set apart (the payroll's own reading does not know it).
     *
     * @param list<BuildRecord> $rows
     *
     * @return array{list<PayrollMonth>, array<string, array<string, string>>}
     */
    private static function months(array $rows, string $key): array
    {
        $months = [];
        $faults = [];
        foreach ($rows as $index => $row) {
            $raw = $row->raw();
            $month = $row->date('month')->format('Y-m');
            foreach ($row->table('elements') as $number => $card) {
                $fault = $card instanceof BuildRecord ? $card->optionalText('intended_fault') : null;
                if (null !== $fault) {
                    $faults[$month][$number] = $fault;
                }
                if (\is_array($raw['elements'] ?? null) && \is_array($raw['elements'][$number] ?? null)) {
                    unset($raw['elements'][$number]['intended_fault']);
                }
            }
            $where = $key.'['.$index.']';
            $read = self::guarded($where, static fn (): array => DemoPayrollMissionFile::gesture('payroll_month', $raw, AccountingBehaviour::Propose, $where));
            $months[] = 'payroll_month' === $read['kind'] ? $read : throw new \LogicException('A month of pay.');
        }

        return [$months, $faults];
    }

    /** @return list<BuildMission> */
    private static function missions(BuildRecord $record): array
    {
        $missions = [];
        foreach ($record->records('missions') as $index => $mission) {
            $where = 'missions['.$index.']';
            $missions[] = self::guarded($where, static fn (): BuildMission => self::missionOf($mission, $where));
        }

        return $missions;
    }

    private static function missionOf(BuildRecord $mission, string $where): BuildMission
    {
        $behaviour = AccountingBehaviour::from($mission->text('behaviour'));
        $pieces = [];
        $errors = [];
        foreach ($mission->records('pieces') as $position => $piece) {
            // The format writes a quantity with a point, the pièces' reader with a comma (« 12,5 »).
            $raw = $piece->raw();
            $lines = [];
            foreach ($piece->records('lines') as $line) {
                $lines[] = ['quantity' => str_replace('.', ',', (string) $line->decimal('quantity'))] + $line->raw();
            }
            $raw['lines'] = $lines;
            $pieces[] = DemoDocumentFile::orderOf($raw, FormatReader::at($where, 'pieces['.$position.']'));
            $errors[] = $piece->records('errors');
        }
        $gestures = static function (string $key) use ($mission, $behaviour, $where): array {
            $out = [];
            foreach ($mission->records($key) as $i => $gesture) {
                $out[] = self::gesture($gesture, $behaviour, FormatReader::at($where, $key.'['.$i.']'));
            }

            return $out;
        };

        return new BuildMission($mission, $pieces, $errors, $gestures('setup'), $gestures('answer'));
    }

    private static function gesture(BuildRecord $gesture, AccountingBehaviour $behaviour, string $where): BuildGesture
    {
        $kind = BuildGestureKind::from($gesture->text('gesture'));
        $raw = $gesture->raw();
        unset($raw['gesture']);

        return match ($kind) {
            BuildGestureKind::Hire, BuildGestureKind::Terms, BuildGestureKind::Exit, BuildGestureKind::PayrollMonth => new BuildGesture($kind, $gesture, DemoPayrollMissionFile::gesture($kind->value, $raw, $behaviour, $where)),
            BuildGestureKind::CostStudy => new BuildGesture($kind, $gesture, costStudy: DemoAnalyticsFile::costStudyOf($raw, $where)),
            default => new BuildGesture($kind, $gesture),
        };
    }

    /**
     * The period of a chunk `operations` or `paie`: three months at most (conception § 17.7.7).
     *
     * @return array{\DateTimeImmutable, \DateTimeImmutable}
     */
    private static function period(BuildRecord $record): array
    {
        $period = $record->record('period');
        $from = $period->date('from');
        $to = $period->date('to');
        if ($to >= $from->modify('first day of this month')->modify('+'.BuildFormat::MAX_PERIOD_MONTHS.' months')) {
            throw new BuildShapeError(BuildRefusalCode::PeriodTooLong, 'period', \sprintf('La période du %s au %s couvre plus de %d mois.', $from->format('d/m/Y'), $to->format('d/m/Y'), BuildFormat::MAX_PERIOD_MONTHS), 'Envoie un mois par morceau (trois au plus) ; la suite va dans le morceau suivant.');
        }

        return [$from, $to];
    }

    /** @return array<array-key, mixed> */
    private static function map(mixed $value): array
    {
        return \is_array($value) ? $value : [];
    }

    /**
     * A reader of `fixtures/demo/` on a part whose shape is already read: what it still refuses is named at `$path`.
     *
     * @template T
     *
     * @param callable(): T $read
     *
     * @return T
     */
    private static function guarded(string $path, callable $read): mixed
    {
        try {
            return $read();
        } catch (\InvalidArgumentException $error) {
            throw new BuildShapeError(BuildRefusalCode::Type, $path, $error->getMessage(), 'Corrige cette valeur selon format_guide et renvoie le morceau entier.');
        }
    }
}
