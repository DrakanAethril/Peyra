<?php

declare(strict_types=1);

namespace App\Service\Dossier\Build;

use App\Service\Dossier\Build\Format\BuildFormat;
use App\Service\Dossier\Build\Format\CatalogPart;

/**
 * The catalogue of `peyra-dossier/1` (conception § 17.3.8): French prompt text, one part per CatalogPart, each with its
 * example. It is the single source the connector's `format_guide`, the MCP server's instructions and the prompt
 * `creer_dossier` are drawn from (step 10.12). Its key lines - « - `chemin` (type, facultatif) : … » - are held to
 * BuildFormat both ways by a test, every refusal code has its line in « Refus », and every example is read by the
 * format's reader: a text that drifted from the reader would make the model write documents Peyra refuses.
 *
 * Everything sent to the model is French prompt text; translating it would change behaviour.
 */
final class DossierFormatCatalog
{
    /** The part's title, its text and its example, as `format_guide` hands it over. */
    public static function part(CatalogPart $part): string
    {
        return '## '.self::title($part)."\n\n".trim(self::text($part))."\n"
            ."\nExemple :\n\n```json\n".trim(self::example($part))."\n```\n";
    }

    /** Every part, in the order of CatalogPart: `format_guide` with `part: all`. */
    public static function all(): string
    {
        return implode("\n", array_map(self::part(...), CatalogPart::cases()));
    }

    public static function title(CatalogPart $part): string
    {
        return match ($part) {
            CatalogPart::Principles => 'Principes du format '.BuildFormat::current(),
            CatalogPart::Company => 'Morceau « societe »',
            CatalogPart::Opening => 'Morceau « ouverture »',
            CatalogPart::Scenario => 'Morceau « scenario »',
            CatalogPart::Operations => 'Morceau « operations »',
            CatalogPart::Payroll => 'Morceau « paie »',
            CatalogPart::Missions => 'Missions',
            CatalogPart::OperationKinds => 'Natures d’opération',
            CatalogPart::Gestures => 'Gestes du corrigé',
            CatalogPart::Computed => 'Ce que Peyra calcule',
            CatalogPart::Refusals => 'Refus',
            CatalogPart::Classes => 'Classes',
        };
    }

    /** The part's example, a JSON document. */
    public static function example(CatalogPart $part): string
    {
        return match ($part) {
            CatalogPart::Principles => self::PRINCIPLES_EXAMPLE,
            CatalogPart::Company => self::COMPANY_EXAMPLE,
            CatalogPart::Opening => self::OPENING_EXAMPLE,
            CatalogPart::Scenario => self::SCENARIO_EXAMPLE,
            CatalogPart::Operations => self::OPERATIONS_EXAMPLE,
            CatalogPart::Payroll => self::PAYROLL_EXAMPLE,
            CatalogPart::Missions => self::MISSIONS_EXAMPLE,
            CatalogPart::OperationKinds => self::OPERATION_KINDS_EXAMPLE,
            CatalogPart::Gestures => self::GESTURES_EXAMPLE,
            CatalogPart::Computed => self::COMPUTED_EXAMPLE,
            CatalogPart::Refusals => self::REFUSALS_EXAMPLE,
            CatalogPart::Classes => self::CLASSES_EXAMPLE,
        };
    }

    private static function text(CatalogPart $part): string
    {
        return match ($part) {
            CatalogPart::Principles => self::PRINCIPLES,
            CatalogPart::Company => self::COMPANY,
            CatalogPart::Opening => self::OPENING,
            CatalogPart::Scenario => self::SCENARIO,
            CatalogPart::Operations => self::OPERATIONS,
            CatalogPart::Payroll => self::PAYROLL,
            CatalogPart::Missions => self::MISSIONS,
            CatalogPart::OperationKinds => self::OPERATION_KINDS,
            CatalogPart::Gestures => self::GESTURES,
            CatalogPart::Computed => self::computed(),
            CatalogPart::Refusals => self::REFUSALS,
            CatalogPart::Classes => self::CLASSES,
        };
    }

    private static function computed(): string
    {
        $quoted = static fn (array $values): string => implode(', ', array_map(static fn (string $value): string => '`'.$value.'`', $values));

        return strtr(self::COMPUTED, [
            '{keys}' => $quoted(Format\ComputedByPeyra::KEYS),
            '{opening}' => $quoted(Format\ComputedByPeyra::OPENING_ROOTS),
            '{entry}' => $quoted(Format\ComputedByPeyra::ENTRY_ROOTS),
        ]);
    }

    private const string PRINCIPLES = <<<'MD'
        Un dossier se construit **par morceaux**, envoyés un par un, chacun un document JSON. Tu inventes les **faits**
        (la société, ses tiers, ses pièces, ses salariés, ce qui arrive chaque mois) ; **Peyra calcule tout le reste**
        (totaux, TVA, écritures, bulletins, échéances, déclarations) par les mêmes portes que les écrans. N’écris donc
        jamais un total, une TVA, un net à payer ni un solde : la partie « Ce que Peyra calcule » dit lesquels.

        Ordre des morceaux : `societe`, `ouverture`, `scenario`, puis pour chaque mois jusqu’à la date du dossier un
        morceau `operations` et, si le dossier a des salariés, un morceau `paie` qui couvre ce mois ; enfin `missions`,
        facultatif. Un morceau est refusé **entier** à sa première erreur, sans rien écrire : corrige-le et renvoie-le
        en entier.

        **Prolonger un modèle** : la construction part de la copie d’un modèle publié, à sa date ; sa société et son
        ouverture sont celles du modèle (ni `societe` ni `ouverture`). Elle attend `scenario`, avec `dossier_date`, la
        date où elle arrive dans le même exercice, puis chaque mois après la date du modèle, enfin `missions`. Ce que
        le modèle laisse à faire à sa date (brouillard, TVA d’un mois) est fait au premier mois ajouté ; un relevé
        qu’il laisse à rapprocher le reste.

        Règles d’écriture :
        - **Montants** en texte, euros, point décimal, deux décimales : `"1234.50"`. Jamais un nombre JSON (`1234.5`
          est refusé). Un montant signé admet un « - » devant : `"-12.00"`.
        - **Quantités** en texte, positives, trois décimales au plus : `"12"`, `"12.5"`. **Taux** en pourcentage, en
          texte : `"20"`, `"5.5"`, `"0"`.
        - **Dates** ISO en texte : `"2026-03-31"` ; **mois** : `"2026-03"`. **Entiers** et **booléens** en JSON :
          `30`, `true`.
        - **Comptes** : le numéro du plan comptable en texte, six à huit chiffres (`"512100"`).
        - **Codes** stables que tu choisis (tiers `C0001`, article `PAIN`, salarié `S001`, immobilisation `IM001`,
          emprunt `E01`, mission `fevrier`) : lettres, chiffres, « - », « _ » et « . », courts (dix caractères au plus
          pour la plupart, clés de mission et de tâche comprises ; un refus dit la limite). Toute opération peut porter
          une **référence** `ref`, unique dans la construction : c’est par elle qu’un règlement ou un avoir désigne
          une vente, dont Peyra donne le numéro.
        - **Clés anglaises, valeurs françaises** : libellés, énoncés et notes sont en français.
        - Une clé que le format ne connaît pas est refusée, avec la clé connue la plus proche. Une clé facultative
          s’omet : n’écris jamais `null`.
        - Tout est **fictif** : SIREN de neuf chiffres commençant par 999 et invalide au contrôle de Luhn, IBAN
          `FR00…`, NIR à clé `00`, courriels en `.example`, organismes sociaux nommés « (simulée) » ou « (fictive) ».

        Clés de tout morceau :
        - `format` (texte) : toujours `"peyra-dossier/1"`, la version courante du format.
        - `chunk` (choix) : la nature du morceau, parmi `societe`, `ouverture`, `scenario`, `operations`, `paie`,
          `missions`.
        - `notes` (texte, 2 000 caractères, facultatif) : ce que tu as supposé ou choisi, pour l’enseignant (« taux
          AT supposé à 2,1 % »). Affiché sur la page de la construction, jamais installé.

        Un morceau pèse 1 Mo au plus ; un morceau `operations` ou `paie` couvre trois mois au plus (un mois
        conseillé).
        MD;

    private const string COMPANY = <<<'MD'
        La société, sa fiche de bibliothèque, ses exercices, ses comptes ajoutés, ses journaux, ses banques, son
        analytique, ses tiers et ses articles. Le plan comptable de référence est déjà là : `chart` n’ajoute que les
        comptes propres au dossier. Ce plan garde les comptes de trois chiffres et plus, et quatre comptes de deux
        chiffres sans subdivision : `310000` et `370000` (stocks), `530000` (caisse) et `580000` (virements internes) ;
        ne les ajoute pas à `chart` (les y nommer ne fait que changer leur intitulé).

        - `company` (objet) : la société.
        - `company.denomination` (texte) : la raison sociale.
        - `company.legal_form` (choix) : `sarl`, `eurl`, `sas`, `sasu`, `sa`, `snc`, `ei` ou `association` ; une
          construction ne prend qu’une société soumise à l’IS (`ei` et `association` sont refusées).
        - `company.capital` (montant) : le capital social.
        - `company.siren` (code) : neuf chiffres, commençant par 999, invalide au contrôle de Luhn.
        - `company.nic` (code) : les cinq chiffres du siège ; Peyra compose le SIRET (SIREN + NIC).
        - `company.naf_code` (code, facultatif) : le code NAF (`"10.71C"`).
        - `company.activity` (texte) : l’activité, en une ou deux phrases.
        - `company.street` (texte) : l’adresse.
        - `company.street2` (texte, facultatif) : le complément d’adresse.
        - `company.postal_code` (code) : le code postal.
        - `company.city` (texte) : la commune.
        - `company.rcs_city` (texte, facultatif) : la ville du greffe.
        - `company.iban` (code, facultatif) : l’IBAN que portent ses factures, `FR00` suivi de 23 caractères.
        - `company.vat_regime` (choix) : `real_normal_monthly`, `real_normal_quarterly`, `real_simplified` ou
          `franchise` ; une construction refuse `real_simplified`.
        - `company.profit_tax_regime` (choix) : `is_real_normal`, `is_real_simplified`, `ir_real_normal` ou
          `ir_real_simplified` ; une construction ne prend que `is_real_normal`.
        - `library` (objet) : la fiche du dossier dans la bibliothèque.
        - `library.title` (texte) : le titre du modèle.
        - `library.description` (texte) : ce que les enseignants lisent avant de le distribuer.
        - `library.level` (choix) : `first` (première année), `second` (deuxième année) ou `both`.
        - `library.processes` (liste) : les processus du BTS CG travaillés, parmi `P1`, `P2`, `P3`, `P4`, `P5`, `P6`,
          `P7`.
        - `exercises` (liste, deux au plus) : l’exercice précédent clos et l’exercice du dossier.
        - `exercises[].code` (code) : le millésime (`"2026"`).
        - `exercises[].start` (date) : le premier jour.
        - `exercises[].end` (date) : le dernier jour.
        - `exercises[].closed` (booléen) : `true` pour l’exercice précédent.
        - `dossier_date` (date) : la date du dossier ; les opérations s’arrêtent là.
        - `chart` (liste, facultatif) : les comptes ajoutés au plan de référence.
        - `chart[].number` (compte) : le numéro.
        - `chart[].label` (texte) : l’intitulé.
        - `journals` (liste) : les journaux.
        - `journals[].code` (code) : `ACH`, `VTE`, `BQ1`…
        - `journals[].label` (texte) : l’intitulé.
        - `journals[].type` (choix) : `purchases`, `sales`, `bank`, `cash`, `general` ou `opening`.
        - `journals[].counterpart` (compte, facultatif) : le compte de trésorerie d’un journal de banque ou de
          caisse.
        - `banks` (liste) : les comptes bancaires.
        - `banks[].account` (compte) : le compte 512.
        - `banks[].journal` (code) : son journal.
        - `banks[].iban` (code, facultatif) : son IBAN, `FR00…`.
        - `banks[].overdraft` (montant, facultatif) : le découvert autorisé.
        - `analytics` (objet, facultatif) : la comptabilité analytique.
        - `analytics.axes` (liste) : les axes.
        - `analytics.axes[].code` (code) : le code de l’axe.
        - `analytics.axes[].label` (texte) : son intitulé.
        - `analytics.axes[].sections` (liste) : ses sections.
        - `analytics.axes[].sections[].code` (code) : le code de la section.
        - `analytics.axes[].sections[].label` (texte) : son intitulé.
        - `analytics.keys` (liste, facultatif) : les clés de répartition.
        - `analytics.keys[].code` (code) : le code de la clé.
        - `analytics.keys[].label` (texte) : son intitulé.
        - `analytics.keys[].spec` (texte) : la répartition, `"ATEL:60;ADM:40"`.
        - `analytics.accounts` (liste, facultatif) : les ventilations par défaut des comptes de charges.
        - `analytics.accounts[].account` (compte) : le compte ventilé.
        - `analytics.accounts[].spec` (texte, facultatif) : sa ventilation, comme une clé.
        - `analytics.accounts[].non_incorporable` (booléen, facultatif) : charge non incorporable.
        - `third_parties` (liste) : les clients, fournisseurs et autres tiers.
        - `third_parties[].code` (code) : `C0001` pour un client, `F0001` pour un fournisseur.
        - `third_parties[].kind` (choix) : `customer`, `supplier` ou `other`.
        - `third_parties[].name` (texte) : le nom.
        - `third_parties[].account` (compte, facultatif) : le collectif, `411000` ou `401000` par défaut (un
          `auxiliary` s’y range).
        - `third_parties[].auxiliary` (code, facultatif) : le compte auxiliaire.
        - `third_parties[].individual` (booléen, facultatif) : un particulier.
        - `third_parties[].siren` (code, facultatif) : son SIREN, fictif comme celui de la société.
        - `third_parties[].vat` (code, facultatif) : le numéro de TVA d’un tiers étranger seulement (`IT99999999999`) ;
          celui d’un tiers français, Peyra le calcule.
        - `third_parties[].street` (texte, facultatif) : l’adresse.
        - `third_parties[].street2` (texte, facultatif) : le complément d’adresse.
        - `third_parties[].postal_code` (code, facultatif) : le code postal.
        - `third_parties[].city` (texte, facultatif) : la commune.
        - `third_parties[].country` (code, facultatif) : le pays, code ISO à deux lettres (`IT`).
        - `third_parties[].contact` (texte, facultatif) : l’interlocuteur.
        - `third_parties[].email` (texte, facultatif) : un courriel en `.example`.
        - `third_parties[].phone` (texte, facultatif) : à omettre, sauf numéro réservé à la fiction par l’Arcep
          (`01 99 00`, `02 61 91`, `03 53 01`, `04 65 71`, `05 36 49` ou `06 39 98` suivis de quatre chiffres).
        - `third_parties[].terms` (objet, facultatif) : les conditions de paiement.
        - `third_parties[].terms.kind` (choix) : `immediate`, `net`, `net_end_of_month`, `end_of_month_net` ou
          `day_of_next_month`.
        - `third_parties[].terms.days` (entier, facultatif) : le nombre de jours, 0 à 120.
        - `third_parties[].terms.day` (entier, facultatif) : le jour du mois suivant, 1 à 31.
        - `third_parties[].method` (choix, facultatif) : le moyen de paiement, `transfer`, `cheque`, `card`,
          `direct_debit`, `cash` ou `bill`.
        - `third_parties[].note` (texte, facultatif) : une note sur la fiche.
        - `articles` (liste, facultatif) : les articles vendus ou achetés.
        - `articles[].code` (code) : le code de l’article.
        - `articles[].designation` (texte) : la désignation.
        - `articles[].unit` (texte) : l’unité (`pièce`, `kg`).
        - `articles[].price` (montant, facultatif) : le prix de vente HT.
        - `articles[].purchase_price` (montant, facultatif) : le prix d’achat HT.
        - `articles[].rate` (taux, facultatif) : le taux de TVA.
        - `articles[].account` (compte, facultatif) : le compte de produit (`701000`).
        - `articles[].stock` (booléen) : suivi en stock.
        - `articles[].method` (choix, facultatif) : la valorisation d’un article suivi, `weighted_average`,
          `periodic_average` ou `fifo`.
        - `articles[].minimum` (quantité, facultatif) : le stock minimal.
        MD;

