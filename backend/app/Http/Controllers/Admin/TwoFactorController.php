<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AdminConsole;
use App\Services\AdminTwoFactors;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Administration › Two-factor sign-in (/admin/two-factor; admin accounts only: routes/web.php; decisions.md 2026-12-30):
 * the admin's own set-up (key, confirming code, recovery codes shown once, new recovery codes) and the team's admin
 * accounts with their state, where an admin who uses it resets another admin's (lost phone). Rules in AdminTwoFactors.
 */
class TwoFactorController extends Controller
{
    private const FLASH_CODES = 'two_factor.recovery_codes';

    public function show(Request $request): Response
    {
        $codes = $request->session()->get(self::FLASH_CODES);

        return Inertia::render('admin/two-factor', [
            ...AdminConsole::frame(),
            ...AdminTwoFactors::forPage($request->user(), is_array($codes) ? array_values($codes) : null),
        ]);
    }

    public function start(Request $request): RedirectResponse
    {
        AdminTwoFactors::start($request->user());

        return redirect()->route('admin.two_factor');
    }

    public function confirm(Request $request): RedirectResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:64']], ['code.*' => 'two_factor.errors.code']);
        $codes = AdminTwoFactors::confirm($request->user(), $data['code']);
        // The code was given in this session: no second step for it.
        $request->session()->put(AdminTwoFactors::SESSION_PASSED, $request->user()->id);

        return redirect()->route('admin.two_factor')->with(self::FLASH_CODES, $codes);
    }

    public function recoveryCodes(Request $request): RedirectResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:64']], ['code.*' => 'two_factor.errors.code']);
        $codes = AdminTwoFactors::renewRecoveryCodes($request->user(), $data['code']);

        return redirect()->route('admin.two_factor')->with(self::FLASH_CODES, $codes);
    }

    public function reset(Request $request, User $user): RedirectResponse
    {
        AdminTwoFactors::reset($request->user(), $user);

        return redirect()->route('admin.two_factor');
    }
}
