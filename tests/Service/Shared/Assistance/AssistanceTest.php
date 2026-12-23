<?php

declare(strict_types=1);

namespace App\Tests\Service\Shared\Assistance;

use App\Enum\Accounting\AssistanceLevel;
use App\Service\Shared\Assistance\Assistance;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What each level shows, proposes and stops (design-ux.md § 3.2, the « Assistance » column of the
 * screens built so far), level by level - read in the table, not from the code.
 */
final class AssistanceTest extends TestCase
{
    /**
     * @return iterable<string, array{AssistanceLevel, array<string, bool>}>
     */
    public static function levels(): iterable
    {
        yield 'Guidé' => [AssistanceLevel::Guided, [
            'runsControls' => true, 'blocks' => true, 'allowsPartialLettering' => false, 'proposesLettering' => true,
            'opensGuidedEntry' => true, 'refusesAccountOutsideChart' => true, 'signalsAccountOutsideChart' => true,
            'requiresHiringDeclarationFields' => true, 'refusesAgreementFaults' => true, 'signalsAgreementFaults' => false, 'explainsPortalRejections' => true, 'flagsQuantityGaps' => true,
            'calculatesPayslip' => true, 'controlsPayslip' => true, 'blocksPayslipControls' => false, 'startsPayslipEmpty' => false, 'showsStockValuation' => true, 'requiresStockGapReason' => true, 'proposesBankPointing' => true, 'proposesBankEntry' => true, 'blocksReconciliationGaps' => true, 'signalsReconciliationGaps' => true, 'proposesPaymentAllocation' => true, 'proposesPaymentSelection' => true, 'refusesDoublePayment' => true, 'signalsDoublePayment' => true, 'calculatesDepreciationPlan' => true, 'calculatesCostTables' => true, 'calculatesVatReturn' => true, 'showsVatPreparation' => true, 'blocksVatReturnOnDrafts' => true, 'showsVatReconciliation' => true, 'blocksVatReturnOnGaps' => true, 'prefillsTaxResult' => true, 'showsTaxResultChecks' => true, 'blocksTaxResultOnGaps' => true, 'calculatesCorporateTax' => true, 'feedsLiasse' => true, 'showsLiasseChecks' => true, 'blocksLiasseOnIncoherence' => true, 'explainsAnomalies' => true, 'runsClosingControls' => true, 'blocksClosingControls' => true, 'explainsClosingControls' => true, 'previewsPlatformRejections' => true, 'explainsLifecycleStatuses' => true, 'proposesPaymentStatus' => true, 'listsPaymentsToDeclare' => true, 'explainsEReportingLines' => true, 'previewsSocialAnomalies' => true, 'linksSocialCorrections' => true,
        ]];
        yield 'Contrôles bloquants' => [AssistanceLevel::Blocking, [
            'runsControls' => true, 'blocks' => true, 'allowsPartialLettering' => false, 'proposesLettering' => false,
            'opensGuidedEntry' => true, 'refusesAccountOutsideChart' => true, 'signalsAccountOutsideChart' => true,
            'requiresHiringDeclarationFields' => true, 'refusesAgreementFaults' => true, 'signalsAgreementFaults' => false, 'explainsPortalRejections' => false, 'flagsQuantityGaps' => false,
            'calculatesPayslip' => true, 'controlsPayslip' => true, 'blocksPayslipControls' => true, 'startsPayslipEmpty' => false, 'showsStockValuation' => false, 'requiresStockGapReason' => true, 'proposesBankPointing' => false, 'proposesBankEntry' => true, 'blocksReconciliationGaps' => true, 'signalsReconciliationGaps' => true, 'proposesPaymentAllocation' => false, 'proposesPaymentSelection' => false, 'refusesDoublePayment' => true, 'signalsDoublePayment' => true, 'calculatesDepreciationPlan' => true, 'calculatesCostTables' => true, 'calculatesVatReturn' => false, 'showsVatPreparation' => true, 'blocksVatReturnOnDrafts' => true, 'showsVatReconciliation' => true, 'blocksVatReturnOnGaps' => true, 'prefillsTaxResult' => false, 'showsTaxResultChecks' => true, 'blocksTaxResultOnGaps' => true, 'calculatesCorporateTax' => true, 'feedsLiasse' => true, 'showsLiasseChecks' => true, 'blocksLiasseOnIncoherence' => true, 'explainsAnomalies' => false, 'runsClosingControls' => true, 'blocksClosingControls' => true, 'explainsClosingControls' => false, 'previewsPlatformRejections' => true, 'explainsLifecycleStatuses' => false, 'proposesPaymentStatus' => true, 'listsPaymentsToDeclare' => true, 'explainsEReportingLines' => false, 'previewsSocialAnomalies' => true, 'linksSocialCorrections' => true,
        ]];
        yield 'Avertissements' => [AssistanceLevel::Warnings, [
            'runsControls' => true, 'blocks' => false, 'allowsPartialLettering' => true, 'proposesLettering' => false,
            'opensGuidedEntry' => false, 'refusesAccountOutsideChart' => false, 'signalsAccountOutsideChart' => true,
            'requiresHiringDeclarationFields' => false, 'refusesAgreementFaults' => false, 'signalsAgreementFaults' => true, 'explainsPortalRejections' => false, 'flagsQuantityGaps' => false,
            'calculatesPayslip' => true, 'controlsPayslip' => true, 'blocksPayslipControls' => false, 'startsPayslipEmpty' => false, 'showsStockValuation' => false, 'requiresStockGapReason' => false, 'proposesBankPointing' => false, 'proposesBankEntry' => false, 'blocksReconciliationGaps' => false, 'signalsReconciliationGaps' => true, 'proposesPaymentAllocation' => false, 'proposesPaymentSelection' => false, 'refusesDoublePayment' => false, 'signalsDoublePayment' => true, 'calculatesDepreciationPlan' => true, 'calculatesCostTables' => true, 'calculatesVatReturn' => false, 'showsVatPreparation' => true, 'blocksVatReturnOnDrafts' => false, 'showsVatReconciliation' => true, 'blocksVatReturnOnGaps' => false, 'prefillsTaxResult' => false, 'showsTaxResultChecks' => true, 'blocksTaxResultOnGaps' => false, 'calculatesCorporateTax' => true, 'feedsLiasse' => true, 'showsLiasseChecks' => true, 'blocksLiasseOnIncoherence' => false, 'explainsAnomalies' => false, 'runsClosingControls' => true, 'blocksClosingControls' => false, 'explainsClosingControls' => false, 'previewsPlatformRejections' => false, 'explainsLifecycleStatuses' => false, 'proposesPaymentStatus' => false, 'listsPaymentsToDeclare' => true, 'explainsEReportingLines' => false, 'previewsSocialAnomalies' => false, 'linksSocialCorrections' => true,
        ]];
        yield 'Aucun filet' => [AssistanceLevel::None, [
            'runsControls' => false, 'blocks' => false, 'allowsPartialLettering' => true, 'proposesLettering' => false,
            'opensGuidedEntry' => false, 'refusesAccountOutsideChart' => false, 'signalsAccountOutsideChart' => false,
            'requiresHiringDeclarationFields' => false, 'refusesAgreementFaults' => false, 'signalsAgreementFaults' => false, 'explainsPortalRejections' => false, 'flagsQuantityGaps' => false,
            'calculatesPayslip' => false, 'controlsPayslip' => false, 'blocksPayslipControls' => false, 'startsPayslipEmpty' => true, 'showsStockValuation' => false, 'requiresStockGapReason' => false, 'proposesBankPointing' => false, 'proposesBankEntry' => false, 'blocksReconciliationGaps' => false, 'signalsReconciliationGaps' => false, 'proposesPaymentAllocation' => false, 'proposesPaymentSelection' => false, 'refusesDoublePayment' => false, 'signalsDoublePayment' => false, 'calculatesDepreciationPlan' => false, 'calculatesCostTables' => false, 'calculatesVatReturn' => false, 'showsVatPreparation' => false, 'blocksVatReturnOnDrafts' => false, 'showsVatReconciliation' => false, 'blocksVatReturnOnGaps' => false, 'prefillsTaxResult' => false, 'showsTaxResultChecks' => false, 'blocksTaxResultOnGaps' => false, 'calculatesCorporateTax' => false, 'feedsLiasse' => false, 'showsLiasseChecks' => false, 'blocksLiasseOnIncoherence' => false, 'explainsAnomalies' => false, 'runsClosingControls' => false, 'blocksClosingControls' => false, 'explainsClosingControls' => false, 'previewsPlatformRejections' => false, 'explainsLifecycleStatuses' => false, 'proposesPaymentStatus' => false, 'listsPaymentsToDeclare' => false, 'explainsEReportingLines' => false, 'previewsSocialAnomalies' => false, 'linksSocialCorrections' => false,
        ]];
    }

