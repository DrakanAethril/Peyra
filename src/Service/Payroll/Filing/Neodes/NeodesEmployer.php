<?php

declare(strict_types=1);

namespace App\Service\Payroll\Filing\Neodes;

use App\Enum\Payroll\PayrollBodyKind;
use App\Enum\Payroll\SocialFilingNature;
use App\Service\Payroll\Filing\FiledEmployer;
use App\Service\Payroll\Filing\FiledPayment;
use App\Service\Payroll\Filing\MonthlyFilingContent;
use App\Service\Shared\FrenchFormat;
use App\Service\Shared\Money;
use Brick\Math\RoundingMode;

/**
 * The employer's blocks of a technical file (lot 13, § 4.1): what sends it, the declaration, the company, its
 * establishment and, for a month, what is paid at the due date.
 *
 * Nothing here can pass for a real declaration (§ 4.3): the software is « PEYRA SIMULATION », the file is a trial - a
 * constant, no setting -, the contact is invented. The Urssaf and the tax office are paid in whole euros: that rounding
 * belongs to the file, the payslips and the entries keep their cents.
 */
final class NeodesEmployer
{
    public const string SOFTWARE = 'PEYRA SIMULATION';
    /** « 01 - envoi fichier test », always. */
    public const string TRIAL = '01';
    private const string CONTACT = 'SERVICE PAIE SIMULATION';
    private const string PHONE = '0199000000';
    private const string MAIL = 'paie@simulation.invalid';

    /**
     * @param ?\DateTimeImmutable                              $month    of the DSN of a month, null for an event
     * @param array{on: \DateTimeImmutable, sequence: int}|null $replaced the filing this one takes the place of
     */
    public static function write(NeodesWriter $writer, FiledEmployer $employer, int $sequence, \DateTimeImmutable $on, ?\DateTimeImmutable $month, ?array $replaced): void
    {
        $nature = $writer->nature;
        [$siren, $nic] = [substr($employer->siret, 0, 9), substr($employer->siret, 9)];
        $name = NeodesText::free($employer->name, 60);
        $address = static function (string $street, string $postalCode, string $town) use ($writer, $employer): void {
            $writer->put($street, NeodesText::address($employer->street, 50), $employer->street);
            $writer->put($postalCode, NeodesText::reference($employer->postalCode, 5));
            $writer->put($town, NeodesText::town($employer->city, 50), $employer->city);
        };

        $writer->open('S10.G00.00');
        $writer->put('001', self::SOFTWARE);
        $writer->put('002', 'PEYRA');
        $writer->put('003', 'SIMULATION');
        $writer->put('005', self::TRIAL, 'Fichier d’essai');
        $writer->put('006', NeodesRubrics::VERSION, 'Norme de l’année 2026');
        $writer->put('007', '01', 'Net-entreprises (aucun dépôt réel)');
        $writer->put('008', '01', 'Envoi normal');
        $writer->open('S10.G00.01');
        $writer->put('001', $siren);
        $writer->put('002', $nic);
        $writer->put('003', $name, $employer->name);
        $address('004', '005', '006');
        $writer->open('S10.G00.02');
        $writer->put('002', self::CONTACT, 'Service paie, contact inventé');
        $writer->put('004', self::MAIL, 'Adresse inventée');
        $writer->put('005', self::PHONE, 'Numéro inventé');

        $writer->open('S20.G00.05');
        $writer->put('001', ...match ($nature) {
            SocialFilingNature::Monthly => ['01', 'DSN du mois'],
            SocialFilingNature::SickLeave => ['04', 'Signalement d’arrêt de travail'],
            SocialFilingNature::EarlyReturn => ['05', 'Signalement de reprise après un arrêt'],
            SocialFilingNature::ContractEnd => ['07', 'Signalement de fin de contrat'],
        });
        $writer->put('002', null === $replaced ? '01' : '03', null === $replaced ? 'Déclaration normale' : 'Annule et remplace un dépôt');
        $writer->put('003', '11', 'Déclaration en une seule partie');
        $writer->put('004', (string) $sequence, self::rank($sequence, $nature));
        if (null !== $month) {
            $writer->month('005', $month);
        } elseif (null !== $replaced) {
            $writer->put('006', $replaced['on']->format('dmY').$replaced['sequence'], \sprintf('Déposée le %s, n° d’ordre %d', FrenchFormat::date($replaced['on']), $replaced['sequence']));
        }
        $writer->date('007', $on);
        if (null !== $month) {
            $writer->put('008', '01', 'Déclaration totale');
        }
        if (NeodesRubrics::allows('S20.G00.05.010', $nature)) {
            $writer->put('010', '01', 'Euro');
        }
        $writer->open('S20.G00.07');
        $writer->put('001', self::CONTACT, 'Service paie, contact inventé');
        $writer->put('002', self::PHONE, 'Numéro inventé');
        $writer->put('003', self::MAIL, 'Adresse inventée');
        $writer->put('004', ...match ($nature) {
            SocialFilingNature::Monthly => ['08', 'Pour tous les organismes'],
            SocialFilingNature::ContractEnd => ['02', 'Pour France Travail'],
            default => ['01', 'Pour les indemnités journalières'],
        });

        // The code of the activity, the address of the company and its agreement: a month or an end of contract, not a sick leave.
        $whole = NeodesRubrics::allows('S21.G00.06.003', $nature);
        $activity = null === $employer->nafCode ? null : NeodesText::reference(str_replace('.', '', $employer->nafCode), 5);
        $complement = NeodesText::address((string) $employer->street2, 50);
        $writer->open('S21.G00.06');
        $writer->put('001', $siren);
        $writer->put('002', $nic, $nic.', seul établissement');
        if ($whole) {
            $writer->put('003', $activity, $employer->nafCode);
            $address('004', '005', '006');
            $writer->put('007', $complement, $employer->street2);
        }
        if (null !== $month) {
            $writer->put('015', $employer->agreementCode, self::agreement($employer->agreementCode));
        }
        $writer->open('S21.G00.11');
        $writer->put('001', $nic);
        if ($whole) {
            $writer->put('002', $activity, $employer->nafCode);
        }
        $address('003', '004', '005');
        $writer->put('006', $complement, $employer->street2);
        if ($whole) {
            $writer->put('022', $employer->agreementCode, self::agreement($employer->agreementCode));
        }
        if ($whole && null === $activity) {
            $writer->omit('Le code APE de l’entreprise, absent de la fiche de la société', ['S21.G00.06.003', 'S21.G00.11.002']);
        }
    }

