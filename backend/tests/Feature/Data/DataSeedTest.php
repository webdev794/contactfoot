<?php

use App\Models\User;
use Database\Seeders\DatabaseSeeder;

it('does not seed demo data in production', function () {
    app()->detectEnvironment(fn () => 'production');
    app(DatabaseSeeder::class)->run();
    app()->detectEnvironment(fn () => 'testing');

    expect(User::count())->toBe(0);
});
