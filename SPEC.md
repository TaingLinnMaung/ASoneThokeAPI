# ASoneThoke backend specification

The Laravel 13 API owns marketplace data, authorization, file access and order state. One account can buy and sell. The Next.js client exchanges a server-held Passport token for API access. See the [frontend specification](../frontend/SPEC.md) for browser behavior.

This document describes the implemented API. When older design notes differ, check [routes](routes/api.php), request validators, resources and [feature tests](tests/Feature) before extending a contract.

## API boundaries

Paths below are relative to `/api`. Send `Accept: application/json` and use Passport bearer authentication for protected requests. Preserve each endpoint's response shape. Resource responses typically wrap records in `data`, paginated collections include navigation metadata, and token and signed-link responses have their own shapes.

| Area | Entry points | Access and behavior |
| --- | --- | --- |
| Authentication | POST `auth/register`, POST `auth/login`, GET `auth/me`, POST `auth/logout` | Registration returns a user with 201. Login issues a token with an expiry. Me and logout require authentication. |
| Seller profile | POST `seller/register`, GET `seller/profile` | An active account can apply. Seller approval is independent of the account role. |
| Catalog | GET `categories`, `products`, `products/{product}` | Public reads use numeric product IDs. Apply the visibility rules below. |
| Seller products | `seller/products`, `seller/products/{product}` | List, create, read and update owned products. POST to the item's `publish` or `archive` action. There is no product delete route. |
| Seller orders | GET `seller/orders`, GET `seller/orders/{order}`, POST `seller/orders/{order}/approve` or `/reject` | An active seller sees only orders for products their profile owns. Seller responses omit buyer checkout keys. |
| Purchases | POST and GET `orders`, GET `orders/{order}`, `library`, `library/{product}` | Scope orders to the buyer. Library access depends on product grants. |
| Administration | `admin/overview`, `admin/users`, `admin/seller-profiles`, moderation and revocation actions | Check authorization on the server. Role changes use PATCH `users/{userId}/role` outside the admin prefix. |

Keep the wire values in [app/Enums](app/Enums) stable. Account status is `active` or `suspended`. Seller status is `pending`, `active`, `suspend` or `reject`. Roles are `user`, `admin` and `super-admin`. Preserve the super-admin self-demotion guard.

## Marketplace invariants

- **Editing and publication.** Enforce ownership and active seller and account checks. A blocked product cannot be edited by its seller. Publishing requires an enabled category, zero `price_mmk`, all attachments ready and at least one non-preview attachment. Preserve the first publication timestamp.
- **Visibility.** Reuse `Product::publiclyVisible()`. A listing must be published, unblocked, in an enabled category and owned by an active seller with an active account. Archiving removes public visibility. Existing buyers can still qualify for delivery through an unrevoked grant. Blocking denies delivery.
- **Checkout.** POST `orders` accepts a positive integer `product_id` and UUID `checkout_key`. Only free checkout is enabled. Reject self-purchase and hidden listings. Derive buyer and amount on the server. Create a pending order and an `order.placed` audit entry together. The buyer receives no new access at this step.
- **Ownership.** Follow `orders.product_id` to `products.seller_profile_id`. Product ownership is immutable through the API. Revisit historical order ownership before adding product transfers. Scope seller queries through the profile's products. [OrderPolicy](app/Policies/OrderPolicy.php) requires the owning active seller for decisions. Neither administrative role confers seller permissions. Hide foreign orders with 404.
- **Decisions.** [CheckoutService](app/Services/CheckoutService.php) rechecks ownership and locks the accounts, profile, product and order. Approval requires an eligible buyer and a still-visible free product. It records `paid`, `paid_at`, the buyer's product grant and a seller-attributed `access.granted` audit in one transaction. The existing paid state represents fulfillment of a free order. Rejection records `cancelled` and `order.rejected` without granting access. A subsequent decision returns 409.
- **Retries.** Return 201 on creation and 200 with the existing order for the same buyer, key and product. Replays never grant access, restore revoked permissions or create another audit. A mismatched key, another pending order or an active grant prevents a new checkout with 409. After revocation, a fresh key creates a new pending order requiring a new seller approval.
- **Moderation.** Keep status changes and revocations consistent with [MarketplaceModeration](app/Services/MarketplaceModeration.php). Test both visibility and access after changes. A past order alone does not authorize delivery.

