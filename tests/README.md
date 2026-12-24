# Tests

```console
docker compose exec -e APP_ENV=test -e XDEBUG_MODE=off php bin/phpunit
docker compose exec -e APP_ENV=test -e XDEBUG_MODE=off php bin/phpunit --filter NoClockReadingTest
docker compose exec -e APP_ENV=test -e XDEBUG_MODE=off php vendor/bin/paratest --processes=4   # the whole suite, in parallel
```

The tree mirrors `src/` (`tests/Controller/Shared/` tests `src/Controller/Shared/`…), plus:

- **`tests/Architecture/`** — the invariants of the build plan (§ 8), each held by a test that reads
  the code or the ORM metadata rather than trusting discipline: no floating-point column
  (`NoFloatColumnTest`), no business calculation reading the server clock (`NoClockReadingTest`),
  no native date or number field (`NoNativeDateOrNumberFieldTest`), the colours and contrasts of
  the design system (`DesignTokensTest`), the production configuration
  (`ProductionConfigurationTest`); the list of scheduled tasks, none of which deletes, is pinned by
  `tests/Scheduler/PeyraScheduleTest`.
  Each also checks itself on a hand-written offender, so a test that finds nothing is known to be
  able to find something. More arrive with the lots (`DossierOwned`, the single door of the ledger…).
- **Unit tests** over pure services: no kernel, no database. A business rule is tested on figures
  written by hand in the test, computed apart, never copied from the code's output.
- **Voter tests**, one per Voter, through the public `vote()` so that `supports()` is exercised too.
- **Functional tests** (`WebTestCase`): real HTTP requests, among them the smoke test that asks for
  each main screen as a student, a teacher, an administrator and a refused account.

## The page of an archive, in a real browser

`index.html` of an archive « Emporter le dossier » runs on `file://`, which no `WebTestCase` can open.
`TakeAwayPageTest` leaves two archives and Peyra's own figures in `var/browser/take-away` (a volume of the
container), and `tests/browser/take-away.mjs` - plain Node 22, no dependency - opens them in the host's Chrome with
its network cut. CI does it after the suite. After any change in `assets/take_away/`, `assets/sql_lab/`,
`TakeAwayPage` or its template:

```console
docker compose exec -e APP_ENV=test -e XDEBUG_MODE=off php bin/phpunit --filter TakeAwayPageTest
rm -rf /tmp/take-away && docker compose cp php:/app/var/browser/take-away /tmp/take-away
node tests/browser/take-away.mjs /tmp/take-away
```

## Isolation and the directory

Every test runs inside a transaction rolled back at its end (`dama/doctrine-test-bundle`, wired in
`phpunit.dist.xml`): a test sees the database the migrations left, whatever ran before. Anything
written outside PHPUnit (a `php -r` probe in the test environment) stays: recreate the database.

The test environment never reaches the directory: `tests/Support/InMemoryDirectory` holds the
people of `frankenphp/ldap/10-tree.ldif` (password `peyra-dev`) and lets a test add a person, rename
a login or take the directory down - keep the client's kernel (`$client->disableReboot()`) for the
change to last past the next request. `tests/Support/SignsIn` signs in through the real form.
The sign-in limiters count in memory, one kernel at a time.

A test that changes an environment variable (`$_ENV`, `$_SERVER`) puts back the value it found,
never `unset()`s it: `.env` declares every variable, and the tests after it in the same process
(`bin/phpunit`, not ParaTest) would boot without it (« Environment variable not found »). `LdapDirectoryTest` alone reads the
real development directory, which CI starts too.

## The test database

The test environment opens `<database>_test` (`config/packages/doctrine.yaml`, `dbname_suffix`),
separate from the development database: `peyra_test` with the values of `.env.dev.local.example`.
The application user may create and own every `peyra_test…` database: the MariaDB container grants
it on its first start (`frankenphp/mariadb/10-test-databases.sh`, run on an empty volume only).

On a volume created before that script existed, grant it once by hand:

```console
docker compose exec database sh -c 'mariadb -uroot -p"$MARIADB_ROOT_PASSWORD" -e "
  GRANT ALL PRIVILEGES ON \`${MARIADB_DATABASE}\\_test%\`.* TO \"$MARIADB_USER\"@\"%\"; FLUSH PRIVILEGES;"'
```

Then create it and bring it to the schema, the first time and after every new migration:

