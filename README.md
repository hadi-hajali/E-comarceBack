# E-comarceBack — Store API

Laravel 13 REST API for a customizable single-store shop. The storefront is maintained in the separate [E-comarceFront repository](https://github.com/hadi-hajali/E-comarceFront).

## Requirements

- PHP 8.3 or newer with PDO MySQL, PDO SQLite, Fileinfo, OpenSSL, Mbstring, and Ctype extensions
- Composer 2
- MySQL 8.0+ for normal local development
- Node.js is not required by this API repository

## Local setup

1. Create a MySQL database named `ecommerce` and copy `.env.example` to `.env`.
2. Set `DB_DATABASE`, `DB_USERNAME`, and `DB_PASSWORD` in `.env`. Keep `APP_URL=http://localhost:8000`, `FRONTEND_URL=http://localhost:5173`, and `SANCTUM_STATEFUL_DOMAINS=localhost:5173,localhost:8000` on the same `localhost` hostname.
3. Install and initialize the application:

   ```powershell
   composer install
   php artisan key:generate
   php artisan migrate --seed
   php artisan storage:link
   ```

4. Create the first administrator. The command prompts for and confirms a password of at least 12 characters; no default admin is seeded.

   ```powershell
   php artisan store:create-admin admin@example.com "Store Admin"
   ```

5. Start the API:

   ```powershell
   php artisan serve --host=localhost --port=8000
   ```

The API is available under `http://localhost:8000/api/v1`. OpenAPI and the shared contract are in [`docs/openapi.yaml`](docs/openapi.yaml) and [`docs/api.md`](docs/api.md).

## SPA authentication

The administrator uses Laravel Sanctum's first-party cookie session. The frontend first requests `GET /sanctum/csrf-cookie`, then posts to `POST /api/v1/admin/login` with credentials and cookies enabled. Admin endpoints require both `auth:sanctum` and the `admin` middleware. There is no public registration route. Use one hostname consistently; do not mix `localhost` and `127.0.0.1`.

## Main commands

```powershell
php artisan migrate --seed
php artisan route:list --path=api
php artisan test
vendor/bin/pint --test
```

`DatabaseSeeder` installs default store settings only. Catalog demo data is not generated automatically.

## Verification and limits

The feature suite uses SQLite in-memory so it runs without a local database service. A separate GitHub Actions job runs migrations against MySQL. See [`docs/IMPLEMENTATION_STATUS.md`](docs/IMPLEMENTATION_STATUS.md) for verified scope and remaining work. This repository does not deploy itself.
