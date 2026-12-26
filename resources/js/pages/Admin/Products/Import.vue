<script setup lang="ts">
import { computed, ref } from 'vue';
import { Head, Link } from '@inertiajs/vue3';
import AdminLayout from '@/layouts/AdminLayout.vue';
import axios from '@/lib/axios';
import {
  ArrowLeft,
  CheckCircle,
  Download,
  FileSpreadsheet,
  Loader2,
  Upload,
  AlertTriangle,
  XCircle,
} from 'lucide-vue-next';

interface PreviewRow {
  row: number;
  sku: string | null;
  name: string | null;
  price: string | number | null;
  action: 'create' | 'update' | 'skip';
  valid: boolean;
}

interface ImportIssue {
  row: number;
  sku: string | null;
  message: string;
}

interface PreviewResult {
  valid: boolean;
  headers: string[];
  total_rows: number;
  valid_rows: number;
  invalid_rows: number;
  preview_rows: PreviewRow[];
  errors: ImportIssue[];
  warnings: ImportIssue[];
}

interface ImportResult {
  created: number;
  updated: number;
  failed: number;
  total_rows: number;
  valid_rows: number;
  errors: ImportIssue[];
  warnings: ImportIssue[];
}

interface Props {
  maxFileBytes: number;
  maxDataRows: number;
  columns: string[];
}

const props = defineProps<Props>();

const step = ref<'upload' | 'preview' | 'result'>('upload');
const selectedFile = ref<File | null>(null);
const fileInput = ref<HTMLInputElement | null>(null);
const previewing = ref(false);
const importing = ref(false);
const formError = ref<string | null>(null);
const preview = ref<PreviewResult | null>(null);
const result = ref<ImportResult | null>(null);

const maxFileMb = computed(() => Math.round(props.maxFileBytes / (1024 * 1024)));
const canConfirmImport = computed(() => {
  return !!selectedFile.value
    && !!preview.value
    && preview.value.valid_rows > 0
    && !importing.value;
});

function openFilePicker() {
  fileInput.value?.click();
}

function onFileSelected(event: Event) {
  const input = event.target as HTMLInputElement;
  const file = input.files?.[0] ?? null;
  formError.value = null;
  preview.value = null;
  result.value = null;
  step.value = 'upload';

  if (!file) {
    selectedFile.value = null;
    return;
  }

  if (file.size > props.maxFileBytes) {
    selectedFile.value = null;
    formError.value = `File exceeds the maximum size of ${maxFileMb.value} MB.`;
    input.value = '';
    return;
  }

  const lower = file.name.toLowerCase();
  if (!lower.endsWith('.csv') && !lower.endsWith('.txt')) {
    selectedFile.value = null;
    formError.value = 'Please choose a .csv or .txt file.';
    input.value = '';
    return;
  }

  selectedFile.value = file;
}

function clearFile() {
  selectedFile.value = null;
  preview.value = null;
  result.value = null;
  formError.value = null;
  step.value = 'upload';
  if (fileInput.value) {
    fileInput.value.value = '';
  }
}

async function runPreview() {
  if (!selectedFile.value || previewing.value) {
    return;
  }

  previewing.value = true;
  formError.value = null;
  result.value = null;

  const formData = new FormData();
  formData.append('file', selectedFile.value);

  try {
    const response = await axios.post<PreviewResult>(
      '/admin/catalog/products/import/preview',
      formData,
      { headers: { 'Content-Type': 'multipart/form-data' } },
    );
    preview.value = response.data;
    step.value = 'preview';
  } catch (error: unknown) {
    const message = extractErrorMessage(error, 'Unable to preview the CSV file.');
    formError.value = message;
    step.value = 'upload';
  } finally {
    previewing.value = false;
  }
}

async function runImport() {
  if (!selectedFile.value || importing.value || !canConfirmImport.value) {
    return;
  }

  importing.value = true;
  formError.value = null;

  const formData = new FormData();
  formData.append('file', selectedFile.value);

  try {
    const response = await axios.post<ImportResult>(
      '/admin/catalog/products/import',
      formData,
      { headers: { 'Content-Type': 'multipart/form-data' } },
    );
    result.value = response.data;
    step.value = 'result';
  } catch (error: unknown) {
    formError.value = extractErrorMessage(error, 'Import failed. Please try again.');
  } finally {
    importing.value = false;
  }
}

