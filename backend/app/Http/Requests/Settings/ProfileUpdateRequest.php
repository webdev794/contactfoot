<?php

namespace App\Http\Requests\Settings;

use App\Models\GuardianInvitation;
use App\Models\User;
use App\Services\AuthMessages;
use App\Services\TypedText;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ProfileUpdateRequest extends FormRequest
{
    /** One message for an email taken and one with a waiting guardian request (B99c: never says which). */
    public const EMAIL_UNAVAILABLE = 'account.errors.email_unavailable';

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],

            'email' => [
                'required',
                'string',
                'lowercase',
                'email',
                'max:255',
                Rule::unique(User::class)->ignore($this->user()->id),
                // B99 (c): an account can't take over a guardian request by changing its email to the invited address
                // (sign-up with that address still works: real parents create their account that way).
                function (string $attribute, mixed $value, Closure $fail) {
                    $email = GuardianInvitation::normalize((string) $value);
                    if ($email !== GuardianInvitation::normalize((string) $this->user()->email)
                        && GuardianInvitation::where('email', $email)->whereNull('declined_at')->exists()) {
                        $fail(self::EMAIL_UNAVAILABLE);
                    }
                },
            ],
        ];
    }

    /**
     * B155 (as B154): the account's name is saved on one line without invisible or direction-control characters
     * (TypedText::clean), so pages show it in the order the checkers read it (GuardianInvitation::shownName reads a
     * child's name with ScamSignals) and a name made only of such characters is no name ("required").
     */
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('name'))) {
            $this->merge(['name' => TypedText::clean($this->input('name'))]);
        }
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        // B103: every message is a translation key (EMAIL_UNAVAILABLE for a taken address included).
        return [...AuthMessages::name(), ...AuthMessages::email()];
    }
}
