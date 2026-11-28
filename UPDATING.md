# Updating and maintaining a Rise Open Core fork

Before applying a version that defaults to UTC, pin `APP_TIMEZONE` to the previous application timezone (historically `Europe/Istanbul`) if existing timestamps were written in local time. Changing the application timezone does not convert stored timestamps.

The open-source repo is the upstream source. Your changes and local configuration
remain yours. Do not copy another installation's .env, runtime keys, DB or backup.

For a clone on the upstream main branch, fetch and review before integrating:
```sh
git fetch origin
git diff HEAD..origin/main --stat
git merge --ff-only origin/main
```

For a fork, set the official repo as a separate upstream once:
```sh
git remote add upstream https://github.com/riseigaming/rise-open-core.git
git fetch upstream
git diff HEAD..upstream/main --stat
```
Then merge the specific reviewed upstream commit into your own feature branch,
resolve customizations and run project validation before applying any migration.
A fork with extra commits cannot generally fast-forward via the upstream command.

On a fresh export, verify the matching SOURCE_SHA256.json against its files
before running Composer or generating runtime data. Follow docs/INSTALL_RUN34.md.
Back up and independently verify the *specific* local database before additive
migrations. Never run migrate:fresh/reset or bypass root-owned enrollment.
Update compatibility across versions is not implicitly guaranteed by Git alone.

Additional developer guidance: [GitBook update instructions](docs/gitbook/updating.md) and [Changelog](CHANGELOG.md).

## Sportsbook and built-in catalog upgrade

This revision expects 72 migration names. On the enrolled target, retain a private native backup and record row counts and ordered hashes for the standard transaction, ledger, wallet and acceptance tables before applying code. Compare the applied names with the source filenames and check separately for the legacy table `sportsbook_demo_coupons` and the migration `2026_11_28_000100_create_sportsbook_demo_coupons`.

If either legacy object exists, stop before upgrading. Archive the legacy rows and original schema, verify the native dump, and reconcile the table and migration ledger with the owner of that QA instance. The old rows represent standalone demo points. Converting them into canonical credits would invent a financial effect. The two previously reviewed QA rollbacks apply only to those instances. Any other populated installation requires its own reviewed preservation and removal plan. Do not edit the migration ledger by hand.

For a matching 72-name installation with neither legacy object, `php artisan migrate --no-interaction` should report nothing to migrate. On the same verified instance, run `php artisan db:seed --class=InternalGamesCatalogSeeder` and `php artisan app:install:check`. The catalog seeder fills missing built-in entries. Existing disabled entries retain their settings and an identity collision rolls back the entire catalog operation. Compare the finance hashes before opening the application.
