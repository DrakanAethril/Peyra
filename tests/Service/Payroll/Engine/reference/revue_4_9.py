#!/usr/bin/env python3
"""Recalcul indépendant des cas de paie complémentaires (étape 4.9, contrôle de l'étape 4.8).

Écrit pour la revue : ni le moteur de Peyra, ni les scripts de référence déjà présents dans ce dossier
(bulletins_4_3c.py, revue_4_7.py) ne sont lus ni importés, ni aucun fichier du dépôt. Les règles et les
taux sont recopiés à la main des sources officielles relues le 2 décembre 2026 ; Python, décimal exact.

Un dernier bulletin par cas de l'étape 4.8, pour 2025 et pour 2026 - dix-huit bulletins, chacun pris
seul (premier bulletin de l'année : ni cumul ni régularisation) dans Menuiserie Vasseur (8,69 salariés,
accident du travail 2,10 %, pas de versement mobilité, complémentaire santé 28,00 € de chaque côté) :

 1. maintien de salaire maladie, 90 % puis deux tiers (D1226-1 : « deux tiers de cette même
    rémunération ») - heures et indemnités journalières brutes saisies, deux tiers exacts arrondis à
    quatre décimales, jamais négatif ;
 2. préavis dispensé par l'employeur et payé (L1234-5 : « aucune diminution des salaires ») - les jours
    du mois retirés et rendus au taux journalier (salaire ÷ jours du mois) ;
 3. faute grave, faute lourde : ni préavis ni indemnité de licenciement (L1234-1, L1234-9, F987),
    l'indemnité compensatrice de congés payés reste due (L3141-28) ;
 4. huit mois d'ancienneté à l'envoi de la lettre, montant sur l'ancienneté à la fin du préavis (F987) ;
 5. indemnité de rupture en partie soumise (CSS L242-1 II 7° : deux PASS, en totalité au-delà de dix) ;
 6. rupture conventionnelle d'un salarié en droit à pension : imposable en totalité (CGI 80 duodecies
    6°), exclue des cotisations « y compris lorsqu'elles sont imposables » dans la limite des a et b ;
 7. départ volontaire (D1237-1, imposable et soumis) et mise à la retraite (L1237-7, CGI 80 duodecies
    4° : cinq PASS ; contribution patronale L137-12, 30 % puis 40 % pour un terme en 2026) ;
 8. CDD rompu par l'employeur : indemnité de fin de contrat (10 % du brut versé, L1243-8) et
    dommages-intérêts au moins égaux aux salaires jusqu'au terme (L1243-4), soumis et imposables ;
    contribution au compte personnel de formation des titulaires de CDD, 1 % du brut à la charge de
    l'employeur (L6331-6 ; ajoutée à l'étape 9C.9c, où elle entre au plan de paie standard).

Règles communes (rédigées ici) :
- indemnité légale (R1234-2) : 1/4 de mois par année jusqu'à dix ans, 1/3 au-delà, mois complets au
  prorata ; ancienneté du jour d'embauche au lendemain du dernier jour ;
- impôt (CGI 80 duodecies) : le montant légal exonéré ; au-delà, le plus grand de 2 × la rémunération
  brute de l'année précédente et de 50 % de l'indemnité, au plus 6 PASS (5 pour une mise à la retraite),
  jamais moins que le montant légal ; cotisations : dans cette limite et dans 2 PASS ; CSG et CRDS
  (L136-1-1 III 5°), sans abattement, sur ce qui dépasse le plus petit du montant légal et de la part
  exclue des cotisations ;
- la part soumise entre au brut (tranches, réduction générale, taux réduits de 2025) ; la part exclue est
  versée hors du brut ; le net imposable retire du brut la part exonérée d'impôt qu'il contient, ajoute la
  part imposable versée hors du brut, et ne déduit de la CSG de l'indemnité que 6,80 % de sa part
  imposable ;
- mois incomplet : plafond × jours de la période d'emploi ÷ jours du mois (arrondi au centime) ; absence
  d'entrée-sortie et préavis dispensé au taux journalier salaire ÷ jours du mois (quatre décimales) ;
  SMIC de la réduction générale corrigé par salaire dû ÷ salaire du mois entier (salaire, absences,
  maintien ; le préavis payé n'en retire rien) ;
- cotisations et réduction générale comme revue_4_7.py les écrit pour 2026, plus 2025 : plafond 3 925,
  SMIC 1 801,80, maladie 7 % jusqu'à 2,25 SMIC, famille 3,45 % jusqu'à 3,3 SMIC, vieillesse
  déplafonnée patronale 2,02 %, chômage 4,05 % puis 4,00 % au 1er mai, réduction générale
  C = T ÷ 0,6 × (1,6 × SMIC ÷ R − 1), T 0,3194 puis 0,3193 au 1er mai.

Lancer : python3 -I tests/Service/Payroll/Engine/reference/revue_4_9.py
IndependentCasesRecalculationTest compare le moteur aux montants que ce script imprime.
"""

