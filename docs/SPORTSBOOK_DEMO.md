# Synthetic Sportsbook fixtures

After the [guarded local installation](INSTALL_RUN34.md), open `/cms/sportsbook` to preview packaged fictional football, basketball and tennis fixtures. The [fixture file](../resources/fixtures/sportsbook-demo-v1.json) supplies match winner, totals and handicap markets. Kickoffs rotate on a UTC schedule. A configured adapter remains the source for the normal board. Adapter errors return an unavailable response. The older `?mode=A` snapshot remains read-only.

To place a local test bet, use the enrolled isolated database with outbound traffic blocked. Enable the existing local finance settings `SPORTSBOOK_LOCAL_PARITY_MODE=true`, `SPORTSBOOK_LOCAL_WRITE_TARGET=local`, and `SPORTSBOOK_LOCAL_FINANCE_ENABLED=true`. Leave the adapter unconfigured and the read source at its default `adapter_live`. The existing finance pause, user authorization, country rules and product wallet policy apply. The production environment has no access to the packaged fixture acceptance path.

Fund the QA member through an existing promotion or an authorized manual finance credit. Sportsbook reads the member’s active supported wallet in its existing currency. An account-bound selection identifies the current fixture and price. The standard acceptance endpoint records the stake once in the existing transaction and ledger and places a `pending` coupon in **My sportsbook bets**.

Use **Sportsbook operations** at `/cms/admin/sportsbook` for authorized rejection or cancellation. The normal review records one refund linked to the original debit. This flow adds no schema and no outcome processing.
