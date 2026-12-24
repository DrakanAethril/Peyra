<?php

declare(strict_types=1);

namespace App\Tests\Service\Mission\AnswerKey;

use App\Service\Dossier\Demo\DemoInstaller;
use App\Service\Dossier\Source\DossierCases;
use App\Service\Dossier\Source\DossierSource;
use App\Service\Mission\AnswerKey\DeliveredMissions;
use App\Service\Mission\Release\ReleaseMissionInstall;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The missions of the shipped companies (step 12.4), by the name a teacher reads: the help cites them. A key is
 * for good - production marks each mission and each task with it -, so a title or a key changed in the fixtures shows here.
 */
final class DeliveredMissionsTest extends KernelTestCase
{
    public function testEveryMissionOfEachCompanyUnderItsKeyForGood(): void
    {
        self::assertSame([
            'demo:mission' => 'Avril, de la pièce à l’écriture',
            'demo:sage' => 'Avril sur Sage',
            'demo:payroll:october' => 'Octobre : heures supplémentaires et maladie',
            'demo:payroll:hire' => 'Embauche et premier bulletin',
            'demo:payroll:dsn' => 'Déposer la DSN d’août',
            'demo:payroll:fixed-term-end' => 'Fin de CDD : signalement et attestation',
            'demo:year:tva-du-mois' => 'TVA du mois',
            'demo:year:travaux-d-inventaire-et-cloture' => 'Travaux d’inventaire et clôture',
            'demo:second-year:requetes-sql-sur-le-dossier' => 'Requêtes SQL sur le dossier',
            'demo:second-year:cout-de-revient-et-seuil-de-rentabilite' => 'Coût de revient et seuil de rentabilité',
            'demo:einvoicing:issue' => 'Émettre et suivre ses factures électroniques',
            'demo:einvoicing:receive' => 'Recevoir des factures électroniques et transmettre l’e-reporting',
            'demo:exam:e42' => 'Épreuve blanche E42 : clôture de mars',
            'demo:exam:e5' => 'Épreuve blanche E5 : analyse et prévisions 2026',
        ], $this->titles(self::getContainer()->get(DossierSource::class)));
        $cases = self::getContainer()->get(DossierCases::class);
        self::assertSame([
            'Paie d’avril : saison fiscale et arrêt maladie',
            'Départ à la retraite et embauche',
            'Signaler un arrêt de travail',
            'La TVA sur les encaissements',
            'Rentabilité par pôle et par client',
            'Émettre et suivre ses factures électroniques',
            'Recevoir des factures électroniques et transmettre l’e-reporting',
        ], array_values($this->titles($cases->find('trois-rivieres'))));
        self::assertSame([
            'Paie d’août : congés, prime de vacances et forfaits',
            'Démission d’un cadre',
            'Embauche d’une ingénieure débutante',
            'DSN de septembre : un rejet à traiter',
            'Prestations à l’étranger',
            'En-cours et marges par affaire',
            'Émettre et suivre ses factures électroniques',
            'Recevoir des factures électroniques et transmettre l’e-reporting',
        ], array_values($this->titles($cases->find('alveole'))));
        self::assertSame([
            'Paie de juillet : 39 heures, repas et 14 juillet',
            'Saisonniers et arrêt maladie : la paie de septembre',
            'Ticket Z, taxe de séjour et TVA de mars',
            'Inventaire et ratio de coût matière',
            'Facturer un séminaire à une entreprise',
            'E-reporting des tickets Z et factures reçues',
        ], array_values($this->titles($cases->find('hautes-fourmes'))));
        self::assertSame([
            'Paie de décembre : prime annuelle, pause payée et heures des fêtes',
            'Arrêt maladie et passage du niveau A au niveau B',
            'La TVA d\'un commerce à trois taux',
            'Inventaire, démarque et remise de fin d\'année',
            'Facturer un client en compte',
            'E-reporting des tickets Z et factures reçues',
        ], array_values($this->titles($cases->find('panier-des-sucs'))));
    }

    /** The file a teacher's Sage answer key is read from is the one the correction was measured on. */
    public function testTheSageAnswerOfTheDemonstrationIsTheReferenceDeposit(): void
    {
        $root = \dirname(__DIR__, 4);
        self::assertFileEquals($root.'/tests/Fixtures/Sage/sage100-vasseur-avril-juste.txt', $root.'/fixtures/demo/sage/avril.txt');
    }

    /** @return array<string, string> the titles by key, each checked: one task apiece, a template that exists */
    private function titles(?DossierSource $source): array
    {
        self::assertNotNull($source);
        $installer = self::getContainer()->get(DemoInstaller::class)->from($source);
        $titles = [];
        foreach (self::getContainer()->get(DeliveredMissions::class)->of($source) as $one) {
            self::assertArrayNotHasKey($one['key'], $titles);
            self::assertLessThanOrEqual(80, \strlen(ReleaseMissionInstall::TASK_PREFIX.$one['key']));
            self::assertNotNull($installer->titleOf($one['year']));
            $titles[$one['key']] = $one['title'];
        }

        return $titles;
    }
}