from datetime import date, timedelta
from decimal import ROUND_HALF_UP, Decimal as D, getcontext

getcontext().prec = 50
CENT = D('0.01')
FOUR = D('0.0001')
HOURS = D('151.67')
HEALTH_FLAT = D('28.00')
AT_RATE = D('2.10')

YEAR = {
    2025: {'pmss': D('3925'), 'pass': D('47100'), 'smic': D('1801.80'), 'uncapped_er': D('2.02'), 'contrib_rc': D('30')},
    2026: {'pmss': D('4005'), 'pass': D('48060'), 'smic': D('1823.03'), 'uncapped_er': D('2.11'), 'contrib_rc': D('40')},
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


def hourly(salary):
    return four(salary / HOURS)


def daily(salary, day):
    return four(salary / days_in_month(day))


def legal_indemnity(reference, hired, last, notified):
    if months_between(hired, notified) < 8:
        return D(0)
    months = months_between(hired, last + timedelta(days=1))
    within, above = min(months, 120), max(0, months - 120)
    return cents(reference * (D(within) / 4 + D(above) / 3) / 12)


def regime(year, amount, legal, previous=None, cap_pss=6, pensioner=False):
    """(exonéré d'impôt, exclu des cotisations, assiette CSG) d'une indemnité de rupture."""
    p = YEAR[year]['pass']
    if amount <= legal:
        limit = amount
    else:
        limit = max(2 * previous, cents(amount / 2))
        limit = min(limit, cap_pss * p)
        limit = min(max(limit, legal), amount)
    social = D(0) if amount > 10 * p else min(limit, 2 * p)
    return (D(0) if pensioner else limit), social, amount - min(legal, social)


def leave_compensation(salary, hours, taken, acquired, reference, month_gross):
    kept = cents(hours * hourly(salary))
    tenth = cents(cents((reference + month_gross) * taken / acquired) * D('0.10'))
    return max(kept, tenth)


def payslip(name, year, day, salary, lines, executive=False, rate=D('0'), present=None, smic_due=None,
            severance=None, fixed_term=False):
    """lines : {code: montant} du brut ; severance : dict(subject_in_gross, exempt_outside, tax_exempt,
    csg_base, rc_base) ; smic_due : salaire dû servant à corriger le SMIC (None : le mois entier)."""
    y = YEAR[year]
    month_days = days_in_month(day)
    present = month_days if present is None else present
    pmss = y['pmss'] if present == month_days else cents(y['pmss'] * present / month_days)
    gross = sum(lines.values(), D(0))
    sev = severance or {'subject_in_gross': D(0), 'exempt_outside': D(0), 'tax_exempt': D(0), 'csg_base': D(0), 'rc_base': D(0)}
    salary_gross = gross - sev['subject_in_gross']
    t1 = min(gross, pmss)
    t2 = max(D(0), min(gross, 8 * pmss) - pmss)
    four_ceilings = min(gross, 4 * pmss)
    smic = y['smic'] if smic_due is None else cents(y['smic'] * smic_due / salary)
    may = day >= date(2025, 5, 1)

    employee, employer = [], []
    if year == 2025:
        employer.append(part(gross, D('7.00') if gross <= cents(smic * D('2.25')) else D('13.00')))
        employer.append(part(gross, D('3.45') if gross <= cents(smic * D('3.3')) else D('5.25')))
        unemployment = D('4.00') if may else D('4.05')
    else:
        employer += [part(gross, D('13.00')), part(gross, D('5.25'))]
        unemployment = D('4.00')
    provident = part(t1, D('1.50')) if executive else D(0)
    employer += [provident, HEALTH_FLAT, part(gross, AT_RATE), part(t1, D('8.55')), part(gross, y['uncapped_er']),
                 part(t1, D('4.72')), part(t1, D('1.29')), part(four_ceilings, unemployment), part(four_ceilings, D('0.25')),
                 part(gross, D('0.30')), part(t1, D('0.10')), part(gross, D('0.016')), part(gross, D('0.55')), part(gross, D('0.68'))]
    if fixed_term:   # compte personnel de formation des titulaires de CDD : 1 % (L6331-6)
        employer.append(part(gross, D('1')))
    employee += [HEALTH_FLAT, part(t1, D('6.90')), part(gross, D('0.40')), part(t1, D('3.15')), part(t1, D('0.86'))]
    if t2 > 0:
        employee += [part(t2, D('8.64')), part(t2, D('1.08')), part(t1 + t2, D('0.14'))]
        employer += [part(t2, D('12.95')), part(t2, D('1.62')), part(t1 + t2, D('0.21'))]
    if executive:
        employee.append(part(four_ceilings, D('0.024')))
        employer.append(part(four_ceilings, D('0.036')))
    rc_contribution = part(sev['rc_base'], y['contrib_rc'])
    employer.append(rc_contribution)

    abated = min(salary_gross, 4 * pmss)
    csg_base = cents(abated * D('0.9825') + (salary_gross - abated)) + provident + HEALTH_FLAT
    csg_ded, csg_non, crds = part(csg_base, D('6.80')), part(csg_base, D('2.40')), part(csg_base, D('0.50'))
    s_ded, s_non, s_crds = part(sev['csg_base'], D('6.80')), part(sev['csg_base'], D('2.40')), part(sev['csg_base'], D('0.50'))
    employee += [csg_ded, csg_non, crds, s_ded, s_non, s_crds]

    if year == 2025:
        t = D('0.3193') if may else D('0.3194')
        c = four(t / D('0.6') * (D('1.6') * smic / gross - 1)) if gross > 0 else D(0)
        c = min(max(c, D(0)), t)
    else:
        if gross >= 3 * smic or gross <= 0:
            c = D(0)
        else:
            x = (3 * smic / gross - 1) / 2
            c = min(four(D('0.02') + D('0.3781') * (D('1.75') * x.ln()).exp()), D('0.3981'))
    reduction = cents(gross * c)

    employee_total = sum(employee, D(0))
    employer_total = sum(employer, D(0)) - reduction
    net_social = gross - employee_total
    amount = sev['subject_in_gross'] + sev['exempt_outside']
    taxable_indemnity = amount - sev['tax_exempt']
    tax_exempt_in_gross = max(D(0), sev['tax_exempt'] - sev['exempt_outside'])
    taxable_outside = sev['exempt_outside'] - min(sev['exempt_outside'], sev['tax_exempt'])
    deductible_sev_csg = part(min(taxable_indemnity, sev['csg_base']), D('6.80'))
    net_taxable = (gross - tax_exempt_in_gross - (employee_total - csg_non - crds - s_ded - s_non - s_crds)
                   + HEALTH_FLAT + taxable_outside - deductible_sev_csg)
    tax = part(net_taxable, rate)
    net_pay = gross - employee_total + sev['exempt_outside'] - tax

    return {
        'name': name, 'day': day, 'lines': lines, 'gross': gross, 'pmss': pmss, 'smic': smic, 'c': c, 'reduction': reduction,
        'rc': rc_contribution, 'sev_csg': sev['csg_base'], 'exempt_outside': sev['exempt_outside'],
        'figures': [employee_total, employer_total, net_social, net_taxable, tax, net_pay, gross + employer_total],
    }


CASES = []

# --- 1. Maintien aux deux tiers ------------------------------------------------------------------------------
for year, day, salary, absent, first, ij1, second, ij2, rate in [
    (2026, '2026-10-31', D('2400.00'), D('120'), D('40'), D('160.00'), D('80'), D('300.00'), D('4.1')),
    (2025, '2025-03-31', D('1900.00'), D('151.67'), D('30'), D('400.00'), D('121.67'), D('600.00'), D('0')),
]:
    h = hourly(salary)
    absence = -cents(absent * h)
    kept90 = max(D(0), cents(first * four(h * D('0.9'))) - ij1)
    kept23 = max(D(0), cents(second * four(h * 2 / 3)) - ij2)
    lines = {'1000': salary, '1210': absence, '1220': kept90, '1225': kept23}
    CASES.append(payslip(f'Deux tiers {year}', year, d(day), salary, lines, rate=rate, smic_due=salary + absence + kept90 + kept23))

# --- 2. Préavis dispensé et payé, dernier bulletin d'un licenciement -------------------------------------------
for year, day, salary, hired, notified, last, waived, leave, executive, rate in [
    (2026, '2026-10-31', D('3100.00'), '2018-02-12', '2026-08-10', '2026-10-11', '2026-09-15', (D('70'), D('10'), D('25'), D('30000.00')), True, D('6.2')),
    (2025, '2025-04-30', D('2300.00'), '2021-06-01', '2025-02-03', '2025-04-04', '2025-03-10', (D('84'), D('12'), D('25'), D('27000.00')), False, D('2.5')),
]:
    end, rate_day = d(last), daily(salary, d(day))
    outside = days_in_month(end) - end.day
    notice = cents((end.day - max(d(waived), end.replace(day=1)).day + 1) * rate_day)
    lines = {'1000': salary, '1230': -cents(outside * rate_day), '1240': -notice, '1340': notice}
    month_gross = sum(lines.values(), D(0))
    lines['1320'] = leave_compensation(salary, *leave, month_gross)
    legal = legal_indemnity(salary, d(hired), end, d(notified))
    tax, social, csg = regime(year, legal, legal)
    sev = {'subject_in_gross': D(0), 'exempt_outside': social, 'tax_exempt': tax, 'csg_base': csg, 'rc_base': D(0)}
    CASES.append(payslip(f'Préavis payé {year}', year, d(day), salary, lines, executive, rate, end.day, month_gross, sev) | {'legal': legal})

# --- 3. Faute grave, faute lourde : ni préavis ni indemnité, les congés restent dus -----------------------------
for year, day, salary, last, leave, rate in [
    (2026, '2026-02-28', D('2650.00'), '2026-02-13', (D('98'), D('14'), D('30'), D('31500.00')), D('3.0')),
    (2025, '2025-07-31', D('2050.00'), '2025-07-18', (D('49'), D('7'), D('25'), D('24000.00')), D('0')),
]:
    end, rate_day = d(last), daily(salary, d(day))
    lines = {'1000': salary, '1230': -cents((days_in_month(end) - end.day) * rate_day)}
    month_gross = sum(lines.values(), D(0))
    lines['1320'] = leave_compensation(salary, *leave, month_gross)
    CASES.append(payslip(f'Faute {"lourde" if year == 2026 else "grave"} {year}', year, d(day), salary, lines, rate=rate, present=end.day, smic_due=month_gross))

# --- 4. Huit mois à l'envoi de la lettre, montant à la fin du préavis -------------------------------------------
for year, day, salary, hired, notified, last, leave, rate in [
    (2026, '2026-07-31', D('2200.00'), '2025-10-06', '2026-06-08', '2026-07-07', (D('70'), D('10'), D('22.5'), D('19800.00')), D('1.3')),
    (2025, '2025-02-28', D('1850.00'), '2024-05-19', '2025-01-20', '2025-02-19', (D('56'), D('8'), D('22'), D('16650.00')), D('0')),
]:
    end, rate_day = d(last), daily(salary, d(day))
    lines = {'1000': salary, '1230': -cents((days_in_month(end) - end.day) * rate_day)}
    month_gross = sum(lines.values(), D(0))
    lines['1320'] = leave_compensation(salary, *leave, month_gross)
    legal = legal_indemnity(salary, d(hired), end, d(notified))
    tax, social, csg = regime(year, legal, legal)
    sev = {'subject_in_gross': D(0), 'exempt_outside': social, 'tax_exempt': tax, 'csg_base': csg, 'rc_base': D(0)}
    CASES.append(payslip(f'Huit mois {year}', year, d(day), salary, lines, rate=rate, present=end.day, smic_due=month_gross, severance=sev) | {'legal': legal})

# --- 5. Indemnité en partie soumise : licenciement au-delà de 2 PASS (2026), rupture au-delà de 10 PASS (2025) -----
legal = legal_indemnity(D('11500.00'), d('1994-03-01'), d('2026-04-30'), d('2026-02-02'))
tax, social, csg = regime(2026, legal, legal)
sev = {'subject_in_gross': legal - social, 'exempt_outside': social, 'tax_exempt': tax, 'csg_base': csg, 'rc_base': D(0)}
CASES.append(payslip('Part soumise 2026', 2026, d('2026-04-30'), D('11500.00'), {'1000': D('11500.00'), '1510': legal - social}, True, D('14'), severance=sev) | {'legal': legal})
legal = legal_indemnity(D('9500.00'), d('2003-01-06'), d('2025-10-31'), d('2025-06-16'))
tax, social, csg = regime(2025, D('500000.00'), legal, D('110000.00'))
sev = {'subject_in_gross': D('500000.00') - social, 'exempt_outside': social, 'tax_exempt': tax, 'csg_base': csg, 'rc_base': social}
CASES.append(payslip('Part soumise 2025', 2025, d('2025-10-31'), D('9000.00'), {'1000': D('9000.00'), '1510': D('500000.00') - social}, True, D('20'), severance=sev) | {'legal': legal})

# --- 6. Rupture conventionnelle d'un salarié en droit à pension ------------------------------------------------
for year, day, salary, hired, reference, agreed, previous, executive, rate in [
    (2026, '2026-05-31', D('2900.00'), '1999-04-01', D('3050.00'), D('30000.00'), D('34800.00'), False, D('4.5')),
    (2025, '2025-11-30', D('3400.00'), '2008-09-15', D('3500.00'), D('60000.00'), D('42000.00'), True, D('8')),
]:
    legal = legal_indemnity(reference, d(hired), d(day), d(day[:4] + '-03-02'))
    tax, social, csg = regime(year, agreed, legal, previous, pensioner=True)
    sev = {'subject_in_gross': agreed - social, 'exempt_outside': social, 'tax_exempt': tax, 'csg_base': csg, 'rc_base': social}
    lines = {'1000': salary} | ({'1510': agreed - social} if agreed > social else {})
    CASES.append(payslip(f'Rupture, droit à pension {year}', year, d(day), salary, lines, executive, rate, severance=sev) | {'legal': legal})

# --- 7a. Départ volontaire à la retraite (D1237-1) ---------------------------------------------------------------
for year, day, salary, hired, last, reference, rate in [
    (2026, '2026-03-31', D('3300.00'), '1994-09-05', '2026-03-31', D('3300.00'), D('5')),
    (2025, '2025-08-31', D('2400.00'), '2012-02-01', '2025-08-15', D('2450.00'), D('1.8')),
]:
    end, rate_day = d(last), daily(salary, d(day))
    years = months_between(d(hired), end + timedelta(days=1)) // 12
    months = D('2') if years >= 30 else D('1.5') if years >= 20 else D('1') if years >= 15 else D('0.5') if years >= 10 else D(0)
    indemnity = cents(reference * months)
    lines = {'1000': salary}
    if end.day < days_in_month(end):
        lines['1230'] = -cents((days_in_month(end) - end.day) * rate_day)
    due = sum(lines.values(), D(0))
    lines['1520'] = indemnity
    sev = {'subject_in_gross': indemnity, 'exempt_outside': D(0), 'tax_exempt': D(0), 'csg_base': indemnity, 'rc_base': D(0)}
    CASES.append(payslip(f'Départ à la retraite {year}', year, d(day), salary, lines, rate=rate, present=end.day, smic_due=due, severance=sev))

# --- 7b. Mise à la retraite (L1237-7) ------------------------------------------------------------------------------
legal = legal_indemnity(D('3600.00'), d('1990-06-11'), d('2026-07-03'), d('2026-05-04'))
tax, social, csg = regime(2026, legal, legal, cap_pss=5)
rate_day = daily(D('3600.00'), d('2026-07-31'))
lines = {'1000': D('3600.00'), '1230': -cents(28 * rate_day)}
sev = {'subject_in_gross': D(0), 'exempt_outside': social, 'tax_exempt': tax, 'csg_base': csg, 'rc_base': social}
CASES.append(payslip('Mise à la retraite 2026', 2026, d('2026-07-31'), D('3600.00'), lines, rate=D('3.6'), present=3, smic_due=sum(lines.values(), D(0)), severance=sev) | {'legal': legal})
legal = legal_indemnity(D('6400.00'), d('1985-01-07'), d('2025-03-31'), d('2025-01-31'))
tax, social, csg = regime(2025, D('260000.00'), legal, D('80000.00'), cap_pss=5)
sev = {'subject_in_gross': D('260000.00') - social, 'exempt_outside': social, 'tax_exempt': tax, 'csg_base': csg, 'rc_base': social}
CASES.append(payslip('Mise à la retraite 2025', 2025, d('2025-03-31'), D('6200.00'), {'1000': D('6200.00'), '1510': D('260000.00') - social}, True, D('11'), severance=sev) | {'legal': legal})

# --- 8. CDD rompu par l'employeur (L1243-4) ------------------------------------------------------------------------
for year, day, salary, last, term, before, leave, rate in [
    (2026, '2026-04-30', D('2050.00'), '2026-04-17', '2026-07-31', D('7790.00'), (D('35'), D('5'), D('9'), D('7790.00')), D('1.3')),
    (2025, '2025-09-30', D('1950.00'), '2025-09-30', '2025-12-19', D('7735.00'), (D('42'), D('6'), D('10'), D('7735.00')), D('0')),
]:
    end, rate_day = d(last), daily(salary, d(day))
    lines = {'1000': salary}
    if end.day < days_in_month(end):
        lines['1230'] = -cents((days_in_month(end) - end.day) * rate_day)
    due = sum(lines.values(), D(0))
    lines['1500'] = part(before + due, D('10'))
    lines['1320'] = leave_compensation(salary, *leave, due + lines['1500'])
    damages, cursor = D(0), end + timedelta(days=1)
    while cursor <= d(term):
        month_end = cursor.replace(day=days_in_month(cursor))
        stop = min(month_end, d(term))
        count = (stop - cursor).days + 1
        damages += salary if count == days_in_month(cursor) else cents(count * daily(salary, cursor))
        cursor = month_end + timedelta(days=1)
    lines['1530'] = damages
    sev = {'subject_in_gross': damages, 'exempt_outside': D(0), 'tax_exempt': D(0), 'csg_base': damages, 'rc_base': D(0)}
    CASES.append(payslip(f'CDD rompu {year}', year, d(day), salary, lines, rate=rate, present=end.day, smic_due=due, severance=sev, fixed_term=True))


if __name__ == '__main__':
    for case in CASES:
        lines = ' '.join(f'{code} {amount}' for code, amount in case['lines'].items())
        print(f"== {case['name']} ({case['day']}) : {lines}")
        print(f"   brut {case['gross']} ; plafond {case['pmss']} ; SMIC {case['smic']} ; C {case['c']} ; réduction {case['reduction']} ;"
              f" légale {case.get('legal', '-')} ; hors brut {case['exempt_outside']} ; assiette CSG indemnité {case['sev_csg']} ; L137-12 {case['rc']}")
        print('   salariales, patronales, net social, net imposable, impôt, net payé, coût :', ', '.join(str(x) for x in case['figures']))
