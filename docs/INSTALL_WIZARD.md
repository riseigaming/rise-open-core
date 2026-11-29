# Local installation wizard

`./rise doctor` checks the source and prerequisites without writing to the installation. `./rise install` guides the terminal installation. The [detailed runbook](INSTALL_RUN34.md) provides the native MariaDB provisioning, preflight, and root-owned enrollment steps.

## Prepare the source

Select the exact published revision and make sure `HEAD` below points to it. Use a new, empty export destination.

```sh
git clone https://github.com/riseigaming/rise-open-core.git
cd rise-open-core
git rev-parse HEAD
git status --short
mkdir ../rise-local
git archive --format=tar HEAD | tar -xf - -C ../rise-local
cd ../rise-local
./rise doctor
./rise install
```

Run the initial checks in a clean export, before adding vendor files, `.env`, or runtime files. Stop if the manifest is missing or mismatched. The doctor's exit status indicates whether the source and tools are ready to start.

## Finish in the terminal

1. Confirm the installer prompt. Rise verifies the clean manifest and prepares private storage and a mode-0600 `.env` template.
2. Prepare a new MariaDB instance and empty schema, then enroll the reviewed instance with the OS administrator using sections 2–3 of the [runbook](INSTALL_RUN34.md). Run the native preflight before creating the schema and database user. The application and installer run as your normal OS user.
3. Edit the private `.env` for the dedicated credentials, reviewed TCP port, and local HTTP port. Rerun `./rise install`. It installs the locked dependencies, verifies the enrolled target, captures and checks a native dump, generates the key if missing, and runs the guarded migrations.
4. Enter the first administrator details at the existing terminal prompt. The installer runs `app:install:check` and starts the loopback CMS. Open the address printed in the terminal and verify your login. The site starts in Emerald on the standard local profile.

`ACTION_REQUIRED` identifies a step that needs your input. `BLOCKED` identifies an unverified source or target. `FAILED` identifies a command that did not finish. Keep the same source directory, private state, and verified snapshot when retrying. The installer rechecks the source manifest and MariaDB identity, and skips completed migrations and admin creation. If the schema contains an incomplete migration ledger, review it using the runbook before attempting any recovery.

## Open the browser guide

```sh
./rise web-setup --port 18734
# Add --php /absolute/path/to/php and
# --composer /absolute/path/to/composer if needed.
```

Open the terminal's `http://127.0.0.1:18734/` address on the same computer. Do not use the `localhost` alias. Keep the terminal open and press Ctrl-C to stop the server. If the port is in use, choose another free port. Run the server as a normal OS user and do not tunnel or share it.

**Displayed installation profile.** The guide shows English as the default language with Turkish and Spanish enabled, UTC, supported TRY/USD/EUR fiat wallet assets, and the Normal/VIP/Riskli user classifications. Choose a real installation country and a supported fiat currency at the terminal prompts. Enter the first admin identity and password there. The profile does not read the live database and grants no country authorization, FX, or provider access.

The steps cover source and environment, database trust, storage and environment settings, lock and snapshot, migrations and admin setup, and first use. **Recheck local state** refreshes file and environment observations without connecting to the database. Stop if the source changes after initial verification. If runtime files exist after a server restart, retain the initial clean-source verification and follow the manual runbook. Do not delete runtime files to obtain a verification result.

## Storage and private settings

The web guide's only write operation is **Prepare private storage**. The clean source must have been verified in the same server session, and the checkbox must be explicitly selected. The existing helper creates missing storage/cache/DB_BACKUPS directories with mode 0700. Existing ownership and permissions are preserved, and symlink redirects are rejected. Check DB_BACKUPS permissions separately as described in the runbook.

In the terminal, use `./rise setup prepare-storage` for a dry run and `./rise setup prepare-storage --apply` to apply it explicitly. This operation grants no database privileges.

For manual installation, create `.env` with mode 0600 without overwriting an existing file. Generate APP_KEY only once for a new installation, after the locked vendor dependencies are in place. Enter all passwords only in the terminal or a private editor.

## Next steps

Prepare PHP ^8.4 (the lock minimum is 8.4.1), Composer 2, Python 3.8+, native MariaDB, and the required PHP extensions. Before any database operation, follow the [runbook](INSTALL_RUN34.md) requirements for independent instance identity, a new empty schema, root-owned enrollment, and a real snapshot. Do not use another operator's database or bypass guards.

After installation, continue with [first admin and CMS use](FIRST_HUMAN_TEST.md). Installation requires no Nova, ChessBet, or real provider account.
