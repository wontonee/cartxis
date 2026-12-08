<script setup lang="ts">
import { computed, ref } from 'vue';
import { Head, router } from '@inertiajs/vue3';
import {
  Download,
  RefreshCw,
  ShieldAlert,
  CheckCircle2,
  ExternalLink,
  Package,
  PackagePlus,
  Upload,
  KeyRound,
} from 'lucide-vue-next';
import AdminLayout from '@/layouts/AdminLayout.vue';

interface LatestRelease {
  version: string;
  released_at?: string | null;
  channel?: string;
  changelog_url?: string | null;
  download_url?: string | null;
  sha256?: string | null;
  min_php?: string | null;
  source?: string;
}

interface CompatibilityIssue {
  code: string;
  message: string;
  items: string[];
  fix: string;
}

interface Status {
  current: string;
  latest: LatestRelease | null;
  update_available: boolean;
  blocked_reason: string | null;
  preflight: {
    ok: boolean;
    message: string;
    checks: Record<string, boolean | string>;
  };
  compatibility: {
    safe: boolean;
    issues: CompatibilityIssue[];
  };
}

interface LastResult {
  from: string;
  to: string;
  at: string;
  replaced: string[];
  removed: string[];
  added_count: number;
  backup: string;
}

interface ExtensionUpdate {
  code: string;
  name: string;
  installed_version: string;
  latest_version: string | null;
  update_available: boolean;
  compatible: boolean;
  min_cartxis: string | null;
  changelog_url: string | null;
  commercial: boolean;
  has_license: boolean;
  installed: boolean;
  active: boolean;
  has_own_build: boolean;
  source: string | null;
}

interface CatalogExtension {
  code: string;
  name: string;
  description: string | null;
  version: string | null;
  download_url: string | null;
  min_cartxis: string | null;
  commercial: boolean;
  homepage: string | null;
  changelog_url: string | null;
  compatible: boolean;
  has_license: boolean;
}

const props = defineProps<{
  status: Status;
  lastResult: LastResult | null;
  extensions: {
    updates: ExtensionUpdate[];
    available: CatalogExtension[];
    catalog_error: string | null;
  };
  lastLog: string[];
}>();

const checking = ref(false);
const applying = ref(false);
const confirmApply = ref(false);
const checkingExtensions = ref(false);
const busyCode = ref<string | null>(null);
const licenseCode = ref<string | null>(null);
const licenseKey = ref('');
const uploadFile = ref<File | null>(null);
const uploadActivate = ref(false);
const uploading = ref(false);
const fileInput = ref<HTMLInputElement | null>(null);

const latestVersion = computed(() => props.status.latest?.version ?? null);
const compatibilityIssues = computed(() => props.status.compatibility?.issues ?? []);
const compatibilityBlocked = computed(() => compatibilityIssues.value.length > 0);
const pendingExtensionUpdates = computed(() => props.extensions.updates.filter((row) => row.update_available).length);

function checkForUpdates() {
  checking.value = true;
  router.post('/admin/system/updates/check', {}, {
    preserveScroll: true,
    onFinish: () => {
      checking.value = false;
    },
  });
}

function applyUpdate() {
  if (!confirmApply.value) {
    return;
  }
  applying.value = true;
  router.post('/admin/system/updates/apply', {
    confirm: true,
  }, {
    preserveScroll: true,
    onFinish: () => {
      applying.value = false;
      confirmApply.value = false;
    },
  });
}

function checkExtensions() {
  checkingExtensions.value = true;
  router.post('/admin/system/updates/extensions/check', {}, {
    preserveScroll: true,
    onFinish: () => {
      checkingExtensions.value = false;
    },
  });
}

function updateExtension(code: string) {
  busyCode.value = code;
  router.post(`/admin/system/updates/extensions/${encodeURIComponent(code)}/update`, {}, {
    preserveScroll: true,
    onFinish: () => {
      busyCode.value = null;
    },
  });
}

function installExtension(code: string, activate: boolean) {
  busyCode.value = code;
  router.post('/admin/system/updates/extensions/install', { code, activate }, {
    preserveScroll: true,
    onFinish: () => {
      busyCode.value = null;
    },
  });
}

function openLicense(code: string) {
  licenseCode.value = licenseCode.value === code ? null : code;
  licenseKey.value = '';
}