    private const string OPENING = <<<'MD'
        Le passé du dossier, en faits : le compte de résultat de l’exercice précédent, les fiches (immobilisations,
        emprunts, stock, factures ouvertes, abonnements), la paie et la balance d’ouverture. **La balance ne porte pas
        les comptes que les fiches dérivent** (immobilisations et amortissements, stocks, collectifs des factures
        ouvertes, emprunts, résultat, dettes sociales) : Peyra les calcule, et porte la différence au compte
        d’équilibrage que tu nommes.

        - `previous_exercise` (objet) : l’exercice précédent.
        - `previous_exercise.income_statement` (liste) : son compte de résultat, une ligne par compte de charge ou de
          produit.
        - `previous_exercise.income_statement[].account` (compte) : le compte.
        - `previous_exercise.income_statement[].label` (texte, facultatif) : son libellé.
        - `previous_exercise.income_statement[].debit` (montant, facultatif) : le solde débiteur.
        - `previous_exercise.income_statement[].credit` (montant, facultatif) : le solde créditeur.
        - `previous_exercise.taxable_result` (montant signé, facultatif) : le résultat fiscal.
        - `fixed_assets` (liste, facultatif) : les immobilisations en service.
        - `fixed_assets[].code` (code) : `IM001`.
        - `fixed_assets[].label` (texte) : le libellé.
        - `fixed_assets[].account` (compte) : le compte d’immobilisation.
        - `fixed_assets[].depreciation_account` (compte, facultatif) : le compte d’amortissement, déduit sinon.
        - `fixed_assets[].acquired_on` (date) : la date d’acquisition.
        - `fixed_assets[].in_service_on` (date) : la mise en service.
        - `fixed_assets[].price` (montant) : le prix d’achat HT.
        - `fixed_assets[].incidental_costs` (montant, facultatif) : les frais accessoires.
        - `fixed_assets[].method` (choix) : `none`, `linear`, `declining` ou `units`.
        - `fixed_assets[].years` (entier, facultatif) : la durée en années.
        - `fixed_assets[].fiscal_declining` (booléen, facultatif) : dégressif fiscal.
        - `fixed_assets[].supplier` (code, facultatif) : le fournisseur.
        - `fixed_assets[].components` (liste, facultatif) : les composants.
        - `fixed_assets[].components[].label` (texte) : le libellé du composant.
        - `fixed_assets[].components[].cost` (montant) : sa valeur.
        - `fixed_assets[].components[].years` (entier) : sa durée.
        - `loans` (liste, facultatif) : les emprunts en cours ; Peyra calcule le capital restant dû.
        - `loans[].code` (code) : `E01`.
        - `loans[].label` (texte) : le libellé.
        - `loans[].account` (compte, facultatif) : le compte d’emprunt, `164000` sinon.
        - `loans[].bank` (compte) : la banque qui prélève les échéances.
        - `loans[].capital` (montant) : le capital emprunté.
        - `loans[].rate` (taux) : le taux annuel.
        - `loans[].months` (entier) : la durée en mois.
        - `loans[].mode` (choix, facultatif) : `annuity` (échéances constantes) ou `constant` (amortissement constant).
        - `loans[].released_on` (date) : le déblocage.
        - `loans[].first_due_on` (date) : la première échéance.
        - `loans[].insurance` (montant, facultatif) : l’assurance mensuelle.
        - `stock` (liste, facultatif) : le stock d’ouverture des articles suivis.
        - `stock[].article` (code) : l’article.
        - `stock[].account` (compte, facultatif) : le compte de stock, en 31, 32 ou 37 ; `310000` par défaut
          (`310000` et `370000` sont au plan de référence).
        - `stock[].quantity` (quantité) : la quantité.
        - `stock[].unit_cost` (montant) : le coût unitaire.
        - `stock[].impairment_rate` (taux, facultatif) : la dépréciation, en pourcentage de la ligne (quatre décimales
          au plus) ; Peyra la porte au 39 du compte de stock (391000 pour 310000).
        - `open_invoices` (liste, facultatif) : les factures non réglées à l’ouverture, clients et fournisseurs.
        - `open_invoices[].third_party` (code) : le tiers.
        - `open_invoices[].number` (texte) : le numéro de la facture.
        - `open_invoices[].date` (date) : sa date.
        - `open_invoices[].due` (date) : son échéance.
        - `open_invoices[].amount` (montant) : le reste dû TTC.
        - `subscriptions` (liste, facultatif) : les abonnements (loyer, crédit-bail, assurance), générés chaque mois
          par Peyra.
        - `subscriptions[].label` (texte) : le libellé.
        - `subscriptions[].supplier` (code) : le fournisseur.
        - `subscriptions[].account` (compte) : le compte de charge.
        - `subscriptions[].amount` (montant) : le montant HT de chaque appel.
        - `subscriptions[].rate` (taux) : le taux de TVA.
        - `subscriptions[].day` (entier) : le jour du mois, 1 à 31 (31 : le dernier jour).
        - `subscriptions[].first_month` (mois) : le premier mois généré.
        - `subscriptions[].occurrences` (entier) : le nombre d’appels.
        - `subscriptions[].pattern` (texte) : le numéro de pièce, avec `{AAAA}`, `{MM}`, `{N}` (`"LOY-{AAAA}-{MM}"`) ;
          chaque échéance s’écrit au brouillard avec les opérations de son mois, et un `settlement` la règle.
        - `payroll` (objet, facultatif) : les paramètres de paie, si le dossier a des salariés.
        - `payroll.agreement` (code, facultatif) : l’IDCC de la convention collective (`"3222"`), du catalogue de
          Peyra.
        - `payroll.establishment` (objet) : l’établissement.
        - `payroll.establishment.headcount` (quantité) : l’effectif moyen.
        - `payroll.establishment.work_accident_rate` (taux) : le taux d’accident du travail.
        - `payroll.establishment.mobility_rate` (taux, facultatif) : le versement mobilité, à partir de onze
          salariés.
        - `payroll.establishment.monthly_hours` (quantité) : l’horaire collectif mensuel (`"151.67"`).
        - `payroll.bodies` (liste) : les organismes sociaux, fictifs.
        - `payroll.bodies[].kind` (choix) : `urssaf`, `retirement`, `provident` ou `health`.
        - `payroll.bodies[].name` (texte) : le nom, « (simulée) » ou « (fictive) ».
        - `payroll.bodies[].reference` (texte) : la référence d’adhérent.
        - `payroll.bodies[].account` (compte, facultatif) : le sous-compte de 437.
        - `payroll.items` (liste, facultatif) : les rubriques propres au dossier, à côté du plan standard et des clauses
          de la convention (une complémentaire santé, une prime) ; chacune vérifiée comme la fiche de la rubrique.
        - `payroll.items[].code` (code) : quatre chiffres (`"2010"`), absent du plan standard ; `2052` et `2054`
          (prévoyance de branche, 1486) y sont repris pour donner la répartition du dossier.
        - `payroll.items[].label` (texte) : le libellé du bulletin.
        - `payroll.items[].kind` (choix) : `gross`, `contribution`, `not_subject` ou `deduction`.
        - `payroll.items[].order` (entier, facultatif) : le rang sur le bulletin, le code sinon.
        - `payroll.items[].subtracts` (booléen, facultatif) : la rubrique se retranche.
        - `payroll.items[].benefit_in_kind` (booléen, facultatif) : un avantage en nature.
        - `payroll.items[].base` (choix) : l’assiette : `contract_hours`, `entered_hours`, `entered_count`,
          `entered_amount`, `paid_leave_hours`, `paid_leave_pay`, `base_salary`, `gross`, `csg_base`, `monthly_ceiling`,
          `flat`, `overtime_pay`, `overtime_hours`, `provident_employer`, `benefits_in_kind`, `net_taxable`,
          `entry_exit_days`, `sick_pay`, `fixed_term_end`, `leave_compensation`, `dismissal`, `conventional_break`,
          `severance_csg`, `conventional_exempt`, `notice_pay`, `mandatory_retirement`, `severance_subject`,
          `retirement_departure`, `fixed_term_damages`, `agreement_seniority`, `holiday_bonus`, `fixed_term_gross`,
          `structural_hours`, `public_holiday_days`, `paid_break`, `extra_hours_break` ou `annual_bonus`.
        - `payroll.items[].ceiling` (choix, facultatif) : `none`, `tranche_1`, `tranche_2`, `tranches_1_2`, `four_ceilings`.
        - `payroll.items[].employee` (objet, facultatif) : la part salariale.
        - `payroll.items[].employee.source` (choix) : la source du taux : `none`, `regulatory`, `fixed`, `amount`,
          `work_accident`, `mobility`, `hourly_rate`, `hourly_rate_premium`, `entered`, `withholding_rate`,
          `general_reduction` ou `agreement`.
        - `payroll.items[].employee.key` (texte, facultatif) : la clé réglementaire d’un taux `regulatory`.
        - `payroll.items[].employee.path` (texte, facultatif) : le chemin dans cette clé.
        - `payroll.items[].employee.value` (quantité, facultatif) : le taux en % (`fixed`), le montant (`amount`) ou, pour
          la prévoyance de branche (`agreement`, clé `provident`, chemin `tranche_1` ou `tranche_2`), la part en %.
        - `payroll.items[].employer` (objet, facultatif) : la part patronale, comme `employee`.
        - `payroll.items[].employer.source` (choix) : la source du taux, comme `employee.source` : `none`, `regulatory`,
          `fixed`, `amount`, `work_accident`, `mobility`, `hourly_rate`, `hourly_rate_premium`, `entered`,
          `withholding_rate`, `general_reduction` ou `agreement`.
        - `payroll.items[].employer.key` (texte, facultatif) : la clé réglementaire.
        - `payroll.items[].employer.path` (texte, facultatif) : le chemin dans cette clé.
        - `payroll.items[].employer.value` (quantité, facultatif) : le taux, le montant ou la part ; les deux parts font 100.
        - `payroll.items[].status` (choix, facultatif) : `all`, `non_executive` ou `executive`.
        - `payroll.items[].headcount` (choix, facultatif) : la condition d’effectif : `all`, `below_11`, `from_11`,
          `below_20`, `from_20`, `below_50` ou `from_50`.
        - `payroll.items[].salary` (choix, facultatif) : `always` ou `above_ceiling`.
        - `payroll.items[].body` (choix, facultatif) : l’organisme d’une cotisation, un type de `payroll.bodies` :
          `urssaf`, `retirement`, `provident` ou `health`.
        - `payroll.items[].line` (choix, facultatif) : la ligne du bulletin d’une cotisation : `social_security_health`,
          `complementary_provident`, `complementary_health`, `work_accident`, `social_security_capped`,
          `social_security_uncapped`, `complementary_tranche_1`, `complementary_tranche_2`, `family`, `unemployment`,
          `apec`, `other_employer_contributions`, `csg_deductible`, `csg_crds_non_deductible` ou `reductions`.
        - `payroll.items[].account` (compte, facultatif) : son compte dans l’écriture de paie, celui par défaut sinon.
        - `employees` (liste, facultatif) : les salariés présents à l’ouverture, chacun de forme `salarie`.
        - `payroll_months` (liste, facultatif) : les mois de paie de l’exercice précédent, au moins décembre, chacun de
          forme `mois_de_paie` (partie « paie ») : Peyra en tire l’historique, les cumuls et les dettes sociales.
        - `opening` (objet) : la balance d’ouverture.
        - `opening.lines` (liste) : une ligne par compte **non dérivé** (capitaux, réserves, banques, TVA, dettes et
          créances diverses) ; une ligne sur un compte dérivé est refusée.
        - `opening.lines[].account` (compte) : le compte ; les en-cours et les produits (33, 34, 35) s’y donnent.
        - `opening.lines[].third_party` (code, facultatif) : le tiers, exigé sur un compte collectif (416, 419).
        - `opening.lines[].label` (texte, facultatif) : le libellé.
        - `opening.lines[].debit` (montant, facultatif) : le solde débiteur.
        - `opening.lines[].credit` (montant, facultatif) : le solde créditeur.
        - `opening.lines[].due` (date, facultatif) : l’échéance d’une créance ou d’une dette.
        - `opening.lines[].rate` (taux, facultatif) : sur un acompte (419100, 409100), le taux de la TVA déjà déclarée ;
          le solde est alors hors taxe et l’imputation reverse cette TVA. Sans taux, l’acompte s’impute sans TVA.
        - `opening.balancing_account` (compte) : le compte d’équilibrage, `110000` (ou `119000`) ou une banque du
          dossier ; Peyra y porte la différence et la dit.

