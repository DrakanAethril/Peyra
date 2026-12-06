#!/usr/bin/env python3
"""Writes the imitated Sage exports of the mission « Avril » (lot 8, step 8.9), replayably.

The input is the FEC of the demonstration's template as Peyra exports it (Clôture › FEC, exercise
2026 of « Vasseur, à-nouveaux 2026 »), kept in source/peyra-vasseur-modele-2026.txt: the dossier
the students start from, opening balance, first quarter and payroll of 2026 included. A dossier Sage
prepared from that FEC (conception § 15) exports it back with the student's entries of April after
it; this script writes that export in the two dialects lot 8 imitates:

- Sage 100 Comptabilité: tabulation, Windows-1252, CRLF, accounts on 8 digits (601400 → 60140000),
  the à-nouveaux in journal RAN and the purchases in AC;
- Sage 50: « | », UTF-8 with a BOM, CRLF, accounts on 6 digits, journals AN and AC.

In both, EcritureNum numbers the entries from 1 over the whole file, PieceDate is the entry's date,
the lettering is not exported, ValidDate is Peyra's (the student's entries: the mission's date,
10/04/2026). The entries of April (design/validated/plan/donnees/sage/LISEZ-MOI.md) come in three
plays: right, with a student's typical errors, and half done (the first two invoices of five). The
right one is the answer key DemoMission records, which SageDemoFilesTest checks.

    python3 -I tests/Fixtures/Sage/generer.py           # writes the files beside this script
    python3 -I tests/Fixtures/Sage/generer.py --check   # exit 1 when a file differs (CI)

No dependency outside the standard library. The balance (sage100-vasseur-balance-avril.csv) is
written by hand: it is not a FEC.
"""

import pathlib
import sys

HERE = pathlib.Path(__file__).resolve().parent
SOURCE = HERE / 'source' / 'peyra-vasseur-modele-2026.txt'

COLUMNS = [
    'JournalCode', 'JournalLib', 'EcritureNum', 'EcritureDate', 'CompteNum', 'CompteLib',
    'CompAuxNum', 'CompAuxLib', 'PieceRef', 'PieceDate', 'EcritureLib', 'Debit', 'Credit',
    'EcritureLet', 'DateLet', 'ValidDate', 'Montantdevise', 'Idevise',
]

# The day the student's entries are validated in Sage: the mission's date (fixtures/demo/mission.yaml).
APRIL_VALID = '20260410'

# Labels of the accounts the student uses that the template's FEC does not carry (PCG 2026).
LABELS = {'607000': 'Achats de marchandises'}

# The five purchases of April (fixtures/demo/mission.yaml), as the answer key posts them:
# pièce, day, auxiliary code of the supplier, charge account, amount excluding tax, VAT, in cents.
RIGHT = [
    ('F26-0118', '20260401', '401FAUR', '601400', 62800, 12560),
    ('FT-2604-31022', '20260402', '401TELE', '626000', 9800, 1960),
    ('FM-2026-0158', '20260403', '401MIRO', '601300', 80010, 16002),
    ('FA-2604-0131', '20260406', '401SCIE', '601000', 256500, 51300),
    ('DEL-2026-0016', '20260408', '401DELO', '622600', 240000, 48000),
]


def read_source():
    """The template's FEC: its entries, each a list of rows (dict by zone), in the file's order."""
    text = SOURCE.read_bytes().decode('utf-8-sig')
    lines = [line for line in text.split('\r\n') if line != '']
    if lines[0].split('\t') != COLUMNS:
        raise SystemExit('source: the header is not the FEC\'s eighteen zones')
    entries = []
    key = None
    for line in lines[1:]:
        zones = line.split('\t')
        if len(zones) != len(COLUMNS):
            raise SystemExit('source: a line has %d zones' % len(zones))
        row = dict(zip(COLUMNS, zones))
        if (row['JournalCode'], row['EcritureNum']) != key:
            key = (row['JournalCode'], row['EcritureNum'])
            entries.append([])
        entries[-1].append(row)
    return entries


def amount(cents):
    return '%d,%02d' % divmod(cents, 100)


def row(journal, day, account, label, aux, aux_label, piece, entry_label, debit, credit):
    return {
        'JournalCode': journal, 'JournalLib': 'Achats', 'EcritureNum': '', 'EcritureDate': day,
        'CompteNum': account, 'CompteLib': label, 'CompAuxNum': aux, 'CompAuxLib': aux_label,
        'PieceRef': piece, 'PieceDate': day, 'EcritureLib': entry_label,
        'Debit': amount(debit), 'Credit': amount(credit), 'EcritureLet': '', 'DateLet': '',
        'ValidDate': APRIL_VALID, 'Montantdevise': '', 'Idevise': '',
    }


