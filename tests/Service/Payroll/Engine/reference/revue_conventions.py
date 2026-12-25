#!/usr/bin/env python3
"""Recalcul indépendant des bulletins sous convention collective (lot 9) - sections IDCC 3222 (étape 9A.16),
IDCC 787 (étape 9B.10), IDCC 1979 (étape 9D.R1) et IDCC 2216 (étape 9E.R1a), en fin de fichier.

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


# =============================================================================================================
# Section IDCC 787 (étape 9B.10) : la paie d'Expertise Trois Rivières, décembre 2025 à décembre 2026
# =============================================================================================================
# Même règle que ci-dessus : ni le moteur, ni config/, ni les fixtures, ni bulletins_787.py ne sont lus. Les faits du
# cas (salaires, dates, heures, congés) sont recopiés des données préparées ; les montants sont tous recalculés, mois
# après mois, avec les cumuls de l'année (plafond, réduction générale). Vérification :
# TroisRivieresYearTest::checkTheIndependentPayslips(). Sur 137 bulletins, 132 sont identiques au centime ; cinq ont un
# centime de différence sur le net imposable seul (arrondi de la part exonérée des heures supplémentaires). La CET est due
# sur les tranches de toute l'année dès que le cumul dépasse le plafond (T02 en août 2026) : le moteur la rattrape depuis
# l'étape 9B.10b.
#
# Convention collective nationale des cabinets d'experts-comptables et de commissaires aux comptes du 9 décembre 1974 :
# - minimum annuel (art. 5.1.1) : 164 x valeur de base + (coefficient - 164) x valeur hiérarchique ; 127,83 et 77,60
#   depuis le 01/01/2024 (accord n° 47), 131,54 et 79,85 depuis le 01/03/2026 (accord n° 48) ; indice 40 : 46 454 puis
#   47 801 ; contrôlé au douzième, au prorata des heures ;
# - ancienneté (art. 5.1.2) : 3, 6, 9, 12, 15 valeurs de base par an à 3, 6, 9, 12, 15 ans, par douzièmes, au prorata
#   des heures ; l'ancienneté se lit au dernier jour du mois ;
# - heures supplémentaires (art. 8.2.3.2) : 10 % de la 36e à la 39e heure de la semaine, puis 25 % (jusqu'à la 43e) ;
# - maladie (art. 7.3) : après un an, du 4e au 30e jour calendaire, le net qu'aurait donné le mois si les jours garantis
#   avaient été travaillés, moins les IJSS nettes de ces jours ; jamais moins que le maintien légal (90 % du brut du 8e
#   jour, moins les IJSS des mêmes jours) ;
# - départ volontaire à la retraite (art. 6.2.4.1) : 0,5 mois à cinq ans, 0,1 mois par année au-delà, sur le dernier
#   salaire mensuel, prime d'ancienneté comprise ; la loi (D1237-1) : 1,5 mois à vingt ans, sur la meilleure moyenne.
# Contrat du cabinet : santé 31,00 de chaque côté (apprentie dispensée), prévoyance 0,60 % de chaque côté, 1,50 % de la
# tranche 1 pour les cadres (employeur) ; 11,4 salariés : formation 1 %, versement mobilité 0,80 %, forfait social 8 %,
# déduction de 1,50 par heure supplémentaire ; accident du travail 0,90 %.
# CDD (T10) : 1 % du brut au compte personnel de formation (L6331-6 du code du travail), à la charge de l'employeur.
# Fin de CDD : 10 % du brut total ; congés non pris au dixième du même brut, indemnité de fin de contrat comprise.
CABINET_POINT = [(date(2024, 1, 1), D('127.83'), D('77.60'), D('46454')), (date(2026, 3, 1), D('131.54'), D('79.85'), D('47801'))]
# Taux neutre (BOFIP, métropole) : grille de janvier à avril 2026, puis du 1er mai 2026 ; les tranches utiles au cas.
NEUTRAL = {
    date(2026, 1, 1): [(1620, '0'), (1683, '0.5'), (1791, '1.3'), (1911, '2.1'), (2042, '2.9'), (2151, '3.5'), (2294, '4.1'), (2714, '5.3'), (3107, '7.5'), (3539, '9.9')],
    date(2026, 5, 1): [(1635, '0'), (1698, '0.5'), (1807, '1.3'), (1928, '2.1'), (2060, '2.9'), (2170, '3.5'), (2315, '4.1'), (2738, '5.3'), (3135, '7.5'), (3571, '9.9')],
}
# L'abattement des contrats courts au taux neutre : la moitié du SMIC net imposable (BOI-BAREME-000037, § IV), pour un CDD de deux mois
# au plus, de date à date (BOI-IR-PAS-20-20-30-10, § 230 à 290). Relu le 25/12/2026.
NEUTRAL_ALLOWANCE = [(date(2024, 11, 1), 739), (date(2026, 1, 1), 748), (date(2026, 6, 1), 766)]
# matricule : embauche, sortie, cadre, coefficient, heures, [(depuis, salaire)], taux de PAS (None : taux neutre)
CABINET = {
    'T01': ('2016-09-01', None, True, 'IDX40', '151.67', [('2016-09-01', '4300.00')], '10.5'),
    'T02': ('2011-03-14', None, True, 450, '151.67', [('2011-03-14', '3850.00')], '8.2'),
    'T03': ('2019-01-07', None, True, 385, '151.67', [('2019-01-07', '3280.00')], '6.4'),
    'T04': ('2023-09-04', None, True, 330, '151.67', [('2023-09-04', '2950.00')], '4.6'),
    'T05': ('2014-05-19', None, False, 260, '121.33', [('2014-05-19', '1984.00')], '2.1'),
    'T06': ('2024-10-01', None, False, 220, '151.67', [('2024-10-01', '2200.00')], '3'),
    'T07': ('2010-02-01', None, False, 280, '151.67', [('2010-02-01', '2650.00')], '5.1'),
    'T08': ('2001-06-11', '2026-09-30', False, 200, '151.67', [('2001-06-11', '2100.00')], '4.3'),
    'T09': ('2020-01-06', None, False, 180, '104', [('2020-01-06', '1320.00')], '0'),
    'T10': ('2026-01-05', '2026-06-30', False, 170, '151.67', [('2026-01-05', '1823.03'), ('2026-03-01', '1837.64'), ('2026-06-01', '1867.02')], None),
    'T11': ('2025-09-01', None, False, None, '151.67', [('2025-09-01', '774.77'), ('2026-01-01', '783.90'), ('2026-06-01', '802.82'), ('2026-09-01', '952.18')], None),
    'T12': ('2026-09-01', None, True, 330, '151.67', [('2026-09-01', '2950.00')], None),
}
# Heures au-delà de 35, semaine par semaine ; elles sont payées avec le mois où la semaine est rangée.
WEEKS = {
    ('T06', '2026-02'): [2, 2, 2, 4], ('T06', '2026-03'): [2, 2, 4, 6], ('T06', '2026-04'): [4, 0, 6, 6], ('T06', '2026-05'): [8],
    ('T07', '2026-02'): [2, 2, 2, 2], ('T07', '2026-03'): [2, 2, 4, 4], ('T07', '2026-05'): [6],
}
# Congés pris : premier et dernier jour, à la place du compte de jours et d'heures des données, recompté ici.
LEAVE = {
    'T01': [('2026-08-03', '2026-08-29'), ('2026-11-02', '2026-11-09')], 'T02': [('2026-08-03', '2026-08-29'), ('2026-12-21', '2026-12-29')],
    'T03': [('2026-07-01', '2026-07-29'), ('2026-12-21', '2026-12-28')], 'T04': [('2026-08-03', '2026-08-29'), ('2026-11-02', '2026-11-09')],
    'T05': [('2026-07-01', '2026-07-29'), ('2026-12-21', '2026-12-28')], 'T06': [('2026-07-01', '2026-07-29'), ('2026-11-02', '2026-11-07')],
    'T07': [('2026-08-03', '2026-08-29'), ('2026-12-21', '2026-12-29')], 'T08': [('2026-07-13', '2026-07-21'), ('2026-08-03', '2026-08-29')],
    'T09': [('2026-07-01', '2026-07-29'), ('2026-11-02', '2026-11-07')], 'T11': [('2026-08-03', '2026-08-22'), ('2026-12-21', '2026-12-28')],
}
SICK_787 = {('T07', '2026-04'): ('2026-04-07', '2026-04-24')}


def cabinet_point(day):
    return max((row for row in CABINET_POINT if row[0] <= day), key=lambda row: row[0])


def cabinet_minimum(level, hours, day):
    """Le douzième du minimum annuel, au prorata des heures du contrat."""
    _, base, hierarchical, member = cabinet_point(day)
    annual = member if level == 'IDX40' else 164 * base + (level - 164) * hierarchical
    return cents(annual / 12 * hours / HOURS)


def cabinet_seniority(hired, hours, day):
    years = months_between(hired, day) // 12    # l'anniversaire tombe au plus tard le dernier jour du mois
    multiple = max([step for step in (3, 6, 9, 12, 15) if years >= step], default=0)
    return cents(multiple * cabinet_point(day)[1] / 12 * hours / HOURS)


def cabinet_salary(number, day):
    return D([amount for since, amount in CABINET[number][5] if d(since) <= day][-1])


def month_end(month):
    first = d(month + '-01')
    return first.replace(day=days_in_month(first))


def cabinet_figures(day, gross, ytd, smic, executive, apprentice=False, health=D('31.00'), overtime=D(0), supplementary=0, rupture=D(0), present=None, fixed_term=False):
    """Cotisations et nets d'un brut, avec les cumuls de l'année avant lui (gross, ceiling, smic, reduction, t1, t2, cet)."""
    y = YEAR[day.year]
    month_days = days_in_month(day)
    ceiling = y['pmss'] if present is None else cents(y['pmss'] * present / month_days)
    all_gross, all_ceiling = ytd['gross'] + gross, ytd['ceiling'] + ceiling
    t1 = min(all_gross, all_ceiling) - ytd['t1']
    t2 = max(D(0), all_gross - all_ceiling) - ytd['t2']
    own_provident = part(t1, D('0.60')) + part(t2, D('0.60'))
    provident = own_provident + (part(t1, D('1.50')) if executive else D(0))
    old = day.year == 2025
    er = [part(gross, D('7.00') if old and gross <= y['smic_jan'] * D('2.25') else D('13.00')),
          part(gross, D('3.45') if old and gross <= y['smic_jan'] * D('3.3') else D('5.25')),
          part(gross, D('0.90')), part(t1, D('8.55')), part(gross, y['uncapped_er']), part(t1, D('4.72')), part(t1, D('1.29')),
          part(gross, D('4.00')), part(gross, D('0.25')), part(gross, D('0.30')), part(t1, D('0.10')), part(gross, D('0.016')),
          part(gross, D('1.00')), part(gross, D('0.68')), part(gross, D('0.80')), provident, health, part(provident + health, D('8'))]
    if apprentice:   # contrat du 01/09/2025 : seule la part au-delà de 50 % du SMIC cotise
        due = max(D(0), gross - cents(smic_of_month(day) / 2))
        ee = [part(due, D('6.90')), part(due, D('0.40')), part(due, D('3.15')), part(due, D('0.86'))]
    else:
        due = gross
        ee = [part(t1, D('6.90')), part(gross, D('0.40')), part(t1, D('3.15')), part(t1, D('0.86'))]
    ee += [own_provident, health]
    cet_base = all_gross if all_gross > all_ceiling else D(0)   # due sur T1 + T2 quand le salaire dépasse le plafond
    cet = cet_base - ytd['cet']
    ee += [part(t2, D('8.64')), part(t2, D('1.08')), part(cet, D('0.14'))]
    er += [part(t2, D('12.95')), part(t2, D('1.62')), part(cet, D('0.21'))]
    if fixed_term:   # contribution au compte personnel de formation des titulaires de CDD
        er.append(part(gross, D('1.00')))
    if executive:
        ee.append(part(gross, D('0.024')))
        er.append(part(gross, D('0.036')))
    csg_base = cents((due - rupture) * D('0.9825')) + provident + health
    csg_non, crds = part(csg_base, D('2.40')), part(csg_base, D('0.50'))
    r_non, r_crds = part(rupture, D('2.40')), part(rupture, D('0.50'))
    ee += [part(csg_base, D('6.80')), csg_non, crds, part(rupture, D('6.80')), r_non, r_crds]
    ee.append(-part(overtime, D('11.31')))
    er.append(-supplementary * D('1.50'))
    all_smic = ytd['smic'] + smic
    if old:
        c = min(max(four(D('0.3193') / D('0.6') * (D('1.6') * all_smic / all_gross - 1)), D(0)), D('0.3193'))
    elif all_gross >= 3 * all_smic:
        c = D(0)
    else:
        c = min(four(D('0.02') + D('0.3781') * (D('1.75') * ((3 * all_smic / all_gross - 1) / 2).ln()).exp()), D('0.3981'))
    reduction = cents(all_gross * c) - ytd['reduction']
    employee = sum(ee, D(0))
    # Heures exonérées d'impôt (CGI, art. 81 quater) : leur brut moins ce qui reste retenu sur elles, la CSG déductible
    # (x 0,93319 selon impots.gouv.fr) et la prévoyance du cabinet, 0,60 %, déjà ôtée du net social.
    exempt = cents(overtime * (1 - D('0.9825') * D('0.068') - D('0.006')))
    return {
        'employee': employee, 'employer': sum(er, D(0)) - reduction, 'net_social': gross - employee, 'reduction': reduction, 'c': c,
        'net_taxable': gross - employee + csg_non + crds + r_non + r_crds + health - exempt, 'exempt': exempt,
        'ytd': {'gross': all_gross, 'ceiling': all_ceiling, 'smic': all_smic, 'reduction': ytd['reduction'] + reduction,
                't1': ytd['t1'] + t1, 't2': ytd['t2'] + t2, 'cet': cet_base},
    }


def guaranteed_net(day, salary, bonus, ytd, first, last, daily, smic_month):
    """1221 de T07 : (heures d'absence, heures garanties, complément de la convention, plancher légal)."""
    h = hourly(salary, day, 'real_hours')
    rate = lambda lines: D(len(weekdays(lines[0], lines[1]))) * DAY_HOURS
    absent, kept = rate((first, last)), rate((first + timedelta(days=3), last))
    legal_hours = rate((first + timedelta(days=7), last))
    calendar = lambda since: D((last - since).days + 1)
    cut = cents(absent * h)

    def net(gross, due):
        return cabinet_figures(day, gross, ytd, cents(smic_month * due / salary), False)['net_social']

    # Le mois où les jours garantis auraient été travaillés : seules les heures de carence manquent.
    unpaid = cents((absent - kept) * h)
    target = net(salary + bonus - unpaid, salary - unpaid) - ijss_net(cents(daily * calendar(first + timedelta(days=3))))
    amount = next(D(k) / 100 for k in range(0, 300000) if net(salary + bonus - cut + D(k) / 100, salary - cut + D(k) / 100) >= target)
    floor = cents(legal_hours * four(h * D('0.90'))) - cents(daily * calendar(first + timedelta(days=7)))
    return {'hourly': h, 'cut': cut, 'complement': max(amount, floor), 'agreement': amount, 'legal': floor}


def cabinet_payroll():
    """Tous les bulletins du cas, salarié par salarié : {(matricule, 'AAAA-MM'): bulletin}."""
    slips = {}
    months = ['2025-12'] + [f'2026-{m:02d}' for m in range(1, 13)]
    for number, (hired, left, executive, level, hours, _, rate) in CABINET.items():
        hired, left, hours = d(hired), left and d(left), D(hours)
        history = {}
        for month in months:
            day = month_end(month)
            first = day.replace(day=1)
            if hired > day or (left and left < first):
                continue
            if not history or month == '2026-01':     # les cumuls repartent au 1er janvier et à l'embauche
                ytd = dict.fromkeys(('gross', 'ceiling', 'smic', 'reduction', 't1', 't2', 'cet'), D(0))
            salary, apprentice = cabinet_salary(number, day), number == 'T11'
            bonus = D(0) if apprentice else cabinet_seniority(hired, hours, day)
            lines, extra = {'1000': salary, '1015': bonus}, {}
            smic_month = cents(YEAR[day.year]['smic_jan'] * hours / HOURS)
            smic, present, overtime, supplementary, rupture = smic_month, None, D(0), 0, D(0)
            own_hour = four(salary / hours)
            if hired > first:                       # entrée en cours de mois : jours calendaires hors contrat
                gone = (hired - first).days
                present = days_in_month(day) - gone
                lines['1230'] = -cents(gone * four(salary / days_in_month(day)))
                smic = cents(smic_month * (salary + lines['1230']) / salary)
            if (number, month) in WEEKS:
                weeks = WEEKS[number, month]
                ten, legal = sum(min(week, 4) for week in weeks), sum(max(week - 4, 0) for week in weeks)
                lines['1101'] = cents(ten * four(own_hour * D('1.10')))
                lines['1100'] = cents(legal * four(own_hour * D('1.25')))
                overtime, supplementary = lines['1101'] + lines['1100'], ten + legal
                smic += D('12.02') * supplementary
            if (number, month) == ('T05', '2026-01'):   # 8 heures complémentaires, dans la limite du dixième du contrat
                overtime = lines['1120'] = cents(8 * four(own_hour * D('1.10')))
                smic += D('12.02') * 8
            if (number, month) in SICK_787:
                kept = guaranteed_net(day, salary, bonus, ytd, *map(d, SICK_787[number, month]), D('41.95'), smic_month)
                lines['1210'], lines['1221'] = -kept['cut'], kept['complement']
                smic = cents(smic_month * (salary + lines['1210'] + lines['1221']) / salary)
                extra = kept
            for start, end in LEAVE.get(number, []):
                if start[:7] != month:
                    continue
                start, end = d(start), d(end)
                off = public_holidays(2026)
                open_days = [start + timedelta(days=i) for i in range((end - start).days + 1)]
                taken = D(sum(x.weekday() < 6 and x not in off for x in open_days))
                left_hours = D(sum(x.weekday() < 5 and x not in off for x in open_days)) * {'T05': D('5.6'), 'T09': D('4.8')}.get(number, DAY_HOURS)
                month_days = [x for x in weekdays(first, day) if x not in off]
                per_day = {'T05': D('5.6'), 'T09': D('4.8')}.get(number, DAY_HOURS)
                h = four(salary / (len(month_days) * per_day))
                kept_pay = cents(left_hours * h)
                acquired = D(23) if apprentice else D(30)
                # Référence du 01/06/2025 au 31/05/2026 : avant décembre 2025, le salaire et la prime de chaque fin de mois.
                before = sum((cabinet_salary(number, month_end(f'2025-{m:02d}')) + (D(0) if apprentice else cabinet_seniority(hired, hours, month_end(f'2025-{m:02d}'))))
                             for m in range(6, 12) if hired <= month_end(f'2025-{m:02d}'))
                reference = before + sum(gross for at, gross in history.items() if '2025-12' <= at <= '2026-05')
                tenth = cents(cents(reference * taken / acquired) * D('0.10'))
                lines['1300'], lines['1310'] = -kept_pay, max(kept_pay, tenth)
                extra = {'days': taken, 'hours': left_hours, 'kept': kept_pay, 'tenth': tenth, 'reference': reference}
            if (number, month) == ('T10', '2026-06'):
                total = sum(history.values()) + salary
                lines['1500'] = part(total, D(10))
                h = four(salary / (len([x for x in weekdays(first, day) if x not in public_holidays(2026)]) * DAY_HOURS))
                extra = {'kept': cents(D('87.50') * h), 'tenth': part(total + lines['1500'], D(10))}
                lines['1320'] = max(extra.values())
            if (number, month) == ('T08', '2026-09'):
                ordinary = salary + bonus
                since_june = sum(history[at] for at in ('2026-06', '2026-07', '2026-08'))
                years = months_between(hired, day + timedelta(days=1)) // 12
                autumn = 3 * (cabinet_salary(number, d('2025-11-30')) + cabinet_seniority(hired, hours, d('2025-11-30')))
                twelve = cents((autumn + sum(history.values())) / 12)
                three = cents(since_june / 3)
                h = four(salary / (len(weekdays(first, day)) * DAY_HOURS))
                extra = {'years': years, 'twelve': twelve, 'three': three, 'legal': cents(max(twelve, three) * D('1.5')),
                         'agreement': cents(ordinary * (D('0.5') + D('0.1') * (years - 5))), 'kept': cents(D('58.33') * h), 'tenth': part(since_june + ordinary, D(10))}
                lines['1320'] = max(extra['kept'], extra['tenth'])
                rupture = lines['1520'] = max(extra['legal'], extra['agreement'])
            gross = sum(lines.values(), D(0))
            f = cabinet_figures(day, gross, ytd, smic, executive, apprentice, D(0) if apprentice else D('31.00'), overtime, 0 if '1120' in lines else supplementary, rupture, present, number == 'T10')
            ytd = f['ytd']
            taxable = D(0) if apprentice else f['net_taxable']
            sent = '5.8' if number == 'T12' and month >= '2026-11' else rate
            if sent is None:
                grid = NEUTRAL[max((since for since in NEUTRAL if since <= day), default=date(2026, 1, 1))]
                sent = next(value for up_to, value in grid if taxable < up_to)
            tax = part(taxable, D(sent))
            history[month] = gross
            slips[number, month] = {
                'lines': {code: amount for code, amount in lines.items() if amount}, 'gross': gross, 'c': f['c'], 'reduction': f['reduction'],
                'exempt': f['exempt'], 'figures': [gross, f['employee'], f['employer'], f['net_social'], taxable, tax, f['net_social'] - tax, gross + f['employer']],
                'minimum': None if apprentice else cabinet_minimum(level, hours, day), 'salary': salary, 'extra': extra,
            }
    return slips


# ---------------------------------------------------------------------------------------------------------------------
# Section IDCC 1979 (étape 9D.R1) : la paie de l'Auberge des Hautes-Fourmes, décembre 2025 à décembre 2026
#
# Même règle : ni le moteur, ni config/, ni les scripts de préparation ne sont lus. Les faits du cas (contrats, repas, heures,
# absences) viennent de ses fichiers ; les règles, de la convention des hôtels, cafés et restaurants et du code :
# - 39 heures : 151,67 h, plus 17,33 h majorées de 10 % ; au-delà 20 % (40e à 43e heure), puis 50 % ; complémentaires : 10 % ;
# - l'avantage en nature nourriture entre dans le taux des heures majorées, dans le brut, et est retenu sur le net ;
# - absences à l'horaire réel du mois ; congés au plus favorable du maintien et du dixième ;
# - maladie : loi (90 % après sept jours), moins les IJSS des seuls jours maintenus ;
# - apprenti : pourcentage du SMIC ou du minimum de l'échelon ; cotisations salariales au-delà de 50 % du SMIC.
# Le net imposable peut s'écarter d'un centime de celui de Peyra : la part des heures exonérées n'est pas arrondie au même moment.
# ---------------------------------------------------------------------------------------------------------------------

INN_GRID = [(date(2024, 12, 1), {'I-1': '12.00', 'I-2': '12.08', 'I-3': '12.18', 'II-1': '12.28', 'II-2': '12.55', 'II-3': '13.17', 'III-1': '13.32', 'III-2': '13.54', 'III-3': '14.00', 'IV-3': '15.40'}),
            (date(2026, 11, 1), {'I-1': '12.31', 'I-2': '12.37', 'I-3': '12.47', 'II-1': '12.58', 'II-2': '12.80', 'II-3': '13.43', 'III-1': '13.59', 'III-2': '13.81', 'III-3': '14.28', 'IV-3': '15.71'})]
INN_SMIC = [(date(2024, 11, 1), '11.88'), (date(2026, 1, 1), '12.02'), (date(2026, 6, 1), '12.31'), (date(2026, 12, 1), '12.51')]
INN_MEAL = [(date(2024, 11, 1), '4.22'), (date(2026, 1, 1), '4.25'), (date(2026, 6, 1), '4.35'), (date(2026, 12, 1), '4.39')]
INN = {  # embauche, sortie, échelon, heures du mois, taux horaire (None : le plus élevé du SMIC et de la grille), impôt (None : taux neutre)
    'H01': ('2012-03-01', None, 'IV-3', '169', '16.50', '4.9'), 'H02': ('2018-04-03', None, 'III-2', '169', '14.20', '3.2'),
    'H03': ('2024-05-06', None, 'I-3', '169', None, '0.8'), 'H04': ('2023-10-02', None, 'I-1', '108.33', None, '0'),
    'H05': ('2025-09-01', None, None, '151.67', None, None), 'H06': ('2015-06-15', None, 'III-3', '169', '14.50', '3.6'),
    'H07': ('2021-04-01', None, 'II-1', '169', '12.60', '1.4'), 'H08': ('2019-02-11', None, 'II-2', '169', '12.70', '1.9'),
    'H09': ('2016-03-07', None, 'III-1', '169', '13.60', '2.6'), 'H10': ('2020-06-02', None, 'II-3', '169', '13.50', '2.2'),
    'H11': ('2022-04-04', None, 'I-2', '130', None, '0'), 'H12': ('2026-06-01', '2026-09-30', 'I-3', '169', None, None),
    'H13': ('2026-07-01', '2026-08-31', 'I-2', '151.67', None, None), 'H14': ('2022-01-10', '2026-12-15', 'I-3', '169', None, '0.9'),
}
INN_DAYS = {'2025-12': 22, '2026-01': 3, '2026-02': 20, '2026-03': 22, '2026-04': 21, '2026-05': 17, '2026-06': 22, '2026-07': 22, '2026-08': 21, '2026-09': 22, '2026-10': 22, '2026-11': 15, '2026-12': 22}
INN_SCHOOL = {'2025-12': 5, '2026-01': 1, '2026-03': 5, '2026-04': 5, '2026-05': 5, '2026-06': 5, '2026-09': 5, '2026-10': 5, '2026-11': 5, '2026-12': 5}
INN_MEALS = {('H06', '2026-09'): 10, ('H14', '2026-12'): 22, **{(n, '2026-07'): 46 for n in ('H01', 'H05', 'H10')}}
INN_HOURS = {  # heures à 20 %, à 50 %
    ('H01', '2025-12'): (6, 0), ('H10', '2025-12'): (6, 0), ('H01', '2026-06'): (6, 0), ('H10', '2026-06'): (4, 0), ('H01', '2026-07'): (12, 4), ('H07', '2026-07'): (6, 0),
    ('H10', '2026-07'): (6, 2), ('H12', '2026-07'): (4, 0), ('H14', '2026-07'): (8, 0), ('H01', '2026-08'): (14, 6), ('H07', '2026-08'): (6, 0), ('H10', '2026-08'): (8, 3),
    ('H12', '2026-08'): (6, 0), ('H14', '2026-08'): (8, 0), ('H10', '2026-09'): (4, 0), ('H01', '2026-12'): (6, 0), ('H10', '2026-12'): (6, 0)}
INN_EXTRA = {('H04', '2026-07'): 8, ('H04', '2026-08'): 10}
INN_HOLIDAY = {('H01', '2026-07'), ('H05', '2026-07'), ('H10', '2026-07'), ('H02', '2026-08')}
INN_BEFORE = {  # brut de la période de référence avant le premier bulletin : congés de janvier (01/06/2024-31/05/2025), congés de novembre (06 à 11/2025)
    'H01': ('35952.40', '18052.21'), 'H02': ('31240.02', '15696.01'), 'H03': ('27101.54', '13626.75'), 'H04': ('16553.24', '8310.38'), 'H05': (None, '2324.59'),
    'H06': ('31854.78', '16003.40'), 'H07': ('27961.97', '14056.99'), 'H08': ('28166.92', '14159.47'), 'H09': ('30010.77', '15081.39'), 'H10': ('29806.01', '14979.01'),
    'H11': ('20752.24', '10443.64'), 'H14': ('27101.54', '13626.75')}
IJSS_DAY = D('42.97')

def at(table, day):
    return [value for since, value in table if since <= day][-1]


def inn_month(hour):
    """Le SMIC mensuel publié : 35 heures par semaine, 52 semaines, 12 mois."""
    return cents(hour * 35 * 52 / 12)


def inn_salary(number, day):
    _, _, level, hours, rate, _ = INN[number]
    legal, hours = D(at(INN_SMIC, day)), D(hours)
    paid = min(hours, HOURS)
    if number == 'H05':       # avenant n° 35 : 35 % du minimum I-1 ou du SMIC la première année, 45 % (I-2) la deuxième, 16-17 ans
        second = day >= date(2026, 9, 1)
        grid = D(at(INN_GRID, day)['I-2' if second else 'I-1'])
        return cents(max(inn_month(legal), cents(grid * HOURS)) * (D('0.45') if second else D('0.35')))
    if number == 'H08' and day >= date(2026, 11, 1): rate = '12.80'
    if rate: return cents(D(rate) * paid)
    if hours >= HOURS and number != 'H11': return max(inn_month(legal), cents(D(at(INN_GRID, day)[level]) * HOURS))
    return cents(max(legal, D(at(INN_GRID, day)[level])) * paid)

def inn_payroll(ijss_days=16):
    """Les 162 bulletins du cas : {(matricule, 'AAAA-MM'): bulletin}. Les IJSS déduites sont celles des 16 jours maintenus (15 au 30/09)."""
    slips = {}
    for number, (hired, left, level, hours, rate, tax) in INN.items():
        hired, left, hours = d(hired), left and d(left), D(hours)
        apprentice, long = number == 'H05', hours == 169
        history = {}
        for month in ['2025-12'] + [f'2026-{m:02d}' for m in range(1, 13)]:
            day = month_end(month); first = day.replace(day=1)
            if hired > day or (left and left < first): continue
            y = YEAR[day.year]; smic_hour = D('11.88') if day.year == 2025 else D('12.02')
            if not history or month == '2026-01':
                ytd = dict.fromkeys(('gross', 'ceiling', 'smic', 'reduction', 't1'), D(0))
            salary = inn_salary(number, day); lines = {'1000': salary}
            count = INN_DAYS[month]
            if apprentice:
                count -= INN_SCHOOL.get(month, 0)
            meals = INN_MEALS.get((number, month), count * (1 if number == 'H04' else 2))
            closed = (1 if number == 'H04' else 2) if month == '2026-03' else 0       # 17/03 : cuisine fermée, repas indemnisés
            mg = D(at(INN_MEAL, day))
            lines['1411'] = cents((meals - closed) * mg); lines['1420'] = cents(closed * mg)
            benefit = lines['1411']
            base_hour = four((salary + benefit) / min(hours, HOURS))
            structural = cents(D('17.33') * four(base_hour * D('1.10'))) if long else D(0)
            lines['1105'] = structural
            monthly = salary + structural
            twenty, fifty = INN_HOURS.get((number, month), (0, 0))
            lines['1102'], lines['1110'] = cents(twenty * four(base_hour * D('1.20'))), cents(fifty * four(base_hour * D('1.50')))
            lines['1120'] = cents(INN_EXTRA.get((number, month), 0) * four(base_hour * D('1.10')))
            week = hours * 12 / 52
            day_hours = {'169': D('7.80'), '151.67': D('7'), '130': D('6'), '108.33': D('5')}[str(hours)]
            if (number, month) in INN_HOLIDAY:
                lines['1155'] = cents(day_hours * four(monthly / hours))
            off = public_holidays(day.year)
            real = [x for x in weekdays(first, day) if x not in off]
            hour = four(monthly / (len(real) * day_hours))
            ratio, present, severance = D(1), None, D(0)
            extra = {}
            if number == 'H06' and month == '2026-09':
                gone = D(len([x for x in weekdays(date(2026, 9, 8), day)])) * day_hours
                kept = D(len(weekdays(date(2026, 9, 15), day))) * day_hours
                lines['1210'] = -cents(gone * hour)
                lines['1220'] = cents(kept * four(hour * D('0.90'))) - ijss_days * IJSS_DAY
                ratio = (monthly + lines['1210'] + lines['1220']) / monthly
                extra = {'gone': gone, 'kept': kept}
            if month in ('2026-01', '2026-11') and not (apprentice and month == '2026-01'):
                start, end = (date(2026, 1, 5), date(2026, 1, 31)) if month == '2026-01' else (date(2026, 11, 16), date(2026, 11, 21))
                span = [start + timedelta(days=i) for i in range((end - start).days + 1)]
                taken = D(sum(x.weekday() < 6 and x not in off for x in span)); worked = D(sum(x.weekday() < 5 and x not in off for x in span))
                kept = cents(worked * day_hours * hour)
                before = D(INN_BEFORE[number][month == '2026-11'])
                reference = before + (sum(v for k, v in history.items() if '2025-12' <= k <= '2026-05') if month == '2026-11' else 0)
                acquired = 23 if apprentice else 30           # l'apprenti : neuf mois de la période, 22,5 arrondis à 23
                tenth = cents(cents(reference * taken / acquired) * D('0.10'))
                lines['1300'], lines['1310'] = -kept, max(kept, tenth)
                extra = {'kept': kept, 'tenth': tenth}
            if left and left <= day:
                if left < day:
                    gone = (day - left).days
                    present = days_in_month(day) - gone
                    lines['1230'] = -cents(gone * four(monthly / days_in_month(day)))
                    ratio = (monthly + lines['1230']) / monthly
                months = {'H12': 4, 'H13': 2}.get(number)
                if months:
                    acquired = taken = D(months) * D('2.5'); since = '2026-06'
                    reference = sum(history.values(), D(0))
                else:       # H14 : 30 jours de 2025-2026 dont 6 pris en novembre, puis 2,5 x 6,5 mois arrondis à 17
                    acquired, taken = D(47), D(41)
                    reference = D(INN_BEFORE[number][1]) + sum(history.values(), D(0))
                reference += sum(lines.values(), D(0))
                tenth = cents(cents(reference * taken / acquired) * D('0.10'))
                kept = cents(cents(taken / 6 * (day_hours * 5)) * hour)
                lines['1320'] = max(kept, tenth); extra = {'kept': kept, 'tenth': tenth, 'reference': reference}
                if number == 'H14':
                    past = [history[f'2026-{m:02d}'] for m in range(1, 13) if f'2026-{m:02d}' in history]
                    extra['last3'] = [history[k] for k in ('2026-07', '2026-08', '2026-09')]
                    years = D(4) + D(11) / 12
                    severance = cents(D('2400.55') * years / 4)
            gross = sum(lines.values(), D(0))
            history[month] = gross
            # Cotisations, cumuls de l'année
            ceiling = y['pmss'] if present is None else cents(y['pmss'] * present / days_in_month(day))
            smic = y['smic_jan'] * (hours / HOURS if hours < HOURS else 1)
            overtime_hours = D('17.33') if long else D(0)
            smic = cents((cents(smic) + overtime_hours * smic_hour) * ratio) + (twenty + fifty + INN_EXTRA.get((number, month), 0)) * smic_hour
            all_gross, all_ceiling, all_smic = ytd['gross'] + gross, ytd['ceiling'] + ceiling, ytd['smic'] + smic
            t1 = min(all_gross, all_ceiling) - ytd['t1']
            assert all_gross <= all_ceiling, (number, month)
            health = D(0) if number in ('H05', 'H13') else D('23.00')
            provident = part(t1, D('0.43'))
            old = day.year == 2025
            smic_ref = y['smic_jan']
            er = [part(gross, D('7.00') if old and gross <= smic_ref * D('2.25') else D('13.00')), part(gross, D('3.45') if old and gross <= smic_ref * D('3.3') else D('5.25')),
                  part(gross, D('1.90')), part(t1, D('8.55')), part(gross, y['uncapped_er']), part(t1, D('4.72')), part(t1, D('1.29')), part(gross, D('4.00')), part(gross, D('0.25')),
                  part(gross, D('0.30')), part(t1, D('0.10')), part(gross, D('0.016')), part(gross, D('1.00')), part(gross, D('0.68')), provident, health, part(provident + health, D('8'))]
            half = cents(inn_month(D(at(INN_SMIC, day))) / 2)
            due = max(D(0), gross - half) if apprentice else gross
            due1 = due if apprentice else t1
            ee = [part(due1, D('6.90')), part(due, D('0.40')), part(due1, D('3.15')), part(due1, D('0.86')), provident, health]
            csg = cents(due * D('0.9825')) + provident + health
            ded, non, crds = part(csg, D('6.80')), part(csg, D('2.40')), part(csg, D('0.50'))
            ee += [ded, non, crds]
            overtime = cents(structural * ratio) + lines['1102'] + lines['1110'] + lines['1120']
            ee.append(-part(overtime, D('11.31')))
            paid_hours = (D('17.33') * ratio).quantize(CENT, rounding=ROUND_HALF_UP) * long + twenty + fifty
            er.append(-cents(paid_hours * D('1.50')))
            if old:
                c = min(max(four(D('0.3193') / D('0.6') * (D('1.6') * all_smic / all_gross - 1)), D(0)), D('0.3193'))
            else:
                c = D(0) if all_gross >= 3 * all_smic else min(four(D('0.02') + D('0.3781') * (D('1.75') * ((3 * all_smic / all_gross - 1) / 2).ln()).exp()), D('0.3981'))
            reduction = cents(all_gross * c) - ytd['reduction']
            employee = sum(ee, D(0))
            exempt = cents(overtime * (1 - D('0.9825') * D('0.068') - D('0.0043')))
            net_social = gross - employee
            taxable = net_social + non + crds + health - exempt
            if apprentice: taxable = D(0)
            levied = taxable
            if tax is None and not apprentice:
                # H13, du 01/07 au 31/08 : deux mois juste ; H12, quatre mois, n'y a pas droit.
                if left and (left + timedelta(days=1)) <= hired.replace(month=hired.month + 2): levied = max(D(0), taxable - at(NEUTRAL_ALLOWANCE, day))
                grid = NEUTRAL[max(k for k in NEUTRAL if k <= day)]
                pct = next(D(v) for limit, v in grid if levied < limit)
            else: pct = D(tax or 0)
            withheld = part(levied, pct)
            ytd = {'gross': all_gross, 'ceiling': all_ceiling, 'smic': all_smic, 'reduction': ytd['reduction'] + reduction, 't1': ytd['t1'] + t1}
            slips[number, month] = {'lines': {k: v for k, v in lines.items() if v}, 'gross': gross, 'employee': employee, 'employer': sum(er, D(0)) - reduction, 'reduction': reduction, 'c': c,
                'net_social': net_social, 'taxable': taxable, 'exempt': exempt, 'tax': withheld, 'net': net_social - withheld - benefit + severance, 'severance': severance, 'extra': extra}
    return slips




# ---------------------------------------------------------------------------------------------------------------------
# Section IDCC 2216 (étape 9E.R1a) : la paie du Panier des Sucs, décembre 2025 à décembre 2026
#
# Même règle : ni le moteur, ni config/, ni les scripts du cas ne sont lus. Les faits (contrats, heures, absences) sont ceux du cas ;
# les règles, celles de la convention du commerce à prédominance alimentaire lue dans la base KALI de la DILA, du code du travail et du code
# de la sécurité sociale :
# - pause payée (art. 5.2.1, b) : 5 % des heures de travail effectif, au taux de base, heures en plus comprises, sans majoration ; ni heure
#   supplémentaire, ni SMIC de référence de la réduction générale (D241-7, IV : 1 820 heures et les heures en plus, rien d'autre) ;
# - prime annuelle (art. 3.6 et 6.4.3) : en décembre, un an d'ancienneté, le salaire de base de novembre et sa pause ; plus de dix jours d'absence
#   non neutre : le douzième du brut de base des douze mois précédents ; hors de l'assiette du dixième ;
# - maladie (annexe I, art. 3) : après sept jours, le net du mois tel qu'il aurait été si les jours garantis avaient été travaillés, 35 jours à 100 %
#   puis 40 à 90 % entre cinq et dix ans ; la loi (90 % du brut, quarante jours à huit ans) si elle fait aussi bien ou mieux ce jour-là ;
#   les indemnités journalières des seuls jours maintenus sont déduites ;
# - prévoyance (art. 13.9) : 0,25 et 0,31 % des tranches 1 et 2 dès le mois du premier anniversaire ; directeur : 1,50 % de la tranche 1 ;
# - forfait de 216 jours : SMIC de référence x 216 / 218 (D241-7, IV) ;
# - 13,2 salariés : formation 1 %, forfait social 8 %, déduction de 1,50 par heure supplémentaire (pas complémentaire) ; accident du travail 2,40 %.
# ---------------------------------------------------------------------------------------------------------------------

SHOP_SMIC = [(date(2024, 11, 1), '11.88'), (date(2026, 1, 1), '12.02'), (date(2026, 6, 1), '12.31'), (date(2026, 12, 1), '12.51')]
SHOP_GRID = [(date(2025, 8, 1), {'1A': '11.89', '1B': '11.90', '2A': '11.91', '2B': '12.00', '3B': '12.12', '4B': '12.76', '5': '13.461'}),
             (date(2026, 8, 1), {'1A': '12.02', '1B': '12.03', '2A': '12.04', '2B': '12.13', '3B': '12.25', '4B': '12.90', '5': '13.608'})]
SHOP = {  # embauche, sortie, niveau, heures du mois, heures par jour, taux horaire (None : le plus élevé du SMIC et de la grille), impôt (None : neutre)
    'P01': ('2015-01-05', None, '7', '151.67', '7', '3600', '7.4'), 'P02': ('2017-08-21', None, '5', '151.67', '7', '14.10', '3.9'),
    'P03': ('2019-03-04', None, '4B', '151.67', '7', '13.80', '3.6'), 'P04': ('2012-09-03', None, '4B', '121.33', '5.6', '13.40', '1.8'),
    'P05': ('2021-05-17', None, '3B', '151.67', '7', None, '1.5'), 'P06': ('2018-02-05', None, '2B', '151.67', '7', None, '1.2'),
    'P07': ('2023-06-12', None, '2B', '151.67', '7', None, '1.1'), 'P08': ('2016-10-03', None, '2B', '130', '6', '+0.10', '0.8'),
    'P09': ('2026-03-02', None, '2A', '104', '4.8', None, '0'), 'P10': ('2020-11-09', None, '2B', '130', '6', None, '0.5'),
    'P11': ('2024-01-08', None, '1B', '151.67', '7', None, '0.9'), 'P12': ('2026-09-05', None, '1A', '34.67', '1.6', None, None),
    'P13': ('2025-09-01', None, None, '151.67', '7', None, None), 'P14': ('2014-04-14', '2026-06-15', '3B', '151.67', '7', '12.40', '1.4'),
    'P15': ('2026-07-01', '2026-08-31', '2A', '130', '6', None, '0'),   # taux transmis nul : voir shop_figures
}
SHOP_HOURS = {  # heures supplémentaires à 25 %, complémentaires à 10 %, à 25 %
    ('P03', '2025-12'): (6, 0, 0), ('P08', '2025-12'): (0, 10, 0), ('P02', '2026-12'): (6, 0, 0), ('P03', '2026-12'): (8, 0, 0), ('P08', '2026-12'): (0, 13, 3)}
SHOP_LEAVE = {}   # (matricule, mois) : premier et dernier jour
for who, spans in {('P02', 'P04', 'P06', 'P08', 'P11'): [('2026-02-09', '2026-02-14'), ('2026-07-06', '2026-07-25'), ('2026-10-26', '2026-10-31')],
                   ('P03', 'P05', 'P07'): [('2026-02-16', '2026-02-21'), ('2026-08-03', '2026-08-22'), ('2026-11-02', '2026-11-07')],
                   ('P10',): [('2026-02-16', '2026-02-21'), ('2026-08-03', '2026-08-29')], ('P13',): [('2026-08-03', '2026-08-22')],
                   ('P14',): [('2026-02-16', '2026-02-21')]}.items():
    for person in who:
        for span in spans:
            SHOP_LEAVE[person, span[0][:7]] = span
SHOP_DAILY = cents(D('1914.14') * 3 / D('91.25') / 2)   # indemnité journalière de P06 : la moitié du salaire journalier de janvier à mars


def shop_hour(number, day):
    level, rate = SHOP[number][2], SHOP[number][5]
    if number == 'P09' and day >= date(2026, 9, 2):
        level = '2B'
    if rate and not rate.startswith('+'):
        return D(rate)
    # P08 : dix centimes de plus que le SMIC, la grille si elle fait mieux
    return max(D(at(SHOP_SMIC, day)) + D(rate or 0), D(at(SHOP_GRID, day)[level]))


def shop_salary(number, day):
    hours, smic = D(SHOP[number][3]), D(at(SHOP_SMIC, day))
    if number == 'P01':
        return D('3600.00')
    if number == 'P13':      # 18 à 20 ans : 43 % du SMIC la première année, 51 % la deuxième
        return cents(inn_month(smic) * D('0.51' if day >= date(2026, 9, 1) else '0.43'))
    hour = shop_hour(number, day)
    return inn_month(smic) if hours == HOURS and hour == smic else cents(hour * hours)


def shop_break(number, day):
    if number == 'P01':
        return D(0)
    hours = D(SHOP[number][3])
    return cents(cents(hours * D('0.05')) * four(shop_salary(number, day) / hours))


def shop_figures(number, day, lines, ytd, present=None, absence_ratio=D(1), overtime=(0, 0, 0)):
    """Cotisations, réduction générale et nets d'un brut, avec les cumuls de l'année avant lui."""
    hired, _, _, hours, _, _, sent = SHOP[number]
    y, old = YEAR[day.year], day.year == 2025
    executive, apprentice = number == 'P01', number == 'P13'
    gross = sum(lines.values(), D(0))
    ceiling = y['pmss'] if present is None else cents(y['pmss'] * present / days_in_month(day))
    smic_hour = D('11.88') if old else D('12.02')
    smic = D('216') / 218 * y['smic_jan'] if executive else y['smic_jan'] * D(hours) / HOURS
    smic = cents(cents(smic) * absence_ratio) + sum(overtime) * smic_hour
    all_gross, all_ceiling, all_smic = ytd['gross'] + gross, ytd['ceiling'] + ceiling, ytd['smic'] + smic
    t1 = min(all_gross, all_ceiling) - ytd['t1']
    t2 = max(D(0), all_gross - all_ceiling) - ytd['t2']
    cet_base = all_gross if all_gross > all_ceiling else D(0)
    cet = cet_base - ytd['cet']
    health = D(0) if number in ('P12', 'P13', 'P15') or (number, day) == ('P10', date(2026, 7, 31)) else D('29.00')
    senior = months_between(d(hired), day) >= 12
    mine = theirs = D(0)
    if executive:
        theirs = part(t1, D('1.50'))
    elif senior:
        mine = part(t1, D('0.25')) + part(t2, D('0.25'))
        theirs = part(t1, D('0.31')) + part(t2, D('0.31'))
    smic_ref = smic if number == 'P01' else cents(y['smic_jan'] * D(hours) / HOURS)
    er = [part(gross, D('7.00') if old and gross <= smic_ref * D('2.25') else D('13.00')), part(gross, D('3.45') if old and gross <= smic_ref * D('3.3') else D('5.25')),
          part(gross, D('2.40')), part(t1, D('8.55')), part(gross, y['uncapped_er']), part(t1, D('4.72')), part(t1, D('1.29')), part(gross, D('4.00')), part(gross, D('0.25')),
          part(gross, D('0.30')), part(t1, D('0.10')), part(gross, D('0.016')), part(gross, D('1.00')), part(gross, D('0.68')), theirs, health, part(theirs + health, D('8')),
          part(t2, D('12.95')), part(t2, D('1.62')), part(cet, D('0.21')), -cents(overtime[0] * D('1.50'))]
    if number in ('P12', 'P15'):       # CDD : compte personnel de formation (L6331-6) ; plus d'exception pour un étudiant depuis 2022
        er.append(part(gross, D('1.00')))
    due = max(D(0), gross - cents(inn_month(D(at(SHOP_SMIC, day))) / 2)) if apprentice else gross
    due1 = due if apprentice else t1
    ee = [part(due1, D('6.90')), part(due, D('0.40')), part(due1, D('3.15')), part(due1, D('0.86')), mine, health, part(t2, D('8.64')), part(t2, D('1.08')), part(cet, D('0.14'))]
    if executive:
        ee.append(part(gross, D('0.024')))
        er.append(part(gross, D('0.036')))
    csg = cents(due * D('0.9825')) + theirs + health
    non, crds = part(csg, D('2.40')), part(csg, D('0.50'))
    ee += [part(csg, D('6.80')), non, crds]
    extra = sum((lines.get(code, D(0)) for code in ('1100', '1120', '1130')), D(0))
    old_age = sum(ee[:4], D(0)) + sum(ee[6:9], D(0))      # réduction salariale : le taux effectif des cotisations de vieillesse, 11,31 % au plus
    ee.append(-part(extra, min(D('11.31'), four(old_age * 100 / gross))) if extra else D(0))
    if all_gross <= 0:
        c = D(0)
    elif old:
        c = min(max(four(D('0.3193') / D('0.6') * (D('1.6') * all_smic / all_gross - 1)), D(0)), D('0.3193'))
    else:
        c = D(0) if all_gross >= 3 * all_smic else min(four(D('0.02') + D('0.3781') * (D('1.75') * ((3 * all_smic / all_gross - 1) / 2).ln()).exp()), D('0.3981'))
    reduction = cents(all_gross * c) - ytd['reduction']
    employee = sum(ee, D(0))
    exempt = cents(extra * (1 - D('0.9825') * D('0.068') - (D('0.0025') if senior else 0)))
    net_social = gross - employee
    taxable = D(0) if apprentice else net_social + non + crds + health - exempt
    if sent is None:
        # Taux neutre. P15 n'y est pas : pour un CDD de deux mois au plus, l'abattement d'un demi-SMIC net imposable (CGI 204 H, III, 1 d)
        # la ramènerait à zéro ; le cas lui donne un taux transmis de 0 %.
        grid = NEUTRAL[max((since for since in NEUTRAL if since <= day), default=date(2026, 1, 1))]
        sent = next(value for up_to, value in grid if taxable < up_to)
    tax = part(taxable, D(sent))
    return {'lines': {code: amount for code, amount in lines.items() if amount}, 'gross': gross, 'employee': employee, 'employer': sum(er, D(0)) - reduction, 'reduction': reduction, 'c': c,
            'net_social': net_social, 'taxable': taxable, 'exempt': exempt, 'tax': tax, 'net': net_social - tax,
            'ytd': {'gross': all_gross, 'ceiling': all_ceiling, 'smic': all_smic, 'reduction': ytd['reduction'] + reduction, 't1': ytd['t1'] + t1, 't2': ytd['t2'] + t2, 'cet': cet_base}}


def shop_sick(number, day, lines, ytd, hour, first, last, start):
    """Le maintien de P06, jour par jour : 35 jours de net entier, puis 90 %, la loi d'abord quand elle fait aussi bien."""
    gone = weekdays(first, last)
    off = public_holidays(day.year)
    gone = [x for x in gone if x not in off]
    legal_end = start + timedelta(days=6 + 40)     # sept jours, puis 30 + 10 jours à 90 % (huit ans)
    full_end = start + timedelta(days=6 + 35)      # sept jours, puis 35 à 100 %
    kinds = {'1221': [], '1220': [], '1226': []}
    allowance = dict.fromkeys(kinds, 0)
    current = first
    while current <= last:
        if current > start + timedelta(days=6):
            code = '1221' if current <= full_end else '1220' if current <= legal_end else '1226'
            # une période sans heure à payer dans le mois (samedi 30 et dimanche 31 mai) : ses indemnités suivent la dernière période payée
            payable = any(current <= x <= last and (x <= legal_end) == (current <= legal_end) for x in gone) or kinds[code]
            allowance[code if payable else paid] += 1
            paid = code if payable else paid
            if current in gone:
                kinds[code].append(current)
        current += timedelta(days=1)
    lines = dict(lines) | {'1210': -cents(len(gone) * DAY_HOURS * hour)}
    due = lines['1000'] + lines['1050']
    if kinds['1220']:
        lines['1220'] = cents(len(kinds['1220']) * DAY_HOURS * four(hour * D('0.90'))) - cents(allowance['1220'] * SHOP_DAILY)
    code = '1226' if kinds['1226'] else '1221'
    share = D('0.90') if code == '1226' else D(1)
    kept_hours = len(kinds[code]) * DAY_HOURS
    ratio = lambda extra: (due + sum((extra.get(k, D(0)) for k in ('1210', '1220', '1221', '1226')), D(0))) / due

    def net(extra):
        return shop_figures(number, day, extra, ytd, absence_ratio=ratio(extra))['net_social']

    base = {k: v for k, v in lines.items() if k in ('1000', '1050', '1210', '1220')}
    worked = dict(base) | {code: cents(kept_hours * hour)}
    guaranteed = net(worked) - cents((net(worked) - net(base)) * (1 - share))
    target = guaranteed - ijss_net(cents(allowance[code] * SHOP_DAILY))
    amount = next(D(k) / 100 for k in range(0, 400000) if net(base | {code: D(k) / 100}) >= target)
    legal = cents(kept_hours * four(hour * D('0.90'))) - cents(allowance[code] * SHOP_DAILY) if code == '1221' else D(0)
    lines[code] = max(amount, legal)
    return lines, ratio(lines), {'heures': {k: len(v) * 7 for k, v in kinds.items() if v}, 'jours': allowance, 'net garanti': guaranteed, 'loi': legal}


def shop_payroll():
    """Les 166 bulletins du cas : {(matricule, 'AAAA-MM'): bulletin}."""
    slips = {}
    for number, (hired, left, level, hours, per_day, _, _) in SHOP.items():
        hired, left, hours, per_day = d(hired), left and d(left), D(hours), D(per_day)
        history, base_pay = {}, {}
        for month in ['2025-12'] + [f'2026-{m:02d}' for m in range(1, 13)]:
            day = month_end(month); first = day.replace(day=1)
            if hired > day or (left and left < first):
                continue
            if not history or month == '2026-01':
                ytd = dict.fromkeys(('gross', 'ceiling', 'smic', 'reduction', 't1', 't2', 'cet'), D(0))
            salary, pause = shop_salary(number, day), shop_break(number, day)
            monthly, own_hour, off = salary + pause, four(salary / hours), public_holidays(day.year)
            lines, extra, ratio, present = {'1000': salary, '1050': pause}, {}, D(1), None
            hour = four(monthly / (len([x for x in weekdays(first, day) if x not in off]) * per_day))
            overtime = SHOP_HOURS.get((number, month), (0, 0, 0))
            for code, count, raise_ in zip(('1100', '1120', '1130'), overtime, ('1.25', '1.10', '1.25')):
                lines[code] = cents(count * four(own_hour * D(raise_)))
            lines['1051'] = cents(cents(sum(overtime) * D('0.05')) * own_hour)
            base_pay[month] = monthly
            if (number, month) in SHOP_LEAVE:
                start, end = map(d, SHOP_LEAVE[number, month])
                span = [start + timedelta(days=i) for i in range((end - start).days + 1)]
                taken, worked = D(sum(x.weekday() < 6 and x not in off for x in span)), D(sum(x.weekday() < 5 and x not in off for x in span))
                kept = cents(worked * per_day * hour)
                # Référence : l'année de juin à mai d'avant ; avant décembre 2025, le salaire et la pause de chaque mois, sans la prime.
                before = D(12 if month == '2026-02' else 6) if number != 'P13' else D(3)
                reference = before * (shop_salary(number, date(2025, 11, 30)) + shop_break(number, date(2025, 11, 30)))
                if month != '2026-02':
                    reference += sum(v for k, v in history.items() if '2025-12' <= k <= '2026-05')
                acquired = 23 if number == 'P13' else 30
                tenth = cents(cents(reference * taken / acquired) * D('0.10'))
                lines['1300'], lines['1310'] = -kept, max(kept, tenth)
                extra = {'jours': taken, 'heures': worked * per_day, 'maintien': kept, 'dixième': tenth}
            if (number, month) == ('P10', '2026-07'):        # congé sans solde : tout le mois
                lines['1200'], ratio = -monthly, D(0)
                base_pay[month] = D(0)
            if number == 'P06' and month in ('2026-04', '2026-05', '2026-06'):
                start, end = date(2026, 4, 13), date(2026, 6, 5)
                lines, ratio, extra = shop_sick(number, day, lines, ytd, hour, max(first, start), min(day, end), start)
            gone = (hired - first).days if hired > first else (day - left).days if left and left < day else 0
            if gone:     # au calendaire, règle dite par Peyra : le dimanche 1er mars retire un trente et unième à P09, embauchée le lundi 2
                present = days_in_month(day) - gone
                lines['1230'] = -cents(gone * four(monthly / days_in_month(day)))
                ratio = (monthly + lines['1230']) / monthly
                base_pay[month] += lines['1230']
            if month[5:] == '12' and number != 'P01' and months_between(hired, day + timedelta(days=1)) >= 12:
                november = shop_salary(number, day.replace(month=11, day=30)) + shop_break(number, day.replace(month=11, day=30))
                lines['1030'] = cents(sum(v for k, v in base_pay.items() if k != month) / 12) if (number, month) == ('P10', '2026-12') else november
            if number in ('P14', 'P15') and left <= day:
                if number == 'P15':
                    lines['1500'] = part(sum(history.values()) + sum(lines.values()), D(10))
                    reference, taken, acquired = sum(history.values()) + sum(lines.values()), D(5), D(5)
                else:        # 30 jours de juin 2025 à mai 2026 moins 6 de février... pris sur la période d'avant : 30 entiers, et 2 de juin
                    reference = 6 * (shop_salary(number, date(2025, 11, 30)) + shop_break(number, date(2025, 11, 30))) + sum(history.values()) + sum(lines.values())
                    taken, acquired = D(32), D(32)
                kept, tenth = cents(cents(taken / 6 * per_day * 5) * hour), cents(cents(reference * taken / acquired) * D('0.10'))
                lines['1320'] = max(kept, tenth)
                extra = {'maintien': kept, 'dixième': tenth, 'référence': reference}
            slip = shop_figures(number, day, lines, ytd, present, ratio, overtime)
            ytd = slip.pop('ytd')
            history[month] = slip['gross'] - lines.get('1030', D(0))
            slips[number, month] = slip | {'extra': extra}
    return slips


if __name__ == '__main__':
    for case in CASES:
        lines = ' '.join(f'{code} {amount}' for code, amount in case['lines'].items())
        print(f"== {case['name']} ({case['day']}) : {lines}")
        extra = {k: v for k, v in case.items() if k in ('hours', 'hourly', 'minimum', 'legal', 'agreement', 'smic_month', 'exempt', 'smic')}
        print(f"   brut {case['gross']} ; C {case['c']} ; réduction {case['reduction']} ; hors brut {case['outside']} ; {extra}")
        print('   salariales, patronales, net social, net imposable, impôt, net payé, coût :', ', '.join(str(x) for x in case['figures']))

    print('\n== IDCC 787, Expertise Trois Rivières : brut ; salariales, patronales, net social, net imposable, impôt, net payé, coût')
    for (number, month), slip in cabinet_payroll().items():
        lines = ' '.join(f'{code} {amount}' for code, amount in slip['lines'].items())
        floor = '' if slip['minimum'] is None else f" ; minimum {slip['minimum']} pour {slip['salary']}"
        print(f"{number} {month} : {' '.join(str(x) for x in slip['figures'])}")
        print(f"   {lines} ; C {slip['c']} ; réduction {slip['reduction']}{floor}" + (f" ; {({k: str(v) for k, v in slip['extra'].items()})}" if slip['extra'] else ''))

    print('\n== IDCC 1979, Auberge des Hautes-Fourmes : brut ; salariales, patronales, net social, net imposable, impôt, net payé, coût')
    for (number, month), slip in inn_payroll().items():
        lines = ' '.join(f'{code} {amount}' for code, amount in slip['lines'].items())
        print(f"{number} {month} :", ' '.join(str(slip[x]) for x in ('gross', 'employee', 'employer', 'net_social', 'taxable', 'tax', 'net')), slip['gross'] + slip['employer'])
        print(f"   {lines} ; C {slip['c']} ; réduction {slip['reduction']}" + (f" ; indemnité {slip['severance']}" if slip['severance'] else ''))

    print('\n== IDCC 2216, Le Panier des Sucs : brut ; salariales, patronales, net social, net imposable, impôt, net payé, coût')
    for (number, month), slip in shop_payroll().items():
        lines = ' '.join(f'{code} {amount}' for code, amount in slip['lines'].items())
        print(f"{number} {month} :", ' '.join(str(slip[x]) for x in ('gross', 'employee', 'employer', 'net_social', 'taxable', 'tax', 'net')), slip['gross'] + slip['employer'])
        print(f"   {lines} ; C {slip['c']} ; réduction {slip['reduction']}" + (f" ; {({k: str(v) for k, v in slip['extra'].items()})}" if slip['extra'] else ''))
