# Cartxis updates

Cartxis updates the way WordPress does: **core** and **each extension** update on their own.

| What | How it updates | Where |
|------|----------------|-------|
| Cartxis core | Replaces the core folders from the release zip | Admin → System → Updates, or `php artisan cartxis:update --apply` |
| An extension | Replaces `extension/{code}/` with its new release | Admin → System → Updates → Extension updates, or `php artisan cartxis:extension:update {code}` |
| A storefront theme | Not automatic yet: install the new theme zip from Appearance (themes will follow the extension pattern) | Admin → Appearance |

No Composer, Node or git is needed on the server for any of these.

## Where code must live

A core update replaces core-owned files wholesale, so site code must never live in them.

| Code | Put it in | Never in |
|------|-----------|----------|
| Extension PHP classes | `extension/{code}/src` + `autoload.psr-4` in `extension/{code}/composer.json` (or an `autoload` key in `extension.json`) | root `composer.json` |
| Extension service provider | `"provider"` in `extension.json` | `bootstrap/providers.php` |
| Extension Vue pages | Prebuilt into `extension/{code}/build/` (see [EXTENSION_FRONTEND.md](./EXTENSION_FRONTEND.md)) | the core `public/build` bundle |
| Theme PHP classes | `templates/storefront/{category}/{slug}/src` + `autoload.psr-4` in `theme.json` (or the theme's `composer.json`) | root `composer.json` |
| Theme hooks / providers | the theme's `hooks.php` | `bootstrap/providers.php` |
| Theme Vue pages (non-default themes) | Prebuilt into the theme's `build/` | the core `public/build` bundle |
| A custom package | an extension under `extension/` | `packages/Cartxis/` |

At boot Cartxis registers each active extension's and the active theme's PSR-4 namespaces with Composer's class loader (`Cartxis\Core\Support\RuntimeAutoloader`), before extension providers and theme `hooks.php` load. `provider_file` in `extension.json` still works as a fallback.

```json
// extension/acme-enquiry/extension.json
{
  "code": "acme-enquiry",
  "name": "Enquiry",
  "version": "1.2.0",
  "provider": "Acme\\Enquiry\\Providers\\EnquiryServiceProvider",
  "autoload": { "psr-4": { "Acme\\Enquiry\\": "src/" } },
  "requires": { "cartxis": "^1.0" },
  "update_url": "https://example.com/acme-enquiry/latest.json"
}
```

```json
// templates/storefront/general/acme/theme.json
{
  "slug": "acme",
  "autoload": { "psr-4": { "Theme\\Acme\\": "src/" } }
}
```

## Prebuilt frontend (build contract)

| | Source (shipped in the zip) | Published to | Served from |
|--|------|------|------|
| Extension | `extension/{code}/build/manifest.json` + assets | `public/extension/{code}/build/` | `/extension/{code}/build/` |
| Theme | `templates/storefront/{category}/{slug}/build/manifest.json` + assets | `public/templates/{slug}/build/` | `/templates/{slug}/build/` |

Publishing copies the whole `build/` folder (replacing the previous copy):

- extensions — on install, activate, update and `cartxis:extensions:sync`; removed on uninstall (other files in `public/extension/{code}/` are left alone);
- themes — on theme discovery, activation and install.

`cartxis-default` stays compiled into the core bundle and needs no build of its own. `ExtensionService::hasOwnBuild($code)` and `ThemeService::hasOwnBuild($theme)` report whether a build is shipped.

## Core updates

1. **Admin → System → Updates** (or `php artisan cartxis:update --check`)
2. Cartxis asks **`https://cartxis.com/api/updates/latest`**; if that is down it falls back to **GitHub Releases** (`wontonee/cartxis`) and picks `cartxis-*-shared-hosting.zip`
3. **Update core** / `--apply`:
   - database backup via BackupService (`--skip-backup` skips it)
   - download the zip and verify the optional SHA-256
   - maintenance mode
   - replace **only** the core paths (`cartxis.updates.core_paths`):
     `app`, `bootstrap/app.php`, `bootstrap/providers.php`, `config`, `database`, `lang`, the core `packages/Cartxis/*` packages (`core_packages`), `public/build`, `public/index.php`, `resources`, `routes`, `vendor`, `artisan`, `composer.json`, `composer.lock`, `package.json`, `package-lock.json`
   - inside those paths, files the release no longer ships are deleted (SQLite databases under `database/` are kept, see `core_path_keep`)
   - every file that is overwritten or deleted is first copied to `storage/app/updates/backup-{timestamp}/files/` (with `update.json` listing replaced / removed / added files)
   - the bundled default theme is copied only if the site does not have it
   - the PHP files in `bootstrap/cache/` are removed so the package manifest is rebuilt for the new `vendor/`
   - `php artisan migrate --force`, `php artisan optimize:clear` and `php artisan cartxis:health`, each in a fresh process
   - if any of these fail, every file is restored from the backup folder and the site is brought back up; **migrations that already ran are not rolled back** (restore the database backup if needed)
4. The Updates page and the log list the core files that differed from the release and were replaced (`vendor/` and `public/build/` are left out of the list). Copies are in the backup folder.

Never touched by a core update: `.env`, `storage/`, `extension/`, `templates/`, `public/extension/`, `public/templates/`, `public/storage`, the non-PHP files in `bootstrap/cache/`, and `packages/Cartxis/*` folders that are not core packages.

### When a core update is blocked

The update is refused only when it would break the site:

| Reason | Fix |
|--------|-----|
| An active extension has Vue pages but no `build/manifest.json` | Install a release of the extension that ships `build/`, or deactivate it |
| The active non-default theme has Vue pages but no `build/manifest.json` | Install a theme release that ships `build/`, or switch to `cartxis-default` |
| Root `composer.json` has PSR-4 entries outside `App\`, `Database\` and the core packages | Move the code into an extension or theme with its own autoload, then remove the entries |
| `bootstrap/providers.php` lists providers outside `core_providers` | Register them from an extension (`provider`) or a theme's `hooks.php` |
| Folders under `packages/Cartxis/` that are not core packages | Move them into `extension/{code}/` (or a theme) |

The Updates page and `cartxis:update --check` show each reason, the affected items and the fix. The admin UI offers no bypass; `cartxis:update --force-unsafe` applies anyway after a typed confirmation. The core reference lists (`core_packages`, `core_providers`) live in `packages/Cartxis/System/src/Config/updates.php` and must be updated with each release.

## Extension updates and installs

Sources, tried in this order for an installed extension:

1. `update_url` in its `extension.json` — `GET` returns (`data` wrapper optional):
   ```json
   { "version": "1.3.0", "download_url": "https://…/acme-enquiry-1.3.0.zip", "sha256": "…", "min_cartxis": "1.0.20", "changelog_url": "https://…" }
   ```
2. The catalog — `GET {CARTXIS_UPDATES_URL}/extensions` (default `https://cartxis.com/api/extensions`) or `CARTXIS_EXTENSIONS_CATALOG_URL`. A list (`data` wrapper optional) of:
   ```json
   { "code": "acme-enquiry", "name": "Enquiry", "description": "…", "version": "1.3.0", "download_url": "https://…", "sha256": "…", "min_cartxis": "1.0.20", "commercial": false, "homepage": "https://…", "changelog_url": "https://…" }
   ```

When neither answers (the cartxis.com catalog is not live yet), the page shows a notice, extensions show "No update source", and installing from a zip still works. Results are cached (`CARTXIS_EXTENSIONS_CACHE_MINUTES`, default 360; failures for 10 minutes); **Check extensions** refreshes them.

**Commercial extensions:** the license key is stored per extension (encrypted, in settings owned by the extension) and sent as `Authorization: Bearer {key}` to its `update_url` and download URL. Uninstalling the extension deletes the key.

**Install** (catalog entry, URL or uploaded zip):

1. the zip must hold `extension.json` at its root or in a single top folder, with `code`, `name`, `version`; paths with `..` are rejected
2. a catalog install must contain the catalog's `code`
3. `requires.cartxis` (Composer-style constraint) and `min_cartxis` must match the installed core
4. the package moves to `extension/{code}/` (refused if that folder exists — use update)
5. `ExtensionService::install`, the extension's migrations (`Database/Migrations`, `database/migrations` or `src/Database/Migrations`, via `migrate --path` in a fresh process) and build publishing run
6. the extension stays inactive, unless "Install & activate" is chosen; activation runs `cartxis:health` and deactivates again if it fails

**Update:**

1. compare versions with `version_compare`; refuse when `min_cartxis` is newer than core
2. download and verify `sha256`
3. move the current folder to `storage/app/extensions/backups/{code}-{version}-{timestamp}/`, move the new one into `extension/{code}/`
4. update the extension record, republish the build, run its migrations, `optimize:clear` and `cartxis:health` in fresh processes
5. on failure the previous folder, record and build are restored (migrations that ran are not rolled back). Core is never touched.

## CLI

```bash
php artisan cartxis:update --check
php artisan cartxis:update --dry-run
php artisan cartxis:update --apply

php artisan cartxis:extension:update --check          # list installed extensions and available updates
php artisan cartxis:extension:update                  # update every extension that has an update
php artisan cartxis:extension:update acme-enquiry --license=KEY
php artisan cartxis:extension:install acme-enquiry --activate   # from the catalog
php artisan cartxis:extension:install https://example.com/acme-enquiry-1.3.0.zip
php artisan cartxis:extension:install /path/to/acme-enquiry.zip

php artisan cartxis:health
```

## Environment

| Variable | Purpose |
|----------|---------|
| `CARTXIS_UPDATES_URL` | Override updates API base (default: Theme Directory URL / `https://cartxis.com/api`) |
| `CARTXIS_THEME_API_KEY` | Optional bearer for authenticated update checks and the catalog |
| `CARTXIS_EXTENSIONS_CATALOG_URL` | Extension catalog URL (default `{CARTXIS_UPDATES_URL}/extensions`) |
| `CARTXIS_EXTENSIONS_CACHE_MINUTES` | Catalog / `update_url` cache lifetime (default 360) |
| `CARTXIS_PHP_BIN` | PHP binary for the fresh `artisan` processes (default: the running PHP CLI) |
| `CARTXIS_UPDATE_PROCESS_TIMEOUT` | Timeout in seconds per fresh `artisan` process (default 600) |

## cartxis.com API contract (core)

```
GET /api/updates/latest?current=1.0.19
GET /api/updates/{version}
```

Response (`data` wrapper or root object):

```json
{
  "version": "1.0.24",
  "released_at": "2026-12-04T12:00:00Z",
  "channel": "stable",
  "changelog_url": "https://github.com/wontonee/cartxis/releases/tag/1.0.24",
  "download_url": "https://…/cartxis-1.0.24-shared-hosting.zip",
  "sha256": "…",
  "min_php": "8.3",
  "min_cartxis": "1.0.17"
}
```

The release zip must be the shared-hosting package (it must contain `vendor/autoload.php` and `public/build/manifest.json`); source archives are refused.

## Other safety rules

- Never overwrites `.env`, `storage/`, commercial `extension/` clones, `templates/`, `public/extension/`, or `public/templates/`
- Blocks apply when PHP is below `min_php`, ZipArchive is missing, the root or `storage/` is not writable, or less than 100 MB is free
- Blocks apply on customised stores when site code lives in core-owned paths, or an active extension/theme has Vue pages without its own prebuilt frontend, or `composer.json` / `bootstrap/providers.php` / `packages/Cartxis` diverge from the core lists. The Updates page and `cartxis:update --check` list each reason with a fix. `cartxis:update --apply --force-unsafe` overrides the block only after typing `overwrite my customizations`
- Logs to `storage/logs/cartxis-update.log`

## Developers (git)

Contributors still upgrade with git + `composer install` + `npm run build` + `migrate`. See [UPGRADE.md](./UPGRADE.md).