## Private files

| Contract | Product attachment | Standalone file |
| --- | --- | --- |
| Identity | Numeric `ProductAsset` scoped to a product | Owner-only UUID upload |
| Upload | Multipart POST `seller/products/{product}/assets` | POST `assets/initiate`, PUT raw bytes to the returned URL with returned headers, POST `assets/{uuid}/complete` |
| Access | POST `assets/{id}/access` | GET `assets/{uuid}/access` |
| Management | PATCH or DELETE `seller/products/{product}/assets/{id}` | GET `assets`, GET or DELETE `assets/{uuid}` |

Authenticated active users can GET `upload-rules`. The response has `data.product` and `data.standalone` maps keyed by MIME type. Each value contains `extensions`, `type` and `max_bytes`. [ProductFileFormats](app/Services/ProductFileFormats.php) combines an explicit MIME allowlist with [format definitions](config/assets.php), [product limits](config/marketplace.php) and PHP upload limits. Keep these maps separate. Do not include storage configuration or signing credentials.

For product attachments use kind `video` for MP4 and `file` for everything else. Default limits are 5 MiB for JPEG, PNG and WebP, 30 MiB for MP3, 100 MiB for ZIP, 25 MiB for PDF and 250 MiB for MP4. Check extension, byte size and detected MIME before reservation, then check stored bytes again. Image headers must agree with the MIME. ZIP files remain opaque downloads. These checks cannot establish malware safety or codec compatibility.

Product access returns `url`, `download_url` and `expires_at`. Images, audio and video can open inline. PDF and ZIP use attachment disposition. The independently signed download URL forces attachment disposition for any format.

Product delivery checks [ProductAssetPolicy](app/Policies/ProductAssetPolicy.php) at link issuance and signed delivery. Public previews require a visible product. Other viewers need an eligible seller, moderation or buyer grant. Only ready, unblocked content qualifies.

Standalone completion validates synchronously. Repeating completion on a ready upload is safe. Invalid content returns 422. A storage failure can return 503 and allow retry. Deleting a ready file returns 202 while cleanup continues. Keep storage keys private, omit credentials from signed transfers and never log signed URLs. See the [storage guide](README.md) and [asset configuration](config/assets.php) for quotas, disks and expiry.

## Development and verification

1. Install with `composer install`. Configure a local environment from `.env.example`, PostgreSQL, Passport keys and a personal access client, private storage and the database queue. Run `php artisan migrate` against the development database and `composer serve:uploads` for a loopback API with 250 MiB file and 260 MiB request limits. Configure PHP and the upstream HTTP server separately in production. The API accounts for PHP limits and reserves 64 KiB of POST space for form data.
2. Run `php artisan queue:work database --timeout=300 --tries=3` and `php artisan schedule:work` separately for cleanup and recovery. Keep the queue retry interval above the worker timeout. See [scheduled commands](routes/console.php).
3. For an API change, inspect `php artisan route:list --path=api`. Update validation, policies, services, resources and the frontend handlers and types affected by the change. Cover success, unauthorized access, foreign records, invalid input and retries where applicable.
4. Run targeted Pest tests, for example `php artisan test --compact tests/Feature/MarketplaceTest.php`. Use `php artisan test --compact` for the wider suite and `vendor/bin/pint --dirty --format agent` after PHP edits. Verify locking with `php vendor/bin/pest --configuration phpunit.pgsql.xml --compact` only against the isolated `asone_marketplace_test` database.

## Future changes

Paid checkout and attaching standalone uploads to products are separate future features. Before enabling payment, define payment confirmation, replay and refund behavior. Before linking UUID files, define ownership and delivery rules, lock the file during attachment and prevent deletion while referenced. Preserve existing numeric links and buyer access through any migration.
