#!/usr/bin/env python3
"""Independent recalculation of three tables of lot 5, written for its review (step 5.8).

Peyra's code is neither read nor imported: the rules are the textbooks' (BTS CG, process P5 and P6),
written again here, and the hypotheses are copied by hand from the demonstration's files. What the
script reads is what a student could read: the dossier's teaching base (Système d'information ›
Requêteur SQL › « Télécharger la base ») and the CSV exports of the three screens. Exact decimals.

Usage, the development stack running and the demonstration installed (dossier 1):

    curl -sk -c jar https://localhost:8343/_dev/login-as/prof.martin
    for t in costs/1/distribution costs/1/costs budgets/1/cash budgets/1/supply financial-analysis/functional; do
        curl -sk -b jar -o "$(echo $t | tr / _).csv" "https://localhost:8343/d/1/$t.csv"; done
    curl -sk -b jar -o base.sqlite https://localhost:8343/d/1/sql/database.sqlite
    python3 -I revue_5_8.py <that folder>

1. Full cost (Pilotage › Coûts, « Coûts du premier trimestre 2026 »): the first quarter's charges of
   classes 6 (brouillard included), less the direct accounts (601, 602, and 641 valued by the hourly
   rate), shared on the four centres by the accounts' default ventilations of analytics.yaml - each
   line's shares at the cent, the rest to the largest remainders -, plus the supplementary charges
   (1 000,00 to the administration) and the reallocation of 150,00 of rent from the workshop to the
   pose; the reciprocal services solved as two equations; cost of the unit of work = total ÷ units,
   at the cent; materials at the stock's weighted average cost on 31/03 (first-in lot for MP014,
   the article followed in lots); production cost = materials + 32,00 an hour of direct labour + the
   workshop's units; finished goods' weighted average with the opening stock; cost price = sold at
   that average + the pose's units; result = sales − cost price.
2. Cash budget (Pilotage › Budgets › « Budget 2026 », Trésorerie): sales = quantities × prices of
   budgets.yaml; VAT 20 % on sales, materials, external charges and the investment, each rounded at
   the cent; VAT due paid the next month, a credit carried; sales TTC collected 20/50/30 % (month,
   +1, +2), materials TTC paid 0/70/30 %, each split at the cent with the rest to the largest
   remainder; the materials' monthly purchases (HT) are the supply budget's (step 5.3a, not one of
   the three tables) and read from its export; the other lines are the file's.
3. Functional balance sheet (Pilotage › Analyse financière › Bilan fonctionnel): the trial balance of
   2026 on 31/03 (brouillard included); stable uses = gross fixed assets + the lease's original
   value; own resources = equity, the result (classes 7 − 6) and the unallocated 120000, provisions,
   depreciation of assets and the lease's accumulated theoretical depreciation; stable financial
   debts = loans + the lease's remaining value; operating current assets = stocks, customers, 409 and
   VAT receivables; non-operating = 444; current liabilities by account; cash = 51 and 53 in debit.
   The script also gives the textbook's other reading of 44562 (VAT on fixed assets, non-operating).
"""
import csv
import sqlite3
import sys
from decimal import Decimal as D, ROUND_HALF_UP
from pathlib import Path

FOLDER = Path(sys.argv[1])
FAILURES = []
CENT = D('0.01')


def r2(x):
    return D(x).quantize(CENT, rounding=ROUND_HALF_UP)


def check(label, mine, theirs):
    mine, theirs = r2(mine), r2(theirs)
    status = 'ok' if mine == theirs else 'ÉCART'
    if mine != theirs:
        FAILURES.append(label)
    print('%-70s %14s %14s  %s' % (label, mine, theirs, status))


def export(name):
    rows = list(csv.reader(open(FOLDER / name, encoding='utf-8-sig'), delimiter=';'))
    return rows


def amount(text):
    text = text.replace(' ', '').replace(' ', '').replace(',', '.')
    return D(text) if text else D(0)


def share(total, weights):
    """Splits a sum in cents by weights, the rest to the largest remainders."""
    cents = int(total * 100)
    total_weight = sum(weights.values())
    raw = {k: D(cents) * w / total_weight for k, w in weights.items()}
    floors = {k: int(v) for k, v in raw.items()}
    rest = cents - sum(floors.values())
    for k in sorted(raw, key=lambda k: raw[k] - floors[k], reverse=True)[:rest]:
        floors[k] += 1
    return {k: D(v) / 100 for k, v in floors.items()}


