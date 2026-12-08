#!/usr/bin/env python3
"""Recalcul indépendant des bulletins sous convention collective (lot 9) - section IDCC 3222 (étape 9A.16).

Écrit pour le contrôle : ni le moteur de Peyra, ni les fichiers de config/ (millésimes, conventions), ni les
scripts de référence déjà présents dans ce dossier ne sont lus ni importés, ni aucun fichier du dépôt. Les valeurs
de la convention sont recopiées à la main des textes publiés sur Légifrance, relus valeur par valeur le
8 décembre 2026 (adresse à côté de chaque valeur) ; les valeurs sociales sont celles des sources officielles
(urssaf.fr, agirc-arrco.fr, service-public.gouv.fr, Légifrance), déjà relues aux contrôles 4.7a et 4.9 et
réécrites ici. Python, décimal exact.

Chaque bulletin est pris seul (premier bulletin de l'année : ni cumul ni régularisation) dans Menuiserie
Vasseur (8,69 salariés, accident du travail 2,10 %, pas de versement mobilité, complémentaire santé 28,00 € de
chaque côté, prévoyance des cadres 1,50 % de la tranche 1 à la charge de l'employeur), 151,67 h, 35 h sur cinq
jours du lundi au vendredi.

Convention collective nationale des menuiseries, charpentes et constructions industrialisées et portes planes
du 19 janvier 2017 (IDCC 3222), https://www.legifrance.gouv.fr/conv_coll/id/KALICONT000038723112 :

- minima mensuels (art. 19 et accords de salaires) : grille du 01/03/2025 (accord du 29/01/2025, KALITEXT000051664914),
  du 01/05/2026 (accord du 08/04/2026, KALITEXT000054825878), du 01/09/2026 (accord du 17/06/2026,
  KALITEXT000055101097) ; au prorata des heures du contrat, comparés au salaire de base ;
- prime d'ancienneté (art. 20, annexe I des mêmes accords, inchangée depuis le 01/03/2025) : montant mensuel du
  dernier seuil atteint (3, 6, 9, 12, 15 ans), rien pour les cadres ; le dossier garde sa prime d'usage (1010,
  un pourcentage du salaire), la convention ne paie que ce qui manque (1015) ;
- prime de vacances (art. 21) : « 20 % de l'indemnité de congés payés » (KALISCTA000035512349) ;
- jour férié travaillé (art. 25) : heures « majorées de 100 % du taux horaire habituel », sans cumul avec les
  heures supplémentaires (KALISCTA000035512350) ;
- maladie (art. 35 ouvriers et employés, 35 bis techniciens et agents de maîtrise, 36 cadres ;
  KALISCTA000035512352) : un an d'ancienneté ; ouvriers « à partir du 4e jour habituellement travaillé dans
  l'entreprise », TAM et cadres sans carence ; de 1 à 5 ans 45 jours à 100 % puis 45 à 75 %, au-delà 90 puis 60 ;
  150 jours au plus sur douze mois ; cadres 3 mois à 100 % puis 3 mois à 50 %, « chacune de ces périodes de 3
  mois est augmentée de 1 mois par 5 années de présence », six mois au plus (un mois = 30 jours) ; IJSS
  déduites ; jamais plus que « la rémunération nette » qu'aurait perçue le salarié ;
- licenciement (art. 50, KALISCTA000035512357) : huit mois d'ancienneté à la notification ; 1/5 de mois par année
  pour les dix premières, 1/3 de la 11e à la 20e incluse, 1/2 au-delà ; douze mois au plus ; salaire de référence
  le meilleur du 1/12 des douze mois et du 1/3 des trois mois ; le plus favorable de la légale et de la
  conventionnelle ;
- départ volontaire à la retraite (art. 51) : dix ans au moins ; 1 mois à 10 ans, 1,5 à 15, 2,5 à 20, 4 à 30.

Règles du code du travail et de la sécurité sociale (rédigées ici) :

- maintien légal (L1226-1, D1226-1 à D1226-4) : un an d'ancienneté, carence de sept jours calendaires, 30 jours à
  90 % puis 30 jours aux deux tiers, chacun augmenté de 10 jours par période entière de cinq ans au-delà de la
  première année, 90 jours au plus ; pour chaque jour de l'arrêt le taux le plus élevé des deux régimes est retenu
  (le légal à égalité) ; les heures maintenues sont celles des jours du lundi au vendredi ;
- heures d'absence et de congé (choix du bulletin, 2026-12-08) : « horaire mensuel moyen », salaire ÷ 151,67 ;
  « horaire réel du mois », salaire ÷ (jours du lundi au vendredi du mois, hors jours fériés - tous chômés, décision
  de l'utilisateur du 2026-12-08 ; les onze de L3133-1 -, × 7 h) ; taux à quatre
  décimales ; le maintien est payé au même taux ; ligne = heures × taux arrondie au centime ;
- indemnité de congés payés (L3141-24) : la plus forte du maintien et du dixième (salaire de la période de
  référence × jours pris ÷ jours acquis, arrondi, × 10 %) ;
- plafond au net : net avant impôt du mois + IJSS nettes (CSG 6,2 %, CRDS 0,5 %, chaque part arrondie) au plus le
  net avant impôt du même mois sans l'arrêt ; l'excédent est retiré du seul maintien conventionnel, au centime ;
- indemnité légale de licenciement (R1234-2) : 1/4 de mois par année jusqu'à dix ans, 1/3 au-delà, mois complets
  au prorata, ancienneté au dernier jour du contrat ; même lecture des années pour la conventionnelle ; une
  indemnité de licenciement au plus égale au montant conventionnel est exonérée d'impôt et de cotisations (dans
  deux PASS) et n'entre pas dans l'assiette de la CSG (L136-1-1 III 5°) : versée hors du brut ;
- indemnité légale de départ (D1237-1) : 1/2 mois à 10 ans, 1 à 15, 1,5 à 20, 2 à 30 ; soumise et imposable, CSG
  sans abattement ;
- apprenti (D6222-26) : de 21 à 25 ans, 61 % la deuxième année, du plus élevé du SMIC et du minimum conventionnel
  de l'emploi visé ; contrat conclu depuis le 01/03/2025 : cotisations salariales et CSG/CRDS sur la part au-delà
  de 50 % du SMIC du mois, salaire exonéré d'impôt dans la limite du SMIC annuel ;
- mois incomplet (embauche) : jours hors contrat au taux journalier salaire ÷ jours du mois, plafond au prorata des
  jours calendaires ;
- cotisations : chaque part arrondie au centime ; tranche 1 jusqu'au plafond, tranche 2 de 1 à 8 plafonds,
  chômage, AGS et Apec jusqu'à 4 plafonds, CET sur T1 + T2 au-delà du plafond ; CSG et CRDS sur 98,25 % du brut
  (4 plafonds) plus les parts patronales de prévoyance et de santé, une indemnité de rupture sans abattement ;
- réduction générale : 2025, C = T ÷ 0,6 × (1,6 × SMIC ÷ R − 1), T 0,3193 depuis le 01/05/2025 ; 2026 (dégressive
  unique), C = 0,02 + 0,3781 × [½ × (3 × SMIC ÷ R − 1)]^1,75, au plus 0,3981, SMIC du 1er janvier ; C à quatre
  décimales ; le SMIC est corrigé par salaire dû ÷ salaire du mois entier en cas d'absence, d'arrêt ou d'entrée en
  cours de mois (le maintien compte, les congés payés et les primes non) ;
- net social = brut − cotisations salariales ; net imposable = net social + CSG non déductible + CRDS + part
  patronale de santé ; impôt = net imposable × taux transmis ; net payé = net social − impôt − avantage en nature
  + indemnité versée hors du brut ; coût = brut + cotisations patronales, réduction déduite.

Lancer : python3 -I tests/Service/Payroll/Engine/reference/revue_conventions.py
IndependentAgreementRecalculationTest compare le moteur aux montants que ce script imprime.
"""