function extractErrorMessage(error: unknown, fallback: string): string {
  if (typeof error === 'object' && error !== null && 'response' in error) {
    const response = (error as { response?: { data?: { message?: string; errors?: Record<string, string[]> } } }).response;
    if (response?.data?.errors) {
      const first = Object.values(response.data.errors)[0];
      if (Array.isArray(first) && first[0]) {
        return first[0];
      }
    }
    if (response?.data?.message) {
      return response.data.message;
    }
  }
  return fallback;
}

function startOver() {
  clearFile();
}

function actionLabel(action: PreviewRow['action']): string {
  if (action === 'create') return 'Create';
  if (action === 'update') return 'Update';
  return 'Skip';
}
</script>

<template>
  <Head title="Import Products" />

  <AdminLayout title="Import Products">
    <div class="space-y-5">
      <!-- Page Header -->
      <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div>
          <div class="flex items-center gap-2 text-sm text-gray-500 dark:text-gray-400 mb-1">
            <Link href="/admin/catalog/products" class="hover:text-blue-600 transition-colors">Products</Link>
            <span>/</span>
            <span class="text-gray-700 dark:text-gray-300">Import CSV</span>
          </div>
          <h1 class="text-xl font-semibold text-gray-900 dark:text-white tracking-tight">Import Products</h1>
          <p class="mt-0.5 text-sm text-gray-500 dark:text-gray-400">
            Upload one CSV to create or update products by SKU (max {{ maxFileMb }} MB, {{ maxDataRows.toLocaleString() }} rows).
          </p>
        </div>
        <Link
          href="/admin/catalog/products"
          class="inline-flex items-center px-4 py-2 border border-gray-200 dark:border-gray-700 rounded-lg font-semibold text-xs text-gray-700 dark:text-gray-200 uppercase tracking-widest bg-white dark:bg-gray-800 hover:bg-gray-50 dark:hover:bg-gray-700 focus:outline-none focus:ring-2 focus:ring-blue-500 focus:ring-offset-2 transition ease-in-out duration-150"
        >
          <ArrowLeft class="w-4 h-4 mr-2" />
          Back to Products
        </Link>
      </div>

      <!-- Template + upload -->
      <div class="bg-white dark:bg-gray-800/80 rounded-xl border border-gray-100 dark:border-gray-700/60 p-5 space-y-5">
        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
          <div class="flex items-start gap-3">
            <div class="w-10 h-10 rounded-lg bg-blue-50 dark:bg-blue-900/30 text-blue-600 dark:text-blue-300 flex items-center justify-center shrink-0">
              <FileSpreadsheet class="w-5 h-5" />
            </div>
            <div>
              <h2 class="text-sm font-semibold text-gray-900 dark:text-white">Sample template</h2>
              <p class="text-sm text-gray-500 dark:text-gray-400 mt-0.5">
                Download a starter CSV with the supported columns, then fill in your products.
              </p>
            </div>
          </div>
          <a
            href="/admin/catalog/products/import/template"
            class="inline-flex items-center px-4 py-2 border border-gray-200 dark:border-gray-700 rounded-lg font-semibold text-xs text-gray-700 dark:text-gray-200 uppercase tracking-widest bg-white dark:bg-gray-800 hover:bg-gray-50 dark:hover:bg-gray-700 transition ease-in-out duration-150"
          >
            <Download class="w-4 h-4 mr-2" />
            Download Template
          </a>
        </div>

        <div class="border-t border-gray-100 dark:border-gray-700/60 pt-5">
          <h2 class="text-sm font-semibold text-gray-900 dark:text-white mb-3">Upload CSV</h2>

          <input
            ref="fileInput"
            type="file"
            accept=".csv,.txt,text/csv,text/plain"
            class="hidden"
            @change="onFileSelected"
          />

          <button
            type="button"
            @click="openFilePicker"
            class="w-full rounded-xl border-2 border-dashed border-gray-200 dark:border-gray-700 hover:border-blue-400 dark:hover:border-blue-500 bg-gray-50/80 dark:bg-gray-900/40 px-6 py-10 text-center transition-colors"
          >
            <Upload class="w-8 h-8 mx-auto text-gray-400 mb-3" />
            <p class="text-sm font-medium text-gray-900 dark:text-white">
              {{ selectedFile ? selectedFile.name : 'Choose a CSV file' }}
            </p>
            <p class="text-xs text-gray-500 dark:text-gray-400 mt-1">
              {{ selectedFile ? `${(selectedFile.size / 1024).toFixed(1)} KB` : `.csv or .txt · up to ${maxFileMb} MB` }}
            </p>
          </button>

          <p v-if="formError" class="mt-3 text-sm text-red-600 dark:text-red-400 flex items-start gap-2">
            <XCircle class="w-4 h-4 mt-0.5 shrink-0" />
            <span>{{ formError }}</span>
          </p>

          <div class="mt-4 flex flex-wrap gap-2">
            <button
              type="button"
              :disabled="!selectedFile || previewing"
              @click="runPreview"
              class="inline-flex items-center px-4 py-2 bg-blue-600 border border-transparent rounded-lg font-semibold text-xs text-white uppercase tracking-widest hover:bg-blue-700 focus:outline-none focus:ring-2 focus:ring-blue-500 focus:ring-offset-2 transition ease-in-out duration-150 disabled:opacity-50 disabled:cursor-not-allowed"
            >
              <Loader2 v-if="previewing" class="w-4 h-4 mr-2 animate-spin" />
              <Upload v-else class="w-4 h-4 mr-2" />
              {{ previewing ? 'Validating…' : 'Validate & Preview' }}
            </button>
            <button
              v-if="selectedFile"
              type="button"
              @click="clearFile"
              class="inline-flex items-center px-4 py-2 border border-gray-200 dark:border-gray-700 rounded-lg font-semibold text-xs text-gray-700 dark:text-gray-200 uppercase tracking-widest bg-white dark:bg-gray-800 hover:bg-gray-50 dark:hover:bg-gray-700 transition ease-in-out duration-150"
            >
              Clear
            </button>
          </div>
        </div>
      </div>

      <!-- Preview -->
      <div
        v-if="step === 'preview' && preview"
        class="bg-white dark:bg-gray-800/80 rounded-xl border border-gray-100 dark:border-gray-700/60 overflow-hidden"
      >
        <div class="px-5 py-4 border-b border-gray-100 dark:border-gray-700/60 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
          <div>
            <h2 class="text-sm font-semibold text-gray-900 dark:text-white">Preview</h2>
            <p class="text-sm text-gray-500 dark:text-gray-400 mt-0.5">
              {{ preview.total_rows }} row{{ preview.total_rows === 1 ? '' : 's' }} ·
              {{ preview.valid_rows }} valid ·
              {{ preview.invalid_rows }} with errors
            </p>
          </div>
          <button
            type="button"
            :disabled="!canConfirmImport"
            @click="runImport"
            class="inline-flex items-center px-4 py-2 bg-blue-600 border border-transparent rounded-lg font-semibold text-xs text-white uppercase tracking-widest hover:bg-blue-700 focus:outline-none focus:ring-2 focus:ring-blue-500 focus:ring-offset-2 transition ease-in-out duration-150 disabled:opacity-50 disabled:cursor-not-allowed"
          >
            <Loader2 v-if="importing" class="w-4 h-4 mr-2 animate-spin" />
            <CheckCircle v-else class="w-4 h-4 mr-2" />
            {{ importing ? 'Importing…' : `Confirm Import (${preview.valid_rows})` }}
          </button>
        </div>

        <div v-if="preview.errors.length" class="px-5 py-3 bg-red-50/80 dark:bg-red-900/20 border-b border-red-100 dark:border-red-900/40">
          <p class="text-sm font-medium text-red-700 dark:text-red-300 flex items-center gap-2">
            <AlertTriangle class="w-4 h-4" />
            {{ preview.errors.length }} validation issue{{ preview.errors.length === 1 ? '' : 's' }} — invalid rows will be skipped
          </p>
          <ul class="mt-2 space-y-1 max-h-40 overflow-y-auto text-sm text-red-600 dark:text-red-300">
            <li v-for="(error, index) in preview.errors.slice(0, 20)" :key="`preview-error-${index}`">
              Row {{ error.row }}<span v-if="error.sku"> ({{ error.sku }})</span>: {{ error.message }}
            </li>
            <li v-if="preview.errors.length > 20" class="text-red-500 dark:text-red-400">
              …and {{ preview.errors.length - 20 }} more
            </li>
          </ul>
        </div>

        <div class="overflow-x-auto">
          <table class="min-w-full divide-y divide-gray-100 dark:divide-gray-700/60">
            <thead class="bg-gray-50/80 dark:bg-gray-800/50">
              <tr>
                <th class="px-5 py-3 text-left text-xs font-semibold text-gray-500 dark:text-gray-400 uppercase tracking-wider">Row</th>
                <th class="px-5 py-3 text-left text-xs font-semibold text-gray-500 dark:text-gray-400 uppercase tracking-wider">SKU</th>
                <th class="px-5 py-3 text-left text-xs font-semibold text-gray-500 dark:text-gray-400 uppercase tracking-wider">Name</th>
                <th class="px-5 py-3 text-left text-xs font-semibold text-gray-500 dark:text-gray-400 uppercase tracking-wider">Price</th>
                <th class="px-5 py-3 text-left text-xs font-semibold text-gray-500 dark:text-gray-400 uppercase tracking-wider">Action</th>
                <th class="px-5 py-3 text-left text-xs font-semibold text-gray-500 dark:text-gray-400 uppercase tracking-wider">Status</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-gray-50 dark:divide-gray-700/40">
              <tr v-for="row in preview.preview_rows" :key="row.row" class="hover:bg-gray-50/80 dark:hover:bg-gray-700/20">
                <td class="px-5 py-3 text-sm text-gray-700 dark:text-gray-300">{{ row.row }}</td>
                <td class="px-5 py-3 text-sm font-mono text-gray-600 dark:text-gray-400">{{ row.sku || '—' }}</td>
                <td class="px-5 py-3 text-sm text-gray-900 dark:text-white">{{ row.name || '—' }}</td>
                <td class="px-5 py-3 text-sm text-gray-900 dark:text-white">{{ row.price ?? '—' }}</td>
                <td class="px-5 py-3 text-sm">
                  <span
                    class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium border"
                    :class="{
                      'bg-green-50 text-green-700 border-green-200 dark:bg-green-900/20 dark:text-green-300 dark:border-green-800': row.action === 'create',
                      'bg-blue-50 text-blue-700 border-blue-200 dark:bg-blue-900/20 dark:text-blue-300 dark:border-blue-800': row.action === 'update',
                      'bg-gray-100 text-gray-600 border-gray-200 dark:bg-gray-700 dark:text-gray-300 dark:border-gray-600': row.action === 'skip',
                    }"
                  >
                    {{ actionLabel(row.action) }}
                  </span>
                </td>
                <td class="px-5 py-3 text-sm">
                  <span
                    class="inline-flex items-center gap-1 text-xs font-semibold"
                    :class="row.valid ? 'text-green-600 dark:text-green-400' : 'text-red-600 dark:text-red-400'"
                  >
                    <CheckCircle v-if="row.valid" class="w-3.5 h-3.5" />
                    <XCircle v-else class="w-3.5 h-3.5" />
                    {{ row.valid ? 'Valid' : 'Invalid' }}
                  </span>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>

      <!-- Result -->
      <div
        v-if="step === 'result' && result"
        class="bg-white dark:bg-gray-800/80 rounded-xl border border-gray-100 dark:border-gray-700/60 overflow-hidden"
      >
        <div class="px-5 py-4 border-b border-gray-100 dark:border-gray-700/60 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
          <div>
            <h2 class="text-sm font-semibold text-gray-900 dark:text-white">Import complete</h2>
            <p class="text-sm text-gray-500 dark:text-gray-400 mt-0.5">
              Processed {{ result.total_rows }} row{{ result.total_rows === 1 ? '' : 's' }} from your CSV.
            </p>
          </div>
          <div class="flex flex-wrap gap-2">
            <a
              v-if="result.errors.length"
              href="/admin/catalog/products/import/errors"
              class="inline-flex items-center px-4 py-2 border border-gray-200 dark:border-gray-700 rounded-lg font-semibold text-xs text-gray-700 dark:text-gray-200 uppercase tracking-widest bg-white dark:bg-gray-800 hover:bg-gray-50 dark:hover:bg-gray-700 transition ease-in-out duration-150"
            >
              <Download class="w-4 h-4 mr-2" />
              Download Error CSV
            </a>
            <button
              type="button"
              @click="startOver"
              class="inline-flex items-center px-4 py-2 border border-gray-200 dark:border-gray-700 rounded-lg font-semibold text-xs text-gray-700 dark:text-gray-200 uppercase tracking-widest bg-white dark:bg-gray-800 hover:bg-gray-50 dark:hover:bg-gray-700 transition ease-in-out duration-150"
            >
              Import Another File
            </button>
            <Link
              href="/admin/catalog/products"
              class="inline-flex items-center px-4 py-2 bg-blue-600 border border-transparent rounded-lg font-semibold text-xs text-white uppercase tracking-widest hover:bg-blue-700 transition ease-in-out duration-150"
            >
              View Products
            </Link>
          </div>
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-3 gap-4 p-5">
          <div class="rounded-lg border border-green-100 dark:border-green-900/40 bg-green-50/70 dark:bg-green-900/20 px-4 py-3">
            <p class="text-xs font-semibold uppercase tracking-wider text-green-700 dark:text-green-300">Created</p>
            <p class="mt-1 text-2xl font-semibold text-green-800 dark:text-green-200">{{ result.created }}</p>
          </div>
          <div class="rounded-lg border border-blue-100 dark:border-blue-900/40 bg-blue-50/70 dark:bg-blue-900/20 px-4 py-3">
            <p class="text-xs font-semibold uppercase tracking-wider text-blue-700 dark:text-blue-300">Updated</p>
            <p class="mt-1 text-2xl font-semibold text-blue-800 dark:text-blue-200">{{ result.updated }}</p>
          </div>
          <div class="rounded-lg border border-red-100 dark:border-red-900/40 bg-red-50/70 dark:bg-red-900/20 px-4 py-3">
            <p class="text-xs font-semibold uppercase tracking-wider text-red-700 dark:text-red-300">Failed</p>
            <p class="mt-1 text-2xl font-semibold text-red-800 dark:text-red-200">{{ result.failed }}</p>
          </div>
        </div>

        <div v-if="result.warnings.length" class="px-5 pb-4">
          <h3 class="text-sm font-semibold text-amber-700 dark:text-amber-300 mb-2 flex items-center gap-2">
            <AlertTriangle class="w-4 h-4" />
            Warnings
          </h3>
          <ul class="space-y-1 text-sm text-amber-700 dark:text-amber-300 max-h-40 overflow-y-auto">
            <li v-for="(warning, index) in result.warnings" :key="`warning-${index}`">
              Row {{ warning.row }}<span v-if="warning.sku"> ({{ warning.sku }})</span>: {{ warning.message }}
            </li>
          </ul>
        </div>

        <div v-if="result.errors.length" class="border-t border-gray-100 dark:border-gray-700/60">
          <div class="px-5 py-3 bg-gray-50/80 dark:bg-gray-800/50">
            <h3 class="text-sm font-semibold text-gray-900 dark:text-white">Errors</h3>
          </div>
          <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-gray-100 dark:divide-gray-700/60">
              <thead>
                <tr>
                  <th class="px-5 py-3 text-left text-xs font-semibold text-gray-500 dark:text-gray-400 uppercase tracking-wider">Row</th>
                  <th class="px-5 py-3 text-left text-xs font-semibold text-gray-500 dark:text-gray-400 uppercase tracking-wider">SKU</th>
                  <th class="px-5 py-3 text-left text-xs font-semibold text-gray-500 dark:text-gray-400 uppercase tracking-wider">Message</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-gray-50 dark:divide-gray-700/40">
                <tr v-for="(error, index) in result.errors" :key="`result-error-${index}`">
                  <td class="px-5 py-3 text-sm text-gray-700 dark:text-gray-300">{{ error.row || '—' }}</td>
                  <td class="px-5 py-3 text-sm font-mono text-gray-600 dark:text-gray-400">{{ error.sku || '—' }}</td>
                  <td class="px-5 py-3 text-sm text-red-600 dark:text-red-400">{{ error.message }}</td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>
      </div>

      <!-- Column reference -->
      <div class="bg-white dark:bg-gray-800/80 rounded-xl border border-gray-100 dark:border-gray-700/60 p-5">
        <h2 class="text-sm font-semibold text-gray-900 dark:text-white">Supported columns</h2>
        <p class="text-sm text-gray-500 dark:text-gray-400 mt-1">
          Headers are case-insensitive. Required for create: <span class="font-medium text-gray-700 dark:text-gray-300">name</span>,
          <span class="font-medium text-gray-700 dark:text-gray-300">price</span>. Upsert key:
          <span class="font-medium text-gray-700 dark:text-gray-300">sku</span>.
        </p>
        <div class="mt-3 flex flex-wrap gap-1.5">
          <span
            v-for="column in columns"
            :key="column"
            class="inline-flex items-center px-2 py-0.5 rounded text-xs font-mono bg-gray-100 dark:bg-gray-700 text-gray-700 dark:text-gray-300 border border-gray-200 dark:border-gray-600"
          >
            {{ column }}
          </span>
        </div>
      </div>
    </div>
  </AdminLayout>
</template>
