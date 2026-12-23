#!/usr/bin/env python3
"""Bulletins de référence de l'étape 4.3c (net, prélèvement à la source, cumuls), calculés à part du
moteur de Peyra : Python, décimal exact, aucun fichier du dépôt lu. Les taux sont recopiés à la main des
données préparées (plan/donnees/reglementaire/social-2025.yaml et social-2026.yaml) ; chaque montant
est base × taux arrondi au centime au demi supérieur, rubrique par rubrique (DECISIONS 4.3b).

Lancer : python3 -I tests/Service/Payroll/Engine/reference/bulletins_4_3c.py
Les montants attendus de PayslipNetTest et PayslipYearToDateTest sont ceux que ce script imprime ; ceux de
PayslipMonthTest (étape 4.3d : entrée et sortie en cours de mois, absences, maintien maladie) aussi, cas
« 4.3d » en fin de fichier.

Règles de 4.3d, reprises des sources et non du moteur :
- salaire d'un mois incomplet : jours hors contrat × (salaire ÷ jours du mois, 4 décimales), arrondi au centime ;
- absences plafonnées au salaire du contrat ;
- plafond du mois = PMSS × (jours calendaires de la période d'emploi − journées entières d'absence sans aucun
  versement) ÷ jours du mois, arrondi au centime (R242-2 CSS ; fiche consigne DSN 2713, net-entreprises) ;
- SMIC de référence corrigé selon le rapport salaire dû ÷ salaire dû si présent tout le mois, sur les seuls
  éléments affectés par l'absence (salaire, absences, sorties, maintien), arrondi une fois (D241-7 IV) ;
- maintien de salaire : heures maintenues × (taux horaire × 90 %, 4 décimales), arrondi, moins les IJSS saisies.

Règles de 4.3e (apprenti, solde de tout compte), reprises des sources et non du moteur (cas 13 à 19) :
- apprenti, contrat commencé depuis le 01/03/2025 : cotisations salariales légales et conventionnelles, CSG et CRDS
  sur la part du brut au-delà de 50 % du SMIC mensuel ; commencé avant : cotisations au-delà de 79 % du SMIC, ni CSG
  ni CRDS (service-public F2918). Seuil = SMIC mensuel du jour × part × jours de la période d'emploi ÷ jours du mois,
  arrondi une fois au centime ; la part exonérée vient en déduction de la base de chaque rubrique qui commence au
  premier euro (tranche 1, brut entier, 4 plafonds, tranches 1 et 2) ; l'assiette CSG est (brut − seuil) abattue de
  1,75 % plus les parts patronales santé et prévoyance ;
- salaire d'apprenti exonéré d'impôt dans la limite annuelle du SMIC (F11249 : 21 622 € pour 2025), consommée
  au fil de l'année : exonéré du mois = min(net imposable avant exonération, limite − déjà exonéré) ;
- indemnité de fin de CDD : 10 % de la rémunération brute du contrat (mois précédents + brut du dernier mois avant
  les indemnités, F803), due à la fin du terme ; indemnité compensatrice de congés payés : le plus favorable du
  maintien (heures des jours restants × taux horaire) et du dixième de la période de référence (mois précédents +
  brut du dernier mois, indemnité de fin de contrat comprise) × jours restants ÷ jours acquis ;
- indemnité légale de licenciement : salaire de référence × (1/4 par année jusqu'à 10 ans + 1/3 au-delà), les mois
  complets d'une année incomplète au prorata, arrondi une fois (F987) ; ancienneté du jour d'embauche au lendemain
  du dernier jour ;
- indemnité de rupture (licenciement, rupture conventionnelle) : exonérée d'impôt pour le montant légal, au-delà
  dans la limite du plus grand de 2 × la rémunération brute de l'année précédente et de 50 % de l'indemnité, sans
  dépasser 6 PASS (F408) ; exonérée de cotisations dans la même limite et dans celle de 2 PASS, rien au-delà de 10
  PASS ; CSG et CRDS, sans abattement, sur ce qui dépasse le plus petit du montant légal et de la part exonérée de
  cotisations ; contribution patronale sur la part exonérée d'une rupture conventionnelle, 30 % en 2025, 40 % en 2026.

Règles de 4.8a (ruptures, préavis, retraite), reprises des sources et non du moteur (cas 20 à 29) :
- préavis non effectué à la demande de l'employeur (L1234-5) : le contrat va jusqu'à la fin du préavis ; les jours
  calendaires dispensés du mois sont retirés du salaire et payés en indemnité compensatrice, au même taux journalier
  (salaire ÷ jours du mois, 4 décimales) : le brut ne change pas, l'indemnité entre dans le dixième des congés ;
- faute grave ou lourde : ni préavis ni indemnité légale (L1234-1, L1234-9), l'indemnité compensatrice de congés due
  (L3141-28) ;
- indemnité légale de licenciement : droit ouvert par 8 mois d'ancienneté à la date d'envoi de la lettre, montant sur
  l'ancienneté à la fin du préavis (F987) ;
- part d'une indemnité de rupture au-delà de la limite d'exonération (CSS L242-1 II 7°) : soumise à cotisations comme
  un salaire (dans le brut), sa CSG et sa CRDS sans abattement sur leurs rubriques ; l'impôt sur ce qui dépasse la
  limite fiscale (CGI 80 duodecies : 6 PASS, 5 PASS pour une mise à la retraite), moins la CSG déductible (6,80 %) sur
  la part imposable de l'assiette CSG ;
- rupture conventionnelle d'un salarié en droit à pension : imposable en totalité (80 duodecies 6°), mais exonérée de
  cotisations dans les limites des a et b du 6° et de 2 PASS (L242-1 II 7°, version du 28/12/2023) ;
- départ volontaire à la retraite (D1237-1 : 1/2, 1, 1,5, 2 mois après 10, 15, 20, 30 ans) : soumis et imposable en
  totalité (F13965) ; mise à la retraite (L1237-7) : au moins l'indemnité légale de licenciement, contribution
  patronale L137-12 sur sa part exonérée ;
- CDD rompu par l'employeur hors faute grave (L1243-4) : indemnité de fin de contrat et dommages-intérêts égaux aux
  salaires jusqu'au terme (mois entiers, ou jours calendaires × salaire ÷ jours du mois), soumis et imposables.

Règle de 9A.6 (prime d'ancienneté conventionnelle de l'IDCC 3222), reprise du texte et non du moteur (cas 33 à 35) :
- art. 20 et annexe 1 de l'accord du 29 janvier 2025 (montants repris par les accords de 2026) : un montant mensuel par
  niveau pour 151,67 h au dernier seuil atteint (3, 6, 9, 12, 15 ans), l'ancienneté lue de l'embauche au dernier jour
  du mois ; au prorata des heures d'un temps partiel (le texte se tait, L3123-5) ; une prime d'entreprise plus forte en
  tient lieu, la convention paie le complément (rubrique 1015, soumise comme un salaire).

Règles de 9A.7 (prime de vacances et jour férié travaillé de l'IDCC 3222), reprises des textes et non du moteur (cas 36 à
39) :
- congés payés pris (L3141-24) : les heures retirées du salaire au taux horaire, et l'indemnité, le plus favorable du
  maintien (les mêmes heures au taux horaire) et du dixième (brut de la période de référence × jours pris ÷ jours acquis,
  au centime, × 10 %) ;
- prime de vacances (art. 21 de la convention, « 20 % de l'indemnité de congés payés ») : 20 % de l'indemnité de congés
  payés pris du bulletin, soumise comme un salaire ; versée sur les congés eux-mêmes, elle n'entre pas dans le dixième
  (ni dans la référence de l'indemnité compensatrice du dernier mois) ;
- jour férié travaillé (art. 25) : heures travaillées × taux horaire habituel majoré de 100 % (la majoration seule, le
  salaire mensualisé payant déjà ces heures), taux à 4 décimales.

Règles de 9A.11 (indemnités de licenciement et de retraite de l'IDCC 3222), reprises des textes et non du moteur (cas 43
à 47) :
- licenciement (art. 50, version du 19/01/2017) : 8 mois d'ancienneté ; 1/5 de mois de salaire par année jusqu'à 10 ans,
  1/3 de la 11e à la 20e, 1/2 au-delà, tranche par tranche, les mois complets au prorata (comme la loi), plafond de 12
  mois ; salaire de référence le plus favorable du douzième des douze derniers mois et du tiers des trois derniers (celui
  de la loi) ; la plus forte de l'indemnité légale et de la conventionnelle est versée, et c'est elle qui borne les
  exonérations (CGI 80 duodecies 3° b, CSS L136-1-1 III 5° : « le montant prévu par la convention collective de branche
  [...] ou, à défaut, par la loi ») ;
- départ volontaire à la retraite (art. 51) : 1 mois après 10 ans, 1,5 après 15, 2,5 après 20, 4 après 30 (dernier seuil
  atteint), contre 1/2, 1, 1,5, 2 de la loi : la plus forte, soumise et imposable en totalité ;
- mise à la retraite (art. 52) : l'indemnité légale de licenciement, la même que sans convention.

Règle de 4.8b (maintien de salaire aux deux tiers), reprise de la source et non du moteur (cas 30 à 32) :
- après les jours à 90 %, les trente suivants à « deux tiers de cette même rémunération » (code du travail D1226-1 2°,
  lu sur Légifrance) : heures maintenues × (taux horaire × 2 ÷ 3 exactement, 4 décimales), arrondi au centime, moins les
  indemnités journalières de ces jours (et la part patronale d'une prévoyance, D1226-5), jamais négatif ; comme la part
  à 90 %, elle entre dans le salaire dû qui corrige le SMIC de référence.
"""
from datetime import date, timedelta
from fractions import Fraction
from decimal import Decimal as D, ROUND_HALF_UP, getcontext

