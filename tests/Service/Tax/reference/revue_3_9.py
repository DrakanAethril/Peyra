#!/usr/bin/env python3
"""Independent recalculation of three results of lot 3, written for its review (step 3.9).

Peyra's code is neither read nor imported: the rules are the textbooks' (BTS CG, processes P2 and P3),
written again here, and the hypotheses are copied by hand from the demonstration's files
(fixtures/demo/fixed_assets.yaml, inventory.yaml). What the script reads is what a student could read:
the FEC of a dossier (Immobilisations et clôture › Clôture › FEC, « Télécharger »).

Usage, the development stack running and app:dev:dossiers run (the second-year class holds the year's
template, « Vasseur, exercice 2026 », and its first student played the inventory and the tax):

    curl -sk -c jar https://localhost:8143/_dev/login-as/prof.martin
    curl -sk -b jar -o fec.txt https://localhost:8143/d/<dossier>/closing/fec/download
    python3 -I revue_3_9.py fec.txt

1. The CA3 of October 2026: per sale of the month, its base (classes 70, credit less debit) and its
   VAT (445710) give its rate; the reverse-charged services (445200 due) go to the normal rate's line
   with the sales; the deductible VAT is 445660 (goods and services) and 445620 (fixed assets) debited
   outside the liquidation entry (pièce TVA-2026-10); each line rounded once to the euro (art. 1724 of
   the CGI: half up), then 16 = the lines with tax, 23 = 19 + 20, 28 = 16 - 23 (no credit carried in
   from September).
2. The dotations of 2026 and one inventory work: the plan built annuity by annuity, linear on 30/360
   days from the putting into service, each annuity rounded to the cent and the last one the remainder
   (I02 and I04 end in 2026); the machining centre I13 by components (74 500,00 over 10 years and
   12 000,00 over 5 years from 01/04/2026); the van I07 up to its sale on 30/06/2026; the dust extractor
   I14 from 20/11/2026; I05's fiscal declining plan (rate x 1,75, linear once higher) beside the linear
   one gives the dérogatoire's reprise. Then the prepaid insurance: 14 280,00 from 01/10/2026 to 30/09/2027, 9 months ahead.
3. The corporate tax of 2026: the accounting result before tax read from the FEC after the inventory
   (classes 7 less 6, the tax 695 excluded), no deduction or reintegration (the 2058-A holds none in the
   demonstration), rounded down to the euro; 15 % up to 42 500 (an SME whose capital is paid up and held
   by natural persons), 25 % above; the tax rounded to the euro.
"""
import sys
from collections import defaultdict
from datetime import date
from decimal import Decimal as D, ROUND_HALF_UP, ROUND_FLOOR


def euro(x):
    return int(D(x).quantize(D('1'), ROUND_HALF_UP))


def cents(x):
    return D(x).quantize(D('0.01'), ROUND_HALF_UP)


def read_fec(path):
    rows = []
    with open(path, encoding='utf-8-sig') as f:
        head = f.readline().rstrip('\r\n')
        sep = '\t' if '\t' in head else '|'
        names = head.split(sep)
        for line in f:
            cells = line.rstrip('\r\n').split(sep)
            row = dict(zip(names, cells))
            for k in ('Debit', 'Credit'):
                row[k] = D(row[k].replace(',', '.') or '0')
            row['date'] = date(int(row['EcritureDate'][:4]), int(row['EcritureDate'][4:6]), int(row['EcritureDate'][6:8]))
            rows.append(row)
    return rows


def entries(rows):
    by = defaultdict(list)
    for r in rows:
        by[(r['JournalCode'], r['EcritureNum'])].append(r)
    return by


