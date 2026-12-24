<?php

declare(strict_types=1);

namespace App\Tests\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * « Le corrigé ne sort pas » (README of the plan, § 8): what a pièce keeps of the answer key - the
 * errors the teacher slipped in and the right values (`answerKey`), the first arrival a doublon
 * repeats (`duplicateOf`), what the generator made it from and its faults (`generation`) - is read
 * by the pièce's preparation and the doors that write it, nowhere else: no other controller, no
 * other template, so no student screen. The compared correction (step 2.11a, `Mission/Correction/`)
 * reads both to compare a student's dossier with them. A file that
 * names one of them outside the list fails this test.
 *
 * A mission's answer key (step 2.9b) - MissionAnswerKey, its repository, AnswerKeys and AnswerKeyReading,
 * the `answer_key` of its screen - is named in the same way only by its entity, its door and the
 * Corrigé tab; elsewhere one asks AnswerKeyStatus, which says whether one is recorded and nothing of
 * what it holds.
 *
 * The compared correction's readings (step 2.11b) - DossierCorrections, MissionCorrections and what
 * they build - are called only by the teacher's correction screen; what a student receives goes
 * through StudentCorrection alone, which hands out their gaps in words, never the answer key. The electronic
 * invoicing's (step 6.3j2, EInvoicingCorrections and what it builds) is the teacher's alone too, and so is the payroll's (lot 9,
 * step 9A.12, PayrollCorrections and what it builds: the levels, trial periods, notices and indemnities the answer key
 * recorded, `getPayroll`) and the social filings' (lot 13, step 13.5, SocialFilingCorrections, `getSocialFilings`).
 *
 * The customers' answers a mission programs (lot 6, step 6.3e) - CustomerResponse, the schedule that makes them
 * due, the platform's journal of what it did with them - are read by the mission, the platform's door that
 * writes them and that journal alone - read by the mission's author on Mission › Facture électronique (step 6.3j1): a
 * student sees the statuses written, never what is still to come, nor an answer set aside.
 */
final class AnswerKeyStaysHomeTest extends TestCase
{
    /** Where the answer key may be named, relative to the project (a directory ends with a slash). */
    private const array ALLOWED = [
        'src/Entity/Document/Document.php',
        'src/Repository/Document/DocumentRepository.php',
        'src/Service/Document/Documents.php',
        'src/Service/Document/Generator/InvoiceGenerator.php',
        'src/Service/Document/Preparation/',
        'templates/document/prepare.html.twig',
        'templates/document/_slip_panel.html.twig',
        'src/Entity/Mission/MissionAnswerKey.php',
        'src/Repository/Mission/MissionAnswerKeyRepository.php',
        'src/Service/Mission/AnswerKey/',
        'src/Controller/Mission/MissionAnswerKeyController.php',
        'templates/mission/answer_key.html.twig',
        'src/Service/Mission/Correction/',
        // « Importer le corrigé depuis Sage » (step 8.8): the mission author's own door, writing into the key's dossier.
        'src/Service/Mission/Sage/SageAnswerKeyImport.php',
        // The connector's `mission_get` (step 10.16a, § 17.13.1): the mission's author reads its answer key as the Corrigé
        // tab shows it (AnswerKeySummary, behind MissionVoter::EDIT) - deliberately, and never a student's dossier.
        'src/Service/Connector/Mcp/Reading/McpMissions.php',
        'src/Service/Connector/Mcp/Tool/MissionGetTool.php',
    ];

    private const string NAMES = '/\b(getAnswerKey|keepAnswerKey|answerKey|getDuplicateOf|markDuplicateOf|duplicateOf|getGeneration|generatedFrom|MissionAnswerKey|MissionAnswerKeyRepository|AnswerKeys|AnswerKeyReading|getEInvoicing|getEInvoicingBaseline|getPayroll|getPayrollBaseline|getSocialFilings|getSocialFilingBaseline)\b|\.generation\b|\banswer_key\./';

