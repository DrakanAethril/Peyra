# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## What this repository is

**Peyra** — a teaching ERP (« PGI pédagogique ») for the BTS Comptabilité et gestion (BTS CG).
The student side has the codes of a professional package (Sage, Cegid, Odoo, Pennylane): a dossier,
journals, keyboard entry, documents, bank reconciliation, declarations. The teacher side does what
none of them does: distribute a dossier to a class, generate the documents, follow the class live,
correct by comparison with an answer key, track the référentiel's activities, prefill the passeport
professionnel. The reference is the BTS CG référentiel, processes P1 to P7.

**Status: under construction**, lot by lot, by autonomous agents following
`design/validated/plan/` (start with its `README.md`, then `ETAT.md` for the step in hand). Deployed
for Institution Beaupeyrat, which will use it — the application is not theirs (see Licensing).

**The conception lives in `design/validated/`**, which is gitignored and never committed:

- `pgi-pedagogique.md` — the design, in French. Its dated decisions are the user's and are binding;
  its numbered sections (§ 3 bis, § 5…) are what this file refers to. Read it before building
  anything.
- `pgi-pedagogique-screens.html` — the page written for the teachers who are the project's référents
  (mock-ups, comparison with the market tools, lots, decisions). It is a build output: edit
  `source/` and run `python3 -I design/validated/source/build.py`, never the HTML itself.
- `design-ux.md` and `design-ui.md` — the UX and UI specifications arbitrated from the mock-ups.
- `plan/` — the build plan: how to work, one file per lot, progress, decisions, points to verify.
- `logos/` — the logo board (the seal was chosen); `references/` — the documents the conception
  cites.

**Sister project: Formatool**, the institution's campus platform (`/Users/Shared/Projets/Symfony/moncampus`,
GitHub `DrakanAethril/moncampus`). Peyra is deliberately a separate application (conception § 2):
same stack, same hosting, same LDAP directory, nothing else shared. When a rule below says « as in
Formatool », Formatool's `CLAUDE.md` holds the long version and the reason. Say « Formatool », never
« MonCampus ».

## Stack (planned, conception § 8)

Symfony 8.1, PHP ≥ 8.5, Doctrine ORM 3, **MariaDB in dev as in production** — migrations are
portable SQL (no `CAST(… AS JSON)`, nothing MySQL-only). FrankenPHP in worker mode, scaffolded
from `dunglas/symfony-docker` as Formatool was. Stimulus, Turbo and AssetMapper; Gotenberg for PDFs
(generated documents, statements, payslips, tax return); Mercure for the live follow-up; Symfony
Scheduler and a `worker` service for background jobs; S3 for uploaded documents (flysystem, never
the local filesystem); sql.js in the browser for the SQL query tool (P7).

**Not reused from Formatool**: Tabler, `app.css` and its `cm-*` design system. The student side has
its own stylesheet — dense grids, everything reachable from the keyboard, tabular figures, desktop
first (1280 px and up). The teacher side may borrow the spirit of Formatool's look. Colours are the
institution's: blue `#1B6BA8` (primary action, current line, steps), night blue `#12344d` (rail),
gold `#c9a04e` (active rail entry, as in the logo); green is reserved for validated states. No
colour or layout copied from a vendor: the genre, not the copy.

## Commands

Everything runs inside the `php` container; there is no host-side PHP. The stack, from this
directory only (Formatool runs on the same machine, under its own project name):

```console
cp .env.dev.local.example .env.dev.local      # once: local, fictitious credentials
docker compose build --pull                   # build peyra-php-dev
docker compose up --wait                      # start (dev overlay is implicit)
docker compose restart php                    # after adding a directory under src/ or a route (worker mode)
docker compose --profile worker up -d worker  # the scheduler's worker, opt-in in dev
docker compose down --remove-orphans          # stop — only ever from this directory
docker compose exec php bash                  # a shell
```

A development database from nothing, then the dev data (students are placed by their own first
sign-in, as in production):

```console
docker compose exec php bin/console doctrine:migrations:migrate -n
docker compose exec php bin/console app:dev:school           # dev and test only: years, classes, mapping, teachers
docker compose exec php bin/console app:regulatory:sync      # installs config/regulatory/<année>.yaml and conventions/
docker compose exec php bin/console app:demo:install         # Menuiserie Vasseur, a template of the common library
docker compose exec php bin/console app:dev:dossiers         # dev and test only, after the students' first sign-in: their own copy
```

Quality — the definition of done of a step runs all of it (plan README § 6):

```console
docker compose exec php composer cs-check          # coding standard (cs-fix applies it)
docker compose exec php bin/console cache:warmup   # PHPStan reads the compiled dev container
docker compose exec php composer phpstan           # static analysis, level 5 + checkExplicitMixed
docker compose exec php bin/console lint:yaml config && docker compose exec php bin/console lint:twig templates && docker compose exec php bin/console lint:container
docker compose exec -e APP_ENV=test -e XDEBUG_MODE=off php bin/phpunit                  # the suite, in one process
docker compose exec -e APP_ENV=test -e XDEBUG_MODE=off php bin/phpunit --filter <Test>
docker compose exec -e APP_ENV=test -e XDEBUG_MODE=off php vendor/bin/paratest --processes=4   # in parallel; setup: tests/README.md
```

`XDEBUG_MODE=off`: the dev stack's Xdebug (`develop`) makes PHP about four times slower, a payroll test of a
minute takes four (review 9A.R1); CI turns it off for the whole job. Run the suite both ways before pushing, as CI does: ParaTest gives every test file its own
process, so a test that leaks global state (an environment variable unset, a static) only breaks
the files after it under `bin/phpunit`.

**The php container's `var/` is an anonymous volume inside the Docker VM**, whose disk Formatool and
the other track share: a full disk stops MariaDB mid-test (« server has gone away »). `var/log/*.log`
are the usual culprits; empty them (`: > var/log/test.log` inside the container) rather than prune.

Application commands (`src/Command/`). **Ten are scheduled** (`app:restore-points:advance`,
`app:distribution:advance`, `app:mission:advance`, `app:fec-import:advance`, `app:sage-deposits:advance`, `app:dossier-build:advance`, `app:take-away:advance` and `app:exam:settle`, every minute; `app:connector:purge` and `app:storage:sweep`, daily): `App\Scheduler\PeyraSchedule` holds the list, and
`PeyraScheduleTest` pins it, so adding a task is a decision the test makes visible.

