<?php

declare(strict_types=1);

namespace App\Services\Accounts;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Throwable;

/**
 * Create a customer-level User account when a guest ticks "create account"
 * on the booking or checkout form, and email them a set-your-password link.
 *
 * Silent no-op when the email is already registered — we never surprise
 * someone who already has an account with a password reset they didn't
 * request. They can log in normally and see their booking/order via the
 * Dashboard link in the nav.
 */
final class CreateCustomerAccount
{
    /**
     * @return User|null the newly created user, or null when the email was
     *                   already registered (or creation failed silently)
     */
    public function createIfNew(string $email, string $fullName): ?User
    {
        $email = mb_strtolower(trim($email));

        if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return null;
        }

        if (User::query()->where('email', $email)->exists()) {
            return null;
        }

        try {
            $user = User::query()->create([
                'name' => $fullName !== '' ? $fullName : $email,
                'email' => $email,
                // A random long password they can't guess and never need.
                // The password-reset email below is the only way in until
                // they set their own.
                'password' => Str::random(40),
                'role' => UserRole::Member,
            ]);

            // Standard Laravel reset flow — safe, token-expires, emailed.
            Password::sendResetLink(['email' => $email]);

            return $user;
        } catch (Throwable $exception) {
            // Never block a booking or an order because the opt-in account
            // creation failed. Log so we can chase it, but let the
            // customer continue.
            Log::warning('account.createIfNew.failed', [
                'email' => $email,
                'error' => $exception->getMessage(),
            ]);

            return null;
        }
    }
}