    public function testOnlyThePreparationReadsTheAnswerKey(): void
    {
        $root = \dirname(__DIR__, 2);
        $offenders = [];
        foreach (['src', 'templates'] as $directory) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root.'/'.$directory, \FilesystemIterator::SKIP_DOTS)) as $file) {
                if (!$file instanceof \SplFileInfo || !\in_array($file->getExtension(), ['php', 'twig'], true)) {
                    continue;
                }
                $relative = substr($file->getPathname(), \strlen($root) + 1);
                if (self::allowed($relative)) {
                    continue;
                }
                $source = file_get_contents($file->getPathname());
                self::assertIsString($source);
                if (1 === preg_match(self::NAMES, $source)) {
                    $offenders[] = $relative;
                }
            }
        }
        sort($offenders);

        self::assertSame([], $offenders, 'Le corrigé d’une pièce ne se lit qu’en mode préparation.');
    }

    /** Where the correction's readings may be named: their home, and the teacher's correction screen. */
    private const array CORRECTION_ALLOWED = [
        'src/Service/Mission/Correction/',
        'src/Controller/Mission/MissionCorrectionController.php',
        // The live follow-up's « Où la classe bute » and conforming entries (maquette 6, review 2.12b): the same teacher.
        'src/Controller/Mission/MissionFollowController.php',
        // The connector's class follow-up (step 10.15, § 17.13.1): the same teacher's gaps and decided levels, for the
        // author of the distribution alone - deliberately, and nothing else of the answer key.
        'src/Service/Connector/Mcp/Reading/McpClasses.php',
    ];

    private const string CORRECTION_NAMES = '/\b(DossierCorrections|MissionCorrections|CorrectionBoard|CorrectionCopy|EntryDiff|DossierComparison|EInvoicingCorrections|EInvoicingComparator|EInvoicingComparison|PayrollCorrections|PayrollComparator|PayrollComparison|SocialFilingCorrections|SocialFilingComparator|SocialFilingComparison)\b/';

    public function testOnlyTheTeachersCorrectionScreenReadsTheComparison(): void
    {
        $root = \dirname(__DIR__, 2);
        $offenders = [];
        foreach (['src', 'templates'] as $directory) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root.'/'.$directory, \FilesystemIterator::SKIP_DOTS)) as $file) {
                if (!$file instanceof \SplFileInfo || !\in_array($file->getExtension(), ['php', 'twig'], true)) {
                    continue;
                }
                $relative = substr($file->getPathname(), \strlen($root) + 1);
                $allowed = false;
                foreach (self::CORRECTION_ALLOWED as $place) {
                    $allowed = $allowed || (str_ends_with($place, '/') ? str_starts_with($relative, $place) : $relative === $place);
                }
                $source = file_get_contents($file->getPathname());
                self::assertIsString($source);
                if (!$allowed && 1 === preg_match(self::CORRECTION_NAMES, $source)) {
                    $offenders[] = $relative;
                }
            }
        }
        sort($offenders);

        self::assertSame([], $offenders, 'Seul l’écran de correction de l’enseignant lit la comparaison ; l’étudiant passe par StudentCorrection.');
        $received = file_get_contents($root.'/src/Controller/Mission/MissionCorrectionReceivedController.php');
        self::assertIsString($received);
        self::assertStringContainsString('StudentCorrection', $received);
        self::assertSame(1, preg_match(self::CORRECTION_NAMES, 'PayrollCorrections $payroll'));
        self::assertSame(1, preg_match(self::CORRECTION_NAMES, 'PayrollComparator::compare($expected, $found)'));
        self::assertSame(1, preg_match(self::CORRECTION_NAMES, 'SocialFilingCorrections $social'));
        self::assertSame(1, preg_match(self::CORRECTION_NAMES, 'SocialFilingComparator::compare($expected, $found)'));
    }

    /** Where the programmed answers may be named: the mission (and its copy), the platform's door, its journal. */
    private const array RESPONSES_ALLOWED = [
        'src/Entity/Mission/Mission.php',
        'src/Service/Mission/MissionSheet.php',
        'src/Service/EInvoicing/Platform/CustomerResponse.php',
        'src/Service/EInvoicing/Platform/CustomerResponseSchedule.php',
        'src/Service/EInvoicing/Platform/DueResponse.php',
        'src/Service/EInvoicing/Platform/EInvoicePlatform.php',
        'src/Entity/EInvoicing/EInvoiceResponseDelivery.php',
        'src/Repository/EInvoicing/EInvoiceResponseDeliveryRepository.php',
        // Mission › Facture électronique (step 6.3j1): the mission's author sets them and reads the platform's journal.
        'src/Controller/Mission/MissionEInvoicingController.php',
        'src/Service/EInvoicing/Platform/CustomerResponseJournal.php',
        // The demonstration's corrigé (step 6.3k2): the answer key's copy has no assignment, so it replays the programmed answers itself.
        'src/Service/Mission/AnswerKey/DemoEInvoicingMissions.php',
    ];

    private const string RESPONSES_NAMES = '/\b(getCustomerResponses|respondAsCustomers|CustomerResponse|CustomerResponseSchedule|DueResponse|EInvoiceResponseDelivery|EInvoiceResponseDeliveryRepository)\b|\.customerResponses\b/';

    public function testOnlyTheMissionAndThePlatformReadTheProgrammedAnswers(): void
    {
        $root = \dirname(__DIR__, 2);
        $offenders = [];
        foreach (['src', 'templates'] as $directory) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root.'/'.$directory, \FilesystemIterator::SKIP_DOTS)) as $file) {
                if (!$file instanceof \SplFileInfo || !\in_array($file->getExtension(), ['php', 'twig'], true)) {
                    continue;
                }
                $relative = substr($file->getPathname(), \strlen($root) + 1);
                $source = file_get_contents($file->getPathname());
                self::assertIsString($source);
                if (!\in_array($relative, self::RESPONSES_ALLOWED, true) && 1 === preg_match(self::RESPONSES_NAMES, $source)) {
                    $offenders[] = $relative;
                }
            }
        }
        sort($offenders);

        self::assertSame([], $offenders, 'Les réponses programmées des clients restent dans la mission et la plateforme.');
        self::assertSame(1, preg_match(self::RESPONSES_NAMES, '{{ mission.customerResponses }}'));
        self::assertSame(1, preg_match(self::RESPONSES_NAMES, 'EInvoiceResponseDeliveryRepository $journal'));
    }

    public function testTheScannerFindsEachName(): void
    {
        foreach (['$document->getAnswerKey()', '{{ document.answerKey }}', '$d->getDuplicateOf()', '{{ document.generation.faults }}', '$d->getGeneration()', 'use App\\Entity\\Mission\\MissionAnswerKey;', 'MissionAnswerKeyRepository $keys', 'AnswerKeys $doors', '{{ answer_key.entries }}', '$key->getEInvoicing()', '$key->getPayroll()', '$key->getPayrollBaseline()', '$key->getSocialFilings()', '$key->getSocialFilingBaseline()'] as $source) {
            self::assertSame(1, preg_match(self::NAMES, $source), $source);
        }
        self::assertSame(0, preg_match(self::NAMES, '{{ document.generated ? "Lecture automatique" : "" }}'));
        self::assertSame(0, preg_match(self::NAMES, 'AnswerKeyStatus $status; {{ answer_key_mission(dossier) }}'));
    }

    private static function allowed(string $relative): bool
    {
        foreach (self::ALLOWED as $allowed) {
            if (str_ends_with($allowed, '/') ? str_starts_with($relative, $allowed) : $relative === $allowed) {
                return true;
            }
        }

        return false;
    }
}