| Command | Role |
|---|---|
| `app:regulatory:sync [--dry-run]` | Installs the millésime files `config/regulatory/<année>.yaml`, then the conventions `conventions/idcc-<idcc>.yaml`; only ever adds rows, never over an administrator's value. **Every deploy runs it** |
| `app:ldap:check [login]` | **Diagnostic.** Says whether the directory answers and the service account binds, and how a person is read (DN, groups, the entry rule's decision), without printing a secret |
| `app:pdf:check`, `app:storage:check` | **Diagnostics.** Whether Gotenberg answers and produces a one-page PDF; whether the dossiers' storage writes, reads, lists and deletes one file of its own under `healthcheck/` (the operations the bucket's IAM policy grants). Non-zero exit on failure, no secret printed. `docs/production.md`, « Vérifier que tout va bien » |
| `app:dev:school` | **Development and test only.** 2025-2026 and 2026-2027 (current), BTS CG 1 and 2, the mapping `cg-1`/`cg-2`, the teachers of the classes |
| `app:demo:install` | Installs the demonstration dossier, Menuiserie Vasseur SARL (`fixtures/demo/`: company and exercises, the PCG 2026 plus its own accounts, six journals, 59 third parties, the opening balance of 2026 as one validated entry of AN, the first quarter in every journal with drafts at the end of March, seven entry templates, two subscriptions, three suppliers lettered, the Crédit Coopératif's statements of January to March (March left to reconcile) and three assignment rules, the payroll settings and eleven employees, the payslips of December 2025 to March 2026 validated, closed and posted by the payroll - `fixtures/demo/payslips.yaml`, `DemoPayroll`; the fourteen purchase invoices of January printed by the generator and posted to their entries - `documents.yaml` -, every supplier and customer the quarter paid lettered, a cash journal, a cheque to remit, a supplier paid from the till and an inventory counted in part - `day_to_day.yaml`; the five invoices of April the mission of lot 2 is played on, left « à traiter » with the errors slipped into them - `mission.yaml`; date 31/03/2026), as a template of the **common library** (no author); then the **second template, « Vasseur, exercice 2026 »** (review 3.9, `DemoInstaller::installYearTemplate()`, `year.yaml`): the same dossier carried to 31/12/2026 before the inventory - `year_2026.yaml` (April to December, generated by the plan's `annee.py`), `payslips_2026.yaml`, the subscriptions to the date, the allocation of 2025 through AFFRES, I07's way out, `bank_2026.yaml` (each statement pointed whole: line by line is O(n²)), the CA3 of January to November filed and paid on the portal. **Under IDCC 3222 from 01/01/2026** (step 9A.13): `payroll.yaml`'s `agreement`, applied when the establishment is created, a `level` on the employees' rows of 01/01/2026 only (December 2025 calculates as before), `year.yaml`'s `terms` (the minima of 01/09 for Brun and Fournier, year template only), the paid leave of August and December entered with `paid_leave` in `payslips_2026.yaml` (`gross_before` is the reference gross of the months before the dossier; `DemoPayroll` adds the validated payslips'). Development and production: run once at the first deploy (`docs/production.md`), never by `deploy-prod.sh` - an installed template is never replaced, and one an administrator deleted must not come back. **`DemoInstaller` reads a `DossierSource`** (step 10.1; `DirectorySource` on `fixtures/demo/`, each `Demo*File` taking `fromArray()`): the templates' denomination and titles come from `company.yaml`, the demonstration's missions play their gestures through `AnswerGestures`, and no code outside `DirectorySource` and the demonstration's commands names Vasseur or its folder (`NoDemonstrationBranchTest`) |
| `app:demo:install --case=<slug>` / `--case=all` | Another company, written in `fixtures/cases/<slug>/` in the same files (step 9B.1, `DossierCases`, `DemoInstaller::from(DossierSource)`); `all`: Vasseur, then every case there. **A part without object is there and empty**, a comment saying why (`DemoInstaller::EMPTY_PARTS`): an empty `mission` or `einvoicing` installs none, an empty `year` no second template. What is one company's own is in its files, never in the code: the payroll's bank is `payroll.yaml`'s `bank`, the articles of the adopted invoices `einvoicing.yaml`'s `articles`. The trial case is `tests/Fixtures/Cases/mini/` (`DemoInstallCaseTest`); the first real one, `fixtures/cases/trois-rivieres/` (step 9B.5, IDCC 787, VAT on receipts, `TroisRivieresCaseTest`): its `entries.yaml`, `third_parties.yaml`, `letterings.yaml`, `fixed_assets.yaml` and `exercise_2025.yaml` are generated by `installation.py` of the case's prepared data, the rest is written by hand. Its second template (step 9B.6, `TroisRivieresYearTest`) comes from `annee_installation.py`; `year.yaml` takes `hires`, `hiring`, `exits`, `fixed_assets` and `disposals`, and `payslips_2026.yaml` per employee `compensatory_leave`, `sick_leave` and `severance`, per month `propose` (« Proposer le maintien ») and `withholding`; the last month of a fixed-term contract also gives the contract's gross pay of the months before as `amounts: {'1500': …}` (`amount` in a mission's `payroll_month`), else its indemnity is a tenth of that month alone (step 12.3, Vasseur's S011); `absence_method` beside `months` names the hourly rate of the file's absences (step 9B.6b: `real_hours` for this case, the average one for Vasseur's file, which names none). The second real one, `fixtures/cases/alveole/` (step 9C.5, IDCC 1486, VAT on receipts with retentions on 411700, services to Geneva and Turin, `AlveoleCaseTest`), has its second template too (step 9C.6, `annee_installation.py`, `AlveoleYearTest`): `terms` take a `classification`, a `paid_leave` a `since` (leave of the period still running), and an invoice `sales.yaml` leaves to post is linked to the entry of `year_2026.yaml` bearing its number; closed by the test (step 9C.7), its `year.yaml` takes `inventory` (a cycle settled since the first quarter) and `financial_analysis` (the retreatments over the whole year); `sales.yaml` documents take `vat_on_receipts: true` |
| `app:release:reset-dossiers [--dry-run]` | **Run once by the production entrypoint**, after the migrations, `APP_ENV=prod` only (step 9A.P, the user's decision of 2026-12-08: production was still on trial): withdraws every distribution through `Distributions::withdraw()` / `ExamSessions::delete()` (a started exam too, inside `ExamLocks::liftedForReleaseReset()`, which only the release deletions may call - `ExamLocksLiftTest`), deletes the handed-out dossiers left (`DossierEraser`), then the demonstration's templates (`DemoInstaller::findInstalled()`: denomination and library title, a half-installed one included) through `TemplateDeletion`, and installs both again as `app:demo:install`. Marked done in `release_task` (`ReleaseTask`); a failure is logged at error, never stops the start, and the next start resumes. Missions stay, without their template: `app:release:delete-orphan-missions` deletes them |
| `app:release:delete-orphan-missions [--dry-run]` | **Run once by the production entrypoint, after `app:release:reset-dossiers`** (step 10.P, the user's decision of 2026-12-08), same `ReleaseTasks` bookkeeping: deletes every mission whose template is gone or no longer a template through `MissionEraser` (its answer key's copy by `DossierEraser`, its row; no screen calls it), never one whose template exists; an orphan still given or an exam's subject is kept and named. `--dry-run` names each orphan and its fate |
| `app:release:install-cases [--dry-run]` | **Run by the production entrypoint at every start, beside the site** (step 9B.P, `ReleaseCaseInstall`): in the background, only for the container that serves (`frankenphp`), `nice`, three tries a minute apart, then the next start. Installs in the common library each case of `fixtures/cases/` whose `ReleaseTask` (`install-case-<slug>`) is not done, both its templates, `app:regulatory:sync` first; a template already there is left as it is, one deleted since is not brought back, nothing else is touched. A new case folder installs itself at the next deploy. **Each template is one transaction under a lock** (`DemoInstaller::whole()` / `once()`, for every caller): a failure or a killed container leaves no dossier, and a second installer waits instead of making a double. A failure is logged at error. Then `ReleaseVersionInstall` (step 12.4), one task per template: the present Vasseur and Trois Rivières in a base of before 2026.12.23.5, which has the former ones only (`Dossier::$deliveredAs` marks what this version installs) |
| `app:release:replace-templates [--dry-run]` | **Run by the production entrypoint after the previous one**, same way, until done once (step 14.3, the user's decision of 2026-12-25, `TemplateReplacement`): the ten templates of the five companies replaced, Menuiserie Vasseur's among them - every present version installed under the same title, then for each its common missions made again on it and the former one deleted with everything made from it, by the services of the two tasks around it (`ReleaseVersionInstall::replacing()`, `FormerVersionDeletion::of()`). **`DeliveredVersions` is the one list of what is replaced**: a company's number is in its templates' delivery key (`demo:first:2`, `DemoInstaller::deliveryKey()`: find a delivered template through `DemoInstaller`, never by a key written out) and in the first line of their history, so a former version is known by its key - or by none and its trail - never by its title, and a fresh base has nothing to replace. Files a killed installation left go at the next run |
| `app:release:delete-former-versions [--dry-run]` | **Run by the production entrypoint after the previous one**, same way, until done once (step 9D.P, the user's decision of 2026-12-24: one version of each company): deletes the former Vasseur and Trois Rivières templates and everything made from them - copies of the template, distributions, exams, missions, answer keys, files -, one transaction per template, the files after it (`StorageGate::holdingDeletionsBack()`). `FormerVersions` traces them by keys and audit trail, never by title; what it cannot trace is kept and named; a former version whose present one is missing waits. **A delivered template that changes is replaced, never kept beside the new one**: the step that changes `fixtures/` raises the company's number in `DeliveredVersions` in the same release, and renames `TemplateReplacement`'s tasks if they already ran in production (`docs/production.md`, « Changer un modèle livré ») |
| `app:release:install-missions [--dry-run]` | **Run by the production entrypoint after the previous one**, same way (step 12.4, `ReleaseMissionInstall`): every mission of `fixtures/` (`DeliveredMissions`) in the common library with its answer key, one task and one transaction each. While one is missing it runs `app:regulatory:sync`'s service first (step 13.6): a mission may read a value `deploy-prod.sh` syncs only later. A common mission has no author (`Mission::isCommon()`): `MissionVoter` lets every teacher read, give and duplicate it, nobody edit it, an administrator delete it (it does not come back). Nothing is given to a class |
| `app:mission:advance`, `app:mission:prepare` | The first **scheduled every minute**, launches the second in a process of its own (`BackgroundCommands`). A mission that begins after its template (`Mission::$prelude`) is given at once, and each dossier is brought there - date, months before, restore point « Départ de la mission » - in one transaction (`MissionPreparations`); until then nobody opens it (`MissionPreparationListener`). A failure leaves the dossier as it was, the teacher relaunches |
| `app:dev:dossiers` | **Development and test only.** Distributes Menuiserie Vasseur (the common library's template, installed first if missing) to each class of the current year - every student who holds no copy of it yet; the distribution's author is the class's first teacher by name, a class without one is left out (a distribution always has its author: its follow-up is theirs) -, then as one shared dossier to `ines.morel` (Comptable fournisseurs), `theo.garnier` (Comptable clients) and `chloe.fabre` (Chef comptable) when enrolled in one class; the copies are made at once. Each distribution is then given the mission of `fixtures/demo/mission.yaml` (`DemoMission`, in `Service/Mission/AnswerKey/` because it reads the right entries): its teacher's mission, the answer key played and recorded, the dossiers moved to 10/04/2026; in a class, the first three students by name play it (the first well and hands in, the second takes every proposal and hands in, the third halfway) - the follow-up and the correction show on data. A second-year class also receives the year's template with the two missions of lot 3 (`year_missions.yaml`, `DemoYearMissions`: « TVA du mois », « Travaux d'inventaire et clôture », answers as gestures through the screens' doors). A second-year class gets instead the two missions of lot 5 (`fixtures/demo/second_year_missions.yaml`, `DemoSecondYearMissions`, review 5.8): the SQL one, then the costs (the latest given decides the modules open); MissionSheet gives tasks keys of its own, so the file's are read by the tasks' order. A first-year class also receives the template a second time, « Vasseur sur Sage » (launch key `demo-sage-<class>`), with « Avril sur Sage » (`DemoSageMission`, step 8.9): its answer key imported from `tests/Fixtures/Sage`'s right export, the first student deposits it, the teacher deposits the one with errors for the second through the batch, `SCIEHF` decided as F0001 then reimported. A second-year class then sits the two mock exams of lot 6 (`fixtures/demo/exams.yaml`, `DemoExamFile`, `DemoExams`, step 6.5a): each subject a mission of the class's first teacher with its answer key played and recorded, then prepared through `ExamSessions` (prepare key `DemoExams::prepareKey()`, so a second run prepares nothing): « Épreuve blanche E42 » started three hours before, in real time, and finished - the candidates' pages answered every 80 s, Camille Dufour at + 33 % from her fiche, Nathan Mercier silent six minutes then five minutes given back, the first by name hands in, the others reach their deadline, the ends settled -, « Épreuve blanche E5 » prepared and waiting for its start; an exam's distribution is never given the lot's missions. Sign the students in first: their first sign-in places them |
| `app:distribution:advance` | **Scheduled every minute.** Makes the dossiers of the distributions a request left waiting (a worker restarted), one copy per pass under its own lock, then serves the pièces sent to a class (step 2.10, `PieceDispatchRunner`) still pending; usually finds nothing |
| `app:fec-import:advance` | **Scheduled every minute.** Runs the passes of the FEC imports a request left (the page's 12 s budget, a worker restarted); a pass that fails stops its import, never retried on its own |
| `app:dossier-build:advance` | **Scheduled every minute.** Installs the chunks of the constructions « Avec Claude » a request left (`DossierBuildRunner`); a chunk that fails takes its template back to its step point, never retried on its own. Then runs the automatic checks of the constructions « Contrôle en cours » (`DossierBuildChecking`, step 10.10a) |
| `app:sage-deposits:advance` | **Scheduled every minute.** Makes the Sage deposits a request left waiting (lot 8: the copy copied into a read-only `DossierKind::SageDeposit`, the export's entries written validated by `FecDepositWriter`), each under its own lock and its copy's; deletes nothing but the dossier a later deposit replaces |
| `app:take-away:advance` | **Scheduled every minute.** Launches `app:take-away:prepare` in a process of its own (`nice`, 256 MB) when an archive « Emporter le dossier » waits and none is being prepared, and returns at once: the worker is never held |
| `app:take-away:prepare` | Not scheduled: launched by the previous one, or by hand in dev. Prepares the waiting archives one after the other (`--seconds`, 1200 by default), under one lock |
| `app:exam:settle` | **Scheduled every minute.** Writes the ends of the exam candidates whose time is over and nobody's request wrote (journal « temps écoulé », mission handed in, dossier's trail): the dossiers are frozen at the deadline whether it runs or not (step 6.1b) |
| `app:connector:purge` | **Scheduled daily (04:17).** The Claude connector's retention: OAuth codes and tokens expired for 30 days, clients nobody consented to after 30 days. Keeps every connection (`OAuthGrant`); the one scheduled deletion `PeyraScheduleTest` names, and it touches no dossier, account or enrolment |
| `app:storage:sweep [--dry-run]` | **Scheduled daily (04:47).** Deletes the files older than 30 days under the number of a dossier that does not exist (a copy killed, an upload crossing a deletion), at most 500 a run (`OrphanFiles`, step 15.2): never a file of a dossier that exists or is being made in an open transaction, nothing outside `dossiers/`, nothing at all when the base names no file of this storage |
| `app:restore-points:advance` | **Scheduled every minute.** Finishes the restore points still in preparation and the returns still running that a request left (a worker restarted); usually finds nothing. Takes each dossier's lock |
| `app:test:parallel-databases` | **Test only.** Copies the migrated `peyra_test` into `peyra_test1`… for ParaTest (tests/README.md) |

```console
bin/shot /_design shot.png [width] [height]        # capture a page with headless Chrome (on the host)
bin/a11y <login> <path>…                           # WCAG 2.1 A/AA audit (axe-core outside the repo, PEYRA_AXE) + real Tab walk (PEYRA_A11Y_TABS=n)
bin/doc-shots [name…]                              # replay the help's captures into public/aide/ (docs/aide/captures.json)
bin/load crawl|class|submit|fec|prepare|exam …     # load and N+1 measurements on the dev stack (step 7.5; exam: 35 candidates + the supervision, 6.5b; PEYRA_LOAD_BASE, PEYRA_COMPOSE)
python3 -I tests/Fixtures/Sage/generer.py          # rewrites the imitated Sage exports from source/ (the template's FEC; --check in CI)
```

In development every answer carries `X-Peyra-Queries: <n>; <ms>` (`QueryCountHeaderListener`, dev only): a count that
grows with the dossier's rows is an N+1 - read a list's children by a fetch join, once (`EntryRepository::withLines()`),
and pin it with a test that counts queries for two sizes (`EntryGridScreensTest`).

`bin/a11y` uses axe-core (MPL-2.0), a development tool installed in a scratch folder (`npm i axe-core`), never in the repository nor in the image: a form field takes its `aria-label` on the `<input>`, never on the wrapper. The grids' keys are named in `GRID_SHORTCUTS` (assets/shortcuts/registry.js), which the student's aide-mémoire prints.

`bin/shot` is a dependency-free Node script (host Node ≥ 22) that drives Chrome over the DevTools
protocol: it waits for the fonts, captures the viewport (height `0` = the whole document, for the
public pages), and signs in with `PEYRA_SHOT_LOGIN=<login>` (`/_dev/login-as/<login>`) or
`PEYRA_SHOT_COOKIE="name=value"`; `PEYRA_SHOT_RAIL=collapsed` sets the rail cookie. A keyboard
path is replayed and checked before the capture: `PEYRA_SHOT_FOCUS=<selector>` focuses an element,
`PEYRA_SHOT_KEYS="text:prof.leroy,Tab,Enter"` presses real keys (`wait:2000` lets a page the keys opened
arrive), `PEYRA_SHOT_EVAL=<js>` prints what
an expression returns (awaited); a Chrome that stops answering is given up after
`PEYRA_SHOT_TIMEOUT` milliseconds (60 000). The design gallery is <https://localhost:8143/_design> (with
`/_design/teacher` and `/_design/public`), development and test only: every Px component in every
state, in both shells.

`PlayedYearTest` replays the year of step 7.7 from an empty base through the screens (rentrée, distribution,
the missions of `app:dev:dossiers`, follow-up, correction, closing, passage de classe): a gesture that breaks
the chain breaks it.

The test database (`peyra_test`, and `peyra_test1`… for ParaTest through
`app:test:parallel-databases`) is described in `tests/README.md`, with the sequence CI replays.

Production needs both files, in this order (not deployed by the build agents; `docs/production.md`
is the operator's guide, and the server runs them through its own `deploy-prod.sh`, never in git):

```console
docker compose -f compose.yaml -f compose.prod.yaml build --pull
docker compose -f compose.yaml -f compose.prod.yaml up --wait
```

**Production sits behind the establishment's nginx, on another machine** (plan README § 9), which
terminates TLS. What the repository holds for it, each piece pinned by `ProductionConfigurationTest`:

- `compose.prod.yaml` serves **plain HTTP on one port, for every Host**: `SERVER_NAME=:80` and
  `auto_https off`, the ports `!override`n to HTTP alone, no database service (production uses
  Formatool's MariaDB server, base and user of its own). Never put the domain in `SERVER_NAME`:
  `frankenphp adapt` shows Caddy then listens on 443 even with automatic HTTPS off, and nothing
  answers nginx on 80.
- **`PUBLIC_URL`** (exported by the deploy script, required by `compose.prod.yaml`) gives
  `DEFAULT_URI` and Mercure's public address to `php` and `worker`; in development both still derive
  from `SERVER_NAME` and `HTTPS_PORT`. `PEYRA_VERSION` reaches both services the same way.
- **`TRUSTED_PROXIES`** (`framework.trusted_proxies`, the four `x-forwarded-*` headers): empty in
  development, `192.0.2.10` in `.env.test` (`TrustedProxyTest`). Without it the sign-in journal and
  the limiters see nginx, and links say `http`. The session cookie is `SameSite=Lax`, `secure: auto`,
  forced `true` under `when@prod`.
- The Caddyfile sends the base security headers on every answer (and drops `Server`); HSTS is
  `compose.prod.yaml`'s, through `CADDY_SERVER_EXTRA_DIRECTIVES` - on localhost it would stick.
- **Content-Security-Policy** (`ContentSecurityPolicyListener`, every HTML page): scripts of the origin only, the
  importmap's two inline scripts allowed by their sha256 (stable from page to page, so Turbo runs nothing twice),
  `wasm-unsafe-eval` for sql.js. No inline `<script>` nor `on…=` attribute in a template: a script is a Stimulus
  controller. A service the application leans on is down (Gotenberg, storage): a 503 that says which
  (`UnavailableServiceListener`). A worker's database connection that the server dropped (MariaDB
  restarted) is asked `SELECT 1` and reopened before the request (`DatabaseReconnectListener`), instead of a 500.
- **`.env.prod.local.example`** names every variable production reads that Compose does not set:
  a new `%env()%` or `#[Autowire(env:)]` fails the test until it is added there.
- **Three body-size ceilings**: nginx's `client_max_body_size 64m`, PHP's 64M/65M
  (`frankenphp/conf.d/10-app.ini`), then the upload policy. PHP sits at nginx's height, or it drops
  a body nginx let through without a word (FrankenPHP answers 200 with HTML). Move them together.
- `FORMATOOL_URL` draws the avatar menu's « Formatool » entry and the forgotten-password link
  (Formatool's `/login/magic-link`: Peyra keeps no password); `PEYRA_PASSWORD_HELP_URL` overrides the
  latter (`App\Service\Identity\FormatoolLinks`). Empty: neither is drawn.
- The directory variables default to production's, Formatool's Samba AD (`sAMAccountName`, `group`,
  `objectGUID`); `.env.dev.local` sets the development OpenLDAP's `uid`, `groupOfNames`, `entryUUID`
  - an older local copy of it lacks the first two and nobody can sign in: copy them from the example.
- Migrations are not transactional (`doctrine_migrations.transactional: false`): MariaDB commits
  around every DDL statement anyway.
- **The S3 bucket is Terraform's**, `infra/terraform/` (step 0.8): a private bucket (public access
  blocked, ACLs disabled, SSE-S3, versioned, old versions expired, HTTPS only, `prevent_destroy`) and
  one IAM user whose policy is `s3:ListBucket` on the bucket's ARN and `s3:GetObject`/`PutObject`/
  `DeleteObject` on `bucket/<prefix>*`. Outputs are named after the `S3_*` variables
  (`terraform output -raw env_prod_local` prints the block). **Run by the operator from their own
  machine, with their AWS profile and a local state - never by an agent nor CI**: an agent never runs
  `plan`/`apply` nor reads `~/.aws`; CI only runs `fmt -check`, `init -backend=false` and
  `validate` in `hashicorp/terraform`. `.terraform.lock.hcl` is committed; state, `*.tfvars` and
  plans are gitignored, and `infra/` is dockerignored.

**Docker layer.** `compose.yaml` holds `php` (FrankenPHP + Caddy + the bundled Mercure hub) and
`gotenberg`; `compose.override.yaml` (dev) adds `database` (MariaDB 11.8 as in production, no published port),
`openldap` (the fictitious directory, `frankenphp/ldap/*.ldif`, loaded on an empty volume only) and
`worker` behind a profile; `compose.prod.yaml` adds the production target and `worker`. The
Compose project is `peyra`, images `peyra-php-dev` / `peyra-php-prod`, ports 8180 / 8143 (`.env`):
Formatool runs on the same machine on 80/443 with `app-php-dev`, and nothing here may touch it.
Dev address: <https://localhost:8143>, liveness probe `/health` (no database).

Gotchas met while building it:

- `SERVER_NAME` declares two sites (`localhost` and `php:80`, the address the application publishes
  to), so the Caddyfile's Mercure hub **must be named** (`name peyra`): the hub bundled since
  FrankenPHP 1.13 refuses two unnamed instances and the container never becomes healthy.
- `composer.json` sets `extra.symfony.docker: false`: Flex recipes must not rewrite the Compose
  files (the Doctrine recipe would add a PostgreSQL service). PHP extensions are installed once,
  for the whole project, in the `Dockerfile`.
- The scheduler's recipe creates `src/Schedule.php`; Peyra's schedule is
  `App\Scheduler\PeyraSchedule` (`default`), and two providers for one name break the container.
- `frankenphp/mariadb/10-test-databases.sh` (grants the application user its `peyra_test…`
  databases, on an empty volume only) is **executable** on purpose: Docker Desktop reports a
  bind-mounted file as executable whatever its mode, so the MariaDB image runs it instead of
  sourcing it, and a script written to be sourced dies with « bad interpreter ».
- Until the first migration exists, `doctrine:migrations:migrate` fails without
  `--allow-no-migration`; CI passes it, and it is a no-op afterwards.
- **Migrations born on two tracks**: a migration is named after the last one in `staging` *at merge time* (recheck after merging `origin/staging`; `MigrationOrderTest`).
  A renamed migration already played is never replayed: dev and test run `doctrine:migrations:version 'DoctrineMigrations\Version<new>' --add -n`, then `… Version<old> --delete -n`, then `doctrine:migrations:status` (New: 0).
- The development worker reloads on a changed file under `src/`, `templates/` or `config/`, but not
  in a **directory created after `php` started**: its PHP keeps the old code (a new controller
  answers with the previous one, a template gets variables it no longer expects). `docker compose
  restart php` after adding a directory.

## Design system (design-ui.md, built at step 0.3)

- **Stylesheet**: native CSS served by AssetMapper, no framework. `assets/styles/px.css` declares
  the layer order once (`px.reset, px.tokens, px.base, px.layout, px.components, px.utilities`) and
  `@import url(...)`s one file per family; `print.css` is linked apart (`media="print"`). The layer
  decides who wins: a layout rule that must hide a component (the top bar's menu button, the status
  bar's keys under 1024 px) sits in `px.utilities`, or the component's own `display` beats it.
- **Tokens only**: `assets/styles/tokens.css` is design-ui.md § 2.1 verbatim plus the values found
  missing (listed at its end). No colour in `components/` or `layout/` — `DesignTokensTest` refuses
  one, checks every `var(--px-…)` is declared, and recomputes the contrast pairs of § 2.3 from the
  file.
- **Direction A « Atelier »** (2026-11-29, lot 1): same token names, new values - ground `#f6f7f9`,
  text `#14202b` (muted `#5b6b7b`, labels `neutral-text` `#4a5866`), borders `#e3e7ed` / `#cfd6df`,
  rail `#12344d` with a 10 % white active item and a 3 px gold marker, success `#1e8a5a` (text
  `#17704a`), warning `#b7791f` (text `#8a5a10`). Inter everywhere, titles included (the teacher
  space no longer loads the serif for titles; page title 24 px there, 20 px in the student space),
  tabular figures on the body. Radius 8 px for cards, popovers, dialogs, 6 px for controls; controls
  36 px (buttons 32 px, except beside a field where they take the field's 36 px); card shadow
  `--px-shadow-card`, popover shadow `--px-shadow-pop`. **A card never clips** (no `overflow`): the
  first and last child carry its corners, so a calendar, a picker list or a menu opened inside is
  drawn above its edge - never put `overflow: hidden` on an ancestor of a popover. A button beside
  a field (`.px-formline__control`, `.px-formrow`, a `.px-cluster` holding a `.px-field`) stands on
  the field's bottom edge and is as tall; those height rules sit in `px.utilities` to beat
  `.px-btn`. `.px-fieldgrid` takes as many 240 px columns as fit and caps a field at 360 px
  (`--wide` 740 px, `__full` uncapped): a field is as wide as its content needs, a hint wraps inside
  it. **Teacher space** (lot 2, `layout/shell-teacher.css`): 32 px page margin and 16 px between
  cards (`--px-page-gutter`, `--px-gap`), the top bar, module tabs, page head and status bar start on
  the content's line, tabs and steps inside the page sit on the cards' edge, KPI figures 28 px, figures
  (`.px-u-num`) in Inter tabular rather than mono, a select in a table cell capped at 360 px. A rule
  on a *component* class (`.px-tabs`, `.px-kpi`) must sit in `px.components`, not `px.layout`: the
  later layer wins whatever the specificity. New layout classes: `.px-split--form` (a form and its
  result, the result 320-440 px), `.px-formline__control--auto` (the control keeps its width, a date,
  and the button follows it). A date in a table is `px-u-nowrap`, never `px-u-code` (mono is for codes).
  **Student space** (lot 3, `layout/shell-student.css`): the PGI shell keeps its 16 px gutters, row
  heights and monospaced grids (entry, lettering, tax form, payslip, stock count: nothing there may
  gain height) and takes the rest of A through the tokens and lot 1's rules - Inter, the gold-marked
  rail, cards that never clip (F4 pickers, date pickers, export menus and Ctrl K were checked open).
  Tabs and steps inside the page sit on the cards' edge as in the teacher space. Amounts and figures
  (`.px-u-num`) are Inter tabular **outside** those five grids and stay mono inside them; codes stay
  mono everywhere. A date in a table whose header is left-aligned is `px-u-nowrap`, not `px-u-num`
  (which right-aligns it). The « Poser un point » form is a `.px-formline` (the button on the input's
  bottom edge, the hint below); `.px-restore-pose` and its 19 px margin hack are gone.
- **Components** `Px:*`: class in `src/Twig/Components/Px/` when there is a rule to hold (refused
  variant or tone, a count without its words, a trail starting with « Accueil »…), template in
  `templates/components/Px/`. Screens use the component, never the raw classes; the layout classes
  (`px-page`, `px-split`, `px-stack`, `px-cluster`, `px-kpis`) are the exception. A state's colour
  is on its enum (`App\Enum\Shared\HasBadge` + `BadgeTone`, `<twig:Px:Badge :of="…"/>`).
  `PxComponentsTest` pins their markup. Write `<tag{{ attributes }}>` with no space before:
  the attribute bag brings its own leading space.
  A `<twig:block>` cannot sit inside a `{% if %}` (the lint reads an unexpected `endblock`): put the
  `if` inside the block. Inside a component's block, a prop of the component hides the page's variable of the same name
  (`rows` in a `Px:Table`, `label` or `error` in a `Px:Field`), and so does a variable the
  component's template sets (`classes` in `Px:Table`, a string there): name the page's variables
  apart (`class_rows`, `year_classes`). A selection of rows is `selection_controller.js` (boxes in
  the first column, `px-lotbar` in place of the filters once one is ticked).
- **Shells**: `layout/pgi.html.twig` (student), `layout/teacher.html.twig`, `layout/public.html.twig`.
  The first two capture their blocks (`{% set x %}{{ block('x') }}{% endset %}`) and include
  `layout/_shell.html.twig`: a child template's block placed inside a `<twig:…>` tag would belong
  to the component, not to the page. A screen sets `rail_home` and `status_keys` outside any block.
  The rail's folded state is the `px_rail` cookie, read by the server; error pages
  (`templates/bundles/TwigBundle/Exception/error.html.twig`) are in the public shell.
- **Keyboard**: one registry, `assets/shortcuts/registry.js` (canonical names such as `Ctrl+Enter`,
  `Alt+1`, `F10`), read by `shortcuts_controller.js` on `<body>`. An element answers a combination
  by declaring it, `data-px-shortcut="F10 Ctrl+S"` (`Px:Button`'s `shortcut` prop does it and
  prints the key); `[data-px-open="id"]` opens a dialog or drawer. `App\Twig\Shortcut` is the
  server's half of the French key labels (`Ctrl ↵`, `Échap`), tested against the JS table.
  A held key's repeats never click (`event.repeat`). In a path of GET steps (Distribuer), each
  step's primary button answers `Ctrl+Enter` and the step's first field has `autofocus`.
  A CSRF token never sits in a form that can be submitted by GET: give it to the POST button as
  its `name="_token"` and `value` (only the submitter's pair travels).
  Never name a Stimulus controller method `scope`, `data`, `element`… — they are the base class's.
- **Icons**: Lucide SVG files in `assets/icons/` (stroke 1.75), `px-*` ones drawn on the same grid;
  Iconify is off. `IconNamesTest` checks every name a template uses and the drawing rules.
- **Fonts** in `assets/fonts/` (`NOTICE`): Inter and Spectral are subsets made with fontTools; IBM
  Plex Mono is IBM's own split files, unmodified, because « Plex » is a reserved font name. Its Pi
  file carries U+202F, so amounts may use the narrow no-break space everywhere.
- **Brand** in `assets/brand/`: the P and the word PEYRA are vectorised (no Spectral Bold nor
  Manrope loaded); inline the wordmark with `{{ source('@brand/wordmark.svg') }}` so it takes the
  text colour.
- AssetMapper's import-map polyfill is off (`importmap_polyfill: false`): nothing is fetched from a
  CDN.

## Domain rules the code must hold

These come from the conception. Hold each one in code — a filter, a constraint, a single door —
never by discipline.

- **Every business row carries `dossier_id`**, and no screen or query reads without it: a global
  Doctrine filter (§ 4).
- **A dossier belongs to the student, not to the class** (§ 3 bis). Classes exist per school year; a
  student has one enrolment per year, and past ones are history. The directory group (`cg-1` → CG1,
  `cg-2` → CG2) places a student **once, when the account is created**; afterwards placement is
  manual only, plus the start-of-year « passage de classe » gesture. The account is keyed on a
  stable directory id (`objectGUID`, else `uidNumber`), never the login. **Nothing is ever deleted
  automatically.** A teacher who no longer has a student keeps reading the missions they gave them.
- **Amounts are integer cents**, never floats; each fiscal rounding is written once, by rule (§ 5).
- **An entry is balanced or does not exist.** A draft is editable; a validated entry never changes
  and is never deleted — it is reversed. Numbering is continuous at validation. A closed period
  refuses entries.
- **Balances are a reading** (the sum of the lines), never a stored counter.
- **Sales, purchases, payroll and fixed assets never write entries themselves**: they ask the
  accounting engine, through one door, which applies the mission's assistance level.
- **No business calculation reads the server clock.** Each dossier has its own date, moved by the
  teacher; real timestamps serve the audit trail only.
- **Regulatory parameters are dated values** (millésimes), read at the dossier's date
  (`RegulatoryReader::of($dossier)->at()`, see « Regulatory values and audit trail »).
- **Nothing leaves**: tax, social and e-invoicing portals are simulated inside the application.
  No call to a real service.
- **The correction is a pure function over primitives**, tested as such (§ 6). The answer key never
  reaches a student's browser, and the teacher's decision is the only assessment kept.
- **The SQL tool never touches the application database** (§ 7): a documented teaching schema,
  exported to SQLite and queried read-only in the browser (« SQL query tool » below).
- **Personal data** are the students' names and the trace of their work, read by their teachers.
  The companies and employees are fictitious.

## Authentication and access

LDAP as in Formatool: bind as the service account, search `(uid=…)`, find-or-create the local
`User`, then bind again as the person's own DN. No directory password is ever stored (the Claude connector's own
password is the one hash Peyra keeps, step 10.11). Peyra never writes to
the directory. Built at step 0.4; the pieces:

- **`App\Service\Identity\Directory`** is the directory, read-only: `LdapDirectory` everywhere
  but test, where `tests/Support/InMemoryDirectory` holds the same people (`config/services.yaml`,
  `when@test`); `LdapDirectoryTest` reads the real development one. A person's name is
  `givenName sn` (production's `cn` is the login), their groups the `cn` of every group naming
  their DN as `member` (`LDAP_GROUP_OBJECT_CLASS`).
- **The account is keyed on a stable id, never the login**: the attribute `PEYRA_LDAP_STABLE_ID`
  (`objectGUID` in production, `entryUUID` on the development OpenLDAP - an operational attribute,
  asked for by name), else `uidNumber`, stored `<attribute>:<value>` (`StableId`; a binary GUID is
  written in its text form). It is also `User::getUserIdentifier()`, so a session survives a
  renamed login. Re-seeding the development directory gives everybody new `entryUUID`s, hence new
  accounts: rename in place with `ldapmodrdn` instead when you test a rename.
- **The entry rule** is `App\Service\Identity\EntryRule::decide()`, a pure function (README of
  the plan, § 9): a student (group `student`) in a group of `PEYRA_STUDENT_GROUPS`; a teacher
  (group `teacher`, `staff` or `staff-lead` - `EntryRule::TEACHING_GROUPS`: the school's staff
  enter as teachers, the user's decision of 2026-12-03) in a group of `PEYRA_TEACHER_GROUPS`, or a login of `PEYRA_ADMIN_LOGINS`, or
  authorised by name (`AuthorizedTeacher`, Administration › Enseignants de la filière); anybody
  else refused, Formatool's administrators included. `EntryPolicy` feeds it, and
  `App\Security\UserProvider` asks it again **at each request** on what the last sign-in read: a
  teacher removed from the list loses their session at the next click.
- **`App\Security\SignIn` is the one door of a sign-in** - the rate limiters (`login_ip`,
  `login_name`), the directory, the password, the rule, the account (`AccountProvisioner`), a line
  of the sign-in journal for every outcome - before any passport exists, so a refused person never
  gets an account. A wrong password and an unknown login read the same; the refusal is a sentence
  of design-ux.md § 4.1, never a reason. `LdapAuthenticator` only adds the form and its token.
- **Administrators**: `User::$administrator`, a teacher's flag. `PEYRA_ADMIN_LOGINS` sets it at
  each sign-in (and is never removed from the screen); an administrator designates others among
  the teachers; the last one never goes (`Administrators`). Every gesture of the administration
  screens goes to the administration journal; every sign-in to the sign-in journal. Both are read
  under Paramètres › Administration (`/teacher/admin/…`, `ROLE_ADMIN`).
- **« Se connecter en tant que »** (the user's decision of 2026-11-29): Symfony's `switch_user` on
  the `main` firewall, `role: CAN_SWITCH_USER`, decided by `ImpersonationVoter` on the account asked
  for - the rule is the pure `ImpersonationRule`. An administrator enters any teacher or student
  (never an administrator, never themselves); a teacher a student of one of their classes **this
  school year** (`DossierHolders::teachesThisYear()`), the fictitious students of a test class
  included; a student nobody; one hop only. Once inside one acts **as the other person in
  everything**: a red banner on every screen (`layout/_shell.html.twig`) and
  `ImpersonationJournalListener` writes each entry and exit to the administration journal. The
  picker is `/teacher/impersonate` (user menu) and a button on a student's record; the
  `_switch_user` parameter works on any address, so the voter, not the screen, is the door. While
  impersonating, a student's « dernier passage » is not noted and the journal of accesses names the
  teacher (`DossierRouteListener`).
- **A teacher who has never signed in** is named in a class all the same: « Ajouter un enseignant »
  (Administration › Classes) also searches the directory (`Directory::search()`, login, first name
  or surname) and offers the teachers the entry rule would let in, as `login:<login>`; adding one
  makes their account through `AccountProvisioner::provisionTeacher()` - the account their first
  sign-in would have made, `lastLoginAt` left empty.
- `/_dev/login-as/<login>` (dev and test only) signs in without a password, the rule still applied:
  `bin/shot` uses it (`PEYRA_SHOT_LOGIN`).

Real time is read where the request is (`ClockInterface` in `src/Security/` and the controllers)
and passed to the services as a date: `NoClockReadingTest` scans `src/Service/`.

Per-object rules belong in Voters, never inline in a controller. An object one may not see answers
a **404, never a 403**: `App\Security\NotFoundOnAccessDenied` (the firewall's
`access_denied_handler`) renders the « Page introuvable » page itself - the firewall refuses an
exception thrown from there. Never hand an authentication exception as the `previous` of a 404:
the firewall walks the chain and sends the person to the sign-in page instead.

### Demonstration accounts

The fictitious directory `frankenphp/ldap/10-tree.ldif` (password **`peyra-dev`** for all;
`PEYRA_ADMIN_LOGINS=prof.martin` in `.env.dev.local.example`):

| Login | Name | Groups | Enters as | After `app:dev:school`, what it shows |
|---|---|---|---|---|
| `prof.martin` | Jean-Pierre Martin | teacher, cg-1, cg-2 | teacher, **administrator** (bootstrap list) | every class of both years; Paramètres › Administration; every student's dossier (he teaches every class) and the common library's template, which he changes |
| `prof.durand` | Sophie Durand | teacher, cg-1 | teacher | « Mes classes » = BTS CG 1 2026-2027; Administration answers 404; the dossiers of the BTS CG 1 students, a 404 on the others' |
| `prof.leroy` | Marc Leroy | teacher, sio-1 | **refused** until authorised by name | the refusal of design-ux § 3.6, then entry once added |
| `lucas.bernard`, `manon.chevalier`, `theo.garnier`, `ines.morel`, `adam.roussel`, `chloe.fabre` | Lucas Bernard, Manon Chevalier, Théo Garnier, Inès Morel, Adam Roussel, Chloé Fabre | student, cg-1 | students of first year | placed in BTS CG 1 2026-2027 at their first sign-in; their Menuiserie Vasseur after `app:dev:dossiers` |
| `yasmine.haddad`, `louis.perret`, `camille.dufour`, `nathan.mercier`, `lea.boyer`, `sacha.lambert` | Yasmine Haddad, Louis Perret, Camille Dufour, Nathan Mercier, Léa Boyer, Sacha Lambert | student, cg-2 | students of second year | placed in BTS CG 2 2026-2027 at their first sign-in |
| `jules.martel` | Jules Martel | student, cg-1, cg-2 | student with two contradictory groups | « à placer », with the amber banner on « Mes dossiers » |
| `enzo.petit` | Enzo Petit | student, sio-1 | **refused** | « Peyra est réservé aux étudiants et aux enseignants du BTS CG… » |

A wrong password, or an unknown login, reads « Identifiant ou mot de passe incorrect. » for
everybody. `/_dev/login-as/<login>` (development and test) skips the password, never the rule.

The service account is `cn=svc-peyra,ou=service,dc=peyra,dc=lan`. After changing the tree:
`docker compose rm -sf openldap && docker volume rm peyra_ldap_data && docker compose up -d openldap`.

### Years, classes and placement (built at step 0.5)

Conception § 3 bis, held by code in `src/Service/Identity/`:

- `SchoolYear` (exactly one current, chosen by an administrator; the years before it are history:
  `SchoolClassVoter` lets every teacher read every class and place students only in the current
  year or a later one), `SchoolClass` (per year, level 1 or 2, `nextClass` in a later year),
  `Enrolment` (one per student and year, UNIQUE; origin directory / manual / promotion),
  `TeacherClass`, `DirectoryGroupMapping` (per year, group → class).
- **Placement at creation, once**: `AccountProvisioner` calls `InitialPlacement` for a new student
  only; the rule is the pure `PlacementRule` (one class designated by the groups, else « à placer »
  with its reason, kept on `User::$initialPlacement`). The groups read then are
  `User::$groupsAtCreation`; a later sign-in rewrites `directoryGroups` and never the class.
- **`Enrolments` is the one door of placement by hand** (place, move, remove, departure), every
  gesture written to the administration journal (`AdministrationEvent::$detail` says what). Removing
  deletes the year's enrolment (the journal keeps it); nothing touches an account or a dossier.
- « Sorti de la filière » (`User::$departedAt`) takes a student out of « À placer »; placing them
  or their next sign-in brings them back. It deletes nothing.
- `Promotion` / `PromotionPlan`: the passage de classe in three GET steps then one POST; a student
  already enrolled in the target year is left as is, so the gesture can be made again.
- `SchoolYears::create()` may take over the previous year (classes by name and level, mapping,
  and the next class of last year's first-year classes when the new year has a single second-year
  class); teachers are never taken over. `YearPreparation` lists what the rentrée still needs.
- `User::$sortName` is « Nom Prénom » (`sn givenName`): lists of people show and sort on it.
- **A test class** (`SchoolClass::$test`, ticked at creation or while the class never had a
  student, `SchoolClasses::testRefusal()`) holds **fictitious students** only, which
  `TestStudents` creates from the class's sheet (« Étudiants fictifs », 30 at once, 60 a class):
  accounts of basis `EntryBasis::TestAccount`, stable id `peyra-test:<random>` - nothing a
  directory gives, so no sign-in ever reaches them -, logins `test-<class>-<nn>`, no password;
  « Se connecter en tant que » is the only way in, and `UserProvider` lets them in without the
  entry rule. `Enrolments::place()` puts a fictitious student in a test class only and a person of
  the directory never in one. A test class has no next class and is nobody's
  (`nextClassRefusal()`), and the directory mapping, the rentrée's checks, the passage de classe
  and the taking over of a year read `SchoolClassRepository::findRealByYear()`; fictitious
  students are never « à placer » nor offered by « Ajouter un étudiant ».
- `app:dev:school` (dev and test only) builds 2025-2026 and 2026-2027 with their classes; students
  are placed by their own first sign-in, as in production. Classes are the institution's: they are
  never part of the demonstration dossier (`app:demo:install`, lot 1).

## Dossier, context and rights (built at step 1.1)

Conception §§ 3 bis and 4, held by code in `src/Entity/Dossier/`, `src/Service/Dossier/`,
`App\Doctrine\Filter\DossierFilter` and `App\Security\Voter\DossierVoter`:

- **`Dossier`** (global): its kind (`DossierKind`: template, student, group, snapshot), the company
  embedded (`Company`, replaced whole through `CompanySheet`, which names every fault under its
  field), its **date** (`dossierDate`), its owner (the student; a template's author; nobody for a
  group or the **common library**), the school year it was made in (« Mes dossiers » groups by it),
  its origin (`sourceTemplate`, `distributedBy`).
- **`DossierOwned`** + `DossierOwnedTrait`: every business row carries a mandatory `dossier_id`.
  `DossierOwnedEntitiesTest` makes every entity take a side - DossierOwned, or named in its closed
  list of global entities with the reason. **Who enters a dossier (`DossierMember`, `DossierShare`)
  is global**: read by the voter before any context, and never copied with the dossier.
- **The filter `dossier`** (enabled in `config/packages/doctrine.yaml`) narrows every ORM read of a
  DossierOwned row to the context's dossiers, and **throws `DossierContextMissing` without one**.
  `App\Service\Dossier\DossierContext` is its only writer: `enter()`, `within()` (another dossier
  for a moment), `across()` (several dossiers the caller may read: listings), `reset()` between two
  requests of the worker. A command enters the dossier it works on. Only ORM queries are filtered:
  DBAL goes around it, so business code never reads a DossierOwned table through DBAL.
- **`App\Security\DossierRouteListener`** (kernel.request, after the firewall): a route with
  `{dossier}` loads it, asks `DossierVoter::VIEW` - a refusal is a 404 - then enters its context
  and hands the controller its `Dossier $dossier` argument. It notes a student's visit (« dernier
  passage », every five minutes at most) and the first visit after a date move
  (`Dossier::$dateMoveUnseen`: the chip flashes once).
- **`DossierVoter`**: VIEW, EDIT, SET_DATE. A student's or a group's dossier: its student or
  members (VIEW, EDIT, never SET_DATE); the teachers of a class one of them is enrolled in **this
  school year** (everything, every year's dossiers - `DossierHolders::teachesThisYear()`); the teacher
  who distributed it (VIEW). A template: its author; its shares (VIEW, plus EDIT and SET_DATE when
  « modification »); the common library read by every teacher, changed by administrators. **No
  administrator bypass** for a student's dossier; a snapshot is never opened.
- **`DossierClock::today()`** is the date of the context's dossier; `DossierDates::move()` is the
  one door that moves it (a `DossierDateChange` row, append-only, and the audit trail).
- `Exercise` and monthly `Period`s are opened by `Exercises::open()` (bounds from the pure
  `PeriodPlan`: calendar months cut by the exercise's bounds, 1 to 24 months, no overlap).
- **Screens**: `/d/{dossier}` (dashboard), `/d/{dossier}/company` (Système d'information › Société,
  F10), POST `/d/{dossier}/date`. `templates/dossier/_layout.html.twig` is the PGI inside a dossier:
  `dossier_shell(dossier)` (`DossierShell`) gives the switcher (the student's dossiers by year; a
  teacher sees that student's), the date chip and its panel (`popover_controller.js`: day in full,
  exercise, period, the last three moves - never a real date - and, for SET_DATE, « Avancer la
  date »), and the teacher's ribbon (`Px:ContextBar`, violet; `tone="template"` gold). Child
  templates set `rail_current` and `dossier_title`; the shell's `view` exists only inside blocks.
- `fixtures/demo/company.yaml` is the demonstration dossier's first file (`DemoCompanyFile` checks
  it whole); the dossier grows there with the steps.

## Plan of accounts and journals (built at step 1.2a)

Lot 1, step 1.2a, held by code in `src/Service/Accounting/Chart/`, `src/Service/Accounting/Journal/`
and `src/Entity/Accounting/`:

- **Reference charts are data, `fixtures/pcg/`**: `charts.yaml` names each chart (code, regulation,
  `applies_from`, source, date read, `verified`) and its CSV (`numero;intitule;classe;niveau;verifie`),
  read whole by `ReferenceCharts` (a fault names its file and line). Three: **PCG 2026** (règlement
  ANC 2014-03 consolidated at 1 January 2026, i.e. 2025 plus regulation 2024-07: 1673, 16711, 16712,
  1682 created, 1675 and 16718/16748/16758 gone, ten labels changed - checked on the ANC's PDF),
  **PCG 2025** and **PCG antérieur**. `forExerciseStartingOn()` is the latest whose date has come.
- **A dossier's plan is a copy** (`ChartInstaller`, into an empty plan only): every reference account
  of three digits and more, **padded to six digits** (« 601 » → « 601000 »; no two collide), with
  `Dossier::$chartCode`. The one- and two-digit levels stay headings (`ReferenceChart::groupOf()`,
  « 60 · Achats (sauf 603) »), never accounts - **except four a dossier posts to directly** (step 10.Q,
  `ReferenceChart::DIRECT_TWO_DIGITS`): 310000 and 370000 (stocks), 530000 (caisse), 580000 (virements internes). A
  build's `chart` that still names one of them renames it (`BuildIndex::company()`), a second time is a duplicate.
  Plans already installed are left as they are. A plan still empty offers « Installer le PCG 2026 ».
- **`Account`** (DossierOwned): number of **6 to 8 digits**, class 1 to 8 (`AccountNumber::fault()`),
  label, `lettrable`, `collective`, origin (reference, created, imported). **Its class and its nature
  are read from the number, never typed** (`AccountNature::of()`: 512/514-517 are banks, 53 cash, 28,
  29, 39, 49, 59 depreciation…); lettrable and collective have defaults read from the number
  (`AccountNumber::isLettrableByDefault()`, `isCollectiveByDefault()`), only a class-4 account is
  collective. **A third party is not an account**: « 401SCIE » is a third party's code on a
  collective account (« Third parties » below) - an account number has digits only.
- **`AccountSheet` is the one door by hand** (check field by field, create, update, delete), every
  gesture in the audit trail (subject: the dossier). A number that subdivides no account of ≥ 2
  digits of the dossier's reference chart is refused at G and B, signalled at A, silent at 0
  (`Assistance`); an account already outside it keeps its number. An account a journal names as counterpart is not deleted and stays of its
  nature. Once it carries entries, see « Accounting engine » below for what it keeps.
- **`Journal`** (DossierOwned, `JournalSheet` the one door): code of 1 to 6 capitals or digits, type
  (`JournalType`), a counterpart account for bank (a bank account) and cash (a cash account) journals
  only, one à-nouveaux journal at most. A cash journal needs a 53… account the dossier creates (the
  PCG has 53 at two digits only).
- **The account picker** (`Px:AccountPicker`, `account_picker_controller.js`, design-ui § 4.6): a
  text field holding the number; from the second character, or on **F4**, the list
  (`AccountSearchController`, 50 at most, `nature=` narrows) grouped under the headings, typed digits
  in `<mark>`, ↑ ↓ Entrée Échap; Entrée moves to the next field. The search is `AccountSearch`:
  digits = start of the number, words = label without accents nor case - the plan's list uses it too.
- **Addresses**: `/d/{dossier}/accounting/accounts[/{number}]`, `…/journals[/{code}]`, `…/accounts/
  search`, `…/accounts/export.csv`, `…/accounts/import`. Screens under Comptabilité › Paramètres
  comptables (module tab), its views as `Px:Tabs` (`accounting/_settings_tabs.html.twig`).
- **CSV both ways** (`App\Service\Shared\Csv\CsvText`): written UTF-8 with a BOM, `;`, CRLF, `oui`/
  `non`; read with or without BOM, Windows-1252 recognised, separator guessed (`;`, tab, `,`), blank
  lines skipped, a header optional. `ChartImport` adds what is missing, updates existing accounts
  only when asked, and **writes nothing when one line is refused** (the report names each line).
  The import form posts outside Turbo (`data-turbo="false"`): the report is the answer to the post.
- The demonstration's own accounts and journals: `fixtures/demo/accounts.yaml`, `journals.yaml`
  (`DemoChartFile`); a demonstration account over a reference one keeps its origin under its label.
- **Guards of an account that carries third parties** (step 1.2b, `AccountSheet`, `ChartImport`):
  its « collectif » box stays as it is (their auxiliary codes exist because it is collective), its
  number keeps a nature their kinds accept, and it does not leave the plan.
- **An account number used as an array key becomes an integer** (« 512100 » is a numeric string):
  `$map['512100']` then reads, but PHPStan and `array_keys()` see ints and a strict comparison with
  the number fails. Look an account up by its number through the repository or a loop.

## Third parties (built at step 1.2b)

Lot 1, step 1.2b, held by code in `src/Entity/ThirdParty/`, `src/Service/ThirdParty/` and
`src/Controller/ThirdParty/`:

- **`ThirdParty`** (DossierOwned): code (« C0003 », 1 to 12 capitals or digits, unique; a new one
  gets its kind's letter and the next number, `ThirdPartyCode::next()`), kind (`ThirdPartyKind`:
  customer, supplier, employee, other), name, private person or not, SIREN and VAT number, address
  and contact, **structured payment terms** (`PaymentTerms`, embedded: `PaymentTermKind` + N days
  or day J; `dueDate($invoiceDate)` is the one reckoning, read at 2.7 - « 45 jours fin de mois » of
  the prepared data is « fin de mois + 45 jours »), payment method (`PaymentMethod`), a note.
- **Its account**: a collective (401000, 404000, 411000…) **with its auxiliary code** (« 401SCIE »,
  2 to 17 capitals or digits with at least one letter, unique in the dossier; left empty, one is
  proposed from the collective and the name, `AuxiliaryCode::suggest()`), or a general account
  (431000, 455100, 164100 for a lender) without one, or no account at all (a shop paid by card).
  The kind decides the natures accepted (`ThirdPartyKind::accountNatures()`). `ThirdParty::keepOn()`
  refuses an auxiliary code without a collective, or a collective without one.
- **`ThirdPartyRules::check()` is the one reading** of a third party, a pure function over three
  callables (the plan, who holds a code, who holds an auxiliary code): the fiche (`ThirdPartySheet`,
  audit trail), each CSV line (`ThirdPartyImport`) and the demonstration's file
  (`DemoThirdPartyFile`) go through it.
- **The account picker finds auxiliary codes**: when the text holds a letter and no `nature`
  narrows it, `AccountSearchController` adds a « Tiers » group (auxiliary code, name · collective)
  after the accounts - what the entry grid's Compte column takes (design-ux.md § 5.2, step 1.4).
  A third party on a general account is entered by its account.
- **Screens**: Comptabilité › Paramètres comptables › Tiers (`/d/{dossier}/accounting/third-parties`,
  filtered by kind and by `account`, searched by code, auxiliary code or name), the fiche
  (`…/{code}`, F10, delete in two steps; the due date of an invoice dated the dossier's date is
  shown), `…/export.csv` and `…/import` (header required, at least `code;nature;nom`; without a
  `compte` column a customer goes on 411000 and a supplier on 401000; one refused line writes
  nothing). Ventes › Clients and Achats › Fournisseurs (lot 2) will read the same entity.
- A form refused (422) focuses its first field in error (`focus_error_controller.js`, design-ux.md
  § 6.1), on the fiches of a third party, an account, a journal and the company.

## Accounting engine (built at step 1.3)

Conception § 5, held by code in `src/Entity/Accounting/`, `src/Service/Accounting/Ledger/`,
`src/Service/Accounting/Gateway/` and `App\Doctrine\LedgerGuard`:

- **`Entry`** (journal, exercise and period of its date, date, `document` - the « pièce », the FEC's
  PieceRef -, label, `EntryState` draft/validated, `number` at validation, `validatedOn` = the
  dossier's date then, `EntryOrigin`, `source` module, `reversalOf`) and **`EntryLine`** (account,
  third party, label, `debit`/`credit` in cents, due date, lettering `letter` for step 1.6). Both
  DossierOwned.
- **`Ledger` is the one door** (`LedgerDoorTest`: nothing else does `new Entry`/`new EntryLine` nor
  calls the entry's `ledger…` methods): `draft()`, `update()`, `discard()` (brouillard only),
  `validate(list)` / `validateDrafts(?journal, ?period)` (all or nothing), `reverse(entry, on)`.
  Each gesture is checked whole by **`EntryRules::check()`** (pure, four callables: journal, period
  at a date, account, third party; faults under `journal`, `date`, `document`, `label`, `lines`,
  `line.<i>.<field>`), recorded in the audit trail and **flushed by the Ledger itself** in one
  transaction; a refusal is `EntryRefused` (`errors` by key) and writes nothing.
- **An entry is balanced or does not exist**, drafts included (two lines at least, one positive
  side per line). A closed period or exercise refuses a draft, a validation and a reversal date.
- **Numbering**: at validation, per journal and per exercise, after `MAX(number)` read under a
  pessimistic lock on the journal row (journals locked in id order), in date then draft order;
  `UNIQUE(journal, exercise, number)`. Shown « ACH-2026-00012 » (`getNumberLabel()`).
- **Validated is final**: `LedgerGuard` (onFlush) refuses any change or deletion of a validated
  entry and of its lines (except `EntryLine::MUTABLE_WHEN_VALIDATED`, the letter), and any entry
  flushed unbalanced - whoever wrote it. A reversal is the mirror entry (same journal, document,
  lines swapped), validated at once, `reversalOf` set; once per entry, never of a reversal.
- **Third parties on lines**: a collective account's line names a third party with an auxiliary
  code whose kind accepts the account's nature (its own collective, or 416000/419100 for a
  customer); a general account's line may name only the third party kept on it (455100). A due
  date only on a lettrable account.
- **`App\Doctrine\ReferenceMemo`** keeps, for a request or a command batch, what the Ledger would
  read again at every entry (accounts by number, journals and third parties by code, the period of a
  day, analytic sections, the analytic catalogue): an entity answered again only while Doctrine
  manages it and it still fits, a miss never kept, the catalogue forgotten at a flush touching the
  analytic plan or an account, everything at a clear and between two requests. `validate()` loads a
  batch's lines in one query and locks it with one SELECT … FOR UPDATE. Never cache a lookup elsewhere.
- **`LedgerReader`**: every figure is an aggregate query over the lines - `accountTotals()`,
  `accountBalance()`, `thirdPartyTotals()`, `thirdPartyBalance()`, `movements()` (running balance),
  `trialBalance()`, `generalLedger()` - over a window of days and an `EntryScope` (validated only,
  or with the brouillard). The screens pass the start of the exercise (`exerciseStart()`): an
  exercise opens on its own à-nouveaux. No column holds a balance (`NoStoredBalanceTest`).
  `Totals::balance()` is debit minus credit; the `balance` Twig filter writes « D »/« C ».
- **`AccountingGateway::submit(dossier, EntryProposal)`** is the modules' door (`ModulesDoNotPostTest`:
  only `Service/Accounting/`, `Controller/Accounting/` and the demonstration name the Ledger). It
  applies `AccountingBehaviours` (Propose, LetEnter, Post - Post drafts in the brouillard, it never
  validates: lot 2's rule); `ProposeByDefault` answers until the missions (2.9). A module whose screen
  shows its proposal first (the pièces) asks `behaviourFor()`, then hands the student's entry to
  `record()`.
- **What carries entries keeps its shape**: an account with validated lines keeps its number and
  stays, with any line keeps its « collectif » box (the plan's import too); a journal with entries
  keeps its type and stays, with validated ones its code; a third party named on a line keeps its
  account and auxiliary code and stays (its import too). The F4 picker shows each account's and
  third party's balance at the dossier's date; the account fiche its balance; the third parties'
  list and fiche their « Encours ».
- `fixtures/demo/entries.yaml` (`DemoEntryFile`): the demonstration's entries, written through the
  Ledger by `DemoInstaller` (drafted, then validated, by batches that leave the unit of work): the
  opening balance (AN-2026-001, 67 lines, 459 260,31), then the first quarter (step 1.10a; January
  is operations-2026.md § 2.2 whole but its payroll, which the payroll module writes since review 4.7a,
  February and March are generated by the plan's
  `donnees/demo/script-de-preparation/trimestre.py`, which rewrites the file - edit the script, not
  the file; the balances of § 2.5 and § 4 are pinned by `DemoInstallCommandTest`).
- **Deleting a dossier** by SQL fails on the intra-dossier `RESTRICT` keys (journal → account,
  line → account…): `DossierEraser` (« Templates, library and the dossier copier ») deletes table
  by table in the reverse of the copier's order - never delete a dossier any other way.

## Keyboard entry (built at step 1.4a)

Lot 1, step 1.4a (design-ux.md §§ 4.4 and 5.2, design-ui.md § 4.8), held by code in
`src/Service/Accounting/Entry/`, `src/Controller/Accounting/EntryGridController.php`,
`EntryController.php` and `assets/controllers/entry_grid_controller.js` (+ `assets/entry_grid/model.js`):

- **Comptabilité › Saisie** (`/d/{dossier}/accounting/entry?journal=ACH&period=2026-01-01`, the
  rail's Comptabilité): the grid of a journal and a month - Jour · Pièce · Compte · Intitulé ·
  Libellé · Débit · Crédit · Échéance. The journal and month last entered are taken again (session,
  per dossier); `Alt+J` / `Alt+P` focus their selects. **The browser draws the grid** from the
  page's JSON (`grid`: the month's entries and the person's pending work; `lookup`: the plan and the
  third parties with their balances): nothing a keystroke needs asks the server - Sage's speed.
- **The Compte cell** takes a number (digits filter by start, the list of 8 under the cell, `Entrée`
  takes the first) or an auxiliary code (« 401SCIE », letters search codes and names); `F4` lists the
  whole plan by class (`←` `→`); `Alt+Inser` creates the account typed (POST `…/entry/account`,
  `AccountSheet`). A collective typed by number (419100) turns the Intitulé cell into the third
  party's. **`Entrée` goes to the next cell to fill** (a new entry's first line visits day and
  document; carried day, document and label are skipped; a complete line opens the next line, a new
  entry once balanced, pièce incremented); `Tab` visits every cell; `+` in an amount balances the
  entry; `Ctrl+D` copies the cell above; `Inser`, `Ctrl+Suppr` insert and delete a line;
  `Ctrl+↑ ↓` jump by entry; `Échap` closes the list, then undoes the cell, then offers to abandon the
  entry's changes (a bar inside the grid); `Ctrl+F6` leaves the grid.
- **What is typed is never an Entry until it balances**: each line left keeps the person's pending
  work (`PendingEntry`, one per journal, month and author, `PendingEntries` the one door, revision
  against stale tabs → 409) as `GridGroup`s; **F10** (`JournalGrid::save()`) writes to the
  brouillard every group the Ledger accepts and no blocking control stops (new → `draft()`, a draft
  changed → `update()`, a draft whose lines were all deleted → `discard()`), the rest stays pending
  and is drawn amber (« brouillon incomplet »). Leaving the screen with an unbalanced entry asks
  (keep it / delete it / stay). Others' pending work in the same grid is announced in a banner
  (the teacher sees the student's). A `PendingEntry` is DossierOwned: step 1.8 decides what the
  copier does with it.
- **`GridDrafts`** (pure) is the grid ↔ Ledger mapping: auxiliary code → collective + third party;
  the entry's label is its first line's; a purchase or sale line on a lettrable account naming a
  third party without a due date gets `PaymentTerms::dueDate()`; **a bank or cash journal's
  counterpart line is automatic** (one line on the journal's account balancing the lines typed,
  drawn read only; `linesOf()` strips it when an entry comes back to the grid).
- **`EntryControls`** (pure) at the dossier's assistance level (`AssistanceLevels`, see « Référentiel
  and assistance levels »; enum `AssistanceLevel` G/B/A/0): account unusual for the
  journal (`isUnusual()`), date outside the month or after the dossier's date, document already in
  the journal in the exercise. A at warning, G and B blocking (F10 and the validation hold the
  entry), 0 none. `JournalGrid::check()` runs EntryRules over an in-memory `GridContext` (one read
  of the plan, third parties, months and documents per request).
- **Ctrl+Entrée** (`JournalGrid::validate()`): F10, then the month's brouillard of the journal
  validated (all or nothing), but the drafts being changed and, at G and B, those a control stops;
  after the confirmation bar in place of the head's actions (design-ux.md § 6.2).
- **An entry's fiche** (`/d/{dossier}/accounting/entries/{id}`, the grid's mark column links to it):
  a draft is validated (confirmation bar, `confirm_bar_controller.js`), deleted (two steps), changed
  in the grid (`?entry=ID` focuses it) or duplicated; a validated one is reversed at a date (the
  dossier's by default) - « Contrepasser et ressaisir » also puts a copy in the grid - or duplicated.
  A duplicate is a pending group of the entry's grid (`JournalGrid::append()`, `?entry=-1`).
- JSON posts carry the CSRF token `entry-grid-<dossier>` in `X-Peyra-Token`; a closed month or
  exercise draws the grid read only and refuses every post (404).
- Pitfalls met: replacing the `tbody` that holds the focus fires `focusout` in Chrome - the
  controller sets `rendering` while it redraws; `bin/shot`'s `text:` step is split at commas
  (type « 3380.10 », not « 3380,10 »), and `+` is the key name for the plus key.

## Entry templates and guided entry (built at step 1.4b)

Lot 1, step 1.4b (design-ux.md § 3.2, « Modèles d'écriture », « Saisie guidée »), held by code in
`src/Entity/Accounting/EntryTemplate*.php`, `src/Service/Accounting/Template/`,
`TemplatesController`, `GuidedEntryController` and the F6 half of `entry_grid_controller.js`:

- **`EntryTemplate`** (DossierOwned): code (1 to 12 capitals or digits, unique), label, journal (FK
  `RESTRICT`: `JournalSheet::deletionRefusal()` names the templates), `base` (`TemplateBase`: the
  call asks the amount HT or TTC), `vatRate` (percent as exact decimal text, « 20 », « 5.5 » -
  `VatRate`; the template's author writes it, no rate in the code). **`EntryTemplateLine`**: the
  Compte and Tiers cells **as the grid types them** (text, not keys: an account number or an
  auxiliary code, looked up at each call - `TemplateSheet::faultOf()` says « À revoir » when one no
  longer resolves), label (`{mois}` becomes the entry's month), side (`EntrySide`), amount
  (`TemplateAmount`: HT, TVA, TTC, fixed, balance, to type), fixed amount.
- **`TemplateRules::check()`** (pure, four lookups) is the one reading: fiche, demonstration file;
  faults under `code`, `label`, `journal`, `base`, `rate`, `lines`, `line.<i>.<field>`. Two lines
  at least, one in a bank or cash journal, whose counterpart is never a line (the grid adds it);
  at most one balance line; a VAT line needs a rate above 0; the lines must balance, tried on
  1 000,00 at the template's rate, unless a line is to type or a balance line or the counterpart
  closes them. **`TemplateSheet`** is the one door (audit trail: `EntryTemplate*` actions).
- **`TemplateComputation`** (pure) is the one place HT, TVA and TTC are computed: from HT, TVA = HT ×
  rate / 100 rounded to the cent half up, TTC = HT + TVA; from TTC, TVA = TTC × rate / (100 + rate)
  half up, HT = TTC − TVA; a balance line takes what balances the others on the side that does it.
  **`TemplateCall::lines()`** turns a template into `GridLine`s for a date, an amount, a rate and the
  third party a collective typed by number asks (`asksThirdParty()`).
- **F6 in the grid** (and the head's « Modèle F6 »): the journal's templates (`grid.templates` in the
  page), filtered, Entrée; the amount and the rate when the template asks them; POST
  `…/entry/template` answers the lines, laid after the current entry's typed lines (a validated
  entry's call goes to the new entry at the end); the focus goes to the first cell still to fill
  (the third party of a collective, an amount to type), or to the next entry when it balances;
  nothing is written before the line is left (pending work, then F10). Échap goes back to the list,
  then closes.
- **Saisie guidée** (`/d/{dossier}/accounting/entry/guided`, gabarit F, the view « Guidée » next to
  « Par journal », `accounting/_entry_tabs.html.twig`): templates whose every line is computed
  (`GuidedEntry::offers()`), date, document, third party, amount, rate; the entry previewed in the
  Turbo frame `guided-preview` (`…/guided/preview`, refreshed by `guided_entry_controller.js` as the
  form changes), checked by `JournalGrid::check()` like the grid; F10 drafts it through the Ledger,
  then the page offers the next document. **Open at levels G and B, and always to a teacher**
  (`Assistance::opensGuidedEntry()`); a student at A or 0 gets a 404 and no tab, until a mission's setting
  (step 2.9). For whoever may EDIT the dossier.
- `fixtures/demo/templates.yaml` (`DemoTemplateFile`): LOYER, CBAIL, HONOR, ACHAT20, VENTE20,
  FRAISBQ2, REGLFOUR, installed by `DemoInstaller` through `TemplateSheet`.
- A Twig variable `{% set %}` outside a component's `<twig:block>` is not seen inside it: set it in
  the block (`_guided_preview.html.twig`).
- **Standard templates** (step 3.3): `fixtures/accounting/standard-templates.yaml` (constitution,
  capital, allocation of the result), read by `TemplateFile` like the demonstration's but naming
  its journal by its type (`journal_type`), installed by `StandardTemplates` into every new empty
  dossier (`TemplateFactory`) and into the demonstration. `StandardTemplatesTest` calls each on the
  PCG 2025 and 2026.

## Subscriptions (built at step 1.4c)

Lot 1, step 1.4c, held by code in `src/Entity/Accounting/EntrySubscription.php`,
`src/Service/Accounting/Subscription/` and `SubscriptionsController`:

- **`EntrySubscription`** (DossierOwned): label, template (FK `RESTRICT`: `TemplateSheet::deletionRefusal()`
  names the subscriptions that call it), the call's amount and rate (when the template asks an
  amount) and third party (when a collective line asks one, as the grid types it), day of the month
  (1 to 31, a day the month lacks is its last), first month, number of occurrences (1 to 120),
  document pattern (`{AAAA}`, `{MM}`, `{N}` the rank; `{MM}` or `{N}` required, 40 characters once
  filled), target (`SubscriptionTarget`: the grid's pending work or the brouillard) and the count of
  occurrences generated (column `generated_count`: `generated` is a MariaDB keyword).
- **`SubscriptionSchedule`** (pure) is when and what: `dateOf()`, `documentOf()`, `occurrences()`,
  `dueUntil()`, `next()`. **`SubscriptionRules::check()`** (pure, four lookups) the one reading; the
  brouillard asks a template whose every line is computed (`GuidedEntry::offers()`); once an
  occurrence is generated the first month is fixed and the count never drops below it.
  **`SubscriptionSheet`** the one door (audit trail, `faultOf()` « À revoir »).
- **`SubscriptionRun::generate(dossier, until, actor, now)`**: `until` is the dossier's date, never
  the clock. Each occurrence is `TemplateCall::lines()` then `JournalGrid::append()` (pending work,
  a person's own: a command generates into the brouillard only) or `JournalGrid::check()` +
  `Ledger::draft()`; one transaction per occurrence with the subscription's row locked, the counter
  moving with the entry (two tabs never make one twice). A refused occurrence (closed month, outside
  the exercises, a rule, a blocking control) stops its subscription there and says why
  (`SubscriptionOutcome::$faults`, shown as alerts above the list).
- **Screens**: Paramètres comptables › Abonnements (`/d/{dossier}/accounting/subscriptions`, next
  occurrence, « n à générer »; « Générer jusqu'au » the dossier's date, Ctrl Entrée after the
  confirmation bar that counts the entries by target), the fiche (`…/{id}`, F10; the call's fields
  follow the template chosen, `subscription_form_controller.js`; every occurrence listed with its
  state), `…/new`, `…/{id}/delete` (the entries it made stay).
- `fixtures/demo/subscriptions.yaml` (`DemoSubscriptionFile`): the rent (10 from March) and the
  leasing (30 from March), into the brouillard, generated up to the dossier's date at install -
  March's two are drafts of the demonstration.

## Consultation, search and brouillard (built at step 1.5a)

Lot 1, step 1.5a (design-ux.md §§ 3.2 and 6.6), held by code in `src/Service/Accounting/Consultation/`,
`ConsultationController`, `EntrySearchController`, `BrouillardController` and `App\Service\Shared\Export\`:

- **Comptabilité gains two module tabs**, Brouillard and Consultation (the editions come at 1.5b);
  Consultation has two views (`accounting/_consultation_tabs.html.twig`): « Compte ou tiers » and
  « Recherche d'écritures ».
- **Consultation of an account or a third party** (`/d/{dossier}/accounting/consultation?account=…`):
  `AccountStatements::subject()` reads what is typed - a number, an auxiliary code, a third party's
  code when it has none (« A0001 ») -; `statement()` reads its movements through `LedgerReader`
  (`movements()`, or `thirdPartyMovements()`: every line naming the third party, 411000 and 419100
  alike) over a `ConsultationWindow` - the exercise up to the dossier's date by default, a fault
  said and the defaults read - brouillard included or not (`scope=validated`). A window that starts
  after its exercise opened opens on « Solde au » the eve (`AccountStatement::$opening`); every page
  after the first opens on the balance carried (« Report », `page()`). A collective account shows
  each line's third party, a third party each line's account. The filter bar's picker submits on
  Entrée (`data-account-picker-submit-value`).
- **Recherche d'écritures** (`/d/{dossier}/accounting/entries`) is also the journal's interrogation
  (`?journal=ACH&period=2026-01-01`, the grid's « Interroger le journal »): `EntrySearchCriteria`
  reads state, journal, month (`period`) or `from`/`to`, account or third party, exact amount (a
  line's debit or credit), text (document or a label); `EntrySearch` pages entries newest first
  (the Date header sorts, `dir=asc`), counts and adds the whole filter, counts by state for the
  chips. Its value filters sit on a second line of the bar (`px-filters__values`).
- **Brouillard** (`/d/{dossier}/accounting/brouillard`): `Brouillard::rows()` checks each draft as
  the grid does (`JournalGrid::check()` in a context per journal and month): a fault or, at G and B,
  a blocking control makes it `blocked` - no box to tick, the reason in the label -; a draft the
  person is changing in the grid is held back like the grid's Ctrl Entrée does. `validate()` is the
  Ledger's all or nothing over the ticked drafts, the held ones counted (`BrouillardOutcome`). Chips
  count by journal and month; the pending work (not entries) is named above with its grid.
- **From the balance to the detail, and back**: every line leads to its entry with `?return=` the
  page's address (`ReturnPath::here()`, its own `return` dropped); the entry offers « Revenir »
  only to a path of the same dossier (`ReturnPath::of()`). The entry's accounts, the account and
  third party fiches, the encours and the balances lead to the consultation. **F5** in the grid
  opens the line's account in a drawer (`…/consultation/peek`, balance at the dossier's date and the
  last eight movements, « Consulter » with the way back to the grid).
- **Spreadsheet exports**: `ExportTable` (columns typed by `ColumnKind`: text, code, amount, debit
  or credit cell, day) and `TableExport::csv()` / `xlsx()` / `response()` (openspout 5, MIT). CSV
  amounts are « 1234,56 » / « -138,00 », XLSX amounts numbers formatted `#,##0.00` - the only place
  cents become a float, at the file's boundary -, codes text, days dates. `Px:ExportMenu` offers both
  (`…/export.xlsx`, `…/export.csv` with the list's filters, `data-turbo="false"`). `EntryExport` is
  one row per line. The plan's and third parties' CSV stay their import formats.
- `rows_controller.js`: Espace ticks the row's box; Entrée opens the row only without a modifier
  (Ctrl Entrée is the screen's engaging gesture). `px-u-fill` is the label cell that takes the room
  left and is cut there.

## Editions (built at step 1.5b)

Lot 1, step 1.5b (design-ux.md § 3.1, gabarit R; design-ui.md §§ 3.6 and 4.18), held by code in
`src/Service/Accounting/Edition/`, `src/Controller/Accounting/Edition/` and `templates/accounting/edition/`:

- **Comptabilité › Éditions**, a module tab with five views (`accounting/_edition_tabs.html.twig`):
  Journaux, Grand livre, Balance (générale), Balance auxiliaire, Balance âgée. Each is a screen
  (`/d/{dossier}/accounting/editions/<view>`), its PDF (`<view>.pdf`, « Aperçu PDF », inline, A4
  landscape) and its spreadsheet (`<view>/export.{csv|xlsx}`, `EditionExports`: one row per line,
  no subtotal). One controller per view, `EditionControllerTrait` for the scope, the kept
  parameters and the PDF answer. A state is never paginated (design-ux § 6.6).
- **`EditionWindow`**: an edition **holds in one exercise** (an exercise opens on its own
  à-nouveaux): the exercise of the dossier's date up to that date by default; a window across two
  exercises, a day no exercise holds, a bound that is not a day is said and the defaults are read.
  A window starting after the exercise opens on what each account carried the eve (`hasOpening()`,
  `eve()`). `upTo()` is the aged balance's (its exercise's first day up to a day).
- **`AccountRange`**: « Du compte » « au compte » are numbers or their start, both included (« 4 »
  to « 4 » is class 4); letters or a backwards range are said and the whole plan is read.
- **Readings**: `JournalEdition` (entries by journal in code order, by month, subtotals);
  `GeneralLedgerEdition` (LedgerReader's general ledger in the range); `TrialBalanceEdition` and
  `ThirdPartyBalanceEdition` return a `BalanceReport` - groups (a class, a kind of third party)
  of `BalanceLine`s: the eve's balance, the movements, the closing balance split into a debit and
  a credit column. **A total adds the debit balances and the credit balances apart**
  (`BalanceLine::of()`/`plus()`), never the net: the general total's two columns are equal when the
  books balance (the status bar says « Balance équilibrée »).
- **The aged balance** (`AgedBalanceEdition`, prepared for lot 2's follow-up): customers (debit owed
  to the company) or suppliers (credit owed by it), at a day. `AgedBalance::age()` is a pure
  function over a third party's lines: the balance is made of its **newest** lines on its side
  (payments settle the oldest first), the last one taken in part, each part in the `AgeBand` of its
  due date - the entry's date without one -: not due, 1-30, 31-60, 61-90, more than 90 days. No
  lettering needed; `LedgerReader::linesByThirdParty()` reads the lines.
- **Every amount leads to the consultation** of its account or third party over the state's window
  (`_drill.html.twig`, `.px-table__drill`: the figure keeps its ink, the link shows on hover and
  focus), `return` back to the state; the first link of a row is what Entrée opens.
- **PDF**: `templates/accounting/edition/pdf/*` extend `doc/_report.html.twig`, whose head is now
  `report_header` (a `ReportHeader` from `Editions::header()`, or an array for the gallery): the
  company left, the title centre on one line, on the right the exercise and the dossier's date then
  the period, the scope (« brouillard inclus » / « écritures validées ») and the selection; the
  student at the foot (`Editions::student()`, a student's dossier only). The margin boxes carry
  explicit widths (30 / 34 / 36 %): without them Chromium squeezed the title onto two lines.
  `doc.css` adds `px-doc__group`, `px-doc__subtotal`, `px-doc__dim`, `px-doc__entryhead`; a code
  cell stays on one line. Each PDF of the demonstration takes under a second (design-ux § 6.4's
  two seconds hold without a background job). **Past `EditionPdfVolume::MAX_LINES` (3 000 lines)** the
  journals and the general ledger are never sent to Gotenberg (a class's year, 15 000 lines, ran past its
  30 s): the PDF route answers 303 to the screen, which offers the same edition month by month (step 7.7).

## Global search (built at step 1.5c)

Lot 1, step 1.5c (design-ux.md §§ 2.1 and 4.4, design-ui.md § 4.6), held by code in
`src/Service/Dossier/Search/`, `App\Controller\Dossier\SearchController`,
`App\EventListener\RecentScreensListener`, `Px:CommandPalette` and `command_palette_controller.js`:

- **`Ctrl K` inside a dossier** (the student's and a teacher's in it): the top bar's trigger
  (`data-px-open="px-cmdk"`, `data-px-shortcut="Ctrl+K"`) opens a modal `<dialog>` at 12vh, 560 px; each
  key asks `GET /d/{dossier}/search?q=…&here=…` 150 ms after the last one, answered as the Turbo Frame
  `px-cmdk-results` (`target="_top"`). ↑ ↓ choose, Entrée opens (typed before the results came, it
  waits for them: « Ctrl K, ach, Entrée » opens the purchases' grid), Ctrl Entrée opens in a new tab,
  Échap closes and gives the focus back - a screen that redrew the element left is sent
  `px:focus-return` on the element's controller (the entry grid refocuses its cell). A line that is
  also a rail entry shows its Alt key, read from the rail. The teacher space has no palette yet (2.9).
- **`GlobalSearch::search()`** never leaves the dossier: empty field → the recent screens
  (`RecentScreens`, session, per dossier, five, completed by `SearchScreens::FIRST_SCREENS`); else, in
  this order, Écrans (`SearchScreens::screens()`, one line per journal's grid, the guided entry when
  `Assistance::opensGuidedEntry()`), Comptes and Tiers (F4's rules, `AccountSearch`/`ThirdPartySearch`, then
  ordered by `SearchRanking`, with their balance), Écritures (`EntrySearch::first()` by `EntryNumber`
  « ACH-2026-00012 », by document start, by a line's exact amount, over every exercise), Actions
  (`SearchScreens::actions()`, for EDIT only). An account or third party opens its consultation, an
  entry its fiche, both with `return` = `here` (`ReturnPath::of()`).
- **`SearchRanking::rank()`** (pure): a code typed whole, a code's start, the label's first word, a
  word's start (label or `terms`), a word merely held; null when it does not answer.
- **`SearchScreens` is the catalogue**: every screen a dossier gains is added there (route in
  `SCREEN_ROUTES`, label, path as `detail`, pictogram, `terms`); its key is the route
  (`app_accounting_entry:ACH` for a journal's grid), what `RecentScreensListener` records on a whole
  page (GET, 200, HTML, not a Turbo Frame) of a catalogue route. Pictograms named in PHP are checked by
  `GlobalSearchTest`, not `IconNamesTest`.

## Lettering and opening balance (built at step 1.6)

Lot 1, step 1.6 (design-ux.md §§ 3.1 gabarit X, 3.2, 5.3, 6.3), held by code in
`src/Service/Accounting/Lettering/`, `src/Service/Accounting/Opening/`, `LetteringController`,
`OpeningController` and `lettering_controller.js`:

- **A closed exercise's lines are history** (review 5.8): the lettering (`EntryLineRepository::findOnAccount()`,
  `findValidatedOnLettrableAccounts()`) and the payments' open items (`Payments`) leave them out - the next
  exercise's opening balance carries their open items. The demonstration's 2025 is one entry, `exercise_2025.yaml`.
- **A line is lettered by its letter and its date** (`EntryLine::$letter`, `$letteredOn` = the
  dossier's date, the FEC's EcritureLet/DateLet), both in `MUTABLE_WHEN_VALIDATED`. **Only a
  validated entry's line is lettered**: `LedgerGuard` refuses a letter on a draft's line (a draft is
  rewritten whole). **`Lettering` is the one door** (`LetteringDoorTest`: nothing else calls
  `letteringSet()`/`letteringClear()`): `letter()`, `unletter()`, `proposals()` and
  `letterProposals()`, each under a pessimistic lock on the account's row, the account's lines read
  again under it (`EntryLineRepository::findOnAccount(…, refresh: true)` - it never fetch-joins the
  entries then: refreshing an entry drops the lines it holds), the audit trail written
  (`LinesLettered`, `LinesUnlettered`), flushed in one transaction; a refusal is `LetteringRefused`.
- **A lettering belongs to a `LetteringKey`**: a lettrable general account whole, or a third party on
  a collective (401SCIE on 401000; Girard on 419100 is another key, `?on=419100` on the screen).
  Never across two keys, nor in a closed exercise.
- **Letters** (`LetterSequence`, pure): A…Z, AA… up to four, the next after the highest in use on the
  key; capitals for a group that balances, small letters for a partial one (Sage). Compare with
  `LetterSequence::same()` - MariaDB's collation ignores the case anyway, so never ask SQL to tell
  « a » from « A ».
- **`LetteringRules::decide()`** (pure): a total letter refuses the line, a partial one brings its
  whole group (completed under its letter, the smallest when two merge), debits and credits both,
  balanced or partial - partial only where `AssistanceLevel::blocks()` is false (A, 0).
  **`LetteringProposals`** (pure): by amount (equal amounts, oldest with oldest) and by document
  (same pièce, balanced). Délettrer refuses a group with a line in a closed period.
- **Screens**: Comptabilité › Consultation › Lettrage (`/d/{dossier}/accounting/lettering`): without
  an account, the keys with open lines (`LetteringBoard::rows()`); with `?account=401SCIE`, the
  face-à-face (`LetteringBoard::view()`, the template's variable is `face`: **the dossier shell
  already holds a `view`**), `all=1` shows the lettered lines, `auto=amount|document` previews the
  automatic lettering (`none` closes it; by amount by default at level G), `last=A` offers Ctrl Z.
  Espace ticks (rows_controller.js), Tab changes side (boxes and buttons are `tabindex="-1"`),
  Suppr délettre, Ctrl Entrée letters; the selection's sum is the browser's, the server checks all.
  POST `…/letter`, `…/unletter`, `…/auto` (CSRF `lettering-<dossier>`, EDIT). The consultation
  offers « Lettrer ». An account whose lines carry letters stays lettrable (`AccountSheet`,
  `ChartImport`).
- **À-nouveaux**: an entry of the opening journal is dated the first day of its exercise
  (`EntryRules`). The opening balance is typed in that journal's grid; Comptabilité › Saisie ›
  À-nouveaux (`/d/{dossier}/accounting/opening[?exercise=2026]`, `OpeningBalance::of()`) reads it by
  account and checks it: balanced - the new groups of the journal's pending work in the exercise's
  first month included, the one place it can be unbalanced -, validated, classes 1 to 5 only. Saisie
  always draws its tabs now (Par journal, Guidée when open, À-nouveaux).
- `fixtures/demo/letterings.yaml` (`DemoLetteringFile`): automatic letterings by amount, installed
  after the subscriptions (F0001, F0009, F0018). The copier (1.8) copies `letter` and `letteredOn`.

## Profiles and the dossier's trail (built at step 1.7)

Lot 1, step 1.7 (conception § 4; design-ux.md §§ 3.2 and 6.1), held by code in
`src/Service/Dossier/Rights/`, `App\Security\Voter\DossierRightVoter`, `App\Service\Audit\` and
`App\Controller\Dossier\{UsersController,AuditTrailController}`:

- **A member of a group's dossier has a profile** (`DossierMember::$profile`, `DossierProfile`:
  comptable fournisseurs, comptable clients, gestionnaire de paie, chef comptable; null = every
  right). **`ProfileMatrix::level()` is the one place the rights are written** (pure): rows are
  `DossierArea`s - the journals by type (`ofJournal()`: Achats, Ventes, Banque et caisse, Opérations
  diverses et à-nouveaux) and « Paramètres du dossier » (fiche société, plan, journaux, tiers,
  modèles, abonnements) -, levels are `AccessLevel` Closed < Read < Enter < Validate (Settings tops at
  Enter, « Modification »). A lettering is in its key's area (`ofLettering()`: a supplier with the
  purchases, a customer with the sales, else the OD). Readings (consultation, editions, brouillard
  list) stay open to every profile. A later module adds its area and its row: the `match` refuses a
  forgotten case.
- **`DossierRights`** reads a person's profile (`profileOf()`, memoised per request, reset in the
  worker) and words a refusal as design-ux § 6.1 does (« Votre profil “Comptable fournisseurs” ne
  permet pas de valider le journal de banque. », `Gesture`). Anybody who is not a group's member - the
  student of an individual dossier, a teacher, a command - has every right; DossierVoter still decides
  who enters.
- **The doors hold it**: `Ledger` (draft, update - old and new journal -, discard: Enter; validate,
  reverse: Validate; refusal under `journal`, or `entry.<id>` for a validation) and `Lettering`
  (Enter on the key's area) ask `DossierRights` whenever the actor is a `User`. **The screens ask
  `DossierRightVoter`**: `DOSSIER_SETTINGS` (a dossier: every settings screen and post, Alt Inser in
  the grid), `JOURNAL_READ` (a closed journal is not offered in the grid, Ctrl K, the guided entry;
  asking it opens the first one allowed), `JOURNAL_ENTER` (the grid's fields and posts, F6, the
  à-nouveaux), `JOURNAL_VALIDATE` (Valider / Ctrl Entrée, the entry's validation and reversal). The
  brouillard holds back what the person may not validate (`BrouillardRow::$refused`, « Hors de votre
  profil »). A grid the profile reads or does not validate says why above it.
- **Utilisateurs et droits** (`/d/{dossier}/users`, Système d'information): who enters and how far
  (`DossierUsers`: the student or the members with their profiles, the teachers of their classes
  this year, the distributor; a template's author and shares), then the matrix. In a group's dossier
  a teacher of the class (`DossierVoter::SET_DATE`) gives the profiles with F10 (`DossierProfiles`,
  one line of the trail per change). The member's profile is the violet chip of the top bar.
- **The dossier's trail**: `AuditTrail::inDossier(dossier, action, actor, summary, details)` stamps
  `dossier_id` (no foreign key: the trail outlives the dossier, and the copier of 1.8 never copies it),
  `dossier_date` (the dossier's date at the gesture), `actor_role` (teacher / student; null for a
  command) and `actor_profile`; `record()` throws on the subject « dossier ». **Piste d'audit**
  (`/d/{dossier}/audit`, read by whoever opens the dossier): newest first, the real time - the one
  place of the PGI it shows - and the dossier's date, the author (« Enseignant » chip, or the
  profile), the gesture, its sentence; chips by role, a gesture, words; `…/audit/export.{csv,xlsx}`
  (`DossierTrailExport`). Lines written before 1.7 have their dossier (migration) but no date.
- Both screens are in Ctrl K (`SearchScreens`), under the module tabs `dossier/_si_tabs.html.twig`.

## Templates, library and the dossier copier (built at step 1.8a)

Lot 1, step 1.8a (conception § 4; design-ux.md §§ 2.6, 3.3, 6.2), held by code in
`src/Service/Dossier/Copy/`, `src/Service/Dossier/Library/`, `App\Security\Voter\TemplateVoter`,
`src/Controller/Library/` and `templates/library/`:

- **`DossierCopier::copy(from, to, CopyKind)` is the one deep copy** (README of the plan, § 8):
  duplication now, then restore points (1.8b) and the distribution (1.8c). It copies into a dossier
  that holds nothing yet every table `CopyPlan` reads from the Doctrine mapping of the DossierOwned
  entities, each after the tables it points at, plus the company's fiche and the chart code
  (`Dossier::takeContentOf()`) and the files (`DossierFiles::copyAll()`). Per table, the rows go
  through a staging table keyed by their old id (`dossier_copy_stage`), then into the table in that order, so a
  copied row keeps its rank - never an `INSERT … SELECT` of a table into itself, which MariaDB buffers and reads
  back in no promised order (review 2.12a: a short row overtook longer ones, references took the wrong row): a reference into the dossier is
  rewritten through a temporary correspondence table (joined several times in one statement:
  MariaDB allows it, MySQL does not); a reference into its own table (`entry.reversal_of_id`) once
  every row is in; a column marked `#[DossierFileKey]` with its file's new key; a JSON column through
  its `ColumnRemapper` (`PendingEntryGroupsRemapper`: the grid's pending work names the drafts it
  rewrites). A reference outside the dossier (a person) is kept. DBAL, around the ORM and its
  guards: a copy reproduces, it changes nothing. A shape it does not know (a many-to-many, a second
  reference to a dossier, an id that is not a generated `id`) stops `CopyPlan`.
- **What a copy carries**: `CopyKind::Template` (duplicated or handed out) leaves a person's pending
  work behind (`CopyPlan::PENDING_WORK`), `CopyKind::Snapshot` (a restore point and the way back)
  keeps it. `CopyPlan::NOT_COPIED` names what no copy carries, with the reason: `DossierDateChange`
  (the date's history stays with the dossier). Members, shares and the audit trail are global: never
  copied.
- **`DossierEraser`**: `eraseContent()` empties a dossier of what a copy brings back (rows and files;
  its row, members, shares, date history stay) - the way back from a restore point; `deleteDossier()`
  deletes it whole, the trail kept. Both DBAL, in the reverse order, self-references set to null
  first. Entities of the dossier loaded before are stale afterwards: clear the entity manager in a
  command that goes on. `DossierCopierDoorTest`: nothing else calls `copyAll()` / `deleteAll()`.
- **The completeness test** (`DossierCopierTest`, `tests/Support/CanonicalDossierExport`): the
  demonstration plus what it lacks (a pending entry rewriting a draft, a reversal, a moved date, a
  file), copied, both exports compared - a reference written « table#rank ». It fails when a
  DossierOwned table holds no row in the source (add some to the demonstration or the test), when a
  copy differs, and when a column holds a file's key without `#[DossierFileKey]`.
- **The library** (Bibliothèque, rail entry `book-copy`; `/teacher/library`): « Dossiers modèles »,
  cards filtered by shelf (`TemplateShelf`: mine, shared with me, provided = the common library) and
  searched (`TemplateLibrary::cards()`, a fixed number of queries; uses = students' and groups'
  dossiers made from it), and « Partages » (given and received). A template's card is on `Dossier`
  (`libraryTitle` - the company's name when empty -, `libraryDescription`, `libraryLevel`
  (`TemplateLevel`), `libraryProcesses` (`App\Enum\Shared\BtsProcess`, P1 to P7, official
  wording)), changed through `TemplateCards` (DossierVoter::EDIT, a line of the trail).
- **Gestures**: « Nouveau dossier modèle » (gabarit E): an empty one (`TemplateFactory`: the fiche
  société - `dossier/_company_fields.html.twig`, `CompanyDraft::fromRequest()` -, the first exercise,
  the dossier's date, the reference chart, and five journals ACH, VTE, BQ on 512000, OD, AN), or a
  copy; « Dupliquer » (`TemplateDuplicator`: the author's own, `CopyKind::Template`, « (copie) »,
  origin = the template, no share); shares (`TemplateShares`: read or change, changed, taken back;
  colleague picked by `user_picker_controller.js` on `…/colleagues`); « Supprimer » (`TemplateDeletion`:
  a récapitulatif, then the title typed; the copies keep their content and lose the link).
  `TemplateVoter`: SHARE the author alone (nobody for the common library), DELETE the author or, for
  the common library, an administrator, DUPLICATE whoever reads it. `/teacher/library/{dossier}` of a
  dossier that is not a template answers 404.
- A template's ribbon (gold) goes back to its fiche in the library. The demonstration's card is in
  `fixtures/demo/company.yaml` (`library:`).

## Restore points (built at step 1.8b)

Lot 1, step 1.8b (design-ux.md § 4.9), held by code in `src/Service/Dossier/Restore/`,
`RestorePointsController`, `RestoringController` and `RestorationInProgressListener`:

- **`RestorePoint`** (global): the dossier, its frozen copy (a `Dossier` of kind Snapshot), name,
  author, real time, dossier's date, origin (manual / before a return), state (preparing, ready,
  failed). **`DossierRestoration`** (global): a return, running / done / failed. Ten points a dossier
  (`RestorePointRules`). Rights: `RestorePointVoter` - POSE with `DossierVoter::EDIT`, RETURN and
  DELETE with `DossierRightVoter::SETTINGS` too.
- **`RestorePoints` and `Restorations` are the doors**; the copy runs after the answer
  (`RestoreQueue`, `RestoreWorkListener` on kernel.terminate), under the dossier's lock
  (`RestoreRunner::lockName()`, the distribution will take it too), and
  `app:restore-points:advance` finishes what a stopped worker left. A return erases the rows and
  copies the point's back **in one transaction**; the files are copied in beside, and the ones no row
  names any more deleted after it holds (`DossierFiles::keys()`, `deleteKeys()`). The dossier's date
  never moves; the trail gains a line. After a return the entity manager is cleared.
- **While a return runs**, every GET of the dossier is redirected to `/d/{id}/restoring` and every
  other request answers 409. The shell subscribes to the dossier's private topic
  (`DossierLive::topic()`, cookie of the `subscriber` hub set by `dossier_live_url()`): `restoring`
  sends every tab to the waiting page, the others reach the screen as a `peyra:live` event
  (`live_frame_controller.js` redraws a frame; it also polls while a copy is under way).
- `DossierEraser::deleteDossier()` deletes a dossier's points (and their copies) first. Locks are
  in memory in the test environment (ParaTest processes share the project directory, not their
  ids). Twig resolves `point.ready` to a method `ready()` before `isReady()`: mutators are `mark…()`.

## Distribution (built at step 1.8c)

Lot 1, step 1.8c (design-ux.md § 4.2), held by code in `src/Service/Dossier/Distribution/`,
`App\Controller\Library\{DistributeController,DistributionsController}` and `templates/library/distribut*`:

- **`Distribution`** (global: template, title, author - null for a command -, class, mode, start date)
  and **`DistributionCopy`** (global: a student, or a group's name and members `{student, profile}`
  as JSON; its dossier once made; waiting / copying / ready / failed). `DistributionVoter::MANAGE`: its
  author alone, no administrator bypass; `TemplateVoter::DISTRIBUTE`: whoever reads the template.
- **« Distribuer »** (card and fiche of a template, `/teacher/library/{dossier}/distribute`): three GET
  steps carrying `DistributionChoices` (`class`, `pick[]`, `mode`, `group[id]`, `profile[id]`, `start`),
  then the POST of the récapitulatif. **`DistributionPlan::of()` is the pure rule**: on the first
  display everybody but those who already hold a copy of the template is ticked; default groups of
  about three as even as can be; a group of one, nobody ticked, a bad date stop it.
- **`Distributions` is the one door** (launch, make, fail, retry, moveDate, withdraw; audit trail
  subject `distribution`). **A dossier is made whole or not at all**, in one transaction: its row,
  `DossierCopier` (`CopyKind::Template`), a group's `DossierMember`s with their profiles, and its
  **« État de départ »** - a `RestorePoint` of origin `Start`, outside the limit of ten
  (`RestorePointRepository::countAgainstLimit()`), deleted by a teacher only; the files of a copy that
  stops go through `DossierEraser::deleteFilesOf()`.
- **Background**: `DistributionQueue` → `DistributionWorkListener` (kernel.terminate) → `DistributionRunner`,
  one copy per pass under the lock `Distributions::lockName($copyId)`, read again under it; a failure is
  logged, said on the line (« Relancer »), and the other copies go on. `app:distribution:advance` finishes
  what a stopped worker left. The progress page (`/teacher/library/distributions/{id}`) listens to
  `DistributionLive::topic()` (`distribution_live_url()`) and polls every two seconds while copies are pending.
- **« Distribuer » is idempotent** (step 7.7): the récapitulatif carries a key of its own (`launch`, 32 hex,
  UNIQUE `distribution.launch_key`); the same key sent again, even at the same instant (a lock per key),
  answers the distribution already made. `TransactionRetry` makes a deadlocked copy again up to six times,
  each wait longer than the last: two pages making copies at once used to lose three quick retries.
  A deadlock on a table's AUTO-INC lock reaches it as MariaDB's 1467 (« Failed to read auto-increment value »),
  not 1213: it is retried too (35 copies of an exam, step 6.5b).
- Moving the date of a distribution goes through `DossierDates::move()` dossier by dossier, for those the
  teacher may date (`DossierVoter::SET_DATE`: a teacher of the class this year); withdrawing deletes each
  dossier through `DossierEraser::deleteDossier()` (the copies detached first: the unit of work must not
  hold a dossier it deletes), after the title is typed - in one transaction, its dossiers locked first, made again after a
  deadlock (step 15.2): the class may be typing.

## Classe › Dossiers and the reset (built at step 1.8d)

- **`/teacher/classes/{id}/dossiers`** (`ClassDossiersController`, tab of a class next to « Étudiants »,
  `classes/_class_tabs.html.twig`): `ClassDossiers::rows()` - the class year's dossiers of its enrolled
  students, groups included, a fixed number of queries -, each line filtered by `DossierVoter::VIEW`, ticked
  where `RestorePointVoter::POSE` allows. **`RestoreBatches`** is the gesture on several dossiers through the
  one-dossier doors: `pose()` (one name, a full dossier counted) and `resetToStart()` (`Restorations::returnTo()`
  to the ready `RestorePointOrigin::Start` point, `RestorePointRepository::findStart()`; the safety point only
  where ten points leave room); a refusal never stops the others (`RestoreBatchOutcome`). The récapitulatif is
  `dossier/_start_reset.html.twig`, shared with the distribution's « Remettre à l'état de départ »
  (`/teacher/library/distributions/{id}/reset`, its ready dossiers the author may EDIT).

## FEC (built at step 1.9a)

Lot 1, step 1.9a (A47 A-1 du LPF, read on Légifrance on 2026-11-28), held by code in
`src/Service/Accounting/Fec/` and `App\Controller\Closing\FecController`:

- **Immobilisations et clôture › Clôture › FEC** (`/d/{dossier}/closing/fec[?exercise=2026]`, rail entry
  `closing`, `templates/closing/_layout.html.twig` - lot 3 adds its other tabs there), and
  `…/download`: a reading, open to whoever enters the dossier.
- **`FecExport::of(dossier, exercise)`**: the exercise's validated entries only (the brouillard is
  counted apart), the à-nouveaux first then by `validatedOn`, entry date, journal, number; UTF-8
  without BOM, tab, CRLF (`FecWriter`); `EcritureNum` is `getNumberLabel()`, `PieceDate` the entry's
  date until lot 2's documents carry theirs; named `SirenFECAAAAMMJJ.txt` (`FecFormat`).
- **`FecConformity::check(bytes, name, start, end)`** is pure and checks the bytes handed over: name,
  header (or Montant/Sens), zones, required zones, formats, paired zones, entries contiguous, one
  day, balanced, in the exercise, numbering without a gap per journal, chronological order of
  validation after the leading reprise. **`FecReader`** (tab or `|`, UTF-8 or ISO 8859-15, BOM
  dropped) is the reader the FEC import starts from.
- **Import into a new template** (step 1.9b, Bibliothèque › Nouveau dossier modèle › Depuis un FEC,
  `/teacher/library/new/fec`): `FecImport` checks the fields (`TemplateFactory::prepare()`), the
  file (`FecConformity::check()` without name nor sequence), reads it with the pure
  `FecImportReading` (rules in its docblock) and **rehearses the doors before writing anything**
  (`FecImportRehearsal`: ThirdPartyRules and EntryRules over the template built in memory), each
  fault on its line. Then (step 1.10b) `launch()` opens the template **hidden**
  (`Dossier::$importing`: DossierVoter refuses it, the library leaves it out) and records a
  `FecImportJob` (global, the file gzipped); the writing is **in the background**, `pass()` by
  `pass()` - set-up, 250 drafts, 250 validations, 100 letterings -, each one transaction under the
  job's lock (`FecImportRunner`), through the usual doors, the entity manager **cleared** between
  batches (entities loaded before are detached after). Passes run after the answer for 12 s at
  most (`FecImportWorkListener`: **PHP's 30 s `max_execution_time` counts kernel.terminate too**),
  again at each poll of the progress page (`/teacher/library/imports/{id}`, Mercure + polling), and
  by `app:fec-import:advance`. A pass that fails stops the import: « Relancer » or « Abandonner »
  (the hidden template deleted, the teacher's gesture). 10 000 entries at most (`MAX_ENTRIES`). The
  demonstration's FEC imported then exported again gives back the same bytes (`FecImportTest`).

## Sage exports (lot 8, from step 8.1)

- **`SageFecReading::read(bytes, fileName)`** (`src/Service/Mission/Sage/`, pure) is the only reader of
  a Sage export: `SageFecFile` (entries = journal + EcritureNum, or the regrouping by journal, day and
  PieceRef, `$regrouped`) or `SageFecRefusal` (a sentence saying what to export from Sage, its line).
  Its leniency (`;`, Windows-1252, Montant/Sens, decimal point, other date forms) stays there:
  `FecReader`/`FecConformity` are not loosened. An unbalanced entry is **read**, never refused nor
  mended - the deposit sets it aside (8.2). Sample exports in `tests/Fixtures/Sage/` (`-text`: bytes kept).
  A zone may be enclosed in double quotes (a spreadsheet's CSV), read as CSV unless that breaks the count.
- **A deposit is read only at the door**: `DossierRouteListener` answers 404 to any method but GET/HEAD on
  a `DossierKind::SageDeposit`, whatever the controller checks (`SageDepositScreenTest` walks every route).
  « Absente de l'export » counts only the copy's entries of an exercise the file reaches (`SageStartMatch`).
- **Correction (8.7)**: a copy of a mission on Sage is compared in the dossier of its latest deposit made (`SageDepositRepository::findLatestMadeFor()`), none = « non déposée », `compare()` null; entries only (no pièces, queries nor return), a third party counted on collective accounts only, both sides (`DossierComparison::thirdPartiesOn()`); a Sage mission's `MissionStart` also holds the copy's previous deposit (`MissionStarts::union()`).
- **Class batch (8.6)**: `SageDepositBatches` keeps the files a teacher sends at once from the follow-up (`SageDepositBatch`, one per teacher and mission, a new one replaces it, deleted when confirmed) and deposits each confirmed line through `SageDeposits::receive()`; `SageDepositBatchRules::guess()` (pure) proposes the student from the file name. `max_file_uploads = 100` in `10-app.ini`: PHP's default of 20 silently drops the rest of a class's files.

## Pièces (built at step 2.1a)

- **`Document`** (DossierOwned, `src/Entity/Document/`): nature (`DocumentType`), state (`DocumentState`:
  à traiter, en cours, comptabilisée, écartée), its file (`#[DossierFileKey]`, category `pieces`, PDF or
  picture: `Documents::policy()`), the dossier's date it arrived on, and its **read data** - third party,
  number, dates, order reference, VAT by rate (JSON of `VatLine`), three totals - **read, never
  computed**: `DocumentReadRules` (pure) checks their shape only, a faulty pièce keeps what it prints.
  `Documents` is the one door (deposit, read data; trail). Its entries are read, not linked: those whose
  pièce reference is its number (`EntryRepository::findByDocumentReference()`).
- Screens: Pièces › Boîte de réception (`/d/{dossier}/documents`, the rail's counter is
  `DossierShellView::$documentsToProcess`), `…/new`, the sheet `…/{id}` (`Px:Viewer`: a picture zoomed
  by the page, a PDF by the browser's reader in a frame; F7 lays it over the window), `…/{id}/file`
  (the private storage's one door, inline or `?download=1`). Ctrl K's group « Pièces ».
- **The generator** (step 2.1b, `src/Service/Document/Generator/`, teacher rail « Pièces »,
  `/teacher/documents/generator/{template}`, a template the teacher may EDIT): a purchase invoice
  described in data, checked by `InvoiceRules` and computed by `InvoiceCalculator` (both pure: VAT
  once per rate on its bases; the faults are digit swaps), printed in its supplier's look
  (`InvoiceCharter`: one of three `templates/document/invoice/` layouts, read from the code), then
  `Documents::generated()` - read data = what it prints. `Document::$generation` keeps the operation
  and its faults: answer key, no student screen shows it. The form is a GET (the preview's address);
  « Générer » posts, its token as the button's value.
- **Processing a pièce** (step 2.2a, `src/Service/Document/Processing/`, `PieceProcessing` the one
  door, module `AccountingModule::Documents`): the proposal is **kept on the pièce**
  (`Document::$proposal`, `PieceProposal`: GridLine-shaped lines + the fingerprint of the read data
  it came from), made by the pure `PieceProposals` when the pièce first has read data (arrival of a
  generated one, F10 on a deposit) and again only by « Reprendre l'écriture depuis les données lues »;
  the expense/revenue account is the one the third party's latest entry used
  (`EntryLineRepository::usualAccountOf()`), else left empty. The entry is checked by
  `JournalGrid::check()` (the grid's own rules and controls) and written through the gateway;
  `Document::$entry` links the pièce to it. `PieceControls` (pure) checks the read data by level.

- **Errors the teacher slips in** (step 2.2b, `src/Service/Document/Preparation/`, `PiecePreparation` the one
  door, « mode préparation » `/d/{dossier}/documents/{id}/prepare`, a template's open pièce, EDIT): the
  right read data and proposal are kept in `Document::$answerKey` (`AnswerKey`, third parties **by code** -
  JSON is copied as is, an id would point into the template) with each `SlippedError`; the wrong values are
  what the pièce's columns hold (`SlippedErrors::apply()`, pure), the proposal's `basis` reset so no banner
  tells. A doublon is a second `Document` whose `duplicateOf` names the first (the generator's too).
  `answerKey`, `duplicateOf` and `generation` are named only where `AnswerKeyStaysHomeTest` allows.
- **A fingerprint stored in a dossier never holds an id** (review 2.12b): `PieceProcessing::basis()`
  hashed the third party's id, a copy gives it another, and every pièce of a distributed dossier read
  « Les données lues ont changé ». Codes, numbers, values - what a copy keeps.

## Sales and articles (built at step 2.3a)

- **`SalesDocument`** is the whole chain (quote, order, delivery note, invoice, credit note: `SalesDocumentType`),
  `SalesDocuments` its one door: a draft is free; `validate()` numbers it under a lock on its `SalesSequence`
  (per type and year, never before the last numbered date) and **the entity then refuses any change** - an
  invoice is corrected by a credit note (`transform()`). Lines are JSON (`SalesLine`, article by code); figures
  are read by the pure `SalesComputation` (VAT once per rate), never stored. `fixtures/demo/sales.yaml` holds
  the articles and the numbering the books already used (next invoice FV-2026-0047).
- `Article` (Achats et stocks › Articles) is written by `ArticleSheet` under `DOSSIER_SETTINGS`; Ventes asks
  `SALES_READ` / `SALES_ENTER` / `SALES_VALIDATE` (area Ventes of `ProfileMatrix`).
- `type` is a prop of `Px:Button`: a page variable of that name is hidden inside one (the sales templates say `doc_type`).
- **Step 2.3b**: an order is invoiced in part by **deposit invoices** (type `deposit`, AC-, `transform()` with a
  percentage), which the final invoice deducts - read from its chain while a draft (`SalesDocuments::totals()`, never
  `$document->getTotals()` on a screen), **frozen** on it at validation (`SalesDocument::$deposits`). The cash discount
  (`cashDiscount`, invoice and credit note) is taken off each rate's base before its VAT. A validated invoicing
  document goes to the books through `SalesPosting` alone (entry built by the pure `SalesEntries`: 665000, 419100,
  445800 when `vatOnReceipts`); `linkEntry()` is the one write a validated document takes.

## Purchases (built at step 2.4)

- **The purchasing chain is the sales' document**: `SalesDocumentType` price request (DP-), supplier order
  (CF-), receipt (BR-), `side()` `purchases`; `customer` holds the supplier (`getThirdParty()`). Routes are
  `/d/{dossier}/{side}/…` (names unchanged: pass `side` to every `app_sales_document*` path), rights
  `PURCHASES_*` (area Achats). A receipt is only made from its order, on what is left (`SalesLine::$sourceLine`,
  pure `ReceiptProgress`, `Receipts`), one draft at a time. `Article::$purchasePrice` fills a purchasing line.
- **A supplier's invoice is a pièce**, matched by its read order reference (`PurchaseMatching`, pure
  `InvoiceMatch`): its lines join `PieceProcessing::controls()` before the mentions. Stock entries at the
  receipt wait for 2.5.

## Stocks (built at step 2.5a)

- **`StockMovement`** (entry, exit, transfer, adjustment; quantity three decimals, an adjustment's signed; a storage
  place as text, `MAIN_LOCATION` « Dépôt principal », and a transfer's destination) is written by `StockMovements`
  alone: by hand under `PURCHASES_ENTER`, and inside `SalesDocuments::validate()` for a delivery note (exits) or a
  receipt (entries at the line's net). **A stock never goes below zero** on any day, per place (`StockBalances`): a
  delivery note is refused while it lacks stock. Inventaire intermittent: a movement writes no entry (lot 3 books
  the variation).
- **Only an entry stores its value**: exits are valued by replaying the article's movements (pure
  `StockValuation`: CMUP after each entry, CMUP of the month, PEPS - `Article::$valuationMethod`), read by
  `StockReader` (fiche de stock, état du stock, list values). An article with movements keeps its method and stays.
- **A physical inventory** (step 2.5b, `StockCount`, `StockCounts` the one door, pure `StockCountRules`) counts one
  storage place at a day, a line per followed article (JSON, by code); uncounted keeps its stock. Validation
  (PURCHASES_VALIDATE) reads the theoretical quantities again under the articles' locks, checks everything, then
  writes one `Adjustment` per gap (`StockMovement::$stockCount`) and freezes them: a refusal must come **before any
  `persist`**, inside a plain connection transaction - `wrapInTransaction()` closes the EntityManager on a refusal.
- `BigDecimal` in Twig: write `x.isZero()` / `x.isPositive()`, never `x.zero` - Twig calls the static `zero()`.

## Bank, reconciliation and payments (built at steps 2.6a and 2.6b)

- **A statement is imported whole** (`BankStatement` + lines, amounts signed as the company reads them: positive = money in) by
  `BankStatements::import()` from CSV (`StatementCsv`: débit/crédit columns or one signed montant; the export writes
  `Date;Libellé;Montant`), or not at all; its days never overlap another statement of the journal.
- **`Pointings` is the one door of the reconciliation** (point, unpoint, G's proposals, the entry a line asks for through
  `AccountingGateway` - module Banking, pièce `RLV<n>-<pos>` -, validate, reopen), under a lock on the statement. A pointing holds
  **entries, not lines** (`BankPointing`: a draft rewrites its lines, its id stays); a group whose two sides no longer meet is read
  as broken (`ReconciliationRules`, pure: état, refusal, proposals). The à-nouveaux are never pointed.
- Rules (`BankRule`, `BankRuleMatch`) are proposed at G and B only; what each level does is `Assistance` (`proposesBankPointing`…).
- **Payments (step 2.6b): `Payments` is the one door** (record, delete, letter, remit cheques, remit a bill): a `Payment` names the
  invoices it settles by their **entry** (`PaymentAllocation`, with the VAT on receipts it moved 445800 → 445710, `PaymentRules`
  pure) and asks the gateway for its entry (module Banking, accounts in `PaymentEntries`: cheque received on 511200 until a
  `ChequeDeposit`, bill on 413000). Lettering goes through `Lettering`, once the entries are validated. The teacher's
  `StatementGenerator` writes a CSV from the books and hands it to `BankStatements::import()`, never a statement of its own.
- **Review 2.12a**: a supplier's bill (« effet à payer ») is a disbursement by `Bill` (401 → 403000 in an OD journal), paid at its
  due date by `remit()` with `BillRemittance::Payment`; a customer's bill remitted comes back unpaid by `Payments::dishonour()`
  (`Payment::$dishonouredOn`). `record()`, `deposit()`, `remit()` read what is left under a row lock, in one transaction with the
  gateway's entry; so do `SalesDocuments::validate()` (the document and its sequence read again), `PieceProcessing::post()` and the
  mission's hand-in. A gesture that may run twice at once locks its row and reads its state again under the lock.
- **Due dates (step 2.7)**: the échéancier (`DueSchedule`, `/d/{dossier}/{sales|purchases}/schedule`) reads a balance as the aged
  balance does (`AgedBalance::openParts()`), so both agree; the payment proposal (`PaymentProposals`, Achats › Règlements) reads
  `Payments::openInvoicesOf()` (unlettered, less allocations and what an adopted receipt left on 411700, keyed by third party **then** entry: an opening entry
  names many)
  and only approved invoices (`PaymentApproval`, « bon à payer ») reach its transfer order. `ThirdParty::$doubtful` is a marker only
  (`DoubtfulReceivables`).

## Missions (built from step 2.9a)

- **`Mission`** (global, `src/Entity/Mission/`): a teacher's, on a template (its pièces are the template's), with statement,
  tasks (JSON), activities aimed at (`Referential` codes), modules open (`MissionModule`), level, behaviour, guided entry.
  `MissionSheet` is its one door, `MissionVoter::EDIT` its author alone (404). Bibliothèque › Missions, `/teacher/library/missions/{id}[/tab]`.
- **Given to a distribution** of its template (`MissionAssignment`, due date real time, `MissionAssignments::give()`): the dossiers
  that distribution made play **the latest mission given** (`CurrentMission::of()`, memoised, reset after a gesture). Its
  settings are read there and nowhere else: `MissionBehaviours` (the `AccountingBehaviours` alias), `StudentAssistanceLevels`
  (student's own level, then the mission's), `Assistance::opensGuidedEntry($teacher, $mission)`, `MissionModuleAccess` (a closed
  module is not in the rail - `mission_opens()` -, not in Ctrl K, and its addresses answer a student 404 by
  `MissionModulesListener`; `MissionModule::ofPath()` maps an address to its module; a teacher reaches everything).
- **A pièce arrives on its `receivedOn`**: `DocumentRepository` shows a student's or group's dossier only the pièces whose day has
  come (a template shows all); Mission › Pièces sets the day (`Documents::scheduleArrival()`).
- **The answer key** (step 2.9b, `src/Service/Mission/AnswerKey/`, `AnswerKeys` the one door, Mission › Corrigé): the teacher plays
  the mission in a copy of the template of kind `DossierKind::AnswerKey` (theirs alone), « Enregistrer comme corrigé » reads it into
  `MissionAnswerKey` - the entries its starting state did not hold (`baseline` of fingerprints, `AnswerKeyReading`), the arrived
  pièces, the tolerances; the recorded shape is documented on the entity, for 2.11. Outside its door one asks `AnswerKeyStatus`
  (`AnswerKeyStaysHomeTest`).
- **The student's side** (`src/Service/Mission/Play/`): the banner and its panel (`dossier/_mission.html.twig`, Alt+M, the shell's
  `page_banner` block), tasks by key (`Mission::TASK_KEY`, never reused) ticked by the student or by the dossier
  (`MissionTaskCheck`, `MissionDetections`: « fait », never « juste »), `StudentMissions` the door of « Tâche terminée » and of the
  hand-in - a `RestorePointOrigin::Submitted` point outside the limit; `MissionProgress` (global) keeps both.
- **The live follow-up** (step 2.10, `src/Service/Mission/Follow/`, `/teacher/missions/{assignment}/follow`, the distribution's
  author's alone; Classe › Missions lists them): `MissionFollowBoard` reads the whole class in a fixed number of queries
  (`MissionDetections::forDossiers()`). A student's request in a mission's dossier is noted after the answer
  (`MissionActivityListener` → `StudentMissions::noteActivity()`, real times on `MissionProgress`, « bloqué » by the pure
  `MissionActivity`) and announced on `MissionFollowLive::topic()` with no name: each page reads its own view again. A comment
  is `MissionComment` (global, `MissionComments`); « Envoyer une pièce » is `PieceDispatch` (global), one dossier per pass
  (`PieceDispatches::deliverNext()`, a pièce the dossier already holds is skipped).
- **The compared correction** (step 2.11a, `src/Service/Mission/Correction/`, in AnswerKeyStaysHomeTest's list):
  `EntryComparator` and `PieceComparator` are pure over primitives (pairing by pièce then by third parties and total;
  lines compared as nets per account and third party; typed `Gap` / `PieceGap`, `signature()` for the view by error);
  `DossierCorrections::compare()` reads a dossier at its « Rendu » point, else as it stands, its entries being those
  outside its `MissionStart` (taken by `MissionAssignments::give()`: a chained mission compares from where it was given),
  else outside the answer key's `baseline`; entries are read by `EntryRows` (one query, held equal to
  `AnswerKeys::entryRowsById()` by a test). Only the teacher's correction screen (`MissionCorrections`) calls it; a
  student reads their gaps through `StudentCorrection` alone, after publication (AnswerKeyStaysHomeTest checks both).
  Only the decision is stored (`MissionAssessment`: a level per activity, a comment).
- **Payroll missions of the demonstration** (step 9A.14): `fixtures/demo/payroll_missions.yaml` (`DemoPayrollMissionFile`,
  format in the file's header): dated missions whose gestures carry their data - `hire` (an employees.yaml entry), `exit`,
  `payroll_month` (the « Éléments du mois » card as typed, read by `PayslipElementsRules`) - played by `DemoPayrollMissions`
  through the screens' doors only (EmployeeSheet, EmployeeExits, PayslipBook, PayrollPosting), never an entity written.
  Step 9A.15 shipped M4-A (`october`, 31/10) and M4-B (`hire`, 30/06), **one distribution each** (launch keys
  `demo-payroll-<key>-<class>`, `app:dev:dossiers`): two plays on one dossier's payroll would meet on the same months. A
  mission's `setup` (gestures, plus `terms` and the month's `propose: [S009]` = « Proposer le maintien ») is played in the
  answer key's copy, then `AnswerKeys::rebase()` makes it the starting state, and in every dossier before the mission is
  given (`MissionStart`): the months before the mission are no part of its answer nor of what is compared.
  A case brings its own file (`fixtures/cases/<slug>/payroll_missions.yaml`, step 9B.8), read by `app:dev:dossiers`
  through the case's installer (`DemoPayrollMissions::from()`); two optional keys: `class_level: second` (default first)
  and a card's `forced: {code: {base, rate, amount}}`, a line of the payslip forced by hand. Alvéole's (step 9C.8) are M1
  (`august`, second year) and the two halves of M2 (`resignation`, first year, dated 30/06; `hiring`, second year, 30/09),
  all on the case's first template: a dossier's date never goes back, so the months before are each mission's `setup`
  (a `terms` gesture also takes a `classification`).
- **Year missions of a case** (step 9B.9): `fixtures/cases/<slug>/year_missions.yaml` and `second_year_missions.yaml`,
  read by `app:dev:dossiers` through `DemoYearMissions::from()` / `DemoSecondYearMissions::from()`, one distribution each.
  A row may name its `template` (`first`, the à-nouveaux, or `year`), its `class_level`, a `setup` of gestures played
  like a payroll mission's, and the answer gestures `liquidation` (a typed VAT liquidation entry, euros in text),
  `sale` (a sales invoice made, validated and posted through the sales module's doors; `on_receipts` for VAT on
  receipts), `entry` (an entry typed to the brouillard: `journal`, `date`, `document`, `label`, `lines`), `post_invoice`
  (an invoice already made, posted by its number) and `inventory` (`cycles` posted from Travaux d'inventaire, `stocks` final values optional). A
  second-year mission takes `answer.gestures` and `plays[].gestures` beside its queries (step 9C.9: Alvéole's M3,
  foreign services and the DES, first year at 31/03 with `setup: [validate]`; M4, work in progress and margins,
  second year on the year template). Hautes-Fourmes' six (step 9D.C) and Le Panier des Sucs' six (step 9E.D) use all of it; each case's `missions.md` lists them.
- **E-invoicing missions of a case** (step 9B.9b): `fixtures/cases/<slug>/einvoicing_missions.yaml`, read through
  `DemoEInvoicingMissions::from()` on the case's year template (launch key `demo-einv-<hash>-<class>`); `class_level` optional.
  `invoice` is there only for the gesture that makes one (`on_receipts`). Gestures of step 9C.9b: `complete` (209 on each
  invoice a customer suspended), `deposit_first` (the oldest invoice to deposit only, a student's mistake). The 209, the 212
  and the credit note of an invoice the template deposited are compared since step 12.2 (see « Corrected by comparison »).

## Exam mode (from step 6.1a)

- **Domain `Exam`** (lot 6): `ExamSession` (a teacher's mission played by a class of the current year, its own
  `Distribution` made at the preparation - a fresh copy per candidate - and its own `MissionAssignment`), `ExamCandidate`
  (copy, extra time in percent, real-time facts), `ExamSuspension`, `ExamExtension`, `ExamEvent` (the exam's journal,
  `AppendOnly`): global, never copied. `ExamSessions` is the one door (prepare, update and extra time until the first start,
  delete before it), `ExamJournal` writes the journal for the doors only (`ExamDoorsTest`); `ExamSessionVoter::MANAGE` is the
  author's alone. Times are the server's, passed as `now`. `MissionAssignments::give()` refuses an exam's distribution;
  Classe › Missions hides the exam's mission; the distribution's « Retirer » screen sends back to the exam.
- A copy made or stopped is announced by `DistributionRunner` as `DistributionCopyFinished` (`ExamCopyListener` → journal).
- `User::$extraTimePercent` (Fiche étudiant › Aménagements, `StudentAssistance::setExtraTime()`) is only proposed at a preparation.
- **The time** (step 6.1b) is read, never stored: `ExamClock` (pure, epoch seconds; granted = duration + extra time rounded up
  to the minute + extensions; suspensions push the deadline; 5 s of grace for the candidate's write) through `ExamLocks` (one
  query per dossier and request, memoised, `ResetInterface`; `ExamLocks::timeOf()`). `ExamGate` (kernel.request, after
  `DossierRouteListener`) is the barrier: waiting page before the start, 409 for anybody's write but the candidate's while the
  time runs, 409 for every write once over; `DossierVoter` refuses EDIT and SET_DATE after the start but the candidate's EDIT
  while it runs. `ExamSessions::start()`, `ExamCandidates::submit()` and `ExamSettlements::settle()` take the session's lock
  (`ExamSessions::lockKey()`); the settlement only writes what the deadline decided (scheduled `app:exam:settle`). Every
  door that decides on the time refreshes the **session** under that lock, not only the candidate: a suspension or an
  extension another request wrote moves the deadline, and refreshing the candidate leaves the session's collections stale
  (step 6.5b, `ExamTimeTest` runs the rival request on a second kernel).
- A lazy association (a statement's journal, a payslip's employee) is read inside `DossierContext::within()`, never after it: the hand-in PDF died on it once (step 6.5c, `ExamHandInScreensTest`).
- **What an exam cuts** (step 6.1c): the session's level and behaviour come before the student's and the mission's
  (`StudentAssistanceLevels`, `MissionBehaviours`); guided entry is closed in an exam dossier
  (`CurrentMission::guidedEntryOpen()`, the one question the entry screens ask). `ExamConfinement` (kernel.request,
  priority 5) keeps a student whose time runs or is suspended inside `/d/{examDossier}`: a page elsewhere redirects to its
  dashboard, any other request 404; the envelope follows (static switcher, user menu reduced to « Se déconnecter », no
  restore points tab nor Ctrl K entry). Every door that acts on a candidate's dossier once started asks `ExamLocks`
  (`refusal()`, `sessionRefusal()`, `distributionRefusal()`, the sentences `STARTED` / `SESSION_STARTED`): restore points,
  restorations, batch reset, date moves, distribution date and withdrawal, erasing, impersonation (`ImpersonationRule`);
  comments and pièces never reach an exam; Classe › Suivi of an exam leads to its supervision. `ExamFrozenRoutesTest`
  walks every writing route carrying `{dossier}` on a frozen exam dossier: a new route is covered without being named.
  Tests prepare an exam with `Tests\Support\PreparesExam`. A door reached after the entity manager was cleared reads the
  lock by scalar query (`hasStartedInDossier()`), never by loading the session, which would re-manage a detached one.
- **Conducting it** (step 6.1d): `/teacher/exams/{id}/live` (`ExamSupervision`, a fixed number of queries, never the
  candidates' work) redrawn on `ExamLive::topic()` and every 30 s. The candidate's state request notes presence
  (`ExamCandidates::notePresence()`, conditional UPDATE, one write per 25 s); `ExamPresence` (pure) reads it and the
  resumptions - a silence of more than 90 s of the candidate's own time, journalled, offered back until an extension.
  `ExamSessions::extend()` / `suspend()` / `resume()` / `close()` are the doors (reason required; closing writes the never
  started absent and deletes nothing).
- **Productions and hand-in** (step 6.1e): `/d/{dossier}/exam/productions` lists, once the candidate's time is over, the PDFs the
  session expects (`ExamProductions`: the dossier's own routes at their default window, never a new computation); `ExamHandIn`
  makes the hand-in PDF on request (`/teacher/exams/{id}/candidates/{candidate}/rendu.pdf`, author only): a cover, then each
  production **asked of its own screen as a sub-request** inside `DossierContext::within()` (listeners skip sub-requests, so
  the dossier and its filter are entered by hand), then the saved SQL queries; a production too long, empty or failed becomes
  a page that says so. `exam_banner()` (Twig) puts « candidate · exam » in the header of every PDF of an exam dossier
  (`doc/_document`, `doc/_report`). A component's prop (`:rows`) shadows a template variable of the same name inside its slot.
- **Journal, correction, lifted freeze** (step 6.1f): `/teacher/exams/{id}/journal` (+ `export.{csv,xlsx}`, `.pdf`) reads the
  `ExamEvent`s through `ExamJournalReading` (filter by `?candidate=` / `?event=`, table for `TableExport`). « Corriger » is the
  ordinary mission correction on the exam's assignment, headed by the exam and the time granted; `MissionCorrections::publishRefusal()`
  refuses to publish the correction of an « Épreuve » (a mock exam's publishes like any mission's). `ExamSessions::unfreeze()` is the
  one door of « Lever le gel »: a `CopyKind::Snapshot` copy into a new student dossier of the candidate (title kept in
  `Dossier::$libraryTitle`, shown by « Mes dossiers »), only once their time is over, with a reason; the original stays frozen.
- **Demonstration and help** (step 6.5a): `app:dev:dossiers` seeds a finished E42 mock exam and a prepared E5 one in the
  second-year class (`fixtures/demo/exams.yaml`, `DemoExams`: every write through the screens' doors, the candidates' pages
  replayed against a clock that runs from three hours back, never a row written by hand); `app:demo:install` installs no exam.
  The teachers' article is `docs/aide/enseignant/faire-passer-une-epreuve.md`, the « ? » of every exam screen (`HelpTopics`).

## Référentiel and assistance levels (built at step 2.8)

- **The référentiel is versioned data**, `config/referential/bts-cg.yaml` (edition 2014: four exams,
  seven processes, 37 activities, 115 components, official wordings), read and checked whole by
  `App\Service\Shared\Referential\Referential`; a mission names an activity by its code (`A1.2`).
  `BtsProcess::label()` must stay equal to the file (`ReferentialTest`).
- **`App\Service\Shared\Assistance\Assistance` is the only place a level means something**
  (`Assistance::at($levels->for($dossier))`: runs controls, blocks, partial or proposed lettering,
  guided entry, account outside the chart). Never compare an `AssistanceLevel` case elsewhere:
  `AssistanceDecidesTest` refuses it. A new behaviour by level is a method there, with its row in
  `AssistanceTest`.
- **The level a dossier is worked at** is `StudentAssistanceLevels` (the `AssistanceLevels`
  service): the student's own level (`User::$assistanceLevel`, Fiche étudiant › Aménagements,
  `StudentAssistance` the one door, administration journal) - the owner's for a student's dossier,
  the working member's for a group's - else the mission's (step 2.9a), else « Avertissements ».

## Payroll settings (built at step 4.1)

- **Paie et social › Paramètres de paie** (`/d/{dossier}/payroll/items|bodies|establishment`,
  `App\Controller\Payroll\*`): the plan de paie (`PayrollItem`, « rubriques »: family, base,
  ceiling, a `PayrollRate` per side, conditions on status, headcount and bracket, the body and the
  `PayslipLine` of the clarified payslip a contribution is summed under), the collecting bodies
  (`PayrollBody`) and the establishment (`PayrollEstablishment`: headcount, work accident and
  mobility rates, working time). `PayrollItemRules` is pure; `PayrollItemSheet` adds the code, the
  body and **a regulatory value that reads at the dossier's date** - a rate the law fixes is never
  written in a rubrique, it names its key and path (`social.agirc_arrco.ceg`, `0.employee_rate`).
- **The standard plan is data**, `fixtures/payroll/standard-plan.yaml` (66 rubriques), installed by
  `PayrollPlanInstaller` into an empty plan; `StandardPayrollPlanTest` reads every value it names
  from `config/regulatory/2025.yaml` and `2026.yaml`. 2025's maladie and famille carry their full
  rate under `employer_rate`, like 2026, the reduced one beside it for the engine.
- **The area « Paie et social »** of `ProfileMatrix`: the payroll manager's and the chief
  accountant's, closed to the two accountants; screens ask `DossierRightVoter::PAYROLL_READ` (the
  rail hides the entry) and `PAYROLL_SETTINGS`.

## Employees (built at step 4.2a)

- **Paie et social › Salariés** (`/d/{dossier}/payroll/employees[/{matricule}]`, the rail's entry):
  `Employee` (civil status, NIR, contract type and dates, withholding rate; null = neutral rate) and
  **`EmploymentTerms`, dated**: job, classification, status, working time, monthly hours, base
  salary from a day on. The first terms start on the day of hire and follow it; each change is a
  row from its own day (UNIQUE employee + day), and the rows are the history. **Read the terms in
  force with `Employee::termsAt($day)`**, never the latest row; the hourly rate is read (salary ÷
  hours), never stored. Full time works the establishment's collective hours.
- `EmployeeRules` is pure; `EmployeeSheet` the one door (fiche, demonstration), audit trail
  included; « À compter du » = the day shown corrects, another day adds a row. A NIR's format and
  its agreement with sex and birth are checked, **never its key** (fictitious, key « 00 »).
  Writes ask `DossierRightVoter::PAYROLL_ENTER`. `fixtures/demo/employees.yaml`: S001-S011.

## Hiring formalities and the social portal (built at step 4.2b)

- **Salariés › {matricule} › Formalités** (`EmployeeFormalitiesController`): the DPAE, the contract
  PDF, the information and prevention visit's day, one affiliation per `PayrollBody`; **Salariés ›
  Registre unique du personnel** (`PersonnelRegister`, read from the fiches, screen and PDF).
  `HiringFormalities` is the one door (audit trail); `HiringChecklist` (pure) says where each stands -
  an employee hired before the dossier's first exercise is « Avant le dossier », not followed.
- **The simulated social portal** (`/d/{dossier}/payroll/social-portal/dpae/{matricule}`): the DPAE
  read from the fiche, checked by the pure `DpaeControls`, rejected with `PortalFault`s (code,
  motive, explanation at level G: `Assistance::explainsPortalRejections()`) and nothing kept, or
  accepted as a `HiringDeclaration` (frozen content, number, late or not) with the Urssaf
  affiliation that day. The grey frame is `templates/portal/_frame.html.twig` (+ `portal.css`),
  to `embed`: the tax portal and the DSN's filings reuse it. The delays are regulatory values
  (`social.hiring.*`, `HiringDelays`): **installing the demonstration needs `app:regulatory:sync`
  first**, and a test that installs it syncs.
- At G and B the fiche requires the DPAE's fields (`Assistance::requiresHiringDeclarationFields()`:
  birth place, hour of hire).

## End of contract (built at step 4.2c)

- **Salariés › {matricule} › Fin de contrat** (`EmployeeExitController`): the exit on `Employee`
  (`ExitReason`, notification day, last day), checked by the pure `ExitRules` (which reason ends
  which contract, a term on its day without notification) and written by `EmployeeExits` alone
  (audit trail); cancelled in two steps. **Present on the last day, `Departed` the next**
  (`stateAt()`); the register writes the day once it has come. `EmployeeSheet` re-reads the exit
  against a changed contract and refuses terms after it. The work certificate is a PDF
  (`JobPeriods`: same job merged). The reçu pour solde de tout compte and the France Travail
  attestation read payslips (the second comes from the end of contract reported, step 13.3).

## Payslip engine (built from step 4.3a)

- **`PayslipCalculator::calculate(PayslipInput): Payslip` is a pure function** (`src/Service/Payroll/Engine/`):
  the employee on the day (`PayslipEmployee::at()`), the month's elements by rubrique code
  (`PayslipVariables`, `PaidLeave`), the `RegulatorySnapshot` of the payslip's day and the plan's
  `PayrollItemSpec`s. No database, no clock, no rate in the code: a rubrique says its base and the
  source of its rate. Every `PayslipRow` carries its `PayslipExplanation` (formula, origin of the
  base and of the rate, regulatory `PayslipSource`).
- **A line's amount is its printed base × its printed rate, half up to the cent**; the hourly rate
  is the contract's at four decimals, a premium applied to it then rounded to four. The mensualised
  salary is the exception: its amount is the contract's salary. **Overtime and complementary hours
  (rate `hourly_rate_premium`) are paid on the hourly rate that counts the month's benefits in kind**
  (rubriques marked `benefit_in_kind`, as the payslip pays them, a forced value included):
  (salary + benefits) ÷ monthly hours, at four decimals, then the premium; an absence, the paid
  leave and the sick pay stay at the contract's rate. Tests: `tests/Service/Payroll/Engine/`,
  reference payslips worked out by hand (`StandardPlanFixture` reads the plan and the millésimes).
- **Contributions** (step 4.3b, `PayslipContributions`): `PayslipInput` also takes the
  `PayslipEstablishment` (headcount, AT and mobility rates, collective hours). **Each share is rounded
  on its own, rubrique by rubrique**; a line of the clarified payslip is their sum
  (`Payslip::lineTotal()`), never base × summed rate. Brackets, the CSG abatement and the reduction's
  parameters are numbers in `config/regulatory/` (`social.ceiling_brackets`, `social.csg_abatement`);
  a rate whose value carries `<rate>_reduced` + `reduced_rate_threshold_smic` is 2025's reduced rate.
- **The general reduction has one formula per millésime**, chosen by `social.general_reduction.regime`
  (`rgcp` → `GeneralReductionRgcp`, `rgdu` → `GeneralReductionRgdu`): a new millésime's formula is a
  new class and a new regime value, never an `if` on the year. Monthly, against the January SMIC of
  reference (`smic_monthly_reference`) prorated and raised by the overtime hours; `DecimalPower` gives
  the RGDU's ^1,75 without a float.
- **Net and year to date** (step 4.3c, `PayslipNet`, `PayslipTotals`, `WithholdingTax`): `PayslipInput`
  takes the year **before** the payslip (`PayslipYearToDate`: gross, ceilings, SMIC of reference,
  reduction made, exempt overtime, net taxable - the caller sums the year's earlier payslips) and
  `Payslip::$yearToDate` gives it back **after**. With it, brackets and the general reduction are
  regularised over the year (a month's tranche 2 or reduction may be negative). **The CET is due on the
  whole year's pay as soon as the year's gross passes the year's ceilings** (step 9B.10b,
  `PayslipContributions::wholeYear()`): the month it passes them catches up, a month it goes back under
  gives back, always less what the payslips already charged (`PayslipYearToDate::$charged`, base per
  rubrique, read off the frozen payslips by `PayslipSnapshot::chargedBases()`). Net social excludes
  the employer's health and provident shares (R844-1 II, since 2024); net taxable adds the employer's
  **health** share only. A gross rubrique `benefit_in_kind` is taken back off the net by 4000.
  **A fixed-term contract of two months at most, date to date, with no rate sent** has the dated half-SMIC allowance taken off the
  tax's base, its first two months only (`ShortContractAllowance`, step 14.1; `PayslipTotals::withholdingBase()` is what the tax is read
  on, `netTaxable` stays whole). `Employee::$contractInitialTerm` (« Terme initial ») is for a renewed contract or an imprecise term.
  Reference payslips: `tests/Service/Payroll/Engine/reference/bulletins_4_3c.py`, a decimal script
  that never reads the repository - extend it, never copy an expected amount from the engine. Under an agreement:
  `reference/revue_conventions.py` (section 3222, step 9A.16, its own values with their address), checked by
  `IndependentAgreementRecalculationTest`.
  The Alvéole case (1486) has its own, `reference/bulletins_1486.py` (step 9C.10): its 167 payslips of 2026, twenty of them
  checked by `AlveoleYearTest`.
- **An incomplete month** (step 4.3d, `PayslipMonth`, `PayslipPresence`): the month is the payslip's
  day's; `PayslipEmployee` carries the hiring and last days, `PayslipVariables::$unpaidDays` the whole
  days paid nothing. The ceiling is prorated on calendar days, the SMIC of reference corrected by salary
  due ÷ whole-month salary. **Absences are recognised by their base, never their code**: the salary is
  `contract_hours`, an absence `entry_exit_days` or subtracting `entered_hours` at the hourly rate, the
  sick pay `sick_pay` (hours as quantity, daily allowances as amount, on the same code).
- **The apprentice and the end of a contract** (step 4.3e): `PayslipApprentice` (regime by the contract's
  start, `social.apprentice.exemption`) shrinks the employee's base of the rubriques with a regulatory employee
  rate - `PayslipRow::$employeeBase`, the employer's base unchanged - and the CSG base; `PayslipNet` exempts the
  net taxable within the annual SMIC (`PayslipYearToDate::$apprenticeExempt`). The fixed-term indemnity (1500)
  and the compensatory leave (1320) are computed after the month's gross; `PayslipSeverance` is the one reading
  of a dismissal or conventional termination indemnity.
- **Ruptures, notice, retirement** (step 4.8a): `PayslipSeverance` reads every indemnity of rupture by the exit's
  reason and `ExitGround` (faute grave or lourde: none; a fixed-term contract broken by the employer: damages to the
  term and 1500); **the part subject to contributions is gross pay** (`PayrollBase::isSeveranceGross()`: 1510, 1520,
  1530), out of the CSG's abated base, the exempt part an item not subject; the net taxable counts the part subject to
  income tax less its deductible CSG. A notice the employer waived keeps `exitOn` at the notice's end and pays its
  days as 1240/1340. A plan installed earlier gets the standard rubriques it lacks by code
  (`PayrollPlanInstaller::installMissing()`), never touching one already there; `payroll_item.base` is 20 characters.
- **Sick pay, two periods** (step 4.8b): each period is its own rubrique on the base `sick_pay` (1220 at 90 %, 1225 at two
  thirds, `social.sick_pay.employer_complement` › `second_period_rate`, written 66,666667 % so that the hourly rate at four
  decimals is exactly two thirds); hours and daily allowances are entered per period, the engine reads neither seniority nor
  waiting days. Code that reads « the » sick pay reads every rubrique of that base (`PayslipPresence::isSickPay()`).
- **The method of the absences** (the user's decision of 2026-12-08, `AbsenceMethod`): every payslip names the hourly rate
  an hour of absence (an absence rubrique, 1300 the paid leave taken, 1210) comes off at **and** the salary kept for it is
  paid at (1310's maintien, 1220/1225/1226) - `real_hours`, salary ÷ the month's working days Monday to Friday less the
  public holidays, all taken as days off (`WorkingDays`; one worked is rubrique 1150), × a day's hours (`PayslipMonth::realHours()`, `SickPayMonth::dailyHours()`), or `average_hours`, the
  contract's hourly rate. The card's list (under « Jours entiers d’absence sans aucun versement ») starts a new payslip on
  `real_hours`; **elements stored without `absenceMethod` are read as `average_hours`** (`AbsenceMethod::BEFORE_THE_CHOICE`),
  and so is anything built in code without one (`PayslipVariables`, `PayslipElements`, the demonstration's payslips), so no
  earlier payslip ever calculates differently. The compensatory leave (1320), the days outside the contract and the notice stay
  as they were. The payslip prints its method faintly at its foot, on screen and on paper (`AbsenceMethod::watermark()`).
- **The payslip of the month** (step 4.4a, `src/Service/Payroll/Payslip/`): `MonthlyPayslip` keeps the elements
  entered (JSON, `PayslipElements`) and the state, **never the lines**: the screen asks the engine at every
  reading. `PayslipBook` is the one door (month paid, employees of the month, engine input on the month's last
  day, `record()`); the card's fields come from the plan (`PayslipElementFields`, by base, never by code). In a
  payroll template never name a variable `view`: the shell's `DossierShellView` already is.
- **Changed by hand, validated, closed** (step 4.4b): what is changed on a payslip is `PayslipAdjustments`
  (removed, added, `PayslipForcing` per code), an **engine input** applied where each line is made so that
  what follows reads the forced value; the general reduction is never forced. `PayslipLineCells` is the grid
  (open cells, typed vs shown, `removable()`). A line drawn as base × rate must recalculate when either is
  forced: 1520 carries the salary and the number of months (`PayslipSeverance::$salary`/`$months`), left out
  when four decimals cannot say the months exactly. What is forced on 1520 or 1530, wholly subject and taxable, is
  what their CSG (2830) and the net taxable stand on (`PayslipSeverance::asPaid()`, review 9B.R1); 3100, 3110 and 3120 forced
  likewise, their exempt part, CSG and L137-12 contribution worked out again from what is paid (step 12.1). A line of indemnity
  added by hand counts with the one calculated, all read as one (`PayslipSeverance::together()`, review 15.R); with nothing calculated the
  legal amount is zero, so all of it bears the CSG. Validated, a payslip is **frozen** (`PayslipSnapshot`, the whole
  Payslip in JSON, its agreement, forfait and, since step 12.2, its header's job, status and classification: `PayslipEmployment::of()`,
  the fiche for a payslip validated before) and only that is read again; the year to date is the sum of the validated payslips' month
  figures. The month paid is the one after the last `PayrollMonthClosure`, else the dossier's date's. The
  « de / d’ » before a month is `of_period` (`FrenchFormat::ofPeriod()`).
- **Levels of the payslip** (step 4.4c, realigned at review 4.7a): at G, B and A the tool calculates from the elements
  the student enters (`Assistance::calculatesPayslip()`), and the « Contrôles » card (`PayslipControls`, pure: SMIC or
  apprentice minimum, ceiling, general reduction, cells forced that differ from the calculation - `PayslipEntryCheck`
  gaps) blocks the validation at B, signals at G and A; at 0 only, every open cell is typed, shown empty until then
  (`PayslipEntryCheck` `typedByStudent`), nothing compared. A forced value equal to the calculation moves nothing
  (`PayslipForcing`). What a validated payslip read (the employee, the terms, the exit) no longer moves
  (`ValidatedPayslipLocks`, in `EmployeeSheet`/`EmployeeExits`); the last payslip's card is `LastPayslipEntries`; the
  reçu pour solde de tout compte reads it (`FinalSettlement`).
- **States and entries** (step 4.5, `src/Service/Payroll/Statement/`): every payroll state and entry reads the
  **validated** payslips only (`PayrollStatementsReader`, frozen snapshots), each line put where it goes by the pure
  `PayrollAllocations` (the general reduction cut into its Urssaf and pension shares); accounts come from the item
  (`PayrollItem::$account`) and the body (`owedAccount()`, `employerChargeAccount()`), else `PayrollAccounts`. The entries
  are the pure `PayrollEntries`, handed to `AccountingGateway` by `PayrollPosting` and found again **by their pièce**
  (`PAIE-2026-03`, `VIRSAL-…`, `COT-…`; a pièce standing is never proposed again); a module takes its entry back with
  `AccountingGateway::withdraw()` (draft deleted, validated reversed). `PaidLeaveProvisions::at()` is the provision for paid leave.
- **Declarations** (step 4.6, `src/Service/Payroll/Declaration/`): the DSN read on the validated payslips (`DsnPreparation`,
  pure, with its checks, which a construction reads: **never add one**; screen and PDF). The withholding
  tax is paid back like a body's contributions (`PAS-2026-03`, from the account the plan's tax rubrique credits); every payment
  falls due at `social.dsn.due_day` (`SocialDueDate`, by headcount); the échéancier social reads their pièces (`SocialSchedule`).
- **The DSN filed on the simulated social portal** (lot 13, step 13.1, `src/Service/Payroll/Filing/`, `SocialFilingController`,
  `/payroll/social-portal/monthly/{month}` and `/filings/{number}`): `SocialFilings` is the one writer, under the dossier's lock -
  the page sends the last filing it showed, so two clicks make one. A `SocialFiling` is append-only: its `content`
  (`MonthlyFilingContent`) freezes **all** the declaration says, matricules and numbers, never a database id, so that the technical
  file can be written from it later; read a filing there, never on the fiche. « Replaced » and « late » are read, never stored, and
  a month nobody filed is only « Non déposée », however late. `MonthlyFilingControls` (pure) is the closed list of anomalies
  (`SocialAnomalyCode`, R blocking, A told): a sentence names who and what, **never the amount or date to find**. At G and B they
  show first and a blocking one stops the deposit; at A and 0 it leaves and the rejection is kept
  (`Assistance::previewsSocialAnomalies()`, `linksSocialCorrections()`). Replaced until the eve of the due date. No entry is passed.
- **Events reported** (step 13.2, `SocialEventController`, `/payroll/declarations/events` and `/payroll/social-portal/{sick-leave,return,contract-end}`):
  same entity, same writer, same numbers. `SocialEventReader` builds a `FiledEvent` from the fiche, the exit and the validated payslips; an end of contract
  (`FiledContractEnd`) freezes everything the attestation and the technical file read. Due `social.dsn.event_due_days` working days later (`WorkingDays::after()`).
  A filing accepted stands when the exit is cancelled or the payslip un-validated: the screens say what changed (`SocialEvents`), the DSN of the month stops repeating it.
  **No sentence nor field gives the date expected**, and « À signaler » (`UnreportedEvents`, G and B) only names what the student recorded, never an older month.
- **France Travail attestation** (step 13.3, `FranceTravailAttestation`, pure; `…/filings/{number}/attestation.pdf`): read from an accepted end of
  contract's frozen content and nothing else - no pay calculated, no fiche read; a month without a payslip is said, never filled in; a replaced filing
  keeps its own, marked. The window is 25 months, 37 from the age of 55 (Unédic, notice DAJ 1250, March 2025; 53 before 1 April 2025). Peyra's own sheet, never the official form; « Simulation pédagogique, sans valeur » on the screens and on every page.
- **The technical file** (step 13.4, `src/Service/Payroll/Filing/Neodes/`, `SocialFilingFileController`, `…/filings/{number}/file` and `file.txt`):
  the norm is NEODeS P26V01. `NeodesFiles` writes a filing's **frozen content only** into a `NeodesFile`, the one list the page, the preview before the
  deposit (G and B, no download) and the bytes (Latin-1, CR-LF) come from. A rubrique exists only if `NeodesRubrics` names it, with its place per nature
  copied from the usages table: `NeodesWriter` throws on any other, and `tests/Fixtures/Payroll/dsn_p26v01.tsv` holds the norm's own order, lengths and
  patterns against which every file is checked. **Never write a rubrique that was not read in the cahier technique**: what Peyra does not hold is said by
  `omit()`, in plain words. An amount is the payslip's; only the Urssaf's and the DGFiP's payments are rounded to the euro, in the file alone.
  One is not printed on the payslip: « Montant net versé » (`S21.G00.50.004`), which the norm defines from the net taxable (`NeodesPay::paid()`).
  **Never a real DSN**: `PEYRA SIMULATION`, sending code `01` with no path to `02`, `SIMULATION-…` names, no network call (`NeodesFilesTest`).
  The monthly screen and its PDF print the same numbers (`_dsn_blocks.html.twig`), checked against `NeodesRubrics`.
- **Compared, ticked, followed, taken away** (step 13.5): `SocialFilingRepository::findHeads()` is the one reading across dossiers - never the content, one query for
  a class - and `SocialFilingHeads` (pure) says what is in force, replaced, rejected with no follow-up. The answer key keeps the facts of its accepted filings
  (`SocialFilingFacts`, those of the starting point apart); null, a key of before, compares nothing. `SocialFilingComparator` (pure): filed or not, in time or not - the day of the
  **first** filing of a chain of replacements -, the days typed; **never an amount**; a rejection and a filing beyond the key are told without counting. It weighs on P4's proposals only, the
  student is only told that the teacher reads their filings. Tasks `dsn_filed` and `event_reported` (`SocialFilingDetections`) say « fait » (an event rejected for the wrong employee is answered by the one accepted next, `isTakenUp()`), and count a **student's** filing only: a copy keeps its
  template's filings under whoever made them. Classe › Déclarations has a third card (`ClassSocialFilings`); an archive has `paie/DSN/` once a filing was accepted, and nothing otherwise.
- **The four missions of the DSN** (step 13.6), in the same `payroll_missions.yaml` files: `dsn` and `fixed-term-end` (Vasseur), `sick-leave` (Trois Rivières), `rejected-dsn`
  (Alvéole). Four gestures more, read by `DemoPayrollMissionFile`, played by `AnswerGestures` through `SocialFilings` and `EmployeeSheet`: `nir`, `dsn` (`month`), `event` (`nature`,
  `number`, dates) and `replace` (a `dsn` or an `event` over the one in force). A rejection fails the installation unless the gesture says `rejected: true`. Not opened to `peyra-dossier/1`.

## Corporate tax (built at step 3.7a)

- **Fiscalité › Impôt sur les sociétés** (`/d/{dossier}/tax/corporate[/losses|/allocation|/tax|/payments]`, TAX_READ/ENTER, `src/Service/Tax/Corporate/`): `CorporateTaxReturn` keeps only what the person states (typed 2058 lines with their justification, deficits carried, the SMEs' capital condition, taxes of reference); `CorporateTaxReturns` (the door) works out at each reading the pure `TaxResultCalculator` (2058-A totals, deficits within `loss_carryforward`, 2058-B, 2058-C), `CorporateTaxCalculator` and `CorporateTaxSchedule` over the millésime of the exercise's last day. **No case nor account in the code**: `fiscal.corporate_tax.form_2058a|b|c` give the cases, labels and what Peyra reads in the books (`books`: profit, loss, debit_balance, debit/credit_movements); the code names roles (`result('taxable')`). Every fiscal rounding is `CorporateTaxRounding` (art. 1724).
- Levels: `Assistance::prefillsTaxResult()` (G), `showsTaxResultChecks()`, `blocksTaxResultOnGaps()`, `calculatesCorporateTax()`. Entries through the gateway (module Tax), found again by pièce: `IS-<ex>`, `IS-<ex>-AC<n>`, `IS-<ex>-SOLDE`; the relevés 2571/2572 are paid on the portal (`CorporateTaxPortalController`), their state `FiscalCalendar::paymentState()`.
- **Fiscalité › Liasse fiscale** (step 3.7b, `/d/{dossier}/tax/liasse[/2050…2053|/2058|/controls]`, portal `/tax/portal/liasse[/receipt]`, `src/Service/Tax/Liasse/`, `Liasses` the door, the IS's exercise): the forms are the millésime's (`fiscal.corporate_tax.form_2050`…`form_2053`: lines of `codes` per column, `sums` per case, `roles`; `form_2065`; `liasse_controls`), the cases fed by **posts → cases** data (`fixtures/accounting/liasse/<chart>.yaml`, longest account number within a post; `LiasseMappingsTest` sends every account to one case). `LiasseFeed` is pure: one rounding per case (`CorporateTaxRounding`), then the rounding gaps on the cases the file names. Typed cases live on `CorporateTaxReturn::$liasseLines`, the filing is frozen (`LiasseFiling`). Levels: `feedsLiasse()`, `showsLiasseChecks()`, `blocksLiasseOnIncoherence()`.
- **Annexed tables** (step 3.7c, views `/2054…2057|/2059`): `form_2054`…`form_2057` in `LiasseForms::FORMS`; the 2059-A (`form_2059a`) prints no case, so its lines are built per disposal of the exercise with cases `2059A-<asset>-<column>` (`LiasseForms::of($regulatory, $disposals)`, `disposalsIn()` rebuilds them from filed values). Fed by `LiasseAnnexFeed` (pure) from the `annex:` block of the correspondence: 2054/2055 from the **register** (`FixedAssetStatements::of()`), 2056 and renvois from account movements, 2057 from the receivables/debts posts' accounts (annexe's long-term rule), 2059-A from `disposalCalculation()` (depreciation + dérogatoire); `LiasseAnnexBooks` reads them. Annex controls carry a `tolerance` in euros (tables rounded apart); the 3.7b controls keep 0.

- **A portal deadline on a Saturday, a Sunday or a public holiday is carried to the next working day** (`App\Service\Shared\Portal\WorkingDays`, review 3.9): `CorporateTaxSchedule` and `FiscalCalendar::dueOn()` apply it; Whit Monday counts.

## Fixed assets (built at step 3.4a)

- **Immobilisations et clôture › Immobilisations** (`/d/{dossier}/assets[/{code}]`, `FixedAssetsController`,
  `ASSETS_READ`/`ASSETS_ENTER` = the general area): `FixedAsset` (components and units of work in JSON),
  `FixedAssetRules` pure, `FixedAssetSheet` the one door. **The plan is never stored**:
  `DepreciationPlan::rows()` (pure: linear on 30/360 days from the putting into service, declining from the
  month of acquisition with its switch to linear, units of work, the dérogatoire beside a fiscal declining
  plan, `combine()` for components), laid on the dossier's exercises extended by twelve months
  (`ExerciseWindows`) by `FixedAssetPlans`; the coefficient is `fiscal.depreciation.declining_balance_coefficients`
  at the day of acquisition. Each annuity rounded half up, the last one is what is left.
  `Assistance::calculatesDepreciationPlan()`: not shown to a student at 0. Demonstration: `fixtures/demo/fixed_assets.yaml`
  (the register equals the opening balance account by account, `DemoInstallCommandTest`).
  Step 3.4b: **entries only through `FixedAssetPostings`** (gateway, module `Assets`): acquisition (fiche's pièce),
  dotations up to the dossier's date (`DOT-AAAA-MM-JJ`, screen `/assets/dotations`), way out (`CES-<code>`,
  `/assets/{code}/disposal`, `FixedAssetDisposals`). What was passed is read from the pièces the fiche keeps
  (`FixedAsset::$postings`) **that still stand in the books** - never a stored amount: a dotation is the plan up
  to the day less the plan up to the last day passed (`plan($dossier, $asset, $through)` truncates). Impairment =
  balance per exercise end on the fiche, prospective in the plan. State: `FixedAssetStatements` (for 3.6's annexe).
  A fiche with entries of its pièces is not deleted (`FixedAssetSheet::isDeletable()`).

## VAT (built at step 3.1a)

- **Fiscalité › TVA** (`/d/{dossier}/tax/vat[/settings|/{start}[/ca3|/lines/{line}|/liquidation]]`, `TAX_READ`/`TAX_ENTER` = the general
  area, `MissionModule::Tax`): `VatSettings` (regime réel normal monthly/quarterly or franchise, debits, deduction
  coefficient; no row = monthly, 100 %) and `VatReturn` (a period's declared lines in whole euros), `VatReturns` the door.
- **No entry carries a VAT code**: the pure `VatEntryReading` reads it from the VAT account, the third party's country
  and tax ÷ base against `fiscal.vat.rates`; what does not read is set apart.
  A receipt typed as a plain entry reads its rate on what the customer paid (disbursements outside VAT left out), a provision on 419100 (step 9B.5). `Ca3Form` is the 3310-CA3 read from
  `fiscal.vat.ca3_form_lines`, `ca3_totals` and `codes`: **no line number in the code** - name a role
  (`$form->role('net_vat_due')`). `Ca3Calculator` rounds each line once (`VatRounding`), `Ca3Form::complete()` chains the
  totals of a computed or a typed form alike. Tests: `tests/Service/Tax/Vat/` (maquette 3's November by hand).
- In a template, a variable named like a prop of the component it sits in is hidden (`rows` in `Px:Table`, `computed`
  in `Px:Card`: the CA3 says `vat_computed`).
- **Cadrage and liquidation (3.1b)**: `VatReconciliation` (pure) splits each gap into entries not read, rounding to
  the euro and a return typed otherwise - only the rounding is explained; a gap blocks the preparation at G and B.
  **The turnover is not accounts 70** (step 11.2b): `VatTurnover` (pure) bridges them entry by entry to what falls due - VAT
  waiting on 445800 out, receipts in, cut-offs of the closing out - and `VatLeftWaiting` finds the receipts that left their VAT
  on 445800, or moved another VAT than that of invoices paid whole. What cannot be settled is a `VatDoubt` (step 12.2), listed
  « À vérifier » under the cadrage: never a gap, never a refusal, no amount in its sentence. A gap has two texts: `VatCheck::explanations()` with amounts, `hints()` without, for a student who
  must not read the tool's figures (`Assistance::calculatesVatReturn()`): the cadrage, the liquidation and the portal's E04 follow it.
  `VatSettlement` (pure) is the liquidation entry (VAT accounts in cents, 44567 / 44583 / 44551 in euros, rounding on
  658000 / 758000) and the payment; `VatSettlements` passes both through the gateway (module Tax), pièce
  `TVA-AAAA-MM` (OD, then the first bank journal). A prepared return keeps `booksBasis`: the CA3 says when the entries
  changed since. A numeric account is an **int** array key: type such maps `array<array-key, …>`.
- **Services abroad and the DES (step 9C.4)**: a sale with no VAT to a customer outside France splits by account
  (`SaleNature`: 704-706 services, 701-703 / 707 goods, 708 follows): goods F2 / E1 as before, services
  `VatOperation::ForeignServiceSupply` → E2, at the month of the sale entry even on cash basis; a private person or Monaco is
  set apart. A code added to `fiscal.vat.codes` reaches a database at `app:regulatory:sync`. `ForeignServiceMention` prints
  why a sales invoice of such services bears no VAT (art. 259-1; autoliquidation in the Union) and the fiche says it.
  `/tax/vat/des` (`VatReturns::servicesDeclaration()`, `ServicesDeclaration` pure) is the read-only preparatory DES, EU
  customers by month, linked only when there is something; no filing, no file, not in the take-away archive. A service tied
  to a property (art. 259 A, 2°) is not told apart: the screen says so.
- **Portail fiscal (3.2)** (`/d/{dossier}/tax/portal[/vat/{start}[/receipt|/payment|/comparison]]`, `/tax/calendar`): `VatFilings` is the
  one door - a prepared return filed (`VatFilingControls`, pure, `PortalFault`s explained at G), accepted as a `VatFiling` (frozen
  lines, number `CA3-AAAA-NNNNNN`, deadline `fiscal.vat.ca3_due_day`), the return then `Filed` and refused by `VatReturns::record()`;
  read « prepared or filed » with `VatReturnState::isPrepared()`. The télépaiement records the order and passes **the liquidation's
  payment entry** (`VatSettlements::payment()`) once, never a second one. `FiscalCalendar` (pure) gives deadlines and states at the
  dossier's date. The teacher's comparison (and Classe › Déclarations) reads the CA3 the books give: a student gets a 404.

## Financial statements (built at step 3.6)

- **Immobilisations et clôture › États financiers** (`/d/{dossier}/closing/statements[/income|/intermediate|/trial-balance|/annex|/posts/{code}]`, `.pdf` the « plaquette »; a reading for whoever opens the dossier): the exercise of the dossier's date drawn up on that date, the previous exercise beside it when it carries entries.
- **The posts are data**, `fixtures/accounting/financial-statements/<chart>.yaml` (PCG 2025 and 2026; no file = « non disponible pour ce plan comptable »), read whole by `StatementLayouts`. An account goes to the post of the **longest** number naming it (`StatementLayout::place()`), `gross_if_debit`/`if_credit` per account; `StatementLayoutsTest` places every account of both charts.
- **`FinancialStatements::compute()` is pure** (a trial balance → the posts, the results, the SIG); the result post receives the income statement's result until 6 and 7 are closed, so the balance sheet balances unless an account has no post (the gap, shown). `FinancialStatementsReader` reads the books. In Twig write `money.isZero`: `money.zero` calls the static `Money::zero()`.

## Inventory work (built at step 3.5)

- **Immobilisations et clôture › Travaux d'inventaire** (`/d/{dossier}/closing/inventory[/{kind}[/post]]`, `ASSETS_READ`/`ENTER`, `src/Service/Closing/Inventory/`): a dashboard (one line per cycle, its pièce, `InventoryWorkState` read from the books by that pièce, whoever wrote it; the dotations line is 3.4's `DOT-<fin>`) and one assistant per cycle (`InventoryWorkKind`). An `InventoryWork` keeps **only the hypotheses** of a cycle for an exercise (JSON lines, `InventoryRows` reads the form by `InventoryField` type: amounts and percentages in cents/hundredths); each `Assistant\*Assistant` is **pure** over an `InventoryContext` (plan lookup, à-nouveaux by account, third parties, VAT rates) and returns tables + grid lines; `InventoryWorks` is the door (save with the trail, context, proposal, post through `AccountingGateway`, module `Closing`). A cycle's entry is OD, pièce `INV-<code>-<exercice>`, the exercise's last day; the reversals `EXT-<exercice>` its first day, mirroring the previous exercise's REG/EMP/ECV pièces without 15/68/78 lines. The exercise is `InventoryExercise::of()` (oldest open one ended at the dossier's date, else the date's); nothing is proposed before the dossier's date reaches the entry's day. `Assistance::calculatesInventory()`: no calculation nor proposal for a student at 0.
- **Loans** use `LoanSchedule` (rate as an exact `BigRational`), `LoanDates` (month's end kept) and `LoanPosition` (accrued interest on 30/360); the loans carry over to the next inventory, and `InventoryLoans::dueWithinYear()` feeds the annexe's maturities (`FinancialStatements::maturities(…, $dueWithinYear)`). Demonstration: `fixtures/demo/inventory.yaml` (the scenario's December 2026).

## Closing (built at step 3.8)

- **Immobilisations et clôture › Clôture › Périodes** and **› Exercice et à-nouveaux** (`/d/{dossier}/closing/periods`, `…/exercise`, beside `…/fec`; reading for whoever opens the dossier, closing `DossierRightVoter::CLOSE` = general area at Validate, reopening a period `DossierVoter::SET_DATE`). **`App\Service\Accounting\Closing\Closings` is the one door** (in `Service/Accounting/` because it writes the à-nouveaux through the Ledger): periods close in order once the date reached them, their brouillard validated (« validation définitive »); a teacher reopens the last closed one of an open exercise. An exercise (the oldest open, `ClosingReadings::exerciseToClose()`) first poses the point « Avant clôture de l'exercice N » (`RestorePointOrigin::BeforeClosing`, counted against the ten, copied **at once** by `RestoreRunner::preparePoint()`), then in one transaction validates its brouillard, opens N+1 if missing (twelve months), writes `AN-<N+1>` through the Ledger, validated, and closes periods and exercise; the reversals `EXT-<N+1>` follow through `InventoryWorks::post()` unless « Laisser saisir » or the dossier's date is still before N+1's first day (closed on 31/12: « extournes à passer », Travaux d'inventaire proposes them once the date reaches 01/01). **N+1 opens before N is closed** (review 3.9): `DossierDates::move` → `Exercises::openFollowing()` opens the exercise after the last one, empty, twelve months, as soon as the date enters it (one ahead only); the closing then adds `AN-<N+1>` to it, and a letter group shared by N and N+1 (December invoice, January payment) keeps its letter on the à-nouveau (`OpeningEntries` `letters`, `Lettering::carryIntoOpening()`). Until N is closed, N+1's readings have no à-nouveaux, except a third party's open items and balance (`LedgerReader::openItemsStart()`, read across the open exercises in a row). **Nothing reopens a closed exercise but a return to a point posed before.**
- **`OpeningEntries::compute()` is pure**: classes 1 to 5 carried; on a lettrable account every line whose letter group does not balance within N is carried alone (third party, due date, pièce in the label) - the lettering and the payments of N+1 read only it (a closed exercise's lines are history) -; other accounts one line per account and third party; 6 and 7 to 120000/129000. `ClosingChecks::of()` (pure) judges `ClosingFacts`: refusals at every level (date, order, à-nouveaux journal, à-nouveaux already in N+1, 120/129 missing, classes 8-9, **a letter group spanning N and N+1**, ten points), then the controls at G/B/A (`Assistance::runsClosingControls()`, blocking at G and B, explained at G). `Px:Checks` items take `href`/`hint`.

## Analytic accounting (built at step 5.1)

- **Pilotage › Analytique** (`/d/{dossier}/analytics…`, `ANALYTICS_READ`/`ENTER` = the general area, `MissionModule::Steering`): `src/Entity/Analytics/`, `src/Service/Analytics/`. A **ventilation is data attached to the entry line** (`AnalyticAllocation`: section, rate as an exact decimal, amount on the line's side), written by the Ledger with the line (`EntryLineDraft::$analytic`, `EntryLine::ledgerAllocate()`, LedgerDoorTest) and frozen with it once validated (LedgerGuard); a reversal mirrors it.
- **One text** (`AnalyticSpec`, pure): `SECTION`, `SECTION:taux`, a key's code; each axis ≤ 100 %; empty = the account's ventilation by default (`AnalyticAccountSetting`), applied to every line through the Ledger, modules included. `AnalyticCatalogue::lineShares()` is the one reading (grid check and Ledger); `AllocationSplit` shares to the cent by largest remainders. Section and key codes start with a letter and never change.
- Reconciliation with the general accounting: the pure `AnalyticReconciliation` (every line its formula or source); analytic-only operations (reventilation, supplétive, difference of incorporation) are `AnalyticMovement`s. Demonstration: `fixtures/demo/analytics.yaml`, installed before the entries.
- **Pilotage › Coûts** (step 5.2a, coûts complets, `/d/{dossier}/costs…`, `src/Service/Analytics/Costs/`): a `CostStudy` keeps only hypotheses (centres' roles, keys, units of work; products' quantities, `CODE:quantité` texts, `CostQuantities`); `FullCostReader` reads the analytic balance (less the direct accounts) and the stocks again at each display, and the pure `FullCosts` computes (reciprocal services by `ReciprocalServices` in BigRational; every rounding in `CostRounding`). A figure a student finds is a **cell** (`FullCostResult::cells()`, stable ids): at « Aucun filet » (`Assistance::calculatesCostTables()`) the tables are inputs saved in `CostStudy::$answers`, and the teacher reads them under the tool's.
- **Coûts partiels et seuil** (step 5.2b, `/costs/{study}/partial`): the study's third step, from its full costs - `CostStudy::$partial` keeps by principal centre the variable share and the normal activity, by product the specific fixed charges; the pure `PartialCostInputs` (`CentreSplit`: variable part at the share, fixed = the rest) then `PartialCosts` (marges, threshold = fixed × sales ÷ margin, point mort as a day of the period, sécurité, levier, rational imputation). **Fixed charges are the principal centres' fixed parts, whole**; variable costs follow the units sold (stocks at variable cost). Ratio cells (« Aucun filet ») hold hundredths, typed like amounts. `BreakEvenChart` is the first chart: SVG drawn by the server, `chart.css` (design-ui § 4.17).
- **Pilotage › Budgets** (step 5.3a, `/d/{dossier}/budgets…`, `src/Service/Analytics/Budgets/`): a `Budget` keeps only hypotheses (first month and 1 to 12 months, the forecast's observations, products with price, stocks and a `CODE:quantité` nomenclature, materials' supply settings), like a cost study; `BudgetReader` works out at each display the pure `SalesForecast` (least squares, centred moving averages, seasonal coefficients) and `BudgetPlan` (sales, production, needs, Wilson, deliveries at constant quantity). Every rounding is in `BudgetRounding` (a, b, coefficients and forecasts to two decimals, the rounded figure used afterwards; √ exact to the hundredth). Same « Aucun filet » cells as the costs (`costs/_cell.html.twig`, `Assistance::calculatesCostTables()`).
- **Budgets, steps 4 to 7** (step 5.3b, `/budgets/{budget}/cash|statements|variances|actual`): `Budget::$finance` (VAT rate, terms, opening balance sheet, monthly `BudgetCashLine`s, investments, unit costs, tax rate), `$variances`, `$tracking` are hypotheses again; the pure `CashBudget` (investments, VAT due paid the next month, cash, financing need), `ForecastStatements` (income statement by month, closing balance sheet - **balances by construction**, every flow has its two sides: keep it so when adding a line), `SalesVariances` and `CostVariances` (the part that closes a decomposition is the rest). The actual is `BudgetActuals` (balance by `BudgetAccounts` prefixes, cash accounts, a product's analytic section on 70). A `Px:Stepper` step `reachable` is a link while still « à faire ».

## Financial analysis (built at step 5.4a)

- **Pilotage › Analyse financière** (`/d/{dossier}/financial-analysis[/functional]`, `ANALYTICS_READ`/`ENTER`, `src/Service/Finance/Analysis/`): **read on the financial statements of 3.6, never on the balance again** - `StatementFigures::of($report, previous)` extracts the posts' accounts, the income statement's accounts in their natural sign and the SIG; the pure `ManagementAnalysis` (retreated SIG, CAF both ways - `SUBTRACTIVE`/`ADDITIVE` account lists, unverified -, sharing of the value added) and `FunctionalBalanceSheet` (masses by post code, split by account where a post mixes operations and not: 444, 51 in credit, BG's 409/425/43/445) compute; tests hold the identities (CAF two ways, uses = resources, FRNG − BFR = TN).
  Step 5.4b adds `/ratios`, `/funding`, `/comparison`, `/comment`: the pure `FinancialRatios` (days in 30/360 of the period, `commercialDays()`) and `FundingTable` (PCG funding table and cash flows **on the books, without retreatment**, against the previous exercise's balance sheet or, without entries there, the opening balance - `FinancialStatementsReader::opening()`); its two identities (ΔFRNG of the table = ΔFRNG of the two balance sheets, flows = ΔTN) hold by construction and are tested - a line added to one side must come with its counterpart. The comment is `FinancialAnalysis::$comments` (text by `AnalysisCommentRubric`).
- `FinancialAnalysis` (one per dossier, made at its first save) keeps only `Retreatments` (cents; external staff and lease payments null = proposed from 621/612, but at « Aucun filet ») and the answers; same cells as the costs (`costs/_cell.html.twig`). Demonstration: `fixtures/demo/financial_analysis.yaml` (the forklift's lease).
- **Pilotage › Investissement** (step 5.5, `/d/{dossier}/investments…`, `src/Service/Finance/Investment/`): an `InvestmentStudy` keeps only hypotheses (`project`, `financing` JSON) like a budget; `InvestmentStudyReader` works out the pure `InvestmentProject` (flows, NPV = sum of the discounted flows rounded each, IRR by bisection in `BigDecimal` to `InvestmentRounding::IRR_TOLERANCE` - never a float), `FinancingComparison`, `FundingPlan`. **`LoanSchedule` is the one amortisation table** (annuities or constant amortisation, any periodicity: the caller passes the period's rate) - the inventory's loans (3.5) use it rather than another. Demonstration: `fixtures/demo/investments.yaml`.

## SQL query tool (built at step 5.6)

- **Système d'information › Requêteur SQL** (`/d/{dossier}/sql[/{query}|/schema|/database.sqlite]`, `src/Service/SqlLab/`): `TeachingSchema` is the one description of the thirteen French tables (DDL with its comments kept in `sqlite_master`, the tree, the diagram `SchemaDiagram`); `SqlProjection` fills them through the ORM in the dossier's context (amounts as exact euro texts, never a float), `SqlDatabaseFile` writes the SQLite file with pdo_sqlite. **The browser runs every query** (`sql_lab_controller.js`, sql.js 1.13.0 vendored in `assets/sqljs/`, `NOTICE`): the server never runs a student's query - only a teacher's (the answer key's, the demonstration's) through `SqlDatabaseFile::run()`, read-only. A table added to the projection is a column list in `TeachingSchema` and a row map in `SqlProjection`, both or the fill throws.
- `SqlQuery` (DossierOwned, `SqlQueries` the one door) keeps a saved query's text and the result the browser printed (`SqlResult`, texts or null). **A mission task of check `query`** ticks itself once a query is joined to it (`MissionDetections`, `query:<key>`); the answer key's query is the one the teacher joined in the answer key's copy, read by `AnswerKeys::record()` into `MissionAnswerKey::$queries`; `SqlCorrections` (Mission/Correction) runs it on the student's base at « Rendu » and compares the **results** with the pure `SqlResultComparator` (numbers to the cent, rows as a bag unless the reference has a top-level ORDER BY, `SqlText`); a wrong or missing query counts among the copy's gaps (`SqlCorrections::misses()`, review 5.8).
- The base a viewer downloads holds back what their profile does not read on its screens (`SqlDatabaseFile::write($dossier, $withheld)`: payroll, invoices, fixed assets - review 5.8); the answer key's runs read everything.
- **Système d'information › Emporter le dossier** (`/d/{dossier}/take-away`, 6.4a, `src/Service/Dossier/TakeAway/`): one `.zip` per person and dossier, the next replaces it and sweeps the dossier's archives no row names (`DossierFiles::sweepArchives()`). **Every state is asked of its own screen**, as a sub-request in the person's name inside one read-only consistent transaction (`TakeAwayReader`): a new edition is one line there, never a second computation. During the reading `PdfDeferral` keeps the HTML, `TakeAwayPrinter` prints it afterwards, one page at a time; an identical page already printed is reused (`TakeAwayWorkshop`, `/tmp`, 400 MB at most).
- **What the archive never holds** (`TakeAwaySecretsTest` searches every file, PDFs, spreadsheets, `sqlite_master`): the answer key, planted errors, pièces to come (a template's either, though its inbox shows them) nor the trail's lines about them, the teacher's preparation lines of the trail (`TakeAwayTrail`), a module the mission closes. A closed table is **absent** from the base, not empty, and nothing says so. Anything added to the archive goes through `TakeAwayScope`. No archive for the candidate of an exam until it is closed, an earlier one included.
- **The archive opens by itself** (`index.html`, `peyra/`; `TakeAwayPage`, `assets/take_away/page.js`, 6.4b): on `file://` no `fetch`, no module, no font of another file, so everything is one classic script, data URIs, and scripts of data (sql.js, its WebAssembly, the base byte for byte, the manifest). Every figure is read in the archive's base; a screen whose tables are absent is not drawn, without a word. A text of the dossier only goes through `el()`, never as HTML. A query typed there runs in a worker made of the page's own texts (`blob:`), ended after ten seconds: one that never finishes does not freeze the page (Peyra's own Requêteur still runs in the page). The SQL helpers are shared with the Requêteur (`assets/sql_lab/text.js`). After a change there: `tests/browser/take-away.mjs` (tests/README.md), run by CI.
- **Under the editor, the relational diagram** (`sql_lab/_diagram.html.twig`, shared with « Schéma des
  données », at its own size in a frame that scrolls): open on a new query, **folded once a query has
  run** (and served folded for a saved query, which runs at load) so the result is in view.
  **« Tables affichées »** - one choice behind the schema card's button and the diagram's - hides
  tables from the tree and the diagram, never from a query: a cookie of this computer per dossier
  (`HiddenTables`, path `/d/{dossier}/sql`), read by the server so the page arrives without them;
  `/sql/diagram` lays out the tables left again (`SchemaDiagram` drops an emptied column and moves a
  column's tables up). The full « Schéma des données » page shows every table.
- The dev asset server needs `asset_mapper.extensions.wasm` to send `application/wasm` (Caddy knows it in production).

## Exports, dashboard and P7 (built at step 5.7)

- **Pilotage › Tableau de bord** (`/d/{dossier}/indicators[?span=month|quarter|exercise]`, `ANALYTICS_READ`, `src/Service/Finance/Dashboard/`): fixed indicators only (the composable dashboards are postponed). The pure `DashboardIndicators` (formulas written once in `IndicatorKey::formula()`), `DashboardWindows` (a window never leaves its exercise; a previous window without lines is not compared) and `TrendChart` (SVG geometry, `chart.css`); `DashboardReader` reads `LedgerReader::accountTotals()` as (number, amount) pairs - never an account number as an array key.
- **Système d'information › Contrôles, Journal des accès, Flux d'information** (`/d/{dossier}/controls|accesses|flows`, readings for whoever opens the dossier): `CoherenceChecks` is pure (one function per `ControlKey`, normal sides in `CoherenceChecks::SIDES`), `CoherenceReader` feeds it. **An opening is a trail line `DossierOpened`** written by `DossierRouteListener` (once a person and half hour, session key), which `AuditEventRepository` keeps out of the trail, its actions and `countDossierSince()` unless asked by name.
- **At « Aucun filet » a student exports no calculation table** (costs, budgets but « Réalisé », financial analysis, investments): the controller answers 404 and `<twig:Px:ExportMenu :withheld="fill">` draws nothing - an export writes figures the screen keeps back (review 5.8). A CSV field a spreadsheet would run as a formula goes out behind an apostrophe (`CsvText::guard()`, also in the SQL tool's JS export).
- `ColumnKind::Number` exports an exact decimal string (days, hours, a rate) as a spreadsheet number; a Money in any column is an amount. States and lists gained `…/export.{csv|xlsx}` (statements, fixed assets, échéanciers, clients, fournisseurs, commercial documents, pièces, règlements, salariés).

## E-invoicing (built from step 6.3a)

- Pièces › Factures électroniques › Réglages: one `EInvoicingSettings` per dossier, **no row = the defaults** (a PME,
  the legal days, « Plateforme agréée simulée » 0238), written by `EInvoicingSettingsSheet` under `DOSSIER_SETTINGS`;
  the legal days are dated values `fiscal.einvoicing.*` read at the dossier's date; earlier is an anticipation, later refused.
- The new mentions: `OperationCategory` proposed by the pure `OperationCategories` from the articles' revenue accounts,
  chosen on a draft, **frozen at validation** and carried by `transform()` with the delivery address
  (`DeliveryAddress`, printed only when it differs from the customer's); `InvoiceMentions` (SIREN, category) blocks at
  G and B, warns at A (`SalesDocuments::validationWarnings()`), says nothing at 0. The « option pour les débits » is frozen too.
- **The CII XML** (6.3b, no screen, `src/Service/EInvoicing/Cii/`): `CiiInvoice` is a value object on primitives;
  `CiiInvoiceFromSales` maps a **validated** invoice, credit note or deposit invoice (the customer read from
  `customerPrint`, never the fiche); `CiiInvoiceWriter` / `CiiInvoiceReader` are pure (writer in the XSD's order,
  reader refusing with a sentence, `CiiReadRefused`); `CiiSchema` checks against the Factur-X 1.09.2 EN16931 XSD of
  `config/einvoicing/xsd/` (provenance in `NOTICE`); `CiiRules` is the simulated platform's rules, each a code and a
  sentence. Every code (types, frames, categories and exemptions, payment means, note subjects, units) is in
  `config/einvoicing/cii.yaml`, read and checked whole by `CiiCodes` - never in PHP. Texts are written plain
  (no narrow space, straight apostrophe). The fiche Société carries `rcsCity` and `iban` (optional) for the note REG
  and BT-84; a transfer without an IBAN writes no BG-16. The test reference is `tests/Fixtures/EInvoicing/`.
- **Factur-X** (6.3c): `PdfRenderer::renderFacturX()` / `facturXFromHtml()` post the usual conversion plus `facturxXml`
  to Gotenberg, **pinned at 8.40.0** (`compose.yaml`; 8.34 is the minimum, 9 renames the routes), which makes the PDF/A-3b
  and embeds `factur-x.xml` (profile EN 16931) - it checks nothing, the XML is checked by `CiiSchema` / `CiiRules` before;
  the memo key covers the XML. A 400 is a `PdfRenderingFailed` carrying Gotenberg's sentence. `FacturXReader` (the
  library's `Reader` only, `atgp/factur-x` 3.5.1) gives the XML or throws `CiiReadRefused`. « Télécharger la Factur-X »
  (`app_sales_document_facturx`) is offered on any validated invoice, credit note or deposit invoice, whatever the date.
  `app:pdf:check` also makes a Factur-X and reads it back.
- **The simulated platform** (6.3d, `src/Service/EInvoicing/Platform/`): **`EInvoicePlatform` is the one door** - `deposit()`
  builds the XML, plays `PlatformControls` (pure: e-reporting scope and the issuing date refuse at every level; DOUBLON,
  XSD, `CiiRules` mapped to a motive by `reasonOf()`, the directory `PlatformDirectory`), keeps nothing at G and B on a
  fault, keeps 213 Rejetée at A and 0, else 200 then 201-203 the same day of the dossier; one deposit per sales document
  (UNIQUE + the dossier row locked), flow « FX-<year>-000001 ». `EInvoice` / `EInvoiceStatus` are `AppendOnly`. The
  fourteen statuses, the sequences and the motives are `config/einvoicing/lifecycle.yaml`, read by `LifecycleCodes`;
  `LifecycleStatus` repeats code, label, mandatory and emitter, and `LifecycleCodesTest` keeps the two equal;
  `LifecycleRules` (pure) judges the next status. « Déposer sur la plateforme » is on the sales fiche
  (`app_sales_document_deposit`, SALES_VALIDATE); the platform's page is `app_einvoice_issued`
  (`/documents/platform/issued/{number}`, SALES_READ), its Factur-X the stored file, never rendered again.
- **The life cycle of an invoice issued** (6.3e): every status goes through `EInvoicePlatform` too - `complete()` (209 after
  208), `collect()` (212: `REJ_RG` unless `isVatOnReceipts()`, `REJ_ENCAISSEMENT` past a rate's total; `PaymentByRate`, pure,
  splits a payment by rate), `respondAsBuyer()` (a teacher in a student's dossier, `DossierVoter::SET_DATE`, emitter
  « Enseignant », `postedBy` signs it), each under a lock on the invoice's row. **The customers' answers a mission programs**
  (`Mission::$customerResponses`, `CustomerResponse`; screen at 6.3j1) are written by `deliverDueResponses()` at the deposit
  and at every `DossierDates::move()`: `CustomerResponseSchedule` (pure) says which are due, on invoices (type Invoice) deposited
  since the mission was given (`EInvoice::$depositedAt`, real time) and accepted; each key once per invoice
  (`EInvoiceResponseDelivery`, UNIQUE); an answer the cycle refuses is set aside **in that journal only, never in the audit
  trail** a student reads (`AnswerKeyStaysHomeTest` keeps the answers in the mission and the platform). After 210 or 213 an
  invoice awaits its **internal credit note** (`SalesDocuments::cancel()`, `SalesDocument::$internalCancellation`, printed
  « Avoir d'annulation - non transmis »), posted like any credit note and refused by `PlatformControls` if deposited.
  Screens: Pièces › Factures électroniques › Émises (`app_einvoices_issued`, `IssuedEInvoices`, « à traiter ») and › Statuts du
  cycle de vie (`app_einvoices_statuses`); the platform's page carries the gestures (209, 212 proposed at G and B from the
  payment allocated - `Assistance::proposesPaymentStatus()` -, the cancellation, the teacher's status).
- **Reception** (6.3f): the generator's « Format » Factur-X makes a supplier's invoice or credit note with its XML
  (`CiiInvoiceFromGenerator`, pure; anomalies printed in the XML too, doublon refused, `OtherCompany` routed by BT-49), kept
  on the pièce (`Document::$einvoiceXml`). **Its read data are the XML's** (`EInvoiceReading`, `Documents::readEInvoice()`,
  never typed, `saveReading()` refuses), its charges (port) proposed on a line of their own with no account, and the
  preparation slips errors into the proposal only. **Arrival is lazy**: `EInvoicePlatform::receiveDue()` makes an `EInvoice`
  (direction Received, statuses 200 to 203 dated the day of arrival, audit `EInvoiceReceived`) for each pièce whose arrival
  day has come - at `DossierDates::move()`, a distribution, an answer key played and a dispatch delivered; one per pièce
  (UNIQUE `document_id`), **never in a template**.
- **The buyer's statuses** (6.3g): `EInvoicePlatform::answer()` (204-208, 211; 207 and 208 need a comment, 210 a motive of
  `refusal_reasons` and an open pièce, which it sets aside with an anomaly; 211 once `isPaid()`), screens Factures
  électroniques › Reçues (`app_einvoices_received`) and Plateforme › Facture reçue (`app_einvoice_received`, by pièce id).
  The supplier completes a 208 the next day of the dossier (`deliverSupplierAnswers()`, at `DossierDates::move()`). A Factur-X
  pièce adds `EInvoicePieceControls` (buyer SIREN, same invoice, `FacturXChecks` rules for one deposited by hand); at G and B
  only a 207 unblocks one the platform received (`PieceProcessing::isReserved()`). **A Factur-X deposited by hand** is read
  from its XML (refused whole if not conforming) and never received: `findEInvoicesToReceive()` wants `generation`.
- **E-reporting of transactions** (6.3h): `EReportingFilings` is the only door (calendar, preparation, draft F10, deposit);
  periods and deadlines from the dated value `fiscal.ereporting.transactions` by VAT regime (`EReportingPeriods`, pure,
  `WorkingDays`), nothing before `eReportingFrom`. `EReportingTransactions` (pure) aggregates B2C by day, category, rate and
  lists foreign B2B one by one; a frozen content (`EReportingFiling::$content`) holds **numbers, never ids** (copier).
  Deposit like an invoice's: `EReportingControls`, G and B stop, A and 0 keep a 301; a period counts filed on its 300 only.
- **E-reporting of payments** (6.3i): a second `EReportingKind` through the same door (`{kind}` in every period route,
  `fiscal.ereporting.payments`, monthly, bimonthly in franchise). `EReportingPayments` (pure) reads the receipts lettered to
  an invoice on receipts (`PaymentAllocation`, a dishonoured payment excluded), split by rate with `PaymentByRate`: B2C by
  day and rate, foreign B2B invoice by invoice; nothing for an invoice deposited on the platform (its 212 carries it), nothing
  at all when the dossier opted for debits (`VatSettings`, read at the dossier: `debitsOption()` is always no on receipts).
  Never transactions and payments in one filing. A teacher compares a filing to the documents (`EReportingComparison`,
  `…/filings/{number}/comparison`, a student 404s); Classe › Déclarations has an E-reporting card (`ClassEReporting`).
  Inside `<twig:Px:Table>`, `rows` is the component's own property: pass a page's lines under another name.
- **What the mission sets** (6.3j1): Mission › Facture électronique (`app_mission_einvoicing`, author only, hidden on a
  Sage mission) edits `Mission::$customerResponses` through `MissionSheet::respondAsCustomers()` (rules in
  `MissionRules::customerResponses()`; a key kept so what the platform wrote follows it), shows per answer the platform's
  journal over the given copies (`CustomerResponseJournal`: written, set aside and why), the template's Factur-X arrivals and a
  reminder of its settings. Five `MissionTaskCheck`s (`einvoice_deposited`, `_cancelled`, `_collected`, `_answered`,
  `ereporting_filed`) tick through `EInvoicingDetections` (grouped queries) over `EInvoicingTaskRules` (pure): « fait » means
  every thing awaiting the gesture had it, and at least one. `ereporting_filed` also asks that no period of
  the dossier's calendar still waits (to file or late): the filings a template already holds tick nothing.
- **Corrected by comparison** (6.3j2): `EInvoicingFacts` reads what a dossier did on the platform (issued, answered
  received, accepted filings); the answer key records it (`MissionAnswerKey::$einvoicing`) minus what its copy held when
  made (`$einvoicingBaseline`, keys left out on both sides). `EInvoicingCorrections` → `EInvoicingComparator` (pure) gives
  typed `EInvoicingGap`s merged into the copy's gaps (view by error, « Même écart ») and a section of the copy; a P1/P3
  activity's proposal counts them (`PositioningProposal::withEInvoicing()`). The student sees none of it.
  Since 12.2 also the invoices of before the mission to cancel, the 209 and the 212 (`cancelled`, `completed`, `collected`): a key
  recorded before holds none of the three, nor its baseline: its corrections do not move, recorded again or not (no screen makes its copy again).
- **The demonstration on the platform** (6.3k1, `fixtures/demo/einvoicing.yaml`, `DemoEInvoicing`): the year template enters the
  reform on 01/09/2026 (PME, by anticipation) and its sales invoices from then are **adopted** - validated invoices of the sales
  module linked to the entry they already had (lines read from its credits: no amount moves) - then deposited, answered and
  e-reported by moving the dossier's date from one event to the next (put back on 31/12). A customer's answer a template
  holds is `EInvoicePlatform::recordCustomerAnswer()` (emitter buyer, no author), never a teacher's status. The file's
  `deposit_until` / `ereporting_until` leave December to the missions; the refused invoice awaits its internal credit note
  (it would move the books). Chalets Muller and CadWood carry an identifier now: without it the e-reporting says REJ_SEMAN.
  A firm on VAT on receipts (9B.7b, `fixtures/cases/trois-rivieres/einvoicing.yaml`) adds four optional parts: `summaries`,
  `non_taxable`, `receipts` (bank entries made payments by `Payments::adopt()`, nothing posted), `collect_until` (212).
  A firm with public buyers (9C.7b, `fixtures/cases/alveole/einvoicing.yaml`) adds four more: `references` (the contract, BT-13),
  `customer_answers` (instead of `answers`), `to_deposit` and `to_collect` (what a mission starts from). A receipt less a retention
  (411700) is adopted, and declared 212, at what was received. Peyra carries neither a buyer's SIRET nor its service code (Chorus Pro).
  A firm with a till (9D.B, `fixtures/cases/hautes-fourmes/einvoicing.yaml`) adds `till_reports`: one `TillReport` per day, checked to the
  cent against the week's entry it names, read by `EReportingSources` (no screen types one); its `articles` name a `rate` and a
  `category`, `advances` are adopted as deposit invoices. `company.yaml`'s `services_on_debits` sets the option for the debits.
  A shop (9E.C2, `fixtures/cases/panier-des-sucs/einvoicing.yaml`) sells one account at two rates: `articles` and the till's `sales` then
  name `707100@20`, and an adopted line finds its article by the rate its label ends with (`DemoEInvoicingFile::articleOf()`).
- **The two missions of the demonstration** (6.3k2, `fixtures/demo/einvoicing_missions.yaml`, `DemoEInvoicingMissions`,
  `app:dev:dossiers`): M6-C « Émettre et suivre » and M6-D « Recevoir et transmettre l'e-reporting », each given to the second-year
  classes by a distribution of its own (launch key `demo-einvoicing-<key>-<class>`), their corrigés and two students' copies made
  through the screens' doors (`EInvoicePlatform`, `EReportingFilings`, `Payments`), the programmed answers set on the mission. The
  year template gained one open Factur-X piece from another company (`open_pieces`), which M6-D must refuse with DEST_ERR. Help
  article `la-facture-electronique` (captures through `bin/doc-shots`).
- **Ctrl K** (6.3m): the five Factures électroniques screens are in `SearchScreens` (by right: sales, purchases, tax), and `GlobalSearch::einvoices()` finds a deposited invoice by flow number or invoice number among the Pièces.

## Teachers' help (built at step 7.1)

- Aide (`/teacher/help`, the teacher space's « ? »; teachers and administrators, a student 404s) reads
  `docs/aide/enseignant/<slug>.md` through `App\Service\Help\HelpLibrary`: a YAML header `title`,
  `summary`, `section` (`HelpSection`), `order`, in that order, then text from `##`. Raw HTML is escaped;
  a link is `autre.md(#titre)`, `#titre`, `/teacher/…` or `https://…`, a picture a file of `public/aide/`,
  anything else is drawn as text - `HelpLibraryTest` keeps every link leading somewhere.
- Captures come from `bin/doc-shots [name…]` (host, like `bin/shot`), replaying `docs/aide/captures.json`
  on the demonstration data: an entry reaches a class or a dossier by `follow`ing link texts, never by id.
- **`.dockerignore` drops `docs/` and `**/*.md`**: `!docs/aide/**` after them brings the help back into
  the image (`ProductionConfigurationTest`).
- **The help of each screen is a table** (step 7.8): `App\Service\Help\HelpTopics` maps a teacher-space route to an article
  slug, read by the « ? » (`help_path()`); a route absent from it opens the contents. A new article that explains a
  screen is added to that table (`HelpTopicsTest` refuses a route or an article that does not exist). Ctrl K in the
  teacher space searches the help (`HelpSearch`, `/teacher/help-search`); « Premiers pas » on the home is read from
  facts (`FirstSteps`), the only thing stored being `User::$firstStepsHiddenAt`.
- **A dossier has the same « ? » (step 11.1), for a teacher only** (`view.teacher` in `dossier/_layout.html.twig`), in a
  new tab: a student, an exam candidate and a teacher signed in as a student get no button (`DossierHelpTest`). A new
  screen of Accounting, Banking, ThirdParty, Closing, Assets, Tax or Payroll needs its line in `HelpTopics`, or a name in
  `HelpTopicsTest::NO_SCREEN`. `?` and F1 stay the keyboard shortcuts'.

## Dossiers built with Claude: the format (lot 10, from step 10.2)

- **`peyra-dossier/1`** is JSON only, one chunk per document (conception § 17.3). `BuildFormat` is its single
  declaration (`FormatNode`, an optional key ends with `?`); `FormatReader` reads against it and throws the first
  `BuildShapeError` with its path; `BuildDocumentReader` returns typed chunks through the `Demo*File` readers.
- **`DossierFormatCatalog`** (French prompt text, heredocs) is held to `BuildFormat::paths()` both ways by
  `DossierFormatCatalogTest`: a key added to the format needs its line « - `chemin` (type[, facultatif]) : … ».
  Its examples and `tests/Fixtures/Build/mini/` are read by the tests.
- **`BuildValidator`** (10.3, pure, `Build/Validation/`) reads a chunk against `BuildReferences` (a snapshot in
  primitives built by `BuildReferencesReader`; the accepted chunks in it) and refuses it whole at its first
  `BuildFault`: shape, then `BuildOrderRules`, `BuildIndex` (codes claimed, `ref.duplicate`), `BuildReferenceRules`,
  `BuildFictionRules` (`FictionalIdentifiers`; ARCEP ranges in `config/build/fiction.yaml`). A new refusal code needs
  its line in the catalogue's « Refus » and its case in `BuildValidatorTest::refusals()`.
- **`BuildAccountingRules`** (10.4a, family 5) replays the accepted chunks, then checks the current one through the
  screens' doors played at blank on an in-memory dossier (`BuildRehearsal`, never persisted) and Peyra's pure
  calculations (`InvoiceCalculator`, `SalesComputation`, `DepreciationPlan`, `LoanSchedule`); it returns the
  `BuildPreview` an accepted chunk carries. `tests/Fixtures/Build/vasseur-janvier/` is Vasseur's January in the format
  (`BuildVasseurJanuaryTest`); `fixtures/demo/` stays untouched.
- **`BuildPayrollRules`** (10.4b, family 6) replays the payroll in memory through the static halves of the payroll's
  doors (`EmployeeSheet::checkOf/hire/apply`, `PayslipBook::compute/controlsOf`, `SickPayProposals::proposeOf`,
  `PayrollPlanInstaller::standardFor`; the services call them too): its opening debts (431/437/4421 of the last month
  before the exercise) join the opening's derived lines, its nets the preview. **`BuildMissionRules`** (family 7)
  rebuilds a pièce's answer key to check slipped errors with `SlippedErrors::refusal()`. Neither runs SQL.
- **`DossierPlausibility`** (10.5, pure, `Build/Plausibility/`) never refuses: it signals (`look` / `info`, stable codes
  `scenario.*`, `cash.*`, `ratio.*`, `delay.*`, `calendar.*`, `stock.*`, `opening.*`, `missions.*`, thresholds as
  constants) on `PlausibilityFacts`, which `PlausibilityFacts::from()` reads off the accepted chunks **each with its
  preview** (`list<[BuildDocument, BuildPreview]>`: a preview holds one chunk's pièces, so pairs, not a merge) and
  recomputes nothing the preview gives. The cash is the preview's provisional one until `withLedger()` hands the
  ledger's month-end balances and result (10.8); only then is it compared to the targets. Since 10.Q (the user's
  decisions of 2026-12-12) `result_target` is the whole exercise's, **brought back to the months built**
  (`resultTargetToDate()`: target × months built / months of the exercise, which need not be twelve), and the result
  and the taux de marque are **corrected by the variation of stock** (CAMV = achats + SI − SF, `PlausibilityStock`,
  read by `DossierBuildHistory::stockOf()`): the closing stock is the ledger's when it books one (603), else the
  stock module's value at the last month's end **only if a `stock_count` falls in that month** - otherwise neither is
  compared and `stock.variation_unknown` says why, never a rate computed on purchases alone. `opening.balancing_share`
  asks whether the report à nouveau is wanted; it stays a signal.
- **The construction** (10.6, `Build/Construction/`): `DossierBuild` / `DossierBuildChunk` (global, the document kept
  gzip + base64 with its SHA-256 and its preview), `DossierBuilds` the only door (create from `societe`: the template
  opened by `TemplateFactory::open()`, VAT number from `IntraCommunityVatNumber`, three « en construction » per
  teacher). `DossierBuildRunner` installs one chunk at a time under `dossier-build-{id}`: a first pass poses the step
  point (`RestorePointOrigin::BuildStep`, outside the limit), the next installs through the doors
  (`DossierBuildInstaller`, in the author's name, no transaction of its own); a failure or a pass found begun and
  unfinished goes back to the point (`Restorations`). `Dossier::$buildState` (null once published): `building` and
  `checking` are read only (`DossierVoter` EDIT refused, `DossierRouteListener` 404 to writes), and until published
  `TemplateVoter` refuses SHARE, DUPLICATE, DISTRIBUTE. `DossierBuildHistory` replays the installed chunks through the
  validator for the (chunk, preview) pairs and the report kept on the construction.
- **A month's operations** (10.7a, `DossierBuildOperations`): one door per nature - purchases through
  `InvoiceGenerator::prepare()` + `AccountingGateway`, sales through `SalesDocuments` + `SalesPosting`, settlements
  through `Payments::record()` for the amount the validator computed (`BuildPreview::$settlements`), bank lines
  through `BankLineEntry`, transfers via 580000, entries through `Ledger`; stock through `StockMovements`. Nothing is
  computed here. The chunk keeps the `ref`s it numbered (`DossierBuildChunk::$installation`); the `paper` pièces are
  printed afterwards by `DossierBuildPrinting`, five a pass, never while a chunk installs. 10.7b adds the rest:
  assets through `FixedAssetSheet` + `FixedAssetPostings` (posted explicitly: a template has no mission, so the
  gateway proposes), disposals through `FixedAssetDisposals`, capital and allocation through the standard templates
  (`TemplateCall`; `StandardTemplates` installed at `societe`), tax notices, stock counts through `StockCounts`, and
  every other amount (takings, advances, imputations, discounts, bad debts, allocation parts) read from
  `BuildPreview::$amounts`, which the validator alone computes. An advance is imputed by `settlement.advances` (an OD
  419/409 → 411/401 under the invoice's number). `dividends_paid` is refused (`accounting.not_computed`): Peyra has
  neither the withholding nor the social levies.
- **The month's assembly** (10.8a, `DossierBuildAssembly`, after each `operations` or `paie` - `DossierBuildPayroll`):
  a month assembles when both its chunks are in; Peyra writes what the calendar owes through the screens' doors
  (subscriptions, `ECH-` installments, cheque slips, `VIRSAL-`/`COT-`/`PAS-`, VAT paid, filed and paid on the portal),
  validates the brouillard by date, prepares and liquidates the month's VAT, letters, and keeps the months on the chunk
  (`getAssembled()`). It moves the dossier's date to the days played and puts it back. Since 10.8b it also pays N's IS
  instalments (reference = N-1's tax the validator computes on `taxable_result`, typed at the opening) and the opening's
  444000 as N-1's balance, and makes each bank's monthly statement from the entries (bank day: `cleared_on`, else
  `clearing_days` for a settlement), pointed before `end_state.unreconciled_from` and validated when it ends before
  it; a `booked: false` line before that day is refused (`order.unbooked_reconciled`). The plausibility report then
  reads cash and provisional result from the ledger (`DossierBuildHistory::report()`, `withLedger()`).
- **The missions** (10.9, `DossierBuildMissions` → `Mission/AnswerKey/MissionBuilder`, reusable by `mission_create`):
  pièces generated in the template and prepared (answer's accounts by `fixAccount`, then the errors slipped), the
  mission (`MissionSheet`, given to nobody), the answer key replayed (`AnswerGestures::playBuilt()`, setup then
  `rebase()`), markers resolved in the copy after its setup (`MissionMarkers`), recorded. Queries are run on the
  template's base at reception (`mission.query`). The missions are kept on the chunk (`getMissions()`): outside the
  template, a return to its step point deletes them (`DossierBuildMissions::undo()`, `MissionEraser`).
- **The gift of a built mission** (10.16a): its document is kept on the mission (`Mission::$built`, `keepBuilt()`), and
  `MissionAssignments::give()` - screen and `mission_assign` alike - first carries the distribution's dossiers to the
  mission's date (`Distributions::moveDate()`) and plays its `setup` in each (`MissionSetups::play()`), in one
  transaction with the gift; refused while a copy is still being made. The check's line « Missions » rehearses that
  gift on the template (`MissionSetups::rehearse()`, in a nested transaction rolled back, entity manager cleared).
  `due_days` is the due date the gift proposes (`getBuiltDueDays()`).
- **Missions Claude writes outside a construction** (10.16b, `Mission/AnswerKey/BuiltMissions`): `mission_create` /
  `mission_update` check ONE mission against the template as it stands (`BuildValidator::mission()`, the template read
  by `BuildBaseReader` like a prolongation, paths `mission.…`), write it « en attente » (`Mission::$builtPlay`), and
  play it after the answer (`BuiltMissionPlayListener`, else `app:dossier-build:advance`) through
  `MissionBuilder::build()` in one transaction: a refusal rolls it back whole and is noted (`failed`, its reasons). The
  key is recorded **unreviewed** (`MissionAnswerKey::$reviewedAt` null); « J'ai relu le corrigé » (Mission › Corrigé) or
  the construction's publication reviews it, and the gift (screen and `mission_assign`) refuses until then
  (`AnswerKeyStatus::giftRefusal()`). A key played at the screen is reviewed de facto. `mission_update` (never-given
  missions written in the format) takes back the last play's pièces (`Documents::withdrawGenerated()`) and key. The gift
  sends the mission's pièces to dossiers copied before they existed (`MissionSetups::carry()`).
- **Finishing** (10.10a): `DossierBuilds::finish()` / `recheck()` → « Contrôle en cours »; the check
  (`Build/Check/DossierBuildCheck`, nine lines) runs only from `app:dossier-build:advance` (`DossierBuildChecking`),
  inside `DossierRehearsal` (one transaction always rolled back, `StorageGate` closed so `DossierFiles` writes nothing,
  unit of work cleared): never write a check line that commits or calls a service opening its own transaction
  outside it. `publish()` (green check + the two `BuildPublication` attestations, step points deleted) is the one
  door for the screen and `dossier_publish`; `abandon()` (typed title) and `rewind()` (`DossierBuildRewind`, back to a
  chunk's step point, the chunks after « Revenus ») complete it.
- **Prolonging** (10.10b, `DossierBuilds::continueFrom()`): a published template is read first (`BuildBaseReader` →
  `BuildBase`, kept as JSON in `DossierBuild::$base`), validated, then copied (`TemplateDuplicator`); the document
  carries neither `societe` nor `ouverture`, its scenario a `dossier_date` (moved by `DossierDates::move`). What the
  template left at its date (brouillard, VAT not in `vat_left`) is done in the first month added; an unreconciled
  statement stays so (`unreconciled_from` at most its end). The loans of a template never built are not prolonged.

## Claude connector: OAuth and access (lot 10, step 10.11)

- Domain **`Connector`** (`src/{Entity,Repository,Service,Controller,Command}/Connector/`). `Service/Connector/OAuth/` is
  Formatool's `src/OAuth/` recopied, the time an argument (`NoClockReadingTest`): discovery, open registration
  (`oauth_register`), PKCE S256, code 60 s, access 1 h, refresh 60 days rotating, a replayed code or refresh token
  revokes the grant. Firewall `oauth_public` (no security) before `main`; `/oauth/authorize` is `PUBLIC_ACCESS`.
- **The consent identifies by login + connector password, never the session** (it prefills the login).
  `ConnectorPasswords` is the one door: hasher `connector` (Peyra's only stored password), `StrongPassword`, never the
  directory password - bound against `Directory` when chosen and at every authorisation, a silent directory refuses;
  changing or removing it revokes every grant; set/changed/removed go to the sign-in journal (`LoginOutcome`).
- **`ConnectorSetting`** (Administration › Connecteur Claude: fermé / administrateurs seulement - delivered - / tous
  les enseignants) stands for Formatool's feature switch; `opensTo()` is asked at consent, by « Connexions à Claude »
  (`/teacher/connector`, 404 otherwise and under « en tant que ») and the avatar menu (`connector_open_to_me()`).
  Step 10.12's MCP authenticator must ask it at every call.
- The consent page lets its form end on the client's origin (`ContentSecurityPolicyListener::FORM_ACTION_ATTRIBUTE`).

## Cross-cutting building blocks (built at step 0.6a)

Reach for these rather than re-implement them; each has its test.

- **Money**: `App\Service\Shared\Money` (whole cents, brick/math, an overflow throws), column
  `#[ORM\Column(type: 'money')]` (BIGINT, `App\Doctrine\Type\MoneyType`). `times()` takes the
  rounding as an argument: there is no default rounding. JSON carries cents as an integer.
  `AmountParser::parse()` reads what a person types (« 1 234,56 », « 1234.56 », « −138 », thousands
  « 1.234,56 ») or throws `AmountParseError` with the sentence to print; it never computes.
- **French formats**: `FrenchFormat` behind Twig filters (`App\Twig\FormatExtension`): `amount`,
  `amount_cell` (empty for zero), `amount_eur`, `balance` (« D »/« C »), `whole_euros`, `percent`,
  `quantity`, `hours`, `date_fr`, `day_month(year)`, `date_chip`, `period`, `clock`, `duration`;
  `unbroken` keeps a typed text's amounts on one line (a mission's statement), at display only.
  Thousands are U+202F, a unit follows U+00A0, a minus is U+2212. No ICU, no locale, no clock.
- **Fields**: `Px:AmountInput` (display field + hidden cents, arithmetic on leaving the field) and
  `Px:DateInput` (« JJ/MM/AAAA » + hidden ISO day; `reference` is the dossier's date, never the
  computer's: no `<input type="date">` nor `type="number"`, `NoNativeDateOrNumberFieldTest`). The
  server reads `DateValue::parse()`.
- **Readers**: `QueryValue`, `PostValue`, `FormValue` (+ `money()`), `JsonRequestPayload`
  (+ `date()`; no float), `ListPage::fromRequest($request, 'screen.name')` (25/50/100, 50 by
  default, remembered per screen in the session) with `<twig:Px:Pager … :sizes="true"/>`.
- **Files**: `App\Service\Shared\Storage\DossierFiles` is the only writer of the documents
  storage: keys `dossiers/<id>/<category>/<random>.<ext>`, every reading takes the dossier and
  refuses a key outside its prefix, `copyAll()` copies a dossier's prefix and answers the key map.
  `documents.storage` is `documents.local` (`var/storage`, the `app_storage` volume shared by `php`
  and `worker`; under the cache in test, one directory per ParaTest process - `storage<TEST_TOKEN>` -
  since each process numbers its dossiers in its own database) or `documents.s3`, by `PEYRA_STORAGE`. `UploadPolicy`:
  one platform rule (20 Mo, pdf/images/csv/txt/ofx/xml/xlsx/ods), narrowed per field with
  `restrictTo()` / `limitedTo()`, never widened; the type is sniffed from the bytes.
  **On S3, Peyra sends no ACL**: Flysystem puts `private` on every write and copy, which would need
  `s3:PutObjectAcl` and which a bucket with ACLs disabled refuses - `S3ClientFactory` strips it
  (handler step `peyra.no_acl`), and `documents.s3` has `retain_visibility: false` (else a copy reads
  the source's ACL). `S3BucketPolicyTest` plays every public method of `DossierFiles` against a
  stubbed S3 and requires `infra/terraform/iam.tf` to grant exactly the IAM actions of what is sent:
  a new gesture or a new S3 operation fails it until the policy follows. `deleteAll()` (step 1.8a)
  is what uses `s3:DeleteObject` (`DeleteObjects` in one request).
- **PDF**: `App\Service\Shared\Pdf\PdfRenderer` (`renderTemplate`, `render`, `merge`,
  `pageCount`) is the one door to Gotenberg (in the test suite only, `PdfMemo` keeps each conversion by the
  hash of its HTML for the process: the demonstration's pièces print at every installation). A document extends `doc/_document.html.twig` (a state
  Peyra edits: `doc/_report.html.twig`, header and foot in `@page` margin boxes) and links
  `assets/styles/doc/*` by their bare names, posted with the fonts: Gotenberg never reaches the
  application. `doc-fonts.css` is excluded from AssetMapper. Totals in a `tfoot` are a row group
  (a footer group would repeat them on every page). Sample: `/_design/document` and
  `/_design/document.pdf`; look at a PDF with `pdftoppm -png` on the host.
- **Live**: `LivePublisher::publish($topics, $data)` - private by default, a failure is a warning
  in the log and `false`, never an exception. Topics are `peyra/<area>/<id>`.
- **Scheduled commands**: `App\Command\Shared\SharedLockableTrait` (`$this->lock()`, released when
  `run()` returns); `App\Scheduler\ScheduledCommandLogger` writes one line per run in the
  worker's log, the output's tail at error level when it fails.
- **Background work** (step 1.10c): a request's kernel.terminate works while its
  `App\Service\Shared\Background\WorkBudget` lasts (12 s: PHP's 30 s counts it), the progress
  pages queue their work again when they poll, the scheduled commands finish the rest. A unit
  that copies or erases a dossier runs in `TransactionRetry::run()`: two dossiers copied at the
  same moment deadlock on the `dossier_id` indexes, and InnoDB's victim surfaces as « SAVEPOINT
  DOCTRINE_2 does not exist » with DBAL left counting a dead transaction - `recover()` closes
  that connection.

## Regulatory values and audit trail (built at step 0.6b)

- **`RegulatoryValue`** (`src/Entity/Regulatory/`) is one dated value of a key (`social.smic_hourly`,
  column `value_key`: `key` is reserved): label, value, unit, effective date, source, date of
  consultation, `verified`, note, origin (a millésime file or an administrator), `millesime`.
  **Append-only**: a new value is a new effective date; a correction is one more row at the same
  date, which replaces it for every reading (the last row written for a date wins) while the older
  one stays in the history (`RegulatoryHistory`, `RegulatoryVersion`).
- **The value is `RegulatoryTree`'s canonical JSON** - a number, a text, or a structure (map, list
  of brackets) of them - **numbers kept as exact decimal texts** (« 6.9 », « 0.3193 ») stored as JSON
  strings: decoding never yields a float. A leaf whose text is a plain decimal is a number; any
  other text is a text (a date is « 2027-01-01 »).
- **Reading**: `RegulatoryReader::of($dossier)->at($day)` gives a `RegulatorySnapshot`, typed by key and
  path: `decimal()`, `rate()` (a value in percent as a fraction), `money()` (refuses more than two
  decimals), `integer()`, `text()`. Absent or of the wrong kind: `MissingRegulatoryValue`, never a
  default. No rate is written in the code (lots 3 and 4).
- **Which values a dossier reads** (step 9D.5b): `Dossier::$regulatoryAsOf`, the day its values were noted
  down, null for a new dossier (it reads everything). When it is set (2026-11-30 for Vasseur, Trois Rivières
  and Alvéole, `regulatory_as_of` in their `company.yaml`, and for every dossier that existed at that
  migration), a value of the **files** that takes effect after it is not read for the days up to the end of
  that calendar year; an **administrator's** value always is, and everything is from the 1st of January.
  A copy inherits it (`takeContentOf()`). So a decree late in a year reaches the new dossiers without
  touching a company whose missions and answer keys are written. **`RegulatoryReader::at()` alone is for a
  reading no dossier holds** (the connector's references, a construction from nothing); `tests/Architecture/RegulatoryDoorTest`
  names the only classes that may call it. A **rule** Peyra learns after the noted day has its key in
  `DossierRegulatory::LEARNT` (step 14.1): that dossier does not read it before the next year, an
  administrator's amount included, and the engine must hold without it.
- **The millésime files** `config/regulatory/<année>.yaml` follow the prepared data's schema (plan,
  `donnees/reglementaire/LISEZ-MOI.md`); `RegulatoryFile` checks a file whole and names every fault.
  The social values of 2025 and 2026 are in (step 4.1, from the prepared data); the fiscal ones
  arrive at lot 3.
  `app:regulatory:sync` (`RegulatorySync`) only ever adds rows: what is missing, what a file changed
  (the older row kept), never over an administrator's value (reported « conservée »); a stable rule
  both files carry word for word is written once; one fault anywhere installs nothing.
- **Collective agreements** (lot 9): `config/regulatory/conventions/idcc-<idcc>.yaml`, read whole by
  `App\Service\Payroll\Agreement\AgreementFile` (header, categories, grid, entries with a `clause` of
  `AgreementClauseType`), each value checked by its type's forms (`AgreementClauseForms`). A type or a form
  enters the code with the first convention that uses it; a file carrying one not built yet is refused.
  `app:regulatory:sync` installs them with the millésimes (all or nothing): each clause a `RegulatoryValue`
  of the domain `agreement` (kept under the millésime of its own effective date - a millésime file may not
  write one), header, categories, grid and clause types a **global** `CollectiveAgreement` that follows the
  file. A calculation reads `AgreementTerms::at($agreement, $snapshotOfThePayDay)`: one class per type
  (`Agreement\Clause\*`, rates as fractions, months of an indemnity as exact `BigRational` - « 0.333333 »
  is 1/3); a clause is the key named after its type. An administrator's correction must keep its form.
  A dossier applies one through `PayrollEstablishment::$agreement` (null = the payroll as before, the value of every
  existing dossier; a validated payslip is frozen), an employee's terms row carries `agreementLevel` (null without an
  agreement; a level change is a new row; an empty classification takes the level's; a status against the level's
  category is signalled, `AgreementLevelChoices`). A dossier copy names the global agreement as the original does.
  The « Contrôles » card adds the level's conventional minimum (`AgreementMinimum`, pure: prorated on the contract's
  hours, compared with the base salary; « le SMIC s'applique » when its hourly rate to the cent is under the SMIC) - a
  fault like the SMIC; an annual minimum (form `annual_points`, IDCC 787: points of the level's coefficient, made by
  `MinimumWageClause::read()` from the grid) is checked at its twelfth, then over the months present on December's payslip or the
  contract's last (`AgreementAnnualMinimum`, step 9B.2); an apprentice has no such line, their share is of the higher of the SMIC and the minimum of the
  job aimed at from 21 (`PayslipControls::apprenticeMinimum()`'s last argument), or the branch's own share when it has a clause `apprentice_pay` (1486).
  A year of contract opened inside the month is to check from its day, never a fault that month (`PayslipBook::apprenticeChecks()`, step 12.1).
  **A change of agreement classifies nobody**: `AgreementReclassification` names whose level is not in the grid (Établissement, Salariés,
  the fiche), and the card says « minimum non contrôlé », to check, never a fault.
  The fiche (Paramètres de paie › Convention collective, `AgreementSheet`, read only, on the dossier's date) shows
  each clause in force through **one fragment per clause type** (`templates/payroll/agreement/clause/_<type>.html.twig`):
  a type or form that enters with a later convention adds its own fragment, or the fiche fails on it. The DSN's
  preparatory state carries the IDCC (`DsnPreparation::NO_AGREEMENT` « 9999 » without one) and, per contract, the
  category and the level, each under its rubrique's number (`S21.G00.40.017`, `.002`, `.041`; step 13.4).
  A **conventional rubrique** is one whose rate has `PayrollRateSource::Agreement` (key = the clause type, its base
  names the clauses, `PayrollBase::agreementClauses()`): 1015, the seniority bonus by grid (`AgreementSeniority`, pure;
  mode `minimum` against 1010), or in points (787, `AgreementSeniorityBonus`: due whole beside 1010, kept through six unpaid
  working days, then reduced like the salary); 1150, the public holiday worked (hours entered × hourly rate × the clause's premium,
  non-cumulation with overtime stated in a note, never computed); 1350, the holiday bonus (`PayrollBase::HolidayBonus`:
  the clause's rate on the payslip's 1310, as paid). A base with `isOutsideLeaveTenth()` is left out of every tenth -
  the compensatory leave's month (1320) and the provision (`PaidLeaveProvisions`). They are in `standard-plan.yaml` but installed only with an agreement carrying its
  clause, never a « missing standard » rubrique; « Ajouter les rubriques de la convention » (`installAgreement()`)
  adds them later. **Overtime by the convention's own bands** (step 9B.5b, 787: 10 % from the 36th to the 39th hour of a week,
  the law beyond): 1101, path `from_36` (a band's first hour), installed only where the clause writes that band - 3222 carries
  the clause with `bands: legal` and never receives it. It is overtime like 1100 everywhere (employee reduction, employer's
  deduction, tax exemption, SMIC of reference). `AgreementOvertime` (pure) shares the hours of each week among the
  rubriques (« Heures au-delà de la 35e, semaine par semaine » of the month's elements: fills them, is not kept, absent at
  level 0 and for a part-timer) and writes the « Contrôles » line: hours at the legal rate with fewer than four at the
  convention's for each week they need are a fault. No replacement-rest counter: the hours are paid on a written agreement.
  Tests' `StandardPlanFixture` gives the plan without them (`withAgreement: true` to have them).
  **Sick pay, day by day** (step 9A.8): `AgreementSickPay::propose()` (pure) runs the law (`LegalSickPayTerms`, from
  `social.sick_pay.legal_durations` and the employer complement's rates) and the clause side by side over the arrest's
  calendar days - each its own waiting (calendar days, or the days usually worked, Monday to Friday less the public holidays (`WorkingDays`), when the category says
  `carence_counted_in: worked_days`: 3222's workers, step 9A.16), seniority on the first day, periods and `SickPayCounters` (days already paid over
  twelve months, per regime and period) - and retains the higher rate of each day (the law on a tie); `runs()` groups
  the days for the payslip, `consumed()` says what each regime used.
  **The « Absences » card** (step 9A.9a): the arrest's dates are elements of the month (`PayslipElements::$sickLeave`);
  « Proposer le maintien » (never at level 0) fills the hours of the `sick_pay` rubriques - the law's 1220/1225, the
  agreement's 1221/1226 (source `agreement`, key `sick_pay`, path `first_period`/`second_period`) - through
  `SickPayProposals`: counters **replayed** from the arrests of the validated payslips (`SickPayHistory`, nothing
  stored), calendar rights turned into hours on Monday to Friday less the public holidays, the days the real hours count (`SickPayMonth`); the IJSS stay entered by hand.
  **Capped at the net** (step 9A.9b, `PayslipSickPayCap`, inside `PayslipCalculator::calculate()`): under a `sick_pay` clause
  of base `gross`, net before tax + IJSS net (`social.sick_pay.ijss_levies`) never exceeds the net before tax of the month
  without the arrest (hours of absence and sick pay removed); the excess comes off 1221/1226 only, to the cent, by halving
  over engine runs (`SickPayCut`). The law's rubriques and a sick pay line forced by hand are never cut.
  **Guarantee of the net** (step 9B.4, `PayslipNetGuarantee`, base `net_guarantee`, 787): 1221 pays the gross whose net before tax is
  the net of the same month with the guaranteed hours worked, less the IJSS net of those days - looked for to the cent; the days
  not guaranteed stay unpaid on both sides. Its days have two limits: 30 calendar days per arrest, waiting included, and 30 paid
  per calendar year (`SickPayClause::isCalendarYear()`); day by day it counts as 100 % against the law's rates.
  **The law is its floor in euros** (`SickPayFloor`, from the arrest's dates, `SickPayProposals::legalFloor()`): when what the law
  pays on the same days is more, 1221 pays that amount and cites the law; the line and the « Absences » card say which is kept
  (`PayslipNetGuarantee::verdict()`). The days stay the agreement's, and both regimes count theirs as before. No dates, no floor.
  **Trial period and notice** (step 9A.10, pure): `AgreementTrialPeriod` bounds the duration an open-ended contract writes
  (« 2 mois », weeks or days from the hire day) for the category of the level - `EmployeeSheet::check()` refuses a longer one,
  the fiche lists each category's period, the contract PDF names the agreement, the level and the renewal; `AgreementNotice`
  proposes the notice of the exit tab with its origin (dismissal: the longer of the agreement's and `LegalNotice`'s, the law's
  on a tie; resignation: the agreement's alone; a voluntary retirement: the text's own `retirement` steps (787), the resignation's otherwise; a mise à la retraite from the clause's age: its own (1486, 70);
  none for a misconduct). A proposal, never a stored value; an exit before its end is saved and said (`shortfall()`, red at G and B, orange at A).
  **Indemnities** (step 9A.11): `AgreementSeverance` (pure) gives the agreement's dismissal (bands, cap, right at the
  notification, amount at the notice's end, the reference salary entered for the law's), voluntary retirement (last
  threshold, or base plus so much a year on the last monthly salary: 787) and
  mise à la retraite (`legal_dismissal`); `PayslipSeverance` pays the higher, the law's on a tie, and
  that amount is its `floor` - what a dismissal pays, the least a conventional termination or a mise à la retraite may
  agree, and the « montant conventionnel » of every exemption limit; the explanation shows both and cites the clause
  when it wins (`sourceIn()`).
  **IDCC 1486** (Syntec, step 9C.1). `EmploymentTerms::$workingTimeModality` names one modality of the clause
  `working_time_forfaits` (`WorkingTimeModality`), read on the day the terms start: the fiche's « Modalité » field exists only
  with the clause, `EmployeeRules` drops the code without it. On the « Contrôles » card the modality raises the level's minimum
  (115, 120, 122 %: `AgreementMinimum`, whose `$fullTime` stays the grid's for an apprentice) and `AgreementModalityCheck`
  (pure) writes who may have it. A modality **counted in days** keeps the establishment's monthly hours, and
  `PayslipCalculator` refuses overtime entered or forced under it. **The payslip says the forfait** (step 9C.8, R3243-1:
  nature and volume; `WorkingTimeModality::forfaitMention()`, `PayslipBook::forfaitMention()`): days a year for a forfait
  in days, hours a week and days a year for one in hours with variations, from the clause's `max_days` (no number of days
  of its own per employee), nothing for the plain week; frozen with the payslip (`forfait`), so one validated before has
  none. The holiday bonus paid `all_leave_pay` also counts 1320 and
  is made again after it. **Its apprentices** (step 9C.5) follow the extended branch agreement of 28/06/2011, clause
  `apprentice_pay` (`AgreementApprenticePay`, pure): 65, 75 then 80 % of the level's minimum from 21, by year of contract, on the
  « Contrôles » card, the law's share staying the floor. The clause removed, the card is the law's alone again. **The end of its contracts** (step 9C.2) is read at the employee's category and coefficient: the
  trial by range (`$rangesByCategory`), the notice from a coefficient on (`$fromCoefficient`, never a voluntary retirement's),
  the dismissal by category (`DismissalIndemnityClause::of()`; no level, the law's alone and the line says so) at **one rate
  for every year given by the whole seniority** (`$byTotalSeniority`: IC from two years, ETAM from ten - a reading, see
  `A-VERIFIER.md`), a mise à la retraite `conventional_dismissal`. Its indemnities multiply **their own reference salary**
  (`Severance::$conventionalReference`, asked on the last payslip only when `PayslipBook::hasConventionalReference()`; left
  empty, the law's); the law's indemnity on the law's reference stays the floor in euros.
  **The branch's schemes** (step 9C.3): 2052 and 2054 read `provident` for their tranche on the pay day, each side's `value` being its
  **share** (`PayrollRate::readsShare()`, the two make 100 %, half each when installed; a dossier's own rubriques naming
  these codes bring its split), installed only where the branch has a scheme (3222 and 787 say they have none).
  The employer's branch share of tranche 1 **counts in** the executives' 1,50 %: 2050 bears only what is left. `health` is the dossier's
  own contract; `AgreementSchemes` writes the « Contrôles » lines (at least half paid by the employer for each, 1,50 % held). A level's code may hold a dot (« IC2.3 »).
  **IDCC 1979** (HCR, step 9D.1). A full time is 39 hours a week, 169 a month: the fiche's monthly hours are the whole contract's, the **base salary
  pays 151.67 of them**, and the 17.33 others (`OvertimeBandsClause::structuralHoursOf()`) are structural overtime, never stored apart. The grid
  is a rate of an hour (`MinimumWageClause::isHourly()`): `AgreementMinimum` shows rate × hours of the contract and compares
  the base salary's rate, the SMIC control too. A notice may be in days (`NoticeStep`, `AgreementNotice::daysOf()`: compared
  with the last day, the day of the notification the first of them); the apprentices' share is of the level of their year of contract (`levelOf()`).
  **Structural hours** (step 9D.2): 1105 pays them every month (`PayrollBase::StructuralHours`, read from the contract, not removable),
  1101 / 1102 / 1110 the others at the clause's rates, typed from the 40th hour of a week for 39 hours (`OvertimeBandsClause::beyond()`).
  `PayslipEmployee::hourlyRate()` divides the base salary by the hours it pays, `averageRate()` the whole monthly pay by 169: every absence and
  paid leave is at the second. With the pay kept whole they count whole in 2910, 2920 and the SMIC of reference, otherwise in the ratio of the pay due
  (`PayslipPresence::prorated()`; BOSS). A full time may be 35 hours there (`legalFullTime()`): L3123-1 makes part time start below the legal
  duration. DSN: reference 151.67, contract 169.00, the hours in type 010 and, apart, 018.
  **Meals** (step 9D.3): 1411 (benefit in kind, taken back off the net by 4000) and 1420 (the indemnity) replace 1410 there, a number at the
  clause's value on the pay day; `MealProposal` proposes it from the days worked, always typed. The benefit counts in the rate of overtime
  (`premiumBase()`, ÷ 151.67), never in an absence's; 1411 alone is declared apart in the DSN (block 54, type 02).
  **Guaranteed public holidays** (step 9D.4): `PublicHolidayRights` is the whole rule, read on the holiday's own day (one year of seniority, nine months and
  a share of the days for a seasonal contract, nothing before; 1 May and an apprentice under 18 always paid twice). The card has one choice per
  holiday of the month (`PublicHolidayMonth`, `PublicHolidayEntry`; only what differs from the usual is kept); a day paid once more is 1155, at `averageRate()`, a
  rest is only counted (`PublicHolidayCount`, from the validated payslips). 1150 stays the premium of the other agreements. A **seasonal contract**
  is `Employee::$seasonMonthsBefore` (null: not seasonal), never guessed from the ground: no 1500, no 2655, recourse 03 in the DSN.
  **IDCC 2216** (food retail, steps 9E.1 to 9E.4). The **paid break** (`PaidBreakClause`, 5 % of the hours) is 1050 for the contract's hours and
  1051, without premium, for the extra ones: part of the month's pay, so of every absence, leave and entry, never of overtime nor of the SMIC of
  reference; `AgreementMinimum` compares the base salary **and its break**. A level the text replaces after some months (`AgreementLevelStep`,
  2 A → 2 B) is proposed by an alert on the fiche, never written. The **annual bonus** (1030, December) is `AgreementAnnualBonus`: a month of
  November's pay, a part-time contract at its twelve months' average hours; beyond ten days of absence **entered on the payslip**, the twelfth of the
  year's base pay, both proposed from the validated payslips by `AnnualBonusProposal`. It stays out of the leave's tenth
  (`isOutsideLeaveTenth()`). The non-executives' provident scheme starts in the month of their first year (`ProvidentClause::isDueFor()`), at
  the two shares the text writes. A **forfait in days** is the contract's (`EmploymentTerms::$forfaitDays`, step 9E.5): the SMIC of reference is × days ÷ 218
  (D241-7, IV), the year's minimum of the text is checked by its twelfth each month and whole in December or on the last payslip.
  **Sick pay** (9E.6) guarantees the net like 787's, with periods at 90, 65 or 60 % of it (`PayslipNetGuarantee`: the share left out is of the net those
  hours bring); `SickLeaveNature`, asked only where the clause reads it, lifts the seven waiting days (stay in hospital, work accident, arrest of more than two
  months). An executive's dismissal goes by bands of seniority, an economic one adds 20 % from the 50th birthday (`AgreementSeverance`); the cases the text
  leaves out are a control « à vérifier ». A retirement or an economic dismissal pays the bonus in proportion (`AnnualBonusProposal`). Not done, and
  named in the YAML's header: the executive downgraded, the indemnity already paid before a rehiring, the bonus of an employee who died.
  **Settings and correction** (step 9A.12): a trial beyond the agreement is refused at G and B, saved with a warning on the
  fiche at A (`Assistance::refusesAgreementFaults()` / `signalsAgreementFaults()`), silent at 0. The answer key records, as
  for e-invoicing, the employees its copy changed (`MissionAnswerKey::$payroll` against `$payrollBaseline`, read by
  `EmployeeFacts`): level, modality (a key recorded before 9C.1 has none and asks nothing), trial, exit (notified, last day), indemnity of the validated exit payslip; `PayrollComparator`
  (pure) compares them - level exactly, the employee by matricule else name - on the teacher's copy screen (« Paie »).
- **The screens**: Paramètres › Paramètres réglementaires (`/teacher/regulatory`), read by every
  teacher - the rail's « Paramètres » is now everybody's, its administration tabs administrators'
  (`teacher/_settings_tabs.html.twig`). The list is a millésime (every version applying on a day of
  the year), filtered by domain and searched; the sheet shows every date and the corrections;
  « Nouvelle valeur datée » (`ROLE_ADMIN`, `RegulatoryValues` the one door) starts from the latest
  value and changes its leaves, never its shape.
- **`AppendOnly`** (`App\Entity\Shared\AppendOnly`) marks a row never changed nor deleted;
  `App\Doctrine\AppendOnlyGuard` refuses the whole flush that tries. The sign-in and administration
  journals, the regulatory values and the audit trail carry it.
  `App\Doctrine\RemovedProxyLoader` loads a proxy before it is removed: ORM 3.8 keeps a removed proxy's
  « partially loaded » mark under its object id, and the next new entity given that id was updated whole
  (an audit line refused). `detach()` keeps the same leak: clear the manager rather than detach a proxy.
- **The audit trail** (`AuditEvent`, written by `App\Service\Audit\AuditTrail::record()` alone,
  which stamps the real time itself - `src/Service/Audit/` is the one business place that reads the
  clock): who (an account, or a command's name), what (`AuditAction`, one case per gesture), on what
  (`subjectType` + `subjectId`), a French sentence and JSON details. The caller flushes with its
  gesture. A gesture in a dossier goes through `inDossier()` (step 1.7, « Profiles and the dossier's
  trail »).

## Conventions (as in Formatool)

- **Code is English, display text is French.** Identifiers, comments and docblocks are English; only
  user-visible strings are French. The domain vocabulary the code speaks may stay French where an
  English word would mislead (dossier, écriture, brouillard, lettrage, liasse…) — fix the list early
  and keep to it. Screen names quoted inside an English comment stay French.
- **URLs and route names are English.**
- **No translation layer**: French text is written directly in templates and in enums' `label()`.
- **Layout**: Symfony's by-type folders with one sub-namespace per domain
  (`src/Entity/Accounting/`, `src/Service/Accounting/`, `templates/accounting/`…).
- **Business rules belong in `src/Service/`**, not in controllers. When an area grows, add a
  controller rather than grow one.
- **Type at the boundary, never cast further in.** Recreate Formatool's readers rather than casting
  inline: `JsonRequestPayload` (fetch bodies), `QueryValue` (query strings — `InputBag::getInt()`
  answers a 400 to the empty string a filter bar submits), `PostValue` (the fields of a plain
  posted form: ids, a table of choices by id or by key), `FormValue` (`getData()` is mixed),
  `DataTableParams` (paging, capped). Shapes are `@phpstan-type` on the producer,
  `@phpstan-import-type` where consumed.
- **Interactivity is Stimulus controllers** under `assets/controllers/`; never inline JS. A POST form
  handled by Turbo must redirect; a « show me a result » form uses `GET`.
- **Forms**: checkbox groups rather than `<select multiple>`; a select used for input has a
  placeholder; picking users uses an autocomplete fed by ajax.
- **Worker mode**: a service that keeps state between calls implements `ResetInterface`. A scheduled
  command that locks itself uses `App\Command\Shared\SharedLockableTrait`, never Symfony's
  `LockableTrait` (the worker reruns the same instance).
- **Publishing to Mercure is a comfort, never a condition**: always through `LivePublisher`, which
  catches and logs.
- **Indentation** follows `.editorconfig`: 4 spaces; tabs in Dockerfile, Caddyfile and `*.sh`;
  2 spaces in Compose and GitHub Actions YAML.
- **Configuration** goes through `.env`, not by editing `compose.yaml` or the Caddyfile.

## Quality

- **PHPStan level 5 plus `checkExplicitMixed`**, over `src/` and `tests/`, with the Doctrine, Symfony
  and PHPUnit extensions, and an **empty baseline from the first commit**: any error is yours. A
  standing exemption goes in `phpstan.dist.neon`'s `ignoreErrors`, next to its reason.
- **PHP CS Fixer, `@Symfony`**, no risky rules, `migrations/` and `design/` excluded,
  `phpdoc_align` off.
- **No Rector in the toolchain.** Never run `ControllerMethodInjectionToConstructorRector` nor
  `RemoveDefaultValueFromAssignedPropertyRector` (see Formatool's `CLAUDE.md` for why).
- **The test database carries the demonstration** (tests/README.md): installed once after the
  migrations, copied with each ParaTest database and its files, its files put back after each test
  (`DemoFilesGuard`). A test that needs it absent says so (`StartsWithoutDemonstration`,
  `StartsWithoutRegulatoryValues`); one that reads the audit trail reads its own lines
  (`ReadsItsOwnTrail`); never count a whole table.
- **Tests**: unit tests over pure services, one test per Voter, a functional smoke test that requests
  each main screen as a student and as a teacher. The accounting engine's invariants, the
  correction and payroll are tested on reference cases of each millésime. ParaTest for the suite.
- **CI** (GitHub Actions, on every push to `staging` and every pull request) runs side by side: « Code and schema »
  (`cs-check`, `lint:yaml`, `lint:twig`, `lint:container`, PHPStan, migrations replayed from an empty
  database then `doctrine:schema:validate`) and « Tests (n/4) », **the suite cut between four machines**, ParaTest on
  each. `.github/scripts/test_shard.py` cuts it: every file in exactly one share, the slowest dealt first from
  `.github/test-durations.json`, a hint to refresh from the runs' « Slowest files » when the shares drift apart. The whole
  lasts as long as its slowest file plus some six minutes of installation: a test file past five minutes is worth
  splitting. **`Checks` is the verdict of the run**, green only when all of them are: the one status to require or
  read. The steps the jobs share are in `.github/actions/`. No repository secret. A push touching only `**.md`
  may skip it — on the `push` trigger only, never on `pull_request`. A newer push cancels a pull
  request's run, **never a push to `staging`** (a group per run): two tracks push more often than
  a run lasts.
- **Code already tested is never tested again** (the user's rule of 2026-11-29). The first job,
  « Already tested », finds the commit whose Checks run vouches for the code - the last code commit
  under a release commit (`config/changelog.yaml` alone changed since, several stacked included),
  whether on a push or on the pull request; else, for the pull request from staging, the push of the
  same commit - waits
  for that run if it is still going, and when it succeeded Checks only checks the release file
  (`.github/scripts/release_files.py`, ChangelogTest's rules). The one-process halves run every night
  on staging (schedule) and by hand, never on the way to production: a leak of global state between
  tests never reaches the application. The release note goes in a commit of its own, after the code.

## Git workflow

- `main` is production, `staging` takes direct pushes. Once CI exists, protect them as Formatool's
  rulesets do: `main` through a pull request with the `Checks` status required, signed commits, no
  deletion, no force-push on either.
- **Branch before the first edit of any task** (`git checkout -b <name> origin/staging`), then land
  the work on `staging` in the same turn it is verified: commit, `git merge --no-ff` into `staging`,
  `git push origin staging`, `git branch -d` the feature branch. Feature branches are local-only.
  Work directly in this checkout, never in a git worktree.
- **Commit messages are French**, `type(scope): …`, with **no `Co-Authored-By` trailer**. Commits are
  SSH-signed.
- **A production deploy is the only action always confirmed before running**: a pull request from
  `staging` to `main`, merged once green. The merge deploys by itself (`.github/workflows/deploy.yaml`: VPN, `deploy-prod.sh`
  over SSH on Peyra's server, `/login` awaited from the internet, Discord announcement; secrets
  `PEYRA_*` in the `production` environment, listed at the top of the workflow). The `peyra-deploy`
  skill walks the whole release. Each release writes its note in `config/changelog.yaml`
  (CalVer, the date it went live; read by `/changelog`, a public screen like « À propos »;
  `ChangelogTest` refuses a version that is not its date) before the pull request.

## Licensing

Peyra is **AGPL-3.0-or-later**, copyright Sébastien Tharaud (`LICENSE`, `NOTICE`).

- Any new dependency must be AGPL-compatible: MIT, BSD, Apache-2.0 and ISC are fine; proprietary or
  incompatible components are not. A bundled third-party file (sql.js, a font, an icon set) is
  listed in `NOTICE` with its licence when it is added.
- AGPL §13: users interacting with Peyra over a network must be able to obtain its source. Keep a
  visible source-code link working, pointing at <https://github.com/DrakanAethril/Peyra>.
- Institution Beaupeyrat's names, logos and emblems are excluded from the licence; any file carrying
  them is listed in `NOTICE`. Peyra's own logo (the seal) does not reuse the institution's emblem.

## Claude connector: the MCP server (lot 10, steps 10.12 to 10.17)

- `POST /mcp` (`App\Controller\Connector\McpController`), JSON-RPC 2.0, **stateless**: one message per request, no session, no SSE (GET and DELETE answer 405). Its own `mcp` firewall turns the access token into the real `User` (`McpAccessTokenAuthenticator`); no token answers 401 with `WWW-Authenticate: … resource_metadata=…`, and a closed connector or a withdrawn entry rule answers 401 `invalid_token` without revoking the grant.
- `src/Service/Connector/Mcp/`: `McpServer`, `McpToolRegistry`, tools tagged `peyra.mcp_tool` (`Tool/`), prompts tagged `peyra.mcp_prompt` (`Prompt/`), `McpInstructions`. A tool is thin: same voters and services as the screens, `now` passed in (no clock reading). **Every answer is capped at 30 Ko** (`McpToolResult::LIMIT`); a tool pages or truncates rather than exceeds it. Texts sent to the model are French. No student names cross (a test scans the answers) - except through `class_get` and `class_progress` (§ 17.7.2).
- `format_guide` serves `DossierFormatCatalog` part by part, rendered byte for byte (`CatalogServedTest`).
- **Writing tools (step 10.13)**: `dossier_validate`, `dossier_create` (`document` = `societe`, or `continueFrom` + `title` after `TemplateVoter::DUPLICATE`), `dossier_add` (`dryRun`), `dossier_rewind`, `dossier_finish`, `dossier_publish` (`dryRun` = the recap; else `attest: {reviewed, noRealData}`, plus `withoutPieces` while a pièce is not printed: `BuildPublication`) - each a call of `DossierBuilds` (`trial()` is the write-nothing door of the first and of `dryRun`), helpers in `McpBuildCalls`. A refusal is a tool result `isError` whose text **is** the JSON object (`McpToolException::withData()`): the chunk's refusal of § 17.4.3 or a quota's `retryAfterSeconds`. **« Occupé » is not a refusal** (step 10.Q): a plain result `{busy: true, installing, retryAfterSeconds, message, written: rien}` (`McpBuildCalls::busy()` / `answerRefused()`), asked **before** a quota is taken and counted for nothing; a validator refusal counts. Only `dossier_add`'s refusals are noted (`DossierBuild::$refusals`, code/path/chunk/connection/time, never the document; view `refusals`).
- **The build page and the « Avec Claude » departure (step 10.14)**: `/teacher/library/builds/{id}` (`BuildController`, `DossierBuildVoter`: the author alone, 404 otherwise) follows itself every 2 s (a `live-frame` poll, no Mercure) while a chunk installs, prints are pending or the check runs; its gestures call the same `DossierBuilds` doors as the connector. `BuildProgress` reads chunks and figures (figures skipped while pending), `BuildMonthVat` is the VAT reading shared with `McpBuildViews`. `/teacher/library/new/claude` creates nothing: it shows an open teacher the password step, the `/mcp` address and a first sentence. `dossier_rewind` alone carries `destructiveHint: true` (`McpDestructiveTool`); the connector still deletes nothing.
- **The class follow-up (step 10.15)**: `class_list`, `class_get`, `class_activity`, `class_progress`, read-only, all through `McpClasses` (`Reading/`): the year's classes as `ClassBoard` lists them (`SchoolClassVoter::VIEW`), the teacher's **own** distributions only (`DistributionVoter::MANAGE`, administrators included), never an exam's (`ExamSessionRepository`: its distribution and its mission are « introuvables »). Where a copy stands is `MissionFollowBoard`'s reading, its gaps and decided levels `MissionCorrections`' - which puts `McpClasses` **deliberately** in `AnswerKeyStaysHomeTest::CORRECTION_ALLOWED`, and nothing else of the answer key. A gap weighs on the mission's activities as the correction proposes (entries and pièces on all, e-invoicing on P1/P3, payroll on P4). « En retard » = handed in after `dueAt`, or not handed in once it passed. Daily active students are counted from the audit trail (`AuditEventRepository::countStudentsByDay()`). Names cross through `class_get` and `class_progress` alone (`McpClassToolsTest`); nothing of a dossier's content does.
- **Distributing and giving (step 10.16a)**: `distribution_create` (`DistributionPlanner` + `Distributions::launch()`, `requestId` hashed with the user into the launch key, students by `studentId`), `mission_list` / `mission_get` (`McpMissions`; the answer key as the Corrigé tab shows it, `AnswerKeySummary` - `McpMissions` and `MissionGetTool` are **deliberately** in `AnswerKeyStaysHomeTest::ALLOWED`), `mission_assign` (`MissionAssignments::refusals()` for the `dryRun`, `give()` otherwise; only a recorded and reviewed answer key), `mission_create` / `mission_update` (10.16b, `McpMissionCalls`). Both writes take `connector_class_write` out of `dryRun`; the audit trail says « via Claude, connexion n° … ».
- **What the recette taught (step 10.17b)**: a mission's `answer` gesture `vat` on a month with nothing to settle is a
  refusal that says to date the mission on the month's last day, never a `LogicException`; the answer key of a built
  mission corrects the fields it read before recording (`PiecePreparation::correctReading()`, as a student does), so a
  slipped `reading` error is findable; `process_pieces.accounts` replaces an account only within its family (expense,
  44 VAT, 40/41 third parties); a third-party code without `account` takes 401000 / 411000
  (`BuildRehearsal::withDefaultCollective()`); `BuiltMissionChecks::missed()` names the piece; the month view's VAT
  leaves the settlement entry (`TVA-AAAA-MM`) aside. Open product questions are in `plan/QUESTIONS.md`.
- **The recette's decisions (step 10.Q)**: the gesture `vat` of an answer key is refused while an entry of the
  month is in the brouillard (`VatReturns::draftsSentence()` + « joue le geste `validate` avant `vat` »), at every
  level - the return would leave them out. The demo's E42 answer plays `[validate, vat]` (its CA3 then counts March's
  whole VAT, a credit of 9 864 €, where `[vat]` alone counted the validated entries only, 10 888,78 € in the books).
- **Help** (step 10.18): two teachers' articles, `creer-un-dossier-avec-claude` (the « Avec Claude » screen's « Lire
  l'aide » leads to it, as `HelpTopics` does for the build page, « Connexions à Claude » and the administration screen)
  and `suivre-ses-classes-avec-claude`. Their figures (190 calls, ~240 000 tokens, three refusals, ten chunks in about six
  minutes) are the recette's, `journal/10.17.md`: a catalogue or tool change that moves them is an edit of the article.
- **Quotas** (`ConnectorQuota`, `McpQuotas`, limiters of the same names, keyed `user:<id>`): `dossier_build_write` 60/h, `dossier_build_validate` 120/h, `connector_class_write` 30/h (`distribution_create`, `mission_create`, `mission_update`, `mission_assign`; the class tools of 10.15 only read); `whoami` reads them with `consume(0)`. `/mcp` has its own nginx block, 2 Mo (`docs/production.md`). A long preview is cut by `McpFit` (`truncated`). The tools the instructions name and not yet served are listed with their step in `McpServerTest::testEveryToolTheInstructionsNameExists()` - empty it as they come.
