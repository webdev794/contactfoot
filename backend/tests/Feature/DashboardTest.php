<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The starter kit's dashboard was replaced by the Home page: /dashboard now redirects to /. */
class DashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_are_redirected_to_home()
    {
        $this->get('/dashboard')->assertRedirect('/');
    }

    public function test_authenticated_users_are_redirected_to_home()
    {
        $this->actingAs(User::factory()->create());

        $this->get('/dashboard')->assertRedirect('/');
    }
}
