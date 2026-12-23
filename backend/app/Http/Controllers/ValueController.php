<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\ValueSetting;
use App\Services\Codes;
use App\Services\EstimatedValue;
use App\Services\OfferBoard;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Data › "My estimated value" (data_myestimatedvalue.png): the player's rule-based estimate (EstimatedValue, not AI),
 * every factor line by line, the range, the CFA franc conversion, the projection and tips from the weak factors.
 *
 * Private (decisions.md): only the player sees their own estimate, and a parent or guardian whose link counts
 * (Guardian::scopeCounting) sees their under-18 child's, read only. Clubs, agents and everyone else never do: no other
 * page or prop carries it. Guests get "sign in"; other roles an explanation. Only players change their settings.
 * One setting is shared by the player's explicit choice: the contract status (months left, or free agent), with
 * verified clubs in Data › Compare players and Free agents once the player's club has confirmed it
 * (contract_visible_to_clubs, off by default, adults only; App\Services\ContractStatus).
 * Validation errors are translation keys (value.errors.*; scripts/i18n/specs/60-value.json).
 */
class ValueController extends Controller
{
    public function show(Request $request): Response
    {
        /** @var User|null $user */
        $user = $request->user();
        $children = $user ? $user->countingWards()->where('role', 'player')->where('status', 'active')
            ->with('playerProfile')->orderBy('users.id')->get() : collect();

        $subject = null;
        $mode = match (true) {
            ! $user => 'guest',
            $user->isPlayer() => 'player',
            default => 'other',
        };
        if ($request->filled('child')) {
            // A guardian looking at a child's estimate: only children whose link counts now (else 404, never a hint).
            $subject = $children->firstWhere('id', (int) $request->query('child'));
            abort_if($subject === null, 404);
            $mode = 'guardian';
        } elseif ($mode === 'player') {
            $subject = $user;
        } elseif ($children->isNotEmpty()) {
            $subject = $children->first();
            $mode = 'guardian';
        }

        $settings = $mode === 'player' ? ValueSetting::where('user_id', $user->id)->first() : null;

        return Inertia::render('value/index', [
            'stats' => OfferBoard::heroStats(),
            'mode' => $mode,
            'role' => $user?->role,
            'name' => $subject ? ($subject->playerProfile?->name ?: $subject->name) : null,
            'estimate' => $subject ? EstimatedValue::for($subject) : null,
            'settings' => $mode === 'player' ? [
                'league_level' => $settings?->league_level,
                'playing_time_pct' => $settings?->playing_time_pct,
                // B136: once the months given are all counted down the box is empty, with a note, so the player types the
                // months left now (a 0 for "free agent" is then a new choice, never the end of a countdown).
                'contract_months' => $settings?->contractRanOut() ? null : $settings?->monthsLeft(),
                'contract_ran_out' => (bool) $settings?->contractRanOut(),
                // Compare players and Free agents: the contract status shown to verified clubs, only by the player's
                // choice and once the player's club has confirmed it (App\Services\ContractStatus).
                'contract_visible_to_clubs' => (bool) $settings?->contract_visible_to_clubs,
                // Never for an under-18 or without a date of birth (ValueSetting::shareableFor): no box then.
                'contract_shareable' => ValueSetting::shareableFor($user->playerProfile()->first()),
            ] : null,
            // The guardian's own children whose link counts (ids only for links to ?child=).
            'children' => $children->map(fn (User $c) => [
                'id' => $c->id,
                'name' => $c->playerProfile?->name ?: $c->name,
                'current' => $subject?->id === $c->id,
            ])->values(),
            'options' => [
                'levels' => Codes::list('value_league_levels'),
                'maxMonths' => ValueSetting::MAX_CONTRACT_MONTHS,
                'step' => ValueSetting::PLAYING_TIME_STEP,
            ],
        ]);
    }

    /** The player's own settings; only the fields sent change (the page saves each one when it changes). */
    public function update(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->isPlayer(), 403);
        abort_if($user->isSuspended(), 403);

        $data = $request->validate([
            'league_level' => ['sometimes', 'nullable', 'string', Codes::rule('value_league_levels')],
            'playing_time_pct' => ['sometimes', 'nullable', 'integer', 'between:0,100', 'multiple_of:'.ValueSetting::PLAYING_TIME_STEP],
            'contract_months' => ['sometimes', 'nullable', 'integer', 'between:0,'.ValueSetting::MAX_CONTRACT_MONTHS],
            'contract_visible_to_clubs' => ['sometimes', 'boolean'],
        ], [
            'boolean' => 'value.errors.invalid_choice',
            'string' => 'value.errors.invalid_choice',
            'in' => 'value.errors.invalid_choice',
            'integer' => 'value.errors.number',
            'between' => 'value.errors.number',
            'multiple_of' => 'value.errors.number',
        ]);

        // Showing the contract to clubs: adults with a date of birth only (an under-18's contract is never shown).
        if (($data['contract_visible_to_clubs'] ?? false) && ! ValueSetting::shareableFor($user->playerProfile()->first())) {
            throw ValidationException::withMessages(['contract_visible_to_clubs' => 'value.errors.share_minor']);
        }

        $settings = ValueSetting::firstOrNew(['user_id' => $user->id]);
        $settings->fill($data);
        if (array_key_exists('contract_months', $data)) {
            // The count-down starts again from the number the player just gave.
            $settings->contract_set_on = $data['contract_months'] === null ? null : today();
        }
        $settings->save();

        return back();
    }
}