        Un salarié, `salarie` (le même objet sert à `hires` du morceau « paie » et au geste `hire`) :
        - `salarie` (objet) : un salarié.
        - `salarie.number` (code) : le matricule, `S001`.
        - `salarie.last_name` (texte) : le nom.
        - `salarie.first_name` (texte) : le prénom.
        - `salarie.sex` (choix) : `M` ou `F`.
        - `salarie.birth_date` (date) : la date de naissance.
        - `salarie.birth_place` (texte, facultatif) : le lieu de naissance.
        - `salarie.nationality` (texte, facultatif) : la nationalité.
        - `salarie.nir` (code) : le NIR, quinze chiffres, clé `00`, accordé au sexe et à la naissance.
        - `salarie.street` (texte) : l’adresse.
        - `salarie.postal_code` (code) : le code postal.
        - `salarie.city` (texte) : la commune.
        - `salarie.withholding_rate` (taux) : le taux du prélèvement à la source.
        - `salarie.contract` (objet) : le contrat.
        - `salarie.contract.type` (choix) : `permanent`, `fixed_term` ou `apprenticeship`.
        - `salarie.contract.hired_on` (date) : l’embauche.
        - `salarie.contract.hire_time` (texte, facultatif) : l’heure d’embauche (`"08:00"`).
        - `salarie.contract.trial` (texte, facultatif) : la période d’essai (`"2 mois"`).
        - `salarie.contract.ends_on` (date, facultatif) : le terme d’un CDD ou d’un apprentissage.
        - `salarie.contract.initial_term` (date, facultatif) : le terme initial d’un CDD prolongé depuis, ou la fin de la
          période minimale d’un CDD sans terme précis ; il dit si l’abattement des contrats courts s’applique au taux neutre.
        - `salarie.contract.reason` (texte, facultatif) : le motif d’un CDD.
        - `salarie.contract.seasonal` (booléen, facultatif) : un CDD saisonnier, sans indemnité de fin de contrat ni
          contribution CPF des CDD ; le motif seul ne le dit pas.
        - `salarie.contract.season_months_before` (code, facultatif) : les mois entiers des contrats saisonniers précédents
          dans l’entreprise, comptés dans l’ancienneté (`"8"`).
        - `salarie.contract.diploma` (texte, facultatif) : le diplôme préparé par un apprenti.
        - `salarie.contract.training_centre` (texte, facultatif) : son CFA, fictif.
        - `salarie.terms` (liste) : les conditions datées ; la première commence à l’embauche.
        - `salarie.terms[].from` (date) : le début de ces conditions.
        - `salarie.terms[].job` (texte) : l’emploi.
        - `salarie.terms[].classification` (texte, facultatif) : la classification.
        - `salarie.terms[].level` (code, facultatif) : le niveau de la grille de la convention.
        - `salarie.terms[].modality` (texte, facultatif) : la modalité de durée du travail, quand la convention en a (1486) :
          son code dans `agreement_levels`.
        - `salarie.terms[].forfait_days` (code, facultatif) : les jours par an d’un cadre au forfait en jours (`"216"`), quand la
          convention en donne le minimum (2216) : au plus `forfaitDays` de `agreement_levels` ; temps plein, sans pause ni heures supplémentaires.
        - `salarie.terms[].status` (choix) : `non_executive` ou `executive`.
        - `salarie.terms[].time` (choix) : `full_time` ou `part_time`.
        - `salarie.terms[].hours` (quantité, facultatif) : l’horaire mensuel d’un temps partiel ; sous une
          convention dont l’horaire collectif dépasse la durée légale (1979, `"169"`), `"151.67"` pour un temps plein à 35 heures.
        - `salarie.terms[].salary` (montant) : le salaire de base mensuel brut.
        MD;

    private const string SCENARIO = <<<'MD'
        Le récit du dossier et ce qu’il vise, mois par mois. Peyra ne refuse rien sur ces cibles : il mesure les
        morceaux suivants contre elles dans le rapport de vraisemblance. `settings` dit quand et par quelle banque
        Peyra paie ce qu’il écrit lui-même (TVA, salaires, cotisations, IS).

        - `dossier_date` (date, facultatif) : pour prolonger un modèle seulement, et alors obligatoire : la date où
          il arrive, après la sienne et dans son exercice ; cibles et événements décrivent les mois ajoutés.
        - `story` (texte) : le récit, 4 000 caractères au plus.
        - `targets` (liste) : une cible par mois.
        - `targets[].month` (mois) : le mois.
        - `targets[].revenue` (montant) : le chiffre d’affaires HT visé.
        - `targets[].purchases` (montant) : les achats HT visés.
        - `targets[].payroll` (montant, facultatif) : la masse salariale brute visée.
        - `targets[].cash` (liste, facultatif) : la trésorerie de fin de mois visée, par banque.
        - `targets[].cash[].bank` (compte) : la banque.
        - `targets[].cash[].amount` (montant signé) : son solde visé.
        - `events` (liste, facultatif) : les événements datés du récit.
        - `events[].date` (date) : la date.
        - `events[].label` (texte) : ce qui arrive.
        - `expected_ratios` (liste, facultatif) : les fourchettes que tu attends.
        - `expected_ratios[].ratio` (choix) : `gross_margin_rate`, `payroll_share`, `purchases_share`,
          `customer_days`, `supplier_days` ou `stock_days`. Le taux de marque (`gross_margin_rate`) se mesure sur le
          coût d’achat des marchandises vendues : achats + stock initial - stock final. Quand le dossier porte un
          stock, déclare un inventaire (`stock_count`) dans le dernier mois construit : sans lui, Peyra ne connaît pas
          le stock final et ne compare ni ce taux ni le résultat.
        - `expected_ratios[].min` (quantité) : le bas de la fourchette.
        - `expected_ratios[].max` (quantité) : le haut.
        - `result_target` (montant signé, facultatif) : le résultat visé de l’exercice entier. Peyra le ramène aux
          mois construits (cible × mois construits / mois de l’exercice : 10 000,00 pour 3 mois d’un exercice de 12
          visant 40 000,00) et le compare au résultat provisoire, corrigé de la variation de stock.
        - `settings` (objet) : les jours de paiement.
        - `settings.vat` (objet, facultatif) : le paiement de la TVA.
        - `settings.vat.bank` (compte) : la banque.
        - `settings.vat.day` (entier) : le jour du mois.
        - `settings.salaries` (objet, facultatif) : le paiement des salaires.
        - `settings.salaries.bank` (compte) : la banque.
        - `settings.salaries.day` (entier) : le jour du mois.
        - `settings.contributions` (objet, facultatif) : le paiement des cotisations.
        - `settings.contributions.bank` (compte) : la banque.
        - `settings.contributions.day` (entier) : le jour du mois.
        - `settings.corporate_tax` (objet, facultatif) : le paiement des acomptes et du solde d’IS.
        - `settings.corporate_tax.bank` (compte) : la banque.
        - `settings.clearing_days` (entier, facultatif) : le délai de passage en banque d’un règlement, 0 à 15 jours.
        - `end_state` (objet, facultatif) : ce qui reste à faire à la date du dossier.
        - `end_state.brouillard_from` (date, facultatif) : les écritures à partir de ce jour restent au brouillard.
        - `end_state.vat_left` (liste, facultatif) : les mois de TVA laissés à faire (`"2026-03"`).
        - `end_state.unreconciled_from` (date, facultatif) : le relevé reste à rapprocher à partir de ce jour.
        MD;

    private const string OPERATIONS = <<<'MD'
        Les faits d’une période, un mois conseillé, trois au plus, contiguë à la précédente et jusqu’à la date du
        dossier au plus. Chaque opération est un objet de la partie « Natures d’opération ».

        - `period` (objet) : la période.
        - `period.from` (date) : son premier jour.
        - `period.to` (date) : son dernier jour.
        - `operations` (liste, 300 au plus) : les opérations, chacune de forme `operation`.
        MD;

    private const string PAYROLL = <<<'MD'
        La paie d’une période : les embauches, les changements de conditions, les sorties et les éléments de chaque
        mois. Peyra calcule les bulletins, les clôture et passe l’écriture de paie ; un bulletin qu’il refuserait de
        valider (SMIC, minimum conventionnel) fait refuser le morceau, sauf l’écart qu’une mission veut faire trouver
        (`intended_fault`).

        - `period` (objet) : la période, trois mois au plus.
        - `period.from` (date) : son premier jour.
        - `period.to` (date) : son dernier jour.
        - `hires` (liste, facultatif) : les embauches, chacune de forme `salarie` (partie « ouverture »).
        - `terms` (liste, facultatif) : les nouvelles conditions, chacune de forme `conditions`.
        - `exits` (liste, facultatif) : les sorties, chacune de forme `sortie`.
        - `months` (liste, trois au plus) : les mois de paie, chacun de forme `mois_de_paie`.

        Un mois de paie, `mois_de_paie` :
        - `mois_de_paie` (objet) : un mois de paie.
        - `mois_de_paie.month` (mois) : le mois.
        - `mois_de_paie.elements` (table) : la carte « Éléments du mois » de chaque bulletin, par matricule
          (`{"S001": {…}, "S002": {}}`) ; une carte vide pour un mois sans variable.
        - `mois_de_paie.propose` (liste, facultatif) : les matricules dont on propose le maintien de salaire.