def ca3_october(rows):
    start, end = date(2026, 10, 1), date(2026, 10, 31)
    lines = defaultdict(lambda: [D(0), D(0)])  # line -> [base, tax]
    deductible = {'19': D(0), '20': D(0)}
    for (journal, number), lines_ in entries(rows).items():
        if not (start <= lines_[0]['date'] <= end) or lines_[0]['PieceRef'] == 'TVA-2026-10':
            continue
        base = sum((l['Credit'] - l['Debit'] for l in lines_ if l['CompteNum'].startswith('70')), D(0))
        tax = sum((l['Credit'] - l['Debit'] for l in lines_ if l['CompteNum'].startswith('44571')), D(0))
        if base:
            rate = (tax * 100 / base).quantize(D('0.1'), ROUND_HALF_UP) if tax else D(0)
            line = {D('20.0'): '08', D('10.0'): '9B', D('5.5'): '09'}.get(rate, 'exonéré')
            lines[line][0] += base
            lines[line][1] += tax
        reverse = sum((l['Credit'] - l['Debit'] for l in lines_ if l['CompteNum'].startswith('4452')), D(0))
        if reverse:
            charged = sum((l['Debit'] for l in lines_ if l['CompteNum'][0] in '26'), D(0))
            lines['08'][0] += charged
            lines['08'][1] += reverse
        deductible['20'] += sum((l['Debit'] - l['Credit'] for l in lines_ if l['CompteNum'].startswith('44566')), D(0))
        deductible['19'] += sum((l['Debit'] - l['Credit'] for l in lines_ if l['CompteNum'].startswith('44562')), D(0))
    gross = sum(euro(t) for line, (b, t) in lines.items() if line != 'exonéré')
    ded = euro(deductible['19']) + euro(deductible['20'])
    print('1. CA3 d’octobre 2026')
    for line in sorted(lines):
        print('   ligne %-7s base %10d  taxe %8d' % (line, euro(lines[line][0]), euro(lines[line][1])))
    print('   16 TVA brute %d · 19 %d · 20 %d · 23 déductible %d · 28 nette due %d' % (gross, euro(deductible['19']), euro(deductible['20']), ded, gross - ded))
    return gross, ded, gross - ded


def days360(a, b):
    """From a to b inclusive, months of 30 days (the last day of a month counts as its 30th)."""
    def day(d):
        nxt = date.fromordinal(d.toordinal() + 1)
        return 30 if nxt.month != d.month else min(d.day, 30)
    return (b.year - a.year) * 360 + (b.month - a.month) * 30 + (day(b) - min(a.day, 30)) + 1


def linear_plan(cost, years, start, until=None):
    """The textbook plan: one annuity per calendar year, prorated on 30/360 days the first year, each
    rounded to the cent, the last one the remainder (net book value brought to zero)."""
    cost, plan, done = D(cost), {}, D(0)
    end = date(start.year + years, start.month, start.day)
    end = date.fromordinal(end.toordinal() - 1)
    for year in range(start.year, end.year + 1):
        first, last = max(start, date(year, 1, 1)), min(end, date(year, 12, 31))
        if until is not None and first > until:
            break
        stop = last if until is None else min(last, until)
        annuity = cost - done if stop == end else cents(cost * days360(first, stop) / (360 * years))
        plan[year] = annuity
        done += annuity
    return plan


def declining_plan(cost, years, start):
    """The fiscal declining plan (art. 39 A of the CGI): rate = linear rate x 1.75 for 5 or 6 years,
    from the first day of the month of acquisition, months prorated the first year; linear on the
    remaining duration once that rate is higher; the last annuity the remainder."""
    cost, rate = D(cost), D(1) / years * D('1.75')
    first = date(start.year, start.month, 1)
    months_left = years * 12
    plan, net, switched = {}, cost, False
    year = first.year
    while months_left > 0:
        months = 12 - first.month + 1 if year == first.year else min(12, months_left)
        if not switched and D(12) / months_left > rate:
            switched = True
        if months >= months_left:
            annuity = net
        elif switched:
            annuity = cents(net * months / months_left)
        else:
            annuity = cents(net * rate * months / 12)
        plan[year] = annuity
        net -= annuity
        months_left -= months
        year += 1
    return plan