db = sqlite3.connect(FOLDER / 'base.sqlite')

# --- 1. Full cost --------------------------------------------------------------------------------
print('1. Coût complet du premier trimestre 2026')
KEYS = {
    '606100': {'ATELIER': 85, 'ADMINISTRATION': 15}, '606110': {'POSE': 90, 'ADMINISTRATION': 10},
    '613200': {'ATELIER': 80, 'BUREAU_ETUDES': 5, 'ADMINISTRATION': 15}, '624100': {'ATELIER': 100},
    '606300': {'ATELIER': 80, 'ADMINISTRATION': 20}, '606400': {'ADMINISTRATION': 100}, '611000': {'POSE': 100},
    '612200': {'ATELIER': 100}, '615500': {'ATELIER': 70, 'POSE': 30}, '616100': {'ATELIER': 80, 'BUREAU_ETUDES': 5, 'ADMINISTRATION': 15},
    '622600': {'ADMINISTRATION': 100}, '624200': {'POSE': 100}, '625100': {'POSE': 80, 'ADMINISTRATION': 20},
    '626000': {'ADMINISTRATION': 70, 'BUREAU_ETUDES': 30}, '627800': {'ADMINISTRATION': 100}, '633300': {'ADMINISTRATION': 100},
    '644000': {'ADMINISTRATION': 100}, '646000': {'ADMINISTRATION': 100}, '651100': {'BUREAU_ETUDES': 100},
}
CENTRES = ['ADMINISTRATION', 'BUREAU_ETUDES', 'ATELIER', 'POSE']
primary = {c: D(0) for c in CENTRES}
for account, debit, credit in db.execute(
        "SELECT l.compte, l.debit, l.credit FROM ligne_ecriture l JOIN ecriture e ON e.id = l.ecriture_id "
        "WHERE e.date BETWEEN '2026-01-01' AND '2026-03-31' AND l.compte LIKE '6%'"):
    if account[:3] in ('601', '602', '641') or account not in KEYS:
        continue
    net = D(str(debit)) - D(str(credit))
    sign = 1 if net >= 0 else -1
    for centre, part in share(abs(net), KEYS[account]).items():
        primary[centre] += sign * part
primary['ADMINISTRATION'] += D('1000.00')          # supplementary charges
primary['ATELIER'] -= D('150.00')                  # reallocation of rent
primary['POSE'] += D('150.00')
rows = export('costs_1_distribution.csv')
line = next(r for r in rows if r[0].startswith('Total de la répartition primaire'))
for i, centre in enumerate(CENTRES):
    check('Répartition primaire ' + centre, primary[centre], amount(line[2 + i]))
# Reciprocal services: A = a + 10 % B ; B = b + 15 % A.
a, b = primary['ADMINISTRATION'], primary['BUREAU_ETUDES']
admin = (a + D('0.10') * b) / (1 - D('0.10') * D('0.15'))
office = b + D('0.15') * admin
admin, office = r2(admin), r2(office)
atelier = primary['ATELIER'] + r2(D('0.60') * admin) + r2(D('0.70') * office)
pose = primary['POSE'] + (admin - r2(D('0.60') * admin) - r2(D('0.15') * admin)) + (office - r2(D('0.70') * office) - r2(D('0.10') * office))
line = next(r for r in rows if r[0].startswith('Total de la répartition secondaire'))
check('Répartition secondaire ATELIER', atelier, amount(line[4]))
check('Répartition secondaire POSE', pose, amount(line[5]))
uo_atelier, uo_pose = r2(atelier / 2400), r2(pose / 520)
line = next(r for r in rows if r[0].startswith('Coût de l’unité d’œuvre'))
check('Coût de l’heure de MOD (atelier)', uo_atelier, amount(line[4]))
check('Coût de l’heure de pose', uo_pose, amount(line[5]))


def stock_cost(code, first_lot=False):
    """The cost of an article's stock on 31/03: weighted average, or the oldest lot left."""
    moves = db.execute(
        "SELECT m.type, m.quantite, m.valeur FROM mouvement_stock m JOIN article a ON a.id = m.article_id "
        "WHERE a.code = ? AND m.date <= '2026-03-31' ORDER BY m.date, m.id", (code,)).fetchall()
    if first_lot:
        lots = []
        for kind, quantity, value in moves:
            quantity = D(str(quantity))
            if kind == 'entree':
                lots.append([quantity, D(str(value)) / quantity])
            else:
                while quantity > 0:
                    taken = min(quantity, lots[0][0])
                    lots[0][0] -= taken
                    quantity -= taken
                    if lots[0][0] == 0:
                        lots.pop(0)
        return r2(lots[0][1])
    quantity_held, value_held = D(0), D(0)
    for kind, quantity, value in moves:
        quantity = D(str(quantity))
        if kind == 'entree':
            quantity_held += quantity
            value_held += D(str(value))
        else:
            unit = value_held / quantity_held
            quantity_held -= quantity
            value_held -= quantity * unit
    return r2(value_held / quantity_held)