        Une carte d’éléments, `carte` :
        - `carte` (objet) : les éléments d’un bulletin.
        - `carte.quantity` (table, facultatif) : les quantités par rubrique du plan de paie (`{"1100": "4"}` : quatre
          heures supplémentaires à 25 %, `1101` les heures à 10 % de la convention 787 ; `{"3000": "2"}` : deux
          indemnités de repas).
        - `carte.amount` (table, facultatif) : les montants par rubrique, signés.
        - `carte.rate` (table, facultatif) : les taux par rubrique.
        - `carte.paid_leave` (objet, facultatif) : les congés payés pris.
        - `carte.paid_leave.hours` (quantité) : les heures.
        - `carte.paid_leave.days_taken` (quantité) : les jours pris.
        - `carte.paid_leave.days_acquired` (quantité) : les jours acquis.
        - `carte.paid_leave.reference_gross` (montant) : le brut de référence.
        - `carte.compensatory_leave` (objet, facultatif) : le repos compensateur pris.
        - `carte.compensatory_leave.hours` (quantité) : les heures.
        - `carte.compensatory_leave.days_taken` (quantité) : les jours pris.
        - `carte.compensatory_leave.days_acquired` (quantité) : les jours acquis.
        - `carte.compensatory_leave.reference_gross` (montant) : le brut de référence.
        - `carte.severance` (objet, facultatif) : l’indemnité de rupture.
        - `carte.severance.reference_salary` (montant) : le salaire de référence.
        - `carte.severance.conventional_reference` (montant, facultatif) : le salaire de référence de la convention, quand elle a le sien (IDCC 1486).
        - `carte.severance.agreed` (montant, facultatif) : le montant convenu.
        - `carte.severance.previous_year_gross` (montant, facultatif) : le brut des douze derniers mois.
        - `carte.unpaid_days` (quantité, facultatif) : les jours d’absence non payés.
        - `carte.sick_leave` (objet, facultatif) : un arrêt maladie.
        - `carte.sick_leave.from` (date) : son premier jour.
        - `carte.sick_leave.to` (date) : son dernier jour.
        - `carte.sick_leave.nature` (choix, facultatif) : ce dont vient l’arrêt, `illness` (par défaut), `hospitalisation` ou
          `work_accident` ; la carence de la convention en dépend.
        - `carte.public_holidays` (table, facultatif) : sous une convention qui garantit des jours fériés (IDCC 1979), ce que
          fut chaque jour férié du mois quand il n’a pas été chômé en semaine ni de repos le week-end : `off` (chômé, payé),
          `rest` (jour de repos), `worked` (travaillé, sans compensation due), `worked_paid` ou `rest_paid` (une journée
          payée en plus), `worked_rest` ou `rest_rest` (compensé par un repos) ; `{"2026-07-14": "worked_paid"}`. Les
          compensations demandent l’ancienneté de la convention, sauf le 1er mai et un apprenti mineur (`worked_paid`).
        - `carte.removed` (liste, facultatif) : les rubriques retirées de ce bulletin.
        - `carte.intended_fault` (code, facultatif) : la clé de la mission qui fera trouver l’écart de ce bulletin.

        De nouvelles conditions, `conditions` (le même objet sert au geste `terms`) :
        - `conditions` (objet) : de nouvelles conditions.
        - `conditions.number` (code) : le matricule.
        - `conditions.from` (date) : leur début.
        - `conditions.salary` (montant) : le nouveau salaire de base.
        - `conditions.level` (code, facultatif) : le nouveau niveau de la grille.

        Une sortie, `sortie` (le même objet sert au geste `exit`) :
        - `sortie` (objet) : une fin de contrat.
        - `sortie.number` (code) : le matricule.
        - `sortie.reason` (choix) : `resignation`, `personal_dismissal`, `economic_dismissal`,
          `conventional_termination`, `retirement`, `mandatory_retirement`, `fixed_term_end`, `apprenticeship_end`,
          `early_termination` ou `trial_period`.
        - `sortie.notified_on` (date, facultatif) : la notification.
        - `sortie.exit_on` (date) : le dernier jour.
        - `sortie.ground` (choix, facultatif) : la qualification d’un licenciement ou d’une rupture anticipée,
          `serious_misconduct`, `gross_misconduct` ou `employer_initiative`.
        - `sortie.notice_waived_from` (date, facultatif) : la dispense de préavis à partir de ce jour.
        - `sortie.pension_entitled` (booléen, facultatif) : droits à la retraite ouverts.
        MD;

    private const string MISSIONS = <<<'MD'
        Une mission est ce qu’un étudiant reçoit : un énoncé, des tâches, des pièces à traiter, et son **corrigé,
        qui n’est jamais écrit mais joué** (`answer`, des gestes de la partie « Gestes du corrigé »). La même forme sert
        dans un morceau `missions`, à la fin d’une construction, et **hors d’une construction**, pour ajouter une
        mission à un modèle existant (`mission_create` prend un élément de `missions`). Un énoncé ne recopie jamais
        un montant que Peyra calcule. Hors d’une construction, la mission se vérifie contre le modèle tel qu’il est (sa
        date, son plan, ses tiers, sa paie, ses emprunts), sa clé est unique parmi les missions au format du modèle, ses
        refus pointent `mission` (`mission.pieces[0].date`), et le marqueur `vente`, qui lit les `ref` d’une
        construction, n’y sert pas.

        - `missions` (liste, douze au plus) : les missions, chacune de forme `mission`.
        - `mission` (objet) : une mission.
        - `mission.key` (code) : sa clé, unique dans le modèle (`fevrier`).
        - `mission.title` (texte) : son titre.
        - `mission.statement` (texte) : l’énoncé, 4 000 caractères au plus.
        - `mission.date` (date) : la date du dossier où elle se joue.
        - `mission.due_days` (entier) : le délai de remise en jours, 1 à 60.
        - `mission.level` (choix) : l’aide de saisie, `guided`, `blocking`, `warnings` ou `none`.
        - `mission.behaviour` (choix) : ce que Peyra fait d’une pièce, `propose` (propose l’écriture), `let_enter`
          (laisse saisir) ou `post` (passe l’écriture).
        - `mission.modules` (liste) : les modules ouverts, parmi `documents`, `sales`, `purchases`, `accounting`,
          `bank`, `closing`, `tax`, `payroll`, `steering`.
        - `mission.activities` (liste) : les activités du référentiel du BTS CG travaillées (`A1.2`).
        - `mission.tasks` (liste) : les tâches.
        - `mission.tasks[].key` (code) : la clé de la tâche, unique dans la mission.
        - `mission.tasks[].title` (texte) : son titre.
        - `mission.tasks[].instruction` (texte) : la consigne.
        - `mission.tasks[].check` (choix) : comment elle se corrige, `declared` (l’étudiant la déclare faite),
          `pieces` (pièces traitées), `drafts` (brouillard), `statements` (états), `query` (requête SQL).
        - `mission.pieces` (liste, facultatif) : les factures d’achat de la mission, datées après la date du modèle.
        - `mission.pieces[].supplier` (code) : le fournisseur.
        - `mission.pieces[].number` (texte) : le numéro de la facture.
        - `mission.pieces[].date` (date) : sa date.
        - `mission.pieces[].due` (date, facultatif) : son échéance.
        - `mission.pieces[].order` (texte, facultatif) : la référence de commande.
        - `mission.pieces[].lines` (liste, six au plus) : les lignes.
        - `mission.pieces[].lines[].designation` (texte) : la désignation.
        - `mission.pieces[].lines[].unit` (texte, facultatif) : l’unité.
        - `mission.pieces[].lines[].quantity` (quantité) : la quantité.
        - `mission.pieces[].lines[].price` (montant signé) : le prix unitaire HT ; négatif pour une remise.
        - `mission.pieces[].lines[].rate` (taux) : le taux de TVA.
        - `mission.pieces[].errors` (liste, facultatif) : les erreurs glissées dans la lecture ou la proposition.
        - `mission.pieces[].errors[].target` (texte) : la cible (`line.0.account`, `vat.0.rate`).
        - `mission.pieces[].errors[].place` (choix) : `reading`, `proposal` ou `both`.
        - `mission.pieces[].errors[].wrong` (texte) : la valeur fausse.
        - `mission.pieces[].faults` (liste, facultatif) : `duplicate` pour une pièce arrivée deux fois.
        - `mission.setup` (liste, facultatif) : les gestes joués avant de donner la mission, pour que les livres en
          soient là où l’énoncé le dit.
        - `mission.answer` (liste) : les gestes du corrigé.
        MD;

    private const string OPERATION_KINDS = <<<'MD'
        Catalogue fermé. Toute opération porte `kind`, `date` et, au besoin, `ref`, puis les faits de sa nature.
        Aucun total, aucune TVA, aucun montant de règlement complet : Peyra les calcule. Ne sont pas des opérations,
        parce que Peyra les écrit lui-même : la TVA du mois, les salaires et cotisations, les échéances d’emprunt,
        les abonnements, les acomptes et le solde d’IS.

        - `operation` (objet) : une opération.
        - `operation.kind` (choix) : sa nature, `purchase`, `purchase_credit`, `asset`, `sale`, `sale_credit`,
          `cash_sales`, `settlement`, `advance`, `bank`, `transfer`, `asset_disposal`, `loan`, `capital`,
          `allocation`, `dividends_paid`, `bad_debt`, `tax_notice`, `stock_count` ou `entry`.
        - `operation.date` (date) : sa date, dans la période du morceau.
        - `operation.ref` (code, facultatif) : sa référence, unique dans la construction.

        Une facture d’achat :
        - `purchase` (objet) : une facture d’achat, dont Peyra fait la pièce et l’écriture.
        - `purchase.supplier` (code) : le fournisseur.
        - `purchase.number` (texte) : le numéro du fournisseur.
        - `purchase.due` (date, facultatif) : l’échéance, sinon les conditions du tiers.
        - `purchase.order` (texte, facultatif) : la référence de commande.
        - `purchase.vat_category` (choix, facultatif) : `intracommunity`, `reverse_charge` ou `import`.
        - `purchase.lines` (liste) : les lignes.
        - `purchase.lines[].designation` (texte, facultatif) : la désignation, sinon celle de l’article.
        - `purchase.lines[].article` (code, facultatif) : l’article acheté.
        - `purchase.lines[].account` (compte) : le compte de charge, article acheté ou non.
        - `purchase.lines[].unit` (texte, facultatif) : l’unité.
        - `purchase.lines[].quantity` (quantité) : la quantité.
        - `purchase.lines[].price` (montant signé) : le prix unitaire HT ; négatif pour une remise.
        - `purchase.lines[].rate` (taux) : le taux de TVA.
        - `purchase.paper` (booléen, facultatif) : imprimer la pièce à l’allure du fournisseur.

        Un avoir reçu, les mêmes clés et la facture qu’il crédite :
        - `purchase_credit` (objet) : un avoir fournisseur.
        - `purchase_credit.supplier` (code) : le fournisseur.
        - `purchase_credit.number` (texte) : le numéro de l’avoir.
        - `purchase_credit.due` (date, facultatif) : l’échéance.
        - `purchase_credit.order` (texte, facultatif) : la référence de commande.
        - `purchase_credit.vat_category` (choix, facultatif) : `intracommunity`, `reverse_charge` ou `import`.
        - `purchase_credit.lines` (liste) : les lignes créditées.
        - `purchase_credit.lines[].designation` (texte, facultatif) : la désignation.
        - `purchase_credit.lines[].article` (code, facultatif) : l’article.
        - `purchase_credit.lines[].account` (compte) : le compte de charge.
        - `purchase_credit.lines[].unit` (texte, facultatif) : l’unité.
        - `purchase_credit.lines[].quantity` (quantité) : la quantité.
        - `purchase_credit.lines[].price` (montant signé) : le prix unitaire HT.
        - `purchase_credit.lines[].rate` (taux) : le taux de TVA.
        - `purchase_credit.paper` (booléen, facultatif) : imprimer la pièce.
        - `purchase_credit.credits` (texte) : le numéro de la facture créditée.

        L’achat d’une immobilisation, les clés de `purchase` et sa fiche :
        - `asset` (objet) : une facture d’immobilisation.
        - `asset.supplier` (code) : le fournisseur.
        - `asset.number` (texte) : le numéro.
        - `asset.due` (date, facultatif) : l’échéance.
        - `asset.order` (texte, facultatif) : la référence de commande.
        - `asset.vat_category` (choix, facultatif) : `intracommunity`, `reverse_charge` ou `import`, toujours refusée
          (`vat.category`) : une immobilisation construite s’achète avec sa TVA déductible.
        - `asset.lines` (liste) : les lignes.
        - `asset.lines[].designation` (texte, facultatif) : la désignation.
        - `asset.lines[].article` (code, facultatif) : l’article.
        - `asset.lines[].account` (compte) : le compte d’immobilisation, celui de la fiche (`asset.asset.account`).
        - `asset.lines[].unit` (texte, facultatif) : l’unité.
        - `asset.lines[].quantity` (quantité) : la quantité.
        - `asset.lines[].price` (montant signé) : le prix unitaire HT.
        - `asset.lines[].rate` (taux) : le taux de TVA.
        - `asset.paper` (booléen, facultatif) : imprimer la pièce.
        - `asset.asset` (objet) : la fiche de l’immobilisation ; Peyra calcule son plan.
        - `asset.asset.code` (code) : `IM002`.
        - `asset.asset.label` (texte) : le libellé.
        - `asset.asset.account` (compte) : le compte d’immobilisation.
        - `asset.asset.depreciation_account` (compte, facultatif) : le compte d’amortissement.
        - `asset.asset.in_service_on` (date) : la mise en service.
        - `asset.asset.method` (choix) : `none`, `linear`, `declining` ou `units`.
        - `asset.asset.years` (entier, facultatif) : la durée en années.
        - `asset.asset.fiscal_declining` (booléen, facultatif) : dégressif fiscal.
        - `asset.asset.components` (liste, facultatif) : les composants.
        - `asset.asset.components[].label` (texte) : le libellé.
        - `asset.asset.components[].cost` (montant) : la valeur.
        - `asset.asset.components[].years` (entier) : la durée.

