# GEMVC Development CLI (`gemvc/cli-dev`)

Commands in this package extend `vendor/bin/gemvc` when installed as a **dev dependency**.

Current package version: **1.3.0**.

## Command metadata ownership (F-13) and API migration

| FQCN | Owner | Purpose |
|------|-------|---------|
| `Gemvc\CLI\CommandCategories` | **gemvc/library** (canonical) | Core help categories + `getDevCommandHints()` for `bin/gemvc --help` |
| `Gemvc\CLI\DevCommandCategories` | **gemvc/cli-dev** | Development command maps, descriptions, examples used by this package |

### Potential backward-incompatible migration

Earlier `gemvc/cli-dev` releases (including **1.3.0**) also defined `Gemvc\CLI\CommandCategories`,
creating a duplicate fully qualified class name with the library. That duplicate is **removed**.

If an external consumer imported cli-dev’s former metadata class by that FQCN, update references:

```text
Old (ambiguous / removed from cli-dev):  Gemvc\CLI\CommandCategories
New (cli-dev metadata):                  Gemvc\CLI\DevCommandCategories
```

The library continues to own `Gemvc\CLI\CommandCategories`. Do **not** reintroduce a
compatibility alias under that name — it would restore the autoload collision.

Category constants, command mappings, descriptions, examples, and helpers are preserved on
`DevCommandCategories` (same content as the former cli-dev class body).

### Recommended semantic-versioning treatment

Treat removal of the duplicate `Gemvc\CLI\CommandCategories` definition as a **minor**
release for `gemvc/cli-dev` when the next package is published (for example **1.4.0**), with
an explicit upgrade note. A major bump is not required solely for this rename because the
FQCN was never uniquely owned by cli-dev under Composer (library normally won). Do not change
package versions in this repository until a separate release approval.

Help categories and developer hints for `bin/gemvc --help` remain library-owned — do not
redefine `Gemvc\CLI\CommandCategories` here.

## Code generation

```bash
vendor/bin/gemvc create:service User
vendor/bin/gemvc create:service User -cmt    # controller + model + table
vendor/bin/gemvc create:controller User
vendor/bin/gemvc create:model User -t
vendor/bin/gemvc create:table User
vendor/bin/gemvc create:crud User
```

Flags: `-c` controller, `-m` model, `-t` table (combinable, e.g. `-cmt`).

Templates resolve from:
1. `{project}/templates/cli/*.template` (override)
2. `vendor/gemvc/cli-dev/templates/cli/*.template`

## Database (development)

```bash
vendor/bin/gemvc db:init
vendor/bin/gemvc db:list
vendor/bin/gemvc db:describe users
vendor/bin/gemvc db:describe user_order_summary   # SQL view / ViewTable
vendor/bin/gemvc db:drop users
vendor/bin/gemvc db:drop user_order_summary --force
vendor/bin/gemvc db:unique users/email
```

### Drivers

`db:init`, `db:list`, `db:describe`, `db:drop`, `db:unique`, and `admin:setadmin` are driver-aware (MySQL, PostgreSQL, SQLite) via `DB_DRIVER` in `.env` (set by `gemvc init` in `gemvc/library`).

| Area | MySQL | PostgreSQL | SQLite |
|------|-------|------------|--------|
| List relations | `SHOW FULL TABLES` | `information_schema.tables` (`BASE TABLE` + `VIEW`) | `sqlite_master` (`table` + `view`) |
| Kind / exists | `INFORMATION_SCHEMA.TABLES.TABLE_TYPE` | `information_schema.tables.table_type` | `sqlite_master.type` |
| Columns | `SHOW COLUMNS` | `information_schema.columns` | `PRAGMA table_info` |
| View definition | `SHOW CREATE VIEW` | `pg_get_viewdef` | `sqlite_master.sql` |
| Drop | `` DROP TABLE/VIEW `name` `` | `DROP TABLE/VIEW "name"` | same quoting as Postgres |

### Tables and views (1.3.0+)

- **`db:list`** — prints **Tables** and **Views** sections with `Table:` / `View:` labels and column summaries. Empty DB: `No tables or views found…`.
- **`db:describe Name`** — works on a base table or view. Views get header `VIEW:` and a **VIEW DEFINITION** section. Indexes / FKs are soft-empty for views; on SQLite, indexes / FKs / stats / options are soft-empty so describe always completes.
- **`db:drop Name`** — connects, resolves relation kind, then confirms (VIEW- vs TABLE-specific warning). Uses `DROP VIEW` for views and `DROP TABLE` for tables. Pass `--force` to skip confirmation (preferred for automation). The name argument is normalized with `strtolower` (same as before 1.3.0); avoid relying on mixed-case identifiers when dropping on Postgres/SQLite.

