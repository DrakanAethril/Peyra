#!/usr/bin/env python3
"""Vérification 9C.10 (IDCC 1486) : les 167 bulletins de décembre 2025 à décembre 2026 d'Alvéole Ingénierie, recalculés à part d'après les
textes. Ce script ne lit ni le moteur, ni config/, ni les données préparées du cas, ni les autres scripts de ce dossier.

Lancer : python3 -I tests/Service/Payroll/Engine/reference/bulletins_1486.py             (les bulletins repris par AlveoleYearTest)
         python3 -I tests/Service/Payroll/Engine/reference/bulletins_1486.py A14 2026-06  (un bulletin, ligne à ligne)

Règles relues le 23/12/2026 :
- convention 1486 : prime de vacances de 10 % de toute indemnité de congés (art. 7.3) ; maladie d'un ETAM de 1 à 5 ans, 100 % 30 jours
  puis 80 % 60 jours dès le premier jour, sans dépasser le net habituel (art. 9.2) ; prévoyance 40/60, tranches 1 et 2, 0,74 et
  1,13 % puis 0,85 et 1,10 % au 01/07/2026 (avenant n° 8, étendu le 21/05/2026) ; apprentis de 21 ans et plus, 65/75/80 % du minimum
  de l'emploi préparé (accord du 28/06/2011, étendu) ;
- congés : le plus élevé du maintien et du dixième (L3141-24), la prime de vacances hors du dixième ; le maintien au taux de l'horaire
  réel du mois ; indemnité compensatrice (L3141-28) ;
- réduction générale de 2026 : 0,02 + 0,3781 × ((3 × SMIC ÷ brut - 1) ÷ 2)^1,75, au plus 0,3981, SMIC du 01/01 gardé, régularisée ;
- plafond, tranches, chômage, CET régularisés de mois en mois ; heures supplémentaires réduites et exonérées ; IJSS de 50 % du
  salaire journalier (91,25 jours, plafond 1,4 SMIC) après trois jours ;
- apprenti : cotisations salariales sur la part au-delà de 79 % du SMIC, ni CSG ni CRDS (contrat d'avant le 01/03/2025), pas même sur la
  part patronale de prévoyance (lettre circulaire Acoss 2014-0000032).

Conventions de Peyra reprises, et non vérifiées ici : l'entrée et la sortie en trentièmes calendaires du mois ; Valérie Guillot
(A11) sur cinq jours de 5,6 heures, du lundi au vendredi. Deux écarts avec Peyra, expliqués dans les journaux des étapes : A14 en juin
(Peyra ajoute le salaire du dernier mois à la base du dixième, 136,67), A12 en décembre (un centime : Peyra arrondit le dixième avant
de le rapporter aux jours pris). Un troisième, A11 en décembre (35 heures saisies pour une fermeture de 28), est corrigé dans le cas.
"""
from datetime import date, timedelta
from decimal import Decimal as D, ROUND_HALF_UP, getcontext
import sys
getcontext().prec = 40
def c(x): return x.quantize(D('0.01'), ROUND_HALF_UP)
def f4(x): return x.quantize(D('0.0001'), ROUND_HALF_UP)
def pc(b, r): return c(b * D(r) / 100)

# --- the texts' values ---
PMSS = {2025: D(3925), 2026: D(4005)}
SMIC_REF = {2025: D('1801.80'), 2026: D('1823.03')}      # the reduction of 2026 keeps January's SMIC (decree 2026-509)
SMIC_H = {2025: D('11.88'), 2026: D('12.02')}
def smic(d): return D('1867.02') if d >= date(2026, 6, 1) else SMIC_REF[d.year]
# BOFiP BOI-BAREME-000037, scale of 01/05/2026, mainland (A06, September and October)
NEUTRAL = [(1635, '0'), (1698, '0.5'), (1807, '1.3'), (1928, '2.1'), (2060, '2.9'), (2170, '3.5'), (2315, '4.1'), (2738, '5.3')]
HOL = {date.fromisoformat(x) for x in ('2025-12-25', '2026-01-01', '2026-04-06', '2026-05-01', '2026-05-08', '2026-05-14', '2026-05-25', '2026-07-14', '2026-08-15', '2026-11-01', '2026-11-11', '2026-12-25')}

EMP = {  # salary, executive, withholding rate
 'A01': ('5800', 1, '12.5'), 'A02': ('4600', 1, '9.8'), 'A03': ('4050', 1, '7.4'), 'A04': ('4100', 1, '6.9'),
 'A05': ('2900', 1, '4.3'), 'A06': ('2400', 1, None), 'A07': ('2750', 0, '5.6'), 'A08': ('2300', 0, '3.8'),
 'A09': ('2150', 0, '2.9'), 'A10': ('2600', 0, '4.7'), 'A11': ('1760', 0, '0.9'), 'A12': ('1845', 0, '0'),
 'A13': ('1601.25', 0, None), 'A14': ('4100', 1, '8.1')}
