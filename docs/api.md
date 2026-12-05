# API contract

Base URL: `http://localhost:8000/api/v1`. JSON errors use Laravel's standard validation envelope (`message` plus an `errors` object). Catalog and order amounts are expressed in the store's configured currency. The server calculates all order prices and delivery charges.

## Public storefront

| Method | Path | Purpose |
| --- | --- | --- |
| GET | `/store` | Store settings, categories, brands, delivery zones, homepage sections |
| GET | `/home` | Active homepage sections, products, brands, and categories |
| GET | `/categories` | Active parent categories and children |
| GET | `/products` | Search, category, brand, tag, price, size, color, sale, stock, sort, and pagination filters |
| GET | `/products/{slug}` | Product, media references, tags, and available options |
| GET | `/pages/{slug}` | A configured bilingual policy or information page |
| GET | `/shipping-zones` | Active delivery areas and rates |
| POST | `/orders` | Guest checkout; COD only |
| POST | `/orders/track` | Track using order reference plus the checkout phone number |
| POST | `/returns` | Submit a return or exchange request after delivery |

Checkout accepts a `request_key` for idempotency, customer and delivery details, a `shipping_zone_id`, and product/variant IDs with quantities. The order service reads current prices, applies the configured shipping threshold, locks inventory rows, persists order snapshots, and decrements stock in one transaction. Duplicate request keys return the original order.

Order tracking deliberately returns only the order reference, status, payment method, total, date, and item snapshots. It does not return the address, phone, or email.

## Administrator session

| Method | Path | Purpose |
| --- | --- | --- |
| GET | `/sanctum/csrf-cookie` | Obtain the CSRF cookie (Laravel route, outside the `/api/v1` prefix) |
| POST | `/admin/login` | Start rate-limited administrator session |
| GET | `/admin/me` | Current administrator |
| POST | `/admin/logout` | End and invalidate session |
| PUT | `/admin/password` | Change the password after current-password verification |

All remaining `/admin/*` paths require the Sanctum session and admin middleware.

## Administrator resources

| Resource | Methods and paths |
| --- | --- |
| Dashboard | `GET /admin/dashboard` |
| Products | `GET, POST /admin/products`; `PUT, DELETE /admin/products/{product}`; `POST, DELETE /admin/products/{product}/variants` |
| Categories | `GET, POST /admin/categories`; `PUT, DELETE /admin/categories/{category}` |
| Brands and tags | `GET, POST /admin/brands`, `PUT, DELETE /admin/brands/{brand}`; corresponding `/admin/tags` paths |
| Orders | `GET /admin/orders`; `PUT /admin/orders/{order}/status`; `GET /admin/orders/{order}/invoice`; `GET /admin/orders-export` |
| Returns | `GET /admin/returns`; `PUT /admin/returns/{returnRequest}` |
| Settings | `GET, PUT /admin/settings` |
| Homepage | `GET, POST /admin/homepage-sections`; `PUT /admin/homepage-sections/reorder`; `PUT, DELETE /admin/homepage-sections/{section}` |
| Delivery | `GET, POST /admin/shipping-zones`; `PUT, DELETE /admin/shipping-zones/{zone}` |
| Media | `GET, POST /admin/media`; `DELETE /admin/media/{media}` |
| Notifications | `GET /admin/notifications`; `PUT /admin/notifications/{notification}/read` |

The invoice endpoint returns protected order data for printing by the admin UI. The export endpoint returns CSV and is also admin-only.
