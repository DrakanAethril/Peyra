<?php

declare(strict_types=1);

namespace App\Tests\Service\EInvoicing\Platform;

use App\Enum\EInvoicing\LifecycleStatus as S;
use App\Service\EInvoicing\Platform\CustomerResponse;
use App\Service\EInvoicing\Platform\CustomerResponseSchedule;
use App\Service\EInvoicing\Platform\DueResponse;
use PHPUnit\Framework\TestCase;

/**
 * The programmed customers' answers (step 6.3e): due so many days after the deposit, written once the
 * dossier's date reaches them, never twice; a customer's own answers replace the general ones; « the
 * first N invoices » counts in the order of deposit.
 */
final class CustomerResponseScheduleTest extends TestCase
{
    public function testAnAnswerFallsDueItsDelayAfterTheDeposit(): void
    {
        $approve = new CustomerResponse('r1', null, S::Approved, 3);
        $invoices = [self::invoice(1, 'C0017', '2026-12-02'), self::invoice(2, 'C0019', '2026-12-04')];

        self::assertSame([], self::due([$approve], $invoices, [], '2026-12-04'));
        self::assertSame([[1, 'r1', '2026-12-05']], self::due([$approve], $invoices, [], '2026-12-05'));
        self::assertSame([[1, 'r1', '2026-12-05'], [2, 'r1', '2026-12-07']], self::due([$approve], $invoices, [], '2026-12-31'));
        self::assertSame([[2, 'r1', '2026-12-07']], self::due([$approve], $invoices, [1 => ['r1']], '2026-12-31'), 'written once');
    }

    public function testADelayOfZeroAnswersTheDayOfTheDeposit(): void
    {
        self::assertSame([[1, 'r1', '2026-12-02']], self::due([new CustomerResponse('r1', null, S::TakenOver, 0)], [self::invoice(1, 'C0017', '2026-12-02')], [], '2026-12-02'));
    }

    public function testACustomersOwnAnswersReplaceTheGeneralOnes(): void
    {
        $all = new CustomerResponse('r1', null, S::Approved, 2);
        $peyrard = new CustomerResponse('r2', 'C0017', S::Refused, 1, reason: 'TX_TVA_ERR');
        $invoices = [self::invoice(1, 'C0017', '2026-12-02'), self::invoice(2, 'C0019', '2026-12-02')];

        self::assertSame([[1, 'r2', '2026-12-03'], [2, 'r1', '2026-12-04']], self::due([$all, $peyrard], $invoices, [], '2026-12-10'));
    }

    public function testTheFirstInvoicesCountInTheOrderOfDeposit(): void
    {
        $refuse = new CustomerResponse('r1', 'C0017', S::Refused, 0, 1, 'TX_TVA_ERR');
        $approve = new CustomerResponse('r2', null, S::Approved, 1, 2);
        $invoices = [self::invoice(1, 'C0017', '2026-12-02'), self::invoice(2, 'C0019', '2026-12-03'), self::invoice(3, 'C0017', '2026-12-04'), self::invoice(4, 'C0020', '2026-12-05'), self::invoice(5, 'C0021', '2026-12-06')];

        // C0017's first invoice only; the general answer reaches the first two invoices of the others (2 and 4), not 5.
        self::assertSame([[1, 'r1', '2026-12-02'], [2, 'r2', '2026-12-04'], [4, 'r2', '2026-12-06']], self::due([$refuse, $approve], $invoices, [], '2026-12-31'));
    }

    public function testAnswersComeOutByDayThenInvoiceThenTheMissionsOrder(): void
    {
        $takeOver = new CustomerResponse('r1', null, S::TakenOver, 1);
        $approve = new CustomerResponse('r2', null, S::Approved, 1);
        $invoices = [self::invoice(7, 'C0017', '2026-12-02'), self::invoice(9, 'C0019', '2026-12-01')];

        self::assertSame([[9, 'r1', '2026-12-02'], [9, 'r2', '2026-12-02'], [7, 'r1', '2026-12-03'], [7, 'r2', '2026-12-03']], self::due([$takeOver, $approve], $invoices, [], '2026-12-31'));
    }

    public function testAResponseIsABuyersStatus(): void
    {
        $this->expectException(\LogicException::class);
        new CustomerResponse('r1', null, S::Collected, 0);
    }

    public function testARefusalCarriesItsMotive(): void
    {
        $this->expectException(\LogicException::class);
        new CustomerResponse('r1', null, S::Refused, 0);
    }

    public function testAResponseReadsBackFromItsRow(): void
    {
        $response = new CustomerResponse('r1a', 'C0017', S::Refused, 2, 1, 'TX_TVA_ERR', 'Taux de 10 % attendu');

        self::assertEquals($response, CustomerResponse::fromArray($response->toArray()));
    }

    /** @return array{id: int, customer: string, depositedOn: \DateTimeImmutable} */
    private static function invoice(int $id, string $customer, string $on): array
    {
        return ['id' => $id, 'customer' => $customer, 'depositedOn' => new \DateTimeImmutable($on)];
    }

    /**
     * @param list<CustomerResponse>                                                    $responses
     * @param list<array{id: int, customer: string, depositedOn: \DateTimeImmutable}> $invoices
     * @param array<int, list<string>>                                                 $done
     *
     * @return list<array{int, string, string}>
     */
    private static function due(array $responses, array $invoices, array $done, string $on): array
    {
        return array_map(static fn (DueResponse $due): array => [$due->invoice, $due->response->key, $due->dueOn->format('Y-m-d')], CustomerResponseSchedule::due($responses, $invoices, $done, new \DateTimeImmutable($on)));
    }
}
