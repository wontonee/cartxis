<script setup lang="ts">
import { computed, ref } from 'vue';
import { Head, router } from '@inertiajs/vue3';
import { Download, RefreshCw, ShieldAlert, CheckCircle2, ExternalLink } from 'lucide-vue-next';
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
  compatibility?: {
    safe: boolean;
    blocked: boolean;
    issues: CompatibilityIssue[];
  };
}

const props = defineProps<{
  status: Status;
  lastLog: string[];
}>();

const checking = ref(false);
const applying = ref(false);
const confirmApply = ref(false);

const latestVersion = computed(() => props.status.latest?.version ?? null);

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
</script>

<template>
  <Head title="System Updates" />

  <AdminLayout title="System Updates">
    <div class="space-y-6">
      <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
        <div>
          <h1 class="text-2xl font-bold text-gray-900 dark:text-white">System Updates</h1>
          <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
            One-click Cartxis core updates via cartxis.com (GitHub Releases fallback)
          </p>
        </div>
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
        v-if="status.compatibility?.blocked"
        class="rounded-xl border border-amber-200 dark:border-amber-800 bg-amber-50 dark:bg-amber-900/20 p-5 space-y-4"
      >
        <div class="flex items-start gap-3">
          <ShieldAlert class="w-5 h-5 text-amber-600 dark:text-amber-400 mt-0.5 shrink-0" />
          <div class="min-w-0 flex-1">
            <h2 class="text-sm font-semibold text-amber-900 dark:text-amber-100">Update blocked</h2>
            <p class="mt-1 text-sm text-amber-800 dark:text-amber-200">
              This store has custom code that a one-click update would overwrite or break. Update manually, or fix
              the items below first. Keep custom code in an extension or theme — never edit core files.
            </p>
          </div>
        </div>

        <ul class="space-y-3">
          <li
            v-for="issue in status.compatibility.issues"
            :key="issue.code"
            class="rounded-lg bg-white/60 dark:bg-gray-900/30 border border-amber-200 dark:border-amber-800 p-3 text-sm text-amber-900 dark:text-amber-100"
          >
            <p>{{ issue.message }}</p>
            <ul v-if="issue.items.length" class="mt-2 space-y-0.5">
              <li v-for="item in issue.items" :key="item" class="font-mono text-xs break-all">{{ item }}</li>
            </ul>
            <p class="mt-2 text-amber-800 dark:text-amber-200">
              <span class="font-semibold">How to fix:</span> {{ issue.fix }}
            </p>
          </li>
        </ul>
      </div>

      <div
        v-if="status.update_available"
        class="rounded-xl border border-blue-200 dark:border-blue-800 bg-blue-50 dark:bg-blue-900/20 p-5 space-y-4"
      >
        <div class="flex items-start gap-3">
          <Download class="w-5 h-5 text-blue-600 dark:text-blue-400 mt-0.5 shrink-0" />
          <div class="min-w-0 flex-1">
            <h2 class="text-sm font-semibold text-blue-900 dark:text-blue-100">
              Cartxis {{ latestVersion }} is available
            </h2>
            <p class="mt-1 text-sm text-blue-800 dark:text-blue-200">
              Updates preserve <code class="text-xs">.env</code>, <code class="text-xs">storage/</code>, and
              <code class="text-xs">extension/</code>. Database is migrated only — never wiped.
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
          v-if="status.blocked_reason"
          class="flex items-start gap-2 rounded-lg bg-amber-50 dark:bg-amber-900/30 border border-amber-200 dark:border-amber-800 p-3 text-sm text-amber-900 dark:text-amber-100"
        >
          <ShieldAlert class="w-4 h-4 mt-0.5 shrink-0" />
          <span>{{ status.blocked_reason }}</span>
        </div>

        <label class="flex items-center gap-2 text-sm text-blue-900 dark:text-blue-100">
          <input v-model="confirmApply" type="checkbox" class="rounded border-gray-300" />
          I have a backup (or accept the automatic file backup) and want to update now
        </label>

        <button
          type="button"
          class="inline-flex items-center px-4 py-2 bg-blue-600 text-white text-xs font-semibold uppercase tracking-widest rounded-lg hover:bg-blue-700 disabled:opacity-50"
          :disabled="!confirmApply || !!status.blocked_reason || applying"
          @click="applyUpdate"
        >
          <Download class="w-4 h-4 mr-2" />
          {{ applying ? 'Updating…' : 'Update now' }}
        </button>
      </div>

      <div
        v-else
        class="rounded-xl border border-emerald-200 dark:border-emerald-800 bg-emerald-50 dark:bg-emerald-900/20 p-5 flex items-start gap-3"
      >
        <CheckCircle2 class="w-5 h-5 text-emerald-600 dark:text-emerald-400 mt-0.5" />
        <div>
          <h2 class="text-sm font-semibold text-emerald-900 dark:text-emerald-100">You are up to date</h2>
          <p class="mt-1 text-sm text-emerald-800 dark:text-emerald-200">
            {{ status.preflight.message }}
          </p>
        </div>
      </div>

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
