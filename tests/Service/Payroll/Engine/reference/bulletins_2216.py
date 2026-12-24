#!/usr/bin/env python3
"""Étape 9E.A (IDCC 2216) : des bulletins de 2026 recalculés à part d'après les textes, pour PayslipPaidBreakTest, PayslipAnnualBonusTest et
PayslipBranchProvident2216Test. Ce script ne lit ni le moteur, ni config/.

Lancer : python3 -I tests/Service/Payroll/Engine/reference/bulletins_2216.py

Règles lues le 24/12/2026 (KALI) : pause payée de 5 % du travail effectif (art. 5.2.1), sans majoration ; prime annuelle (art. 3.6 et
6.4.3) ; prévoyance des non-cadres, 0,31 et 0,25 % des tranches 1 et 2 (art. 13.9). Réduction générale de 2026 : la pause est dans le brut,
pas dans le SMIC de référence. Établissement de 15 salariés, accident du travail 2,1 %, sans versement mobilité.
"""
from decimal import Decimal as D, ROUND_HALF_UP, getcontext
getcontext().prec = 40
def c(x): return x.quantize(D('0.01'), ROUND_HALF_UP)
def f4(x): return x.quantize(D('0.0001'), ROUND_HALF_UP)
def pc(b, r): return c(b * D(r) / 100)
PMSS, SMIC, SMIC_H, FULL = D(4005), D('1823.03'), D('12.02'), D('151.67')
ZERO = dict(g=D(0), pm=D(0), smic=D(0), red=D(0))

def slip(lines, hours, extra=D(0), overtime=D(0), exempt=D(0), due=D(1), cadre=False, provident=True, cum=ZERO, pas='3'):
    """lines: the gross pay; hours: the contract's; extra: complementary or overtime hours; exempt: their pay; due: share of the salary due."""
    g = sum(lines); n = {k: v for k, v in cum.items()}; n['g'] += g; n['pm'] += PMSS
    cut = lambda k: (min(k['g'], k['pm']), max(D(0), min(k['g'], 8 * k['pm']) - k['pm']), min(k['g'], 4 * k['pm']))
    (a1, a2, a4), (b1, b2, b4) = cut(n), cut(cum)
    t1, t2, u = a1 - b1, a2 - b2, a4 - b4
    E, R = {}, {}
    if cadre: R['2050'] = pc(t1, '1.5')
    elif provident:
        E['2052'], R['2052'] = pc(t1, '0.25'), pc(t1, '0.31')
        if t2: E['2054'], R['2054'] = pc(t2, '0.25'), pc(t2, '0.31')
    prov = sum((v for k, v in R.items()), D(0))
    R['mal'], R['af'], R['at'] = pc(g, '13'), pc(g, '5.25'), pc(g, '2.1')
    E['vp'], R['vp'], E['vd'], R['vd'] = pc(t1, '6.9'), pc(t1, '8.55'), pc(g, '0.4'), pc(g, '2.11')
    E['r1'], R['r1'], E['ceg'], R['ceg'] = pc(t1, '3.15'), pc(t1, '4.72'), pc(t1, '0.86'), pc(t1, '1.29')
    if t2:
        E['r2'], R['r2'], E['ceg2'], R['ceg2'] = pc(t2, '8.64'), pc(t2, '12.95'), pc(t2, '1.08'), pc(t2, '1.62')
        E['cet'], R['cet'] = pc(t1 + t2, '0.14'), pc(t1 + t2, '0.21')
    if cadre: E['apec'], R['apec'] = pc(u, '0.024'), pc(u, '0.036')
    R['cho'], R['ags'], R['csa'], R['fnal'], R['dial'] = pc(u, '4'), pc(u, '0.25'), pc(g, '0.3'), pc(t1, '0.1'), pc(g, '0.016')
    R['form'], R['ta'], R['fs'] = pc(g, '1'), pc(g, '0.68'), pc(prov, '8')
    csg = c(min(g, 4 * PMSS) * D('0.9825') + max(D(0), g - 4 * PMSS)) + prov
    E['csgd'], E['csgn'], E['crds'] = pc(csg, '6.8'), pc(csg, '2.4'), pc(csg, '0.5')
    smic = c(SMIC * hours / FULL * due) + c(extra * SMIC_H); n['smic'] += smic
    C = D(0) if n['g'] >= 3 * n['smic'] else min(f4(D('0.02') + D('0.3781') * (((3 * n['smic'] / n['g'] - 1) / 2).ln() * D('1.75')).exp()), D('0.3981'))
    n['red'] = c(n['g'] * C); red = n['red'] - cum['red']; R['rg'] = -red
    if extra: E['hs'] = -pc(exempt, '11.31')
    if overtime: R['hs'] = -c(overtime * D('1.5'))
    e, r = sum(E.values()), sum(R.values()); net = g - e
    taxable = net + E['csgn'] + E['crds']
    if extra: taxable -= exempt - pc(c(exempt * D('0.9825')), '6.8') - (pc(exempt, '0.25') if provident and not cadre else D(0))
    tax = pc(taxable, pas)
    return dict(figures=[g, e, r, red, C, smic, net, taxable, tax, net - tax], cum=n, E=E, R=R)