getcontext().prec = 40


def r2(x):
    return x.quantize(D('0.01'), rounding=ROUND_HALF_UP)


def r4(x):
    return x.quantize(D('0.0001'), rounding=ROUND_HALF_UP)


def pct(base, rate):
    return r2(base * D(rate) / 100)


def power(x, p):
    # x ** 1.75 = x * sqrt(sqrt(x)) ** 3, en décimal exact (prec 40)
    if x <= 0:
        return D(0)
    q = x.sqrt().sqrt()
    return x * q * q * q if p == D('1.75') else None


YEARS = {
    2026: dict(pss=D('4005'), smic=D('1823.03'), smic_h=D('12.02'), health='13', family='5.25',
               old_uncapped_er='2.11', unemployment='4.00', regime='rgdu'),
    2025: dict(pss=D('3925'), smic=D('1801.80'), smic_h=D('11.88'), health='13', family='5.25',
               old_uncapped_er='2.02', unemployment='4.00', regime='rgcp'),
}
# Grilles mensuelles du taux neutre (BOI-BAREME-000037), métropole : (borne basse incluse, taux).
GRID_MAY_2026 = [(0, '0'), (1635, '0.5'), (1698, '1.3'), (1807, '2.1'), (1928, '2.9'), (2060, '3.5'), (2170, '4.1'),
                 (2315, '5.3'), (2738, '7.5'), (3135, '9.9'), (3571, '11.9'), (4019, '13.8'), (4690, '15.8'),
                 (5624, '17.9'), (7037, '20'), (8789, '24'), (12200, '28'), (16523, '33'), (25937, '38'), (55558, '43')]
GRID_JAN_2026 = [(0, '0'), (1620, '0.5'), (1683, '1.3'), (1791, '2.1'), (1911, '2.9'), (2042, '3.5'), (2151, '4.1'),
                 (2294, '5.3'), (2714, '7.5'), (3107, '9.9'), (3539, '11.9'), (3983, '13.8'), (4648, '15.8'),
                 (5574, '17.9'), (6974, '20'), (8711, '24'), (12091, '28'), (16376, '33'), (25706, '38'), (55062, '43')]

# Grille de janvier à avril 2025 (données préparées, social-2025.yaml), premières tranches seulement.
GRID_2025 = [(0, '0'), (1591, '0.5'), (1653, '1.3'), (1759, '2.1'), (1877, '2.9'), (2006, '3.5'), (2113, '4.1')]


def neutral(grid, base):
    rate = D(0)
    for low, r in grid:
        if base >= low:
            rate = D(r)
    return rate


def bracket(gross, ceiling, lo, hi):
    """Part d'un brut (cumulé) entre lo et hi plafonds (cumulés)."""
    return max(D(0), min(gross, hi * ceiling) - lo * ceiling)


