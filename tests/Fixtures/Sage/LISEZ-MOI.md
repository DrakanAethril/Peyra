# Exports Sage d'exemple (lot 8)

Des imitations de ce que Sage exporte quand un étudiant a joué la mission d'avril du dossier de
démonstration (« Avril, de la pièce à l'écriture », `fixtures/demo/mission.yaml`) dans un dossier
Sage préparé depuis Peyra. **Aucun n'est sorti d'un vrai Sage** : `design/validated/plan/donnees/sage/LISEZ-MOI.md`
(dossier de conception, hors du dépôt) dit ce qu'elles imitent, d'après quelles sources, et ce qui
n'a pas pu être vérifié.

Depuis l'étape 8.9, les FEC sont écrits par **`generer.py`** (Python sans dépendance) :

```console
python3 -I tests/Fixtures/Sage/generer.py           # réécrit les fichiers
python3 -I tests/Fixtures/Sage/generer.py --check   # la CI : échoue si un fichier diffère
```

Il part de `source/peyra-vasseur-modele-2026.txt`, le FEC de l'exercice 2026 du modèle « Vasseur,
à-nouveaux 2026 » tel que Peyra l'exporte (Clôture › FEC) : 239 écritures, 729 lignes, à-nouveaux,
premier trimestre et paie compris. `SageDemoFilesTest` vérifie que ce fichier reste l'export du modèle
installé (si la démonstration change, réexporter le FEC du modèle ici puis relancer le générateur) et
que les écritures justes d'avril sont le corrigé qu'enregistre `DemoMission`.

| Fichier | Imite | Contenu |
|---|---|---|
| `sage100-vasseur-avril-juste.txt` | Sage 100 : tabulation, Windows-1252, CRLF, comptes à 8 chiffres, journaux `RAN` et `AC` | le modèle puis les cinq factures d'avril justes : 244 écritures |
| `sage100-vasseur-avril-erreurs.txt` | idem | le modèle puis avril avec les erreurs typiques : F26-0118 sur `60700000`, FT-2604-31022 saisie deux fois, Miroiterie à 10 %, scierie sur un tiers créé `SCIEHF`, DEL-2026-0016 non équilibrée : 245 écritures |
| `sage100-vasseur-avril-moitie.txt` | idem | le modèle puis les deux premières factures : 241 écritures |
| `sage50-vasseur-avril-juste.txt` | Sage 50 : « \| », UTF-8 avec BOM, CRLF, comptes à 6 chiffres, journaux `AN` et `AC` | comme le premier |
| `sage100-vasseur-exercice-2025.txt` | Sage 100 | le premier, daté de 2025 (refusé par la règle de 8.2) |
| `sage100-vasseur-balance-avril.csv` | une balance exportée en tableur, écrite à la main (8.1) | refusée comme balance |

Le `.gitattributes` de ce dossier garde leurs octets intacts.
