<p align="center"><a href="https://laravel.com" target="_blank"><img src="https://raw.githubusercontent.com/laravel/art/master/logo-lockup/5%20SVG/2%20CMYK/1%20Full%20Color/laravel-logolockup-cmyk-red.svg" width="400" alt="Laravel Logo"></a></p>

<p align="center">
<a href="https://github.com/laravel/framework/actions"><img src="https://github.com/laravel/framework/workflows/tests/badge.svg" alt="Build Status"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/dt/laravel/framework" alt="Total Downloads"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/v/laravel/framework" alt="Latest Stable Version"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/l/laravel/framework" alt="License"></a>
</p>

## About Laravel

Laravel is a web application framework with expressive, elegant syntax. We believe development must be an enjoyable and creative experience to be truly fulfilling. Laravel takes the pain out of development by easing common tasks used in many web projects, such as:

- [Simple, fast routing engine](https://laravel.com/docs/routing).
- [Powerful dependency injection container](https://laravel.com/docs/container).
- Multiple back-ends for [session](https://laravel.com/docs/session) and [cache](https://laravel.com/docs/cache) storage.
- Expressive, intuitive [database ORM](https://laravel.com/docs/eloquent).
- Database agnostic [schema migrations](https://laravel.com/docs/migrations).
- [Robust background job processing](https://laravel.com/docs/queues).
- [Real-time event broadcasting](https://laravel.com/docs/broadcasting).

Laravel is accessible, powerful, and provides tools required for large, robust applications.

## Learning Laravel

Laravel has the most extensive and thorough [documentation](https://laravel.com/docs) and video tutorial library of all modern web application frameworks, making it a breeze to get started with the framework.

In addition, [Laracasts](https://laracasts.com) contains thousands of video tutorials on a range of topics including Laravel, modern PHP, unit testing, and JavaScript. Boost your skills by digging into our comprehensive video library.

You can also watch bite-sized lessons with real-world projects on [Laravel Learn](https://laravel.com/learn), where you will be guided through building a Laravel application from scratch while learning PHP fundamentals.

## Agentic Development

Laravel's predictable structure and conventions make it ideal for AI coding agents like Claude Code, Cursor, and GitHub Copilot. Install [Laravel Boost](https://laravel.com/docs/ai) to supercharge your AI workflow:

```bash
composer require laravel/boost --dev

php artisan boost:install
```

Boost provides your agent 15+ tools and skills that help agents build Laravel applications while following best practices.

## Contributing

Thank you for considering contributing to the Laravel framework! The contribution guide can be found in the [Laravel documentation](https://laravel.com/docs/contributions).

## Code of Conduct

In order to ensure that the Laravel community is welcoming to all, please review and abide by the [Code of Conduct](https://laravel.com/docs/contributions#code-of-conduct).

## Security Vulnerabilities

If you discover a security vulnerability within Laravel, please send an e-mail to Taylor Otwell via [taylor@laravel.com](mailto:taylor@laravel.com). All security vulnerabilities will be promptly addressed.

## License

The Laravel framework is open-sourced software licensed under the [MIT license](https://opensource.org/licenses/MIT).

## Marketplace asset foundation (Phases 0–1)

Standalone private assets are now available alongside the existing product attachment API. Existing Passport authentication, numeric product asset IDs, products, orders, and entitlements remain compatible. New standalone assets use UUIDs and are owner-only; linking these assets to products belongs to Phase 2. No existing data is backfilled or replaced. `UploadStatus` is separate from the legacy `AssetStatus` enum.

### Setup

```bash
composer install
php artisan migrate
php artisan queue:work database --timeout=300 --tries=3
php artisan schedule:work
```

Use PostgreSQL and a database queue. Update existing environments from `DB_QUEUE_RETRY_AFTER=210` to `360` or higher; it must exceed the longest worker timeout. Select `ASSET_DISK=local` for private local storage or `ASSET_DISK=b2` with the B2 settings in `.env.example`; existing R2 configuration remains supported. Local storage must persist and be shared with workers. Configure quotas from `.env.example`. PostgreSQL sessions now use UTC to match Laravel and prevent premature upload expiry on hosts using local time. Standalone library uploads complete synchronously with size, MIME, and image checks; they do not require ClamAV, ffprobe, or a queue worker to become ready. Product attachments also complete in the upload request with file-type and size checks, returning 201 with status ready; they do not require ClamAV, ffprobe, or a validation worker. Workers remain necessary for deletion and scheduled recovery. Queue failures can be inspected with `php artisan queue:failed`.

Create separate private development/production R2 buckets with public access disabled and bucket-scoped credentials. Do not share these buckets with unrelated applications. Use the R2 S3 endpoint, not a public/custom domain. Configure CORS for the actual frontend origins, PUT/GET/HEAD, `Content-Type`, `Range`, and any additional headers returned by initiation; expose `ETag`, `Content-Length`, `Content-Range`, and `Accept-Ranges`. Add a lifecycle rule expiring `staging/` objects after one day as a cleanup backstop. Never apply that rule to `assets/`.

For product uploads, run `composer serve:uploads` locally to allow 250 MiB files and 260 MiB multipart requests. Configure PHP and the web server separately in production. Authenticated clients can read `GET /api/upload-rules` for the current product and library limits. See the [product file contract](SPEC.md#private-files).

Defaults: five pending/validating uploads per user; 2 GiB per-user and 10 GiB global reservations. The latter quotas cover the new standalone asset store, not existing legacy product uploads. Format limits are in `config/assets.php`: JPEG/PNG/WebP and TXT 5 MiB, PDF 50 MiB, MP3 30 MiB, ZIP 100 MiB, MP4 200 MiB. Standalone MP4 uploads are checked for file type, without codec inspection; playback depends on browser codec support. ZIP files are never extracted and are delivered as attachments. Uploads are not malware-scanned in this MVP flow. PDFs and TXT are attachments too. These quotas reserve declared bytes; untrusted direct PUTs can exceed a declaration before validation, so they are not a hard storage spending cap.

### API example

All new routes require an existing Passport bearer token. Set `API_BASE` to your API origin and `TOKEN` to a development token. Neither value belongs in source control.

```bash
curl -X POST "$API_BASE/api/assets/initiate" \
  -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' \
  -d '{"filename":"notes.txt","mime_type":"text/plain","expected_size_bytes":12}'
```

The 201 response contains `data.id`, `data.status`, and `upload.url`, `upload.headers`, `upload.expires_at`. Upload the raw file bytes using PUT to `upload.url`, with every returned header. Do **not** forward the Passport token. Browser-managed Host and Content-Length headers are omitted from the response. The URL expires in 15 minutes.

```bash
# UPLOAD_URL and ASSET_ID come from the initiation response.
curl -X PUT "$UPLOAD_URL" -H 'Content-Type: text/plain' --data-binary @notes.txt
curl -X POST "$API_BASE/api/assets/$ASSET_ID/complete" -H "Authorization: Bearer $TOKEN"
curl "$API_BASE/api/assets/$ASSET_ID" -H "Authorization: Bearer $TOKEN"
curl "$API_BASE/api/assets/$ASSET_ID/access" -H "Authorization: Bearer $TOKEN"
```

Completion performs basic checks in the request and returns 200 with a ready asset. Duplicate completion returns the ready asset without repeating the work. Invalid content returns 422 and leaves the asset rejected. Storage failures return 503 and allow completion to be retried, including for existing validating uploads. Validation copies staging to a unique server-only final key, inspects that exact snapshot using bounded temporary disk space, and verifies bytes/MIME and image decoding without malware or video-codec scanning. Retries reuse the snapshot; changing staging cannot change published bytes. Final objects receive safe disposition/type/cache metadata. Access returns a 10-minute signed GET with `Cache-Control: no-store`; never persist or log signed URLs. Revocation/deletion cannot recall an already issued URL before expiry.

`GET /api/assets` paginates owned metadata (20 per page). `DELETE /api/assets/{uuid}` accepts only ready assets and returns 202 with a deletion tombstone. Objects and reservations remain tracked until cleanup succeeds and the staging PUT has expired. `php artisan assets:cleanup` runs every 15 minutes: it expires abandoned uploads, retries interrupted validation/deletion, removes expired staging objects, and reconciles unreferenced objects older than 24 hours. Deletion and validation lock the asset row. Phase 2 attachment operations must acquire the same lock and prevent deletion of referenced assets.

Expected errors: 401 unauthenticated, 403 inactive account, 404 foreign/missing asset, 409 illegal state/expired upload, 422 invalid input/quota, 429 rate limit, 503 signing/storage unavailable. Metadata responses never contain internal keys. The legacy `POST /api/assets/{numeric-id}/access` endpoint remains separate.

### Verification

```bash
php artisan test --compact
# Requires the isolated asone_marketplace_test database; never point tests at application data.
php vendor/bin/pest --configuration phpunit.pgsql.xml --compact
vendor/bin/pint --dirty --format agent
```

If SQLite extensions are installed but disabled in the CLI configuration, use `php -d extension=pdo_sqlite -d extension=sqlite3 vendor/bin/pest --compact`. PostgreSQL tests cover real row-lock contention; SQLite cannot verify it. Signing tests use the actual S3 SDK with dummy credentials and storage tests use local fakes. Real B2/R2 PUT/GET, bucket CORS and browser MP4 range seeking/expiry still require deployment-environment verification with a private development bucket.

References: [Laravel filesystem](https://laravel.com/docs/13.x/filesystem), [R2 presigned URLs](https://developers.cloudflare.com/r2/api/s3/presigned-urls/), [R2 CORS](https://developers.cloudflare.com/r2/buckets/cors/).
