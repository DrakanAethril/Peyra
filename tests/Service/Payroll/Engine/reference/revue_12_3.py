#!/usr/bin/env python3
"""Recalcul indépendant de l'étape 12.3 : la fin du CDD de Yanis Chabert (S011) et la provision pour congés
payés au 31/12/2026 de Menuiserie Vasseur, exercice 2026.

Ni le moteur de Peyra, ni les autres scripts de ce dossier, ni aucun fichier du dépôt ne sont lus ni importés. Le
contrat, les salaires et les jours de congé du cas sont recopiés à la main (fixtures/demo/employees.yaml, year.yaml,
payslips_2026.yaml) ; les règles et les taux, des textes et des paramètres officiels :

- indemnité de fin de contrat, 10 % de la rémunération brute totale versée (C. trav. L1243-8 ; service-public F40, relu
  le 2026-12-23) ; la convention 3222 ne la limite pas ;
- indemnité compensatrice de congés payés d'un CDD : au moins 10 % de la rémunération totale brute due pendant le
  contrat, indemnité de fin de contrat comprise (L1242-16), sinon le salaire des jours acquis (L3141-24), le plus
  favorable ; 2,5 jours ouvrables par mois (L3141-3) ;
- contribution au CPF des CDD, 1 % du brut (L6331-6) ;
- RGDU 2026 : C = 0,0200 + 0,3781 x [1/2 x (3 x SMIC / rémunération - 1)]^1,75, au plus 0,3981, quatre décimales, SMIC du
  1er janvier (1 823,03) toute l'année, régularisée sur les mois travaillés (entreprendre.service-public F24542, relu le
  2026-12-23) ; aucune des deux indemnités n'ajoute de SMIC ;
- CSG et CRDS sur 98,25 % du brut, plus la part patronale de santé (L136-1-1 ; urssaf.fr) ; net imposable : la part
  patronale de santé réintégrée (CGI art. 83, 1° quater) ; prélèvement à la source au taux par défaut, grille du
  1er mai 2025 puis du 1er mai 2026 (BOI-BAREME-000037, relu le 2026-12-23) ; CDD de six mois : pas d'abattement de
  contrat court ;
- cotisations 2026 (urssaf.fr, agirc-arrco.fr) : une ligne par cotisation, arrondie au centime.

La provision : les jours acquis et non pris au 31/12, salarié par salarié - 30 acquis au 31/05/2026 moins 17 en août et
6 en décembre, soit 7, et 17,5 depuis le 01/06 - payés au plus favorable du dixième et du salaire maintenu (L3141-24),
un jour de maintien valant 1/26 du salaire de décembre et de sa prime d'ancienneté ; la prime de vacances (3222,
art. 21), versée à l'occasion du départ en vacances, n'entre ni dans le dixième ni dans la provision ; charges à 43 %,
le taux de la provision d'ouverture (les cotisations patronales de 2026 avant réduction font 42,916 %).

Lancer : python3 -I tests/Service/Payroll/Engine/reference/revue_12_3.py
"""
from decimal import ROUND_HALF_UP, Decimal as D, getcontext

getcontext().prec = 50


def c(x):
    return x.quantize(D('0.01'), rounding=ROUND_HALF_UP)


# --- 1. Yanis Chabert, CDD du 01/04 au 30/09/2026, 1 950,00 par mois -----------------------------------------------
SALARY, SMIC, PMSS, HEALTH = D('1950.00'), D('1823.03'), D('4005'), D('28.00')
EMPLOYER = {'maladie': '13.00', 'accident du travail': '2.10', 'vieillesse plafonnée': '8.55', 'vieillesse déplafonnée': '2.11',
            'retraite T1': '4.72', 'CEG T1': '1.29', 'famille': '5.25', 'FNAL': '0.10', 'CSA': '0.30', 'chômage': '4.00',
            'AGS': '0.25', 'dialogue social': '0.016', 'formation': '0.55', "taxe d'apprentissage": '0.68'}