MONTHS = [(2025, 12)] + [(2026, m) for m in range(1, 13)]
OT = {('A05', 4): 12, ('A08', 4): 10, ('A05', 5): 8, ('A08', 5): 6, ('A05', 8): 6}
def salary(m, y, mo):
    if m == 'A12' and (y, mo) >= (2026, 6): return D('1867.02')   # the SMIC of 01/06
    if m == 'A13' and (y, mo) >= (2026, 9): return c(D(2135) * 80 / 100)  # agreement of 28/06/2011: 80 % the third year
    if m == 'A13': return c(D(2135) * 75 / 100)
    return D(EMP[m][0])
def last(y, mo): return (date(y + mo // 12, mo % 12 + 1, 1) - timedelta(1)).day
def wdays(y, mo, days=(0,1,2,3,4)):
    return [date(y, mo, d) for d in range(1, last(y, mo) + 1) if date(y, mo, d).weekday() in days and date(y, mo, d) not in HOL]

# Paid leave: (hours, days taken), counted here on the calendar.
def span(a, b, days=(0,1,2,3,4)):
    out, x = 0, a
    while x <= b:
        out += x.weekday() in days and x not in HOL; x += timedelta(1)
    return out
def ouvrables(a, b): return span(a, b, (0,1,2,3,4,5))
JUL1 = (date(2026,7,6), date(2026,7,11)); JUL2 = (date(2026,7,20), date(2026,7,25))
LEAVE = {(2025,12): (date(2025,12,24), date(2025,12,31)), (2026,8): (date(2026,8,3), date(2026,8,22)), (2026,12): (date(2026,12,24), date(2026,12,31))}
PART = 'five'      # A11's 28 hours: five days of 5.6 h; 'mon-thu' = four days of 7 h
def leave(m, y, mo):
    if mo == 7: a, b = JUL1 if m in ('A01','A03','A05','A07','A09','A11','A13') else JUL2
    elif (y, mo) in LEAVE: a, b = LEAVE[y, mo]
    else: return None
    if m == 'A12' and (y, mo) in ((2025, 12), (2026, 7)): return None
    if m == 'A14' and y == 2026 or m == 'A06' and mo != 12: return None
    if m == 'A11' and PART == 'mon-thu': h = D(7 * span(a, b, (0,1,2,3)))
    elif m == 'A11': h = D('5.6') * span(a, b)
    else: h = D(7 * span(a, b))
    return h, D(ouvrables(a, b))

def hours_real(m, y, mo):
    if m == 'A11' and PART == 'mon-thu': return D(7 * len(wdays(y, mo, (0,1,2,3))))
    return len(wdays(y, mo)) * (D('5.6') if m == 'A11' else D(7))

def compute():
    out = {}
    for m, (_, cadre, pas) in EMP.items():
        g_hist = {}   # gross without the holiday bonus, for the tenth
        sal25 = salary(m, 2025, 12)
        before = 6 * sal25
        if m == 'A13': before = 3 * D('1387.75') + 3 * D('1601.25')
        if m == 'A12': before = c(D(1845) * 28 / 30)
        prev25 = 12 * sal25 if m != 'A13' else 9 * D('1387.75')
        cum = None
        for (y, mo) in MONTHS:
            if m == 'A06' and (y, mo) < (2026, 9) or m == 'A14' and (y, mo) > (2026, 6): continue
            if cum is None or (y, mo) == (2026, 1): cum = dict(g=D(0), pm=D(0), smic=D(0), red=D(0), t1=D(0), t2=D(0), u=D(0), cet=D(0))
            day = date(y, mo, last(y, mo)); s = salary(m, y, mo); L = {'1000': s}
            ndays = last(y, mo); present = {('A06', 9): 24, ('A14', 6): 1}.get((m, mo), ndays) if y == 2026 else ndays
            hourly = f4(s / D('121.33' if m == 'A11' else '151.67')); real = f4(s / hours_real(m, y, mo))
            due = s
            if present != ndays:                      # entry or exit: calendar days (the platform's convention)
                due = s - (ndays - present) * f4(s / ndays); due = c(due); L['1000'] = due
            ot = D(OT.get((m, mo), 0)) if y == 2026 else D(0)
            otpay = c(ot * f4(hourly * D('1.25'))); 
            if ot: L['1100'] = otpay
            lv = leave(m, y, mo)
            if lv:
                h, taken = lv; acq = D(30)
                if (y, mo) == (2025, 12): ref = prev25; acq = D('22.5') if m == 'A13' else D(30)
                elif m == 'A06': ref = sum(g_hist.values()); acq = D('7.5')
                elif m == 'A12' and mo == 12: ref = sum(v for k, v in g_hist.items() if k >= (2026, 6)); acq = D(15)
                else:
                    ref = before + sum(v for k, v in g_hist.items() if k <= (2026, 5)); acq = D('17.5') if m == 'A12' else D(30)
                keep = c(h * real); tenth = c(ref * taken / acq / 10)
                L['1300'] = -keep; L['1310'] = max(keep, tenth); L['1350'] = c(L['1310'] / 10)
            if (m, y, mo) == ('A14', 2026, 6):
                ref = before + sum(g_hist.values())
                keep = c(D(175) * hourly); tenth = c(ref / 10)
                L['1320'] = max(keep, tenth); L['1350'] = c(L['1320'] / 10)
            if m == 'A09' and (y, mo) in ((2026, 10), (2026, 11)):
                gross3 = [out[m, 2026, k]['gross'] for k in (7, 8, 9)]
                cap = c(D('1.4') * D('1867.02'))
                ij = c(sum(min(g, cap) for g in gross3) / D('91.25') / 2)
                hired = date(2022, 11, 2); a, b = date(2026, 10, 5), date(2026, 11, 13)
                hrs = {}; ijd = {}; total = 0
                for i in range((b - a).days + 1):
                    d = a + timedelta(i)
                    agr = D(100) if i < 30 else D(80)                                    # art. 9.2, one to five years
                    leg = D(90) if 7 <= i < 37 else (D(200) / 3 if 37 <= i < 67 else D(0))  # D1226-1, -2
                    code, r = ('1221', agr) if agr == 100 else (('1220', leg) if leg > agr else ('1226', agr))
                    if d.month != mo: continue
                    if i >= 3: ijd[code] = ijd.get(code, 0) + 1
                    if d.weekday() < 5 and d not in HOL: hrs[code] = hrs.get(code, 0) + 7; total += 7
                L['1210'] = -c(total * real)
                rate = {'1221': 100, '1220': 90, '1226': 80}
                for k in hrs: L[k] = c(hrs[k] * real * rate[k] / 100) - ij * ijd.get(k, 0)
                ijss = ij * sum(ijd.values()); info_ij = (ij, ijss)
                ijnet = ijss - pc(ijss, '6.2') - pc(ijss, '0.5')
                full = slip(m, y, mo, {'1000': s}, s, s, cum, cadre, pas, D(0), D(0), present, ndays)['net_before']
                while slip(m, y, mo, L, s, None, cum, cadre, pas, D(0), D(0), present, ndays)['net_before'] + ijnet > full:
                    L['1221'] -= D('0.01')
            r = slip(m, y, mo, L, s, due if '1210' not in L else None, cum, cadre, pas, ot, otpay, present, ndays)
            cum = r.pop('cum'); r['lines'] = L; out[m, y, mo] = r
            g_hist[y, mo] = r['gross'] - L.get('1350', D(0))
    return out

def slip(m, y, mo, L, s, due, cum, cadre, pas, ot, otpay, present, ndays):
    app = m == 'A13'; day = date(y, mo, last(y, mo)); g = sum(L.values()); P = PMSS[y]
    pm = P if present == ndays else c(P * present / ndays)
    if due is None: due = g
    n = dict(cum); n['g'] += g; n['pm'] += pm
    n['t1'] = min(n['g'], n['pm']); n['t2'] = max(D(0), min(n['g'], 8 * n['pm']) - n['pm']); n['u'] = min(n['g'], 4 * n['pm'])
    n['cet'] = n['t1'] + n['t2'] if n['g'] > n['pm'] else D(0)
    t1, t2, u, cet = (n[k] - cum[k] for k in ('t1', 't2', 'u', 'cet'))
    E = {}; R = {}
    # health and provident schemes
    if not app: E['2010'] = R['2010'] = D(37)
    b1, b2 = (D('0.85'), D('1.10')) if day >= date(2026, 7, 1) else (D('0.74'), D('1.13'))
    E['2052'], R['2052'] = pc(t1, b1 * 4 / 10), pc(t1, b1 * 6 / 10)
    if t2: E['2054'], R['2054'] = pc(t2, b2 * 4 / 10), pc(t2, b2 * 6 / 10)
    if cadre: R['2050'] = pc(t1, D('1.5') - b1 * 6 / 10)
    prov = sum(R.get(k, D(0)) for k in ('2050', '2052', '2054')) + R.get('2010', D(0))
    base_app = max(D(0), g - c(smic(day) * D('0.79'))) if app else None
    eg, e1 = (base_app, base_app) if app else (g, t1)
    # social security
    sm = SMIC_REF[y] * (D('121.33') / D('151.67') if m == 'A11' else 1); sm = c(sm)
    if y == 2025: mal, af = ('7' if g <= D('2.25') * sm else '13'), ('3.45' if g <= D('3.3') * sm else '5.25')
    else: mal, af = '13', '5.25'
    R['mal'] = pc(g, mal); R['af'] = pc(g, af); R['at'] = pc(g, '0.8')
    E['vp'], R['vp'] = pc(e1, '6.9'), pc(t1, '8.55'); E['vd'], R['vd'] = pc(eg, '0.4'), pc(g, '2.11' if y == 2026 else '2.02')
    E['r1'], R['r1'] = pc(e1, '3.15'), pc(t1, '4.72'); E['ceg1'], R['ceg1'] = pc(e1, '0.86'), pc(t1, '1.29')
    if t2: E['r2'], R['r2'] = pc(t2, '8.64'), pc(t2, '12.95'); E['ceg2'], R['ceg2'] = pc(t2, '1.08'), pc(t2, '1.62')
    if cet: E['cet'], R['cet'] = pc(cet, '0.14'), pc(cet, '0.21')
    if cadre: E['apec'], R['apec'] = pc(u, '0.024'), pc(u, '0.036')
    R['cho'] = pc(u, '4'); R['ags'] = pc(u, '0.25'); R['csa'] = pc(g, '0.3'); R['fnal'] = pc(t1, '0.1'); R['dial'] = pc(g, '0.016')
    R['form'] = pc(g, '1'); R['ta'] = pc(g, '0.68'); R['vm'] = pc(g, '2'); R['fs'] = pc(prov, '8')
    csgb = D(0) if app else c(min(g, 4 * pm) * D('0.9825') + max(D(0), g - 4 * pm)) + prov
    E['csgd'], E['csgn'], E['crds'] = pc(csgb, '6.8'), pc(csgb, '2.4'), pc(csgb, '0.5')
    # general reduction
    smm = sm
    if present != ndays or '1210' in L: smm = c(sm * due / s)
    smm += c(ot * SMIC_H[y]); n['smic'] += smm
    if y == 2025: C = min(max(f4(D('0.3193') / D('0.6') * (D('1.6') * n['smic'] / n['g'] - 1)), D(0)), D('0.3193'))
    elif n['g'] >= 3 * n['smic']: C = D(0)
    else: C = min(f4(D('0.02') + D('0.3781') * (((3 * n['smic'] / n['g'] - 1) / 2).ln() * D('1.75')).exp()), D('0.3981'))
    n['red'] = c(n['g'] * C); red = n['red'] - cum['red']; R['rg'] = -red
    if ot: E['hs'] = -pc(otpay, '11.31'); R['hs'] = -c(ot * D('1.5'))
    e, r = sum(E.values()), sum(R.values()); net = g - e
    imp = net + E['csgn'] + E['crds'] + R.get('2010', D(0))
    if ot:   # overtime free of tax, net of its deductible contributions
        q = c(otpay * D('0.9825')) ; imp -= otpay - pc(q, '6.8') - pc(otpay, b1 * 4 / 10) - (pc(otpay, '0.024') if cadre else D(0))
    if app: imp = D(0)
    rate = D(pas) if pas is not None else D(0)
    if m == 'A06': rate = D('3.1') if mo >= 11 else D(next(r_ for lim, r_ in NEUTRAL if imp < lim))
    tax = pc(imp, rate)
    return dict(gross=g, employee=e, employer=r, taxable=imp, tax=tax, net_before=net, net=net - tax, C=C, red=red, t1=t1, t2=t2, E=E, R=R, cum=n)

# The payslips AlveoleYearTest compares: every modality, both rates of the provident scheme, leave, overtime, sickness, entry, exit.
CHECKED = ['A01 2025-12', 'A01 2026-08', 'A02 2026-03', 'A02 2026-12', 'A03 2026-07', 'A04 2026-08', 'A05 2026-04', 'A05 2026-08', 'A06 2026-09', 'A06 2026-12',
           'A07 2026-07', 'A08 2026-05', 'A09 2026-10', 'A09 2026-11', 'A10 2026-08', 'A11 2026-08', 'A12 2026-06', 'A13 2026-06', 'A13 2026-12', 'A14 2026-04']

def figures(r):
    return [r['gross'], r['employee'], r['employer'], r['net_before'], r['taxable'], r['tax'], r['net'], r['gross'] + r['employer']]

if __name__ == '__main__':
    slips = {f'{m} {y}-{mo:02d}': r for (m, y, mo), r in compute().items()}
    if len(sys.argv) == 3:
        r = slips[' '.join(sys.argv[1:])]
        for title in ('lines', 'E', 'R'):
            print(title, {k: str(v) for k, v in r[title].items()})
        print([str(x) for x in figures(r)])
    else:
        for key in CHECKED:
            number, month = key.split()
            print(f"            ['{number}', '{month}-01', [" + ', '.join(f"'{c(x)}'" for x in figures(slips[key])) + ']],')
