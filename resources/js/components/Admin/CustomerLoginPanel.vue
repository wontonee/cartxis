<script setup lang="ts">
import { computed } from 'vue';
import { useForm, usePage } from '@inertiajs/vue3';

interface LoginCustomer {
    id: number;
    email: string;
    is_guest: boolean;
    can_login?: boolean;
    login_active?: boolean | null;
    email_verified?: boolean;
    user_id?: number | null;
}

const props = defineProps<{
    customer: LoginCustomer;
}>();

const page = usePage();
const flash = computed(() => (page.props.flash as { success?: string | null; error?: string | null } | undefined) ?? {});

const passwordForm = useForm({
    password: '',
    password_confirmation: '',
});

const createForm = useForm({
    password: '',
    password_confirmation: '',
});

const statusForm = useForm({
    is_active: !(props.customer.login_active === false),
});

const resetForm = useForm({});

const loginLabel = computed(() => {
    if (props.customer.can_login) {
        return props.customer.login_active === false ? 'Login disabled' : 'Can login';
    }

    return props.customer.is_guest ? 'Guest' : 'No login';
});

const setPassword = () => {
    passwordForm.put(`/admin/customers/${props.customer.id}/password`, {
        preserveScroll: true,
        onSuccess: () => passwordForm.reset(),
    });
};

const createLogin = () => {
    createForm.post(`/admin/customers/${props.customer.id}/login-account`, {
        preserveScroll: true,
        onSuccess: () => createForm.reset(),
    });
};

const sendReset = () => {
    resetForm.post(`/admin/customers/${props.customer.id}/password-reset`, {
        preserveScroll: true,
    });
};

const toggleLogin = () => {
    const nextActive = props.customer.login_active === false;
    statusForm.is_active = nextActive;
    statusForm.put(`/admin/customers/${props.customer.id}/login-status`, {
        preserveScroll: true,
    });
};
</script>

<template>
    <div class="bg-white rounded-lg shadow-sm p-6">
        <div class="flex items-start justify-between gap-4 mb-4">
            <div>
                <h2 class="text-lg font-medium text-gray-900">Login account</h2>
                <p class="mt-1 text-sm text-gray-500">Manage the storefront login for this customer.</p>
            </div>
            <span
                class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium"
                :class="customer.can_login
                    ? (customer.login_active === false ? 'bg-red-100 text-red-800' : 'bg-green-100 text-green-800')
                    : 'bg-gray-100 text-gray-700'"
            >
                {{ loginLabel }}
            </span>
        </div>

        <div v-if="flash.success" class="mb-4 rounded-lg border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-800">
            {{ flash.success }}
        </div>
        <div v-if="flash.error" class="mb-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
            {{ flash.error }}
        </div>

        <dl class="grid grid-cols-1 md:grid-cols-3 gap-4 mb-6">
            <div>
                <dt class="text-sm font-medium text-gray-500">Login email</dt>
                <dd class="mt-1 text-sm text-gray-900">{{ customer.email }}</dd>
            </div>
            <div>
                <dt class="text-sm font-medium text-gray-500">Login status</dt>
                <dd class="mt-1 text-sm text-gray-900">
                    {{ customer.can_login ? (customer.login_active === false ? 'Disabled' : 'Enabled') : 'No login account' }}
                </dd>
            </div>
            <div>
                <dt class="text-sm font-medium text-gray-500">Email verified</dt>
                <dd class="mt-1 text-sm text-gray-900">{{ customer.email_verified ? 'Verified' : 'Not verified' }}</dd>
            </div>
        </dl>

        <div v-if="customer.can_login" class="space-y-6">
            <form class="space-y-4" @submit.prevent="setPassword">
                <h3 class="text-sm font-medium text-gray-900">Set a new password</h3>
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">New password</label>
                        <input
                            v-model="passwordForm.password"
                            type="password"
                            autocomplete="new-password"
                            class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500"
                            :class="{ 'border-red-500': passwordForm.errors.password }"
                        />
                        <div v-if="passwordForm.errors.password" class="text-red-600 text-sm mt-1">{{ passwordForm.errors.password }}</div>
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">Confirm password</label>
                        <input
                            v-model="passwordForm.password_confirmation"
                            type="password"
                            autocomplete="new-password"
                            class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500"
                        />
                    </div>
                </div>
                <div class="flex flex-wrap gap-3">
                    <button
                        type="submit"
                        :disabled="passwordForm.processing"
                        class="px-4 py-2 text-sm font-medium text-white bg-blue-600 rounded-lg hover:bg-blue-700 disabled:opacity-50"
                    >
                        {{ passwordForm.processing ? 'Updating...' : 'Update password' }}
                    </button>
                    <button
                        type="button"
                        :disabled="resetForm.processing"
                        class="px-4 py-2 text-sm font-medium text-gray-700 bg-white border border-gray-300 rounded-lg hover:bg-gray-50 disabled:opacity-50"
                        @click="sendReset"
                    >
                        {{ resetForm.processing ? 'Sending...' : 'Send password reset email' }}
                    </button>
                    <button
                        type="button"
                        :disabled="statusForm.processing"
                        class="px-4 py-2 text-sm font-medium rounded-lg disabled:opacity-50"
                        :class="customer.login_active === false
                            ? 'text-white bg-green-600 hover:bg-green-700'
                            : 'text-white bg-red-600 hover:bg-red-700'"
                        @click="toggleLogin"
                    >
                        {{ customer.login_active === false ? 'Enable login' : 'Disable login' }}
                    </button>
                </div>
                <div v-if="statusForm.errors.is_active" class="text-red-600 text-sm">{{ statusForm.errors.is_active }}</div>
                <div v-if="resetForm.errors.email" class="text-red-600 text-sm">{{ resetForm.errors.email }}</div>
            </form>
        </div>

        <form v-else class="space-y-4" @submit.prevent="createLogin">
            <h3 class="text-sm font-medium text-gray-900">Create login account</h3>
            <p class="text-sm text-gray-500">
                Give this {{ customer.is_guest ? 'guest' : 'customer' }} a storefront login. They will be able to sign in with this email.
            </p>
            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">Password</label>
                    <input
                        v-model="createForm.password"
                        type="password"
                        autocomplete="new-password"
                        class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500"
                        :class="{ 'border-red-500': createForm.errors.password }"
                    />
                    <div v-if="createForm.errors.password" class="text-red-600 text-sm mt-1">{{ createForm.errors.password }}</div>
                </div>
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">Confirm password</label>
                    <input
                        v-model="createForm.password_confirmation"
                        type="password"
                        autocomplete="new-password"
                        class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500"
                    />
                </div>
            </div>
            <div v-if="createForm.errors.email" class="text-red-600 text-sm">{{ createForm.errors.email }}</div>
            <button
                type="submit"
                :disabled="createForm.processing"
                class="px-4 py-2 text-sm font-medium text-white bg-blue-600 rounded-lg hover:bg-blue-700 disabled:opacity-50"
            >
                {{ createForm.processing ? 'Creating...' : 'Create login account' }}
            </button>
        </form>
    </div>
</template>