function saveLicense(code: string) {
  busyCode.value = code;
  router.post(`/admin/system/updates/extensions/${encodeURIComponent(code)}/license`, { license_key: licenseKey.value }, {
    preserveScroll: true,
    onSuccess: () => {
      licenseCode.value = null;
      licenseKey.value = '';
    },
    onFinish: () => {
      busyCode.value = null;
    },
  });
}

function onFileSelected(event: Event) {
  const input = event.target as HTMLInputElement;
  uploadFile.value = input.files?.[0] ?? null;
}

function uploadExtension() {
  if (!uploadFile.value) {
    return;
  }
  uploading.value = true;
  router.post('/admin/system/updates/extensions/install', {
    file: uploadFile.value,
    activate: uploadActivate.value,
  }, {
    forceFormData: true,
    preserveScroll: true,
    onSuccess: () => {
      uploadFile.value = null;
      uploadActivate.value = false;
      if (fileInput.value) {
        fileInput.value.value = '';
      }
    },
    onFinish: () => {
      uploading.value = false;
    },
  });
}
</script>

<template>
  <Head title="System Updates" />

  <AdminLayout title="System Updates">
    <div class="space-y-8">
      <div>
        <h1 class="text-2xl font-bold text-gray-900 dark:text-white">System Updates</h1>
        <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
          Cartxis core and each extension update on their own. Core updates replace only core files; your themes,
          extensions, <code class="text-xs">.env</code> and <code class="text-xs">storage/</code> are never touched.
        </p>
      </div>

      <!-- Cartxis core -->
      <section class="space-y-4">
        <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
          <h2 class="text-lg font-semibold text-gray-900 dark:text-white">Cartxis core</h2>
          <button
            type="button"
            class="inline-flex items-center px-4 py-2 bg-slate-800 dark:bg-slate-700 text-white text-xs font-semibold uppercase tracking-widest rounded-lg hover:bg-slate-700 disabled:opacity-50"
            :disabled="checking || applying"
            @click="checkForUpdates"
          >
            <RefreshCw class="w-4 h-4 mr-2" :class="checking ? 'animate-spin' : ''" />
            Check for updates
          </button>
        </div>

        <div class="grid gap-4 md:grid-cols-2">
          <div class="rounded-xl border border-gray-200 dark:border-gray-700 bg-white dark:bg-gray-800 p-5">
            <p class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">Installed</p>
            <p class="mt-2 text-3xl font-semibold text-gray-900 dark:text-white">{{ status.current }}</p>
          </div>
          <div class="rounded-xl border border-gray-200 dark:border-gray-700 bg-white dark:bg-gray-800 p-5">
            <p class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">Latest available</p>
            <p class="mt-2 text-3xl font-semibold text-gray-900 dark:text-white">
              {{ latestVersion || '—' }}
            </p>
            <p v-if="status.latest?.source" class="mt-1 text-xs text-gray-500 dark:text-gray-400">
              Source: {{ status.latest.source }}
            </p>
          </div>
        </div>

        <div
          v-if="status.update_available"
          class="rounded-xl border border-blue-200 dark:border-blue-800 bg-blue-50 dark:bg-blue-900/20 p-5 space-y-4"
        >
          <div class="flex items-start gap-3">
            <Download class="w-5 h-5 text-blue-600 dark:text-blue-400 mt-0.5 shrink-0" />
            <div class="min-w-0 flex-1">
              <h3 class="text-sm font-semibold text-blue-900 dark:text-blue-100">
                Cartxis {{ latestVersion }} is available
              </h3>
              <p class="mt-1 text-sm text-blue-800 dark:text-blue-200">
                The update replaces the core folders (<code class="text-xs">app</code>, <code class="text-xs">config</code>,
                <code class="text-xs">packages/Cartxis</code> core packages, <code class="text-xs">resources</code>,
                <code class="text-xs">vendor</code>, <code class="text-xs">public/build</code>, …). Any core file you edited is
                replaced, with a copy kept in <code class="text-xs">storage/app/updates/</code>. The database is migrated,
                never wiped, and the site is checked and rolled back automatically if it does not come up.
              </p>
              <a
                v-if="status.latest?.changelog_url"
                :href="status.latest.changelog_url"
                target="_blank"
                rel="noopener noreferrer"
                class="mt-2 inline-flex items-center text-sm text-blue-700 dark:text-blue-300 hover:underline"
              >
                View release notes
                <ExternalLink class="w-3.5 h-3.5 ml-1" />
              </a>
            </div>
          </div>

          <div
            v-if="status.blocked_reason && !compatibilityBlocked"
            class="flex items-start gap-2 rounded-lg bg-amber-50 dark:bg-amber-900/30 border border-amber-200 dark:border-amber-800 p-3 text-sm text-amber-900 dark:text-amber-100"
          >
            <ShieldAlert class="w-4 h-4 mt-0.5 shrink-0" />
            <span>{{ status.blocked_reason }}</span>
          </div>

          <template v-if="!status.blocked_reason">
            <label class="flex items-center gap-2 text-sm text-blue-900 dark:text-blue-100">
              <input v-model="confirmApply" type="checkbox" class="rounded border-gray-300" />
              I understand edited core files will be replaced and want to update now
            </label>

            <button
              type="button"
              class="inline-flex items-center px-4 py-2 bg-blue-600 text-white text-xs font-semibold uppercase tracking-widest rounded-lg hover:bg-blue-700 disabled:opacity-50"
              :disabled="!confirmApply || applying"
              @click="applyUpdate"
            >
              <Download class="w-4 h-4 mr-2" />
              {{ applying ? 'Updating…' : 'Update core' }}
            </button>
          </template>
        </div>

        <div
          v-else
          class="rounded-xl border border-emerald-200 dark:border-emerald-800 bg-emerald-50 dark:bg-emerald-900/20 p-5 flex items-start gap-3"
        >
          <CheckCircle2 class="w-5 h-5 text-emerald-600 dark:text-emerald-400 mt-0.5" />
          <div>
            <h3 class="text-sm font-semibold text-emerald-900 dark:text-emerald-100">Cartxis core is up to date</h3>
            <p class="mt-1 text-sm text-emerald-800 dark:text-emerald-200">
              {{ status.preflight.message }}
            </p>
          </div>
        </div>

        <div
          v-if="compatibilityBlocked"
          class="rounded-xl border border-amber-200 dark:border-amber-800 bg-amber-50 dark:bg-amber-900/20 p-5 space-y-4"
        >
          <div class="flex items-start gap-3">
            <ShieldAlert class="w-5 h-5 text-amber-600 dark:text-amber-400 mt-0.5 shrink-0" />
            <div class="min-w-0 flex-1">
              <h3 class="text-sm font-semibold text-amber-900 dark:text-amber-100">
                Fix these before updating core
              </h3>
              <p class="mt-1 text-sm text-amber-800 dark:text-amber-200">
                Site, extension and theme code must live in <code class="text-xs">extension/</code> or
                <code class="text-xs">templates/</code> with its own autoload and prebuilt <code class="text-xs">build/</code>,
                never in core files.
              </p>
            </div>
          </div>

          <ul class="space-y-4 text-sm text-amber-900 dark:text-amber-100">
            <li v-for="issue in compatibilityIssues" :key="issue.code">
              <p>{{ issue.message }}</p>
              <ul v-if="issue.items.length" class="mt-1 ml-4 list-disc space-y-0.5">
                <li v-for="item in issue.items" :key="item" class="font-mono text-xs break-all">{{ item }}</li>
              </ul>
              <p class="mt-1 text-amber-800 dark:text-amber-200">
                <span class="font-semibold">How to fix:</span> {{ issue.fix }}
              </p>
            </li>
          </ul>
        </div>

        <div
          v-if="lastResult && (lastResult.replaced.length || lastResult.removed.length)"
          class="rounded-xl border border-gray-200 dark:border-gray-700 bg-white dark:bg-gray-800 p-5 space-y-3"
        >
          <h3 class="text-sm font-semibold text-gray-900 dark:text-white">
            Last core update: {{ lastResult.from }} → {{ lastResult.to }}
            <span class="font-normal text-gray-500 dark:text-gray-400">({{ lastResult.at }})</span>
          </h3>
          <p class="text-sm text-gray-600 dark:text-gray-300">
            Core files you had changed were replaced; copies are saved in
            <code class="text-xs">{{ lastResult.backup }}/files</code>.
          </p>
          <details v-if="lastResult.replaced.length" class="text-sm text-gray-700 dark:text-gray-200">
            <summary class="cursor-pointer">{{ lastResult.replaced.length }} replaced file(s)</summary>
            <ul class="mt-2 ml-4 list-disc space-y-0.5 max-h-60 overflow-auto">
              <li v-for="path in lastResult.replaced" :key="path" class="font-mono text-xs break-all">{{ path }}</li>
            </ul>
          </details>
          <details v-if="lastResult.removed.length" class="text-sm text-gray-700 dark:text-gray-200">
            <summary class="cursor-pointer">{{ lastResult.removed.length }} removed file(s)</summary>
            <ul class="mt-2 ml-4 list-disc space-y-0.5 max-h-60 overflow-auto">
              <li v-for="path in lastResult.removed" :key="path" class="font-mono text-xs break-all">{{ path }}</li>
            </ul>
          </details>
        </div>
      </section>

      <!-- Extension updates -->
      <section class="space-y-4">
        <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
          <div>
            <h2 class="text-lg font-semibold text-gray-900 dark:text-white">Extension updates</h2>
            <p class="text-sm text-gray-500 dark:text-gray-400">
              Each extension is replaced as a whole folder; the previous version is kept and restored if the update fails.
            </p>
          </div>
          <button
            type="button"
            class="inline-flex items-center px-4 py-2 bg-slate-800 dark:bg-slate-700 text-white text-xs font-semibold uppercase tracking-widest rounded-lg hover:bg-slate-700 disabled:opacity-50"
            :disabled="checkingExtensions || busyCode !== null"
            @click="checkExtensions"
          >
            <RefreshCw class="w-4 h-4 mr-2" :class="checkingExtensions ? 'animate-spin' : ''" />
            Check extensions
          </button>
        </div>

        <div
          v-if="extensions.catalog_error"
          class="flex items-start gap-2 rounded-lg bg-amber-50 dark:bg-amber-900/30 border border-amber-200 dark:border-amber-800 p-3 text-sm text-amber-900 dark:text-amber-100"
        >
          <ShieldAlert class="w-4 h-4 mt-0.5 shrink-0" />
          <span>{{ extensions.catalog_error }}</span>
        </div>

        <div class="rounded-xl border border-gray-200 dark:border-gray-700 bg-white dark:bg-gray-800 overflow-hidden">
          <table v-if="extensions.updates.length" class="min-w-full divide-y divide-gray-200 dark:divide-gray-700 text-sm">
            <thead class="bg-gray-50 dark:bg-gray-900/40">
              <tr>
                <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">Extension</th>
                <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">Installed</th>
                <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">Latest</th>
                <th class="px-4 py-3 text-right text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">Action</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-gray-200 dark:divide-gray-700">
              <template v-for="row in extensions.updates" :key="row.code">
                <tr>
                  <td class="px-4 py-3">
                    <div class="flex items-center gap-2">
                      <Package class="w-4 h-4 text-gray-400 shrink-0" />
                      <span class="font-medium text-gray-900 dark:text-white">{{ row.name }}</span>
                      <span v-if="row.commercial" class="rounded bg-violet-100 dark:bg-violet-900/40 px-1.5 py-0.5 text-[10px] font-semibold uppercase text-violet-700 dark:text-violet-300">Commercial</span>
                      <span v-if="!row.active" class="rounded bg-gray-100 dark:bg-gray-700 px-1.5 py-0.5 text-[10px] font-semibold uppercase text-gray-600 dark:text-gray-300">Inactive</span>
                    </div>
                    <p class="mt-0.5 font-mono text-xs text-gray-500 dark:text-gray-400">{{ row.code }}</p>
                  </td>
                  <td class="px-4 py-3 text-gray-700 dark:text-gray-200">{{ row.installed_version }}</td>
                  <td class="px-4 py-3 text-gray-700 dark:text-gray-200">
                    <span v-if="row.latest_version">{{ row.latest_version }}</span>
                    <span v-else class="text-gray-400">No update source</span>
                    <a
                      v-if="row.changelog_url && row.update_available"
                      :href="row.changelog_url"
                      target="_blank"
                      rel="noopener noreferrer"
                      class="ml-2 inline-flex items-center text-xs text-blue-600 dark:text-blue-400 hover:underline"
                    >
                      Changelog <ExternalLink class="w-3 h-3 ml-0.5" />
                    </a>
                  </td>
                  <td class="px-4 py-3">
                    <div class="flex items-center justify-end gap-2">
                      <button
                        v-if="row.commercial"
                        type="button"
                        class="inline-flex items-center px-2.5 py-1.5 text-xs font-medium rounded-lg border border-gray-300 dark:border-gray-600 text-gray-700 dark:text-gray-200 hover:bg-gray-50 dark:hover:bg-gray-700"
                        @click="openLicense(row.code)"
                      >
                        <KeyRound class="w-3.5 h-3.5 mr-1" />
                        {{ row.has_license ? 'License ✓' : 'License' }}
                      </button>
                      <span v-if="row.update_available && !row.compatible" class="text-xs text-amber-700 dark:text-amber-300">
                        Needs Cartxis {{ row.min_cartxis }}
                      </span>
                      <button
                        v-else-if="row.update_available"
                        type="button"
                        class="inline-flex items-center px-3 py-1.5 bg-blue-600 text-white text-xs font-semibold rounded-lg hover:bg-blue-700 disabled:opacity-50"
                        :disabled="busyCode !== null"
                        @click="updateExtension(row.code)"
                      >
                        <Download class="w-3.5 h-3.5 mr-1" />
                        {{ busyCode === row.code ? 'Updating…' : 'Update' }}
                      </button>
                      <span v-else-if="row.latest_version" class="text-xs text-emerald-700 dark:text-emerald-400">Up to date</span>
                    </div>
                  </td>
                </tr>
                <tr v-if="licenseCode === row.code">
                  <td colspan="4" class="px-4 py-3 bg-gray-50 dark:bg-gray-900/40">
                    <form class="flex flex-col sm:flex-row gap-2" @submit.prevent="saveLicense(row.code)">
                      <input
                        v-model="licenseKey"
                        type="password"
                        autocomplete="off"
                        :placeholder="row.has_license ? 'Enter a new key (leave empty to remove)' : 'License key'"
                        class="flex-1 rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-800 dark:text-white text-sm"
                      />
                      <button
                        type="submit"
                        class="inline-flex items-center justify-center px-3 py-2 bg-slate-800 dark:bg-slate-700 text-white text-xs font-semibold rounded-lg hover:bg-slate-700 disabled:opacity-50"
                        :disabled="busyCode !== null"
                      >
                        Save license
                      </button>
                    </form>
                  </td>
                </tr>
              </template>
            </tbody>
          </table>
          <p v-else class="p-5 text-sm text-gray-500 dark:text-gray-400">No extensions are installed in <code class="text-xs">extension/</code>.</p>
        </div>
        <p v-if="pendingExtensionUpdates" class="text-xs text-gray-500 dark:text-gray-400">
          From the server: <code>php artisan cartxis:extension:update</code>
        </p>
      </section>

      <!-- New extensions -->
      <section class="space-y-4">
        <div>
          <h2 class="text-lg font-semibold text-gray-900 dark:text-white">New extensions</h2>
          <p class="text-sm text-gray-500 dark:text-gray-400">
            Installed extensions start inactive unless you choose “Install &amp; activate”.
          </p>
        </div>

        <div v-if="extensions.available.length" class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
          <div
            v-for="item in extensions.available"
            :key="item.code"
            class="rounded-xl border border-gray-200 dark:border-gray-700 bg-white dark:bg-gray-800 p-5 flex flex-col"
          >
            <div class="flex items-start justify-between gap-2">
              <div class="min-w-0">
                <h3 class="font-semibold text-gray-900 dark:text-white">{{ item.name }}</h3>
                <p class="font-mono text-xs text-gray-500 dark:text-gray-400">{{ item.code }}<span v-if="item.version"> · {{ item.version }}</span></p>
              </div>
              <span v-if="item.commercial" class="rounded bg-violet-100 dark:bg-violet-900/40 px-1.5 py-0.5 text-[10px] font-semibold uppercase text-violet-700 dark:text-violet-300">Commercial</span>
            </div>
            <p v-if="item.description" class="mt-2 text-sm text-gray-600 dark:text-gray-300 flex-1">{{ item.description }}</p>
            <a
              v-if="item.homepage"
              :href="item.homepage"
              target="_blank"
              rel="noopener noreferrer"
              class="mt-2 inline-flex items-center text-xs text-blue-600 dark:text-blue-400 hover:underline"
            >
              Details <ExternalLink class="w-3 h-3 ml-0.5" />
            </a>
            <div class="mt-4 flex flex-wrap items-center gap-2">
              <template v-if="item.compatible && item.download_url">
                <button
                  v-if="item.commercial"
                  type="button"
                  class="inline-flex items-center px-2.5 py-1.5 text-xs font-medium rounded-lg border border-gray-300 dark:border-gray-600 text-gray-700 dark:text-gray-200 hover:bg-gray-50 dark:hover:bg-gray-700"
                  @click="openLicense(item.code)"
                >
                  <KeyRound class="w-3.5 h-3.5 mr-1" />
                  {{ item.has_license ? 'License ✓' : 'License' }}
                </button>
                <button
                  type="button"
                  class="inline-flex items-center px-3 py-1.5 bg-slate-800 dark:bg-slate-700 text-white text-xs font-semibold rounded-lg hover:bg-slate-700 disabled:opacity-50"
                  :disabled="busyCode !== null || (item.commercial && !item.has_license)"
                  @click="installExtension(item.code, false)"
                >
                  <PackagePlus class="w-3.5 h-3.5 mr-1" />
                  {{ busyCode === item.code ? 'Installing…' : 'Install' }}
                </button>
                <button
                  type="button"
                  class="inline-flex items-center px-3 py-1.5 bg-blue-600 text-white text-xs font-semibold rounded-lg hover:bg-blue-700 disabled:opacity-50"
                  :disabled="busyCode !== null || (item.commercial && !item.has_license)"
                  @click="installExtension(item.code, true)"
                >
                  Install &amp; activate
                </button>
              </template>
              <span v-else-if="!item.compatible" class="text-xs text-amber-700 dark:text-amber-300">Needs Cartxis {{ item.min_cartxis }}</span>
              <span v-else class="text-xs text-gray-500 dark:text-gray-400">No download available</span>
            </div>
            <form v-if="licenseCode === item.code" class="mt-3 flex gap-2" @submit.prevent="saveLicense(item.code)">
              <input
                v-model="licenseKey"
                type="password"
                autocomplete="off"
                placeholder="License key"
                class="flex-1 min-w-0 rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-800 dark:text-white text-sm"
              />
              <button
                type="submit"
                class="px-3 py-2 bg-slate-800 dark:bg-slate-700 text-white text-xs font-semibold rounded-lg hover:bg-slate-700 disabled:opacity-50"
                :disabled="busyCode !== null"
              >
                Save
              </button>
            </form>
          </div>
        </div>
        <p
          v-else-if="!extensions.catalog_error"
          class="rounded-xl border border-gray-200 dark:border-gray-700 bg-white dark:bg-gray-800 p-5 text-sm text-gray-500 dark:text-gray-400"
        >
          No new extensions in the catalog.
        </p>

        <div class="rounded-xl border border-dashed border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-800 p-5 space-y-3">
          <div class="flex items-center gap-2">
            <Upload class="w-4 h-4 text-gray-500 dark:text-gray-400" />
            <h3 class="text-sm font-semibold text-gray-900 dark:text-white">Upload extension zip</h3>
          </div>
          <p class="text-sm text-gray-500 dark:text-gray-400">
            The zip must contain <code class="text-xs">extension.json</code> at its root (or in a single top folder) and
            should ship its prebuilt <code class="text-xs">build/</code> folder.
          </p>
          <div class="flex flex-col sm:flex-row sm:items-center gap-3">
            <input
              ref="fileInput"
              type="file"
              accept=".zip,application/zip"
              class="text-sm text-gray-700 dark:text-gray-200"
              @change="onFileSelected"
            />
            <label class="flex items-center gap-2 text-sm text-gray-700 dark:text-gray-200">
              <input v-model="uploadActivate" type="checkbox" class="rounded border-gray-300" />
              Activate after install
            </label>
            <button
              type="button"
              class="inline-flex items-center px-3 py-1.5 bg-blue-600 text-white text-xs font-semibold rounded-lg hover:bg-blue-700 disabled:opacity-50"
              :disabled="!uploadFile || uploading"
              @click="uploadExtension"
            >
              <Upload class="w-3.5 h-3.5 mr-1" />
              {{ uploading ? 'Installing…' : 'Install zip' }}
            </button>
          </div>
        </div>
      </section>

      <div class="rounded-xl border border-gray-200 dark:border-gray-700 bg-white dark:bg-gray-800 p-5">
        <h3 class="text-sm font-semibold text-gray-900 dark:text-white">Preflight</h3>
        <ul class="mt-3 space-y-1 text-sm text-gray-600 dark:text-gray-300">
          <li v-for="(value, key) in status.preflight.checks" :key="key">
            <span class="font-mono text-xs text-gray-500">{{ key }}</span>: {{ value }}
          </li>
        </ul>
      </div>

      <div v-if="lastLog.length" class="rounded-xl border border-gray-200 dark:border-gray-700 bg-slate-950 p-4">
        <h3 class="text-sm font-semibold text-slate-100 mb-2">Update log</h3>
        <pre class="text-xs text-slate-300 overflow-auto max-h-64 whitespace-pre-wrap">{{ lastLog.join('\n') }}</pre>
      </div>
    </div>
  </AdminLayout>
</template>
