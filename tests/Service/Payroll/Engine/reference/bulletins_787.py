#!/usr/bin/env python3
"""Bulletins de référence des étapes 9B.3 et 9B.4 (IDCC 787), calculés à part du moteur de Peyra : la prime d'ancienneté par points
et le départ volontaire à la retraite. Le reste du bulletin (cotisations, net) est celui de bulletins_4_3c.py, écrit
d'après les textes ; ce script n'y change rien et n'en calcule que les deux montants propres à la convention.

Lancer : python3 -I tests/Service/Payroll/Engine/reference/bulletins_787.py

Règles, reprises du texte de base (copie éditée depuis Légifrance le 30/01/2019) et non du moteur :
- art. 5.1.2, prime annuelle : 3, 6, 9, 12 ou 15 fois la valeur du point de base après 3, 6, 9, 12 ou 15 ans, payée par fractions
  mensuelles (÷ 12, au centime) ; temps partiel au prorata de la durée du contrat ; aucune réduction pour une absence payée ni pour une
  absence non rémunérée de six jours ouvrables au plus dans le mois civil ; au-delà, réduite comme le salaire ;
- valeur du point de base : 127,83 (accord n° 47, au 01/01/2024), 131,54 (accord n° 48, au 01/03/2026) ;
- art. 6.2.4.1, départ volontaire : 1/2 mois du dernier salaire mensuel à 5 ans, plus 1/10 de mois par année complète au-delà de 5 ans ;
  dernier salaire brut, prime d'ancienneté comprise, sans l'indemnité compensatrice de congés payés. La plus forte de cette
  indemnité et de la légale (D1237-1) est due ;
- art. 7.3, maladie : « l'indemnité nette sera calculée pour compléter, à compter du quatrième jour calendaire d'absence, les
  indemnités journalières de la sécurité sociale jusqu'à concurrence du salaire net qu'aurait perçu l'intéressé s'il avait
  travaillé pendant la même période ». Le complément brut est donc celui dont le net à payer avant impôt est le net du même
  mois où les heures garanties auraient été travaillées, moins les IJSS nettes (CSG 6,2 %, CRDS 0,5 %) de ces jours.
"""
import importlib.util
from datetime import date, timedelta
from pathlib import Path

spec = importlib.util.spec_from_file_location('bulletins', Path(__file__).with_name('bulletins_4_3c.py'))
b = importlib.util.module_from_spec(spec)
spec.loader.exec_module(b)
D, r2 = b.D, b.r2

BEFORE_MARCH_2026, FROM_MARCH_2026 = D('127.83'), D('131.54')


def bonus(point, years):
    reached = [t for t in (3, 6, 9, 12, 15) if years >= t]
    return r2(point * max(reached) / 12) if reached else D(0)


def departure(last_salary, years):
    return D(0) if years < 5 else r2(last_salary * (5 + (years - 5)) / 10)


legal_only = b.indemnity


def indemnity(year, sev, salary):
    """Sous 787, le départ versé est la plus forte des deux ; soumis en entier comme le légal, dont il prend le régime."""
    if sev.get('agreement') != '787':
        return legal_only(year, sev, salary)
    years = b.months_between(sev['hired'], sev['last_day'] + timedelta(days=1)) // 12
    legal = legal_only(year, {k: v for k, v in sev.items() if k != 'agreement'}, salary)['amount']
    conventional = departure(D(sev['last_salary']), years)
    print('== départ :', years, 'ans ; légale', legal, 'conventionnelle', conventional)
    # Le régime d'un départ ne lit que son montant : la moitié sur les deux mois légaux de trente ans le redonne.
    return legal_only(year, dict(kind='departure', reference=str(max(legal, conventional) / 2), hired=date(1980, 1, 1), last_day=sev['last_day']), salary)


b.indemnity = indemnity


def guaranteed(name, case, hours, ijss, codes, legal=None):
    """Essaie chaque centime en montant (pas de dichotomie) : le premier brut dont le net atteint la garantie."""
    worked = b.payslip({**case, 'sick_hours': str(D(case['sick_hours']) - D(hours))})
    target = worked['before_tax'] - b.ijss_net(D(ijss))
    full = r2(D(hours) * b.r4(D(case['salary']) / D('151.67')))
    paying = lambda gross: {**case, 'agreement_sick': (('1221', hours, '100', str(full - gross)),)}
    gross = D(0)
    while b.payslip(paying(gross))['before_tax'] < target:
        gross += D('0.01')
    # La loi est un minimum : ce qu'elle paie des mêmes jours (heures à 90 %, IJSS de ces jours), s'il est plus élevé.
    if legal is not None:
        law = max(D(0), r2(D(legal[0]) * b.r4(b.r4(D(case['salary']) / D('151.67')) * D('0.90'))) - D(legal[1]))
        print('== loi, mêmes jours', law, '; garantie', gross)
        gross = max(gross, law)
    print('== garantie :', name, '; net garanti', worked['before_tax'], '; IJSS nettes', b.ijss_net(D(ijss)), '; net visé', target,
          '; complément', gross, '; heures à 100 %', full, '; 100 % du brut moins IJSS brutes', full - D(ijss))
    return b.show(name, paying(gross), codes)

