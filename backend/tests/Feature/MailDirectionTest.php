<?php

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;

// B261: Laravel's own notification emails (password reset, verify email) use the site's copy of the mail layout and
// theme (resources/views/vendor/mail/html): right to left in Arabic, paragraphs aligned to the start of the line.

it('B261: the password reset and verify emails are right to left in Arabic and left to right otherwise', function () {
    $user = User::factory()->create();
    foreach (['ar' => 'rtl', 'en' => 'ltr', 'fr' => 'ltr'] as $locale => $dir) {
        app()->setLocale($locale);
        foreach ([(new ResetPassword('token'))->toMail($user), (new VerifyEmail)->toMail($user)] as $mail) {
            $html = (string) $mail->render();
            expect($html)->toContain('lang="'.$locale.'" dir="'.$dir.'"')
                ->toMatch('/<body dir="'.$dir.'"[ >]/')
                ->toContain('class="wrapper" dir="'.$dir.'"')
                ->toMatch('/<p style="[^"]*text-align: start/')
                ->not->toMatch('/<p style="[^"]*text-align: left/');
        }
    }
});