PRODUCTS = {
    'PF001': {'produced': 24, 'sold': 20, 'price': D('1380.00'), 'hours': 9, 'pose': 4, 'opening': (2, D('1504.80')),
              'materials': {'MP004': '12.4', 'MP014': '1.18', 'MP017': '1', 'MP018': '1', 'MP019': '6', 'MP023': '1', 'MP025': '9', 'MP026': '2.5', 'MC001': '0.3', 'MC004': '1.2'}},
    'PF009': {'produced': 3, 'sold': 3, 'price': D('7950.00'), 'hours': 44, 'pose': 12, 'opening': (0, D(0)),
              'materials': {'MP003': '0.62', 'MP002': '0.18', 'MP012': '1', 'MC001': '1.5', 'MC002': '1', 'MC005': '3', 'MC003': '0.5'}},
}
results = {r[0]: r for r in export('costs_1_results.csv') if r[0]}
costs = export('costs_1_costs.csv')
for code, p in PRODUCTS.items():
    materials = sum(r2(D(q) * p['produced'] * stock_cost(m, m == 'MP014')) for m, q in p['materials'].items())
    production = materials + p['hours'] * p['produced'] * D('32.00') + p['hours'] * p['produced'] * uo_atelier
    held, value = p['opening'][0] + p['produced'], p['opening'][1] + production
    average = r2(value / held)
    sold = value if p['sold'] == held else p['sold'] * average
    cost_price = sold + p['pose'] * p['sold'] * uo_pose
    row = next(r for r in costs if r[0] == code and r[1] == 'Coût de production' and r[2] == 'Coût de production')
    check(code + ' coût de production', production, amount(row[5]))
    check(code + ' coût de revient', cost_price, amount(results[code][3]))
    check(code + ' résultat analytique', p['sold'] * p['price'] - cost_price, amount(results[code][4]))

# --- 2. Cash budget ------------------------------------------------------------------------------
print('\n2. Budget de trésorerie 2026')
PF001 = [8, 7, 9, 9, 8, 10, 9, 3, 8, 10, 6, 11]
PF009 = [1, 1, 1, 2, 1, 2, 1, 0, 1, 2, 1, 2]
sales = [q1 * D('1380.00') + q9 * D('7950.00') for q1, q9 in zip(PF001, PF009)]
supply = export('budgets_1_supply.csv')
purchases = [sum(amount(r[2 + m]) for r in supply if r[1].startswith('Achats HT')) for m in range(12)]
external = [D(x) for x in '3400 3400 3400 3400 3400 3400 3400 2600 3400 3400 3400 3400'.split()]
personnel = [D('9800')] * 12
receivables = [D('73242.00'), D('32076.00')] + [D(0)] * 10
payables = [D('23881.56'), D('5174.88')] + [D(0)] * 10
liabilities = [D('22831.97'), 0, 0, 0, D('725.00')] + [D(0)] * 7
loan = [0, 0, 0, D('20000')] + [D(0)] * 8
repayment = [0, 0, 0, 0] + [D('400')] * 8
interest = [D(x) for x in '0 0 0 0 70 68 67 65 64 62 61 59'.split()]
investment_ht = [0, 0, 0, D('24000.00')] + [D(0)] * 8


def vat(x):
    return r2(D(x) * D('0.20'))


collected = [vat(s) for s in sales]
deductible = [vat(p) + vat(e) + vat(i) for p, e, i in zip(purchases, external, investment_ht)]
due, credit, paid_vat = [], D(0), [D(0)]
for m in range(12):
    net = collected[m] - deductible[m] - credit
    due.append(max(net, D(0)))
    credit = max(-net, D(0))
    paid_vat.append(due[-1])


def spread(amounts, percents):
    out = [D(0)] * 14
    for m, x in enumerate(amounts):
        weights = {k: p for k, p in enumerate(percents) if p > 0}
        for k, part in share(x, weights).items():
            out[m + k] += part
    return out