if __name__ == '__main__':
    for point in (BEFORE_MARCH_2026, FROM_MARCH_2026):
        print('point', point, [(y, str(point * y), str(bonus(point, y))) for y in (3, 6, 9, 12, 15)])
    # 1. Trois ans, janvier 2026, 2 950,00 ; PAS 6,0 %.
    b.show('3 ans, janvier 2026', dict(year=2026, salary='2950.00', agreement_seniority=str(bonus(BEFORE_MARCH_2026, 3)), pas='6.0'), ['1015', '2900'])
    # 2. Quinze ans, mars 2026, 2 650,00 ; PAS 5,1 %.
    full = bonus(FROM_MARCH_2026, 15)
    b.show('15 ans, mars 2026', dict(year=2026, salary='2650.00', agreement_seniority=str(full), pas='5.1'), ['1015', '2900'])
    # 3. Temps partiel de 121,33 h, onze ans, mars 2026, 1 984,00 ; PAS 2,1 %.
    b.show('Temps partiel, 9 ans atteints, mars 2026', dict(year=2026, salary='1984.00', hours='121.33',
                                                          agreement_seniority=str(bonus(FROM_MARCH_2026, 9)), pas='2.1'), ['1015', '2900'])
    # 4. Le 2 avec quatre jours sans solde (28 h, 4 jours entiers) : prime entière.
    b.show('Quatre jours sans solde, mars 2026', dict(year=2026, salary='2650.00', agreement_seniority=str(full), pas='5.1', days_in_month='31',
                                                    unpaid_hours='28', unpaid_days='4'), ['1015', '1200', '2200', '2900'])
    # 5. Le 2 avec huit jours sans solde (56 h ; du lundi 9 au mercredi 18 mars, dix jours calendaires) : prime réduite de 56 ÷ 151,67.
    reduced = full - r2(full * 56 / D('151.67'))
    b.show('Huit jours sans solde, mars 2026', dict(year=2026, salary='2650.00', agreement_seniority=str(reduced), pas='5.1', days_in_month='31',
                                                  unpaid_hours='56', unpaid_days='10'), ['1015', '1200', '2200', '2900'])
    # 5 bis. Le même au taux horaire réel du mois : 22 jours ouvrés de 7 h, 154 h.
    print('== horaire réel : prime', full - r2(full * 56 / 154), 'absence', r2(56 * b.r4(D('2650') / 154)))
    # 6. Départ à la retraite à 25 ans, 30/09/2026, embauche le 11/06/2001, 2 100,00 ; salaire de référence légal 2 200,00 ; PAS 4,3 %.
    b.show('Départ à 25 ans, septembre 2026', dict(year=2026, salary='2100.00', agreement_seniority=str(full), pas='4.3', severance=dict(
        kind='departure', agreement='787', reference='2200.00', last_salary=str(D('2100') + full), hired=date(2001, 6, 11),
        last_day=date(2026, 9, 30))), ['1015', '1520', '2830', '2900'])
    # 7. Arrêt du 07/04 au 24/04/2026, 15 ans d'ancienneté, 2 650,00 : 14 jours ouvrés (98 h) ; carence les 7, 8 et 9 ; garantie
    #    du 10 au 24 (15 jours, 11 ouvrés, 77 h) ; IJSS 15 × 41,95 = 629,25 ; PAS 5,1 %.
    april = dict(year=2026, salary='2650.00', agreement_seniority=str(full), pas='5.1', sick_hours='98')
    shown = ['1015', '1210', '1220', '1221', '1225', '2900']
    guaranteed('Arrêt du 7 au 24 avril 2026', april, '77', '629.25', shown, ('63', '461.45'))
    # 7 bis. Le même, IJSS pas encore saisies : le complément rend le salaire entier des 77 h.
    guaranteed('Avril 2026, sans IJSS', april, '77', '0', shown)
    # 7 ter. Des IJSS plus fortes que le net des jours garantis : aucun complément.
    guaranteed('Avril 2026, IJSS fortes', april, '77', '1500.00', shown)
    # 8. Mai 2026 (31 jours) d'un arrêt du 07/04 au 22/05 : la garantie finit au 30e jour de l'arrêt, le 6 mai (4, 5 et 6 : 21 h, IJSS
    #    6 × 41,95 = 251,70) ; la loi ensuite, 90 % du 7 au 22 (10 jours ouvrés, 70 h, IJSS 16 × 41,95 = 671,20). Fériés : 1er, 8, 14.
    guaranteed('Mai 2026, garantie puis loi', dict(year=2026, salary='2650.00', agreement_seniority=str(full), pas='5.1', days_in_month='31',
                                                  sick_hours='91', maintained_hours='70', ijss='671.20'), '21', '251.70', shown, ('21', '251.70'))