    /** What leaves at the due date: the Urssaf and the tax office in whole euros, the complementary retirement to the cent. */
    public static function payments(NeodesWriter $writer, MonthlyFilingContent $content): void
    {
        foreach ($content->payments as $payment) {
            $body = null === $payment->body ? null : $content->bodies[$payment->body] ?? null;
            $kind = $body?->kind;
            if (null !== $payment->body && !\in_array($kind, [PayrollBodyKind::Urssaf, PayrollBodyKind::Retirement], true)) {
                continue;
            }
            $amount = self::declared($payment, $kind);
            if ($amount->isNegative()) {
                $writer->omit('Un versement négatif : un organisme qui doit de l’argent à l’entreprise ne se paie pas', ['S21.G00.20.005']);
            }
            if (!$amount->isPositive()) {
                continue;
            }
            $writer->open('S21.G00.20');
            if (null === $payment->body) {
                $writer->put('001', 'DGFIP', 'Direction générale des finances publiques');
                $writer->put('002', 'DGFIP_PAS', 'Prélèvement à la source');
            } else {
                $writer->put('001', self::body($body->reference), \sprintf('%s, référence tenue dans le plan de paie', $body->name));
                if (PayrollBodyKind::Retirement === $kind) {
                    $writer->put('002', $content->employer->siret, 'SIRET de l’entreprise');
                }
            }
            $writer->put('005', (string) $amount->toDecimal()->toScale(2), FrenchFormat::amountInEuros($amount).($amount->equals($payment->amount) ? '' : \sprintf(', arrondi à l’euro de %s', FrenchFormat::amountInEuros($payment->amount))));
            $writer->date('006', $content->month);
            $writer->date('007', $content->payDay);
            $writer->put('010', '05', 'Prélèvement SEPA');
        }
    }

    /** The amount the file declares, rounded half up to the euro but for the complementary retirement. */
    private static function declared(FiledPayment $payment, ?PayrollBodyKind $kind): Money
    {
        return PayrollBodyKind::Retirement === $kind ? $payment->amount : Money::euros($payment->amount->toDecimal()->toScale(0, RoundingMode::HalfUp));
    }

    /** The identifier of a body, 14 characters at most: the reference of the plan de paie, its first words left out until it fits. */
    private static function body(string $reference): string
    {
        $words = array_values(array_filter(explode('-', NeodesText::reference($reference, 60)), static fn (string $word): bool => '' !== $word));
        while (\count($words) > 1 && \strlen(implode('-', $words)) > 14) {
            array_shift($words);
        }
        $identifier = substr(implode('-', $words), 0, 14);

        return \strlen($identifier) < 2 ? 'SIMULATION' : $identifier;
    }

    public static function agreement(string $code): string
    {
        return '9999' === $code ? 'Aucune convention collective' : 'Convention collective IDCC '.$code;
    }

    private static function rank(int $sequence, SocialFilingNature $nature): string
    {
        $rank = 1 === $sequence ? '1er' : $sequence.'e';

        return SocialFilingNature::Monthly === $nature ? $rank.' dépôt de DSN du mois civil' : $rank.' signalement du dossier';
    }
}
