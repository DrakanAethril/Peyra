<?php

declare(strict_types=1);

namespace App\Service\Dossier\Build\Validation;

use App\Enum\Dossier\BuildChunkKind;
use App\Enum\Dossier\BuildGestureKind;
use App\Enum\Dossier\BuildRefusalCode;
use App\Enum\Payroll\Sex;
use App\Service\Dossier\Build\Format\BuildDocument;
use App\Service\Dossier\Build\Format\BuildFault;
use App\Service\Dossier\Build\Format\BuildRecord;

/**
 * Family 4 of the validator (conception § 17.4.2): every identifier a chunk writes is fictitious by construction -
 * SIREN, SIRET, IBAN, NIR, a foreign VAT number, an email address, a telephone number, the name of a social body - by
 * the rules of FictionalIdentifiers. Pure.
 */
final class BuildFictionRules
{
    public static function check(BuildDocument $document, BuildReferences $references): void
    {
        $record = $document->record;
        switch ($document->kind) {
            case BuildChunkKind::Company:
                self::company($record, $references);
                break;
            case BuildChunkKind::Opening:
                foreach ($record->optionalRecord('payroll')?->records('bodies') ?? [] as $i => $body) {
                    self::fault(BuildRefusalCode::Body, 'payroll.bodies['.$i.'].name', FictionalIdentifiers::bodyFault($body->text('name')));
                }
                foreach ($record->records('employees') as $i => $employee) {
                    self::employee($employee, 'employees['.$i.']');
                }
                break;
            case BuildChunkKind::Payroll:
                foreach ($record->records('hires') as $i => $hire) {
                    self::employee($hire, 'hires['.$i.']');
                }
                break;
            case BuildChunkKind::Missions:
                foreach ($record->records('missions') as $i => $mission) {
                    foreach (['setup', 'answer'] as $key) {
                        foreach ($mission->records($key) as $j => $gesture) {
                            if (BuildGestureKind::Hire->value === $gesture->text('gesture')) {
                                self::employee($gesture, 'missions['.$i.'].'.$key.'['.$j.']');
                            }
                        }
                    }
                }
                break;
            case BuildChunkKind::Scenario:
            case BuildChunkKind::Operations:
                break;
        }
    }

    private static function company(BuildRecord $record, BuildReferences $references): void
    {
        $company = $record->record('company');
        $siren = $company->text('siren');
        self::fault(BuildRefusalCode::Siren, 'company.siren', FictionalIdentifiers::sirenFault($siren));
        self::fault(BuildRefusalCode::Siret, 'company.nic', FictionalIdentifiers::siretFault($siren, $company->text('nic')));
        self::iban($company->optionalText('iban'), 'company.iban');
        foreach ($record->records('banks') as $i => $bank) {
            self::iban($bank->optionalText('iban'), 'banks['.$i.'].iban');
        }
        foreach ($record->records('third_parties') as $i => $thirdParty) {
            $at = 'third_parties['.$i.']';
            $value = $thirdParty->optionalText('siren');
            if (null !== $value) {
                self::fault(BuildRefusalCode::Siren, $at.'.siren', FictionalIdentifiers::sirenFault($value));
            }
            $value = $thirdParty->optionalText('vat');
            if (null !== $value) {
                self::fault(BuildRefusalCode::VatNumber, $at.'.vat', FictionalIdentifiers::vatFault($value, $thirdParty->optionalText('country')));
            }
            $value = $thirdParty->optionalText('email');
            if (null !== $value) {
                self::fault(BuildRefusalCode::Email, $at.'.email', FictionalIdentifiers::emailFault($value));
            }
            $value = $thirdParty->optionalText('phone');
            if (null !== $value) {
                self::fault(BuildRefusalCode::Phone, $at.'.phone', FictionalIdentifiers::phoneFault($value, $references->phoneRoots));
            }
        }
    }

    private static function employee(BuildRecord $employee, string $at): void
    {
        $sex = Sex::from($employee->text('sex'));
        self::fault(BuildRefusalCode::Nir, $at.'.nir', FictionalIdentifiers::nirFault($employee->text('nir'), $sex, $employee->date('birth_date')));
    }

    private static function iban(?string $iban, string $path): void
    {
        if (null !== $iban) {
            self::fault(BuildRefusalCode::Iban, $path, FictionalIdentifiers::ibanFault($iban));
        }
    }

    private static function fix(BuildRefusalCode $code): string
    {
        return match ($code) {
            BuildRefusalCode::Siren => 'Écris neuf chiffres commençant par 999 qui échouent au contrôle de Luhn (change le dernier chiffre au besoin).',
            BuildRefusalCode::Siret => 'Change le NIC : le SIRET, SIREN suivi du NIC, doit échouer au contrôle de Luhn.',
            BuildRefusalCode::Iban => 'Écris « FR00 » suivi de 23 chiffres ou lettres majuscules, sans espace.',
            BuildRefusalCode::Nir => 'Écris 1 (homme) ou 2 (femme), les deux derniers chiffres de l’année et le mois de naissance, puis la suite, et la clé 00.',
            BuildRefusalCode::VatNumber => 'Pour un tiers étranger, son préfixe de pays suivi de 9 seulement (`IT99999999999`) ; pour un tiers français, omets `vat`.',
            BuildRefusalCode::Email => 'Écris une adresse dont le domaine finit par .example (`compta@fournil.example`).',
            BuildRefusalCode::Phone => 'Omets le téléphone, ou prends-le dans les tranches réservées (reference_get, `fiction_rules`).',
            default => 'Nomme l’organisme « … (simulée) » ou « … (fictive) ».',
        };
    }

    private static function fault(BuildRefusalCode $code, string $path, ?string $message): void
    {
        if (null !== $message) {
            throw new BuildFault($code, $path, $message, self::fix($code));
        }
    }
}