def dotations_2026(rows):
    print('2. Dotations 2026 (plan linéaire annuité par annuité, 30/360) et un travail d’inventaire')
    assets = {
        # code: (cost, years, in service) - fixtures/demo/fixed_assets.yaml, copied by hand
        'I02': ('6800.00', 3, date(2023, 3, 1)),
        'I03': ('42000.00', 10, date(2019, 6, 1)),
        'I04': ('18500.00', 8, date(2018, 4, 1)),
        'I05': ('12400.00', 5, date(2021, 9, 15)),
        'I06': ('26000.00', 7, date(2024, 10, 1)),
        'I08': ('34000.00', 5, date(2023, 7, 1)),
        'I09': ('4200.00', 3, date(2024, 1, 15)),
        'I10': ('5600.00', 10, date(2020, 1, 1)),
        'I11': ('9800.00', 10, date(2014, 5, 12)),
        'I13a': ('74500.00', 10, date(2026, 4, 1)),
        'I13b': ('12000.00', 5, date(2026, 4, 1)),
        'I14': ('6000.00', 8, date(2026, 11, 20)),
    }
    total = D(0)
    for code, (cost, years, start) in assets.items():
        annual = linear_plan(cost, years, start).get(2026, D(0))
        total += annual
        print('   %-4s %10s' % (code, annual))
    i07 = linear_plan('21500.00', 5, date(2022, 2, 1), until=date(2026, 6, 30)).get(2026, D(0))
    print('   I07  %10s (jusqu’à la cession du 30/06, passée avec elle)' % i07)
    total += i07
    fiscal = declining_plan('12400.00', 5, date(2021, 9, 15))
    reprise = linear_plan('12400.00', 5, date(2021, 9, 15))[2026] - fiscal[2026]
    print('   total des dotations 2026 : %s ; I05 dégressif fiscal %s → reprise du dérogatoire %s'
          % (total, ' / '.join('%d %s' % kv for kv in fiscal.items()), reprise))
    booked = sum((r['Debit'] - r['Credit'] for r in rows if r['CompteNum'].startswith('6811') and r['date'].year == 2026), D(0))
    booked_reprise = sum((r['Credit'] - r['Debit'] for r in rows if r['CompteNum'].startswith('7872') and r['date'].year == 2026), D(0))
    print('   passé en comptabilité : 6811 %s ; 7872 %s' % (booked, booked_reprise))
    cca = cents(D('14280.00') * days360(date(2027, 1, 1), date(2027, 9, 30)) / days360(date(2026, 10, 1), date(2027, 9, 30)))
    booked_cca = sum((r['Debit'] - r['Credit'] for r in rows if r['CompteNum'].startswith('486') and r['PieceRef'].startswith('INV-REG')), D(0))
    print('   charge constatée d’avance, assurance 14 280,00 du 01/10/2026 au 30/09/2027 : %s (270 jours sur 360 en 2027) ; passée : %s' % (cca, booked_cca))
    return total, reprise, cca


def corporate_tax(rows):
    product = sum((r['Credit'] - r['Debit'] for r in rows if r['CompteNum'][0] == '7' and r['date'].year == 2026), D(0))
    charge = sum((r['Debit'] - r['Credit'] for r in rows if r['CompteNum'][0] == '6' and not r['CompteNum'].startswith('695') and r['date'].year == 2026), D(0))
    before = product - charge
    taxable = int(before.quantize(D('1'), ROUND_FLOOR))
    low = min(taxable, 42500)
    tax = euro(D(low) * D('0.15') + D(max(taxable - 42500, 0)) * D('0.25'))
    print('3. Impôt sur les sociétés 2026')
    print('   résultat comptable avant impôt %s → résultat fiscal %d ; IS = 15 %% × %d + 25 %% × %d = %d' % (before, taxable, low, max(taxable - 42500, 0), tax))
    booked = sum((r['Debit'] - r['Credit'] for r in rows if r['CompteNum'].startswith('695') and r['date'].year == 2026), D(0))
    print('   IS passé en comptabilité (695) : %s' % booked)
    return taxable, tax, booked


if __name__ == '__main__':
    fec = read_fec(sys.argv[1])
    ca3_october(fec)
    dotations_2026(fec)
    corporate_tax(fec)