from datetime import date, timedelta
from decimal import ROUND_HALF_UP, Decimal as D, getcontext

getcontext().prec = 50
CENT = D('0.01')
FOUR = D('0.0001')
HOURS = D('151.67')
DAY_HOURS = D('7')
HEALTH = D('28.00')
AT_RATE = D('2.10')

# SMIC mensuel (151,67 h) : 1 801,80 depuis le 01/11/2024, 1 823,03 au 01/01/2026, 1 867,02 au 01/06/2026
# (service-public.gouv.fr F2300) ; plafond mensuel (urssaf.fr) ; vieillesse déplafonnée patronale ; PASS.
YEAR = {
    2025: {'pmss': D('3925'), 'pass': D('47100'), 'smic_jan': D('1801.80'), 'uncapped_er': D('2.02')},
    2026: {'pmss': D('4005'), 'pass': D('48060'), 'smic_jan': D('1823.03'), 'uncapped_er': D('2.11')},
}
ANNUAL_SMIC_2026 = D('21876')


def smic_of_month(day):
    return D('1867.02') if day >= date(2026, 6, 1) else D('1823.03') if day.year == 2026 else D('1801.80')


# --- IDCC 3222 -----------------------------------------------------------------------------------------------
# Minima mensuels (151,67 h), art. 19 : accords cités en tête, relus sur Légifrance le 08/12/2026.
MINIMA = {
    date(2025, 3, 1): {'N2E2': D('1807'), 'N3E1': D('1821'), 'N4E2': D('1882'), 'TAM-N5E3': D('2053'), 'TAM-N6E1': D('2242'), 'C-N8E1': D('3296')},
    date(2026, 5, 1): {'N1': D('1824'), 'N2E2': D('1828'), 'N3E1': D('1842'), 'N3E2': D('1848'), 'N4E2': D('1901'), 'N4E3': D('1925'), 'TAM-N5E3': D('2071'), 'TAM-N6E1': D('2262'), 'C-N8E1': D('3326')},
    date(2026, 9, 1): {'N1': D('1868'), 'N2E2': D('1872'), 'N3E1': D('1886'), 'N3E2': D('1892'), 'N4E2': D('1939'), 'N4E3': D('1964'), 'TAM-N5E3': D('2112'), 'TAM-N6E1': D('2285'), 'C-N8E1': D('3326')},
}
# Les niveaux de 2025 à avril 2026 : la grille du 01/03/2025 (complétée des niveaux utilisés ici).
MINIMA[date(2025, 3, 1)] |= {'N1': D('1802'), 'N3E2': D('1830'), 'N4E3': D('1908')}