def payslip(case):
    Y = dict(YEARS[case['year']])
    if case['year'] == 2025 and case.get('month', 12) < 5:   # avant le 1er mai 2025 : chômage 4,05 %, T 0,3194
        Y.update(unemployment='4.05', T='0.3194')
    pss = Y['pss']
    salary = D(case['salary'])
    hours = D(case.get('hours', '151.67'))
    hourly = r4(salary / hours)
    rows = {}
    gross_rows = {'1000': salary}
    if 'seniority' in case:
        gross_rows['1010'] = pct(salary, case['seniority'])
    # 9A.6 : prime d'ancienneté conventionnelle (IDCC 3222, mode minimum), montant de la grille au dernier seuil atteint
    # recopié du texte ; au prorata des heures d'un temps partiel ; la prime d'entreprise (1010) en tient lieu jusqu'à son
    # montant : 1015 paie la différence, rien si elle la couvre.
    if 'agreement_seniority' in case:
        conventional = D(case['agreement_seniority'])
        if hours < D('151.67'):
            conventional = r2(conventional * hours / D('151.67'))
        if conventional > gross_rows.get('1010', D(0)):
            gross_rows['1015'] = conventional - gross_rows.get('1010', D(0))
    ot = D(0)
    ot_hours = D(0)
    if 'ot25' in case:
        rate = r4(hourly * D('1.25'))
        gross_rows['1100'] = r2(D(case['ot25']) * rate)
        ot += gross_rows['1100']
        ot_hours += D(case['ot25'])
    if 'car' in case:
        gross_rows['1400'] = D(case['car'])
    # 4.3d : absences au taux horaire, entrée ou sortie en jours calendaires, plafonnées au salaire.
    days = D(case.get('days_in_month', '30'))
    left = salary
    deductions = []
    if 'unpaid_hours' in case:
        deductions.append(('1200', r2(D(case['unpaid_hours']) * hourly)))
    if 'sick_hours' in case:
        deductions.append(('1210', r2(D(case['sick_hours']) * hourly)))
    if 'outside_days' in case:
        daily = r4(salary / days)
        deductions.append(('1230', r2(D(case['outside_days']) * daily)))
    affected = salary
    for code, amount in deductions:
        amount = min(amount, left)
        left -= amount
        gross_rows[code] = -amount
        affected -= amount
    if 'maintained_hours' in case:
        maintained = r2(D(case['maintained_hours']) * r4(hourly * D('0.90'))) - D(case.get('ijss', '0'))
        gross_rows['1220'] = max(D(0), maintained)
        affected += gross_rows['1220']
    if 'two_thirds_hours' in case:
        two_thirds = r2(D(case['two_thirds_hours']) * r4(hourly * 2 / 3)) - D(case.get('two_thirds_ijss', '0'))
        gross_rows['1225'] = max(D(0), two_thirds)
        affected += gross_rows['1225']
    # 9A.9a : maintien conventionnel (IDCC 3222, art. 35), heures au taux horaire × taux de la période (en %), moins les
    # IJSS des jours de la rubrique ; jamais négatif.
    # 9A.9b : ce que le plafond au net retire, pris sur les rubriques conventionnelles dans leur ordre.
    cut = D(case.get('agreement_cut', '0'))
    for code, sick_hours, sick_rate, sick_ijss in case.get('agreement_sick', ()):
        kept = max(D(0), r2(D(sick_hours) * r4(hourly * D(sick_rate) / 100)) - D(sick_ijss))
        taken = min(cut, kept)
        cut -= taken
        gross_rows[code] = kept - taken
        affected += gross_rows[code]
    # 4.8a : préavis non effectué payé, jours calendaires dispensés du mois retirés puis payés.
    if 'notice_days' in case:
        notice = r2(D(case['notice_days']) * r4(salary / days))
        gross_rows['1240'] = -notice
        gross_rows['1340'] = notice
    # 9A.7 : congés payés pris (maintien ou dixième), prime de vacances de 20 % de leur indemnité ; jour férié travaillé.
    if 'leave' in case:
        lv = case['leave']
        kept = r2(D(lv['hours']) * hourly)
        gross_rows['1300'] = -kept
        gross_rows['1310'] = max(pct(r2(D(lv['reference']) * D(lv['days']) / D(lv['acquired'])), '10'), kept)
        if 'holiday_bonus' in case:
            gross_rows['1350'] = pct(gross_rows['1310'], case['holiday_bonus'])
    if 'holiday_hours' in case:
        gross_rows['1150'] = r2(D(case['holiday_hours']) * r4(hourly * D(case['holiday_premium']) / 100))
    # 4.3e : indemnité de fin de CDD, puis indemnité compensatrice de congés payés (la prime de vacances hors du dixième).
    if 'precarite_before' in case:
        gross_rows['1500'] = pct(D(case['precarite_before']) + sum(gross_rows.values(), D(0)), '10')
    if 'iccp' in case:
        c = case['iccp']
        reference = D(c['reference_before']) + sum((a for k, a in gross_rows.items() if k != '1350'), D(0))
        tenth = pct(r2(reference * D(c['days']) / D(c['acquired'])), '10')
        gross_rows['1320'] = max(tenth, r2(D(c['hours']) * hourly))
    # 4.8a : la part d'une indemnité de rupture soumise à cotisations entre au brut, après les congés.
    sev = case.get('severance')
    info = indemnity(case['year'], sev, salary) if sev else None
    severance_gross = D(0)
    if info and info['subject']:
        gross_rows[info['gross_code']] = info['subject']
        severance_gross = info['subject']
    gross = sum(gross_rows.values(), D(0))
    pss = pss if 'present_days' not in case and 'unpaid_days' not in case else \
        r2(pss * (D(case.get('present_days', days)) - D(case.get('unpaid_days', '0'))) / days)
    presence = min(D(1), max(D(0), affected / salary))
    # Cumuls de l'année avant ce bulletin, puis avec lui.
    before = case.get('before', {})
    g0, c0 = D(before.get('gross', '0')), D(before.get('ceiling', '0'))
    g1, c1 = g0 + gross, c0 + pss

    def tranche(lo, hi):
        return bracket(g1, c1, lo, hi) - bracket(g0, c0, lo, hi)

    t1, t2, t12, t4 = tranche(0, 1), tranche(1, 8), tranche(0, 8), tranche(0, 4)
    executive = case.get('executive', False)
    # 4.3e : apprenti, part exonérée du mois (seuil proratisé sur les jours de la période d'emploi).
    app = case.get('apprentice')
    exempt_part = D(0)
    if app:
        share = D('50') if app == 'new' else D('79')
        exempt_part = r2(D(case['smic_now']) * share / 100 * D(case.get('present_days', days)) / days)

    def add(code, base, ee, er, lo=0):
        if base == 0:
            return
        ee_base = max(D(0), base - exempt_part) if (app and ee and lo == 0) else base
        rows[code] = (base, ee, pct(ee_base, ee) if ee else D(0), er, pct(base, er) if er else None, ee_base)

    health, family = Y['health'], Y['family']
    if case['year'] == 2025:   # taux réduits de 2025 : brut ≤ 2,25 (3,3) SMIC de référence du mois
        smic_ref = r2(Y['smic'] * hours * affected / (D('151.67') * salary)) + r2(Y['smic_h'] * ot_hours)
        health = '7' if gross <= D('2.25') * smic_ref else '13'
        family = '3.45' if gross <= D('3.3') * smic_ref else '5.25'
    add('2000', gross, None, health)
    health_flat = D('28.00') if case.get('health_flat', True) else D(0)
    if health_flat:
        rows['2010'] = (None, None, health_flat, None, health_flat)   # complémentaire santé de la démonstration
    if executive:
        add('2050', t1, None, '1.50')
    add('2100', gross, None, '2.10')
    add('2200', t1, '6.90', '8.55')
    add('2210', gross, '0.40', Y['old_uncapped_er'])
    add('2300', t1, '3.15', '4.72')
    add('2310', t1, '0.86', '1.29')
    add('2320', t2, '8.64', '12.95', lo=1)
    add('2330', t2, '1.08', '1.62', lo=1)
    if g1 > c1:   # CET : salaire (cumulé) au-dessus du plafond (cumulé)
        add('2340', t12, '0.14', '0.21')
    add('2400', gross, None, family)
    add('2500', t4, None, Y['unemployment'])
    add('2510', t4, None, '0.25')
    if executive:
        add('2520', t4, '0.024', '0.036')
    add('2600', gross, None, '0.30')
    add('2610', t1, None, '0.10')
    add('2630', gross, None, '0.016')
    add('2640', gross, None, '0.55')
    if case.get('fixed_term'):   # compte personnel de formation des titulaires de CDD (L6331-6)
        add('2655', gross, None, '1')
    add('2660', gross, None, '0.68')
    # CSG : 98,25 % du brut dans la limite de 4 plafonds du mois + parts patronales santé et prévoyance.
    employer_provident = health_flat + (rows['2050'][4] if '2050' in rows else D(0))
    if app != 'old':   # un apprenti de l'ancien régime ne paie ni CSG ni CRDS
        subject = max(D(0), gross - severance_gross - exempt_part)
        abated = min(subject, 4 * pss)
        csg_base = r2(abated * D('0.9825')) + (subject - abated) + employer_provident
        for code, rate in (('2800', '6.80'), ('2810', '2.40'), ('2820', '0.50')):
            if csg_base:
                rows[code] = (csg_base, rate, pct(csg_base, rate), None, None, csg_base)
    # Réduction salariale sur HS : taux effectif vieillesse (≤ 11,31 %).
    if ot:
        weighted = sum((rows[c][0] * D(rows[c][1]) for c in ('2200', '2210', '2300', '2310', '2320', '2330', '2340') if c in rows and rows[c][1]), D(0))
        eff = r4(weighted / gross)
        rate = min(eff, D('11.31'))
        rows['2910'] = (ot, rate, -pct(ot, rate), None, None)
        rows['2920'] = (ot_hours, None, D(0), '1.50', -r2(ot_hours * D('1.50')))
    # Réduction générale, régularisation progressive : coefficient sur les cumuls.
    smic_month = r2(Y['smic'] * hours * affected / (D('151.67') * salary)) + r2(Y['smic_h'] * ot_hours)
    s0 = D(before.get('smic', '0'))
    s1 = s0 + smic_month
    red0 = D(before.get('reduction', '0'))
    if g1 <= 0 or s1 <= 0:
        C, T = D(0), D('0.3981') if Y['regime'] == 'rgdu' else D(Y.get('T', '0.3193'))
    elif Y['regime'] == 'rgdu':
        if g1 < 3 * s1:
            x = (3 * s1 / g1 - 1) / 2
            C = min(r4(D('0.02') + D('0.3781') * power(x, D('1.75'))), D('0.3981'))
        else:
            C = D(0)
        T = D('0.3981')
    else:
        T = D(Y.get('T', '0.3193'))
        C = min(r4(T / D('0.6') * (D('1.6') * s1 / g1 - 1)), T) if g1 < D('1.6') * s1 else D(0)
    red1 = r2(C * g1)
    month_red = red1 - red0
    if month_red != 0:
        rows['2900'] = (gross, None, D(0), C, -month_red)
    urssaf = r2(month_red * (T - D('0.0601')) / T)
    severance = D(0)
    if info:
        severance = info['exempt']
        rows.update(info['rows'])
    employee = sum((r[2] for r in rows.values()), D(0))
    employer = sum((r[4] or D(0) for r in rows.values()), D(0))
    # Net imposable : + CSG/CRDS non déductibles + part patronale santé (pas la prévoyance) − HS exonérées.
    nd = sum((rows[c][2] for c in ('2810', '2820', '2830', '2840', '2850') if c in rows), D(0))
    exempt = D(0)
    if ot:
        others = sum((rows[c][5] * D(rows[c][1]) for c in rows if c not in ('2800', '2810', '2820', '2910') and rows[c][0] is not None and rows[c][1] and c != '2920'), D(0))
        eff_all = others / gross
        on_ot = pct(ot, eff_all) + rows['2910'][2]          # cotisations salariales des HS, réduction déduite
        csg_ot = r2(ot * D('0.9825') * D('6.80') / 100)
        exempt = max(D(0), ot - on_ot - csg_ot)
        left = D('7500') - D(before.get('exempt', '0'))
        exempt = min(exempt, max(D(0), left))
    net_taxable = gross - employee + nd + health_flat - exempt
    if info:   # 4.8a : la part imposable de l'indemnité, moins sa CSG déductible, au lieu de ce que le brut en compte
        net_taxable += info['taxable'] - severance_gross - pct(min(info['csg_base'], info['taxable']), '6.80')
    app_exempt = D(0)
    if app:   # salaire d'apprenti exonéré d'impôt dans la limite annuelle du SMIC
        left_app = max(D(0), D(case['app_limit']) - D(before.get('app_exempt', '0')))
        app_exempt = min(max(D(0), net_taxable), left_app)
        net_taxable -= app_exempt
    net_social = gross - employee
    car = gross_rows.get('1400', D(0))
    meals = r2(D(case.get('meals', '0')) * D(case.get('meal_price', '0')))
    expenses = D(case.get('expenses', '0'))
    advance = D(case.get('advance', '0'))
    before_tax = gross - employee - car + meals + expenses - advance + severance
    if 'pas' in case:
        rate = D(case['pas'])
    else:
        rate = neutral(case['grid'], net_taxable)
    tax = pct(net_taxable, rate)
    return dict(gross=gross, rows={**{c: (None, None, a, None, None) for c, a in gross_rows.items()}, **rows}, t1=t1, t2=t2, C=C, smic=smic_month, pss=pss, red_month=month_red, red_cum=red1,
                urssaf=urssaf, retirement=month_red - urssaf, employee=employee, employer=employer,
                net_social=net_social, net_taxable=net_taxable, exempt=exempt, before_tax=before_tax,
                pas_rate=rate, pas=tax, app_exempt=app_exempt, severance=severance, exempt_part=exempt_part, net=before_tax - tax, cost=gross + employer,
                cum=dict(gross=g1, ceiling=c1, smic=s1, reduction=red1, net_taxable=D(before.get('net_taxable', '0')) + net_taxable,
                         exempt=D(before.get('exempt', '0')) + exempt, app_exempt=D(before.get('app_exempt', '0')) + app_exempt))


