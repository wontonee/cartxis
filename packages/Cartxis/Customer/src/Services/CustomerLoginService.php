<?php

declare(strict_types=1);

namespace Cartxis\Customer\Services;

use App\Models\User;
use Cartxis\Customer\Models\Customer;
use Cartxis\Customer\Models\CustomerGroup;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;

class CustomerLoginService
{
    /**
     * Ensure a storefront user has a matching Customer profile.
     */
    public function ensureCustomerForUser(User $user): ?Customer
    {
        if ($user->role === null) {
            $user->refresh();
        }

        if ($user->role !== 'customer') {
            return $user->customer;
        }

        return DB::transaction(function () use ($user) {
            $existing = Customer::query()->where('user_id', $user->id)->first();
            if ($existing) {
                $this->syncCustomerFromUser($existing, $user);

                return $existing->fresh();
            }

            [$firstName, $lastName] = $this->splitName($user->name);

            $customer = Customer::query()
                ->where('email', $user->email)
                ->where('is_guest', false)
                ->first();

            if (! $customer) {
                $customer = Customer::query()
                    ->where('email', $user->email)
                    ->where('is_guest', true)
                    ->first();
            }

            if ($customer) {
                if ($customer->user_id && (int) $customer->user_id !== (int) $user->id) {
                    throw ValidationException::withMessages([
                        'email' => 'This email is already linked to another login account.',
                    ]);
                }

                $customer->update([
                    'user_id' => $user->id,
                    'first_name' => $customer->first_name ?: $firstName,
                    'last_name' => $customer->last_name ?: $lastName,
                    'phone' => $customer->phone ?: $user->phone,
                    'is_guest' => false,
                    'is_active' => (bool) $user->is_active,
                    'is_verified' => $customer->is_verified || $user->email_verified_at !== null,
                ]);

                return $customer->fresh();
            }

            return Customer::create([
                'user_id' => $user->id,
                'first_name' => $firstName,
                'last_name' => $lastName,
                'email' => $user->email,
                'phone' => $user->phone,
                'customer_group_id' => $this->defaultGroupId(),
                'is_active' => (bool) $user->is_active,
                'is_verified' => $user->email_verified_at !== null,
                'is_guest' => false,
            ]);
        });
    }

    /**
     * Create or link a login account for an existing customer.
     */
    public function createLoginAccount(Customer $customer, string $password): User
    {
        $this->assertNotAdminLinked($customer);

        if ($customer->user_id) {
            throw ValidationException::withMessages([
                'password' => 'This customer already has a login account.',
            ]);
        }

        return DB::transaction(function () use ($customer, $password) {
            $user = User::query()->where('email', $customer->email)->first();

            if ($user) {
                if ($user->role === 'admin') {
                    throw ValidationException::withMessages([
                        'email' => 'This email belongs to an admin account and cannot be used as a customer login.',
                    ]);
                }

                $linked = Customer::query()
                    ->where('user_id', $user->id)
                    ->where('id', '!=', $customer->id)
                    ->exists();

                if ($linked) {
                    throw ValidationException::withMessages([
                        'email' => 'This email is already linked to another customer.',
                    ]);
                }

                $user->update([
                    'name' => trim($customer->first_name.' '.$customer->last_name),
                    'password' => $password,
                    'is_active' => (bool) $customer->is_active,
                    'phone' => $customer->phone ?: $user->phone,
                ]);
            } else {
                $user = User::create([
                    'name' => trim($customer->first_name.' '.$customer->last_name),
                    'email' => $customer->email,
                    'password' => $password,
                    'role' => 'customer',
                    'is_active' => (bool) $customer->is_active,
                    'phone' => $customer->phone,
                    'email_verified_at' => $customer->is_verified ? now() : null,
                ]);
            }

            $customer->update([
                'user_id' => $user->id,
                'is_guest' => false,
            ]);

            return $user->fresh();
        });
    }

    public function setPassword(Customer $customer, string $password): void
    {
        $user = $this->requireCustomerUser($customer);
        $user->update(['password' => $password]);
    }

    public function sendPasswordReset(Customer $customer): void
    {
        $user = $this->requireCustomerUser($customer);

        $status = Password::sendResetLink(['email' => $user->email]);

        if ($status !== Password::RESET_LINK_SENT) {
            throw ValidationException::withMessages([
                'email' => 'Unable to send the password reset email. Please try again.',
            ]);
        }
    }

    public function setLoginStatus(Customer $customer, bool $active): void
    {
        $user = $this->requireCustomerUser($customer);

        DB::transaction(function () use ($customer, $user, $active) {
            $user->update(['is_active' => $active]);
            $customer->update(['is_active' => $active]);
        });
    }

    /**
     * Keep the linked login account in sync after a customer profile update.
     */
    public function syncUserFromCustomer(Customer $customer): void
    {
        if (! $customer->user_id) {
            return;
        }

        $user = $customer->user()->first();
        if (! $user || $user->role !== 'customer') {
            return;
        }

        $emailTaken = User::query()
            ->where('email', $customer->email)
            ->where('id', '!=', $user->id)
            ->exists();

        if ($emailTaken) {
            throw ValidationException::withMessages([
                'email' => 'This email is already used by another login account.',
            ]);
        }

        $user->update([
            'name' => trim($customer->first_name.' '.$customer->last_name),
            'email' => $customer->email,
            'phone' => $customer->phone,
            'is_active' => (bool) $customer->is_active,
            'email_verified_at' => $customer->is_verified
                ? ($user->email_verified_at ?? now())
                : $user->email_verified_at,
        ]);
    }

    /**
     * Create Customer rows for existing storefront users that never received one.
     */
    public function backfillMissingCustomers(): int
    {
        $created = 0;

        User::query()
            ->where('role', 'customer')
            ->orderBy('id')
            ->each(function (User $user) use (&$created) {
                $before = Customer::query()->where('user_id', $user->id)->exists()
                    || Customer::query()->where('email', $user->email)->exists();

                $this->ensureCustomerForUser($user);

                if (! $before) {
                    $created++;
                }
            });

        return $created;
    }

    /**
     * @return array{0: string, 1: string}
     */
    public function splitName(?string $name): array
    {
        $name = trim((string) $name);
        $parts = preg_split('/\s+/', $name, 2) ?: [];

        return [
            $parts[0] !== '' ? $parts[0] : 'Customer',
            $parts[1] ?? 'User',
        ];
    }

    private function syncCustomerFromUser(Customer $customer, User $user): void
    {
        [$firstName, $lastName] = $this->splitName($user->name);

        $customer->update([
            'email' => $user->email,
            'first_name' => $customer->first_name ?: $firstName,
            'last_name' => $customer->last_name ?: $lastName,
            'phone' => $customer->phone ?: $user->phone,
            'is_guest' => false,
        ]);
    }

    private function requireCustomerUser(Customer $customer): User
    {
        $this->assertNotAdminLinked($customer);

        $user = $customer->user;
        if (! $user || $user->role !== 'customer') {
            throw ValidationException::withMessages([
                'customer' => 'This customer does not have a login account.',
            ]);
        }

        return $user;
    }

    private function assertNotAdminLinked(Customer $customer): void
    {
        if ($customer->user && $customer->user->role === 'admin') {
            throw ValidationException::withMessages([
                'customer' => 'Admin login accounts cannot be managed from Customers.',
            ]);
        }
    }

    private function defaultGroupId(): ?int
    {
        return CustomerGroup::query()->where('is_default', true)->value('id')
            ?? CustomerGroup::query()->orderBy('id')->value('id');
    }
}
