<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\EmailCheck;
use App\Models\User;
use App\Services\AppMode;
use App\Services\AuthMessages;
use App\Services\MailSettings;
use App\Services\TypedText;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class RegisteredUserController extends Controller
{
    /** Account types offered at sign-up, in the demo's order (packages/shared/src/codes/roles.json minus admin). */
    public const SELF_SERVICE_ROLES = ['player', 'coach', 'club', 'academy', 'agent', 'scout', 'photographer', 'sponsor'];

    /**
     * Show the registration page.
     */
    public function create(): Response
    {
        return Inertia::render('auth/register');
    }

    /**
     * Handle an incoming registration request.
     *
     * @throws ValidationException
     */
    public function store(Request $request): RedirectResponse
    {
        // B155: the name on one line without invisible or direction-control characters, as in Settings › Profile
        // (ProfileUpdateRequest::prepareForValidation); a name made only of such characters is no name.
        if (is_string($request->input('name'))) {
            $request->merge(['name' => TypedText::clean($request->input('name'))]);
        }
        $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|string|lowercase|email|max:255|unique:'.User::class,
            'password' => ['required', 'confirmed', Rules\Password::defaults()],
            // Sign-up dialog extras (the /register page sends neither). Admin is never self-chosen.
            'role' => ['nullable', 'string', Rule::in(self::SELF_SERVICE_ROLES)],
            'phone' => ['nullable', 'string', 'max:32', 'regex:/^\+?[0-9 ().-]{6,}$/', 'unique:'.User::class.',phone'],
        ], [
            ...AuthMessages::name(),
            ...AuthMessages::email(),
            ...AuthMessages::newPassword(),
            'role.*' => 'auth_pages.errors.role',
            'phone.unique' => 'auth_pages.errors.phone_unavailable',
            'phone.*' => 'auth_pages.errors.phone',
        ]);

        $user = User::create([
            'name' => $request->name,
            'email' => $request->email,
            'password' => Hash::make($request->password),
        ]);

        // Role and phone are set explicitly (never mass-assigned from the request), and the language
        // the visitor was browsing in is kept (the column defaults to French).
        $user->forceFill([
            'role' => $request->input('role') ?: 'player',
            'phone' => $request->filled('phone') ? trim($request->input('phone')) : null,
            'language' => app()->getLocale(),
        ])->save();

        event(new Registered($user));

        // Website app mode: a member who signs up in the phone app stays signed in there, as with "Remember me" ticked.
        Auth::login($user, AppMode::on($request));

        // Email check (Q21): once email is set up, a new account confirms its address with an emailed link (needed to accept a
        // parent or guardian request). EmailCheckNotice then shows "Confirm your email address" (Continue = the page below).
        if (MailSettings::isSetUp()) {
            EmailCheck::start($user);
        }

        // The header sign-up dialog asks to stay on the current page.
        if ($request->boolean('stay')) {
            return back();
        }

        return to_route('home');
    }
}