```console
docker compose exec -e APP_ENV=test -e XDEBUG_MODE=off php bin/console doctrine:database:create --if-not-exists
docker compose exec -e APP_ENV=test -e XDEBUG_MODE=off php bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration
```

`--allow-no-migration` only matters until the first migration exists.

## The demonstration and the cases in the test database

Some forty tests work on the demonstration (Menuiserie Vasseur, both templates) or on a case of
`fixtures/cases/` (both templates too). Nearly all ask `DemoInstaller::installTemplate()`, which does
nothing when it is already there, then `findTemplate()`. Installing one takes 40 to 80 s; installed
once into the test database, the tests find them and skip that. So, after the migrations:

```console
docker compose exec -e APP_ENV=test -e XDEBUG_MODE=off php bin/console app:regulatory:sync --no-interaction
docker compose exec -e APP_ENV=test -e XDEBUG_MODE=off php bin/console app:demo:install --case all --no-interaction
```

Do it before running these tests, not only for the time it saves: most of them install what they need
inside their own transaction, but some only look for the delivered templates, and fail without them
(`DossierRegulatoryTest`: three of its seven tests). A test database prepared before a change to the
installer or to `fixtures/` still holds the templates of before: prepare it again (below). CI always
starts from an empty one. With it, two things hold the database the run started from:

- the rows: DAMA rolls back each test's transaction;
- the files: its pièces live in the test storage, `var/test-storage<TEST_TOKEN>` (outside the cache,
  so a `cache:clear` keeps them), and a test that deletes some (a restore point, a dossier deleted)
  gets them back at its end from `tests/Support/DemoFilesGuard`, which read them when the process
  started. The guard also removes, after each test, the folders of the dossiers the test made (their
  rows were rolled back), and when the process starts, the folders of dossiers the database does not
  hold: left to pile up, those leftovers once passed the 64 MiB the guard keeps in memory, the guard
  then kept nothing, and the next test that deleted the demonstration deleted its files for good.
  Never start PHPUnit while an installation runs on the same base: the dossier being installed is not
  committed yet, so the guard deletes its files.

A test that needs them absent deletes them itself, inside its transaction (`DemoInstallCommandTest`, which
proves the installation from nothing; `StartsWithoutDemonstration` for an empty library), and a test that counts
the library's templates counts from what it found.

Recreating the test database (drop, create, migrate), empty `var/test-storage` too, inside the
container (`docker compose exec php rm -rf var/test-storage`): the new demonstration takes the same
dossier ids, and its files would join the ones the previous installation left there.

## Running the suite in parallel

ParaTest runs the suite in several processes, and each process opens its own database,
`<database>_test<N>`: ParaTest sets `TEST_TOKEN` to the process number, and `dbname_suffix` appends
it. Those databases are copies of `<database>_test`, tables and rows - the demonstration included,
its files copied with it into each process's storage -, written by
`app:test:parallel-databases` (dropped and written again at each run, so running it after a schema
change is the whole upgrade). Warm the test cache first, or the processes all compile the container
into the same directory at once:

```console
docker compose exec -e APP_ENV=test -e XDEBUG_MODE=off php bin/console app:test:parallel-databases --processes=4
docker compose exec -e APP_ENV=test -e XDEBUG_MODE=off php bin/console cache:warmup
docker compose exec -e APP_ENV=test -e XDEBUG_MODE=off php vendor/bin/paratest --processes=4
```

Tests are handed out to the processes by file. A helper class shared by several test files needs a
file of its own: ParaTest does not load the file that happens to declare it first.

## Replaying CI locally

CI (`.github/workflows/ci.yaml`) runs the same commands with `TEST_TOKEN=ci`, so its migrations land
in `peyra_testci`: replaying its sequence on a workstation leaves your own `peyra_test` alone.
It cuts the suite between four machines; `python3 .github/scripts/test_shard.py write --shard 2 --of 4` writes the second
share, which `vendor/bin/paratest --configuration=phpunit.shard.xml` then runs.

```console
docker compose exec -e APP_ENV=test -e TEST_TOKEN=ci php bin/console doctrine:database:create --if-not-exists
docker compose exec -e APP_ENV=test -e TEST_TOKEN=ci php bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration
docker compose exec -e APP_ENV=test -e TEST_TOKEN=ci php bin/console doctrine:schema:validate
docker compose exec -e APP_ENV=test -e TEST_TOKEN=ci php bin/console app:regulatory:sync --no-interaction
docker compose exec -e APP_ENV=test -e TEST_TOKEN=ci php bin/console app:demo:install --case all --no-interaction
```
