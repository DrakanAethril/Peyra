<?php

declare(strict_types=1);

namespace App\Tests\Controller\EInvoicing;

use App\Entity\EInvoicing\EInvoicingSettings;
use App\Entity\Identity\SchoolYear;
use App\Entity\Identity\User;
use App\Enum\Dossier\DossierKind;
use App\Enum\EInvoicing\CompanySize;
use App\Repository\Identity\SchoolYearRepository;
use App\Service\Regulatory\RegulatorySync;
use App\Tests\Support\BuildsLedger;
use App\Tests\Support\BuildsSchool;
use App\Tests\Support\SignsIn;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Pièces › Factures électroniques › Réglages through HTTP (step 6.3a), in ines.morel's own dossier: no
 * row reads the defaults (a PME entering on 01/09/2027), a later day is refused with the legal one, an
 * earlier one is saved and said to be an anticipation.
 */
final class EInvoicingSettingsScreenTest extends WebTestCase
{
    use BuildsLedger;
    use BuildsSchool;
    use SignsIn;

    public function testTheDefaultsARefusedDayAndAnAnticipation(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $this->submitLogin($client, 'prof.martin');
        $martin = $this->account($client, 'prof.martin');
        \assert($martin instanceof User);
        $this->buildYear($client, $martin, 2026, true);
        $this->signOut($client);
        $this->submitLogin($client, 'ines.morel');
        $ines = $this->account($client, 'ines.morel');
        $year = $client->getContainer()->get(SchoolYearRepository::class)->findCurrent();
        \assert($ines instanceof User && $year instanceof SchoolYear);
        $dossier = $this->savedDossier(DossierKind::Student, $ines, $year);
        $client->getContainer()->get(RegulatorySync::class)->run(new \DateTimeImmutable('2026-12-06 10:00'));
        $url = '/d/'.$dossier->getId().'/documents/einvoices/settings';

        $crawler = $client->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', '01/09/2027');
        self::assertInputValueSame('platformName', 'Plateforme agréée simulée');
        $token = (string) $crawler->filter('#einvoicing-settings input[name="_token"]')->attr('value');
        $post = ['_token' => $token, 'companySize' => 'small', 'eReportingFrom' => '', 'platformName' => 'Plateforme agréée simulée', 'platformNumber' => '0238'];

        $client->request('POST', $url, ['issuingFrom' => '2027-10-01'] + $post);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('main', 'Au plus tard le 01/09/2027');

        $client->request('POST', $url, ['issuingFrom' => '2027-01-04'] + $post);
        self::assertResponseRedirects($url, 303);
        $client->request('GET', $url);
        self::assertSelectorTextContains('main', 'Anticipation');

        $settings = $client->getContainer()->get(EntityManagerInterface::class)->getRepository(EInvoicingSettings::class)->findOneBy(['dossier' => $dossier->getId()]);
        self::assertSame([CompanySize::Small, '2027-01-04'], [$settings?->getCompanySize(), $settings?->getIssuingFrom()?->format('Y-m-d')]);
    }
}
