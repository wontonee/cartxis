<?php

declare(strict_types=1);

namespace Cartxis\Customer\Http\Controllers;

use App\Http\Controllers\Controller;
use Cartxis\Customer\Models\Customer;
use Cartxis\Customer\Services\CustomerLoginService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rules\Password;

class CustomerLoginController extends Controller
{
    public function __construct(
        protected CustomerLoginService $loginService
    ) {}

    public function store(Request $request, Customer $customer): RedirectResponse
    {
        $validated = $request->validate([
            'password' => ['required', 'confirmed', Password::defaults()],
        ]);

        $customer->load('user');
        $this->loginService->createLoginAccount($customer, $validated['password']);

        return back()->with('success', 'Login account created successfully.');
    }

    public function updatePassword(Request $request, Customer $customer): RedirectResponse
    {
        $validated = $request->validate([
            'password' => ['required', 'confirmed', Password::defaults()],
        ]);

        $customer->load('user');
        $this->loginService->setPassword($customer, $validated['password']);

        return back()->with('success', 'Customer password updated successfully.');
    }

    public function sendReset(Customer $customer): RedirectResponse
    {
        $customer->load('user');
        $this->loginService->sendPasswordReset($customer);

        return back()->with('success', 'Password reset email sent.');
    }

    public function updateStatus(Request $request, Customer $customer): RedirectResponse
    {
        $validated = $request->validate([
            'is_active' => ['required', 'boolean'],
        ]);

        $customer->load('user');
        $this->loginService->setLoginStatus($customer, (bool) $validated['is_active']);

        return back()->with('success', $validated['is_active']
            ? 'Customer login enabled.'
            : 'Customer login disabled.');
    }
}
