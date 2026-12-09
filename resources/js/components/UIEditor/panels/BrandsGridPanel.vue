<script setup lang="ts">
const props = defineProps<{ settings: Record<string, unknown> }>()
const emit = defineEmits<{ 'update:settings': [v: Record<string, unknown>] }>()
function update(key: string, value: unknown) {
  emit('update:settings', { ...props.settings, [key]: value })
}
</script>

<template>
  <div class="p-4 space-y-4">
    <div>
      <label class="block text-xs font-medium text-gray-600 dark:text-gray-400 mb-1">Columns</label>
      <input
        type="number"
        :value="settings.columns as number"
        min="2"
        max="6"
        class="uie-input"
        @change="update('columns', Number(($event.target as HTMLInputElement).value))"
      />
    </div>
    <div>
      <label class="block text-xs font-medium text-gray-600 dark:text-gray-400 mb-1">Max Brands</label>
      <input
        type="number"
        :value="settings.limit as number"
        min="1"
        max="64"
        class="uie-input"
        @change="update('limit', Number(($event.target as HTMLInputElement).value))"
      />
    </div>
    <div class="flex items-center gap-2">
      <input
        id="bg_featured"
        type="checkbox"
        :checked="settings.featured_only as boolean"
        class="rounded text-blue-600"
        @change="update('featured_only', ($event.target as HTMLInputElement).checked)"
      />
      <label for="bg_featured" class="text-sm text-gray-700 dark:text-gray-300">Featured brands only</label>
    </div>
    <div class="flex items-center gap-2">
      <input
        id="bg_products"
        type="checkbox"
        :checked="settings.with_products_only as boolean"
        class="rounded text-blue-600"
        @change="update('with_products_only', ($event.target as HTMLInputElement).checked)"
      />
      <label for="bg_products" class="text-sm text-gray-700 dark:text-gray-300">Only brands with products</label>
    </div>
    <div class="flex items-center gap-2">
      <input
        id="bg_count"
        type="checkbox"
        :checked="settings.show_count as boolean"
        class="rounded text-blue-600"
        @change="update('show_count', ($event.target as HTMLInputElement).checked)"
      />
      <label for="bg_count" class="text-sm text-gray-700 dark:text-gray-300">Show product count</label>
    </div>
  </div>
</template>

<style scoped>
@reference "tailwindcss";
.uie-input { @apply w-full px-2 py-1.5 text-sm border border-gray-300 dark:border-gray-600 rounded-lg bg-white dark:bg-gray-800 text-gray-900 dark:text-white focus:ring-2 focus:ring-blue-500 focus:border-transparent; }
</style>
