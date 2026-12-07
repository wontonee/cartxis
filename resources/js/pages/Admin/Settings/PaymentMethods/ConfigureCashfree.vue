<script setup lang="ts">
import { ref, computed } from 'vue'
import { Head, useForm, usePage, Link } from '@inertiajs/vue3'
import AdminLayout from '@/layouts/AdminLayout.vue'

interface PaymentMethod {
  id: number
  code: string
  name: string
  description: string
  type: string
  is_active: boolean
  is_default: boolean
  sort_order: number
  instructions: string
  configuration: Record<string, any>
  created_at: string
  updated_at: string
}

const props = defineProps<{
  method: PaymentMethod
}>()

const page = usePage()
const errors = computed(() => page.props.errors as Record<string, string>)

const form = useForm({
  name: props.method.name || 'Cashfree',
  description: props.method.description || '',
  instructions: props.method.instructions || '',
  configuration: {
    mode: props.method.configuration?.mode || 'test',
    test_app_id: props.method.configuration?.test_app_id || '',
    test_secret_key: props.method.configuration?.test_secret_key || '',
    app_id: props.method.configuration?.app_id || '',
    secret_key: props.method.configuration?.secret_key || '',
    currency: props.method.configuration?.currency || 'INR',
  },
})

const isTest = computed(() => form.configuration.mode === 'test')

const webhookUrl = computed(() => `${window.location.origin}/webhooks/cashfree`)
const copied = ref(false)

const copyWebhookUrl = async () => {
  try {
    await navigator.clipboard.writeText(webhookUrl.value)
    copied.value = true
    setTimeout(() => (copied.value = false), 2000)
  } catch {
    copied.value = false
  }
}

const save = () => {
  form.post(`/admin/settings/payment-methods/cashfree/save`, {
    preserveScroll: true,
  })
}

const inputClass = (error?: string) => [
  'w-full px-3 py-2 border rounded-lg bg-white dark:bg-gray-700 text-gray-900 dark:text-white placeholder-gray-400 dark:placeholder-gray-500 focus:ring-2 focus:ring-blue-500 focus:border-transparent font-mono text-sm',
  error ? 'border-red-500' : 'border-gray-300 dark:border-gray-600',
]
</script>

