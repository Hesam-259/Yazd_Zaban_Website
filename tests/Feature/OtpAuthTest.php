<?php

namespace Tests\Feature;

use App\Exceptions\OtpException;
use App\Models\OtpCode;
use App\Models\User;
use App\Services\OtpService;
use App\Services\Sms\ArraySmsDriver;
use App\Services\Sms\SmsDriver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class OtpAuthTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['yazd.otp.dev_code' => '123456']);
    }

    public function test_login_page_renders(): void
    {
        $this->get(route('login'))->assertOk()->assertSee('name="phone"', false);
    }

    public function test_send_otp_stores_hashed_code_and_does_not_leak_it(): void
    {
        $this->post(route('auth.send'), ['phone' => '09121112233'])->assertRedirect(route('auth.verify'));

        $otp = OtpCode::first();
        $this->assertNotNull($otp);
        $this->assertSame('09121112233', $otp->phone);
        $this->assertNotSame('123456', $otp->code_hash);
        $this->assertTrue(Hash::check('123456', $otp->code_hash));
    }

    public function test_verify_with_dev_code_creates_user_and_logs_in(): void
    {
        $this->post(route('auth.send'), ['phone' => '09121112234']);
        $response = $this->post(route('auth.verify.submit'), ['code' => '123456']);

        $response->assertRedirect(route('dashboard'));
        $this->assertAuthenticated();
        $this->assertDatabaseHas('users', ['phone' => '09121112234', 'role' => 'student']);
        $this->assertNotNull(OtpCode::first()->consumed_at);
    }

    public function test_wrong_code_is_rejected_and_counts_attempt(): void
    {
        $this->post(route('auth.send'), ['phone' => '09121112235']);
        $this->post(route('auth.verify.submit'), ['code' => '000000'])->assertSessionHasErrors('code');

        $this->assertGuest();
        $this->assertSame(1, OtpCode::first()->attempts);
    }

    public function test_otp_cannot_be_used_after_expiry(): void
    {
        OtpCode::create([
            'phone' => '09121112236',
            'purpose' => 'login',
            'code_hash' => Hash::make('123456'),
            'expires_at' => now()->subMinute(),
            'max_attempts' => 5,
        ]);

        $service = app(OtpService::class);
        $this->expectException(OtpException::class);
        $service->verify('09121112236', '123456');
    }

    public function test_otp_locks_after_max_attempts(): void
    {
        config(['yazd.otp.max_attempts' => 2]);
        $service = app(OtpService::class);
        $service->send('09121112237');

        try {
            $service->verify('09121112237', '111111');
        } catch (OtpException) {
        }
        try {
            $service->verify('09121112237', '222222');
        } catch (OtpException) {
        }

        $this->expectException(OtpException::class);
        $service->verify('09121112237', '123456');
    }

    public function test_resend_cooldown_blocks_immediate_resend(): void
    {
        $service = app(OtpService::class);
        $service->send('09121112238');

        $this->expectException(OtpException::class);
        $service->send('09121112238');
    }

    public function test_send_rate_limit_per_phone(): void
    {
        config(['yazd.otp.sends_per_hour' => 1, 'yazd.otp.resend_cooldown_seconds' => 0]);
        $service = app(OtpService::class);
        $service->send('09121112239');

        $this->expectException(OtpException::class);
        $service->send('09121112239');
    }

    public function test_dev_code_is_not_used_in_production(): void
    {
        $sms = new ArraySmsDriver;
        $this->app->instance(SmsDriver::class, $sms);
        $this->app['env'] = 'production';
        config(['yazd.otp.dev_code' => '123456', 'yazd.otp.sends_per_hour' => 10]);

        $service = app(OtpService::class);
        $this->assertFalse($service->devModeEnabled());
        $service->send('09121112240');

        $otp = OtpCode::where('phone', '09121112240')->first();
        $this->assertFalse(Hash::check('123456', $otp->code_hash));
        $this->assertCount(1, $sms->sent);
    }

    public function test_disabled_user_cannot_login(): void
    {
        User::factory()->inactive()->create(['phone' => '09121112241']);
        $this->post(route('auth.send'), ['phone' => '09121112241']);
        $this->post(route('auth.verify.submit'), ['code' => '123456'])->assertSessionHasErrors('code');
        $this->assertGuest();
    }

    public function test_logout_clears_session(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->post(route('logout'))->assertRedirect(route('home'));
        $this->assertGuest();
    }
}
