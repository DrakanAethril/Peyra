#!/usr/bin/env python3
"""Recalcul indépendant du temps d'une épreuve, écrit pour la revue du mode épreuve (étape 6.5b).

Ni ExamClock, ni ExamPresence, ni aucun fichier du dépôt ne sont lus : les règles sont celles du lot 6
(§ 6.1b et § 6.1d), récrites ici d'une autre façon. ExamClock ajoute à l'échéance la part de chaque
suspension ; ce script compte au contraire un **crédit de secondes** que seul le temps qui court consomme :
l'échéance est le premier instant où le temps couru depuis le départ atteint le temps accordé.

- temps accordé = durée + majoration arrondie à la minute supérieure (durée × pourcentage ÷ 100) +
  prolongations ;
- le temps court du départ à l'échéance, sauf pendant une suspension (une suspension ouverte court jusqu'à
  « maintenant ») ;
- état : en attente sans départ ; terminé si rendu ou si maintenant ≥ échéance ; suspendu si une suspension
  ouverte tient le candidat ; en cours sinon ; une écriture du candidat passe jusqu'à 5 s après l'échéance ;
- reprise : silence couru (hors suspensions) de plus de 90 s depuis la dernière relecture ou le départ,
  rendu arrondi à la minute supérieure.

Deux parties : les cas de ExamClockTest et ExamPresenceTest (recopiés à la main, T = 1 000 000), puis
l'épreuve blanche E42 de la démonstration (fixtures/demo/exams.yaml, relu à la main : départ trois heures
avant l'installation, 120 min, Camille Dufour + 33 %, Nathan Mercier muet de la 45e à la 51e minute et
5 min rendues, Léa Boyer rend à la 100e minute ; pages relues toutes les 80 s).

Lancer : python3 -I tests/Service/Exam/reference/revue_6_5.py
Il s'arrête sur la première différence ; sinon il imprime les échéances de la démonstration.
"""

T = 1_000_000
GRACE = 5
SILENCE = 90


