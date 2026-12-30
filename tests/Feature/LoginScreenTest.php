<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Http;
use Tests\Support\AcademicTestCase;

/** 2.45.3: the login screen plays its entrance on a first visit only; a refused sign-in shows the reason at once. */
class LoginScreenTest extends AcademicTestCase
{
    public function test_the_entrance_plays_on_a_first_visit_and_not_after_a_refused_sign_in(): void
    {
        $this->get('/login')->assertOk()->assertSee('<body class="intro">', false)->assertDontSee('role="alert"', false);

        $this->from('/login')->followingRedirects()->post('/login', ['email' => 'nobody@example.com', 'password' => 'Wrong-123'])
            ->assertOk()->assertSee('<body class="">', false)->assertSee('role="alert"', false)->assertSee('value="nobody@example.com"', false);
    }

    /** 2.46.1: the first sign-in screen stands in the same frame, and asks for the current password only when the change is a choice */
    public function test_the_password_screen_shows_the_right_fields(): void
    {
        $user = \App\Models\User::factory()->create(['must_change_password' => true]);
        $this->actingAs($user)->get(route('password.change'))->assertOk()->assertSee('class="door"', false)
            ->assertSee('name="password_confirmation"', false)->assertDontSee('name="current_password"', false);

        $user->forceFill(['must_change_password' => false])->save();
        $this->actingAs($user)->get(route('password.change'))->assertOk()->assertSee('name="current_password"', false);
    }

    /** 2.46.0 */
    public function test_without_keys_the_cloudflare_check_is_off(): void
    {
        Http::fake();
        $page = $this->get('/login')->assertDontSee('challenges.cloudflare.com', false);
        $this->assertStringNotContainsString('challenges.cloudflare.com', $page->headers->get('Content-Security-Policy'));

        $this->signIn(null)->assertRedirect('/');
        Http::assertNothingSent();
    }

    /** 2.46.0 */
    public function test_the_cloudflare_check_guards_the_sign_in(): void
    {
        config(['services.turnstile' => ['key' => 'site-key', 'secret' => 'secret-key']]);
        $page = $this->get('/login')->assertSee('data-sitekey="site-key"', false)->assertDontSee('secret-key');
        $this->assertSame(2, substr_count($page->headers->get('Content-Security-Policy'), 'https://challenges.cloudflare.com'));

        $answer = ['success' => false, 'error-codes' => ['invalid-input-response']];
        Http::fake(function () use (&$answer) {
            return $answer === null ? throw new \Illuminate\Http\Client\ConnectionException('down') : Http::response($answer);
        });

        $this->signIn(null)->assertSessionHasErrors('email');
        Http::assertNothingSent();
        $this->signIn('refused')->assertSessionHasErrors('email');
        $answer = ['success' => false, 'error-codes' => ['timeout-or-duplicate']];
        $this->signIn('used')->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->assertDatabaseCount('system_audit_trails', 3);

        // Cloudflare down, or a wrong secret on our side: nobody is locked out
        foreach ([null, ['success' => false, 'error-codes' => ['invalid-input-secret']], ['success' => true]] as $answer) {
            $this->signIn('token')->assertRedirect('/')->assertSessionHasNoErrors();
            $this->assertAuthenticated();
            auth()->logout();
        }
        Http::assertSent(fn ($r) => $r['secret'] === 'secret-key' && $r['response'] === 'token');
    }

    private function signIn(?string $token)
    {
        \App\Models\User::firstWhere('email', 'turnstile@example.com') ?? \App\Models\User::factory()->create([
            'email' => 'turnstile@example.com', 'password' => bcrypt('Right-123'), 'is_active' => true, 'must_change_password' => false,
        ]);

        return $this->from('/login')->post('/login', array_filter(['email' => 'turnstile@example.com', 'password' => 'Right-123', 'cf-turnstile-response' => $token]));
    }
}
