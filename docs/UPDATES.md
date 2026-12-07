# Cartxis in-app updates

Merchants on existing installs can receive regular Cartxis core updates without `git pull` or `composer update`.

## How it works

1. **Admin → System → Updates** (or `php artisan cartxis:update --check`)
2. Cartxis asks **`https://cartxis.com/api/updates/latest`** (same host family as Theme Directory)
3. If that API is down, it falls back to **GitHub Releases** (`wontonee/cartxis`) and picks `cartxis-*-shared-hosting.zip`
4. **Update now** / `--apply`:
   - Optional file backup via BackupService
   - Maintenance mode (`artisan down`)
   - Download zip, verify optional SHA-256
   - Overlay files while **preserving** `.env`, `storage/`, `extension/`
   - `php artisan migrate --force` (never `migrate:fresh` / `cartxis:install`)
   - `optimize:clear` and `artisan up`

## CLI

```bash
php artisan cartxis:update --check
php artisan cartxis:update --dry-run
php artisan cartxis:update --apply
```

## Environment

| Variable | Purpose |
|----------|---------|
| `CARTXIS_UPDATES_URL` | Override updates API base (default: Theme Directory URL / `https://cartxis.com/api`) |
| `CARTXIS_THEME_API_KEY` | Optional bearer for authenticated update checks |

## cartxis.com API contract

```
GET /api/updates/latest?current=1.0.19
GET /api/updates/{version}
```

Response (`data` wrapper or root object):

```json
{
  "version": "1.0.20",
  "released_at": "2026-12-04T12:00:00Z",
  "channel": "stable",
  "changelog_url": "https://github.com/wontonee/cartxis/releases/tag/1.0.20",
  "download_url": "https://…/cartxis-1.0.20-shared-hosting.zip",
  "sha256": "…",
  "min_php": "8.3",
  "min_cartxis": "1.0.17"
}
```

Until the API is live, GitHub Releases fallback keeps OSS updates working.

## Safety

- Never overwrites `.env`, `storage/`, or commercial `extension/` clones
- Blocks apply when PHP is below `min_php` or the root is not writable
- Blocks apply on customised stores (since 1.0.22): an active extension not shipped with core, a custom theme (active, or installed with Vue pages), PSR-4 entries or providers outside core in `composer.json` / `bootstrap/providers.php`, or extra folders under `packages/Cartxis`. The Updates page and `cartxis:update --check` list each reason with a fix. Such stores should update manually; `cartxis:update --apply --force-unsafe` overrides the block only after typing `overwrite my customizations`
- Logs to `storage/logs/cartxis-update.log`

## Developers (git)

Contributors still upgrade with git + `composer install` + `npm run build` + `migrate`. See [UPGRADE.md](./UPGRADE.md).
