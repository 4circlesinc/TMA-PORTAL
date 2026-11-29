<?php

namespace Tests\Feature;

use App\Mail\Postcard;
use App\Models\AuthEvent;
use App\Models\User;
use App\Support\EmailLoginCode;
use App\Support\StaySignedIn;
use App\Support\TrustedDevices;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class EmailLoginCodeTest extends TestCase
{
    use RefreshDatabase;

    private function user(): User
    {
        return User::factory()->create([
            'status' => 'approved',
            'account_type' => 'Reviewing Officer',
            'email_verified_at' => now(),
            'profile_completed_at' => now(),
            'onboarding_completed_at' => now(),
        ]);
    }

    private function priorLogin(User $user, string $ip = '10.0.0.9'): void
    {
        AuthEvent::create([
            'user_id' => $user->id,
            'event' => 'login',
            'ip' => $ip,
            'user_agent' => 'OldBrowser',
            'created_at' => now()->subDay(),
        ]);
    }

    public function test_the_first_sign_in_does_not_ask_for_an_email_code(): void
    {
        $user = $this->user();

        $this->withCookie(StaySignedIn::COOKIE, 'yes')
            ->post('/auth/login', [
                'email' => $user->email,
                'password' => 'password',
            ])
            ->assertRedirect('/');
    }

    public function test_the_first_sign_in_remembers_the_browser(): void
    {
        $user = $this->user();

        $response = $this->withCookie(StaySignedIn::COOKIE, 'yes')
            ->post('/auth/login', [
                'email' => $user->email,
                'password' => 'password',
            ]);

        $response->assertRedirect('/');
        $this->assertNotNull($response->getCookie(TrustedDevices::COOKIE));
        $this->assertSame(1, $user->fresh()->trustedDevices()->count());
    }

    public function test_a_returning_sign_in_from_the_same_browser_skips_the_email_code(): void
    {
        $user = $this->user();

        $first = $this->withCookie(StaySignedIn::COOKIE, 'yes')
            ->post('/auth/login', [
                'email' => $user->email,
                'password' => 'password',
            ]);

        $first->assertRedirect('/');
        $token = $first->getCookie(TrustedDevices::COOKIE)?->getValue();
        $this->assertNotEmpty($token);

        $this->post('/auth/logout');
        Auth::logout();

        Mail::fake();

        $this->withCookie(StaySignedIn::COOKIE, 'yes')
            ->withCookie(TrustedDevices::COOKIE, $token)
            ->post('/auth/login', [
                'email' => $user->email,
                'password' => 'password',
            ])
            ->assertRedirect('/');

        Mail::assertNothingSent();
    }

    public function test_a_returning_sign_in_from_an_untrusted_device_sends_an_email_code(): void
    {
        $user = $this->user();
        $this->priorLogin($user);

        Mail::fake();

        $this->withCookie(StaySignedIn::COOKIE, 'yes')
            ->post('/auth/login', [
                'email' => $user->email,
                'password' => 'password',
            ])
            ->assertRedirect(route('login-code.show'));

        Mail::assertSent(Postcard::class, function (Postcard $mail) {
            return ($mail->payload['code'] ?? null) !== null
                && strlen((string) $mail->payload['code']) === 6
                && $mail->skipSentItems === true;
        });
    }

    public function test_the_app_review_account_skips_the_email_code_on_a_new_device(): void
    {
        $user = $this->user();
        $this->priorLogin($user);
        config(['auth.review_accounts' => [strtoupper($user->email)]]);

        Mail::fake();

        $this->withCookie(StaySignedIn::COOKIE, 'yes')
            ->post('/auth/login', [
                'email' => $user->email,
                'password' => 'password',
            ])
            ->assertRedirect('/');

        Mail::assertNotSent(Postcard::class, fn (Postcard $mail) => ($mail->payload['code'] ?? null) !== null);
    }

    public function test_staging_skips_the_email_code_for_the_named_sign_in(): void
    {
        $user = $this->user();
        $user->forceFill(['email' => 'vtfslu@gmail.com'])->save();
        $this->priorLogin($user);
        config(['app.url' => 'http://tma-portal-staging-mvw5lh.laravel.cloud']);

        Mail::fake();

        $this->withCookie(StaySignedIn::COOKIE, 'yes')
            ->post('/auth/login', [
                'email' => $user->email,
                'password' => 'password',
            ])
            ->assertRedirect('/');

        Mail::assertNothingSent();
    }

    public function test_staging_still_sends_the_email_code_to_anyone_else(): void
    {
        $user = $this->user();
        $this->priorLogin($user);
        config(['app.url' => 'http://tma-portal-staging-mvw5lh.laravel.cloud']);

        Mail::fake();

        $this->withCookie(StaySignedIn::COOKIE, 'yes')
            ->post('/auth/login', [
                'email' => $user->email,
                'password' => 'password',
            ])
            ->assertRedirect(route('login-code.show'));
    }

    public function test_the_named_sign_in_still_gets_the_email_code_off_staging(): void
    {
        $user = $this->user();
        $user->forceFill(['email' => 'vtfslu@gmail.com'])->save();
        $this->priorLogin($user);

        Mail::fake();

        $this->withCookie(StaySignedIn::COOKIE, 'yes')
            ->post('/auth/login', [
                'email' => $user->email,
                'password' => 'password',
            ])
            ->assertRedirect(route('login-code.show'));
    }

    public function test_staging_treats_the_named_sign_in_as_already_confirmed(): void
    {
        $user = $this->user();
        $user->forceFill([
            'email' => 'vtfslu@gmail.com',
            'email_verified_at' => null,
        ])->save();
        config(['app.url' => 'http://tma-portal-staging-mvw5lh.laravel.cloud']);

        $this->actingAs($user)
            ->get(route('verification.notice'))
            ->assertRedirect();
    }

    public function test_the_named_sign_in_still_has_to_confirm_off_staging(): void
    {
        $user = $this->user();
        $user->forceFill([
            'email' => 'vtfslu@gmail.com',
            'email_verified_at' => null,
        ])->save();

        $this->actingAs($user)
            ->get(route('verification.notice'))
            ->assertOk();
    }

    public function test_an_account_not_listed_for_app_review_still_gets_the_email_code(): void
    {
        $user = $this->user();
        $this->priorLogin($user);
        config(['auth.review_accounts' => ['reviewer@example.com']]);

        Mail::fake();

        $this->withCookie(StaySignedIn::COOKIE, 'yes')
            ->post('/auth/login', [
                'email' => $user->email,
                'password' => 'password',
            ])
            ->assertRedirect(route('login-code.show'));
    }

    public function test_the_sign_in_code_email_names_the_ip_and_country(): void
    {
        $user = $this->user();
        $this->priorLogin($user);

        Mail::fake();

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.40'])
            ->withHeader('CF-IPCountry', 'CA')
            ->withCookie(StaySignedIn::COOKIE, 'yes')
            ->post('/auth/login', [
                'email' => $user->email,
                'password' => 'password',
            ])
            ->assertRedirect(route('login-code.show'));

        Mail::assertSent(Postcard::class, function (Postcard $mail) {
            $details = $mail->payload['details'] ?? [];
            $rows = collect($details)->mapWithKeys(fn ($row) => [$row[0] => $row[1]]);

            return $rows->get('IP address') === '203.0.113.40'
                && $rows->get('Country') === 'Canada';
        });
    }

    public function test_the_code_screen_trusts_this_browser_by_default(): void
    {
        $user = $this->user();
        $this->priorLogin($user);

        Mail::fake();

        $this->withCookie(StaySignedIn::COOKIE, 'yes')
            ->post('/auth/login', [
                'email' => $user->email,
                'password' => 'password',
            ]);

        $this->get(route('login-code.show'))
            ->assertOk()
            ->assertSee('We sent a code to', false)
            ->assertSee('name="trust_device" value="1" checked', false);

        Mail::assertSent(Postcard::class, 1);
    }

    public function test_the_emailed_code_completes_sign_in(): void
    {
        $user = $this->user();
        $this->priorLogin($user);

        Mail::fake();

        $this->withCookie(StaySignedIn::COOKIE, 'yes')
            ->post('/auth/login', [
                'email' => $user->email,
                'password' => 'password',
            ])
            ->assertRedirect(route('login-code.show'));

        $code = null;
        Mail::assertSent(Postcard::class, function (Postcard $mail) use (&$code) {
            $code = $mail->payload['code'] ?? null;

            return is_string($code);
        });

        $this->withCookie(StaySignedIn::COOKIE, 'yes')
            ->post(route('login-code.store'), [
                'code' => $code,
                'trust_device' => '1',
            ])
            ->assertRedirect('/');

        $this->assertAuthenticatedAs($user->fresh());
        $this->assertNotNull($user->fresh()->last_authenticated_at);
        $this->assertSame(1, $user->fresh()->trustedDevices()->count());
    }

    public function test_trusting_the_browser_stays_signed_in_without_another_prompt(): void
    {
        $user = $this->user();
        $this->priorLogin($user);

        Mail::fake();

        $this->post('/auth/login', [
            'email' => $user->email,
            'password' => 'password',
        ])->assertRedirect(route('login-code.show'));

        $code = null;
        Mail::assertSent(Postcard::class, function (Postcard $mail) use (&$code) {
            $code = $mail->payload['code'] ?? null;

            return is_string($code);
        });

        $response = $this->post(route('login-code.store'), [
            'code' => $code,
            'trust_device' => '1',
        ]);

        $response->assertRedirect('/')
            ->assertCookie(StaySignedIn::COOKIE, 'yes');

        $this->assertAuthenticatedAs($user->fresh());
        $this->assertNotNull($response->getCookie(TrustedDevices::COOKIE));
        $this->assertNotNull($response->getCookie(Auth::guard('web')->getRecallerName()));
        $this->assertSame(1, $user->fresh()->trustedDevices()->count());
    }

    public function test_skipping_trust_still_asks_whether_to_stay_signed_in(): void
    {
        $user = $this->user();
        $this->priorLogin($user);

        Mail::fake();

        $this->post('/auth/login', [
            'email' => $user->email,
            'password' => 'password',
        ]);

        $code = null;
        Mail::assertSent(Postcard::class, function (Postcard $mail) use (&$code) {
            $code = $mail->payload['code'] ?? null;

            return is_string($code);
        });

        $this->post(route('login-code.store'), ['code' => $code])
            ->assertRedirect(route('stay-signed-in.show'))
            ->assertCookieMissing(StaySignedIn::COOKIE);
    }

    public function test_a_wrong_code_is_rejected(): void
    {
        $user = $this->user();
        $this->priorLogin($user);

        Mail::fake();

        $this->withCookie(StaySignedIn::COOKIE, 'yes')
            ->post('/auth/login', [
                'email' => $user->email,
                'password' => 'password',
            ]);

        $this->post(route('login-code.store'), ['code' => '000000'])
            ->assertSessionHasErrors('code');

        $this->assertGuest();
    }

    public function test_a_trusted_device_skips_the_email_code(): void
    {
        $user = $this->user();
        $this->priorLogin($user);

        $token = str_repeat('a', 64);
        $user->trustedDevices()->create([
            'token_hash' => hash('sha256', $token),
            'device' => 'PHPUnit',
            'ip' => '127.0.0.1',
            'last_used_at' => now(),
            'expires_at' => now()->addDays(7),
        ]);

        Mail::fake();

        $this->withCookie(StaySignedIn::COOKIE, 'yes')
            ->withCookie(TrustedDevices::COOKIE, $token)
            ->post('/auth/login', [
                'email' => $user->email,
                'password' => 'password',
            ])
            ->assertRedirect('/');

        Mail::assertNothingSent();
    }

    public function test_a_trusted_browser_still_skips_the_code_after_the_ip_changes(): void
    {
        $user = $this->user();
        $this->priorLogin($user);

        $token = str_repeat('b', 64);
        $user->trustedDevices()->create([
            'token_hash' => hash('sha256', $token),
            'device' => 'PHPUnit',
            'ip' => '10.0.0.9',
            'last_used_at' => now(),
            'expires_at' => now()->addDays(7),
        ]);

        Mail::fake();

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.40'])
            ->withCookie(StaySignedIn::COOKIE, 'yes')
            ->withCookie(TrustedDevices::COOKIE, $token)
            ->post('/auth/login', [
                'email' => $user->email,
                'password' => 'password',
            ])
            ->assertRedirect('/');

        Mail::assertNothingSent();
    }

    public function test_resend_is_held_until_the_wait_elapses_then_sends_immediately(): void
    {
        $user = $this->user();
        $this->priorLogin($user);

        Mail::fake();

        $this->withCookie(StaySignedIn::COOKIE, 'yes')
            ->post('/auth/login', [
                'email' => $user->email,
                'password' => 'password',
            ])
            ->assertRedirect(route('login-code.show'));

        Mail::assertSent(Postcard::class, 1);

        $this->post(route('login-code.resend'))
            ->assertRedirect(route('login-code.show'))
            ->assertSessionHasErrors('code');

        Mail::assertSent(Postcard::class, 1);

        Carbon::setTestNow(now()->addSeconds(EmailLoginCode::RESEND_SECONDS + 1));

        $this->post(route('login-code.resend'))
            ->assertRedirect(route('login-code.show'))
            ->assertSessionHas('status', 'code-sent');

        Mail::assertSent(Postcard::class, 2);

        Carbon::setTestNow();
    }

    public function test_an_authenticator_account_is_sent_to_the_app_challenge(): void
    {
        $user = $this->user();
        $this->priorLogin($user);
        $user->forceFill([
            'two_factor_secret' => encrypt('testsecret'),
            'two_factor_confirmed_at' => now(),
        ])->save();

        Mail::fake();

        $this->withCookie(StaySignedIn::COOKIE, 'yes')
            ->post('/auth/login', [
                'email' => $user->email,
                'password' => 'password',
            ])
            ->assertRedirect(route('two-factor.login'));

        Mail::assertNothingSent();
    }
}
