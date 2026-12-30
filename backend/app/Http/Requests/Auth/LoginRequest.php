<?php

namespace App\Http\Requests\Auth;

use App\Services\AuthMessages;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class LoginRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string'],
        ];
    }

    /** @return array<string, string> B103: translation keys, not Laravel's English texts. */
    public function messages(): array
    {
        return ['email.*' => 'auth_pages.errors.email', 'password.*' => AuthMessages::PASSWORD_REQUIRED];
    }

    /**
     * Attempt to authenticate the request's credentials.
     *
     * @throws ValidationException
     */
    public function authenticate(): void
    {
        Auth::login($this->validatedUser(), $this->boolean('remember'));
    }

    /**
     * Checks the email and password (same limits and errors as before) without opening a session, so an admin account
     * with two-factor sign-in can be asked for its code first (decisions.md 2026-12-30).
     */
    public function validatedUser(): Authenticatable
    {
        $this->ensureIsNotRateLimited();

        $credentials = $this->only('email', 'password');
        $provider = Auth::guard('web')->getProvider();
        $user = $provider->retrieveByCredentials($credentials);
        if (! $user || ! $provider->validateCredentials($user, $credentials)) {
            RateLimiter::hit($this->throttleKey());

            throw ValidationException::withMessages([
                'email' => AuthMessages::FAILED,
            ]);
        }
        // As Auth::attempt does: a password hashed with older settings is hashed again.
        $provider->rehashPasswordIfRequired($user, $credentials);

        RateLimiter::clear($this->throttleKey());

        return $user;
    }

    /**
     * Ensure the login request is not rate limited.
     *
     * @throws ValidationException
     */
    public function ensureIsNotRateLimited(): void
    {
        if (! RateLimiter::tooManyAttempts($this->throttleKey(), 5)) {
            return;
        }

        event(new Lockout($this));

        // B103: a translation key (the lock lasts a minute at most: "wait a minute, then try again").
        throw ValidationException::withMessages([
            'email' => AuthMessages::THROTTLE,
        ]);
    }

    /**
     * Get the rate limiting throttle key for the request.
     */
    public function throttleKey(): string
    {
        return Str::transliterate(Str::lower($this->string('email')).'|'.$this->ip());
    }
}