<template>
  <AdminLayout title="Payment Methods - Cashfree">
    <Head title="Configure Cashfree" />

    <div>
      <!-- Page Header -->
      <div class="mb-6">
        <div class="flex items-center justify-between mb-6">
          <div>
            <h1 class="text-2xl md:text-3xl text-gray-800 dark:text-white font-bold">Cashfree Configuration</h1>
            <p class="text-sm text-gray-600 dark:text-gray-400 mt-1">Configure Cashfree Payments gateway settings</p>
          </div>
          <Link
            href="/admin/settings/payment-methods"
            class="inline-flex items-center px-4 py-2 border border-gray-300 dark:border-gray-600 rounded-md shadow-sm text-sm font-medium text-gray-700 dark:text-gray-300 bg-white dark:bg-gray-800 hover:bg-gray-50 dark:hover:bg-gray-700 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-blue-500"
          >
            <svg class="w-4 h-4 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
              <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 19l-7-7m0 0l7-7m-7 7h18" />
            </svg>
            Back to Payment Methods
          </Link>
        </div>
      </div>

      <!-- Configuration Form -->
      <form @submit.prevent="save" class="bg-white dark:bg-gray-800 rounded-lg shadow-sm border border-gray-200 dark:border-gray-700">
        <!-- Basic Information -->
        <div class="p-6 border-b border-gray-200 dark:border-gray-700">
          <h2 class="text-lg font-semibold text-gray-900 dark:text-white mb-4">Basic Information</h2>

          <div class="space-y-4">
            <div>
              <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-2">
                Method Name <span class="text-red-500">*</span>
              </label>
              <input
                v-model="form.name"
                type="text"
                :class="['w-full px-3 py-2 border rounded-lg bg-white dark:bg-gray-700 text-gray-900 dark:text-white placeholder-gray-400 dark:placeholder-gray-500 focus:ring-2 focus:ring-blue-500 focus:border-transparent', errors.name ? 'border-red-500' : 'border-gray-300 dark:border-gray-600']"
                placeholder="Cashfree"
              />
              <p v-if="errors.name" class="mt-1 text-sm text-red-600">{{ errors.name }}</p>
            </div>

            <div>
              <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-2">Description</label>
              <textarea
                v-model="form.description"
                rows="3"
                class="w-full px-3 py-2 border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-700 text-gray-900 dark:text-white placeholder-gray-400 dark:placeholder-gray-500 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-transparent"
                placeholder="Describe this payment method..."
              ></textarea>
            </div>

            <div>
              <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-2">Customer Instructions</label>
              <textarea
                v-model="form.instructions"
                rows="3"
                class="w-full px-3 py-2 border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-700 text-gray-900 dark:text-white placeholder-gray-400 dark:placeholder-gray-500 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-transparent"
                placeholder="Instructions shown to customers at checkout..."
              ></textarea>
            </div>
          </div>
        </div>

        <!-- Environment + API keys -->
        <div class="p-6 border-b border-gray-200 dark:border-gray-700">
          <h2 class="text-lg font-semibold text-gray-900 dark:text-white mb-4">Environment Mode</h2>

          <div class="flex items-center gap-4 mb-6">
            <label
              class="relative flex items-center gap-3 px-4 py-3 border-2 rounded-lg cursor-pointer transition-all"
              :class="isTest ? 'border-amber-500 bg-amber-50 dark:bg-amber-900/20' : 'border-gray-200 dark:border-gray-600'"
            >
              <input v-model="form.configuration.mode" type="radio" value="test" class="sr-only" />
              <div class="w-4 h-4 rounded-full border-2 flex items-center justify-center" :class="isTest ? 'border-amber-500' : 'border-gray-300'">
                <div v-if="isTest" class="w-2 h-2 rounded-full bg-amber-500"></div>
              </div>
              <div>
                <div class="text-sm font-semibold" :class="isTest ? 'text-amber-700 dark:text-amber-400' : 'text-gray-700 dark:text-gray-300'">Test Mode</div>
                <div class="text-xs text-gray-500">Cashfree sandbox - no real money</div>
              </div>
            </label>
            <label
              class="relative flex items-center gap-3 px-4 py-3 border-2 rounded-lg cursor-pointer transition-all"
              :class="!isTest ? 'border-green-500 bg-green-50 dark:bg-green-900/20' : 'border-gray-200 dark:border-gray-600'"
            >
              <input v-model="form.configuration.mode" type="radio" value="production" class="sr-only" />
              <div class="w-4 h-4 rounded-full border-2 flex items-center justify-center" :class="!isTest ? 'border-green-500' : 'border-gray-300'">
                <div v-if="!isTest" class="w-2 h-2 rounded-full bg-green-500"></div>
              </div>
              <div>
                <div class="text-sm font-semibold" :class="!isTest ? 'text-green-700 dark:text-green-400' : 'text-gray-700 dark:text-gray-300'">Production Mode</div>
                <div class="text-xs text-gray-500">Live credentials for real transactions</div>
              </div>
            </label>
          </div>

          <div v-if="isTest" class="bg-amber-50 dark:bg-amber-900/30 border border-amber-200 dark:border-amber-800 rounded-lg p-4 mb-6">
            <p class="text-sm text-amber-800 dark:text-amber-200">
              <strong>⚠ Test Mode Active:</strong> Requests go to <code class="bg-amber-100 dark:bg-amber-800 px-1 rounded">sandbox.cashfree.com</code>. Use the <em>Test</em> App ID and Secret Key from your Cashfree dashboard.
            </p>
          </div>
          <div v-else class="bg-green-50 dark:bg-green-900/30 border border-green-200 dark:border-green-800 rounded-lg p-4 mb-6">
            <p class="text-sm text-green-800 dark:text-green-200">
              <strong>✓ Production Mode:</strong> Real charges will be processed via <code class="bg-green-100 dark:bg-green-800 px-1 rounded">api.cashfree.com</code>. Your Cashfree account must be activated for live payments.
            </p>
          </div>

          <h2 class="text-lg font-semibold text-gray-900 dark:text-white mb-4">{{ isTest ? 'Test' : 'Production' }} API Keys</h2>

          <div class="bg-blue-50 dark:bg-blue-900/30 border border-blue-200 dark:border-blue-800 rounded-lg p-4 mb-4">
            <p class="text-sm text-blue-900 dark:text-blue-200">
              <strong>Get your keys:</strong> Log in to the
              <a href="https://merchant.cashfree.com/merchants/pg/developers/api-keys" target="_blank" class="underline">Cashfree Merchant Dashboard</a>
              → Payment Gateway → Developers → API Keys (switch to {{ isTest ? 'Test' : 'Production' }}).
            </p>
          </div>

          <div class="space-y-4">
            <template v-if="isTest">
              <div>
                <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-2">
                  Test App ID <span class="text-red-500">*</span>
                </label>
                <input
                  v-model="form.configuration.test_app_id"
                  type="text"
                  :class="inputClass(errors['configuration.test_app_id'])"
                  placeholder="TEST1234567890abcdef"
                  autocomplete="off"
                />
                <p v-if="errors['configuration.test_app_id']" class="mt-1 text-sm text-red-600">{{ errors['configuration.test_app_id'] }}</p>
              </div>
              <div>
                <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-2">
                  Test Secret Key <span class="text-red-500">*</span>
                </label>
                <input
                  v-model="form.configuration.test_secret_key"
                  type="password"
                  :class="inputClass(errors['configuration.test_secret_key'])"
                  placeholder="cfsk_ma_test_..."
                  autocomplete="new-password"
                />
                <p v-if="errors['configuration.test_secret_key']" class="mt-1 text-sm text-red-600">{{ errors['configuration.test_secret_key'] }}</p>
              </div>
            </template>

            <template v-else>
              <div>
                <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-2">
                  Live App ID <span class="text-red-500">*</span>
                </label>
                <input
                  v-model="form.configuration.app_id"
                  type="text"
                  :class="inputClass(errors['configuration.app_id'])"
                  placeholder="Your live App ID"
                  autocomplete="off"
                />
                <p v-if="errors['configuration.app_id']" class="mt-1 text-sm text-red-600">{{ errors['configuration.app_id'] }}</p>
              </div>
              <div>
                <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-2">
                  Live Secret Key <span class="text-red-500">*</span>
                </label>
                <input
                  v-model="form.configuration.secret_key"
                  type="password"
                  :class="inputClass(errors['configuration.secret_key'])"
                  placeholder="cfsk_ma_prod_..."
                  autocomplete="new-password"
                />
                <p v-if="errors['configuration.secret_key']" class="mt-1 text-sm text-red-600">{{ errors['configuration.secret_key'] }}</p>
              </div>
            </template>

            <!-- Currency -->
            <div>
              <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-2">
                Currency <span class="text-red-500">*</span>
              </label>
              <select
                v-model="form.configuration.currency"
                class="w-full px-3 py-2 border border-gray-300 dark:border-gray-600 rounded-lg bg-white dark:bg-gray-700 text-gray-900 dark:text-white focus:ring-2 focus:ring-blue-500 focus:border-transparent"
              >
                <option value="INR">Indian Rupee (INR)</option>
              </select>
              <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">Cashfree settles in INR. Minimum order amount is ₹1.00.</p>
            </div>
          </div>
        </div>

        <!-- Webhook -->
        <div class="p-6 border-b border-gray-200 dark:border-gray-700">
          <h2 class="text-lg font-semibold text-gray-900 dark:text-white mb-4">Webhook</h2>

          <p class="text-sm text-gray-600 dark:text-gray-300 mb-3">
            Add this URL in your Cashfree dashboard under <strong>Developers → Webhooks</strong> and enable
            <em>Payment Success</em>, <em>Payment Failed</em>, <em>User Dropped</em> and <em>Refund Status</em> events.
            Webhooks confirm orders even if the customer closes the browser before returning to your store.
          </p>

          <div class="flex items-center gap-2">
            <input
              :value="webhookUrl"
              type="text"
              readonly
              class="flex-1 px-3 py-2 border border-gray-300 dark:border-gray-600 rounded-lg bg-gray-50 dark:bg-gray-900 text-gray-700 dark:text-gray-300 font-mono text-sm"
            />
            <button
              type="button"
              @click="copyWebhookUrl"
              class="px-3 py-2 text-sm font-medium border border-gray-300 dark:border-gray-600 rounded-lg text-gray-700 dark:text-gray-200 bg-white dark:bg-gray-800 hover:bg-gray-50 dark:hover:bg-gray-700"
            >
              {{ copied ? 'Copied!' : 'Copy' }}
            </button>
          </div>
          <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">
            Webhooks are signed with your {{ isTest ? 'Test' : 'Live' }} Secret Key and verified automatically. Cashfree requires an HTTPS URL for live webhooks.
          </p>
        </div>

        <!-- Supported methods -->
        <div class="p-6 border-b border-gray-200 dark:border-gray-700">
          <h2 class="text-lg font-semibold text-gray-900 dark:text-white mb-4">Supported Payment Methods</h2>
          <div class="bg-green-50 dark:bg-green-900/30 border border-green-200 dark:border-green-800 rounded-lg p-4">
            <p class="text-sm text-green-900 dark:text-green-200 mb-2">
              <strong>Cashfree Checkout offers multiple payment methods:</strong>
            </p>
            <ul class="text-sm text-green-800 dark:text-green-300 space-y-1 ml-4 list-disc">
              <li>UPI (intent, QR and collect)</li>
              <li>Credit &amp; Debit Cards (Visa, Mastercard, RuPay, Amex)</li>
              <li>Net Banking (all major Indian banks)</li>
              <li>Wallets and Pay Later</li>
              <li>EMI and Cardless EMI</li>
            </ul>
            <p class="text-xs text-green-700 dark:text-green-400 mt-2">Available methods depend on what is enabled on your Cashfree account.</p>
          </div>
        </div>

        <div class="p-6 border-b border-gray-200 dark:border-gray-700">
          <div class="bg-blue-50 dark:bg-blue-900/30 border border-blue-200 dark:border-blue-800 rounded-lg p-4">
            <p class="text-sm text-blue-900 dark:text-blue-200">
              <strong>Payment Processing:</strong> Customers are taken to Cashfree's secure checkout to pay, then returned to your store. Card and bank details never touch your server.
            </p>
          </div>
        </div>

        <!-- Submit -->
        <div class="p-6 bg-gray-50 dark:bg-gray-900/50 border-t border-gray-200 dark:border-gray-700 flex justify-end">
          <button
            type="submit"
            :disabled="form.processing"
            class="inline-flex items-center px-4 py-2 bg-blue-600 border border-transparent rounded-lg font-semibold text-xs text-white uppercase tracking-widest hover:bg-blue-700 focus:bg-blue-700 active:bg-blue-900 focus:outline-none focus:ring-2 focus:ring-blue-500 focus:ring-offset-2 transition ease-in-out duration-150 disabled:opacity-50 disabled:cursor-not-allowed"
          >
            {{ form.processing ? 'Saving...' : 'Save Configuration' }}
          </button>
        </div>
      </form>
    </div>
  </AdminLayout>
</template>

<style scoped>
code {
  font-family: 'Courier New', monospace;
  font-size: 12px;
}
</style>