collections = spread([s + c for s, c in zip(sales, collected)], [20, 50, 30])
payments = spread([p + vat(p) for p in purchases], [0, 70, 30])
cash = D('45149.23')
rows = export('budgets_1_cash.csv')
closing = next(r for r in rows if r[0].startswith('Trésorerie en fin de mois'))
vat_row = next(r for r in rows if r[0] == 'TVA à décaisser')
for m in range(12):
    receipts = collections[m] + receivables[m] + loan[m]
    outflows = (payments[m] + payables[m] + liabilities[m] + external[m] + vat(external[m]) + personnel[m]
                + investment_ht[m] + vat(investment_ht[m]) + paid_vat[m] + repayment[m] + interest[m])
    cash = cash + receipts - outflows
    check('TVA décaissée, mois %d' % (m + 1), paid_vat[m], amount(vat_row[1 + m]))
    check('Trésorerie en fin de mois %d' % (m + 1), cash, amount(closing[1 + m]))

# --- 3. Functional balance sheet -----------------------------------------------------------------
print('\n3. Bilan fonctionnel au 31/03/2026')
balance = {}
for account, net in db.execute(
        "SELECT l.compte, SUM(l.debit - l.credit) FROM ligne_ecriture l JOIN ecriture e ON e.id = l.ecriture_id "
        "WHERE e.date BETWEEN '2026-01-01' AND '2026-03-31' GROUP BY l.compte"):
    balance[account] = r2(D(str(net)))


def total(prefixes, sign=1, only=None):
    s = D(0)
    for account, net in balance.items():
        if any(account.startswith(p) for p in prefixes) and (only is None or only(net)):
            s += sign * net
    return s


LEASE, LEASE_DEPRECIATION = D('17500.00'), D('5502.78')
uses = total(['20', '21', '22', '23', '26', '27']) + LEASE
result = -total(['6', '7'])
own = -total(['10', '11', '12', '13', '14', '15']) + result - total(['28', '29', '39', '49', '59']) + LEASE_DEPRECIATION
debts = -total(['16']) + (LEASE - LEASE_DEPRECIATION)
operating_assets = total(['3']) - total(['39']) + total(['409', '41'], only=lambda n: n > 0) + total(['445'], only=lambda n: n > 0) + total(['43'], only=lambda n: n > 0) + total(['486'])
other_assets = total(['444'], only=lambda n: n > 0)
cash_assets = total(['51', '53'], only=lambda n: n > 0)
operating_liabilities = -total(['401', '403', '408', '419', '42', '43', '442', '445', '447'], only=lambda n: n < 0) - total(['487'])
other_liabilities = -total(['404', '405', '455', '457'], only=lambda n: n < 0) - total(['444'], only=lambda n: n < 0)
cash_liabilities = -total(['51'], only=lambda n: n < 0)
rows = {r[0]: r for r in export('financial-analysis_functional.csv') if r[1] == 'Total'}
check('Emplois stables', uses, amount(rows['Emplois stables'][2]))
check('Actif circulant d’exploitation (brut)', operating_assets, amount(rows['Actif circulant d’exploitation'][2]))
check('Actif circulant hors exploitation', other_assets, amount(rows['Actif circulant hors exploitation'][2]))
check('Trésorerie active', cash_assets, amount(rows['Trésorerie active'][2]))
check('Ressources propres', own, amount(rows['Ressources propres'][2]))
check('Dettes financières stables', debts, amount(rows['Dettes financières stables'][2]))
check('Passif circulant d’exploitation', operating_liabilities, amount(rows['Passif circulant d’exploitation'][2]))
check('Passif circulant hors exploitation', other_liabilities, amount(rows['Passif circulant hors exploitation'][2]))
frng = own + debts - uses
bfre = operating_assets - operating_liabilities
bfrhe = other_assets - other_liabilities
print('FRNG %s, BFRE %s, BFRHE %s, TN %s ; FRNG − BFR − TN = %s' % (frng, bfre, bfrhe, cash_assets - cash_liabilities, frng - bfre - bfrhe - (cash_assets - cash_liabilities)))
vat_on_assets = total(['44562'], only=lambda n: n > 0)
print('Lecture des manuels (44562, TVA sur immobilisations, hors exploitation) : BFRE %s, BFRHE %s' % (bfre - vat_on_assets, bfrhe + vat_on_assets))

print('\n%d écart(s)' % len(FAILURES) + ('' if not FAILURES else ' : ' + ', '.join(FAILURES)))
sys.exit(1 if FAILURES else 0)
