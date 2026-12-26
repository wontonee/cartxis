<?php

use App\Models\User;
use Cartxis\Customer\Models\Customer;
use Cartxis\Customer\Models\CustomerGroup;
use Cartxis\Customer\Services\CustomerLoginService;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\Notification;

function customerLoginAdmin(): User
{
    return User::factory()->withoutTwoFactor()->create([
        'role' => 'admin',
        'is_active' => true,
    ]);
}

function customerLoginGroup(): CustomerGroup
{
    return CustomerGroup::query()->where('is_default', true)->first()
        ?? CustomerGroup::create([
            'name' => 'General',
            'code' => 'general-'.uniqid(),
            'color' => '#3B82F6',
            'is_default' => true,
            'status' => true,
            'order' => 1,
        ]);
}

test('storefront registration creates a linked customer profile', function () {
    customerLoginGroup();

    $this->post(route('register.store'), [
        'name' => 'Casey Shopper',
        'email' => 'casey@example.com',
        'password' => 'Password123!',
        'password_confirmation' => 'Password123!',
    ])->assertRedirect(route('shop.account.dashboard', absolute: false));

    $user = User::where('email', 'casey@example.com')->first();

    expect($user)->not->toBeNull()
        ->and($user->role)->toBe('customer');

    $this->assertDatabaseHas('customers', [
        'user_id' => $user->id,
        'email' => 'casey@example.com',
        'first_name' => 'Casey',
        'last_name' => 'Shopper',
        'is_guest' => false,
    ]);
});

test('api registration creates a linked customer profile', function () {
    customerLoginGroup();

    $this->postJson('/api/v1/auth/register', [
        'name' => 'Mobile Shopper',
        'email' => 'mobile@example.com',
        'password' => 'Password123!',
        'password_confirmation' => 'Password123!',
        'terms_accepted' => true,
    ])->assertCreated();

    $user = User::where('email', 'mobile@example.com')->first();

    $this->assertDatabaseHas('customers', [
        'user_id' => $user->id,
        'email' => 'mobile@example.com',
        'is_guest' => false,
    ]);
});

test('admin can set a customer password and the shopper can log in with it', function () {
    $group = customerLoginGroup();
    $user = User::factory()->withoutTwoFactor()->create([
        'name' => 'Riley Buyer',
        'email' => 'riley@example.com',
        'password' => 'OldPassword123!',
        'role' => 'customer',
        'is_active' => true,
    ]);

    $customer = app(CustomerLoginService::class)->ensureCustomerForUser($user);
    $customer->update(['customer_group_id' => $group->id]);

    $this->actingAs(customerLoginAdmin(), 'admin')
        ->put(route('admin.customers.password', $customer), [
            'password' => 'NewPassword123!',
            'password_confirmation' => 'NewPassword123!',
        ])
        ->assertRedirect();

    auth()->guard('admin')->logout();
    $this->flushSession();

    $this->post(route('login.store'), [
        'email' => 'riley@example.com',
        'password' => 'OldPassword123!',
    ])->assertSessionHasErrors('email');

    $this->post(route('login.store'), [
        'email' => 'riley@example.com',
        'password' => 'NewPassword123!',
    ])->assertRedirect(route('shop.account.dashboard', absolute: false));

    $this->assertAuthenticatedAs($user->fresh());
});

test('admin can create a login account for a guest customer', function () {
    $group = customerLoginGroup();
    $guest = Customer::create([
        'first_name' => 'Guest',
        'last_name' => 'Buyer',
        'email' => 'guest-login@example.com',
        'customer_group_id' => $group->id,
        'is_guest' => true,
        'is_active' => true,
    ]);

    $this->actingAs(customerLoginAdmin(), 'admin')
        ->post(route('admin.customers.login-account', $guest), [
            'password' => 'GuestPassword123!',
            'password_confirmation' => 'GuestPassword123!',
        ])
        ->assertRedirect();

    auth()->guard('admin')->logout();
    $this->flushSession();

    $guest->refresh();

    expect($guest->user_id)->not->toBeNull()
        ->and($guest->is_guest)->toBeFalse();

    $this->post(route('login.store'), [
        'email' => 'guest-login@example.com',
        'password' => 'GuestPassword123!',
    ])->assertRedirect(route('shop.account.dashboard', absolute: false));
});

test('admin can send a customer password reset email', function () {
    Notification::fake();

    $user = User::factory()->withoutTwoFactor()->create([
        'email' => 'reset-me@example.com',
        'role' => 'customer',
        'is_active' => true,
    ]);
    $customer = app(CustomerLoginService::class)->ensureCustomerForUser($user);

    $this->actingAs(customerLoginAdmin(), 'admin')
        ->post(route('admin.customers.password-reset', $customer))
        ->assertRedirect();

    Notification::assertSentTo($user, ResetPassword::class);
});

test('guests and shoppers cannot manage customer login from admin', function () {
    $user = User::factory()->withoutTwoFactor()->create([
        'role' => 'customer',
        'is_active' => true,
    ]);
    $customer = app(CustomerLoginService::class)->ensureCustomerForUser($user);

    $this->put(route('admin.customers.password', $customer), [
        'password' => 'NopePassword123!',
        'password_confirmation' => 'NopePassword123!',
    ])->assertRedirect(route('admin.login'));

    $this->actingAs($user, 'admin')
        ->put(route('admin.customers.password', $customer), [
            'password' => 'NopePassword123!',
            'password_confirmation' => 'NopePassword123!',
        ])
        ->assertRedirect(route('admin.login'));
});

test('backfill creates customers for existing storefront users', function () {
    $user = User::factory()->withoutTwoFactor()->create([
        'name' => 'Legacy User',
        'email' => 'legacy@example.com',
        'role' => 'customer',
        'is_active' => true,
    ]);

    expect(Customer::where('email', 'legacy@example.com')->exists())->toBeFalse();

    $created = app(CustomerLoginService::class)->backfillMissingCustomers();

    expect($created)->toBeGreaterThan(0);
    $this->assertDatabaseHas('customers', [
        'user_id' => $user->id,
        'email' => 'legacy@example.com',
        'is_guest' => false,
    ]);
});
