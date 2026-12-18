import { nextTick } from 'vue'

/**
 * Maps a validation error key (or prefix) to a form tab id.
 * Use `_sidebar` for always-visible sidebar fields (no tab switch).
 */
export type FormFieldTabMap = Record<string, string>

export function resolveFieldTab(
    field: string,
    map: FormFieldTabMap,
    fallback = 'general',
): string {
    if (map[field]) {
        return map[field]
    }

    const base = field.split('.')[0] ?? field
    if (map[base]) {
        return map[base]
    }

    for (const [key, tab] of Object.entries(map)) {
        if (key.endsWith('.*') && field.startsWith(key.slice(0, -1))) {
            return tab
        }
    }

    return fallback
}

function escapeCssIdent(value: string): string {
    if (typeof CSS !== 'undefined' && typeof CSS.escape === 'function') {
        return CSS.escape(value)
    }

    return value.replace(/[^a-zA-Z0-9_-]/g, '\\$&')
}

function findFieldElement(field: string): HTMLElement | null {
    const candidates = [field, field.split('.')[0] ?? field].filter(Boolean)
    const unique = [...new Set(candidates)]

    for (const key of unique) {
        const escaped = escapeCssIdent(key)
        const selectors = [
            `[name="${escaped}"]`,
            `#${escaped}`,
            `[data-field="${escaped}"]`,
            `[id="${escaped}"]`,
        ]

        for (const selector of selectors) {
            try {
                const el = document.querySelector(selector)
                if (el instanceof HTMLElement) {
                    return el
                }
            } catch {
                // Invalid selector for exotic keys — try the next one.
            }
        }
    }

    return null
}

function focusElement(el: HTMLElement): void {
    const focusable = el.matches('input, select, textarea, button, [tabindex]')
        ? el
        : el.querySelector<HTMLElement>('input, select, textarea, button, [contenteditable="true"], [tabindex]')

    el.scrollIntoView({ behavior: 'smooth', block: 'center' })

    if (focusable) {
        try {
            focusable.focus({ preventScroll: true })
        } catch {
            focusable.focus()
        }
    }
}

/**
 * Switch to the tab that owns the first validation error, then scroll/focus that field.
 * Works with Inertia `onError` callbacks and with `props.errors` after a failed submit.
 */
export function focusFormValidationError(
    errors: Record<string, unknown> | null | undefined,
    options: {
        /** Any ref-like object that holds the current tab id */
        activeTab: { value: string }
        fieldTabs: FormFieldTabMap
        defaultTab?: string
    },
): void {
    if (!errors || typeof errors !== 'object') {
        return
    }

    const fields = Object.keys(errors)
    if (fields.length === 0) {
        return
    }

    const firstField = fields[0]
    const tab = resolveFieldTab(firstField, options.fieldTabs, options.defaultTab ?? 'general')

    if (tab && tab !== '_sidebar') {
        options.activeTab.value = tab
    }

    nextTick(() => {
        // Let v-show / layout settle before measuring (tab panel may still be display:none for one frame).
        requestAnimationFrame(() => {
            setTimeout(() => {
                const el = findFieldElement(firstField)
                if (el) {
                    focusElement(el)
                }
            }, 50)
        })
    })
}

/** Product create/edit tab map shared by Create.vue and Edit.vue */
export const productFormFieldTabs: FormFieldTabMap = {
    name: 'general',
    slug: 'general',
    sku: 'general',
    type: 'general',
    brand_id: 'general',
    description: 'general',
    short_description: 'general',
    status: '_sidebar',
    visibility: '_sidebar',
    featured: '_sidebar',
    new: '_sidebar',
    category_ids: '_sidebar',
    'category_ids.*': '_sidebar',

    price: 'inventory',
    cost: 'inventory',
    tax_class_id: 'inventory',
    special_price: 'inventory',
    special_price_from: 'inventory',
    special_price_to: 'inventory',
    quantity: 'inventory',
    weight: 'inventory',
    stock_status: 'inventory',
    manage_stock: 'inventory',
    min_quantity: 'inventory',
    max_quantity: 'inventory',
    qty_increments: 'inventory',
    sold_individually: 'inventory',

    meta_title: 'seo',
    meta_description: 'seo',
    meta_keywords: 'seo',

    attribute_values: 'attributes',
    'attribute_values.*': 'attributes',

    downloads: 'downloads',
    'downloads.*': 'downloads',
}
