# Backend maintainability review

Reviewed 2026-12-16 after introducing seller order decisions. This review focuses on marketplace workflows, storage and the tests that protect them. See [test results](TESTCOVERAGE.md) and [current behavior](SPEC.md).

## Resolved — synchronous upload concurrency

The [worker](tests/Fixtures/marketplace-worker.php) now reports the asset ID and state returned by product upload and standalone completion. The [concurrency tests](tests/Feature/MarketplaceConcurrencyTest.php) use shared temporary storage and verify the final bytes, quota accounting and synchronous validation. Both workers must still contend for the database lock. All six cases passed ten consecutive PostgreSQL runs and all 200 tests passed in that PostgreSQL run. See the coverage report for the expanded order suite.

## Resolved — product format handling

[ProductFileFormats](app/Services/ProductFileFormats.php) centralizes product format selection, file limits and content checks. The [rules endpoint](app/Http/Controllers/UploadRulesController.php) supplies distinct product and standalone rules to both upload forms. Extend the [upload tests](tests/Feature/AssetUploadTest.php) when adding formats. Preserve the default download disposition for unknown or non-previewable content and never extract uploaded archives.

## Remaining findings

### 1. Medium — two upload systems share class names

The service directories `app/Services` and `app/Services/Assets` both contain `AssetUploadService` and `AssetInspector`. The former manages numeric product attachments and the latter manages UUID files with staging, reservations and expiry. Searching for a class or importing it during a change can lead to the wrong workflow.

Use explicit names such as `ProductAssetUploadService` and `StandaloneAssetUploadService` when next modifying these classes. Update imports, job dependencies, fixtures and container bindings together. Keep distinct status enums and cover both access routes before moving code.

### 2. Medium — storage work extends lock duration

[ValidateAssetJob](app/Jobs/ValidateAssetJob.php) holds the asset row lock while checking, copying, streaming and inspecting the snapshot. [Initiation](app/Services/Assets/AssetUploadService.php) also serializes reservations on a shared row while computing totals and signing a URL. Slow storage can delay other requests. No production latency was measured.

Measure lock waits and transaction duration separately for initiation and completion. Keep the current locking if contention is low. Before moving file operations outside a transaction, prove that duplicate completion, deletion, retries and staging overwrites cannot publish different bytes or double-count quota.

### 3. Medium — completion failures lose diagnostic context

The completion service catches any `Throwable` from synchronous validation and returns 503. A programming error and a temporary storage outage can look identical. [AssetStorage](app/Services/Assets/AssetStorage.php) already demonstrates logging a safe operation and asset ID for signing failures.

Record the operation, asset ID and exception class without raw provider messages, credentials or signed URLs. Distinguish retryable storage failures from unexpected errors. Verify the public error stays generic and a retry reuses the same snapshot.

## Boundaries worth preserving

- [CheckoutService](app/Services/CheckoutService.php) records pending checkout separately from fulfillment. The owning seller’s approval, product grant and decision audit commit together. Keep order visibility scoped through the product owner. Preserve the rollback and replay tests when adding payment support.
- [Product visibility](app/Models/Product.php) and [delivery authorization](app/Policies/ProductAssetPolicy.php) answer different questions. An archived listing can remain available to a buyer. Keep an explicit test for that distinction.
- [SellerProductController](app/Http/Controllers/SellerProductController.php) owns publication checks. If another entry point starts publishing products, extract the existing checks and transaction together so both callers enforce identical rules.

For the next upload change, improve diagnostics, then measure contention. Keep renames separate from lifecycle changes so reviewers can isolate behavioral differences.