    /** @param array<string, bool> $expected */
    #[DataProvider('levels')]
    public function testEachLevelDecidesWhatTheTableSays(AssistanceLevel $level, array $expected): void
    {
        $assistance = Assistance::at($level);

        self::assertSame($expected, [
            'runsControls' => $assistance->runsControls(),
            'blocks' => $assistance->blocks(),
            'allowsPartialLettering' => $assistance->allowsPartialLettering(),
            'proposesLettering' => $assistance->proposesLettering(),
            'opensGuidedEntry' => $assistance->opensGuidedEntry(false),
            'refusesAccountOutsideChart' => $assistance->refusesAccountOutsideChart(),
            'signalsAccountOutsideChart' => $assistance->signalsAccountOutsideChart(),
            'requiresHiringDeclarationFields' => $assistance->requiresHiringDeclarationFields(),
            'refusesAgreementFaults' => $assistance->refusesAgreementFaults(),
            'signalsAgreementFaults' => $assistance->signalsAgreementFaults(),
            'explainsPortalRejections' => $assistance->explainsPortalRejections(),
            'flagsQuantityGaps' => $assistance->flagsQuantityGaps(),
            'calculatesPayslip' => $assistance->calculatesPayslip(),
            'controlsPayslip' => $assistance->controlsPayslip(),
            'blocksPayslipControls' => $assistance->blocksPayslipControls(),
            'startsPayslipEmpty' => $assistance->startsPayslipEmpty(),
            'showsStockValuation' => $assistance->showsStockValuation(),
            'requiresStockGapReason' => $assistance->requiresStockGapReason(),
            'proposesBankPointing' => $assistance->proposesBankPointing(),
            'proposesBankEntry' => $assistance->proposesBankEntry(),
            'blocksReconciliationGaps' => $assistance->blocksReconciliationGaps(),
            'signalsReconciliationGaps' => $assistance->signalsReconciliationGaps(),
            'proposesPaymentAllocation' => $assistance->proposesPaymentAllocation(),
            'proposesPaymentSelection' => $assistance->proposesPaymentSelection(),
            'refusesDoublePayment' => $assistance->refusesDoublePayment(),
            'signalsDoublePayment' => $assistance->signalsDoublePayment(),
            'calculatesDepreciationPlan' => $assistance->calculatesDepreciationPlan(false),
            'calculatesCostTables' => $assistance->calculatesCostTables(false),
            'calculatesVatReturn' => $assistance->calculatesVatReturn(false),
            'showsVatPreparation' => $assistance->showsVatPreparation(false),
            'blocksVatReturnOnDrafts' => $assistance->blocksVatReturnOnDrafts(),
            'showsVatReconciliation' => $assistance->showsVatReconciliation(false),
            'blocksVatReturnOnGaps' => $assistance->blocksVatReturnOnGaps(),
            'prefillsTaxResult' => $assistance->prefillsTaxResult(),
            'showsTaxResultChecks' => $assistance->showsTaxResultChecks(false),
            'blocksTaxResultOnGaps' => $assistance->blocksTaxResultOnGaps(),
            'calculatesCorporateTax' => $assistance->calculatesCorporateTax(false),
            'feedsLiasse' => $assistance->feedsLiasse(),
            'showsLiasseChecks' => $assistance->showsLiasseChecks(false),
            'blocksLiasseOnIncoherence' => $assistance->blocksLiasseOnIncoherence(),
            'explainsAnomalies' => $assistance->explainsAnomalies(),
            'runsClosingControls' => $assistance->runsClosingControls(),
            'blocksClosingControls' => $assistance->blocksClosingControls(),
            'explainsClosingControls' => $assistance->explainsClosingControls(),
            'previewsPlatformRejections' => $assistance->previewsPlatformRejections(),
            'explainsLifecycleStatuses' => $assistance->explainsLifecycleStatuses(),
            'proposesPaymentStatus' => $assistance->proposesPaymentStatus(),
            'listsPaymentsToDeclare' => $assistance->listsPaymentsToDeclare(),
            'explainsEReportingLines' => $assistance->explainsEReportingLines(),
            'previewsSocialAnomalies' => $assistance->previewsSocialAnomalies(),
            'linksSocialCorrections' => $assistance->linksSocialCorrections(),
        ]);
        self::assertSame($level, $assistance->level);
    }

    public function testATeacherAlwaysHasTheGuidedEntry(): void
    {
        foreach (AssistanceLevel::cases() as $level) {
            self::assertTrue(Assistance::at($level)->opensGuidedEntry(true), $level->label());
            self::assertTrue(Assistance::at($level)->calculatesDepreciationPlan(true), $level->label());
            self::assertTrue(Assistance::at($level)->calculatesVatReturn(true), $level->label());
            self::assertTrue(Assistance::at($level)->calculatesCostTables(true), $level->label());
            self::assertTrue(Assistance::at($level)->calculatesCorporateTax(true), $level->label());
            self::assertTrue(Assistance::at($level)->showsLiasseChecks(true), $level->label());
            self::assertTrue(Assistance::at($level)->showsTaxResultChecks(true), $level->label());
        }
    }
}
