# Backend test coverage

Measured on 2026-12-16 after adding seller order decisions with Pest. See [maintainability findings](FEATURE_ANALYZE.md) and the [API specification](SPEC.md).

| Configuration | Cases | Passed | Failed | Skipped | Assertions |
| --- | ---: | ---: | ---: | ---: | ---: |
| SQLite in memory | 236 | 223 | 0 | 13 | 1,121 |
| Isolated PostgreSQL 18 | 236 | 236 | 0 | 0 | 1,189 |

These runs exercise the same cases. PHP had neither PCOV nor Xdebug loaded, so line and branch coverage are unknown. Passing tests measure only the assertions exercised.

## Coverage by feature

Counts include dataset expansions. File names below are relative to [tests/Feature](tests/Feature) unless indicated.

| Area | Test files | Cases | Behaviors exercised |
| --- | --- | ---: | --- |
| Identity | AuthenticationTest, UserRoleTest | 15 | Registration, invalid credentials, throttling, Passport issuance and revocation, role changes |
| Seller and admin | SellerProfileTest, AdminDashboardTest | 30 | Applications, permissions, directory filters, pagination and totals |
| Marketplace | MarketplaceTest, MarketplaceMigrationTest | 23 | Publication, visibility, checkout replay, revocation, audit rollback and existing records during migration |
| Seller orders | SellerOrderTest | 19 | Shop isolation, buyer history, forbidden decisions, forged fields, entitlement timing, rejection, eligibility and rollback |
| Product files | AssetUploadTest, AssetDeliveryTest | 44 | Upload rules, exact size boundaries, extension and content checks, private delivery, seller and buyer permissions, inline media and signed downloads |
| Standalone files | StandaloneAssetTest, StandaloneAssetValidationTest, LocalAssetStorageTest | 95 | Quotas, ownership, signing, snapshot integrity, retries, cleanup, expiry and range responses |
| Concurrency | MarketplaceConcurrencyTest | 8 | Concurrent checkout, seller decisions, quota reservations and completion |
| Examples | Feature and Unit ExampleTest | 2 | Root-page smoke check and a constant assertion with no application coverage |

SQLite skipped all eight concurrency cases and five database constraint cases across MarketplaceTest and StandaloneAssetTest. PostgreSQL ran them all.

The first SQLite run returned two matches instead of one in the seller search case in [AdminDashboardTest.php](tests/Feature/AdminDashboardTest.php). All 11 admin cases and the full SQLite suite passed on rerun. Random shop names, applicant names or emails could match `aye`. The original matching values were not captured. Use deterministic nonmatching fixtures when addressing this separately.

## Verified concurrency behavior

[MarketplaceConcurrencyTest.php](tests/Feature/MarketplaceConcurrencyTest.php) passed three consecutive PostgreSQL runs with eight cases per run. Each race verifies that both worker processes are waiting on database locks before the parent releases its lock.

- **Checkout.** Concurrent retries under one key return 201 and 200. Distinct keys return 201 and 409. Both scenarios leave one pending order, one placement audit and no grant.
- **Seller decisions.** Two approvals or a simultaneous approval and rejection produce one decision and one conflict. Only approval grants access. Both outcomes occurred across repeated runs.
- **Seller quota.** One upload returns a ready attachment and the other reports a 422 quota error. The database contains one attachment, its size counts once and its stored bytes match the input.
- **Standalone completion.** Both workers share a temporary local disk with valid staged bytes. Both return the same ready UUID. The test verifies the final content, size and single database record.

Both cases assert an empty jobs table after synchronous validation and remove temporary files in a finally block. The [worker](tests/Fixtures/marketplace-worker.php) reports the returned asset ID and state for these operations. Keep HTTP success code checks in endpoint tests.

## Reproduce and extend

Run from the backend directory. Check that database environment overrides point only to disposable test databases. The PostgreSQL suite runs migrations and requires the isolated `asone_marketplace_test` database.

```sh
php vendor/bin/pest --compact
php vendor/bin/pest --configuration phpunit.pgsql.xml --compact tests/Feature/MarketplaceConcurrencyTest.php
php vendor/bin/pest --configuration phpunit.pgsql.xml --compact
```

With a PHP coverage driver enabled, add `--coverage` to record application coverage for the configured `app` source tree. Record the driver, revision, database and skips with the result.

MarketplaceTest verifies that replay after revocation preserves the revoked grant. A new key requires fresh approval. Next, test a standalone upload completion racing deletion. Assert final state, audit counts and access decisions. For remote storage releases, verify signed upload, download, CORS and range requests against a private development bucket. Local fakes and signing checks cannot establish those deployment results.