# Prime d'ancienneté, art. 20, annexe I (3, 6, 9, 12, 15 ans), base 151,67 h ; aucune grille pour les cadres.
SENIORITY = {
    'N1': ['36.44', '72.89', '109.33', '145.79', '182.23'],
    'N2E2': ['37.72', '75.42', '113.14', '150.86', '188.57'],
    'N3E1': ['38.66', '77.31', '115.98', '154.66', '193.30'],
    'N3E2': ['38.97', '77.96', '116.94', '155.91', '194.88'],
    'N4E2': ['40.87', '81.75', '122.63', '163.50', '204.37'],
    'N4E3': ['41.51', '83.02', '124.52', '166.03', '207.53'],
    'TAM-N5E3': ['51.17', '102.34', '153.51', '204.69', '255.87'],
    'TAM-N6E1': ['56.06', '112.09', '168.14', '224.19', '280.23'],
}
HOLIDAY_BONUS = D('20')          # art. 21
HOLIDAY_WORKED = D('100')        # art. 25
# Maladie, art. 35, 35 bis, 36 : (carence en jours habituellement travaillés, [(de, à) ans → [(jours, taux)]], plafond).
SICK = {
    'workers': (3, [((1, 5), [(45, D('100')), (45, D('75'))]), ((5, None), [(90, D('100')), (60, D('75'))])], 150),
    'supervisors': (0, [((1, 5), [(45, D('100')), (45, D('75'))]), ((5, None), [(90, D('100')), (60, D('75'))])], 150),
    'executives': (0, [((1, 5), [(90, D('100')), (90, D('50'))]), ((5, 10), [(120, D('100')), (120, D('50'))]),
                       ((10, 15), [(150, D('100')), (150, D('50'))]), ((15, None), [(180, D('100')), (180, D('50'))])], None),
}


def cents(x):
    return x.quantize(CENT, rounding=ROUND_HALF_UP)


def four(x):
    return x.quantize(FOUR, rounding=ROUND_HALF_UP)


def part(base, rate):
    return cents(base * rate / 100)


def d(text):
    return date.fromisoformat(text)


def days_in_month(day):
    nxt = date(day.year + (day.month == 12), day.month % 12 + 1, 1)
    return (nxt - timedelta(days=1)).day


def months_between(start, end):
    """Mois complets de start (inclus) à end (exclu)."""
    months = (end.year - start.year) * 12 + end.month - start.month
    if end.day < start.day:
        months -= 1
    return months


