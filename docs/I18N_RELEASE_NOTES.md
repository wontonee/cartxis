# 1.0.31 — Customer login management

Registered storefront and mobile users now get a Customer profile automatically and appear under **Customers → All Customers**. Staff can create a login, set a password, send a reset email, and enable or disable login. Deactivated accounts cannot sign in. Run migrations after update so existing registered users are backfilled.

Upgrade: **Admin → System → Updates**, or `php artisan cartxis:update --apply`. Customised stores: `php artisan cartxis:upgrade`. After deploy, run `php artisan migrate --force` and `php artisan optimize:clear`.

---

# 1.0.30 — Product CSV import

Admins can import products from CSV at **Catalog → Products → Import CSV**. Existing SKUs are updated, new SKUs are created, and brands/categories are resolved or created. Download the template, preview rows, confirm import, and download an error CSV for skipped rows. Limits: 5 MB and 2,000 data rows.

Upgrade: **Admin → System → Updates**, or `php artisan cartxis:update --apply`. Customised stores: `php artisan cartxis:upgrade`. After deploy, run `php artisan optimize:clear`.

---

# 1.0.29 — PHP 8.3 Composer lockfile for Packagist

Packagist published **1.0.28** from the first tag (`4119b36`) and cannot republish that version after the tag moved. This release ships the PHP 8.3-compatible lockfile (Symfony 7.4, Composer `platform.php` 8.3.0) so `composer create-project cartxis/cartxis` and CI install on PHP 8.3.

Upgrade: **Admin → System → Updates**, or `php artisan cartxis:update --apply`. Customised stores: `php artisan cartxis:upgrade`. After deploy, run `php artisan optimize:clear`.

---

# 1.0.28 — Authenticated API rate limiter and Laravel 13.49

Logged-in mobile and API clients no longer receive HTTP 500 on cart, wishlist, orders, profile, and addresses after `php artisan route:cache`. The named `api` limiter is registered in application and API package boot, matching Laravel 13. Framework is patched from 13.39.0 to 13.49.0. Composer resolution stays on PHP 8.3-compatible Symfony 7.4 packages.

Upgrade: **Admin → System → Updates**, or `php artisan cartxis:update --apply`. Customised stores: `php artisan cartxis:upgrade`. After deploy, run `php artisan optimize:clear` (and `php artisan route:cache` if you cache routes).

---

# 1.0.27 — Invoice document templates

Admins can design invoice PDF HTML under **Settings → Documents** with placeholders and store branding. Templates can be reset to the system default. README feature list and roadmap updated for recent releases (purchase rules, sale/campaign APIs, one-click updates, document templates).

Upgrade: **Admin → System → Updates**, or `php artisan cartxis:update --apply`. Customised stores: `php artisan cartxis:upgrade`. Run migrations after update.

---

# 1.0.26 — Product purchase quantity rules

Admins can set min/max purchase quantity, sold-in-multiples increments, and sold-individually on products. Rules are enforced in cart, checkout, storefront quantity pickers, and the API.

Upgrade: **Admin → System → Updates**, or `php artisan cartxis:update --apply`. Customised stores: `php artisan cartxis:upgrade`. Run migrations after update.

---

# 1.0.25 — Product create/edit validation UX

Fixes admin product create and edit forms so validation errors switch to the right tab and focus the invalid field, instead of relying on a generic JS alert. Inventory tracker validation feedback is improved on the same screens.

Upgrade: **Admin → System → Updates**, or `php artisan cartxis:update --apply`. Customised stores: `php artisan cartxis:upgrade`.

---

# 1.0.24 — Storefront sale pricing, campaigns, and brands APIs

Themes can drive announce bars, deal-of-day, on-sale grids, and brand strips from Marketing promotions and product `special_price` without hardcoding sale data.

- Storefront APIs expose sale pricing, active campaigns, and brands for theme blocks
- UI Editor: Brands grid block; Products grid can target on-sale / campaign collections
- See [API_REFERENCE.md](./API_REFERENCE.md) for the storefront endpoints

Upgrade: **Admin → System → Updates**, or `php artisan cartxis:update --apply`. Customised stores: `php artisan cartxis:upgrade`.

---

# 1.0.23 — Prebuilt extension/theme frontends and safer core updates

Core one-click updates now replace **only core paths** (app, config, vendor, `packages/Cartxis` core packages, `public/build`, …). Site paths stay untouched: `.env`, `storage/`, `extension/`, `templates/`, `public/extension/`, `public/templates/`.

- **Safer apply:** `CoreUpdater` overlays the release onto core paths, keeps copies of replaced/removed files under `storage/app/updates/`, and rolls back if migrate / optimize / health fail.
- **Compatibility block is narrower:** an active custom extension or theme only blocks the update when it has Vue pages **without** its own `build/manifest.json`. Extensions/themes that ship a prebuilt frontend can stay active.
- **Build & ship:** `npm run build:extension -- {code}` and `npm run build:theme -- {slug}` publish assets under `public/extension/` / `public/templates/`. See [EXTENSION_FRONTEND.md](./EXTENSION_FRONTEND.md).
- **CLI:** `cartxis:extension:install`, `cartxis:extension:update`, `cartxis:health`.
- Boot crash guard from 1.0.22 is unchanged. Cashfree remains bundled.