PASS = {2025: D('47100'), 2026: D('48060')}
RC_RATE = {2025: '30', 2026: '40'}


def months_between(start, end):
    return (end.year - start.year) * 12 + end.month - start.month - (1 if end.day < start.day else 0)


def legal_indemnity(reference, hired, last_day, notified=None):
    """Indemnité légale de licenciement (F987) et l'ancienneté en mois complets : droit sur l'ancienneté à la
    notification (8 mois), montant sur l'ancienneté à la fin du préavis (lendemain du dernier jour)."""
    if months_between(hired, notified or last_day) < 8:
        return D(0), 0
    months = months_between(hired, last_day + timedelta(days=1))
    years = Fraction(months, 12)
    amount = Fraction(str(reference)) * (min(years, 10) * Fraction(1, 4) + max(years - 10, 0) * Fraction(1, 3))
    return r2(D(amount.numerator) / D(amount.denominator)), months


def conventional_3222(reference, hired, last_day, notified=None):
    """Indemnité conventionnelle de licenciement de l'IDCC 3222 (art. 50) : 8 mois d'ancienneté à la notification ;
    1/5 de mois par année jusqu'à 10 ans, 1/3 de 10 à 20 ans, 1/2 au-delà, tranche par tranche, les mois complets
    d'une année incomplète au prorata ; au plus 12 mois de salaire ; arrondie une fois au centime."""
    if months_between(hired, notified or last_day) < 8:
        return D(0)
    years = Fraction(months_between(hired, last_day + timedelta(days=1)), 12)
    months = min(years, 10) * Fraction(1, 5) + min(max(years - 10, 0), 10) * Fraction(1, 3) + max(years - 20, 0) * Fraction(1, 2)
    amount = Fraction(str(reference)) * min(months, 12)
    return r2(D(amount.numerator) / D(amount.denominator))


def damages(salary, last_day, term):
    """Dommages-intérêts L1243-4 : salaires du lendemain du dernier jour au terme, mois entiers ou jours calendaires."""
    total, day = D(0), last_day + timedelta(days=1)
    while day <= term:
        nxt = date(day.year + (day.month == 12), day.month % 12 + 1, 1)
        end = min(term, nxt - timedelta(days=1))
        n, in_month = (end - day).days + 1, (nxt - timedelta(days=1)).day
        total += salary if n == in_month else r2(n * r4(salary / in_month))
        day = nxt
    return total


def indemnity(year, sev, salary):
    """Une indemnité de rupture : montant, part exonérée de cotisations (hors brut), part soumise (au brut), part
    imposable, assiette CSG, lignes de CSG/CRDS et de contribution patronale."""
    P = PASS[year]
    kind = sev['kind']
    # 9A.11 : sous l'IDCC 3222, la plus forte de la légale et de la conventionnelle, qui borne aussi les exonérations.
    agreement = sev.get('agreement') == '3222'
    if kind == 'departure':
        years = months_between(sev['hired'], sev['last_day'] + timedelta(days=1)) // 12
        months = D('2') if years >= 30 else D('1.5') if years >= 20 else D('1') if years >= 15 else D('0.5') if years >= 10 else D(0)
        if agreement:
            months = max(months, D('4') if years >= 30 else D('2.5') if years >= 20 else D('1.5') if years >= 15 else D('1') if years >= 10 else D(0))
        amount = legal = r2(D(sev['reference']) * months)
        tax_exempt = social_exempt = D(0)
    elif kind == 'damages':
        amount = legal = damages(salary, sev['last_day'], sev['term'])
        tax_exempt = social_exempt = D(0)
    else:
        legal, _ = legal_indemnity(D(sev['reference']), sev['hired'], sev['last_day'], sev.get('notified'))
        if agreement and kind != 'mr':   # la mise à la retraite de 3222 (art. 52) est l'indemnité légale de licenciement
            legal = max(legal, conventional_3222(D(sev['reference']), sev['hired'], sev['last_day'], sev.get('notified')))
        amount = D(sev['agreed']) if sev.get('agreed') else legal
        cap = 5 if kind == 'mr' else 6
        limit = amount if amount <= legal else min(amount, max(legal, min(max(2 * D(sev['previous_year_gross']), r2(amount / 2)), cap * P)))
        tax_exempt = D(0) if sev.get('pension') else limit
        social_exempt = D(0) if amount > 10 * P else min(limit, 2 * P)
    csg_base = amount - min(legal, social_exempt)
    rows = {}
    for code, rate in (('2830', '6.80'), ('2840', '2.40'), ('2850', '0.50')):
        if csg_base:
            rows[code] = (csg_base, rate, pct(csg_base, rate), None, None, csg_base)
    if kind in ('rc', 'mr') and social_exempt:
        rows['2710'] = (social_exempt, None, D(0), RC_RATE[year], pct(social_exempt, RC_RATE[year]), social_exempt)
    code = {'departure': '1520', 'damages': '1530'}.get(kind, '1510')
    return dict(amount=amount, exempt=social_exempt, subject=amount - social_exempt, taxable=amount - tax_exempt,
                csg_base=csg_base, rows=rows, gross_code=code)


SICK_KEYS = ('sick_hours', 'unpaid_hours', 'maintained_hours', 'ijss', 'two_thirds_hours', 'two_thirds_ijss', 'agreement_sick')


def ijss_net(gross_ijss):
    """IJSS nettes : brutes − CSG 6,2 % − CRDS 0,5 % (ameli.fr), chaque prélèvement arrondi au centime."""
    return gross_ijss - pct(gross_ijss, '6.2') - pct(gross_ijss, '0.5')


def capped(case):
    """Le bulletin d'un maintien conventionnel plafonné au net (9A.9b) : le net à payer avant impôt plus les IJSS nettes
    ne dépasse pas le net avant impôt du même mois sans l'arrêt (absences en heures et maintien retirés) ; l'excédent
    est retiré des rubriques conventionnelles, au plus petit nombre de centimes qui suffit (le légal n'est jamais
    réduit). Rend le bulletin, celui de référence, les IJSS nettes et le montant retiré."""
    p = payslip(case)
    ijss = sum((D(i) for _, _, _, i in case.get('agreement_sick', ())), D(0)) + D(case.get('ijss', '0')) + D(case.get('two_thirds_ijss', '0'))
    ref = payslip({k: v for k, v in case.items() if k not in SICK_KEYS})
    net_ijss = ijss_net(ijss)
    conventional = sum((p['rows'][code][2] for code, _, _, _ in case.get('agreement_sick', ())), D(0))
    if p['before_tax'] + net_ijss <= ref['before_tax'] or conventional <= 0:
        return p, ref, net_ijss, D(0)
    lo, hi = 1, int(conventional * 100)
    while lo < hi:
        mid = (lo + hi) // 2
        if payslip({**case, 'agreement_cut': str(D(mid) / 100)})['before_tax'] + net_ijss <= ref['before_tax']:
            hi = mid
        else:
            lo = mid + 1
    cut = D(lo) / 100
    return payslip({**case, 'agreement_cut': str(cut)}), ref, net_ijss, cut


