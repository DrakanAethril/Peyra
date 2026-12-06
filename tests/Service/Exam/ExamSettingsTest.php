<?php

declare(strict_types=1);

namespace App\Tests\Service\Exam;

use App\Enum\Accounting\AccountingBehaviour;
use App\Enum\Accounting\AssistanceLevel;
use App\Enum\Exam\ExamKind;
use App\Enum\Exam\ExamProduction;
use App\Enum\Exam\ExamSessionState;
use App\Service\Exam\ExamSessionStatus;
use App\Service\Exam\ExamSettings;
use PHPUnit\Framework\TestCase;

/** The settings of an exam read from a form (lot 6, step 6.1a), and the state a session is read in. */
final class ExamSettingsTest extends TestCase
{
    private const string NOW = '2026-12-06 10:00';

    public function testAFormReadsAsSettings(): void
    {
        [$settings, $faults] = ExamSettings::read('mock', '  Épreuve blanche E42  ', '120', '2026-12-10', '14 h 05', 'none', 'let_enter', 'calculatrice', ['general_ledger', 'journals', 'unknown'], new \DateTimeImmutable(self::NOW));

        self::assertSame([], $faults);
        self::assertInstanceOf(ExamSettings::class, $settings);
        self::assertSame(ExamKind::Mock, $settings->kind);
        self::assertSame('Épreuve blanche E42', $settings->title);
        self::assertSame(120, $settings->durationMinutes);
        self::assertSame('2026-12-10 14:05', $settings->scheduledAt->format('Y-m-d H:i'));
        self::assertSame(AssistanceLevel::None, $settings->level);
        self::assertSame(AccountingBehaviour::LetEnter, $settings->behaviour);
        self::assertSame([ExamProduction::Journals, ExamProduction::GeneralLedger], $settings->productions, 'Dans l’ordre du catalogue, l’inconnue écartée.');
        self::assertSame('2026-12-10 23:59:59', $settings->dueAt()->format('Y-m-d H:i:s'));
    }

    public function testEachFaultIsSaidOnItsField(): void
    {
        [$settings, $faults] = ExamSettings::read('ccf', '', '4', '2026-12-05', '25:00', 'expert', '', str_repeat('x', 501), [], new \DateTimeImmutable(self::NOW));

        self::assertNull($settings);
        self::assertSame(['kind', 'title', 'duration', 'date', 'time', 'level', 'behaviour', 'documents'], array_keys($faults));
        self::assertSame('La date prévue est passée.', $faults['date']);
        self::assertSame('La durée est un nombre de minutes, de 5 à 600.', $faults['duration']);
    }

    public function testTheBoundsOfTheDurationAndToday(): void
    {
        self::assertNotNull(ExamSettings::read('exam', 'E5', '5', '2026-12-06', '9:30', 'warnings', 'propose', '', [], new \DateTimeImmutable(self::NOW))[0], 'Aujourd’hui, même à une heure passée : l’heure est indicative.');
        self::assertNotNull(ExamSettings::read('exam', 'E5', '600', '2026-12-06', '18h', 'warnings', 'propose', '', [], new \DateTimeImmutable(self::NOW))[0]);
        self::assertArrayHasKey('duration', ExamSettings::read('exam', 'E5', '601', '2026-12-06', '18:00', 'warnings', 'propose', '', [], new \DateTimeImmutable(self::NOW))[1]);
        self::assertArrayHasKey('date', ExamSettings::read('exam', 'E5', '60', '31/12/2026', '18:00', 'warnings', 'propose', '', [], new \DateTimeImmutable(self::NOW))[1], 'Le champ caché porte le jour ISO.');
    }

    public function testTheStateOfASessionIsReadFromItsFacts(): void
    {
        self::assertSame(ExamSessionState::Preparing, ExamSessionStatus::of(false, false, 0, 3));
        self::assertSame(ExamSessionState::Ready, ExamSessionStatus::of(false, false, 0, 0));
        self::assertSame(ExamSessionState::Running, ExamSessionStatus::of(false, false, 1, 2), 'Un candidat parti : en cours, même si une copie se fait encore.');
        self::assertSame(ExamSessionState::Suspended, ExamSessionStatus::of(false, true, 4, 0));
        self::assertSame(ExamSessionState::Closed, ExamSessionStatus::of(true, true, 4, 0));
        self::assertSame(ExamSessionState::Running, ExamSessionStatus::of(false, false, 4, 0, 4, 3), 'Une fin pas encore écrite : en cours.');
        self::assertSame(ExamSessionState::Finished, ExamSessionStatus::of(false, false, 4, 0, 4, 4));
    }
}
