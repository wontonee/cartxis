<?php

namespace Cartxis\API\Http\Controllers\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use Cartxis\API\Helpers\ApiResponse;
use Cartxis\API\Http\Resources\UserResource;
use Cartxis\Customer\Services\CustomerLoginService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Validator;

class AuthController extends Controller
{
    /**
     * Register a new user.
     */
    public function register(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:255',
            'email' => 'required|email|unique:users,email',
            'password' => 'required|string|min:8|confirmed',
            'phone' => 'nullable|string|max:20',
            'terms_accepted' => 'required|accepted',
        ]);

        if ($validator->fails()) {
            return ApiResponse::validationError($validator);
        }

        $user = User::create([
            'name' => $request->name,
            'email' => $request->email,
            'password' => Hash::make($request->password),
            'phone' => $request->phone,
            'role' => 'customer',
        ]);

        app(CustomerLoginService::class)->ensureCustomerForUser($user);

        $token = $user->createToken(
            $request->device_name ?? config('cartxis-api.token.name')
        )->plainTextToken;

        return ApiResponse::success([
            'user' => new UserResource($user),
            'token' => $token,
            'token_type' => 'Bearer',
            'expires_in' => config('cartxis-api.token.expiration') * 60,
        ], 'Registration successful. Welcome to Cartxis!', 201);
    }

    /**
     * Login user.
     */
    public function login(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'email' => 'required|email',
            'password' => 'required|string',
            'device_name' => 'nullable|string|max:255',
            'remember_me' => 'nullable|boolean',
        ]);

        if ($validator->fails()) {
            return ApiResponse::validationError($validator);
        }

        $user = User::where('email', $request->email)->first();

        if (! $user || ! Hash::check($request->password, $user->password)) {
            return ApiResponse::error(
                'Invalid credentials',
                null,
                401,
                'INVALID_CREDENTIALS'
            );
        }

        if (! $user->is_active) {
            return ApiResponse::error(
                'This account has been deactivated.',
                null,
                403,
                'ACCOUNT_INACTIVE'
            );
        }

        $tokenName = $request->device_name ?? config('cartxis-api.token.name');
        $token = $user->createToken($tokenName)->plainTextToken;

        return ApiResponse::success([
            'user' => new UserResource($user),
            'token' => $token,
            'token_type' => 'Bearer',
            'expires_in' => config('cartxis-api.token.expiration') * 60,
        ], 'Login successful');
    }

    /**
     * Logout user (revoke current token).
     */
    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()->delete();

        return ApiResponse::success(null, 'Logged out successfully');
    }

    /**
     * Get authenticated user details.
     */
    public function me(Request $request)
    {
        return ApiResponse::success(
            new UserResource($request->user()),
            'User details retrieved'
        );
    }

    /**
     * Update user profile.
     */
    public function updateProfile(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'name' => 'nullable|string|max:255',
            'phone' => 'nullable|string|max:20',
            'date_of_birth' => 'nullable|date',
            'gender' => 'nullable|in:male,female,other',
        ]);

        if ($validator->fails()) {
            return ApiResponse::validationError($validator);
        }

        $user = $request->user();
        $user->update($request->only(['name', 'phone', 'date_of_birth', 'gender']));

        return ApiResponse::success(
            new UserResource($user),
            'Profile updated successfully'
        );
    }

    /**
     * Change password.
     */
    public function changePassword(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'current_password' => 'required|string',
            'password' => 'required|string|min:8|confirmed',
        ]);

        if ($validator->fails()) {
            return ApiResponse::validationError($validator);
        }

        $user = $request->user();

        if (! Hash::check($request->current_password, $user->password)) {
            return ApiResponse::error(
                'Current password is incorrect',
                null,
                400,
                'INVALID_PASSWORD'
            );
        }

        $user->update([
            'password' => Hash::make($request->password),
        ]);

        // Revoke all other tokens
        $user->tokens()->where('id', '!=', $request->user()->currentAccessToken()->id)->delete();

        return ApiResponse::success(null, 'Password changed successfully');
    }

    /**
     * Upload avatar.
     */
    public function uploadAvatar(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'avatar' => 'required|image|max:'.config('cartxis-api.uploads.avatar.max_size'),
        ]);

        if ($validator->fails()) {
            return ApiResponse::validationError($validator);
        }

        $user = $request->user();

        if ($request->hasFile('avatar')) {
            // Delete old avatar if exists
            if ($user->avatar) {
                \Storage::disk('public')->delete($user->avatar);
            }

            $path = $request->file('avatar')->store('avatars', 'public');
            $user->update(['avatar' => $path]);
        }

        return ApiResponse::success([
            'avatar_url' => $user->avatar ? \Storage::url($user->avatar) : null,
        ], 'Avatar uploaded successfully');
    }

    /**
     * Forgot password - send reset link.
     */
    public function forgotPassword(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'email' => 'required|email',
        ]);

        if ($validator->fails()) {
            return ApiResponse::validationError($validator);
        }

        $user = User::where('email', $request->email)->first();

        if (! $user) {
            return ApiResponse::error(
                'No account found with this email',
                null,
                404,
                'USER_NOT_FOUND'
            );
        }

        $status = Password::sendResetLink($request->only('email'));

        if ($status !== Password::RESET_LINK_SENT) {
            return ApiResponse::error(
                'Unable to send password reset link. Please try again.',
                null,
                500,
                'RESET_LINK_FAILED'
            );
        }

        return ApiResponse::success(
            null,
            'Password reset link sent to your email'
        );
    }

    /**
     * Reset password.
     */
    public function resetPassword(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'email' => 'required|email',
            'token' => 'required|string',
            'password' => 'required|string|min:8|confirmed',
        ]);

        if ($validator->fails()) {
            return ApiResponse::validationError($validator);
        }

        $status = Password::reset(
            $request->only('email', 'token', 'password', 'password_confirmation'),
            function ($user, $password) {
                $user->forceFill(['password' => Hash::make($password)])->save();
            }
        );

        if ($status !== Password::PASSWORD_RESET) {
            return ApiResponse::error(
                'Invalid or expired password reset token.',
                null,
                422,
                'INVALID_RESET_TOKEN'
            );
        }

        return ApiResponse::success(null, 'Password reset successfully');
    }

    /**
     * Refresh token.
     */
    public function refreshToken(Request $request)
    {
        $user = $request->user();

        // Revoke current token
        $request->user()->currentAccessToken()->delete();

        // Create new token
        $token = $user->createToken(
            $request->device_name ?? config('cartxis-api.token.name')
        )->plainTextToken;

        return ApiResponse::success([
            'token' => $token,
            'token_type' => 'Bearer',
            'expires_in' => config('cartxis-api.token.expiration') * 60,
        ], 'Token refreshed successfully');
    }

    /**
     * Permanently delete the authenticated user's account.
     *
     * Requires the user's current password for confirmation.
     * All tokens are revoked and the avatar file is removed before deletion.
     */
    public function deleteAccount(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'password' => 'required|string',
        ]);

        if ($validator->fails()) {
            return ApiResponse::validationError($validator);
        }

        $user = $request->user();

        if (! Hash::check($request->password, $user->password)) {
            return ApiResponse::error(
                'Password is incorrect',
                null,
                400,
                'INVALID_PASSWORD'
            );
        }

        // Revoke all tokens before deletion
        $user->tokens()->delete();

        // Remove avatar file from storage
        if ($user->avatar) {
            \Storage::disk('public')->delete($user->avatar);
        }

        $user->delete();

        return ApiResponse::success(null, 'Account deleted successfully');
    }
}
