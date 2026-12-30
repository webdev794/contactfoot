<?php

namespace Tests\Feature\Auth;

use App\Mail\EmailCheckMail;
use App\Models\EmailCheck;
use App\Models\MailSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

// The starter kit's email verification, now the email check of Q21 (App\Models\EmailCheck; tests/Feature/EmailCheckTest.php).
class EmailVerificationTest extends TestCase
{
    use RefreshDatabase;

    private function mailOn(): void
    {
        MailSetting::forceCreate(['host' => 'mail.example.com', 'port' => 587, 'encryption' => 'tls', 'from_address' => 'no-reply@example.com', 'from_name' => 'Contactfoot']);
    }

    public function test_email_verification_screen_can_be_rendered()
    {
        Mail::fake();
        $this->mailOn();
        $user = User::factory()->unverified()->create();
        EmailCheck::start($user);

        $this->actingAs($user)->get('/verify-email')->assertStatus(200);
    }

    public function test_email_verification_screen_goes_home_without_anything_to_confirm()
    {
        $user = User::factory()->unverified()->create();

        $this->actingAs($user)->get('/verify-email')->assertRedirect(route('home'));
    }

    public function test_email_can_be_verified()
    {
        Mail::fake();
        $this->mailOn();
        $user = User::factory()->unverified()->create();
        EmailCheck::start($user);
        Mail::assertSent(EmailCheckMail::class);

        $verificationUrl = URL::temporarySignedRoute('verification.verify', now()->addMinutes(60), ['id' => $user->id, 'hash' => sha1($user->email)], false);

        $this->actingAs($user)->get($verificationUrl)->assertOk();
        $this->assertNotNull($user->fresh()->email_verified_at);
        $this->assertFalse(EmailCheck::required($user->fresh()));
    }

    public function test_email_is_not_verified_with_invalid_hash()
    {
        Mail::fake();
        $this->mailOn();
        $user = User::factory()->unverified()->create();
        EmailCheck::start($user);

        $verificationUrl = URL::temporarySignedRoute('verification.verify', now()->addMinutes(60), ['id' => $user->id, 'hash' => sha1('wrong-email')], false);

        $this->actingAs($user)->get($verificationUrl)->assertOk();
        $this->assertNull($user->fresh()->email_verified_at);
        $this->assertTrue(EmailCheck::required($user->fresh()));
    }
}
