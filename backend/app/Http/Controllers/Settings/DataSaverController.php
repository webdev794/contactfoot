<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Data saver (decisions.md 2026-12-30; spec: "data saver", on by default on mobile data; prototype: My passport's
 * checkbox). Every signed-in account saves its own choice (My passport, Settings › Appearance); it follows the account
 * to the phone app (app mode shows the same pages). Guests have no setting: automatic, nothing stored.
 */
class DataSaverController extends Controller
{
    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'data_saver' => ['required', 'string', Rule::in(User::DATA_SAVER_CHOICES)],
        ]);

        $user = $request->user();
        $user->data_saver = $data['data_saver'];
        $user->save();

        return back();
    }
}
