<?php

namespace Tests\Feature\Auth;

use App\Livewire\Auth\Login;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class LoginTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Test if the login page renders successfully
     */
    public function test_renders_successfully()
    {
        Livewire::test(Login::class)
            ->assertHasNoErrors()
            ->assertSee('Email')
            ->assertSee('Password');
    }

    /**
     * Test if the user can't login with invalid credentials
     */
    public function test_cant_login_with_invalid_credentials()
    {
        Livewire::test(Login::class)
            ->set('email', 'admin@paymenter')
            ->set('password', 'password')
            ->call('submit')
            ->assertHasErrors('email');
    }

    /**
     * Test if the user can login with valid credentials
     */
    public function test_can_login_with_valid_credentials()
    {
        User::factory()->create([
            'email' => 'tests@paymenter.org',
            'password' => Hash::make('password'),
        ]);

        Livewire::test(Login::class)
            ->set('email', 'tests@paymenter.org')
            ->set('password', 'password')
            ->call('submit')
            ->assertHasNoErrors()
            ->assertRedirect(route('dashboard'));

        $this->assertAuthenticated();
    }

    /**
     * Test if the user can't login with valid credentials but wrong captcha
     */
    public function test_cant_login_with_captcha_enabled()
    {
        $verificationUrl = 'https://www.google.com/recaptcha/api/siteverify';
        Http::preventStrayRequests();
        Http::fake([
            $verificationUrl => Http::response(['success' => false]),
        ]);
        $settings = [
            'captcha' => 'recaptcha-v3',
            'captcha_site_key' => 'synthetic-site-key',
            'captcha_secret' => 'synthetic-secret',
        ];
        // Livewire request termination can reload global settings from the database.
        foreach ($settings as $key => $value) {
            Setting::updateOrCreate(
                ['key' => $key, 'settingable_type' => null, 'settingable_id' => null],
                ['value' => $value],
            );
        }
        config(['settings' => array_replace(collect(config('settings'))->all(), $settings)]);

        $password = 'synthetic-login-password';
        $user = User::factory()->create([
            'email' => 'captcha@example.invalid',
            'password' => Hash::make($password),
        ]);

        Livewire::test(Login::class)
            ->set('email', $user->email)
            ->set('password', $password)
            ->set('captcha', 'wrong')
            ->call('submit')
            ->assertHasErrors('captcha');

        $this->assertGuest();
        Http::assertSent(fn ($request) => $request->url() === $verificationUrl && $request['response'] === 'wrong');
        $requests = Http::recorded()->count();

        Livewire::test(Login::class)
            ->set('email', $user->email)
            ->set('password', $password)
            ->call('submit')
            ->assertHasErrors('captcha');

        $this->assertGuest();
        Http::assertSentCount($requests);
    }

    /**
     * Test if the user can login with valid credentials and redirect to intended url
     */
    public function test_can_login_with_valid_credentials_and_redirect_to_intended_url()
    {
        User::factory()->create([
            'email' => 'test@paymenter.org',
            'password' => Hash::make('password'),
            'role_id' => 1,
        ]);

        $this->get('/admin/settings')->assertRedirect(route('login'));

        Livewire::test(Login::class)
            ->set('email', 'test@paymenter.org')
            ->set('password', 'password')
            ->call('submit')
            ->assertHasNoErrors()
            ->assertRedirect('/admin/settings');

        $this->assertAuthenticated();

        $this->get('/admin/settings')->assertOk();
    }

    /**
     * Test if user gets redirected to the login page if they are not authenticated
     */
    public function test_cant_go_to_admin_dashboard_if_not_authenticated()
    {
        $this->get('/admin/settings')->assertRedirect(route('login'));
    }

    /**
     * Test if the user is authenticated but not an admin and tries to access the admin dashboard
     */
    public function test_cant_go_to_admin_dashboard_if_authenticated_but_not_admin()
    {
        $user = User::factory()->create();

        $this->actingAs($user)->withSession($this->loginUser($user))->get('/admin/settings')->assertForbidden();
    }
}
