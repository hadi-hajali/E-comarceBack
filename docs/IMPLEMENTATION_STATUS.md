# Implementation checklist

This status reflects the current two-repository implementation. “Verified” means covered by the checks listed in the README or CI; browser-level and real MySQL coverage are kept separate from SQLite feature-test results.

## Implemented and verified

- Laravel 13 API foundation, migrations, MySQL configuration, Sanctum, CORS, and CSRF setup.
- Private administrator session login/logout, password change, rate limiting, and command-only first-admin creation.
- Bilingual product/category/brand/tag data, product variants, images metadata, product search/filtering, and pagination.
- Guest COD checkout using database prices, transaction-scoped stock checks, inventory movements, shipping zones, free-delivery thresholds, and request-key idempotency.
- Protected order status workflow, cancellation stock restoration, order export, print-data endpoint, and actual dashboard aggregates.
- Phone-hash order tracking that does not expose customer contact or address data.
- Return/exchange request intake and basic admin review workflow.
- Store settings with validated colors/fonts, bilingual content, policy pages, delivery zones, homepage sections, local media upload, and in-app new-order notification.
- Automated feature tests for public visibility, checkout totals and stock, duplicate requests, tracking privacy, and admin authorization.
- Tests run on SQLite in-memory; Pint has been run successfully.

## Implemented but not yet verified

- MySQL execution in the local machine environment. The workflow is configured to migrate against MySQL.
- Real browser verification of Sanctum cookie/CSRF behavior across Vite and Laravel ports.
- Public media delivery after running `php artisan storage:link` on a configured local deployment.
- Full manual mobile, keyboard, and screen-reader review.
- Complete storefront/admin end-to-end workflows in a real browser.

## Partially implemented

- Store customization covers name, description, color/font tokens, contact fields, currency code, announcement, and plain-text policy content. Logo/favicon uploads, business hours, social links, configurable navigation/footer links, and rich sanitized page editing remain to be added.
- Homepage sections can be created, activated, and reordered; banner image selection, section-level product/category targeting, and every requested section presentation need further work.
- Filters support search, category, brand, tags, price, sale, availability, size, and color. Variant attribute filtering currently uses JSON text matching; filter facets, subcategory/tag controls, and richer sorting are incomplete.
- Variants store localized names, prices, stock, and attributes. Dedicated stock adjustment screens and full attribute-combination tooling are incomplete.
- Returns/exchanges have a request and review lifecycle. Exchange fulfillment, shipping-label handling, and a complete item-by-item operations workflow are not implemented.
- Localization has English and Arabic dictionaries and RTL/LTR layout support, but several explanatory and admin strings remain English-only.
- Media upload accepts local image files and stores metadata. Image transformations, folders, deduplication, selection dialogs, and reference-safe deletion are incomplete.
- Invoice printing and order CSV export exist. PDF invoices, product export, and richer analytics reports are incomplete.

## Not implemented

- Automated e2e/browser test suite, accessibility audit, or full performance profiling.
- Rich SEO metadata rendering and generated sitemap/robots configuration.
- Advanced bulk operations and full responsive homepage-builder interaction tests.
- Automated email, SMS, or WhatsApp notifications; online payment gateways; coupons; loyalty features; and other explicitly excluded scope.

## Blocked

- No implementation blocker is known. Publishing the branches depends on GitHub write access being available in this environment.
