# Cartxis — Open Source Laravel eCommerce Platform

A modern, extensible eCommerce platform built with **Laravel 13**, **Inertia.js**, **Vue 3.5**, and **TypeScript**. Cartxis provides a complete solution for building online stores with a powerful admin panel, flexible theme system, and modular architecture.

![License](https://img.shields.io/badge/license-MIT-blue.svg)
![PHP](https://img.shields.io/badge/PHP-8.3%2B-777BB4?logo=php)
![Laravel](https://img.shields.io/badge/Laravel-13-FF2D20?logo=laravel)
![Vue.js](https://img.shields.io/badge/Vue.js-3.5-4FC08D?logo=vue.js)
![TypeScript](https://img.shields.io/badge/TypeScript-5.2%2B-3178C6?logo=typescript)
![Tailwind CSS](https://img.shields.io/badge/Tailwind-4.1-38B2AC?logo=tailwind-css)

---

## ✨ Features

### 🛍️ Shop Features
- **Product Management** — Complete product catalog with variants, attributes, and inventory tracking
- **Purchase Quantity Rules** — Min/max quantity, sold-in-multiples increments, and sold-individually enforced on product pages, cart, checkout, and API
- **Sale Pricing & Campaigns** — Special prices, marketing campaigns, and brand strips for themes (deal-of-day, on-sale grids, announce bars)
- **Digital & Downloadable Products** — Sell ebooks, software, and files with secure post-purchase downloads in the customer account
- **Quote / RFQ Products** — Quote-only catalog items with a storefront Request Quote form (no add-to-cart checkout)
- **Shopping Cart** — Real-time cart with session persistence and guest checkout support
- **Multi-Payment Gateway** — Stripe, Razorpay, PayPal, PhonePe, PayUMoney, and Cashfree support
- **Order Management** — Comprehensive order tracking and lifecycle management
- **Customer Accounts** — Registration, authentication, profile, order history, and digital downloads
- **Theme System** — Flexible theme architecture with easy customization
- **Friendly Setup Wizard** — Start with retail, grocery, electronics, fashion, digital downloads, RFQ, or a blank catalog
- **Multi-language & RTL** — Storefront + admin UI packs for Middle East, Europe, and Africa; Arabic/Hebrew/Persian RTL; product & category translations; language switcher; extension authors can ship their own locale JSON ([docs/I18N.md](docs/I18N.md))

### 🎛️ Admin Features
- **Dashboard** — Analytics and key insights at a glance
- **Product Management** — Products, categories, brands, attributes, and variants (including digital and quote types)
- **Product CSV Import** — Bulk create/update products from CSV (Catalog → Products → Import CSV), with template download, preview, and error report
- **Purchase Quantity Rules** — Configure min/max qty, increments, and sold-individually per product
- **Quote Requests Inbox** — Review and update RFQ submissions from Catalog → Quote Requests
- **Order Processing** — Complete order lifecycle with status management
- **Invoice & Document Templates** — Design invoice PDF HTML with placeholders and store branding (Settings → Documents); reset to system default anytime
- **Customer Management** — Profiles, addresses, notes, and storefront login (create account, set password, reset email, enable/disable login)
- **Settings** — Store configuration, locales & currencies, payment methods, shipping rates, and tax rules
- **Admin language** — Same locale packs as the storefront for sidebar, chrome, and Locales settings
- **MCP Server** — Connect Cursor, Claude Code, VS Code, and other AI clients to manage catalog, orders, customers, and safe settings ([docs/MCP.md](docs/MCP.md))
- **AI Agents** — Create and manage custom AI agents for commerce workflows
- **Email Templates** — Customizable transactional email templates
- **CMS & UI Editor** — Visual drag-and-drop page builder with 32+ block types, global regions, reusable saved blocks, brands grid, and sale/campaign product collections
- **One-click Updates** — Apply core releases from Admin → System → Updates (cartxis.com API + GitHub Releases fallback); see [docs/UPDATES.md](docs/UPDATES.md)
- **Reports & Analytics** — Sales, product, and customer dashboards with charts (revenue trends, best sellers, RFM, LTV, geography)
- **Maintenance Mode** — Built-in maintenance banner and system controls

### 🧩 Commercial Extensions
Sold separately and installed under `extension/` (not in the OSS zip). See [extension/README.md](extension/README.md).

| Extension | Code | What it adds |
|-----------|------|----------------|
| **Multi-Vendor Marketplace** | `cartxis-multivendor` | Vendor portal, catalog scoping, commission splits, payouts |
| **Delivery (quick commerce)** | `cartxis-delivery` | Delivery zones, ETA, rider assignment, ops board, customer tracking |

### 💳 Payment Gateways

| Gateway | Status |
|---------|--------|
| Stripe | ✅ Supported |
| Razorpay | ✅ Supported |
| PayPal | ✅ Supported |
| PhonePe | ✅ Supported |
| PayUMoney | ✅ Supported |
| Cashfree | ✅ Supported |

### 📱 Mobile App

The **Cartxis Mobile App** is live and open source! Download it or explore the source:

| Platform | Link |
|----------|------|
| Android (Google Play) | [Download on Google Play](https://play.google.com/store/apps/details?id=com.cartxis.app) |
| Source Code | [github.com/wontonee/cartxis-mobile](https://github.com/wontonee/cartxis-mobile) |

The app is powered by a full **REST API** and supports:
- Authentication and customer accounts
- Product catalog, search, and categories
- Cart, checkout, and order management
- Wishlist and reviews
- Store sync and banners

#### 🗑️ Google Play / App Store — Account Deletion URL

Google Play Store (and Apple App Store) require apps that support account creation to provide a **publicly accessible account deletion page** as part of their Data Safety policy.

Cartxis includes this page out of the box. When submitting your app, use the following URL pattern:

```
https://yourdomain.com/account-deletion
```

**Example:** `https://shop.example.com/account-deletion`

This page:
- Is publicly accessible (no login required)
- Explains step-by-step how users can delete their account from within the app
- Lists what data is permanently deleted (profile, addresses, wishlist, cart, tokens)
- Discloses what is retained (anonymized order records for accounting, 7-year minimum)
- Provides an email contact (`dev@wontonee.com`) for users who cannot log in

In the **Google Play Console → App content → Data safety**, paste this URL in the **"Delete account URL"** field.

### 🔧 Technical Features
- **Modular Architecture** — Package-based structure for easy extension
- **MySQL 8.0+** — Optimised relational database layer
- **Modern Frontend** — Vue 3 with TypeScript and Tailwind CSS
- **Inertia.js** — SPA-like experience without API complexity
- **Two-Factor Authentication** — Enhanced security with 2FA
- **Email Verification** — Built-in email verification workflow
- **Fortify Integration** — Laravel Fortify for authentication
- **Internationalization** — `vue-i18n` catalogs, Inertia locale share, API `Accept-Language` / `X-Locale`, and extension language packs
- **One-click core updates** — Admin → System → Updates (cartxis.com API + GitHub Releases fallback); see [docs/UPDATES.md](docs/UPDATES.md)

---

## 📋 Requirements

| Requirement | Version |
|-------------|---------|
| PHP | 8.3 or higher |
| Composer | 2.x |
| MySQL | 8.0 or higher |
| Node.js | 18.x or higher *(developer / source installs only)* |
| NPM | 9.x or higher *(developer / source installs only)* |

**Required PHP extensions:** OpenSSL, PDO, Mbstring, Tokenizer, XML, Ctype, JSON, BCMath

**Shared hosting:** Node.js is **not** required when you use the Shared Hosting release zip (includes `public/build`). See **[docs/SHARED_HOSTING.md](docs/SHARED_HOSTING.md)**.

---

## 🚀 Quick Install — Shared Hosting (no Node)

Best for cPanel, Plesk, AlwaysData, and similar hosts:

1. Download **`cartxis-{version}-shared-hosting.zip`** from [GitHub Releases](https://github.com/cartxis/cartxis/releases).
2. Upload, extract, and set the document root to **`public/`**.
3. Copy `.env.example` → `.env`, set `APP_URL` and database credentials.
4. Run `php artisan key:generate` then `php artisan cartxis:install` (SSH), or follow [docs/SHARED_HOSTING.md](docs/SHARED_HOSTING.md).
5. Open `/setup` in the browser to finish the storefront wizard.

---

## 🚀 Quick Install via Composer

The fastest way to get Cartxis running on a machine with Composer **and** Node:

```bash
composer create-project cartxis/cartxis my-store
cd my-store
php artisan cartxis:install
```

The interactive installer will guide you through:
- Database configuration (with live connection test)
- **Theme directory API key** registration (for Browse Themes / one-click installs)
- Admin account creation (name, email, and password)
- Migrations and seeders
- Building frontend assets automatically (or using pre-built assets from a Shared Hosting package)

Once complete, the installer displays your admin panel URL, email, and password.

### Theme directory (Browse Themes)

During install, Cartxis registers a free API key with the official theme catalog at `https://cartxis.com/api`. This enables **Admin → Appearance → Browse Themes** for one-click theme installs.

If registration fails during install (offline server, firewall, etc.):

```bash
# Ensure .env uses the non-www URL
CARTXIS_THEME_DIRECTORY_URL=https://cartxis.com/api

php artisan theme:directory:register
```

See **[docs/THEMES.md](docs/THEMES.md)** for installing themes, customization, and troubleshooting.

> **If you see “Frontend assets are missing” or blank pages after setup**, you need production Vite assets. Prefer the [Shared Hosting zip](docs/SHARED_HOSTING.md), or run:
> ```bash
> npm run build
> php artisan optimize:clear
> ```

---

## 🛠️ Installation (Development / Git Clone)

Use this method if you are contributing to or developing on Cartxis.

### 1. Clone the Repository

```bash
git clone https://github.com/cartxis/cartxis.git
cd cartxis
```

### 2. Install Dependencies

```bash
composer install
npm install
```

### 3. Environment Setup

```bash
cp .env.example .env
php artisan key:generate
```

### 4. Database Setup

Create a MySQL database:
```sql
CREATE DATABASE cartxis CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
```

Update your `.env` file:
```env
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=cartxis
DB_USERNAME=your_username
DB_PASSWORD=your_password
```

### 5. Run the Installer

```bash
php artisan cartxis:install
```

Or manually run migrations and seed:
```bash
php artisan migrate --seed
```

> **Note:** When seeding manually, provide admin credentials via environment variables:
> ```bash
> CARTXIS_ADMIN_NAME="Admin" \
> CARTXIS_ADMIN_EMAIL="you@example.com" \
> CARTXIS_ADMIN_PASSWORD="yourpassword" \
> php artisan db:seed
> ```

### 6. Build Frontend Assets

Development (watch mode):
```bash
npm run dev
```

Production build:
```bash
npm run build
```

### 7. Start the Server

```bash
php artisan serve
```

Visit `http://localhost:8000` for the storefront and `http://localhost:8000/admin/login` for the admin panel.

---

## ⚙️ Configuration

### Email Configuration

Email (SMTP) settings are configured directly in the **Admin Panel** — no `.env` changes required.

1. Log in to **Admin → Settings → Email Settings**
2. Enter your SMTP host, port, username, password, and encryption type
3. Set your "From" name and address
4. Send a test email to verify the configuration

### Payment Gateway Setup

All payment gateway credentials are configured directly in the **Admin Panel** — no `.env` changes required.

1. Log in to **Admin → Settings → Payment Methods**
2. Select the gateway you want to enable (Stripe, Razorpay, PayPal, PhonePe, PayUMoney, or Cashfree)
3. Enter your API keys and credentials in the provided fields
4. Toggle the gateway to **Active**

Your credentials are stored securely in the database and managed entirely through the admin interface.

### Store Settings

Configure your store through the admin panel:
1. **Settings → Store Configuration** — name, currency, timezone
2. **Settings → Payment Methods** — enable/disable gateways
3. **Settings → Shipping** — shipping rates and zones
4. **Settings → Tax Rules** — tax configuration

---

## 📦 Package Structure

```
packages/Cartxis/
├── Admin/          # Admin panel — controllers, views, assets
├── Cart/           # Shopping cart management
├── CMS/            # Content pages and blocks
├── Core/           # Core utilities, installer command, service providers
├── UIEditor/       # Visual drag-and-drop page builder
├── Customer/       # Customer profiles and authentication
├── Marketing/      # Promotions, coupons, and tools
├── Cashfree/       # Cashfree payment integration
├── PayPal/         # PayPal payment integration
├── PayUMoney/      # PayUMoney payment integration
├── PhonePe/        # PhonePe payment integration (SDK bundled)
├── Product/        # Product catalog, variants, attributes
├── Razorpay/       # Razorpay payment integration
├── Reports/        # Sales, inventory, and customer reports
├── Sales/          # Orders and sales management
├── Settings/       # System and store settings
├── Setup/          # First-run setup wizard
├── Shop/           # Frontend storefront
├── Stripe/         # Stripe payment integration
└── System/         # System health and utilities
```

---

## 🖌️ Visual Page Builder (UI Editor)

Cartxis ships with a powerful visual drag-and-drop page builder that lets you design storefront pages and reusable regions without writing code.

### Pages

Manage CMS pages and your store's homepage through a full visual editing workflow:

- **Create** — Start from a blank canvas or insert saved block templates
- **Edit** — Drag and drop sections, columns, and blocks to build layouts
- **Draft / Publish** — Changes stay in draft until explicitly published; auto-saves every 3 seconds
- **Unpublish** — Revert any page to draft, removing it from the live storefront instantly
- **Live Preview** — Preview pages at Desktop (full width), Tablet (768 px), and Mobile (390 px) breakpoints inside a real theme iframe

### Layout Hierarchy

Layouts are a three-level tree stored as JSON:

```
Page → Sections → Columns → Blocks
```

- **Sections** — Full-width rows with configurable background colour, padding, and full-width toggle
- **Columns** — Responsive 12-column grid; presets: 1, 2, 3, 4 columns · 2/3+1/3 · 1/3+2/3
- **Blocks** — Content units dropped into columns; each block type has its own settings panel

### 32 Built-in Block Types

| Category | Block Types |
|----------|-------------|
| Layout | `spacer`, `divider` |
| Text & Content | `heading`, `text`, `image`, `button`, `video`, `form`, `table`, `card`, `html`, `code`, `accordion`, `tabs`, `icon_box`, `counter`, `social_links`, `author_card`, `share_buttons` |
| Commerce | `hero`, `slider`, `products_grid`, `categories_grid`, `newsletter`, `pricing`, `testimonials` |
| Blog | `post_featured`, `post_list`, `post_carousel`, `blog_posts_grid` |
| Regions | `global_region` |

### Global Regions

Create reusable layout areas (header, footer, sidebar, banner, section) that are embedded into any page via the `global_region` block. Updating a global region propagates instantly to every page that references it.

**Default seeded regions:** Main Header and Main Footer.

### Saved (Reusable) Blocks

Save any section or individual block as a reusable template. Saved blocks appear in the block palette under the **Saved** tab and can be inserted into any page — ideal for promotional banners, CTA strips, or complex product grids you want to maintain consistently.

### Theme Integration

The `UIBlockRenderer` Vue component is shared across all themes. When a published layout exists for a page, it is rendered visually via the block renderer; if no published layout exists the platform falls back gracefully to raw HTML, preserving backward compatibility.

---

## 🎨 Themes & Template Zone

Storefront themes are **templates** under `templates/storefront/{category}/{slug}/`. The default **cartxis-default** theme is bundled; additional themes (e.g. Dmart Electronics) install from the remote catalog.

### Browse & install themes

1. **Admin → Appearance → Browse Themes**
2. Choose a category, click **Install** (optionally **Activate**)
3. Cartxis publishes assets, clears caches, and rebuilds frontend bundles automatically

### Customize the active theme

- **Admin → Appearance** — colors, typography, layout (sidebar, header), features
- **Admin → UI Editor** — block-based homepage (non-native themes)
- **Appearance → Features** — native homepage sections (themes with built-in homepages)

### Common commands

```bash
php artisan theme:list
php artisan template:install dmart-electronics --activate
php artisan theme:discover
php artisan theme:directory:register
php artisan optimize:clear && npm run build   # manual recovery
```

### Theme troubleshooting

| Issue | Quick fix |
|-------|-----------|
| Broken CSS / missing sidebar after theme change | Hard-refresh browser; re-activate theme in admin or run `optimize:clear` + `npm run build` |
| “Template page not found” | `npm run build` (theme pages are bundled at build time) |
| Theme directory key failed on install | Set `CARTXIS_THEME_DIRECTORY_URL=https://cartxis.com/api` (no `www`), run `theme:directory:register` |
| Remote install broke `npm run build` | `php artisan theme:discover` (removes macOS ZIP junk), then `npm run build` |

**Full guide:** [docs/THEMES.md](docs/THEMES.md) · **API reference:** [docs/THEME_DIRECTORY_API.md](docs/THEME_DIRECTORY_API.md)

---

## 🎨 Theme Development

Storefront templates live under `templates/storefront/{category}/{slug}/`. The default template is `templates/storefront/general/cartxis-default/`.

### Creating a Custom Template

```bash
cp -r templates/storefront/general/cartxis-default templates/storefront/general/your-theme-name
```

Update `config/theme.php` (or activate via Admin → Appearance):

```php
'default' => 'your-theme-name',
```

Customise:
- **Pages**: `templates/storefront/general/your-theme-name/resources/views/pages/`
- **Components**: `templates/storefront/general/your-theme-name/resources/views/components/`
- **Layouts**: `templates/storefront/general/your-theme-name/resources/views/layouts/`
- **Demo data**: `templates/storefront/general/your-theme-name/data/theme-data.json`

Discover and register templates:

```bash
php artisan theme:discover
php artisan theme:import-data cartxis-default
npm run build    # required after adding/changing theme Vue pages
```

After installing or activating any theme in admin, Cartxis runs discover, `optimize:clear`, and `npm run build` automatically when `CARTXIS_THEME_REBUILD_ASSETS=true` (default).

---

## 🤖 MCP (Model Context Protocol)

Cartxis includes a built-in **remote MCP server** so AI tools can manage your store over HTTP.

| | |
|--|--|
| **Endpoint** | `POST /mcp` (Bearer token) |
| **Admin UI** | Settings → **MCP** |
| **Clients** | Cursor, Claude Code, VS Code Copilot, ChatGPT connectors, and other MCP clients |

Typical capabilities: list/create/update products and pages, list/update orders, search customers, and update safe store settings.

1. Open **Admin → Settings → MCP**
2. Enable MCP and create a token (copy it once)
3. Point your client at `https://your-store.test/mcp` with `Authorization: Bearer <token>`

Full setup, Cursor HTTPS tips, and tool list: **[docs/MCP.md](docs/MCP.md)**

---

## 🧪 Running Tests

```bash
# Run all tests
./vendor/bin/pest

# Feature tests only
./vendor/bin/pest tests/Feature

# With coverage
./vendor/bin/pest --coverage
```

---

## 🚢 Deployment

### Production Checklist

1. Set `APP_ENV=production` and `APP_DEBUG=false` in `.env`
2. `composer install --optimize-autoloader --no-dev`
3. `npm ci && npm run build`
4. `php artisan migrate --force`
5. `php artisan theme:discover`
6. `php artisan config:cache`
7. `php artisan route:cache`
8. `php artisan view:cache`
9. Set file permissions:
   ```bash
   chmod -R 755 storage bootstrap/cache
   chown -R www-data:www-data storage bootstrap/cache
   ```
10. Configure your web server (Nginx/Apache) with document root pointing to `public/`
11. Set up an SSL certificate
12. Configure queue workers and the task scheduler

> **After installing or activating a theme on production**, run `php artisan optimize:clear` and `npm run build` — or activate the theme from admin (triggers this automatically). See [docs/THEMES.md](docs/THEMES.md).

### Queue Workers

```bash
php artisan queue:work
```

Use **Supervisor** in production to keep queue workers running.

### Scheduler

Add to crontab:
```bash
* * * * * cd /path-to-cartxis && php artisan schedule:run >> /dev/null 2>&1
```

---

## 🛠️ Developer Notes

### Code Style

- **PHP**: PSR-12 standard — `./vendor/bin/phpcs`
- **TypeScript/JavaScript**: ESLint — `npm run lint`

### Clearing Caches

```bash
php artisan optimize:clear
```

### Creating an Extension

See [EXTENSION-DEVELOPMENT-GUIDE.md](specificationandtask/EXTENSION-DEVELOPMENT-GUIDE.md) for the full guide on building Cartxis extension packages.

---

## 🤝 Contributing

Contributions are welcome!

1. Fork the repository
2. Create a feature branch: `git checkout -b feature/amazing-feature`
3. Commit your changes: `git commit -m 'Add amazing feature'`
4. Push: `git push origin feature/amazing-feature`
5. Open a Pull Request

Please follow PSR-12 for PHP, write tests for new features, and update documentation as needed.

---

## 📞 Support

| Channel | Link |
|---------|------|
| Website | [https://www.cartxis.com](https://www.cartxis.com) |
| Email | [dev@wontonee.com](mailto:dev@wontonee.com) |
| Issues | [GitHub Issues](https://github.com/cartxis/cartxis/issues) |
| Discussions | [GitHub Discussions](https://github.com/cartxis/cartxis/discussions) |

### Documentation

| Guide | Description |
|-------|-------------|
| [docs/THEMES.md](docs/THEMES.md) | Install, activate, customize & troubleshoot themes |
| [docs/THEME_DIRECTORY_API.md](docs/THEME_DIRECTORY_API.md) | Remote theme catalog API & env vars |
| [docs/USER_GUIDE.md](docs/USER_GUIDE.md) | Full admin user manual |
| [docs/I18N.md](docs/I18N.md) | Multi-language, RTL, and extension locale packs |
| [docs/UPDATES.md](docs/UPDATES.md) | One-click core updates for existing stores |
| [docs/QUICK_REFERENCE.md](docs/QUICK_REFERENCE.md) | Developer commands & architecture |
| [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md) | Package map & data flows |
| [docs/UPGRADE.md](docs/UPGRADE.md) | Version upgrades |

For billing, licensing, or partnership enquiries, contact us at **dev@wontonee.com**.

---

## 🗺️ Roadmap

### ✅ Completed
- [x] Product management (variants, attributes, inventory)
- [x] Product CSV import (bulk create/update by SKU)
- [x] Purchase quantity rules (min/max, increments, sold individually)
- [x] Sale pricing, campaigns, and brands APIs for storefront themes
- [x] Shopping cart with guest checkout
- [x] Order management — invoices, shipments, credit memos, transactions
- [x] Invoice PDF document templates (editable HTML + store branding)
- [x] Customer accounts, profiles, and admin login management
- [x] Wishlist
- [x] Reviews
- [x] Newsletter
- [x] Multi-payment gateway (Stripe, Razorpay, PayPal, PhonePe, PayUMoney, Cashfree)
- [x] CMS — pages, content blocks, and visual page builder (UI Editor with 32+ block types, global regions, saved blocks, live preview)
- [x] Media management
- [x] Email templates (customizable transactional emails)
- [x] Reports & advanced analytics dashboard — sales, product, and customer charts
- [x] Flexible theme system
- [x] Maintenance mode
- [x] One-click core updates (Admin → System → Updates)
- [x] Extensions system
- [x] Multi-vendor marketplace (commercial extension: `cartxis-multivendor`)
- [x] Delivery / quick-commerce shipping (commercial extension: `cartxis-delivery`)
- [x] Backup and cache management
- [x] Tax management (classes, rates, rules, zones)
- [x] Shipping methods and delivery settings
- [x] Shiprocket integration
- [x] AI settings and product AI
- [x] Demo data (Electronics, Fashion, Kirana, Retail)
- [x] Data migration (WooCommerce, Bagisto)
- [x] REST API for mobile app
- [x] Mobile app — Android ([Google Play](https://play.google.com/store/apps/details?id=com.cartxis.app)) · [Open source](https://github.com/wontonee/cartxis-mobile)
- [x] Interactive CLI installer (`php artisan cartxis:install`)
- [x] Composer create-project support
- [x] Multi-language support (i18n) — storefront + admin, ME / Europe / Africa packs, RTL, product translations, extension locale packs — [docs/I18N.md](docs/I18N.md)
- [x] Two-factor authentication (2FA)

### 🔜 Upcoming
- [ ] iOS mobile app
- [ ] Subscription products
- [ ] Advanced SEO tools
- [ ] Integration marketplace

---

## 📝 License

Cartxis is open-source software licensed under the [MIT License](LICENSE).

---

Made with ❤️ by the [Wontonee Team](https://www.cartxis.com)