        Une vente, numérotée par Peyra :
        - `sale` (objet) : une facture de vente ; donne-lui une `ref` pour la régler ou l’avoir plus tard.
        - `sale.customer` (code) : le client.
        - `sale.reference` (texte, facultatif) : la référence du client (bon de commande).
        - `sale.lines` (liste) : les lignes.
        - `sale.lines[].article` (code) : l’article vendu.
        - `sale.lines[].quantity` (quantité) : la quantité.
        - `sale.lines[].price` (montant, facultatif) : le prix unitaire HT, sinon celui de l’article.
        - `sale.lines[].discount` (taux, facultatif) : la remise en %.
        - `sale.lines[].rate` (taux, facultatif) : le taux de TVA, quand l’article en admet deux.
        - `sale.paper` (booléen, facultatif) : produire le PDF de la facture.
        - `sale_credit` (objet) : un avoir de vente.
        - `sale_credit.customer` (code) : le client.
        - `sale_credit.credits` (code) : la `ref` de la vente créditée.
        - `sale_credit.lines` (liste) : les lignes créditées.
        - `sale_credit.lines[].article` (code) : l’article.
        - `sale_credit.lines[].quantity` (quantité) : la quantité.
        - `sale_credit.lines[].price` (montant, facultatif) : le prix unitaire HT.
        - `sale_credit.lines[].discount` (taux, facultatif) : la remise en %.
        - `sale_credit.lines[].rate` (taux, facultatif) : le taux de TVA.
        - `sale_credit.paper` (booléen, facultatif) : produire le PDF de l’avoir.
        - `cash_sales` (objet) : les ventes de caisse d’un jour (le ticket Z) ; Peyra calcule HT et TVA par taux.
        - `cash_sales.method` (choix) : `cash` (la première caisse) ou `card` (la première banque).
        - `cash_sales.account` (compte) : le compte de produit.
        - `cash_sales.takings` (liste) : les recettes par taux.
        - `cash_sales.takings[].rate` (taux) : le taux de TVA.
        - `cash_sales.takings[].amount` (montant) : la recette **TTC** à ce taux.

        Trésorerie :
        - `settlement` (objet) : un règlement reçu ou versé ; Peyra calcule le montant, l’imputation des acomptes,
          l’escompte, le lettrage et la ligne du relevé.
        - `settlement.third_party` (code) : le tiers.
        - `settlement.invoices` (liste) : les factures réglées : numéros d’achat, `ref` de vente, factures ouvertes,
          échéances d’abonnement (`"LOY-2026-01"`, générées avant les opérations du mois).
        - `settlement.advances` (booléen, facultatif) : `true` impute d’abord les acomptes du tiers (419100, 409100),
          jusqu’à ce qui reste dû ; sans `bank`, le règlement n’est que cette imputation.
        - `settlement.bank` (compte, facultatif) : la banque ou la caisse ; seule une imputation s’en passe.
        - `settlement.method` (choix, facultatif) : `transfer`, `cheque`, `card`, `direct_debit`, `cash` ou `bill`,
          avec `bank`.
        - `settlement.amount` (montant, facultatif) : **seulement** pour un règlement partiel.
        - `settlement.discount` (taux, facultatif) : l’escompte en %, sur une facture de la construction à un seul
          taux, réglée en une fois.
        - `settlement.cleared_on` (date, facultatif) : le passage en banque.
        - `advance` (objet) : un acompte reçu (419100) ou versé (409100) ; Peyra calcule sa TVA, exigible à
          l’encaissement pour une livraison de biens comme pour une prestation.
        - `advance.third_party` (code) : le tiers.
        - `advance.amount` (montant) : le montant TTC.
        - `advance.bank` (compte) : la banque.
        - `advance.nature` (choix) : `goods` ou `services`.
        - `advance.rate` (taux, facultatif) : le taux de TVA de l’opération, le taux normal sinon.
        - `bank` (objet) : une ligne du relevé sans pièce (frais, agios, intérêts).
        - `bank.bank` (compte) : la banque.
        - `bank.label` (texte) : le libellé du relevé.
        - `bank.account` (compte) : la contrepartie (`627000`, `661600`, `768000`).
        - `bank.amount` (montant signé) : vu du relevé, positif pour un encaissement, négatif pour un décaissement.
        - `bank.rate` (taux, facultatif) : le taux de TVA, s’il y en a.
        - `bank.booked` (booléen, facultatif) : `false` laisse la ligne au relevé seulement, à saisir par l’étudiant ;
          elle tombe le jour de `end_state.unreconciled_from` ou après.
        - `transfer` (objet) : un virement interne, par 580.
        - `transfer.from` (compte) : la banque ou caisse débitée.
        - `transfer.to` (compte) : la banque ou caisse créditée.
        - `transfer.amount` (montant) : le montant.

        Immobilisations, financement, résultat :
        - `asset_disposal` (objet) : une cession ; Peyra calcule TVA, VNC et résultat.
        - `asset_disposal.asset` (code) : l’immobilisation.
        - `asset_disposal.price` (montant) : le prix HT.
        - `asset_disposal.buyer` (code, facultatif) : l’acheteur.
        - `loan` (objet) : un emprunt débloqué à la date de l’opération ; Peyra écrit le déblocage, calcule le tableau
          et chaque échéance.
        - `loan.code` (code) : `E02`.
        - `loan.label` (texte) : le libellé.
        - `loan.account` (compte, facultatif) : le compte d’emprunt.
        - `loan.bank` (compte) : la banque.
        - `loan.capital` (montant) : le capital.
        - `loan.rate` (taux) : le taux annuel.
        - `loan.months` (entier) : la durée en mois.
        - `loan.mode` (choix, facultatif) : `annuity` ou `constant`.
        - `loan.first_due_on` (date) : la première échéance.
        - `loan.insurance` (montant, facultatif) : l’assurance mensuelle.
        - `capital` (objet) : une augmentation de capital, par les modèles CAPSOUS, CAPLIBN et CAPVERS.
        - `capital.amount` (montant) : le montant souscrit.
        - `capital.paid_up` (montant, facultatif) : la part libérée, tout sinon.
        - `capital.bank` (compte) : la banque.
        - `allocation` (objet) : l’affectation du résultat de l’exercice précédent par l’assemblée, une fois, par le
          modèle AFFRES (une perte : AFFPERTE, au report à nouveau).
        - `allocation.dividends` (montant, facultatif) : les dividendes.
        - `allocation.legal_reserve` (montant, facultatif) : la réserve légale.
        - `allocation.other_reserves` (montant, facultatif) : les autres réserves.
        - `allocation.retained_earnings` (montant signé, facultatif) : le report à nouveau ; le reste du résultat
          sinon.
        - `dividends_paid` (objet) : le versement des dividendes ; **refusé** tant que Peyra ne calcule pas les
          prélèvements à la source (`accounting.not_computed`).
        - `dividends_paid.bank` (compte) : la banque.
        - `bad_debt` (objet) : une créance irrécouvrable ; Peyra calcule HT et TVA reversée.
        - `bad_debt.invoice` (texte) : la `ref` de la vente ou le numéro de la facture ouverte.
        - `bad_debt.rate` (taux, facultatif) : le taux de TVA d’une facture ouverte de l’ouverture.
        - `tax_notice` (objet) : un avis d’impôt (CFE, taxe foncière), et son paiement à l’échéance.
        - `tax_notice.tax` (choix) : `cfe`, `property_tax` ou `other`.
        - `tax_notice.label` (texte) : le libellé.
        - `tax_notice.due` (date) : l’échéance, le jour du paiement.
        - `tax_notice.amount` (montant) : le montant de l’avis.
        - `tax_notice.bank` (compte) : la banque qui paie.
        - `stock_count` (objet) : un inventaire physique du dépôt principal ; Peyra calcule les écarts.
        - `stock_count.counts` (liste) : les quantités comptées.
        - `stock_count.counts[].article` (code) : un article suivi en stock.
        - `stock_count.counts[].quantity` (quantité) : la quantité comptée.
        - `entry` (objet) : une écriture diverse, pour ce qu’aucune autre nature ne fait ; écrite telle quelle,
          équilibrée, refusée sur un compte que Peyra calcule.
        - `entry.journal` (code) : le journal.
        - `entry.document` (texte) : la pièce.
        - `entry.label` (texte) : le libellé.
        - `entry.lines` (liste) : les lignes.
        - `entry.lines[].account` (compte) : le compte.
        - `entry.lines[].third_party` (code, facultatif) : le tiers.
        - `entry.lines[].label` (texte, facultatif) : le libellé de la ligne.
        - `entry.lines[].debit` (montant, facultatif) : le débit.
        - `entry.lines[].credit` (montant, facultatif) : le crédit.
        MD;

    private const string GESTURES = <<<'MD'
        Le corrigé d’une mission n’est jamais écrit : Peyra **joue ses gestes** par les portes des écrans, dans une
        copie, et en garde le résultat. `setup` suit le même catalogue fermé. Un geste est un objet qui porte
        `gesture`, puis ses données.

        - `geste` (objet) : un geste.
        - `geste.gesture` (choix) : `process_pieces`, `vat`, `dotations`, `inventory`, `corporate_tax`, `validate`,
          `close`, `hire`, `terms`, `exit`, `payroll_month`, `cost_study` ou `queries`.
        - `process_pieces` (objet) : traiter chaque pièce de la mission.
        - `process_pieces.pieces` (liste) : les pièces de la mission, dans l’ordre (un doublon : deux lignes).
        - `process_pieces.pieces[].supplier` (code) : le fournisseur.
        - `process_pieces.pieces[].number` (texte) : le numéro.
        - `process_pieces.pieces[].accounts` (liste, facultatif) : le bon compte de chaque ligne de l’écriture
          proposée, dans son ordre - pas des lignes de la facture : l’écriture réunit les lignes d’un même compte de
          charge, puis porte la TVA et le tiers ; `["607000"]` corrige la seule ligne de charge, une ligne de TVA ou
          de tiers ne prend qu’un compte de sa famille. Une erreur glissée dans la lecture (`reading`) se corrige
          d’elle-même.
        - `process_pieces.pieces[].set_aside` (booléen, facultatif) : écarter la pièce (doublon).
        - `vat` (objet) : préparer la CA3 du mois de la date de la mission et passer sa liquidation ; aucune donnée.
          Pour la TVA de mars, la mission est datée du 31 mars. Comme l’écran, le geste est refusé tant qu’une
          écriture du mois reste au brouillard (celles de `end_state`, de `setup`, des gestes d’avant) : fais
          précéder `vat` de `validate`, ou place `vat` avant les gestes qui écrivent dans le mois.
        - `dotations` (objet) : passer les dotations de l’exercice ; aucune donnée.
        - `inventory` (objet) : passer les travaux d’inventaire.
        - `inventory.accruals` (liste, facultatif) : les régularisations.
        - `inventory.accruals[].nature` (choix) : `cca`, `pca`, `fnp`, `fae`, `aar`, `aae` ou `cap`.
        - `inventory.accruals[].label` (texte) : le libellé.
        - `inventory.accruals[].account` (compte) : le compte de gestion.
        - `inventory.accruals[].amount` (montant) : le montant HT.
        - `inventory.accruals[].vat` (montant, facultatif) : la TVA d’une facture à recevoir ou à établir.
        - `inventory.accruals[].from` (date, facultatif) : le début de la période couverte.
        - `inventory.accruals[].to` (date, facultatif) : sa fin.
        - `inventory.accruals[].third_party` (code, facultatif) : le tiers.
        - `inventory.accruals[].counterpart` (compte, facultatif) : la contrepartie, si elle n’est pas la règle.
        - `inventory.stocks` (liste, facultatif) : les stocks finaux.
        - `inventory.stocks[].account` (compte) : le compte de stock.
        - `inventory.stocks[].final` (montant) : le stock final.
        - `inventory.stocks[].impairment` (montant, facultatif) : la dépréciation.
        - `inventory.receivables` (liste, facultatif) : les créances douteuses ou perdues.
        - `inventory.receivables[].third_party` (code) : le client.
        - `inventory.receivables[].status` (choix) : `doubtful` ou `lost`.
        - `inventory.receivables[].amount` (montant) : la créance TTC.
        - `inventory.receivables[].rate` (taux) : le taux de TVA.
        - `inventory.receivables[].loss` (taux) : la perte probable en %.
        - `corporate_tax` (objet) : calculer et passer l’IS ; aucune donnée.
        - `validate` (objet) : valider le brouillard ; aucune donnée.
        - `close` (objet) : clôturer l’exercice, en dernier ; aucune donnée.
        - `hire` (objet) : embaucher, de forme `salarie` (partie « ouverture »).
        - `terms` (objet) : de nouvelles conditions, de forme `conditions` (partie « paie »).
        - `exit` (objet) : une sortie, de forme `sortie` (partie « paie »).
        - `payroll_month` (objet) : établir, valider et clôturer un mois de paie.
        - `payroll_month.month` (mois) : le mois.
        - `payroll_month.elements` (table) : les cartes d’éléments par matricule, de forme `carte`.
        - `payroll_month.propose` (liste, facultatif) : les matricules dont on propose le maintien de salaire.
        - `payroll_month.post` (booléen, facultatif) : `false` sous « Laisser saisir » : l’écriture de paie se saisit à
          la main.
        - `cost_study` (objet) : l’étude de coûts du corrigé.
        - `cost_study.label` (texte) : son intitulé.
        - `cost_study.axis` (code) : l’axe analytique.
        - `cost_study.start` (date) : le début de la période.
        - `cost_study.end` (date) : sa fin.
        - `cost_study.direct_accounts` (texte, facultatif) : les comptes de charges directes (`"601;602"`).
        - `cost_study.labour_rate` (montant) : le coût horaire de la main-d’œuvre directe.
        - `cost_study.centres` (liste) : les centres d’analyse.
        - `cost_study.centres[].section` (code) : la section.
        - `cost_study.centres[].role` (choix) : `auxiliary`, `supply`, `production` ou `distribution`.
        - `cost_study.centres[].key` (texte, facultatif) : la répartition secondaire d’un centre auxiliaire.
        - `cost_study.centres[].unit` (texte, facultatif) : l’unité d’œuvre.
        - `cost_study.centres[].quantity` (quantité, facultatif) : le nombre d’unités d’œuvre.
        - `cost_study.centres[].variable` (taux, facultatif) : la part variable, pour l’imputation rationnelle.
        - `cost_study.centres[].normal` (quantité, facultatif) : l’activité normale.
        - `cost_study.products` (liste) : les produits.
        - `cost_study.products[].article` (code) : l’article.
        - `cost_study.products[].produced` (quantité) : la quantité produite.
        - `cost_study.products[].sold` (quantité) : la quantité vendue.
        - `cost_study.products[].price` (montant) : le prix de vente unitaire HT.
        - `cost_study.products[].hours` (quantité, facultatif) : les heures de main-d’œuvre directe.
        - `cost_study.products[].specific` (montant, facultatif) : les charges spécifiques.
        - `cost_study.products[].units` (texte, facultatif) : les unités d’œuvre consommées par centre (`"ATEL:120"`).
        - `cost_study.products[].materials` (texte, facultatif) : les matières consommées (`"MP001:40"`).
        - `queries` (objet) : la requête SQL de chaque tâche `query`.
        - `queries.queries` (table) : le SQL par clé de tâche, sur le schéma pédagogique du dossier.
        MD;