EMPLOYEE = {'vieillesse plafonnée': '6.90', 'vieillesse déplafonnée': '0.40', 'retraite T1': '3.15', 'CEG T1': '0.86'}
GRID_2025 = [(1620, '0'), (1683, '0.5'), (1791, '1.3'), (1911, '2.1'), (2042, '2.9'), (2151, '3.5'), (2294, '4.1'), (2714, '5.3'), (3107, '7.5'), (3539, '9.9')]
GRID_2026 = [(1635, '0'), (1698, '0.5'), (1807, '1.3'), (1928, '2.1'), (2060, '2.9'), (2170, '3.5'), (2315, '4.1'), (2738, '5.3'), (3135, '7.5'), (3571, '9.9'), (4019, '11.9')]


def reduction(gross, smic):
    step = (D(3) * smic / gross - 1) / 2
    k = D('0.0200') + D('0.3781') * step ** D('1.75') if step > 0 else D(0)
    k = min(k, D('0.3981')).quantize(D('0.0001'), rounding=ROUND_HALF_UP)
    return c(gross * k)


paid = SALARY * 6
fixed_term = c(paid * D('0.10'))
kept = c(SALARY * D(15) / D(26))
tenth = c((paid + fixed_term) * D('0.10'))
leave = max(kept, tenth)
print('== Chabert : rémunération du contrat', paid, '; fin de contrat', fixed_term, '; congés, maintien', kept, 'dixième', tenth, 'retenu', leave)

gross_to_date = smic_to_date = reduced = D(0)
year = {'brut': D(0), 'patronales': D(0), 'net': D(0), 'pas': D(0)}
for month in range(4, 10):
    gross = SALARY + (fixed_term + leave if 9 == month else D(0))
    gross_to_date += gross
    smic_to_date += SMIC
    assert gross_to_date <= PMSS * (month - 3), 'tout en tranche 1, plafond régularisé'
    now = reduction(gross_to_date, smic_to_date)
    month_reduction, reduced = now - reduced, now
    employer = {k: c(gross * D(r) / 100) for k, r in EMPLOYER.items()}
    employer['CPF-CDD'] = c(gross * D('0.01'))
    employee = {k: c(gross * D(r) / 100) for k, r in EMPLOYEE.items()}
    csg_base = c(gross * D('0.9825')) + HEALTH
    csg_out, csg_in, crds = c(csg_base * D('0.068')), c(csg_base * D('0.024')), c(csg_base * D('0.005'))
    withheld = sum(employee.values()) + HEALTH + csg_out + csg_in + crds
    taxable = gross - sum(employee.values()) - HEALTH - csg_out + HEALTH
    rate = next(D(r) for limit, r in (GRID_2025 if month < 5 else GRID_2026) if taxable < limit)
    tax = c(taxable * rate / 100)
    employers = sum(employer.values()) + HEALTH - month_reduction
    net = gross - withheld - tax
    for k, v in (('brut', gross), ('patronales', employers), ('net', net), ('pas', tax)):
        year[k] += v
    print('%02d/2026 brut %s ; salariales %s ; net avant impôt %s ; imposable %s x %s %% = %s ; net payé %s ; CPF-CDD %s ; réduction %s ; patronales %s ; coût %s' % (
        month, gross, withheld, gross - withheld, taxable, rate, tax, net, employer['CPF-CDD'], month_reduction, employers, gross + employers))
print('contrat :', ' ; '.join('%s %s' % kv for kv in year.items()), '; coût', year['brut'] + year['patronales'])