def granted(duration, percent, extensions=0):
    extra = -(-duration * percent // 100)  # arrondi à l'entier supérieur
    return duration + extra + extensions


def running_between(a, b, suspensions):
    """Secondes où le temps court entre a et b (suspensions fusionnées)."""
    held = []
    for start, end in suspensions:
        s, e = max(start, a), min(b if end is None else end, b)
        if e > s:
            held.append((s, e))
    held.sort()
    total, reached = 0, a
    for s, e in held:
        s = max(s, reached)
        if e > s:
            total += e - s
            reached = e
    return b - a - total


def deadline_of(start, credit, suspensions, now):
    """Premier instant où le temps couru depuis le départ atteint le crédit (une suspension ouverte court
    jusqu'à maintenant)."""
    closed = [(s, now if e is None else e) for s, e in suspensions]
    bounds = sorted({start} | {max(s, start) for s, _ in closed} | {max(e, start) for _, e in closed})
    used, t = 0, start
    for b in bounds[1:] + [None]:
        if b is None:
            return t + (credit - used)
        ran = running_between(t, b, closed)
        if used + ran >= credit:
            # le crédit s'épuise dans ce segment : il y court sans interruption après la dernière suspension
            lo, hi = t, b
            while hi - lo > 1:
                mid = (lo + hi) // 2
                if used + running_between(t, mid, closed) >= credit:
                    hi = mid
                else:
                    lo = mid
            return hi if used + running_between(t, lo, closed) < credit else lo
        used += ran
        t = b
    raise AssertionError


def clock(start, duration, percent, extensions, suspensions, submitted, now):
    g = granted(duration, percent, extensions)
    if start is None:
        return {'state': 'waiting', 'granted': g, 'deadline': None}
    deadline = deadline_of(start, g * 60, suspensions, now)
    if submitted is not None:
        return {'state': 'finished', 'granted': g, 'deadline': deadline, 'ended': submitted, 'write': False, 'left': 0}
    if now >= deadline:
        return {'state': 'finished', 'granted': g, 'deadline': deadline, 'ended': deadline, 'write': now < deadline + GRACE, 'left': 0}
    held = any(e is None and max(s, start) <= now for s, e in suspensions)
    return {'state': 'suspended' if held else 'running', 'granted': g, 'deadline': deadline, 'ended': None, 'write': not held, 'left': deadline - now}


def resumption(last_seen, start, under_way, suspensions, now):
    if last_seen is None or start is None or not under_way:
        return None
    lost = running_between(max(last_seen, start), now, suspensions)
    return None if lost <= SILENCE else (lost, -(-lost // 60))


def check(label, got, expected):
    if got != expected:
        raise SystemExit(f'DIFFÉRENCE {label} : {got!r} au lieu de {expected!r}')


# 1. Les cas des tests (valeurs recopiées des tests, recalculées ici).
check('120 à 33 %', granted(120, 33), 160)
check('30 à 33 %', granted(30, 33), 40)
check('45 à 10 %', granted(45, 10), 50)
check('60 à 25 %', granted(60, 25), 75)
check('120 + 33 % + 5', granted(120, 33, 5), 165)
c = clock(T, 120, 0, 0, [], None, T + 4_680)
check('2 h sans majoration', (c['state'], c['deadline'], c['left']), ('running', T + 7_200, 2_520))
check('+ 33 % à 16 h 00', clock(T, 120, 33, 0, [], None, T + 7_200)['state'], 'running')
check('+ 33 % à 16 h 40', clock(T, 120, 33, 0, [], None, T + 9_600)['ended'], T + 9_600)
check('prolongation 5 min', clock(T, 120, 0, 5, [], None, T + 7_200)['left'], 300)
check('suspension de 10 min', clock(T, 120, 0, 0, [(T + 1_800, T + 2_400)], None, T + 3_000)['deadline'], T + 7_800)
check('suspension avant un départ', clock(T, 120, 0, 0, [(T - 600, T + 600)], None, T + 1_200)['deadline'], T + 7_800)
check('suspension finie avant', clock(T, 120, 0, 0, [(T - 1_200, T - 600)], None, T + 60)['deadline'], T + 7_200)
c = clock(T, 30, 0, 0, [(T + 2_700, None)], None, T + 3_000)
check('suspension après la fin', (c['state'], c['deadline']), ('finished', T + 1_800))
c1, c2 = clock(T, 120, 0, 0, [(T + 3_600, None)], None, T + 3_900), clock(T, 120, 0, 0, [(T + 3_600, None)], None, T + 5_400)
check('suspension ouverte', (c1['state'], c1['left'], c2['left'], c2['deadline'], c2['write']), ('suspended', 3_600, 3_600, T + 9_000, False))
check('reprise à 15 h 40', clock(T, 120, 0, 0, [(T + 3_600, T + 6_000)], None, T + 6_060)['deadline'], T + 9_600)
c = clock(T, 120, 0, 0, [], T + 6_420, T + 6_500)
check('rendu à 15 h 47', (c['state'], c['ended'], c['deadline']), ('finished', T + 6_420, T + 7_200))
check('marge 4 s', clock(T, 120, 0, 0, [], None, T + 7_204)['write'], True)
check('marge 5 s', clock(T, 120, 0, 0, [], None, T + 7_205)['write'], False)
check('reprise 6 min', resumption(T + 300, T, True, [], T + 660), (360, 6))
check('reprise 6 min 01', resumption(T + 300, T, True, [], T + 661), (361, 7))
check('90 s pile', resumption(T + 300, T, True, [], T + 390), None)
check('page d’attente', resumption(T - 600, T, True, [], T + 240), (240, 4))
check('suspension dans le silence', resumption(T + 300, T, True, [(T + 420, T + 600)], T + 720), (240, 4))
check('suspension ouverte dans le silence', resumption(T + 300, T, True, [(T + 360, None)], T + 900), None)
check('suspensions qui se chevauchent', running_between(T, T + 600, [(T + 120, T + 300), (T + 240, T + 360)]), 360)

# 2. L'épreuve blanche E42 de la démonstration, en minutes depuis le départ (installation à + 180).
NOW = 180 * 60
candidates = {
    'Léa Boyer': (0, 0, 100 * 60),
    'Camille Dufour': (33, 0, None),
    'Yasmine Haddad': (0, 0, None),
    'Sacha Lambert': (0, 0, None),
    'Nathan Mercier': (0, 5, None),
    'Louis Perret': (0, 0, None),
}
expected = {'Léa Boyer': 100, 'Camille Dufour': 160, 'Yasmine Haddad': 120, 'Sacha Lambert': 120, 'Nathan Mercier': 125, 'Louis Perret': 120}
for name, (percent, ext, submitted) in candidates.items():
    c = clock(0, 120, percent, ext, [], submitted, NOW)
    check(name, (c['state'], c['ended'] // 60), ('finished', expected[name]))
    print(f'{name:16} accordé {c["granted"]:3} min, fin à + {c["ended"] // 60} min ({"rendu" if submitted else "temps écoulé"})')
# Nathan : dernière relecture à la 45e minute, la suivante à la 51e, prolongation à la 52e.
r = resumption(45 * 60, 0, True, [], 51 * 60)
check('reprise de Nathan', r, (360, 6))
print(f'Nathan Mercier   revu après {r[1]} min (360 s), 5 min rendues à la 52e : fin à + 125 min')
print('Tous les cas concordent.')