    private const string COMPUTED = <<<'MD'
        Peyra calcule, et tu n’écris donc jamais : les totaux HT, TVA et TTC de chaque pièce, le numéro des ventes et
        des avoirs, le montant d’un règlement complet, le SIRET et le numéro de TVA d’une société française, les
        amortissements et la valeur nette comptable, le capital restant dû et les intérêts d’un emprunt, la valeur
        du stock, les bulletins (brut, cotisations, net), les soldes, le résultat et l’IS. Peyra écrit lui-même,
        aux jours du scénario : la TVA du mois (préparation, liquidation, paiement), les salaires et les
        cotisations, les échéances d’emprunt, les abonnements, les acomptes et le solde d’IS.

        Clés refusées partout (« Peyra calcule ce montant ») : {keys}.

        Comptes dérivés, refusés sur une ligne de la balance d’ouverture (`opening.lines`) : les comptes qui
        commencent par {opening}. Peyra les tire des fiches : immobilisations et amortissements, stock, factures
        ouvertes, emprunts, résultat de l’exercice précédent, paie de décembre.

        Comptes qu’une écriture diverse (`entry`) ne touche pas : les comptes qui commencent par {entry}. Chacun a sa
        nature d’opération ou son geste, qui calcule ce qui y va.

        Pour citer dans un énoncé un montant que Peyra calcule, utilise un marqueur, remplacé à l’installation :
        `{{achat:<fournisseur>:<numéro>:ht|tva|ttc}}`, `{{vente:<ref>:numero|ht|tva|ttc}}`,
        `{{solde:<compte>[:<auxiliaire>]:<date>}}`, `{{net:<matricule>:<AAAA-MM>}}`, `{{tva:<AAAA-MM>:a_payer}}`,
        `{{emprunt:<code>:capital_restant:<date>}}`. Il devient le montant au format français (« 1 234,56 ») : un solde
        sans son signe, la TVA à payer en euros entiers comme la CA3.

        L’exemple ci-dessous est refusé (`shape.computed_key`) : `total_ttc` est un total que Peyra calcule.
        MD;

    private const string REFUSALS = <<<'MD'
        Un morceau est refusé **entier**, à sa première erreur, sans rien écrire. Le refus dit le morceau, le chemin de
        l’erreur dans le document (indices à partir de zéro), un code stable, ce qui est faux avec les valeurs en
        cause, et ce qu’il faut faire. Corrige et renvoie le morceau entier.

        Forme du document :
        - `shape.json` : le document n’est pas du JSON lisible (souvent une réponse coupée) ; renvoie-le en entier.
        - `shape.too_large` : le document dépasse 1 Mo ; découpe-le (un mois par morceau `operations`).
        - `shape.not_object` : le document n’est pas un objet JSON.
        - `shape.format_unknown` : `format` n’est pas `peyra-dossier/…`.
        - `shape.version_unknown` : une version du format que Peyra ne connaît pas ; écris la version courante.
        - `shape.chunk_unknown` : `chunk` n’est pas une nature de morceau.
        - `shape.missing_key` : une clé obligatoire manque (un règlement sans `bank` ou `method`, hors imputation).
        - `shape.unknown_key` : une clé que le format ne connaît pas ; le refus nomme la plus proche.
        - `shape.computed_key` : une clé qui porte ce que Peyra calcule (« Peyra calcule ce montant ») ; retire-la.
        - `shape.computed_account` : une ligne d’ouverture sur un compte que les fiches dérivent ; retire-la.
        - `shape.type` : la valeur n’a pas le type attendu (un objet, une liste, un texte, un booléen…).
        - `shape.empty_text` : un texte vide.
        - `shape.too_long` : un texte trop long.
        - `shape.too_many` : une liste ou une table trop longue.
        - `shape.amount_not_text` : un montant écrit en nombre JSON ; écris-le en texte, `"1234.50"`.
        - `shape.amount_format` : un montant mal écrit ; deux décimales, point décimal, `"1234.50"`.
        - `shape.number_not_text` : une quantité ou un taux écrit en nombre JSON ; écris-le en texte.
        - `shape.number_format` : une quantité ou un taux mal écrit (`"12.5"`, `"5.5"`).
        - `shape.date_format` : une date qui n’est pas ISO ou n’existe pas (`"2026-02-30"`).
        - `shape.month_format` : un mois mal écrit ; `"2026-03"`.
        - `shape.account_format` : un numéro de compte mal écrit.
        - `shape.code_format` : un code mal écrit (lettres, chiffres, « - », « _ », « . »).
        - `shape.choice` : une valeur hors de la liste permise ; le refus la donne.
        - `shape.integer_range` : un entier hors de ses bornes, ou écrit en texte.
        - `shape.period_too_long` : une période de plus de trois mois.

        Ordre et périmètre :
        - `order.out_of_order` : ce morceau n’est pas attendu maintenant ; le refus dit ce que Peyra attend. Une
          prolongation ne reçoit ni `societe` ni `ouverture` : ce sont celles du modèle.
        - `order.no_payroll` : un morceau `paie`, ou des salariés, sans `payroll` dans l’ouverture.
        - `order.exercises` : un seul exercice ouvert, l’exercice clos finit la veille, chacun dure d’un à 24 mois.
        - `order.dossier_date` : la date du dossier est hors de l’exercice ouvert ; le `dossier_date` d’un scénario
          manque à une prolongation, ne suit pas la date du modèle, dépasse l’exercice, ou est donné hors prolongation.
        - `order.period_start` : la période ne suit pas la précédente de sa nature, ou ne commence pas l’exercice.
        - `order.period_reversed` : la période finit avant de commencer ; l’échéance d’un avis d’impôt précède l’avis.
        - `order.period_end` : la période finit au milieu d’un mois (ou, pour `operations`, ailleurs qu’à la date du
          dossier).
        - `order.beyond_dossier_date` : une période ou un état de fin au-delà de la date du dossier ; la paie va au
          dernier mois fini.
        - `order.outside_period` : une opération, une embauche, des conditions ou une sortie hors de la période ; une
          cible ou un événement du scénario d’une prolongation avant la date du modèle.
        - `order.outside_exercise` : un objectif ou un événement du scénario hors de l’exercice ouvert.
        - `order.opening_date` : l’ouverture porte un fait daté du premier jour de l’exercice ou après.
        - `order.payroll_months` : les mois de `months` ne sont pas ceux de la période, ou décembre N-1 manque à
          l’ouverture d’un dossier qui a des salariés.
        - `order.unbooked_reconciled` : une ligne de banque `"booked": false` avant `end_state.unreconciled_from` (ou
          sans lui) : le relevé serait rapproché sans l’écriture que l’étudiant doit saisir ; ou, dans une
          prolongation, un `end_state.unreconciled_from` absent ou postérieur à la fin du relevé que le modèle laisse
          à rapprocher.
        - `scope.legal_form` : une entreprise individuelle ou une association ; seules les sociétés à l’IS.
        - `scope.tax_regime` : un régime d’imposition autre que `is_real_normal`.
        - `scope.vat_regime` : le régime simplifié de TVA.
        - `scope.agreement` : une convention collective absente du catalogue (reference_get, `agreements`).
        - `scope.regulatory_year` : un exercice dont Peyra n’a pas les valeurs réglementaires.
        - `scope.build_limit` : une limite de la construction : 40 morceaux, 4 000 opérations, 400 pièces imprimées,
          40 salariés, 60 immobilisations, 12 missions.

        Références :
        - `ref.duplicate` : un code déjà pris dans la construction (tiers, article, compte de `chart`, journal,
          banque, salarié, immobilisation, emprunt, mission, `ref`, numéro d’achat d’un même fournisseur).
        - `ref.account_unknown` : un compte ni dans le plan de référence ni dans `chart` ; un organisme hors de 437.
        - `ref.journal_unknown` : un journal absent de `journals`.
        - `ref.bank_unknown` : un compte qui n’est pas celui d’une banque de `banks` (ou d’une caisse) ; des recettes
          de caisse sans caisse ni banque où entrer.
        - `ref.third_party_unknown` : un tiers absent de `third_parties`.
        - `ref.article_unknown` : un article absent de `articles`.
        - `ref.employee_unknown` : un matricule qu’aucun salarié ne porte.
        - `ref.asset_unknown` : une immobilisation cédée qui n’existe pas.
        - `ref.invoice_unknown` : une facture, une `ref` de vente ou une pièce désignée qui n’existe pas.
        - `ref.level_unknown` : un niveau absent de la convention du dossier, ou un niveau sans convention.
        - `ref.payroll_item_unknown` : une rubrique absente du plan de paie standard (reference_get, `payroll_items`).
        - `ref.activity_unknown` : une activité absente du référentiel (reference_get, `referential`).
        - `ref.analytics_unknown` : un axe ou une section analytique absents de `analytics`.

        Caractère fictif :
        - `fiction.siren` : un SIREN qui ne commence pas par 999, ou qui passe le contrôle de Luhn.
        - `fiction.siret` : le SIRET (SIREN + NIC) passe le contrôle de Luhn ; change le NIC.
        - `fiction.iban` : un IBAN qui n’est pas `FR00` suivi de 23 chiffres ou lettres.
        - `fiction.nir` : un NIR sans la clé `00`, ou que le sexe et la naissance démentent.
        - `fiction.vat` : un numéro de TVA sur un tiers français, ou qui n’est pas le préfixe du pays suivi de 9.
        - `fiction.email` : un courriel dont le domaine ne finit pas par `.example`.
        - `fiction.phone` : un téléphone hors des tranches que l’Arcep réserve à la fiction.
        - `fiction.body` : un organisme social qui n’est pas nommé « (simulée) » ou « (fictive) ».

