<script setup lang="ts">
import { Head, useForm, router } from '@inertiajs/vue3'
import { ref, computed, watch } from 'vue'
import AdminLayout from '@/layouts/AdminLayout.vue'
import TiptapEditor from '@/components/Admin/TiptapEditor.vue'
import { FileText, Save, RotateCcw } from 'lucide-vue-next'

interface DocumentTemplate {
  id: number
  code: string
  name: string
  description: string | null
  body_html: string | null
  css: string | null
  variables: string[] | null
  is_active: boolean
  is_system: boolean
}

const props = defineProps<{
  templates: DocumentTemplate[]
  placeholders: string[]
}>()

const selectedId = ref(props.templates[0]?.id ?? null)
const selected = computed(() => props.templates.find(t => t.id === selectedId.value) ?? null)

const form = useForm({
  name: '',
  description: '',
  body_html: '',
  css: '',
  is_active: true,
})

watch(selected, (tpl) => {
  if (!tpl) return
  form.name = tpl.name
  form.description = tpl.description || ''
  form.body_html = tpl.body_html || ''
  form.css = tpl.css || ''
  form.is_active = tpl.is_active
}, { immediate: true })

const save = () => {
  if (!selected.value) return
  form.put(`/admin/settings/documents/${selected.value.id}`, {
    preserveScroll: true,
  })
}

const reset = () => {
  if (!selected.value) return
  if (!confirm('Reset this template to the system default? Your custom HTML will be replaced.')) return
  router.post(`/admin/settings/documents/${selected.value.id}/reset`, {}, { preserveScroll: true })
}

const insertPlaceholder = (token: string) => {
  form.body_html = `${form.body_html || ''}${token}`
}
</script>

<template>
  <AdminLayout title="Documents">
    <Head title="Document Templates" />
    <div class="space-y-6">
      <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
        <div>
          <h1 class="text-2xl font-bold text-gray-900 dark:text-white">Documents</h1>
          <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
            Design invoice PDF HTML. Placeholders are replaced when the PDF is generated.
          </p>
        </div>
        <div class="flex gap-2">
          <button
            type="button"
            class="inline-flex items-center px-4 py-2 border border-gray-300 dark:border-gray-600 rounded-lg text-sm font-medium text-gray-700 dark:text-gray-200 bg-white dark:bg-gray-800 hover:bg-gray-50 dark:hover:bg-gray-700"
            @click="reset"
          >
            <RotateCcw class="w-4 h-4 mr-2" />
            Reset default
          </button>
          <button
            type="button"
            class="inline-flex items-center px-4 py-2 bg-blue-600 border border-transparent rounded-lg text-sm font-semibold text-white hover:bg-blue-700 disabled:opacity-50"
            :disabled="form.processing || !selected"
            @click="save"
          >
            <Save class="w-4 h-4 mr-2" />
            {{ form.processing ? 'Saving…' : 'Save template' }}
          </button>
        </div>
      </div>

      <div class="grid grid-cols-1 lg:grid-cols-4 gap-6">
        <div class="lg:col-span-1 bg-white dark:bg-gray-800 rounded-xl border border-gray-200 dark:border-gray-700 p-4">
          <h2 class="text-sm font-semibold text-gray-900 dark:text-white mb-3">Templates</h2>
          <button
            v-for="tpl in templates"
            :key="tpl.id"
            type="button"
            class="w-full text-left px-3 py-2 rounded-lg text-sm mb-1"
            :class="selectedId === tpl.id
              ? 'bg-blue-50 dark:bg-blue-900/30 text-blue-700 dark:text-blue-300'
              : 'text-gray-700 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-gray-700'"
            @click="selectedId = tpl.id"
          >
            <span class="flex items-center gap-2">
              <FileText class="w-4 h-4" />
              {{ tpl.name }}
            </span>
            <span class="block text-xs text-gray-500 mt-0.5">{{ tpl.code }}</span>
          </button>
        </div>

        <div v-if="selected" class="lg:col-span-3 space-y-4">
          <div class="bg-white dark:bg-gray-800 rounded-xl border border-gray-200 dark:border-gray-700 p-6 space-y-4">
            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
              <div>
                <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">Name</label>
                <input
                  v-model="form.name"
                  type="text"
                  class="w-full px-3 py-2 border border-gray-300 dark:border-gray-600 rounded-lg bg-white dark:bg-gray-700 text-gray-900 dark:text-white"
                />
              </div>
              <div>
                <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">Description</label>
                <input
                  v-model="form.description"
                  type="text"
                  class="w-full px-3 py-2 border border-gray-300 dark:border-gray-600 rounded-lg bg-white dark:bg-gray-700 text-gray-900 dark:text-white"
                />
              </div>
            </div>

            <div>
              <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-2">Placeholders</label>
              <div class="flex flex-wrap gap-2">
                <button
                  v-for="token in placeholders"
                  :key="token"
                  type="button"
                  class="px-2 py-1 text-xs rounded-md bg-gray-100 dark:bg-gray-700 text-gray-700 dark:text-gray-200 hover:bg-gray-200 dark:hover:bg-gray-600"
                  @click="insertPlaceholder(token)"
                >
                  {{ token }}
                </button>
              </div>
            </div>

            <div>
              <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-2">Body HTML</label>
              <TiptapEditor v-model="form.body_html" placeholder="Invoice HTML with {placeholders}…" />
              <p v-if="form.errors.body_html" class="mt-1 text-sm text-red-600">{{ form.errors.body_html }}</p>
            </div>

            <div>
              <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">Optional CSS</label>
              <textarea
                v-model="form.css"
                rows="4"
                class="w-full px-3 py-2 font-mono text-xs border border-gray-300 dark:border-gray-600 rounded-lg bg-white dark:bg-gray-700 text-gray-900 dark:text-white"
                placeholder="Optional mPDF-safe CSS…"
              />
            </div>

            <label class="inline-flex items-center gap-2 text-sm text-gray-700 dark:text-gray-300">
              <input v-model="form.is_active" type="checkbox" class="rounded border-gray-300 text-blue-600" />
              Active (use this template for PDF generation)
            </label>
          </div>
        </div>
      </div>
    </div>
  </AdminLayout>
</template>
