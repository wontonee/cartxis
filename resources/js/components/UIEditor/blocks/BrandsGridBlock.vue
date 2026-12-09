<script setup lang="ts">
/**
 * SHARED FALLBACK BLOCK — used when the active theme has no BrandsGridBlock override.
 */
import { useBrandsGrid } from '@/composables/useBrandsGrid'

const props = defineProps<{ settings: Record<string, unknown>; editorMode?: boolean }>()

const { brands, loading, colsClass } = useBrandsGrid(props.settings)
</script>

<template>
  <div class="w-full">
    <div v-if="loading" class="grid gap-6" :class="colsClass(settings.columns)">
      <div v-for="n in (settings.limit ?? 8)" :key="n" class="h-28 bg-gray-100 dark:bg-gray-800 rounded-2xl animate-pulse" />
    </div>

    <div v-else-if="brands.length" class="grid gap-6" :class="colsClass(settings.columns)">
      <a
        v-for="brand in brands"
        :key="brand.id"
        :href="`/products?brand=${brand.slug}`"
        class="group flex flex-col items-center justify-center gap-2 rounded-2xl border border-gray-100 dark:border-gray-700 bg-white dark:bg-gray-800 p-4 shadow-sm hover:shadow-md transition-shadow"
      >
        <div class="h-14 w-full flex items-center justify-center">
          <img
            v-if="brand.logo_url"
            :src="brand.logo_url"
            :alt="brand.name"
            class="max-h-14 max-w-full object-contain"
          />
          <span v-else class="text-sm font-semibold text-gray-700 dark:text-gray-200">{{ brand.name }}</span>
        </div>
        <p class="text-sm font-medium text-gray-900 dark:text-white truncate w-full text-center">{{ brand.name }}</p>
        <p v-if="settings.show_count" class="text-xs text-gray-500 dark:text-gray-400">
          {{ brand.products_count }} {{ brand.products_count === 1 ? 'product' : 'products' }}
        </p>
      </a>
    </div>

    <div
      v-else-if="editorMode"
      class="grid gap-6"
      :class="colsClass(settings.columns)"
    >
      <div
        v-for="n in (settings.limit ?? 4)"
        :key="n"
        class="h-28 rounded-2xl border-2 border-dashed border-gray-300 dark:border-gray-600 flex items-center justify-center text-xs text-gray-400"
      >
        Brand {{ n }}
      </div>
    </div>
  </div>
</template>
