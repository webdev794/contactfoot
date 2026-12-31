<?php

namespace Database\Seeders;

use App\Models\AuditLog;
use App\Models\Offer;
use App\Models\User;
use App\Services\DemoDates;
use Illuminate\Database\Seeder;

/**
 * "Found on the web" offers (decisions.md 2026-12-31): two example web offers on Opportunities, written and published by
 * admin@example.com through the Offer model methods (audit_log; the publishing rules and the checker run), marked is_example
 * so the board shows them with an "Example" tag. Their links go to example.com (nothing real). Done once: the audit-log row
 * (actor "system", action SEEDED_ACTION) is the marker (as B71), so a later db:seed never brings back an example the team
 * took off or removed. Deadlines: DemoDates::WEB_OFFERS (demo:refresh-dates). Called from DatabaseSeeder after DemoSeeder
 * (it needs admin@), never on the live site (DatabaseSeeder stops there first).
 */
class WebOfferExamplesSeeder extends Seeder
{
    public const SEEDED_ACTION = 'demo.web_offers';

    public function run(): void
    {
        if (! DemoDates::allowed() || AuditLog::where('action', self::SEEDED_ACTION)->exists()) {
            return;
        }
        $admin = User::where('email', 'admin@example.com')->first();
        if ($admin === null || ! $admin->isActiveAdmin()) {
            return;
        }
        $first = null;
        foreach (DemoDates::WEB_OFFERS as $organisation => [$url, $role, $type, $position, $country, $city, $level, $min, $max, $days, $requirement, $description]) {
            $offer = Offer::createWebOffer($admin, [
                'organisation' => $organisation, 'source_url' => $url, 'role' => $role, 'type' => $type, 'position' => $position,
                'country' => $country, 'city' => $city, 'level' => $level, 'league' => null, 'age_min' => $min, 'age_max' => $max,
                'requirement' => $requirement, 'description' => $description, 'deadline' => DemoDates::deadline($days)->toDateString(),
                'free_trial_declared' => true, 'is_womens' => false,
            ]);
            $offer->forceFill(['is_example' => true])->save();
            $offer->publishWebOffer($admin);
            $first ??= $offer;
        }

        AuditLog::record(null, self::SEEDED_ACTION, $first);
    }
}
