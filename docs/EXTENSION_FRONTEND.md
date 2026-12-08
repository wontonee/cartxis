# Prebuilt extension & theme frontends

Extensions and storefront themes ship their **own compiled frontend**, so the store never needs
`npm run build` to install or update one, and a core update (which replaces `public/build`) no longer
wipes their pages. Each bundle runs on core's single Vue / Inertia / Pinia runtime through a browser
**import map**, so stores (cart, wishlist), composables, and layouts are shared rather than duplicated.

Extensions or themes that don't have their own build still work: their pages are picked up from the
core bundle, as before.

## Build & ship

```bash
# from the Cartxis root (needs node_modules and a built core: npm run build)
npm run build:extension -- cartxis-saleschat     # extension/{code}
npm run build:theme -- my-theme                  # templates/storefront/{category}/{slug}
```

| | Extension | Theme |
|--|-----------|-------|
| Sources compiled | `src/Resources/js/pages/**/*.vue` | `resources/views/**/*.vue`, `blocks/**/*.vue` |
| Output (ship this) | `extension/{code}/build/` | `templates/storefront/{category}/{slug}/build/` |
| Contents | `manifest.json` + `assets/` | `manifest.json` + `assets/` |
| Vite `base` | `/extension/{code}/build/` | `/templates/{slug}/build/` |
| Served from | `public/extension/{code}/build/` | `public/templates/{slug}/build/` |

Commit or zip the `build/` folder with the extension or theme. Install, activate, and update copy it
to the public path. The build scripts also copy it there for local testing.

Options (both scripts):

- `--no-publish`: build only, don't copy to `public/`.
- `--path <dir>`: build an extension or theme folder that isn't in the default location.
- `--out <dir>`: write the build somewhere other than `<dir>/build`.

Rebuild whenever you change the Vue sources. Pages load from the bundle in production. With
`npm run dev`, the core dev server compiles your sources directly so HMR still works.

## Import surface (the Cartxis frontend SDK)

Write imports exactly as you would inside core. The build keeps these **external** and resolves them
at runtime to core's own modules:

**Runtime:** `vue`, `@inertiajs/vue3`, `pinia`, `vue-i18n`, `axios`

**Stores & composables:**
`@/Stores/cartStore`,
`@/composables/useCart`, `useCurrency`, `useWishlist`, `useThemeSettings`, `useStorefrontMenu`,
`useProductsGrid`, `useCategoriesGrid`, `useAppearance`, `useInitials`, `useAdminI18n`

**Helpers:** `@/lib/utils` (`cn`), `@/lib/axios`, `@/plugins/i18n`

**Layouts:** `@/layouts/AdminLayout.vue`, `@/layouts/AppLayout.vue`, `@/layouts/AuthLayout.vue`

**Components:** `@/components/InputError.vue`, `TextLink.vue`, `Heading.vue`, `HeadingSmall.vue`,
`LanguageSwitcher.vue`, `UIEditor/UIBlockRenderer.vue`, and `@/components/ui/{alert, avatar, badge,
breadcrumb, button, card, checkbox, collapsible, dialog, dropdown-menu, input, label, separator, sheet,
skeleton, switch, textarea, tooltip}`

**Default theme pieces** (`@templates/general/cartxis-default/resources/views/...`):
`layouts/ThemeLayout.vue`, `components/ProductCard.vue`, `components/ProductSkeleton.vue`,
`components/QuickViewModal.vue`

**Copied into your bundle (stateless):** `@/actions/**`, `@/routes/**`, `@/wayfinder/**` (Wayfinder
route helpers), and `@/types/**`.

You can also import an SDK module explicitly as `@cartxis/sdk/<path>`, for example
`@cartxis/sdk/composables/useCart`. The single source of truth is `resources/js/sdk/registry.json`.

Third-party packages you import (`lucide-vue-next`, `swiper`, `@vueuse/core`, …) are bundled into your
build and tree-shaken.

### Unsupported

The build fails with a clear message for:

- any other `@/…` core path, or a relative path into `resources/js` / another theme
  (copy the code into your own sources, or ask for it to be added to the SDK)
- `@inertiajs/core` (use `@inertiajs/vue3`), `@admin/…`
- `@vue/runtime-core`, `@vue/runtime-dom` and `@vue/reactivity` are redirected to `vue` automatically

Also not supported:

- **SSR:** bundles are browser-only. With `INERTIA_SSR_ENABLED`, a page that only exists in a bundle
  renders client-side, because Inertia falls back when SSR fails.
- Module-level state that you **bundle** yourself is per bundle. Anything that must be shared with
  core has to come from the SDK.

## CSS

Each bundle gets a generated Tailwind v4 stylesheet (`cartxis-bundle.css`) built from **its own
sources only**:

- Core's theme tokens and custom variants (`dark:`, colors, radius) are used *by reference*, so there's
  no preflight and no duplicated theme layer.
- Utilities that core already ships are moved to `@layer components`. That way they can never override
  core's responsive variants (for example `hidden lg:flex` in the admin sidebar), but they still apply
  if a future core stops shipping them.
- Utilities unique to your bundle stay in `@layer utilities`.
- Component `<style>` blocks are emitted per chunk and loaded with the page. If you use `@apply`
  in a `<style>` block, add `@reference` to core's stylesheet.

The loader adds your bundle's CSS, plus the CSS of any SDK components you import (for example
`ThemeLayout`), before rendering the page.

## How it works (runtime)

1. Core builds every SDK module as its own ESM entry chunk (`vite.config.ts`, `preserveEntrySignatures`).
2. `resources/views/partials/cartxis-importmap.blade.php` renders an import map (`vue` →
   `/build/assets/vue-*.js`, `@cartxis/sdk/composables/useCart` → …) before the app script.
3. `HandleInertiaRequests` shares `cartxisBundles` for active extensions and the active theme that have a
   published `build/manifest.json`:

   ```json
   {
     "extensions": {
       "cartxis-saleschat": {
         "base": "/extension/cartxis-saleschat/build/",
         "manifest": "/extension/cartxis-saleschat/build/manifest.json?v=…",
         "pages": ["SalesChat"]
       }
     },
     "theme": { "slug": "my-theme", "base": "/templates/my-theme/build/", "manifest": "…" }
   }
   ```

   `pages` are the folders under `src/Resources/js/pages/` (`Extensions/SalesChat/...` → `SalesChat`),
   read from the published manifest. To override them, set `"frontend": { "pages_prefix": ["SalesChat"] }`
   in `extension.json`.
4. `app.ts` (`Extensions/*`), `resolveTemplatePage.ts` (`templates/*`) and `UIBlockRenderer`
   (theme blocks) load the page from the bundle's manifest, using keys such as
   `src/Resources/js/pages/SalesChat/Settings.vue`, `resources/views/pages/Home/Index.vue`
   and `blocks/HeroBlock.vue`. If the bundle is missing, lacks the page, or fails to load, they fall
   back to the core bundle.

The bundled default theme `cartxis-default` stays in the core bundle and doesn't need its own build.
