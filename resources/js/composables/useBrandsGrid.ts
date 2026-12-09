import { ref, onMounted } from 'vue'
import axios from 'axios'

export interface GridBrand {
    id: number
    name: string
    slug: string
    logo_url: string | null
    products_count: number
}

/**
 * Shared logic composable for BrandsGrid blocks.
 */
export function useBrandsGrid(settings: Record<string, unknown>) {
    const brands = ref<GridBrand[]>([])
    const loading = ref(false)
    const error = ref<string | null>(null)

    onMounted(async () => {
        loading.value = true
        try {
            const res = await axios.get('/api/shop/brands', {
                params: {
                    limit: settings.limit ?? 12,
                    featured_only: settings.featured_only ? 1 : 0,
                    with_products_only: settings.with_products_only ? 1 : 0,
                },
            })
            brands.value = res.data.data ?? []
        } catch (e) {
            brands.value = []
            error.value = 'Failed to load brands'
            if (import.meta.env.DEV) console.error('[useBrandsGrid]', e)
        } finally {
            loading.value = false
        }
    })

    const colsClass = (cols: unknown) => {
        const n = Number(cols) || 4
        return `grid-cols-${Math.min(n, 6)}`
    }

    return { brands, loading, error, colsClass }
}
