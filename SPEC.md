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
| Purchases | POST and GET `orders`, GET `orders/{order}`, `library`, `library/{product}` | Scope orders to the buyer. Library access depends on product grants. |
| Administration | `admin/overview`, `admin/users`, `admin/seller-profiles`, moderation and revocation actions | Check authorization on the server. Role changes use PATCH `users/{userId}/role` outside the admin prefix. |

Keep the wire values in [app/Enums](app/Enums) stable. Account status is `active` or `suspended`. Seller status is `pending`, `active`, `suspend` or `reject`. Roles are `user`, `admin` and `super-admin`. Preserve the super-admin self-demotion guard.

## Marketplace invariants

- **Editing and publication.** Enforce ownership and active seller and account checks. A blocked product cannot be edited by its seller. Publishing requires an enabled category, zero `price_mmk`, all attachments ready and at least one non-preview attachment. Preserve the first publication timestamp.
- **Visibility.** Reuse `Product::publiclyVisible()`. A listing must be published, unblocked, in an enabled category and owned by an active seller with an active account. Archiving removes public visibility. Existing buyers can still qualify for delivery through an unrevoked grant. Blocking denies delivery.
- **Checkout.** POST `orders` accepts a positive integer `product_id` and UUID `checkout_key`. Derive buyer, amount and status on the server. Use whole MMK integers. Only free checkout is enabled. Reject self-purchase and check visibility before granting new access.
- **Retries.** [CheckoutService](app/Services/CheckoutService.php) locks records in a transaction. A new checkout creates a paid order, grants or restores product access and records an audit event together. Return 201 on creation and 200 for the same buyer, key and product on replay. Reusing the key for another product, a pending order or an existing active grant can produce 409. A replay must never restore revoked access.
- **Moderation.** Keep status changes and revocations consistent with [MarketplaceModeration](app/Services/MarketplaceModeration.php). Test both visibility and access after changes. A past order alone does not authorize delivery.

## Private files

| Contract | Product attachment | Standalone file |
| --- | --- | --- |
| Identity | Numeric `ProductAsset` scoped to a product | Owner-only UUID upload |
| Upload | Multipart POST `seller/products/{product}/assets` | POST `assets/initiate`, PUT raw bytes to the returned URL with returned headers, POST `assets/{uuid}/complete` |
| Access | POST `assets/{id}/access` | GET `assets/{uuid}/access` |
| Management | PATCH or DELETE `seller/products/{product}/assets/{id}` | GET `assets`, GET or DELETE `assets/{uuid}` |

Product delivery checks [ProductAssetPolicy](app/Policies/ProductAssetPolicy.php) at link issuance and signed delivery. Public previews require a visible product. Other viewers need an eligible seller, moderation or buyer grant. Only ready, unblocked content qualifies.

Standalone completion validates synchronously. Repeating completion on a ready upload is safe. Invalid content returns 422. A storage failure can return 503 and allow retry. Deleting a ready file returns 202 while cleanup continues. Keep storage keys private, omit credentials from signed transfers and never log signed URLs. See the [storage guide](README.md) and [asset configuration](config/assets.php) for quotas, disks and expiry.

## Development and verification

1. Install with `composer install`. Configure a local environment from `.env.example`, PostgreSQL, Passport keys and a personal access client, private storage and the database queue. Run `php artisan migrate` against the development database and `php artisan serve`.
2. Run `php artisan queue:work database --timeout=300 --tries=3` and `php artisan schedule:work` separately for cleanup and recovery. Keep the queue retry interval above the worker timeout. See [scheduled commands](routes/console.php).
3. For an API change, inspect `php artisan route:list --path=api`. Update validation, policies, services, resources and the frontend handlers and types affected by the change. Cover success, unauthorized access, foreign records, invalid input and retries where applicable.
4. Run targeted Pest tests, for example `php artisan test --compact tests/Feature/MarketplaceTest.php`. Use `php artisan test --compact` for the wider suite and `vendor/bin/pint --dirty --format agent` after PHP edits. Verify locking with `php vendor/bin/pest --configuration phpunit.pgsql.xml --compact` only against the isolated `asone_marketplace_test` database.

## Future changes

Paid checkout and attaching standalone uploads to products are separate future features. Before enabling payment, define payment confirmation, replay and refund behavior. Before linking UUID files, define ownership and delivery rules, lock the file during attachment and prevent deletion while referenced. Preserve existing numeric links and buyer access through any migration.
