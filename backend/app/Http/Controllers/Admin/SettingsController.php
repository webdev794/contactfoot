<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\AdminConsole;
use App\Services\AdminTwoFactors;
use App\Services\MailSettings;
use App\Services\TypedText;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Administration › Settings (/admin/settings; admin accounts only: routes/web.php), part 3a (Q21, decisions.md
 * 2026-12-24): the outgoing email settings (App\Services\MailSettings). The page never receives the password, only
 * whether one is saved. Errors are translation keys (admin.settings.errors.*).
 */
class SettingsController extends Controller
{
    public function show(Request $request): Response
    {
        return Inertia::render('admin/settings', [
            ...AdminConsole::frame(),
            'mail' => MailSettings::forPage(),
            'ownEmail' => $request->user()->email,
            // Admin two-factor sign-in (decisions.md 2026-12-30): the site switch, and whether this admin uses it (needed to turn it on).
            'twoFactorSwitch' => ['required' => AdminTwoFactors::required(), 'own' => AdminTwoFactors::confirmedFor($request->user()) !== null],
            'options' => [
                'encryptions' => MailSettings::ENCRYPTIONS,
                'maxText' => MailSettings::MAX_TEXT,
                'maxFromName' => MailSettings::MAX_FROM_NAME,
            ],
        ]);
    }

    public function save(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'host' => ['required', 'string', 'max:'.MailSettings::MAX_TEXT],
            'port' => ['required', 'integer', 'between:1,65535'],
            'encryption' => ['required', 'string', Rule::in(MailSettings::ENCRYPTIONS)],
            'username' => ['nullable', 'string', 'max:'.MailSettings::MAX_TEXT],
            'password' => ['nullable', 'string', 'max:'.MailSettings::MAX_TEXT],
            'forget_password' => ['sometimes', 'boolean'],
            'from_address' => ['required', 'string', 'email', 'max:'.MailSettings::MAX_TEXT],
            'from_name' => ['nullable', 'string', 'max:'.MailSettings::MAX_FROM_NAME],
        ], [
            'host.*' => 'admin.settings.errors.host',
            'port.*' => 'admin.settings.errors.port',
            'encryption.*' => 'admin.settings.errors.encryption',
            'username.*' => 'admin.settings.errors.username',
            'password.*' => 'admin.settings.errors.password',
            'forget_password.*' => 'admin.settings.errors.password',
            'from_address.*' => 'admin.settings.errors.from_address',
            'from_name.*' => 'admin.settings.errors.from_name',
        ]);
        // A host name or an IP address (no scheme, port, path or spaces).
        $host = TypedText::clean($data['host']);
        if (preg_match('/^(?=.{1,253}$)[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?(?:\.[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?)*$/', $host) !== 1) {
            throw ValidationException::withMessages(['host' => 'admin.settings.errors.host']);
        }
        // The password is used as typed (spaces may be part of it); a username or password with a line break is refused.
        foreach (['username', 'password'] as $field) {
            if (preg_match('/[\x00-\x1F\x7F]/', (string) ($data[$field] ?? '')) === 1) {
                throw ValidationException::withMessages([$field => 'admin.settings.errors.'.$field]);
            }
        }
        if (MailSettings::current() === null && ($data['username'] ?? '') !== '' && ($data['password'] ?? '') === '') {
            throw ValidationException::withMessages(['password' => 'admin.settings.errors.password_required']);
        }
        MailSettings::save($request->user(), [...$data, 'host' => $host, 'forget_password' => $request->boolean('forget_password')]);

        return back();
    }

    public function test(Request $request): RedirectResponse
    {
        MailSettings::sendTest($request->user());

        return back();
    }

    /** "Require two-factor sign-in for admin accounts" on or off (on only for an admin who uses it: AdminTwoFactors). */
    public function twoFactor(Request $request): RedirectResponse
    {
        $data = $request->validate(['required' => ['required', 'boolean']], ['required.*' => 'admin.two_factor.errors.switch']);
        AdminTwoFactors::setRequired($request->user(), (bool) $data['required']);

        return back();
    }

    public function remove(Request $request): RedirectResponse
    {
        MailSettings::remove($request->user());

        return back();
    }
}