        Cohérence comptable :
        - `accounting.balancing_account` : un compte d’équilibrage autre que 110000, 119000 ou une banque du dossier.
        - `accounting.account_class` : un compte de la mauvaise classe pour la nature : un achat ou un abonnement hors
          de la classe 6, une immobilisation hors de la classe 2 ou hors du compte de sa fiche, des recettes de caisse
          hors de la classe 7, un compte de résultat N-1 hors des classes 6 et 7.
        - `accounting.entry_unbalanced` : une écriture diverse déséquilibrée, ou une ligne sans débit ni crédit (ou
          avec les deux).
        - `accounting.entry_computed` : une écriture diverse sur un compte que Peyra calcule (partie « Ce que Peyra
          calcule ») ; passe par sa nature d’opération ou son geste.
        - `vat.rate_unknown` : un taux de TVA qui n’est pas en vigueur à la date ; le refus donne les taux permis, et
          "0" pour une ligne sans TVA ; un escompte ou une créance irrécouvrable dont Peyra ne connaît pas le taux
          unique de la facture.
        - `vat.category` : une TVA qui ne va pas avec la catégorie : un fournisseur étranger sans `vat_category`,
          `intracommunity` hors de l’Union, `import` depuis l’Union, une catégorie au taux 0 (la TVA autoliquidée se
          calcule au taux français), une vente à un client étranger avec de la TVA, une catégorie sur une immobilisation.
        - `accounting.invoice_settled` : un règlement ou une créance irrécouvrable sur une facture déjà soldée.
        - `accounting.beyond_due` : un règlement partiel, ou un avoir, au-delà de ce qui reste dû.
        - `accounting.stock_negative` : le stock d’un article suivi passerait sous zéro.
        - `accounting.cash_negative` : une caisse passerait sous zéro.
        - `accounting.asset_not_in_service` : la cession d’une immobilisation pas encore en service, ou déjà cédée.
        - `accounting.after_exercise` : la première échéance d’un emprunt, le premier mois d’un abonnement ou
          l’échéance d’un avis d’impôt après la fin de l’exercice.
        - `accounting.allocation` : une affectation au-delà du résultat de l’exercice précédent et du report à nouveau,
          des parts qui ne font pas le résultat, une perte distribuée ou mise en réserve, une seconde affectation.
        - `accounting.discount` : un escompte avec un montant partiel ou une imputation d’acomptes.
        - `accounting.no_advance` : une imputation (`advances`) pour un tiers qui n’a aucun acompte.
        - `accounting.not_computed` : une nature dont Peyra n’a pas encore le calcul : `dividends_paid` (prélèvements à
          la source des dividendes).

        Portes de Peyra, jouées à blanc ; le message est celui de l’écran :
        - `door.third_party` : la fiche du tiers, refusée comme l’écran des tiers la refuserait.
        - `door.article` : la fiche de l’article, refusée comme l’écran des articles la refuserait.
        - `door.fixed_asset` : la fiche de l’immobilisation, refusée comme l’écran des immobilisations la refuserait.
        - `door.subscription` : l’abonnement, refusé comme sa fiche le refuserait.
        - `door.invoice` : la pièce d’achat ou la ligne de vente, refusée comme le générateur de pièces la refuserait
          (désignation, quantité, prix, taux).
        - `door.stock` : une ligne du stock d’ouverture, refusée comme l’écran des mouvements de stock la refuserait
          (un article dont le stock n’est pas suivi, par exemple) ; un inventaire qui compte un article non suivi.
        - `door.opening` : une ligne de la balance d’ouverture, refusée comme la saisie de l’écriture d’à-nouveaux la
          refuserait (un compte collectif sans tiers, un tiers qui ne va pas avec le compte).

        Paie, rejouée par le moteur de paie de Peyra :
        - `payroll.settings` : l’établissement, refusé comme l’écran des paramètres de paie le refuserait.
        - `payroll.employee` : la fiche du salarié ou ses conditions, refusées comme la fiche le refuserait (une période
          d’essai au-delà de celle de la convention comprise).
        - `payroll.exit` : la sortie, refusée comme l’onglet « Fin de contrat » la refuserait, ou datée avant un mois de
          paie déjà fait.
        - `payroll.not_employed` : une carte pour un salarié que son contrat ne couvre aucun jour du mois.
        - `payroll.card` : la carte « Éléments du mois » refusée : un champ que la carte n’offre pas pour cette rubrique,
          une valeur hors de ses bornes, un maintien proposé sans arrêt.
        - `payroll.calculation` : le bulletin ne se calcule pas ; le message est celui du moteur de paie.
        - `payroll.controls` : Peyra refuserait de valider le bulletin (SMIC, minimum conventionnel) ; un écart voulu par
          une mission se déclare sur la carte (`intended_fault`).
        - `payroll.intended_fault` : une carte déclare un écart voulu, mais le bulletin passe les contrôles.

        Missions :
        - `mission.date` : une mission datée avant la date du modèle.
        - `mission.piece_date` : une pièce de mission datée au plus tard le jour du modèle, ou après sa mission.
        - `mission.task_duplicate` : deux tâches d’une mission sous la même clé.
        - `mission.gesture` : un geste hors de sa place : `vat` en franchise en base, `close` ailleurs qu’en dernier du
          corrigé, un geste de paie sans paie, un `payroll_month` qui n’est pas le mois qui suit le dernier mois fait.
        - `mission.error_target` : une erreur que « Glisser une erreur » refuserait sur la pièce : une cible qu’elle n’a
          pas, une valeur fausse égale à la juste, un compte hors du plan. L’écriture proposée porte la charge sur le
          premier compte du corrigé pour cette pièce.
        - `mission.marker` : un marqueur non fermé, hors de la liste, ou qui ne désigne rien de la construction - une TVA à
          payer d’un mois que le scénario laisse à faire (`end_state.vat_left`) comprise.
        - `mission.query` : une requête du corrigé sous une clé qui n’est pas une tâche `query`, une tâche `query`
          sans requête, ou une requête que la base pédagogique du modèle n’exécute pas (essayée à la réception du
          morceau ; ses tables : compte, journal, tiers, ecriture, ligne_ecriture, facture…).
        - `mission.intended_fault` : un `intended_fault` de la paie qui ne nomme aucune mission de la construction ; il
          nomme une mission du premier morceau `missions`.

        L’exemple ci-dessous est un refus, tel que le connecteur le rend.
        MD;

    private const string CLASSES = <<<'MD'
        Ce que le connecteur lit des classes de l’enseignant : `class_list` (les classes de l’année, ses distributions,
        les missions données), `class_get` (les étudiants et les groupes), `class_activity` (des chiffres, sans nom) et
        `class_progress` (chaque copie, par étudiant ou par groupe). L’enseignant ne lit que ses propres distributions ;
        les épreuves n’y figurent jamais. Rien n’est écrit : aucun positionnement n’est décidé, aucune correction publiée
        par le connecteur. Les noms des étudiants ne sortent que par `class_get` et `class_progress` : ils servent à parler
        de la classe avec l’enseignant, jamais à les recopier ailleurs. Le contenu d’un dossier d’étudiant (écritures,
        pièces, états, requêtes) ne sort jamais.

        1. Les états d’une copie et d’une mission.
        - `copy` : l’état de la copie du dossier modèle pour l’étudiant ou le groupe : `waiting` (en attente), `copying`
          (en copie), `ready` (prête, l’étudiant y travaille), `failed` (en échec : l’écran Distribution la relance).
        - `state` : où la copie en est sur la mission donnée, comme le suivi en direct le montre : `preparing` (son
          dossier est encore amené au début de la mission), `not_started` (aucune activité sur la mission), `in_progress`, `blocked`, `submitted` (rendue : l’étudiant a rendu la mission). Une
          copie qui n’est pas prête n’a pas d’état (`null`).
        - `tasks` : les tâches faites sur le nombre de tâches de la mission ; avec `studentId`, chaque tâche est `done`,
          `current` (celle en cours) ou `todo`.
        - `decided` : les niveaux de positionnement que l’enseignant a déjà décidés, par activité (`null` tant qu’il n’a
          rien décidé) ; ils se décident sur l’écran de correction, jamais par le connecteur.

        2. « Bloquée » et « en retard ».
        - « Bloquée » (`blocked`, `blockedMinutes`) : plus de 20 minutes d’activité sans progression sur la tâche en
          cours ; une pause de plus de 20 minutes remet le compte à zéro. Une copie rendue n’est jamais bloquée.
        - « En retard » (`late`) : rendue après l’échéance de la mission (`dueAt`), ou pas encore rendue alors que
          l’échéance est passée. Une échéance ne ferme rien : l’étudiant peut toujours rendre.

        3. La forme d’un écart.
        - Un écart est une différence entre la copie et le corrigé de la mission, dite en une phrase, comme l’écran de
          correction la dit (« Compte 607000 au lieu de 601000 sur la facture F-0012 »). Il n’y a d’écarts que si la
          mission a un corrigé (`hasAnswerKey`) et que la copie a été comparée.
        - `gaps.byActivity` : le nombre d’écarts qui pèsent sur chaque activité visée par la mission : ceux des écritures
          et des pièces sur toutes, ceux de la facturation électronique sur les activités des processus P1 et P3, ceux de
          la paie sur celles du processus P4.
        - `class_activity` donne les écarts les plus fréquents de la classe (`frequentGaps` : la phrase et le nombre de
          copies) ; `class_progress` avec `studentId` donne ceux d’une copie (`gapList`).

        L’exemple ci-dessous est une ligne de `class_progress`.
        MD;

    private const string CLASSES_EXAMPLE = <<<'JSON'
        {
          "student": { "studentId": 214, "name": "Inès Martin" },
          "copy": "ready",
          "state": "blocked",
          "blockedMinutes": 26,
          "submittedAt": null,
          "late": false,
          "tasks": { "done": 2, "total": 5 },
          "lastActiveAt": "2026-12-08T10:42:00+01:00",
          "gaps": { "total": 3, "byActivity": { "A1.2": 3, "A4.1": 2 } },
          "decided": null
        }
        JSON;

    private const string PRINCIPLES_EXAMPLE = <<<'JSON'
        {
          "format": "peyra-dossier/1",
          "chunk": "paie",
          "notes": "Mois sans variable pour S001 ; quatre repas en déplacement pour S002 en mars.",
          "period": { "from": "2026-03-01", "to": "2026-03-31" },
          "months": [
            { "month": "2026-03", "elements": { "S001": {}, "S002": { "quantity": { "3000": "4" } } } }
          ]
        }
        JSON;

    private const string COMPANY_EXAMPLE = <<<'JSON'
        {
          "format": "peyra-dossier/1",
          "chunk": "societe",
          "company": {
            "denomination": "Fournil des Trois Puits", "legal_form": "sarl", "capital": "15000.00",
            "siren": "999318265", "nic": "00014", "naf_code": "10.71C",
            "activity": "Fabrication et vente de pain, viennoiseries et pâtisseries ; livraison à deux restaurants.",
            "street": "4 place Fictive", "postal_code": "42600", "city": "Montbrison",
            "iban": "FR0099999000010000000012345",
            "vat_regime": "real_normal_monthly", "profit_tax_regime": "is_real_normal"
          },
          "library": { "title": "Fournil des Trois Puits, premier trimestre 2026", "level": "first",
                       "processes": ["P1", "P2", "P4"], "description": "Une boulangerie de neuf salariés au réel normal." },
          "exercises": [ { "code": "2025", "start": "2025-01-01", "end": "2025-12-31", "closed": true },
                         { "code": "2026", "start": "2026-01-01", "end": "2026-12-31", "closed": false } ],
          "dossier_date": "2026-03-31",
          "chart": [ { "number": "512100", "label": "Banque du Forez (fictive)" } ],
          "journals": [ { "code": "ACH", "label": "Achats", "type": "purchases" },
                        { "code": "VTE", "label": "Ventes", "type": "sales" },
                        { "code": "BQ1", "label": "Banque du Forez", "type": "bank", "counterpart": "512100" },
                        { "code": "OD", "label": "Opérations diverses", "type": "general" } ],
          "banks": [ { "account": "512100", "journal": "BQ1", "overdraft": "3000.00" } ],
          "third_parties": [
            { "code": "F0001", "kind": "supplier", "name": "Minoterie du Lignon (fictive)", "account": "401000",
              "auxiliary": "401MINO", "siren": "999204417", "terms": { "kind": "net", "days": 30 }, "method": "transfer" },
            { "code": "C0001", "kind": "customer", "name": "Restaurant Le Fictif", "email": "contact@le-fictif.example",
              "terms": { "kind": "net_end_of_month", "days": 30 } }
          ],
          "articles": [
            { "code": "PAIN-CAMP", "designation": "Pain de campagne", "unit": "pièce", "price": "2.40", "rate": "5.5",
              "account": "701000", "stock": false },
            { "code": "FAR65", "designation": "Farine T65", "unit": "kg", "purchase_price": "0.62", "rate": "5.5",
              "stock": true, "method": "weighted_average", "minimum": "200" }
          ]
        }
        JSON;