def show(name, lines, result): print(name, [str(x) for x in lines], [str(x) for x in result['figures']])

def salary(rate, hours):
    """The base salary and its break, at the grid's rate."""
    base = c(D(rate) * D(hours)); return base, c(c(D(hours) * D('0.05')) * f4(base / D(hours)))

if __name__ == '__main__':
    # July 2026, hired in February: less than a year, no provident contribution yet. Level 4 B at 12,90, full time: 7,58 h of break.
    new = dict(provident=False)
    full = salary('12.90', '151.67'); show('full time', full, slip(full, FULL, **new))
    # Level 3 B at 12,25, 24 hours a week.
    part = salary('12.25', '104'); show('24 h', part, slip(part, D(104), **new))
    # Three days of absence, 21 h at (base + break) / 151,67 h.
    away = c(21 * f4(sum(full) / FULL)); show('3 days away', [*full, -away], slip([*full, -away], FULL, due=(sum(full) - away) / sum(full), **new))
    # 30 hours a week and 16 complementary hours: 13 at 10 %, 3 at 25 %, 0,80 h of break.
    base, rest = salary('12.25', '130'); h = f4(base / 130)
    more = [c(13 * f4(h * D('1.10'))), c(3 * f4(h * D('1.25')))]; rest2 = c(D('0.80') * h)
    show('30 h + 16 h', [base, rest, *more, rest2], slip([base, rest, *more, rest2], D(130), extra=D(16), exempt=sum(more), **new))
    # December 2026, a year and more in the company: provident due. Level 3 B, 30 hours a week, eleven months at the same pay, then the
    # month with the bonus of November (base and break): the general reduction of the year is made again.
    cum = ZERO
    for _ in range(11): cum = slip([base, rest], D(130), cum=cum)['cum']
    print('eleven months', {k: str(v) for k, v in cum.items()})
    bonus = base + rest; show('30 h, December', [base, rest, bonus], slip([base, rest, bonus], D(130), cum=cum))
    # Level 4 B, full time, 15 days of unpaid leave in July (105 h): beyond ten, the twelfth of the base pay of the twelve months.
    away = c(105 * f4(sum(full) / FULL)); year = 12 * sum(full) - away; cum = ZERO
    for m in range(1, 12): cum = slip([*full, -away] if m == 7 else full, FULL, due=(sum(full) - away) / sum(full) if m == 7 else D(1), cum=cum)['cum']
    print('eleven months', {k: str(v) for k, v in cum.items()}, 'twelve months of base pay', year)
    # An executive under a forfait of 216 days a year (step 9E.5): no break, the SMIC of reference times 216 / 218 (D241-7 IV).
    boss = D('3600.00'); show('forfait 216 days', [boss], slip([boss], FULL, due=D(216) / D(218), cadre=True, provident=False))
    # Sick pay (step 9E.6, art. 7.4 and article 3 of annexe I): the net of the month, its daily allowances net of CSG 6,2 and CRDS 0,5 %.
    # Hired in 2023, full time at 12,90. 133 h absent, 77 h at 100 % of the net and 56 h at 90 %, allowances 480 and 350 euros. Every cent is tried.
    def sick(absent, whole, ninety, allowances):
        away = c(absent * f4(sum(full) / FULL)); total = sum(full)
        month = lambda extra: slip([*full, -away, extra], FULL, due=min(D(1), (total - away + extra) / total))
        back = c((absent - whole - ninety) * f4(total / FULL))
        reference = slip([*full, -back], FULL, due=(total - back) / total)['figures'][6]
        short = c((reference - month(D(0))['figures'][6]) * ninety * D('0.1') / (whole + ninety))
        goal = reference - short - (allowances - pc(allowances, '6.2') - pc(allowances, '0.5')); extra = D(0)
        while month(extra)['figures'][6] < goal: extra += D('0.01')
        first = c(extra * whole / (whole + ninety * D('0.9')))
        print('reference', reference, 'short', short, 'goal', goal, 'complement', extra, 'parts', first, extra - first, 'legal', c(133 * f4(f4(total / FULL) * D('0.9'))) - allowances)
        show('sick', [*full, -away, extra], month(extra))
    sick(D(133), D(77), D(56), D(830))
    sick(D(133), D(133), D(0), D(830))
    twelfth = c(year / 12); show('full time, December', [*full, twelfth], slip([*full, twelfth], FULL, cum=cum))
