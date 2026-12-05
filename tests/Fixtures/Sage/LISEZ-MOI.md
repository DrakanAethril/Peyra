# Exports Sage d'exemple (lot 8)

Recopiés à l'étape 8.1 depuis `design/validated/plan/donnees/sage/` (dossier de conception, hors du
dépôt), dont le `LISEZ-MOI.md` dit d'où viennent ces fichiers, ce qu'ils imitent et ce qui n'a pas pu
être vérifié. **Aucun n'est sorti d'un vrai Sage** : ce sont des imitations écrites d'après la norme
du FEC (article A47 A-1 du LPF) pour la mission d'avril du dossier de démonstration. L'étape 8.9 les
remplace par la sortie d'un générateur rejouable.

| Fichier | Imite | Ce que la lecture (8.1) en tire |
|---|---|---|
| `sage100-vasseur-avril-juste.txt` | Sage 100 : tabulation, Windows-1252, CRLF, comptes à 8 chiffres, journaux `RAN` et `AC` | 8 écritures, 88 lignes, toutes équilibrées |
| `sage100-vasseur-avril-erreurs.txt` | idem, avec les erreurs typiques d'un étudiant | 9 écritures, DEL-2026-0016 non équilibrée |
| `sage50-vasseur-avril-juste.txt` | Sage 50 : « \| », UTF-8 avec BOM, CRLF, comptes à 6 chiffres | 6 écritures |
| `sage100-vasseur-exercice-2025.txt` | Sage 100, les écritures datées de 2025 | 6 écritures, du 01/01/2025 au 08/04/2025 (refusé par la règle de 8.2) |
| `sage100-vasseur-balance-avril.csv` | une balance exportée en tableur | refusé comme balance |

Le `.gitattributes` de ce dossier garde leurs octets intacts.
