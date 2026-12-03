# AllStore

A PHP e-commerce store: storefront, customer accounts, admin panel and a JSON API.
No Composer, no framework — plain PHP 8.3+ with SQLite locally and PostgreSQL/Supabase in production.

## Store

- **Shop** — home, categories, brands, search, deals, flash sale, best sellers, new arrivals, product pages with size/variant options.
- **Customers** — register, sign in, password reset, addresses, orders, tracking, wishlist, reviews, returns, support tickets.
- **Admin** — products, categories, brands, stock, orders, customers, coupons, banners, pages, reviews, delivery charges, settings, activity logs, 2FA.
- **Payments** — cash on delivery is live; bKash/Nagad/card gateways are configured from Admin → Payment settings.

## Run it locally

```bash
cp .env.example .env              # local settings; never commit .env
php database/migrate.php --reset  # creates storage/allstore.sqlite
php database/seed.php             # demo products and content
php -S 0.0.0.0:8080 router.php    # http://localhost:8080
```

Create the first administrator (there is no default password):

```bash
ADMIN_BOOTSTRAP_EMAIL='owner@example.com' \
ADMIN_BOOTSTRAP_PASSWORD='use-a-long-unique-secret' \
ADMIN_BOOTSTRAP_NAME='Store Owner' \
php scripts/bootstrap_admin.php
```

## Tests

```bash
bash tests/run.sh            # lint, static checks, HTTP smoke test
php tests/validate.php
php tests/validate_classes.php
python3 tests/smoke.py       # needs the local server running; wipes test fixtures
```

`tests/smoke.py` writes data — never point it at production.

## Deploy

Push to `main`. Vercel builds the project and reads `.env`-style variables from the project settings.

| Variable | Needed for |
|---|---|
| `APP_ENV`, `APP_URL`, `APP_KEY` | base config (`APP_KEY` must be unique and secret) |
| `DB_DRIVER`, `DATABASE_URL` or `SUPABASE_DB_*` | the database |
| `CLOUDINARY_CLOUD_NAME` / `_API_KEY` / `_API_SECRET` | product image uploads |
| `SMTP_*` | order and password emails |

Run `php scripts/vercel_preflight.php` before deploying.

## Docs

`docs/` — `DEPLOYMENT_GUIDE.md`, `ENVIRONMENT_VARIABLES.md`, `API_DOCUMENTATION.md`, `ADMIN_SETUP.md`, `SECURITY.md`, `ARCHITECTURE.md`, `CLOUDINARY_MEDIA.md`, `FONT_LICENSES.md`.