def show(name, case, codes=()):
    p = payslip(case)
    print('==', name)
    for c in codes:
        print('  ', c, p['rows'].get(c))
    for k in ('gross', 'pss', 'employee', 'employer', 'C', 'smic', 'red_month', 'red_cum', 'urssaf', 'retirement', 'net_social',
              'net_taxable', 'exempt', 'before_tax', 'pas_rate', 'pas', 'net', 'cost', 't1', 't2', 'exempt_part', 'app_exempt', 'severance'):
        print('   %-12s %s' % (k, p[k]))
    print('   cum', {k: str(v) for k, v in p['cum'].items()})
    return p


if __name__ == '__main__':
    # 1. Thomas Lefèvre, novembre 2026 (maquette 4), dix mois identiques avant lui.
    jan = payslip(dict(year=2026, salary='2400.00', seniority='3', pas='3.5'))
    before = dict(gross=str(10 * jan['gross']), ceiling=str(10 * D('4005')), smic=str(10 * jan['smic']),
                  reduction=str(10 * -jan['rows']['2900'][4]), net_taxable=str(10 * jan['net_taxable']))
    show('Lefèvre novembre 2026', dict(year=2026, salary='2400.00', seniority='3', pas='3.5', before=before), ['2900'])
    # 1 bis. Le même, avec un acompte de 300,00 et 45,60 de frais remboursés.
    show('Lefèvre novembre 2026, acompte et frais', dict(year=2026, salary='2400.00', seniority='3', pas='3.5', before=before,
                                                        advance='300.00', expenses='45.60'))
    # 2. Paul Vasseur, janvier 2026 : cadre, véhicule 322,50, PAS 9,9 %.
    show('Vasseur janvier 2026', dict(year=2026, salary='4650.00', car='322.50', executive=True, pas='9.9'), ['2050', '2320', '2340', '2900'])
    # 3. Mehdi Benali, juin 2026 : 7 %, 12 HS à 25 %, 15 repas à 10,40, taux neutre (grille de mai 2026).
    show('Benali juin 2026', dict(year=2026, salary='2150.00', seniority='7', ot25='12', meals='15', meal_price='10.40', grid=GRID_MAY_2026), ['2910', '2920', '2900'])
    # 3 bis. Le même, 7 400,00 d'HS déjà exonérées dans l'année.
    show('Benali juin 2026, plafond des HS', dict(year=2026, salary='2150.00', seniority='7', ot25='12', meals='15', meal_price='10.40', grid=GRID_MAY_2026, before=dict(exempt='7400.00')))
    # 4. Régularisation des plafonds : janvier 3 000,00, février 5 000,00.
    jan4 = payslip(dict(year=2026, salary='3000.00', pas='0'))
    show('Janvier 3 000', dict(year=2026, salary='3000.00', pas='0'), ['2900'])
    show('Février 5 000 après janvier 3 000', dict(year=2026, salary='5000.00', pas='0', before=dict(
        gross=str(jan4['gross']), ceiling='4005', smic=str(jan4['smic']), reduction=str(-jan4['rows']['2900'][4]))),
        ['2200', '2300', '2320', '2340', '2500', '2610', '2900'])
    # 4 bis. Le même mois de février sans cumul : tranche 2 et CET.
    show('Février 5 000 sans cumul', dict(year=2026, salary='5000.00', pas='0'), ['2200', '2320', '2340', '2900'])
    # 4 ter. Janvier 6 000,00 puis février 2 000,00 : la tranche 2 de janvier revient en tranche 1.
    jan6 = payslip(dict(year=2026, salary='6000.00', pas='0'))
    show('Février 2 000 après janvier 6 000', dict(year=2026, salary='2000.00', pas='0', before=dict(
        gross=str(jan6['gross']), ceiling='4005', smic=str(jan6['smic']), reduction='0')),
        ['2200', '2300', '2310', '2320', '2330', '2340', '2610', '2900'])
    # 5. Réduction générale régularisée à la baisse : deux mois au SMIC, puis 6 000,00 en mars.
    smic1 = payslip(dict(year=2026, salary='1823.03', pas='0'))
    show('Mois au SMIC', dict(year=2026, salary='1823.03', pas='0'), ['2900'])
    show('Mars 6 000 après deux mois au SMIC', dict(year=2026, salary='6000.00', pas='0', before=dict(
        gross=str(2 * smic1['gross']), ceiling=str(2 * D('4005')), smic=str(2 * smic1['smic']), reduction=str(-2 * smic1['rows']['2900'][4]))),
        ['2200', '2320', '2900'])
    # 5 bis. Février 9 200,00 après un mois au SMIC : l'année atteint 3 SMIC, la réduction de janvier est reprise.
    show('Février 9 200 après un mois au SMIC', dict(year=2026, salary='9200.00', pas='0', before=dict(
        gross=str(smic1['gross']), ceiling='4005', smic=str(smic1['smic']), reduction=str(-smic1['rows']['2900'][4]))), ['2900'])
    # 6. Claire Bonnet, juin 2025 : 2 350,00 + 10 %, un mois identique avant (mai), PAS 4,1 %.
    may = payslip(dict(year=2025, salary='2350.00', seniority='10', pas='4.1'))
    show('Bonnet juin 2025', dict(year=2025, salary='2350.00', seniority='10', pas='4.1', before=dict(
        gross=str(may['gross']), ceiling='3925', smic=str(may['smic']), reduction=str(-may['rows']['2900'][4]))), ['2000', '2400', '2900'])

    # --- 4.3d : entrée et sortie en cours de mois, absences, maintien maladie ----------------------------
    # 7. Élodie Masson, juin 2026 : entrée le 15/06 (16 jours sur 30, 14 hors contrat), 2 500,00, PAS 3,8 %.
    show('Masson juin 2026, entrée le 15', dict(year=2026, salary='2500.00', pas='3.8', days_in_month='30',
                                                 outside_days='14', present_days='16'), ['1230', '2200', '2900'])
    # 8. Sortie le 20/05/2026 (20 jours sur 31, 11 hors contrat), 2 600,00 + 5 %, PAS 6 %, après quatre mois pleins.
    full = payslip(dict(year=2026, salary='2600.00', seniority='5', pas='6.0'))
    show('Sortie le 20 mai 2026 après quatre mois', dict(year=2026, salary='2600.00', seniority='5', pas='6.0', days_in_month='31',
                                                          outside_days='11', present_days='20', before=dict(
        gross=str(4 * full['gross']), ceiling=str(4 * D('4005')), smic=str(4 * full['smic']),
        reduction=str(-4 * full['rows']['2900'][4]), net_taxable=str(4 * full['net_taxable']))), ['1230', '2200', '2900'])
    # 9. Damien Fournier, octobre 2026 : SMIC 1 867,02 + 5 %, arrêt maladie 56 h, 21 h maintenues à 90 %,
    #    IJSS des jours maintenus 95,76, 7 jours entiers sans aucun versement de l'employeur ; PAS 0,5 %.
    show('Fournier octobre 2026, maladie', dict(year=2026, salary='1867.02', seniority='5', pas='0.5', days_in_month='31',
                                                 sick_hours='56', maintained_hours='21', ijss='95.76', unpaid_days='7'),
         ['1210', '1220', '2200', '2900'])
    # 10. Sandrine Gauthier, janvier 2026 : temps partiel 104 h, 1 476,80 + 7 %, une journée de 8 h sans solde
    #     (un lundi entier : le plafond perd un jour) ; PAS 1,3 %.
    show('Gauthier janvier 2026, absence non rémunérée', dict(year=2026, salary='1476.80', hours='104.00', seniority='7', pas='1.3',
                                                              days_in_month='31', unpaid_hours='8', unpaid_days='1'), ['1200', '2200', '2900'])
    # 11. Juin 2026, plan standard sans complémentaire santé : 2 000,00, absence non rémunérée de 160 h (plus que le
    #     salaire : plafonnée à 2 000,00), tout le mois sans versement (30 jours) : brut, plafond et SMIC nuls.
    show('Mois entier sans solde', dict(year=2026, salary='2000.00', pas='0', days_in_month='30', unpaid_hours='160',
                                        unpaid_days='30', health_flat=False), ['1200'])
    # 12. Mars 2025 : entrée le 10/03 (22 jours sur 31, 9 hors contrat), 2 100,00, taux neutre (grille 2025,
    #     non proratisée pour un mois incomplet), taux réduits et RGCP sur le SMIC corrigé ; avant mai 2025,
    #     T = 0,3194 et chômage 4,05 %.
    show('Entrée le 10 mars 2025', dict(year=2025, month=3, salary='2100.00', grid=GRID_2025, days_in_month='31',
                                        outside_days='9', present_days='22'), ['1230', '2000', '2400', '2900'])

    # --- 4.3e : apprenti, solde de tout compte ---------------------------------------------------------
    # 13. Hugo Marchand, novembre 2026 : apprenti en 2e année (51 % de 1 867,02 = 952,18), contrat du 01/09/2025
    #     (nouveau régime : 50 % du SMIC, 933,51), sans complémentaire santé, taux neutre.
    show('Marchand novembre 2026, apprenti', dict(year=2026, salary='952.18', apprentice='new', smic_now='1867.02',
                                                   app_limit='21876', health_flat=False, grid=GRID_MAY_2026),
         ['2200', '2210', '2300', '2310', '2800', '2810', '2820', '2900'])
    # 14. Apprenti de l'ancien régime (contrat du 01/09/2024), 2 000,00 par mois (minimum conventionnel), décembre
    #     2025 après onze mois identiques : cotisations au-delà de 79 % du SMIC (1 423,42), ni CSG ni CRDS, impôt
    #     exonéré jusqu'à 21 622,00 dans l'année.
    old = dict(year=2025, salary='2000.00', apprentice='old', smic_now='1801.80', app_limit='21622', health_flat=False, pas='0')
    m = payslip(old)
    show('Apprenti ancien régime, un mois', old, ['2200', '2210', '2300', '2310'])
    show('Apprenti ancien régime, décembre 2025', dict(old, before=dict(
        gross=str(11 * m['gross']), ceiling=str(11 * D('3925')), smic=str(11 * m['smic']), reduction=str(-11 * m['rows']['2900'][4]),
        net_taxable=str(11 * m['net_taxable']), app_exempt=str(11 * m['app_exempt']))), ['2200', '2900'])
    # 15. Apprenti entré le 15/06/2026 (16 jours sur 30), 53 % de 1 867,02 = 989,52 : seuil 933,51 × 16 ÷ 30.
    show('Apprenti entré le 15 juin 2026', dict(year=2026, salary='989.52', apprentice='new', smic_now='1867.02', app_limit='21876',
                                                 health_flat=False, pas='0', days_in_month='30', outside_days='14', present_days='16'),
         ['1230', '2200', '2210', '2300', '2310', '2800'])
    # 16. Yanis Chabert, CDD du 01/04 au 30/09/2026, 1 950,00 par mois : indemnité de fin de contrat sur 9 750,00 des
    #     mois précédents + septembre ; congés payés : 15 jours acquis non pris (87,5 h), dixième sur 9 750,00 + septembre.
    show('Chabert septembre 2026, fin de CDD', dict(year=2026, salary='1950.00', pas='2.1', fixed_term=True, precarite_before='9750.00',
                                                     iccp=dict(hours='87.5', days='15', acquired='15', reference_before='9750.00')),
         ['1500', '1320', '2200', '2655', '2900'])
    # 17. Licenciement pour motif personnel, dernier jour le 30/11/2026, embauche le 01/03/2014 (12 ans 9 mois), salaire
    #     de référence 2 600,00 = salaire du mois ; PAS 6 %.
    show('Licenciement novembre 2026', dict(year=2026, salary='2600.00', pas='6.0', severance=dict(
        kind='dismissal', reference='2600.00', hired=date(2014, 3, 1), last_day=date(2026, 11, 30))), ['2830', '2900'])
    # 18. Rupture conventionnelle, dernier jour le 31/10/2025, embauche le 01/05/2019 (6 ans 6 mois), salaire de référence
    #     3 000,00 (légale 4 875,00), indemnité convenue 7 000,00, rémunération brute de 2024 36 000,00 ; PAS 7,5 %.
    show('Rupture conventionnelle octobre 2025', dict(year=2025, month=10, salary='3000.00', pas='7.5', severance=dict(
        kind='rc', reference='3000.00', agreed='7000.00', previous_year_gross='36000.00', hired=date(2019, 5, 1),
        last_day=date(2025, 10, 31))), ['2830', '2840', '2850', '2710', '2900'])
    # 19. La même en 2026 (embauche le 01/05/2020, dernier jour le 31/10/2026) : contribution patronale à 40 %.
    show('Rupture conventionnelle octobre 2026', dict(year=2026, salary='3000.00', pas='7.5', severance=dict(
        kind='rc', reference='3000.00', agreed='7000.00', previous_year_gross='36000.00', hired=date(2020, 5, 1),
        last_day=date(2026, 10, 31))), ['2830', '2840', '2850', '2710'])
    print('== Indemnité légale (exemples de F987) :', legal_indemnity(D('1500'), date(2020, 1, 1), date(2023, 6, 30)),
          legal_indemnity(D('1500'), date(2010, 1, 1), date(2022, 9, 30)))

    # --- 4.8a : ruptures, préavis, retraite ------------------------------------------------------------
    # 20. Licenciement notifié le 15/04/2026, embauche le 01/03/2019, 2 500,00 ; préavis de 2 mois jusqu'au 14/06/2026,
    #     dispensé par l'employeur à compter du 16/05 : en mai, 16 jours sur 31 payés en indemnité compensatrice ; PAS 4,1 %.
    show('Mai 2026, préavis dispensé à compter du 16', dict(year=2026, salary='2500.00', pas='4.1', days_in_month='31',
                                                             notice_days='16'), ['1240', '1340', '2900'])
    # 21. Juin 2026, dernier jour le 14/06 (16 jours hors contrat), 14 jours dispensés ; 12 jours de congés restants sur
    #     25 acquis (60 h), 25 000,00 de brut de référence avant juin ; indemnité légale : 7 ans 3 mois à la fin du préavis.
    show('Juin 2026, fin du préavis dispensé', dict(year=2026, salary='2500.00', pas='4.1', days_in_month='30', outside_days='16',
                                                     present_days='14', notice_days='14',
                                                     iccp=dict(hours='60', days='12', acquired='25', reference_before='25000.00'),
                                                     severance=dict(kind='dismissal', reference='2500.00', hired=date(2019, 3, 1),
                                                                    last_day=date(2026, 6, 14), notified=date(2026, 4, 15))),
         ['1230', '1240', '1340', '1320', '2900'])
    # 22. Faute grave, septembre 2025 : embauche le 01/01/2020, dernier jour le 12/09/2025 (18 jours hors contrat sur 30),
    #     2 200,00, 10 jours de congés restants sur 20 (70 h), 21 000,00 de référence ; ni préavis ni indemnité ; PAS 2,9 %.
    show('Faute grave septembre 2025', dict(year=2025, month=9, salary='2200.00', pas='2.9', days_in_month='30', outside_days='18',
                                            present_days='12', iccp=dict(hours='70', days='10', acquired='20', reference_before='21000.00')),
         ['1230', '1320', '2900'])
    # 23. Ancienneté de 8 mois : embauche le 01/09/2025, 2 000,00 ; notifié le 20/04/2026 (7 mois) puis le 02/05/2026.
    print('== 8 mois :', legal_indemnity(D('2000'), date(2025, 9, 1), date(2026, 5, 19), date(2026, 4, 20)),
          legal_indemnity(D('2000'), date(2025, 9, 1), date(2026, 6, 1), date(2026, 5, 2)))
    # 24. Rupture conventionnelle en partie soumise, juin 2025 : 4 000,00, embauche le 01/01/2015 (10 ans 6 mois),
    #     convenue 120 000,00, brut 2024 48 000,00 ; PAS 0.
    show('Rupture conventionnelle en partie soumise, juin 2025', dict(year=2025, month=6, salary='4000.00', pas='0', severance=dict(
        kind='rc', reference='4000.00', agreed='120000.00', previous_year_gross='48000.00', hired=date(2015, 1, 1),
        last_day=date(2025, 6, 30))), ['1510', '2200', '2320', '2830', '2710', '2900'])
    # 25. La même en juin 2026 (embauche le 01/01/2016).
    show('Rupture conventionnelle en partie soumise, juin 2026', dict(year=2026, salary='4000.00', pas='0', severance=dict(
        kind='rc', reference='4000.00', agreed='120000.00', previous_year_gross='48000.00', hired=date(2016, 1, 1),
        last_day=date(2026, 6, 30))), ['1510', '2830', '2710', '2900'])
    # 26. Rupture conventionnelle d'un salarié en droit à pension, mars 2026 : 3 000,00, embauche le 01/01/2010, convenue
    #     20 000,00, brut 2025 36 000,00 ; PAS 7,5 %.
    show('Rupture conventionnelle, salarié en droit à pension, mars 2026', dict(year=2026, month=3, salary='3000.00', pas='7.5', severance=dict(
        kind='rc', pension=True, reference='3000.00', agreed='20000.00', previous_year_gross='36000.00', hired=date(2010, 1, 1),
        last_day=date(2026, 3, 31))), ['2830', '2710'])
    # 27. Départ volontaire à la retraite, juin 2025 : embauche le 01/09/2003 (21 ans 10 mois), 2 800,00 ; PAS 3,5 %.
    show('Départ volontaire à la retraite, juin 2025', dict(year=2025, month=6, salary='2800.00', pas='3.5', severance=dict(
        kind='departure', reference='2800.00', hired=date(2003, 9, 1), last_day=date(2025, 6, 30))), ['1520', '2800', '2830', '2900'])
    # 28. Mise à la retraite, septembre 2026 : embauche le 01/01/1996 (30 ans 9 mois), 3 200,00, indemnité légale ; PAS 5,3 %.
    show('Mise à la retraite, septembre 2026', dict(year=2026, salary='3200.00', pas='5.3', severance=dict(
        kind='mr', reference='3200.00', hired=date(1996, 1, 1), last_day=date(2026, 9, 30))), ['2830', '2710', '2900'])
    # 28 bis. Mise à la retraite, septembre 2025 (embauche le 01/01/1995), convenue 300 000,00, brut 2024 200 000,00 :
    #     plafond fiscal de 5 PASS ; PAS 0.
    show('Mise à la retraite au-delà des plafonds, septembre 2025', dict(year=2025, month=9, salary='3200.00', pas='0', severance=dict(
        kind='mr', reference='3200.00', agreed='300000.00', previous_year_gross='200000.00', hired=date(1995, 1, 1),
        last_day=date(2025, 9, 30))), ['1510', '2320', '2830', '2710', '2900'])
    # 29. CDD du 01/03 au 31/08/2026 rompu par l'employeur, dernier jour le 12/06 (18 jours hors contrat sur 30), 2 100,00 ;
    #     brut des mois précédents 6 300,00 ; dommages-intérêts jusqu'au terme ; PAS 2,1 %.
    show('CDD rompu par l’employeur, juin 2026', dict(year=2026, salary='2100.00', pas='2.1', fixed_term=True, days_in_month='30', outside_days='18',
                                                       present_days='12', precarite_before='6300.00', severance=dict(
        kind='damages', last_day=date(2026, 6, 12), term=date(2026, 8, 31))), ['1230', '1500', '1530', '2655', '2830', '2900'])

    # --- 4.8b : maintien de salaire aux deux tiers ------------------------------------------------------
    # 30. Novembre 2026 (30 jours), 2 300,00, arrêt maladie tout le mois (151,67 h d'absence) : 6 jours encore à 90 %
    #     (42 h, IJSS 6 × 37,81 = 226,86), puis les 24 suivants aux deux tiers (120 h, IJSS 24 × 37,81 = 907,44) ; PAS 2,9 %.
    show('Novembre 2026, 90 % puis deux tiers', dict(year=2026, salary='2300.00', pas='2.9', days_in_month='30', sick_hours='151.67',
                                                      maintained_hours='42', ijss='226.86', two_thirds_hours='120', two_thirds_ijss='907.44'),
         ['1210', '1220', '1225', '2200', '2900'])
    # 31. Septembre 2025 (30 jours), 1 950,00 + 3 %, arrêt de 15 jours (105 h) : 5 jours à 90 % (35 h, IJSS 5 × 32,05 = 160,25)
    #     puis 10 aux deux tiers (70 h, IJSS 10 × 32,05 = 320,50) ; PAS 1,3 %.
    show('Septembre 2025, 90 % puis deux tiers', dict(year=2025, month=9, salary='1950.00', seniority='3', pas='1.3', days_in_month='30',
                                                       sick_hours='105', maintained_hours='35', ijss='160.25', two_thirds_hours='70',
                                                       two_thirds_ijss='320.50'), ['1210', '1220', '1225', '2000', '2400', '2900'])
    # 32. Mars 2026 (31 jours), 2 000,00, 10 jours aux deux tiers (49 h) ; IJSS 10 × 32,88 = 328,80 et prévoyance patronale
    #     110,00, soit 438,80 déduits : plus que le maintien, l'employeur n'ajoute rien ; PAS 0.
    show('Mars 2026, deux tiers sous les indemnités', dict(year=2026, salary='2000.00', pas='0', days_in_month='31', sick_hours='70',
                                                            two_thirds_hours='49', two_thirds_ijss='438.80'), ['1210', '1225', '2900'])

    # --- 9A.6 : prime d'ancienneté conventionnelle (IDCC 3222) ------------------------------------------
    # 33. Claire Bonnet, janvier 2026 : TAM-N5E3, embauchée le 04/01/2010 (16 ans), 2 350,00 + 10 % d'usage (235,00) ;
    #     la grille donne 255,87 à 15 ans : complément de 20,87 ; PAS 4,1 %.
    show('Bonnet janvier 2026, complément conventionnel', dict(year=2026, salary='2350.00', seniority='10', agreement_seniority='255.87',
                                                             pas='4.1'), ['1010', '1015', '2200', '2900'])
    # 34. Sans prime d'entreprise, janvier 2026 : N3E2 à 6 ans (77,96), 2 100,00 ; PAS 2,1 %.
    show('N3E2 à 6 ans sans prime d’entreprise, janvier 2026', dict(year=2026, salary='2100.00', agreement_seniority='77.96', pas='2.1'),
         ['1015', '2900'])
    # 35. Temps partiel de 104 h, janvier 2026 : N2E2 à 6 ans (75,42 pour 151,67 h), 1 300,00 ; PAS 0.
    show('Temps partiel N2E2 à 6 ans, janvier 2026', dict(year=2026, salary='1300.00', hours='104.00', agreement_seniority='75.42', pas='0'),
         ['1015', '2900'])

    # --- 9A.7 : prime de vacances et jour férié travaillé (IDCC 3222) ---------------------------------------
    # 36. Août 2026, trois semaines de congés : 2 100,00 ; 105 h, 15 jours pris sur 25 acquis, brut de référence
    #     25 620,00 : dixième 1 537,20 contre maintien 1 453,81 ; prime de vacances 20 % ; PAS 2,1 %.
    show('Août 2026, trois semaines de congés et la prime', dict(year=2026, salary='2100.00', pas='2.1', holiday_bonus='20',
                                                               leave=dict(hours='105', days='15', acquired='25', reference='25620.00')),
         ['1300', '1310', '1350', '2900'])
    # 37. Décembre 2026, fermeture de fin d'année : 35 h, 5 jours sur 25, brut de référence 22 000,00 : le maintien
    #     (484,60) l'emporte sur le dixième (440,00) ; prime de vacances 20 % ; PAS 2,1 %.
    show('Décembre 2026, congés de fin d’année', dict(year=2026, salary='2100.00', pas='2.1', holiday_bonus='20',
                                                     leave=dict(hours='35', days='5', acquired='25', reference='22000.00')),
         ['1300', '1310', '1350', '2900'])
    # 38. Démission au 31/08/2026 : 70 h de congés pris (10 jours sur 25, référence 25 200,00) et sa prime, puis 5 jours
    #     acquis non pris (35 h, référence avant ce mois 25 200,00) : le dixième de l'indemnité compensatrice compte le
    #     mois sans la prime ; PAS 2,1 %.
    show('Août 2026, démission : congés pris et non pris', dict(year=2026, salary='2100.00', pas='2.1', holiday_bonus='20',
                                                              leave=dict(hours='70', days='10', acquired='25', reference='25200.00'),
                                                              iccp=dict(hours='35', days='5', acquired='25', reference_before='25200.00')),
         ['1300', '1310', '1350', '1320', '2900'])
    # 39. Juillet 2026, 7 h travaillées le 14 juillet : 2 400,00, majoration de 100 % du taux horaire ; PAS 3,5 %.
    show('Juillet 2026, jour férié travaillé', dict(year=2026, salary='2400.00', pas='3.5', holiday_hours='7', holiday_premium='100'),
         ['1150', '2900'])

    # --- 9A.9a : maintien conventionnel (IDCC 3222, art. 35) ------------------------------------------------
    # 40. Damien Fournier, octobre 2026 : N1 (minimum 1 868,00 au 01/09/2026), embauché le 11/10/2021, prime d'ancienneté
    #     de 3 ans 36,44 ; arrêt du lundi 12 au mercredi 21/10 : 8 jours ouvrés (56 h) ; carence conventionnelle les 12, 13
    #     et 14 ; 100 % du 15 au 21 (5 jours ouvrés, 35 h ; IJSS 7 × 30,70 = 214,90) ; PAS 0,5 %.
    show('Fournier octobre 2026, maintien conventionnel', dict(year=2026, salary='1868.00', agreement_seniority='36.44', pas='0.5',
                                                             days_in_month='31', sick_hours='56',
                                                             agreement_sick=[('1221', '35', '100', '214.90')]),
         ['1015', '1210', '1221', '2200', '2900'])
    # 41. Novembre 2026, ouvrier N1 de 3 ans dont les 45 jours à 100 % sont épuisés : arrêt du lundi 2 au vendredi 13/11
    #     (10 jours ouvrés, 70 h) ; 75 % conventionnel du 5 au 8 (1226 : 2 jours ouvrés, 14 h, IJSS 4 × 30,70 = 122,80),
    #     puis le légal à 90 % l'emporte du 9 au 13 (1220 : 35 h, IJSS 5 × 30,70 = 153,50) ; PAS 0,5 %.
    show('Novembre 2026, le légal l’emporte', dict(year=2026, salary='1868.00', agreement_seniority='36.44', pas='0.5',
                                                  days_in_month='30', sick_hours='70', maintained_hours='35', ijss='153.50',
                                                  agreement_sick=[('1226', '14', '75', '122.80')]),
         ['1015', '1210', '1220', '1226', '2200', '2900'])

    # --- 9A.9b : maintien conventionnel plafonné au net (IDCC 3222, art. 35) ----------------------------------
    # 42. Damien Fournier, novembre 2026 : l'arrêt du 12/10 se prolonge jusqu'au 30/11 ; tout le mois à 100 % (21 jours
    #     ouvrés, 147 h ; IJSS 30 × 30,70 = 921,00) ; PAS 0,5 %. « Le salarié ne pourra percevoir une somme, quelle qu'en
    #     soit la provenance, supérieure à la rémunération nette qu'il aurait perçue s'il avait continué à travailler »
    #     (art. 35, version du 19/01/2017) : net avant impôt + IJSS nettes ≤ net avant impôt du mois sans l'arrêt.
    case42 = dict(year=2026, salary='1868.00', agreement_seniority='36.44', pas='0.5', days_in_month='30', sick_hours='147',
                  agreement_sick=[('1221', '147', '100', '921.00')])
    p42, ref42, net42, cut42 = capped(case42)
    show('Fournier novembre 2026, sans l’arrêt (net de référence)', {k: v for k, v in case42.items() if k not in SICK_KEYS}, ['1015', '2900'])
    print('   IJSS nettes', net42, ' retiré', cut42)
    show('Fournier novembre 2026, maintien plafonné au net', {**case42, 'agreement_cut': str(cut42)}, ['1015', '1210', '1221', '2200', '2900'])
    show('Fournier novembre 2026, un centime de moins retiré', {**case42, 'agreement_cut': str(cut42 - D('0.01'))}, ['1221'])
    # 40 bis. L'octobre de Fournier sous le plafond : la carence de trois jours laisse le net en dessous, rien n'est retiré.
    p40, ref40, net40, cut40 = capped(dict(year=2026, salary='1868.00', agreement_seniority='36.44', pas='0.5', days_in_month='31',
                                           sick_hours='56', agreement_sick=[('1221', '35', '100', '214.90')]))
    print('== Fournier octobre 2026, plafond : net', p40['before_tax'], '+ IJSS nettes', net40, '≤ référence', ref40['before_tax'], '; retiré', cut40)

    # --- 9A.11 : indemnités de licenciement et de retraite (IDCC 3222, art. 50 à 52) --------------------------
    # 43. Licenciement à 15 ans, septembre 2026 : embauche le 01/10/2011, notifié le 15/07, dernier jour le 30/09 (180 mois) ;
    #     2 600,00 et 2 600,00 de référence ; légale 2 600 × (10/4 + 5/3) contre conventionnelle 2 600 × (10/5 + 5/3) :
    #     la légale l'emporte ; PAS 6,0 %.
    print('== 15 ans : légale', legal_indemnity(D('2600'), date(2011, 10, 1), date(2026, 9, 30), date(2026, 7, 15)),
          'conventionnelle', conventional_3222(D('2600'), date(2011, 10, 1), date(2026, 9, 30), date(2026, 7, 15)))
    show('3222, licenciement à 15 ans, septembre 2026', dict(year=2026, salary='2600.00', pas='6.0', severance=dict(
        kind='dismissal', agreement='3222', reference='2600.00', hired=date(2011, 10, 1), last_day=date(2026, 9, 30),
        notified=date(2026, 7, 15))), ['1510', '2830', '2900'])
    # 44. Le même embauché le 01/10/2001 (25 ans, 300 mois) : légale 2 600 × (10/4 + 15/3) contre conventionnelle
    #     2 600 × (10/5 + 10/3 + 5/2) : la conventionnelle l'emporte, exonérée en totalité (elle borne les exonérations).
    print('== 25 ans : légale', legal_indemnity(D('2600'), date(2001, 10, 1), date(2026, 9, 30), date(2026, 7, 15)),
          'conventionnelle', conventional_3222(D('2600'), date(2001, 10, 1), date(2026, 9, 30), date(2026, 7, 15)))
    show('3222, licenciement à 25 ans, septembre 2026', dict(year=2026, salary='2600.00', pas='6.0', severance=dict(
        kind='dismissal', agreement='3222', reference='2600.00', hired=date(2001, 10, 1), last_day=date(2026, 9, 30),
        notified=date(2026, 7, 15))), ['1510', '2830', '2900'])
    # 45. Embauché le 01/10/1991 (35 ans) : 10/5 + 10/3 + 15/2 = 12,83 mois, plafonnés à 12 ; légale 10/4 + 25/3 = 10,83.
    print('== 35 ans : légale', legal_indemnity(D('2600'), date(1991, 10, 1), date(2026, 9, 30), date(2026, 7, 15)),
          'conventionnelle', conventional_3222(D('2600'), date(1991, 10, 1), date(2026, 9, 30), date(2026, 7, 15)))
    show('3222, licenciement à 35 ans, plafond, septembre 2026', dict(year=2026, salary='2600.00', pas='6.0', severance=dict(
        kind='dismissal', agreement='3222', reference='2600.00', hired=date(1991, 10, 1), last_day=date(2026, 9, 30),
        notified=date(2026, 7, 15))), ['1510', '2830', '2900'])
    # 46. Départ volontaire à la retraite à 20 ans, juin 2026 : embauche le 01/07/2006, dernier jour le 30/06/2026, 2 800,00 ;
    #     2,5 mois conventionnels (art. 51) contre 1,5 légal ; soumise et imposable en totalité ; PAS 3,5 %.
    show('3222, départ à la retraite à 20 ans, juin 2026', dict(year=2026, salary='2800.00', pas='3.5', severance=dict(
        kind='departure', agreement='3222', reference='2800.00', hired=date(2006, 7, 1), last_day=date(2026, 6, 30))),
         ['1520', '2800', '2830', '2900'])
    # 47. Mise à la retraite sous 3222 (art. 52 : l'indemnité légale de licenciement) : le cas 28, inchangé.
    show('3222, mise à la retraite, septembre 2026', dict(year=2026, salary='3200.00', pas='5.3', severance=dict(
        kind='mr', agreement='3222', reference='3200.00', hired=date(1996, 1, 1), last_day=date(2026, 9, 30))), ['2830', '2710', '2900'])