def weekdays(first, last):
    """Jours du lundi au vendredi de first à last inclus."""
    return [first + timedelta(days=i) for i in range((last - first).days + 1) if (first + timedelta(days=i)).weekday() < 5]


def easter(year):
    """Dimanche de Pâques, calendrier grégorien (algorithme de Gauss, forme de Lichtenberg)."""
    k = year // 100
    m = 15 + (3 * k + 3) // 4 - (8 * k + 13) // 25
    s = 2 - (3 * k + 3) // 4
    a = year % 19
    dd = (19 * a + m) % 30
    r = (dd + a // 11) // 29
    og = 21 + dd - r
    sz = 7 - (year + year // 4 + s) % 7
    oe = 7 - (og - sz) % 7
    return date(year, 3, 1) + timedelta(days=og + oe - 1)


def public_holidays(year):
    """Les onze jours fériés de L3133-1 (hors Alsace-Moselle)."""
    sunday = easter(year)
    fixed = [(1, 1), (5, 1), (5, 8), (7, 14), (8, 15), (11, 1), (11, 11), (12, 25)]
    return {date(year, mo, da) for mo, da in fixed} | {sunday + timedelta(days=n) for n in (1, 39, 50)}


def hourly(salary, day, method):
    if method == 'average_hours':
        return four(salary / HOURS)
    first = day.replace(day=1)
    worked = [x for x in weekdays(first, day.replace(day=days_in_month(day))) if x not in public_holidays(day.year)]
    return four(salary / (len(worked) * DAY_HOURS))


def minimum(level, day):
    grid = max(start for start in MINIMA if start <= day)
    return MINIMA[grid][level]


def seniority_bonus(level, hired, day, company):
    """1015 : le montant conventionnel du dernier seuil atteint au jour du bulletin, moins la prime d'usage."""
    years = months_between(hired, day + timedelta(days=1)) // 12
    reached = [i for i, threshold in enumerate([3, 6, 9, 12, 15]) if years >= threshold]
    if level not in SENIORITY or not reached:
        return D(0)
    return max(D(0), D(SENIORITY[level][reached[-1]]) - company)


# --- Maintien maladie, jour par jour --------------------------------------------------------------------------
def legal_schedule(months):
    if months < 12:
        return []
    days = min(90, 30 + 10 * ((months // 12 - 1) // 5))
    return [(days, D('90'), '1220'), (days, D(2) * 100 / 3, '1225')]


def agreement_schedule(category, months):
    carence, bands, cap = SICK[category]
    if months < 12:
        return carence, [], cap
    years = months // 12
    for (low, high), periods in bands:
        if years >= low and (high is None or years < high):
            return carence, [(days, rate, '1221' if i == 0 else '1226') for i, (days, rate) in enumerate(periods)], cap
    return carence, [], cap


def run(periods, waiting, worked_waiting, cap, first, last):
    """Le droit d'un régime pour chaque jour : rien pendant la carence, puis la première période qui a des jours."""
    left = [days for days, _, _ in periods]
    rights, waited, day = [], 0, first
    while day <= last:
        right = None
        if waited >= waiting:
            for i, (_, rate, code) in enumerate(periods):
                if left[i] > 0 and (cap is None or cap > 0):
                    left[i] -= 1
                    cap = None if cap is None else cap - 1
                    right = (rate, code)
                    break
        if not worked_waiting or day.weekday() < 5:
            waited += 1
        rights.append((day, right))
        day += timedelta(days=1)
    return rights


def sick_hours(category, hired, first, last):
    """Les heures de chaque rubrique de maintien : le taux le plus élevé du jour, les jours du lundi au vendredi."""
    months = months_between(hired, first)
    legal = run(legal_schedule(months), 7, False, None, first, last)
    carence, periods, cap = agreement_schedule(category, months)
    agreement = run(periods, carence, True, cap, first, last)
    hours = {}
    for (day, l_right), (_, a_right) in zip(legal, agreement):
        kept = a_right if a_right and (not l_right or a_right[0] > l_right[0]) else l_right
        if kept and day.weekday() < 5:
            hours[kept[1]] = hours.get(kept[1], D(0)) + DAY_HOURS
    return hours, D(len(weekdays(first, last))) * DAY_HOURS


# --- Le bulletin ------------------------------------------------------------------------------------------------
def contributions(day, lines, executive=False, apprentice=False, present=None, smic_due=None, salary=None, rupture=D(0)):
    """Cotisations, réduction générale et nets d'un brut ; rupture = indemnité soumise comprise dans le brut."""
    year = day.year
    y = YEAR[year]
    month_days = days_in_month(day)
    present = month_days if present is None else present
    pmss = y['pmss'] if present == month_days else cents(y['pmss'] * present / month_days)
    gross = sum(lines.values(), D(0))
    t1 = min(gross, pmss)
    t2 = max(D(0), min(gross, 8 * pmss) - pmss)
    four_ceilings = min(gross, 4 * pmss)
    smic = y['smic_jan'] if smic_due is None else cents(y['smic_jan'] * smic_due / salary)
    smic_2025 = year == 2025

    employee, employer = [], []
    if smic_2025:
        employer.append(part(gross, D('7.00') if gross <= cents(smic * D('2.25')) else D('13.00')))
        employer.append(part(gross, D('3.45') if gross <= cents(smic * D('3.3')) else D('5.25')))
    else:
        employer += [part(gross, D('13.00')), part(gross, D('5.25'))]
    unemployment = D('4.00') if day >= date(2025, 5, 1) else D('4.05')
    provident = part(t1, D('1.50')) if executive else D(0)
    employer += [provident, HEALTH, part(gross, AT_RATE), part(t1, D('8.55')), part(gross, y['uncapped_er']), part(t1, D('4.72')),
                 part(t1, D('1.29')), part(four_ceilings, unemployment), part(four_ceilings, D('0.25')), part(gross, D('0.30')),
                 part(t1, D('0.10')), part(gross, D('0.016')), part(gross, D('0.55')), part(gross, D('0.68'))]
    # Apprenti : les parts salariales sur ce qui dépasse 50 % du SMIC du mois.
    base = max(D(0), gross - cents(smic_of_month(day) / 2)) if apprentice else gross
    e_t1 = min(base, pmss)
    employee += [HEALTH, part(e_t1, D('6.90')), part(base, D('0.40')), part(e_t1, D('3.15')), part(e_t1, D('0.86'))]
    if t2 > 0:
        employee += [part(t2, D('8.64')), part(t2, D('1.08')), part(t1 + t2, D('0.14'))]
        employer += [part(t2, D('12.95')), part(t2, D('1.62')), part(t1 + t2, D('0.21'))]
    if executive:
        employee.append(part(four_ceilings, D('0.024')))
        employer.append(part(four_ceilings, D('0.036')))
    salary_gross = base - rupture
    abated = min(salary_gross, 4 * pmss)
    csg_base = cents(abated * D('0.9825') + salary_gross - abated) + provident + HEALTH
    csg_ded, csg_non, crds = part(csg_base, D('6.80')), part(csg_base, D('2.40')), part(csg_base, D('0.50'))
    r_ded, r_non, r_crds = part(rupture, D('6.80')), part(rupture, D('2.40')), part(rupture, D('0.50'))
    employee += [csg_ded, csg_non, crds, r_ded, r_non, r_crds]

    if gross <= 0:
        c = D(0)
    elif smic_2025:
        t = D('0.3193') if day >= date(2025, 5, 1) else D('0.3194')
        c = min(max(four(t / D('0.6') * (D('1.6') * smic / gross - 1)), D(0)), t)
    elif gross >= 3 * smic:
        c = D(0)
    else:
        x = (3 * smic / gross - 1) / 2
        c = min(four(D('0.02') + D('0.3781') * (D('1.75') * x.ln()).exp()), D('0.3981'))
    reduction = cents(gross * c)
    employee_total = sum(employee, D(0))
    net_social = gross - employee_total
    return {
        'gross': gross, 'reduction': reduction, 'smic': smic, 'c': c,
        'employee': employee_total, 'employer': sum(employer, D(0)) - reduction,
        'net_social': net_social, 'net_taxable': net_social + csg_non + crds + r_non + r_crds + HEALTH,
    }


def payslip(name, day, salary, lines, executive=False, apprentice=False, rate=None, present=None, smic_due=None,
            rupture=D(0), outside=D(0), benefit=D(0), extra=None):
    f = contributions(day, lines, executive, apprentice, present, smic_due, salary, rupture)
    net_taxable = f['net_taxable']
    exempt = D(0)
    if apprentice:
        exempt = min(net_taxable, ANNUAL_SMIC_2026)
        net_taxable -= exempt
    tax = cents(D(0)) if rate is None else part(net_taxable, rate)
    return {
        'name': name, 'day': day, 'lines': {code: amount for code, amount in lines.items() if amount != 0},
        'gross': f['gross'], 'reduction': f['reduction'], 'c': f['c'], 'smic': f['smic'], 'outside': outside,
        'figures': [f['employee'], f['employer'], f['net_social'], net_taxable, tax,
                    f['net_social'] - tax - benefit + outside, f['gross'] + f['employer']],
        'exempt': exempt, **(extra or {}),
    }


def ijss_net(amount):
    return amount - part(amount, D('6.2')) - part(amount, D('0.5'))


def capped(day, salary, base_lines, kept_code, executive=False):
    """Le maintien conventionnel plafonné : le plus grand montant (au centime) qui laisse le net + IJSS nettes au plus
    le net du mois sans l'arrêt (absence et maintien retirés)."""
    lines = dict(base_lines)
    ijss = lines.pop('_ijss')
    without = {code: amount for code, amount in lines.items() if code not in ('1210', '1220', '1221', '1225', '1226')}
    reference = contributions(day, without, executive)['net_social']
    high = lines[kept_code]

    def fits(amount):
        trial = dict(lines) | {kept_code: amount}
        return contributions(day, trial, executive)['net_social'] + ijss_net(ijss) <= reference

    if fits(high):
        return lines
    low = D(0)
    while high - low > CENT:
        mid = cents((low + high) / 2)
        if mid in (low, high):
            break
        low, high = (mid, high) if fits(mid) else (low, mid)
    return lines | {kept_code: high if fits(high) else low}


CASES = []

# 1-2. Claire Bonnet (TAM-N5E3, embauchée le 04/01/2010, 2 350,00, prime d'usage 10 % = 235,00 ; conventionnelle à 15
#      ans 255,87, complément 20,87) : congés d'août (105 h, 17 jours ouvrables sur 30) puis de décembre (35 h, 6 sur
#      30), salaire de la période de référence 31 124,35 ; août à l'horaire moyen, décembre à l'horaire réel.
for day, hours, taken, method in [('2026-08-31', D('105'), D('17'), 'average_hours'), ('2026-12-31', D('35'), D('6'), 'real_hours')]:
    day, salary, company = d(day), D('2350.00'), D('235.00')
    h = hourly(salary, day, method)
    kept, tenth = cents(hours * h), cents(cents(D('31124.35') * taken / 30) * D('0.10'))
    pay = max(kept, tenth)
    lines = {'1000': salary, '1010': company, '1015': seniority_bonus('TAM-N5E3', d('2010-01-04'), day, company),
             '1300': -kept, '1310': pay, '1350': part(pay, HOLIDAY_BONUS)}
    CASES.append(payslip(f'Claire Bonnet, {day:%m/%Y}', day, salary, lines, rate=D('4.1'), extra={'hourly': h}))

# 3. Kevin Brun (N2E2, embauché le 04/03/2024, moins de trois ans) au minimum du 01/09/2026 : 1 872,00 contre un SMIC
#    de 1 867,02 - la convention s'applique.
day = d('2026-09-30')
CASES.append(payslip('Kevin Brun, 09/2026', day, D('1872.00'), {'1000': D('1872.00'), '1015': seniority_bonus('N2E2', d('2024-03-04'), day, D(0))},
                     rate=D('0'), extra={'minimum': minimum('N2E2', day), 'smic_month': smic_of_month(day)}))

# 4-5. Damien Fournier (N1, embauché le 11/10/2021, 1 868,00, prime d'usage 4 % = 74,72 qui couvre 36,44), arrêt du 12
#      au 21/10/2026 (mission M4-A) : 56 h d'absence, IJSS brutes 214,90 ; à l'horaire moyen puis à l'horaire réel.
for method in ['average_hours', 'real_hours']:
    day, salary, company = d('2026-10-31'), D('1868.00'), D('74.72')
    h = hourly(salary, day, method)
    kept_hours, absent = sick_hours('workers', d('2021-10-11'), d('2026-10-12'), d('2026-10-21'))
    lines = {'1000': salary, '1010': company, '1015': seniority_bonus('N1', d('2021-10-11'), day, company), '1210': -cents(absent * h)}
    for code, rate in [('1220', D('90')), ('1221', D('100'))]:
        if code in kept_hours:
            lines[code] = max(D(0), cents(kept_hours[code] * four(h * rate / 100)) - (D('214.90') if code == '1221' else D(0)))
    lines = capped(day, salary, lines | {'_ijss': D('214.90')}, '1221')
    due = salary + lines['1210'] + lines.get('1220', D(0)) + lines.get('1221', D(0))
    CASES.append(payslip(f'Damien Fournier, 10/2026, {method}', day, salary, lines, rate=D('0.5'), smic_due=due, extra={'hours': kept_hours, 'hourly': h}))

# 6. Thomas Lefèvre (N3E2, embauché le 01/12/2022, 2 400,00, prime d'usage 3 % = 72,00) travaille 7 h le 14/07/2026.
day, salary = d('2026-07-31'), D('2400.00')
CASES.append(payslip('Thomas Lefèvre, 14 juillet travaillé', day, salary,
                     {'1000': salary, '1010': D('72.00'), '1015': seniority_bonus('N3E2', d('2022-12-01'), day, D('72.00')),
                      '1150': cents(7 * four(hourly(salary, day, 'average_hours') * HOLIDAY_WORKED / 100))}, rate=D('3.5')))

# 7. Élodie Masson (TAM-N6E1), embauchée le 15/06/2026 à 2 500,00 (mission M4-B) : 14 jours hors contrat sur 30 ;
#    minimum du 01/05/2026 2 262,00.
day, salary = d('2026-06-30'), D('2500.00')
outside_days = -cents(14 * four(salary / 30))
CASES.append(payslip('Élodie Masson, entrée le 15/06/2026', day, salary, {'1000': salary, '1230': outside_days}, rate=D('3.8'),
                     present=16, smic_due=salary + outside_days, extra={'minimum': minimum('TAM-N6E1', day)}))


# 8-9. Licenciements (dernier bulletin, préavis effectué, mois entier) : la plus forte de la légale et de la conventionnelle.
def dismissal(hired, last, reference):
    months = months_between(d(hired), d(last) + timedelta(days=1))
    years, rest = divmod(months, 12)
    seniority = D(years) + D(rest) / 12
    legal = min(seniority, D(10)) / 4 + max(seniority - 10, D(0)) / 3
    agreement = min(seniority, D(10)) / 5 + min(max(seniority - 10, D(0)), D(10)) / 3 + max(seniority - 20, D(0)) / 2
    agreement = min(agreement, D(12))
    return cents(reference * legal), cents(reference * agreement)


for name, day, salary, company, hired, notified, reference, rate in [
    ('Licenciement à 25 ans (N4E2)', '2026-03-31', D('2400.00'), D('240.00'), '2001-04-01', '2026-01-30', D('2640.00'), D('2.9')),
    ('Licenciement à 15 ans (N3E2)', '2026-02-28', D('2100.00'), D('210.00'), '2011-03-01', '2025-12-29', D('2310.00'), D('1.3')),
]:
    level = name[-5:-1]
    legal, agreement = dismissal(hired, day, reference)
    paid = max(legal, agreement)
    lines = {'1000': salary, '1010': company, '1015': seniority_bonus(level, d(hired), d(day), company)}
    CASES.append(payslip(name, d(day), salary, lines, rate=rate, outside=paid, extra={'legal': legal, 'agreement': agreement}))

# 10. Départ volontaire à la retraite (N4E3, embauché le 01/06/2004, dernier jour 31/05/2026 : 22 ans) : 2,5 mois
#     conventionnels contre 1,5 légal, sur 2 907,53 ; pas de prime d'usage, la conventionnelle à 15 ans 207,53.
day, salary = d('2026-05-31'), D('2700.00')
years = months_between(d('2004-06-01'), day + timedelta(days=1)) // 12
legal_months = D('2') if years >= 30 else D('1.5') if years >= 20 else D('1') if years >= 15 else D('0.5') if years >= 10 else D(0)
agreement_months = D('4') if years >= 30 else D('2.5') if years >= 20 else D('1.5') if years >= 15 else D('1') if years >= 10 else D(0)
legal, agreement = cents(D('2907.53') * legal_months), cents(D('2907.53') * agreement_months)
indemnity = max(legal, agreement)
CASES.append(payslip('Départ à la retraite à 22 ans (N4E3)', day, salary,
                     {'1000': salary, '1015': seniority_bonus('N4E3', d('2004-06-01'), day, D(0)), '1520': indemnity},
                     rate=D('2.0'), rupture=indemnity, extra={'legal': legal, 'agreement': agreement}))


# 11-13. Arrêts maladie : un TAM, un cadre (sans carence, 100 % plafonné au net) et un ouvrier arrêté un jeudi.
def sick_case(name, day, salary, company, level, category, hired, first, last, ijss, rate, executive=False, benefit=D(0), method='average_hours'):
    day = d(day)
    h = hourly(salary, day, method)
    kept_hours, absent = sick_hours(category, d(hired), d(first), d(last))
    lines = {'1000': salary, '1010': company, '1015': seniority_bonus(level, d(hired), day, company)}
    if benefit:
        lines['1400'] = benefit
    lines['1210'] = -cents(absent * h)
    rates = {'1220': D('90'), '1221': D('100'), '1225': D(2) * 100 / 3, '1226': D('75') if category != 'executives' else D('50')}
    for code, hours in kept_hours.items():
        lines[code] = cents(hours * four(h * rates[code] / 100)) - (ijss if code == '1221' else D(0))
    lines = capped(day, salary, lines | {'_ijss': ijss}, '1221', executive)
    due = salary + sum((lines.get(code, D(0)) for code in ('1210', '1220', '1221', '1225', '1226')), D(0))
    return payslip(name, day, salary, lines, executive=executive, rate=rate, smic_due=due, benefit=benefit, extra={'hours': kept_hours, 'hourly': h})


CASES.append(sick_case('Lucie Perrin, TAM malade', '2026-03-31', D('2600.00'), D('130.00'), 'TAM-N6E1', 'supervisors', '2020-09-01',
                       '2026-03-09', '2026-03-20', D('377.55'), D('6')))
CASES.append(sick_case('Paul Vasseur, cadre malade', '2026-11-30', D('4650.00'), D(0), 'C-N8E1', 'executives', '2012-09-03',
                       '2026-11-16', '2026-11-27', D('377.55'), D('9.9'), executive=True, benefit=D('322.50')))
CASES.append(sick_case('Mehdi Benali, arrêté un jeudi', '2026-02-28', D('2150.00'), D('129.00'), 'N3E2', 'workers', '2019-04-01',
                       '2026-02-05', '2026-02-13', D('122.80'), D('5.3')))

# 14. Un bulletin de 2025 sous la grille du 01/03/2025 : N4E2 embauché le 02/05/2016 (9 ans en juin 2025, pas de prime
#     d'usage : 122,63), 1 950,00 au-dessus du minimum de 1 882,00 ; réduction générale de 2025.
day = d('2025-06-30')
CASES.append(payslip('N4E2 en juin 2025', day, D('1950.00'), {'1000': D('1950.00'), '1015': seniority_bonus('N4E2', d('2016-05-02'), day, D(0))},
                     rate=D('1.5'), extra={'minimum': minimum('N4E2', day)}))

# 15. Apprenti de 22 ans (né le 15/03/2004, contrat du 01/09/2025, deuxième année ; emploi visé N3E1) en octobre 2026 :
#     61 % du plus élevé du SMIC (1 867,02) et du minimum N3E1 du 01/09/2026 (1 886,00).
day = d('2026-10-31')
floor = cents(max(smic_of_month(day), minimum('N3E1', day)) * D('0.61'))
CASES.append(payslip('Apprenti de 22 ans', day, floor, {'1000': floor}, apprentice=True, extra={'minimum': floor}))


if __name__ == '__main__':
    for case in CASES:
        lines = ' '.join(f'{code} {amount}' for code, amount in case['lines'].items())
        print(f"== {case['name']} ({case['day']}) : {lines}")
        extra = {k: v for k, v in case.items() if k in ('hours', 'hourly', 'minimum', 'legal', 'agreement', 'smic_month', 'exempt', 'smic')}
        print(f"   brut {case['gross']} ; C {case['c']} ; réduction {case['reduction']} ; hors brut {case['outside']} ; {extra}")
        print('   salariales, patronales, net social, net imposable, impôt, net payé, coût :', ', '.join(str(x) for x in case['figures']))
