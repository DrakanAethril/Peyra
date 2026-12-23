<?php

declare(strict_types=1);

namespace App\Tests\Controller\Tax;

use App\Entity\ThirdParty\ThirdParty;
use App\Enum\ThirdParty\ThirdPartyKind;
use App\Repository\Accounting\AccountRepository;
use App\Service\Tax\Vat\VatPeriods;
use App\Service\Tax\Vat\VatReturns;
use App\Tests\Support\BuildsLedger;
use App\Tests\Support\SignsIn;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Services abroad and the DES (step 9C.4), on the books: January 2026 of a design office sells studies to
 * Geneva (8 500,00) and Turin (6 500,00), both without VAT, and goods to Turin (1 000,00). The CA3 reads
 * E2 = 15 000 and F2 = 1 000; the DES of January holds Turin's studies alone, 6 500,00.
 */
final class ServicesDeclarationScreenTest extends WebTestCase
{
    use BuildsLedger;
    use SignsIn;

    public function testTheCa3AndTheDesReadTheServicesAbroad(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $this->submitLogin($client, 'prof.martin');
        $dossier = $this->ledgerDossier();
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $account = static::getContainer()->get(AccountRepository::class)->findOneByNumber($dossier, '411000');
        \assert(null !== $account);
        foreach ([['C0101', 'Genève Énergie', 'CH', null, '411GENE'], ['C0102', 'Studio Tecnico Valsusa', 'IT', 'IT99900000017', '411VALS']] as [$code, $name, $country, $vat, $auxiliary]) {
            $customer = new ThirdParty($dossier, $code, ThirdPartyKind::Customer, $name);
            $customer->identify(null, $vat);
            $customer->locate('Via Fittizia 1', null, '10100', 'Ville', $country, null, null, null);
            $customer->keepOn($account, $auxiliary);
            $entityManager->persist($customer);
        }
        $entityManager->flush();
        $this->entry($dossier, 'VTE', '2026-01-15', 'FA-3', ['411000/C0101 D 8500', '706000 C 8500'], true);
        $this->entry($dossier, 'VTE', '2026-01-19', 'FA-4', ['411000/C0102 D 6500', '706000 C 6500'], true);
        $this->entry($dossier, 'VTE', '2026-01-20', 'FA-5', ['411000/C0102 D 1000', '707000 C 1000'], true);
        $this->entry($dossier, 'VTE', '2026-02-02', 'FA-6', ['411000/C0102 D 200', '706000 C 200']);

        $returns = static::getContainer()->get(VatReturns::class);
        $bench = $returns->workbench($dossier, VatPeriods::of(new \DateTimeImmutable('2026-01-01'), 1));
        self::assertSame(15000, $bench->computation->values['E2']->base);
        self::assertSame(1000, $bench->computation->values['F2']->base);
        $declarations = $returns->servicesDeclaration($dossier);
        self::assertCount(1, $declarations, 'February’s invoice is still in the brouillard.');
        self::assertSame('2026-01-01', $declarations[0]->month->format('Y-m-d'));
        self::assertSame([['Studio Tecnico Valsusa', 'IT99900000017', 650000]], array_map(static fn (array $row): array => [$row['name'], $row['vatNumber'], $row['amount']], $declarations[0]->rows));

        $client->request('GET', '/d/'.$dossier->getId().'/tax/vat/des');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', 'IT99900000017');
        self::assertSelectorTextNotContains('main', 'Genève Énergie');
        $client->request('GET', '/d/'.$dossier->getId().'/tax/vat');
        self::assertSelectorExists('a[href$="/tax/vat/des"]');
    }
}
