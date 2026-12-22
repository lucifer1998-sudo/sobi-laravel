<?php

namespace App\Providers;

use App\Actions\Fortify\CreateNewUser;
use App\Actions\Fortify\ResetUserPassword;
use App\Actions\Fortify\UpdateUserPassword;
use App\Actions\Fortify\UpdateUserProfileInformation;
use App\Http\Controllers\Auth\PasswordResetLinkController;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\FailedPasswordResetLinkRequestResponse;
use Laravel\Fortify\Contracts\LoginResponse;
use Laravel\Fortify\Contracts\LogoutResponse;
use Laravel\Fortify\Contracts\PasswordResetResponse;
use Laravel\Fortify\Contracts\RegisterResponse;
use Laravel\Fortify\Contracts\TwoFactorLoginResponse;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\Http\Controllers\PasswordResetLinkController as FortifyPasswordResetLinkController;

class FortifyServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Adds a reCAPTCHA check to "forgot password", which emails any address it's given.
        $this->app->bind(FortifyPasswordResetLinkController::class, PasswordResetLinkController::class);

        // Register custom responses for SPA
        $this->app->instance(LoginResponse::class, new class implements LoginResponse
        {
            public function toResponse($request)
            {
                return response()->json([
                    'two_factor' => false,
                    'message' => 'Login successful',
                ], 200);
            }
        });

        $this->app->instance(LogoutResponse::class, new class implements LogoutResponse
        {
            public function toResponse($request)
            {
                return response()->json([
                    'message' => 'Logged out successfully',
                ], 200);
            }
        });

        $this->app->instance(RegisterResponse::class, new class implements RegisterResponse
        {
            public function toResponse($request)
            {
                $user = $request->user();

                return response()->json([
                    'message' => 'Registration successful. Please check your email to verify your account.',
                    'email_verification_sent' => $user && $user instanceof \Illuminate\Contracts\Auth\MustVerifyEmail && ! $user->hasVerifiedEmail(),
                    'user' => Auth::user()->load('roles'),
                ], 201);
            }
        });

        $this->app->instance(PasswordResetResponse::class, new class implements PasswordResetResponse
        {
            public function toResponse($request)
            {
                return response()->json([
                    'message' => 'Password reset successfully',
                ], 200);
            }
        });

        // Forgot password answers the same whether or not the email has an
        // account, so the form can't be used to find out who has one. Only
        // asking again too soon gets an error.
        $this->app->bind(FailedPasswordResetLinkRequestResponse::class, fn ($app, $parameters) => new class($parameters['status']) implements FailedPasswordResetLinkRequestResponse
        {
            public function __construct(private string $status) {}

            public function toResponse($request)
            {
                if ($this->status === Password::INVALID_USER) {
                    return response()->json(['message' => trans(Password::RESET_LINK_SENT)]);
                }

                throw ValidationException::withMessages(['email' => [trans($this->status)]]);
            }
        });

        $this->app->instance(TwoFactorLoginResponse::class, new class implements TwoFactorLoginResponse
        {
            public function toResponse($request)
            {
                return response()->json([
                    'two_factor' => false,
                    'message' => 'Two factor authentication successful',
                ], 200);
            }
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Fortify::createUsersUsing(CreateNewUser::class);
        Fortify::updateUserProfileInformationUsing(UpdateUserProfileInformation::class);
        Fortify::updateUserPasswordsUsing(UpdateUserPassword::class);
        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);

        RateLimiter::for('login', function (Request $request) {
            $throttleKey = Str::transliterate(Str::lower($request->input(Fortify::username())).'|'.$request->ip());

            return Limit::perMinute(5)->by($throttleKey);
        });

        RateLimiter::for('two-factor', function (Request $request) {
            return Limit::perMinute(5)->by($request->session()->get('login.id'));
        });
    }
}