Pairs with `gemvc/library` **^5.11** `ViewTable` + `db:migrate` for creating views. This package does **not** hard-require library dialects; it uses raw SQL + `resolveDriver()`.

### SQLite `db:init`

- Does **not** use a server root connection.
- Creates or verifies an on-disk file via PDO SQLite (`PRAGMA schema_version`).
- Never truncates an existing database file.
- Does **not** delete empty or failed files unless exclusive ownership is proven (a failed create may leave an empty file).
- Rejects `:memory:`, URI-style names, destination symlinks, directories, missing/inaccessible parents, and control characters.
- Relative paths: parent directory is checked via `realpath` so intermediate ancestor symlinks that escape the project root are refused. Absolute paths keep OS path semantics (no POSIX backslash→separator rewriting).
- Path contract (aligned with library `DbConnect::connectSqlite`): absolute `DB_NAME` is used as-is in the PDO DSN;
  relative `DB_NAME` is **CWD-relative**. Run `db:init` from the project root (or use an absolute path).
  If CWD is not the project root, `db:init` fails explicitly instead of writing a divergent file.
- New files follow the process umask; mode `0600` is not forced (CLI and PHP runtime users may differ).
- Concurrent malicious filesystem races are out of scope.
- Broader project-root path resolution for runtime `connect()` remains a separate library finding.

### Other limitations

- SQLite has no native `ALTER TABLE ... ADD CONSTRAINT`; `db:unique` falls back to `CREATE UNIQUE INDEX`.
- On PostgreSQL/SQLite, `db:drop` table preview is a simplified column list (not a full `CREATE TABLE` reconstruction). Views preview via view definition SQL when available.

**Production migrations** (`db:migrate`) remain in `gemvc/library`:

```bash
vendor/bin/gemvc db:migrate UserTable
vendor/bin/gemvc db:migrate UserOrderSummaryViewTable
```

## Admin (development)

```bash
vendor/bin/gemvc admin:setpassword
vendor/bin/gemvc admin:setadmin
```

Trusted local operators only (filesystem + database credentials).

`admin:setpassword` writes the exact key `ADMIN_PASSWORD` using Symfony-Dotenv-compatible quoting
(single-quoted when the password has no apostrophe; concatenated `'…'"'"'…'` segments when it does).
Passwords with NUL/CR/LF are rejected. Leading/trailing spaces are preserved.
Assignment updates use a statement scanner so text inside unrelated multiline values is not rewritten;
keys are matched case-sensitively (`admin_password` is left alone). When `ADMIN_PASSWORD` is absent it is
appended at EOF (never spliced after `APP_ENV`), preserving all original bytes including inline comments.
POSIX writes use an exclusive temp file at mode `0600`, then `rename`. Rename replaces the inode, so
ownership becomes that of the temp file (usually the CLI user), not the previous owner. Intentionally
read-only destinations and destination owners other than the current uid are refused when detectable.
Final mode `0600` means a PHP runtime under a different system user cannot read `.env` unless operators
align those users deliberately — this command will not broaden permissions. Concurrent malicious
filesystem races are out of scope. On Windows, password input may be visible; POSIX mode/ownership
claims do not apply.

`admin:setadmin` refuses to create an administrator unless a fail-closed empty `users`
table check succeeds (verified twice: before prompts and immediately before create).
A residual check-then-insert race remains; application `firstAdminUser()` is defense-in-depth.

## Optional tools (during init)

When `gemvc/cli-dev` is installed, `gemvc init` may offer PHPStan / PHPUnit / Pest via `OptionalToolsInstaller`.

Safety contract (Phase 7c):

- Composer and Pest run as argv `proc_open` subprocesses (no shell strings, no parent `chdir`).
- `COMPOSER_BINARY` is treated as an executable path only (not a shell command). An invalid override does not fall back to PATH discovery.
- Existing `phpstan.neon` / `phpunit.xml` (including symlinks) are preserved; new files use exclusive create.
- `pest --init` runs only when `tests/` is absent or a genuinely empty regular directory, and only when Pest/PHPUnit config markers are absent. Non-empty suites, symlinked `tests/`, and non-regular destinations are refused; package install may still succeed with manual-setup guidance.
- Status messages distinguish package failure, config created/preserved/failed, and safe init skip (no undifferentiated success).
- Optional failures warn and return; they do not call `Command::error()` / terminate the parent installer.
- Non-interactive mode (`-n`) skips all optional prompts and installs.
- Windows note: PATH launcher probing and executable-bit semantics differ; prefer an absolute `COMPOSER_BINARY` path in automation.

## Not in this package

| Command | Package |
|---------|---------|
| `init`, `setup` | `gemvc/library` |
| `db:migrate`, `DbConnect` | `gemvc/library` |
