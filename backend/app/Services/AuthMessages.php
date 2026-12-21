<?php

namespace App\Services;

use App\Http\Requests\Settings\ProfileUpdateRequest;

/**
 * B103: the sign-in, sign-up, password and Settings forms answer with translation keys (packages/shared i18n,
 * scripts/i18n/specs/56-settings-auth.json), not Laravel's English validation texts; InputError translates them.
 * Specific rules come before the "field.*" catch-alls: Laravel takes the first pattern that matches.
 */
final class AuthMessages
{
    public const FAILED = 'auth_pages.errors.failed';

    public const THROTTLE = 'auth_pages.errors.throttle';

    public const PASSWORD_INCORRECT = 'auth_pages.errors.password_incorrect';

    public const PASSWORD_REQUIRED = 'auth_pages.errors.password_required';

    public const RESET_LINK = 'auth_pages.errors.reset_link';

    public const STATUS_RESET_LINK = 'auth_pages.status.reset_link';

    public const STATUS_PASSWORD_RESET = 'auth_pages.status.password_reset';

    /** @return array<string, string> */
    public static function name(): array
    {
        return ['name.*' => 'auth_pages.errors.name'];
    }

    /**
     * An address typed in (sign-up, Settings › Profile). One key per rule, no "email.*": that pattern would also
     * replace the message of a closure rule (B99c's EMAIL_UNAVAILABLE).
     *
     * @return array<string, string>
     */
    public static function email(): array
    {
        $invalid = 'auth_pages.errors.email';

        return [
            'email.required' => $invalid,
            'email.string' => $invalid,
            'email.email' => $invalid,
            'email.max' => $invalid,
            'email.lowercase' => 'auth_pages.errors.email_lowercase',
            'email.unique' => ProfileUpdateRequest::EMAIL_UNAVAILABLE,
        ];
    }

    /** @return array<string, string> a new password (required, confirmed, Password::defaults()). */
    public static function newPassword(string $field = 'password'): array
    {
        return [
            "$field.required" => self::PASSWORD_REQUIRED,
            "$field.confirmed" => 'auth_pages.errors.password_confirmed',
            "$field.*" => 'auth_pages.errors.password_rules',
        ];
    }

    /** @return array<string, string> the account's current password (Settings › Password, delete account). */
    public static function currentPassword(string $field): array
    {
        return [
            "$field.required" => self::PASSWORD_REQUIRED,
            "$field.*" => self::PASSWORD_INCORRECT,
        ];
    }
}