class Dossier:
    """What the template's FEC tells of accounts and suppliers: labels and names."""

    def __init__(self, entries):
        self.labels = dict(LABELS)
        self.names = {}
        for entry in entries:
            for line in entry:
                self.labels[line['CompteNum']] = line['CompteLib']
                if line['CompAuxNum'] != '':
                    self.names[line['CompAuxNum']] = line['CompAuxLib']

    def purchase(self, piece, day, aux, account, ht, vat, name=None, credit=None):
        """A purchase invoice in ACH: the charge, the deductible VAT, the supplier for the total."""
        name = self.names[aux] if name is None else name
        label = '%s %s' % (name, piece)
        return [
            row('ACH', day, account, self.labels[account], '', '', piece, label, ht, 0),
            row('ACH', day, '445660', self.labels['445660'], '', '', piece, label, vat, 0),
            row('ACH', day, '401000', self.labels['401000'], aux, name, piece, label, 0, ht + vat if credit is None else credit),
        ]


def plays(dossier):
    """The entries of April in each play: right, with typical errors, half done."""
    right = [dossier.purchase(*purchase) for purchase in RIGHT]
    faure, telecom, glass, sawmill, delorme = RIGHT
    errors = [
        # F26-0118 on 607000: the wrong account the proposal carried (error slipped into the pièce).
        dossier.purchase(faure[0], faure[1], faure[2], '607000', faure[4], faure[5]),
        # FT-2604-31022 arrived twice: entered twice.
        dossier.purchase(*telecom),
        dossier.purchase(*telecom),
        # The Miroiterie's VAT read at 10 %.
        dossier.purchase(glass[0], glass[1], glass[2], glass[3], glass[4], 8001),
        # The sawmill on a supplier the student created in Sage.
        dossier.purchase(sawmill[0], sawmill[1], 'SCIEHF', sawmill[3], sawmill[4], sawmill[5], name='Scierie Haut Forez'),
        # Unbalanced: 2 880,00 debited, 2 800,00 credited (Sage 100 checks the balance per journal).
        dossier.purchase(*delorme, credit=280000),
    ]
    return {'juste': right, 'erreurs': errors, 'moitie': right[:2]}


def sage100(entries, year='2026'):
    rows = []
    for number, entry in enumerate(entries, start=1):
        for line in entry:
            line = dict(line)
            journal = {'AN': ('RAN', 'Reports à nouveau'), 'ACH': ('AC', 'Achats')}.get(line['JournalCode'])
            if journal is not None:
                line['JournalCode'], line['JournalLib'] = journal
            line['EcritureNum'] = str(number)
            line['CompteNum'] = line['CompteNum'].ljust(8, '0')
            line['PieceDate'] = line['EcritureDate']
            line['EcritureLet'] = line['DateLet'] = ''
            for zone in ('EcritureDate', 'PieceDate', 'ValidDate'):
                if line[zone] != '':
                    line[zone] = year + line[zone][4:]
            rows.append('\t'.join(line[zone] for zone in COLUMNS))
    return ('\r\n'.join(['\t'.join(COLUMNS)] + rows) + '\r\n').encode('cp1252')


def sage50(entries):
    rows = []
    for number, entry in enumerate(entries, start=1):
        for line in entry:
            line = dict(line)
            if line['JournalCode'] == 'ACH':
                line['JournalCode'] = 'AC'
            line['EcritureNum'] = str(number)
            line['PieceDate'] = line['EcritureDate']
            line['EcritureLet'] = line['DateLet'] = ''
            values = [line[zone] for zone in COLUMNS]
            if any('|' in value for value in values):
                raise SystemExit('a zone holds « | »: Sage 50\'s separator')
            rows.append('|'.join(values))
    return '﻿'.encode('utf-8') + ('\r\n'.join(['|'.join(COLUMNS)] + rows) + '\r\n').encode('utf-8')


def files():
    start = read_source()
    april = plays(Dossier(start))
    return {
        'sage100-vasseur-avril-juste.txt': sage100(start + april['juste']),
        'sage100-vasseur-avril-erreurs.txt': sage100(start + april['erreurs']),
        'sage100-vasseur-avril-moitie.txt': sage100(start + april['moitie']),
        'sage50-vasseur-avril-juste.txt': sage50(start + april['juste']),
        # The same export dated a year earlier: another exercise than the dossier's.
        'sage100-vasseur-exercice-2025.txt': sage100(start + april['juste'], year='2025'),
    }


def main(arguments):
    check = arguments == ['--check']
    if arguments not in ([], ['--check']):
        raise SystemExit('usage: generer.py [--check]')
    stale = []
    for name, content in files().items():
        path = HERE / name
        if check:
            if not path.exists() or path.read_bytes() != content:
                stale.append(name)
        else:
            path.write_bytes(content)
    if stale:
        print('Exports Sage à régénérer (python3 -I tests/Fixtures/Sage/generer.py) : ' + ', '.join(stale))
        return 1
    return 0


if __name__ == '__main__':
    sys.exit(main(sys.argv[1:]))
