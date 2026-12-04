<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue';
import { ChevronDown, ChevronRight, Languages } from 'lucide-vue-next';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';

interface LocaleOption {
  code: string;
  name: string;
  native_name?: string | null;
  is_default?: boolean;
}

const props = defineProps<{
  locales: LocaleOption[];
  modelValue: Record<string, Record<string, string | null | undefined>>;
  fields: Array<{ key: string; label: string; type?: 'text' | 'textarea' }>;
  excludeDefault?: boolean;
}>();

const emit = defineEmits<{
  'update:modelValue': [value: Record<string, Record<string, string | null | undefined>>];
}>();

const isOpen = ref(false);
const activeLocale = ref<string>('');

const editableLocales = computed(() =>
  props.locales.filter((l) => !(props.excludeDefault && l.is_default)),
);

const draft = reactive<Record<string, Record<string, string>>>({});

const ensureLocale = (code: string) => {
  if (!draft[code]) {
    draft[code] = {};
  }
  for (const field of props.fields) {
    if (draft[code][field.key] === undefined) {
      const existing = props.modelValue?.[code]?.[field.key];
      draft[code][field.key] = existing == null ? '' : String(existing);
    }
  }
};

const filledLocaleCount = computed(() =>
  editableLocales.value.filter((locale) => {
    const values = props.modelValue?.[locale.code] || draft[locale.code] || {};
    return Object.values(values).some((v) => v != null && String(v).trim() !== '');
  }).length,
);

watch(
  () => [props.locales, props.modelValue],
  () => {
    for (const locale of editableLocales.value) {
      ensureLocale(locale.code);
    }
    if (
      editableLocales.value.length > 0 &&
      (!activeLocale.value || !editableLocales.value.some((l) => l.code === activeLocale.value))
    ) {
      activeLocale.value = editableLocales.value[0].code;
    }
  },
  { immediate: true, deep: true },
);

const onInput = (locale: string, key: string, value: string) => {
  ensureLocale(locale);
  draft[locale][key] = value;
  emit('update:modelValue', { ...props.modelValue, [locale]: { ...draft[locale] } });
};

const toggleOpen = () => {
  isOpen.value = !isOpen.value;
};
</script>

<template>
  <div class="rounded-lg border border-slate-200 bg-white dark:border-gray-700 dark:bg-gray-800 overflow-hidden">
    <button
      type="button"
      class="flex w-full items-center justify-between gap-3 px-4 py-3 text-left hover:bg-slate-50 dark:hover:bg-gray-700/40 transition-colors"
      :aria-expanded="isOpen"
      @click="toggleOpen"
    >
      <div class="flex min-w-0 items-center gap-2.5">
        <component
          :is="isOpen ? ChevronDown : ChevronRight"
          class="h-4 w-4 shrink-0 text-slate-400 dark:text-gray-500"
        />
        <Languages class="h-4 w-4 shrink-0 text-blue-600 dark:text-blue-400" />
        <div class="min-w-0">
          <h3 class="text-sm font-semibold text-slate-900 dark:text-white">Translations</h3>
          <p class="mt-0.5 text-xs text-slate-500 dark:text-gray-400 truncate">
            Optional per-language name, slug, and meta fields
          </p>
        </div>
      </div>
      <div class="flex shrink-0 items-center gap-2">
        <span
          v-if="editableLocales.length > 0"
          class="inline-flex items-center rounded-md bg-slate-100 dark:bg-gray-700 px-2 py-0.5 text-xs font-medium text-slate-600 dark:text-gray-300"
        >
          {{ editableLocales.length }}
          {{ editableLocales.length === 1 ? 'language' : 'languages' }}
        </span>
        <span
          v-if="filledLocaleCount > 0"
          class="inline-flex items-center rounded-md bg-blue-50 dark:bg-blue-900/30 px-2 py-0.5 text-xs font-medium text-blue-700 dark:text-blue-300"
        >
          {{ filledLocaleCount }} filled
        </span>
      </div>
    </button>

    <div v-show="isOpen" class="border-t border-slate-200 dark:border-gray-700 px-4 py-4 space-y-4">
      <p class="text-xs text-slate-500 dark:text-gray-400">
        Default locale content is edited in the main form. Add optional translations for other active languages.
      </p>

      <template v-if="editableLocales.length > 0">
        <div
          v-if="editableLocales.length > 1"
          class="flex flex-wrap gap-1 border-b border-slate-200 dark:border-gray-700"
          role="tablist"
        >
          <button
            v-for="locale in editableLocales"
            :key="locale.code"
            type="button"
            role="tab"
            :aria-selected="activeLocale === locale.code"
            :class="[
              'whitespace-nowrap px-3 py-2 text-sm font-medium border-b-2 -mb-px transition-colors',
              activeLocale === locale.code
                ? 'border-blue-500 text-blue-600 dark:text-blue-400'
                : 'border-transparent text-slate-500 dark:text-gray-400 hover:text-slate-700 dark:hover:text-gray-300 hover:border-slate-300 dark:hover:border-gray-600',
            ]"
            @click="activeLocale = locale.code"
          >
            {{ locale.native_name || locale.name }}
            <span class="ms-1.5 text-xs uppercase opacity-60">{{ locale.code }}</span>
          </button>
        </div>

        <div
          v-for="locale in editableLocales"
          v-show="activeLocale === locale.code || editableLocales.length === 1"
          :key="locale.code"
          class="space-y-3"
          role="tabpanel"
        >
          <p
            v-if="editableLocales.length === 1"
            class="text-sm font-medium text-slate-800 dark:text-gray-200"
          >
            {{ locale.native_name || locale.name }}
            <span class="ms-2 text-xs uppercase text-slate-400 dark:text-gray-500">{{ locale.code }}</span>
          </p>

          <div
            v-for="field in fields"
            :key="`${locale.code}-${field.key}`"
            class="space-y-1.5"
          >
            <Label :for="`${locale.code}-${field.key}`">{{ field.label }}</Label>
            <Textarea
              v-if="field.type === 'textarea'"
              :id="`${locale.code}-${field.key}`"
              :model-value="draft[locale.code]?.[field.key] || ''"
              rows="3"
              @update:model-value="onInput(locale.code, field.key, String($event))"
            />
            <Input
              v-else
              :id="`${locale.code}-${field.key}`"
              :model-value="draft[locale.code]?.[field.key] || ''"
              @update:model-value="onInput(locale.code, field.key, String($event))"
            />
          </div>
        </div>
      </template>

      <p v-else class="text-sm text-slate-500 dark:text-gray-400">
        Activate additional languages under Settings → Locales to manage translations.
      </p>
    </div>
  </div>
</template>