# --- 2. La provision pour congés payés au 31/12/2026 ----------------------------------------------------------------
# base mensuelle par mois de changement, prime d'ancienneté de l'entreprise, avantage en nature et complément
# conventionnel d'ancienneté, brut de juin à novembre 2025 (avant le dossier), heures d'absence d'août et de décembre.
MONTHS = ['2025-12'] + ['2026-%02d' % m for m in range(1, 13)]
STAFF = {
    'S001 Vasseur': ({'2025-12': '4650.00'}, '0', '322.50', '0', '29835.00', '105', '35', {}),
    'S002 Bonnet': ({'2025-12': '2350.00'}, '10', '0', '20.87', '15510.00', '105', '35', {}),
    'S003 Lefèvre': ({'2025-12': '2400.00'}, '3', '0', '0', '14400.00', '105', '35', {}),
    'S004 Marchand': ({'2025-12': '486.49', '2026-01': '492.22', '2026-04': '783.90', '2026-06': '802.82', '2026-09': '952.18'}, '0', '0', '0', '1459.47', '105', '35', {}),
    'S005 Roche': ({'2025-12': '2250.00', '2026-04': '2380.00'}, '10', '0', '0', '14850.00', '105', '35', {}),
    'S006 Brun': ({'2025-12': '1801.80', '2026-01': '1823.03', '2026-05': '1828.00', '2026-06': '1867.02', '2026-09': '1872.00'}, '0', '0', '0', '10810.80', '105', '35', {}),
    'S007 Gauthier': ({'2025-12': '1476.80'}, '7', '0', '0', '9481.08', '72', '32', {}),
    'S008 Benali': ({'2025-12': '2150.00'}, '6', '0', '0', '13674.00', '105', '35', {'2026-03': '8', '2026-10': '9'}),
    'S009 Fournier': ({'2025-12': '1801.80', '2026-01': '1823.03', '2026-05': '1824.00', '2026-06': '1867.02', '2026-09': '1868.00'}, '4', '0', '0', '11171.14', '105', '35', {}),
    'S010 Perrin': ({'2025-12': '2600.00'}, '5', '0', '0', '16302.00', '105', '35', {}),
}
totals = [D(0), D(0), D(0)]
print('== Provision : 7 jours de la période close, 17,5 de la période en cours')
for name, (bases, seniority, kind, agreement, before, august, december, overtime) in STAFF.items():
    acquired = D('22.5') if name.startswith('S004') else D(30)
    hours_of_month = D(104) if name.startswith('S007') else D('151.67')
    taken = {'2026-08': (D(august), D(17)), '2026-12': (D(december), D('5.5') if name.startswith('S004') else D(6))}
    base = D(0)
    closed, running = D(before), D(0)
    for month in MONTHS:
        base = D(bases[month]) if month in bases else base
        bonus = c(base * D(seniority) / 100)
        gross = base + bonus + D(kind) + (D(agreement) if month >= '2026-01' else D(0))
        if month in overtime:  # majorées de 25 % (L3121-36) sur le salaire horaire ; l'ancienneté ne paie pas le travail fourni
            hourly = (base / D('151.67')).quantize(D('0.0001'), rounding=ROUND_HALF_UP)
            gross += c(D(overtime[month]) * (hourly * D('1.25')).quantize(D('0.0001'), rounding=ROUND_HALF_UP))
        if month in taken:
            hours, days = taken[month]
            absence = c(base * hours / hours_of_month)
            gross += max(absence, c(closed * days / acquired / 10)) - absence  # sans la prime de vacances
        if month < '2026-06':
            closed += gross
        else:
            running += gross
    left = acquired - D(17) - taken['2026-12'][1]
    daily = (base + bonus + (D(agreement))) / 26
    old = max(c(closed * left / acquired / 10), c(daily * left))
    old_by = '-' if 0 == left else ('dixième' if c(closed * left / acquired / 10) >= c(daily * left) else 'maintien')
    new_tenth, new_kept = c(running / 10), c(daily * D('17.5'))
    new = max(new_tenth, new_kept)
    totals = [totals[0] + old, totals[1] + new, totals[2] + new_tenth]
    print('%-14s brut 2025-2026 %s, %s j : %s (%s) ; brut depuis juin %s, 17,5 j : dixième %s, maintien %s ; provision %s' % (name, closed, left, old, old_by, running, new_tenth, new_kept, old + new))
total = totals[0] + totals[1]
print('période close %s + période en cours %s = %s ; charges à 43 %% : %s' % (totals[0], totals[1], total, c(total * D('0.43'))))
print('le dixième seul de la période en cours (ce que montre l’écran) : %s ; avec Yanis Chabert payé jusqu’en décembre : %s' % (totals[2], totals[2] + c(SALARY * 7 / 10)))