Upgrade: **Admin → System → Updates**, or `php artisan cartxis:update --apply`. Customised stores: ensure each active custom extension/theme has a prebuilt build (or deactivate it) before applying.

---

# 1.0.22 — Boot crash guard and safe one-click updates (hotfix)

> **Important for customised stores:** if your store has custom code (a custom theme or extension, extra PSR-4 or providers in `composer.json` or `bootstrap/providers.php`, or edits to core files), do not use one-click update for this release. Update manually and keep your custom code in a theme or extension.

- **Crash guard:** a theme or extension that throws while booting (missing class, syntax error) no longer takes the site down. A broken theme falls back to `cartxis-default` for that request, a broken extension is skipped, and admins see a dismissible red banner naming what failed.
- **One-click update block:** **Admin → System → Updates** and `php artisan cartxis:update --apply` now refuse to update stores with custom extensions, a custom theme, extra PSR-4 entries or providers, or custom folders under `packages/Cartxis`. The Updates page lists each reason and how to fix it. `--force-unsafe` overrides the block only after typing `overwrite my customizations`.
- Inertia SSR is now off by default (`INERTIA_SSR_ENABLED=false`), and the RazorPay PSR-4 path matches the folder casing on case-sensitive file systems.

---

# 1.0.21 — Cashfree payments included

Cashfree Payments (UPI, cards, net banking, wallets, Pay Later) ships free with Cartxis as a bundled payment gateway. Enable it under **Admin → Settings → Payment Methods → Cashfree** and add your App ID and Secret Key (test or live mode). Refunds from the admin order page go to Cashfree.

Upgrade (existing stores): **Admin → System → Updates**, or `php artisan cartxis:update --apply`. Then run `php artisan migrate` if prompted.

---

# 1.0.20 — One-click core updates

Existing stores can update from **Admin → System → Updates** (or `php artisan cartxis:update`) via cartxis.com API with GitHub Releases fallback. Shared-hosting zip overlay preserves `.env`, `storage/`, and `extension/`. See [UPDATES.md](./UPDATES.md).

---

# 1.0.19 — Admin translation UI polish

Improves the admin Translations panel (collapsible section, locale tabs, clearer empty states) used on product/category edit screens so multi-language content editing is easier in the admin UI.

---

# 1.0.18 — Locale catalog on upgrade (patch)

Follow-up to 1.0.17: existing stores that only ran `php artisan migrate` now get ME / Europe / Africa locale rows via migration `2026_11_03_000001_seed_i18n_locale_catalog` (does not reset store default / active flags). `LocaleSeeder` is safe to re-run.

Upgrade:

```bash
php artisan migrate
php artisan cache:clear
```

---

# 1.0.17 — Multi-language support

Cartxis 1.0.17 ships first-class internationalization for storefront, admin, API, and extensions.

## Highlights

- **15+ language packs** covering the Middle East, Europe, and Africa (`en`, `ar`, `fr`, `de`, `es`, `pt`, `tr`, `sw` full; others partial with English fallback)
- **RTL** for Arabic, Hebrew, and Persian (`dir=rtl` on chrome + checkout)
- Storefront and admin **language switcher** (cookie + session `cartxis_locale`)
- **Product & category translations** in admin; storefront resolves by active locale
- Mobile / API: `GET /api/v1/locales`, `Accept-Language`, `X-Locale`, `?locale=`
- **Extension language packs**: ship `resources/locales/{code}.json` under `extensions.{snake_code}.*` — merged by `LocaleService` (see [I18N.md](./I18N.md#extension-language-packs))

## Merchant setup

1. After upgrading, run `php artisan migrate` (seeds the locale catalog if missing)
2. Settings → Locales — activate languages and set the store default
3. Use the header language switcher (or visit `/locale/{code}`)
4. Translate products/categories in the admin Translations panel
5. Translate CMS / UI Editor / menu copy in the language you author them

> **Note:** 1.0.17 shipped the UI packs + `LocaleSeeder` for new installs. Existing
> stores that only pulled files without a catalog migration may still show only
> English until they migrate (patch includes `seed_i18n_locale_catalog`) or run:
> `php artisan db:seed --class=Cartxis\\Core\\Database\\Seeders\\LocaleSeeder`

## Developers / extension authors

```bash
# Extension scaffold includes resources/locales/en.json
php artisan cartxis:extension:make "My Feature"
```

Vue: `t('extensions.my_feature.settings')`  
Filter hook: `add_filter('cartxis.i18n.messages', ...)`.

Full guide: [I18N.md](./I18N.md).

## Shared hosting

Download **`cartxis-1.0.17-shared-hosting.zip`** from GitHub Releases (includes `public/build`). No Node required on the server — locale JSON for core is baked into the Vite build; extension packs load at runtime via PHP.