    private const string OPENING_EXAMPLE = <<<'JSON'
        {
          "format": "peyra-dossier/1",
          "chunk": "ouverture",
          "notes": "Balance d'ouverture équilibrée par le report à nouveau.",
          "previous_exercise": {
            "income_statement": [ { "account": "601000", "debit": "52000.00" }, { "account": "641100", "debit": "61000.00" },
                                  { "account": "701000", "credit": "131000.00" } ],
            "taxable_result": "18000.00"
          },
          "fixed_assets": [ { "code": "IM001", "label": "Four à sole", "account": "215400", "acquired_on": "2023-03-01",
                              "in_service_on": "2023-03-01", "price": "24000.00", "method": "linear", "years": 10 } ],
          "loans": [ { "code": "E01", "label": "Emprunt du four", "bank": "512100", "capital": "20000.00", "rate": "3.2",
                       "months": 60, "released_on": "2023-03-01", "first_due_on": "2023-04-01" } ],
          "stock": [ { "article": "FAR65", "quantity": "850", "unit_cost": "0.61" } ],
          "open_invoices": [ { "third_party": "F0001", "number": "ML-2512-0388", "date": "2025-12-18", "due": "2026-01-17",
                               "amount": "742.30" } ],
          "subscriptions": [ { "label": "Loyer du fournil", "supplier": "F0002", "account": "613200", "amount": "1450.00",
                               "rate": "20", "day": 1, "first_month": "2026-01", "occurrences": 12,
                               "pattern": "LOY-{AAAA}-{MM}" } ],
          "payroll": {
            "establishment": { "headcount": "1", "work_accident_rate": "1.8", "monthly_hours": "151.67" },
            "bodies": [ { "kind": "urssaf", "name": "Urssaf Loire (simulée)", "reference": "FICTIF-URSSAF-0001" } ]
          },
          "employees": [
            { "number": "S001", "last_name": "Fictif", "first_name": "Paul", "sex": "M", "birth_date": "1990-05-14",
              "nir": "190054218700100", "street": "3 rue Imaginaire", "postal_code": "42600", "city": "Montbrison",
              "withholding_rate": "2.5", "contract": { "type": "permanent", "hired_on": "2020-09-01" },
              "terms": [ { "from": "2020-09-01", "job": "Boulanger", "status": "non_executive", "time": "full_time",
                           "salary": "2100.00" } ] }
          ],
          "payroll_months": [ { "month": "2025-12", "elements": { "S001": {} } } ],
          "opening": {
            "lines": [ { "account": "101300", "credit": "15000.00" }, { "account": "512100", "debit": "21400.00" },
                       { "account": "445660", "debit": "312.00" } ],
            "balancing_account": "110000"
          }
        }
        JSON;

    private const string SCENARIO_EXAMPLE = <<<'JSON'
        {
          "format": "peyra-dossier/1",
          "chunk": "scenario",
          "story": "Le Fournil des Trois Puits vend au comptoir et livre deux restaurants. En février, un client tarde à payer ; en mars, le fournil achète un pétrin.",
          "targets": [
            { "month": "2026-01", "revenue": "11000.00", "purchases": "4200.00", "payroll": "4800.00",
              "cash": [ { "bank": "512100", "amount": "19800.00" } ] },
            { "month": "2026-02", "revenue": "10500.00", "purchases": "4100.00", "payroll": "4800.00" },
            { "month": "2026-03", "revenue": "11800.00", "purchases": "4400.00", "payroll": "4800.00" }
          ],
          "events": [ { "date": "2026-03-12", "label": "Achat d'un pétrin" } ],
          "expected_ratios": [ { "ratio": "payroll_share", "min": "35", "max": "48" },
                               { "ratio": "customer_days", "min": "0", "max": "45" } ],
          "result_target": "12000.00",
          "settings": {
            "vat": { "bank": "512100", "day": 20 }, "salaries": { "bank": "512100", "day": 30 },
            "contributions": { "bank": "512100", "day": 15 }, "corporate_tax": { "bank": "512100" },
            "clearing_days": 2
          },
          "end_state": { "brouillard_from": "2026-03-25", "vat_left": ["2026-03"], "unreconciled_from": "2026-03-20" }
        }
        JSON;

    private const string OPERATIONS_EXAMPLE = <<<'JSON'
        {
          "format": "peyra-dossier/1",
          "chunk": "operations",
          "period": { "from": "2026-01-01", "to": "2026-01-31" },
          "operations": [
            { "kind": "purchase", "supplier": "F0001", "number": "ML-2601-0042", "date": "2026-01-06", "paper": true,
              "lines": [ { "article": "FAR65", "account": "601000", "quantity": "1200", "price": "0.62", "rate": "5.5" },
                         { "designation": "Livraison", "account": "624100", "quantity": "1", "price": "35.00", "rate": "20" } ] },
            { "kind": "sale", "ref": "V-0107", "customer": "C0001", "date": "2026-01-07",
              "lines": [ { "article": "PAIN-CAMP", "quantity": "180" } ] },
            { "kind": "settlement", "third_party": "F0001", "invoices": ["ML-2512-0388"], "date": "2026-01-17",
              "bank": "512100", "method": "transfer" },
            { "kind": "bank", "bank": "512100", "date": "2026-01-31", "label": "Frais de tenue de compte",
              "account": "627800", "amount": "-18.00" }
          ]
        }
        JSON;

    private const string PAYROLL_EXAMPLE = <<<'JSON'
        {
          "format": "peyra-dossier/1",
          "chunk": "paie",
          "period": { "from": "2026-02-01", "to": "2026-02-28" },
          "hires": [
            { "number": "S002", "last_name": "Imaginaire", "first_name": "Lina", "sex": "F", "birth_date": "2001-07-22",
              "nir": "201074221800200", "street": "8 rue Fictive", "postal_code": "42600", "city": "Montbrison",
              "withholding_rate": "0", "contract": { "type": "fixed_term", "hired_on": "2026-02-02", "ends_on": "2026-07-31",
                                                      "reason": "Accroissement temporaire d'activité" },
              "terms": [ { "from": "2026-02-02", "job": "Vendeuse", "status": "non_executive", "time": "part_time",
                           "hours": "104", "salary": "1250.00" } ] }
          ],
          "terms": [ { "number": "S001", "from": "2026-02-01", "salary": "2180.00" } ],
          "exits": [],
          "months": [
            { "month": "2026-02", "elements": {
                "S001": { "quantity": { "3000": "6" }, "sick_leave": { "from": "2026-02-09", "to": "2026-02-11" } },
                "S002": { "intended_fault": "fevrier" } } }
          ]
        }
        JSON;

    private const string MISSIONS_EXAMPLE = <<<'JSON'
        {
          "format": "peyra-dossier/1",
          "chunk": "missions",
          "missions": [
            {
              "key": "avril", "title": "Avril, de la pièce à l'écriture",
              "statement": "Les factures d'achat d'avril arrivent. Contrôlez chacune, écartez le doublon, puis enregistrez-les.",
              "date": "2026-04-10", "due_days": 7, "level": "warnings", "behaviour": "propose",
              "modules": ["documents", "purchases", "accounting"], "activities": ["A1.2", "A1.5"],
              "tasks": [
                { "key": "enregistrement", "title": "Enregistrer les factures", "instruction": "Validez ou corrigez l'écriture proposée de chaque pièce.", "check": "pieces" },
                { "key": "doublon", "title": "Écarter le doublon", "instruction": "Écartez la pièce arrivée deux fois.", "check": "declared" }
              ],
              "pieces": [
                { "supplier": "F0001", "number": "ML-2604-0118", "date": "2026-04-03", "due": "2026-05-03", "faults": ["duplicate"],
                  "lines": [ { "designation": "Farine T65, sac de 25 kg", "unit": "sac", "quantity": "40", "price": "15.50", "rate": "5.5" } ],
                  "errors": [ { "target": "line.0.account", "place": "proposal", "wrong": "607000" } ] }
              ],
              "answer": [
                { "gesture": "process_pieces", "pieces": [
                  { "supplier": "F0001", "number": "ML-2604-0118", "accounts": ["601000"] },
                  { "supplier": "F0001", "number": "ML-2604-0118", "set_aside": true } ] }
              ]
            }
          ]
        }
        JSON;

    private const string OPERATION_KINDS_EXAMPLE = <<<'JSON'
        {
          "format": "peyra-dossier/1",
          "chunk": "operations",
          "period": { "from": "2026-03-01", "to": "2026-03-31" },
          "operations": [
            { "kind": "asset", "date": "2026-03-12", "supplier": "F0003", "number": "EQ-26-0091",
              "lines": [ { "designation": "Pétrin à spirale", "account": "215400", "quantity": "1", "price": "6800.00", "rate": "20" } ],
              "asset": { "code": "IM002", "label": "Pétrin à spirale", "account": "215400", "in_service_on": "2026-03-15",
                         "method": "linear", "years": 7 } },
            { "kind": "sale_credit", "date": "2026-03-04", "customer": "C0001", "credits": "V-0107",
              "lines": [ { "article": "PAIN-CAMP", "quantity": "10" } ] },
            { "kind": "cash_sales", "date": "2026-03-07", "method": "card", "account": "707000",
              "takings": [ { "rate": "5.5", "amount": "1266.00" }, { "rate": "10", "amount": "88.00" } ] },
            { "kind": "advance", "date": "2026-03-09", "third_party": "C0001", "amount": "300.00", "bank": "512100",
              "nature": "goods" },
            { "kind": "transfer", "date": "2026-03-10", "from": "530000", "to": "512100", "amount": "800.00" },
            { "kind": "loan", "date": "2026-03-12", "code": "E02", "label": "Emprunt du pétrin", "bank": "512100",
              "capital": "6000.00", "rate": "3.6", "months": 48, "first_due_on": "2026-04-12" },
            { "kind": "tax_notice", "date": "2026-03-16", "tax": "cfe", "label": "Acompte de CFE", "due": "2026-06-15",
              "amount": "212.00", "bank": "512100" },
            { "kind": "stock_count", "date": "2026-03-31", "counts": [ { "article": "FAR65", "quantity": "910" } ] },
            { "kind": "entry", "date": "2026-03-31", "journal": "OD", "document": "OD-2603-01",
              "label": "Reclassement d'une charge",
              "lines": [ { "account": "606300", "debit": "45.00" }, { "account": "606400", "credit": "45.00" } ] }
          ]
        }
        JSON;

    private const string GESTURES_EXAMPLE = <<<'JSON'
        {
          "key": "cloture", "title": "Fin d'exercice", "statement": "Passez les travaux d'inventaire, la TVA de décembre et l'IS, puis clôturez.",
          "date": "2026-12-31", "due_days": 21, "level": "none", "behaviour": "propose",
          "modules": ["accounting", "closing", "tax"], "activities": ["A4.1"],
          "tasks": [ { "key": "inventaire", "title": "Travaux d'inventaire", "instruction": "Régularisez et passez les dotations.", "check": "drafts" },
                     { "key": "requete", "title": "Ventes par client", "instruction": "Écrivez la requête des ventes par client.", "check": "query" } ],
          "setup": [ { "gesture": "payroll_month", "month": "2026-11", "elements": { "S001": {} } } ],
          "answer": [
            { "gesture": "vat" },
            { "gesture": "inventory",
              "accruals": [ { "nature": "cca", "label": "Assurance 2027", "account": "616000", "amount": "420.00",
                              "from": "2026-07-01", "to": "2027-06-30" } ],
              "stocks": [ { "account": "310000", "final": "612.40" } ] },
            { "gesture": "dotations" },
            { "gesture": "corporate_tax" },
            { "gesture": "queries", "queries": { "requete": "SELECT t.nom, SUM(f.total_ht) AS ventes FROM facture f JOIN tiers t ON t.id = f.tiers_id GROUP BY t.nom ORDER BY ventes DESC" } },
            { "gesture": "validate" },
            { "gesture": "close" }
          ]
        }
        JSON;

    private const string COMPUTED_EXAMPLE = <<<'JSON'
        {
          "format": "peyra-dossier/1",
          "chunk": "operations",
          "period": { "from": "2026-01-01", "to": "2026-01-31" },
          "operations": [
            { "kind": "purchase", "supplier": "F0001", "number": "ML-2601-0042", "date": "2026-01-06",
              "lines": [ { "article": "FAR65", "account": "601000", "quantity": "1200", "price": "0.62", "rate": "5.5" } ],
              "total_ttc": "784.92" }
          ]
        }
        JSON;

    private const string REFUSALS_EXAMPLE = <<<'JSON'
        {
          "refused": {
            "chunk": "operations 2026-01",
            "path": "operations[0].lines[0].price",
            "code": "shape.amount_not_text",
            "message": "0.62 est un nombre JSON : un montant s'écrit en texte.",
            "fix": "Écris le montant en texte, point décimal, deux décimales : \"0.62\"."
          },
          "written": "rien : le morceau est refusé entier, les contrôles suivants ne sont pas faits"
        }
        JSON;
}
