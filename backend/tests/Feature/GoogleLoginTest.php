<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class GoogleLoginTest extends TestCase
{
    use RefreshDatabase;

    private array $googleClaims = [];

    private int $googleStatus = 200;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake(['oauth2.googleapis.com/*' => fn () => Http::response($this->googleClaims, $this->googleStatus)]);
        config(['services.google.client_id' => 'my-client']);
    }

    private function google(array $claims = []): void
    {
        $this->googleClaims = $claims + [
            'aud' => 'my-client', 'iss' => 'https://accounts.google.com', 'exp' => (string) (time() + 600),
            'sub' => 'g-123', 'email' => 'jane@gmail.com', 'email_verified' => 'true', 'name' => 'Jane',
        ];
    }

    private function signIn()
    {
        return $this->postJson('/api/auth/google', ['credential' => 'token']);
    }

    public function test_config_shows_the_client_id(): void
    {
        $this->getJson('/api/auth/config')->assertExactJson(['googleClientId' => 'my-client']);
        config(['services.google.client_id' => null]);
        $this->getJson('/api/auth/config')->assertExactJson(['googleClientId' => null]);
        $this->signIn()->assertStatus(503);
    }

    public function test_a_new_google_user_gets_a_plain_user_account(): void
    {
        $this->google();
        $this->signIn()->assertOk()->assertJsonPath('created', true)->assertJsonPath('user.role', 'user')->assertJsonMissingPath('user.google_id');
        $this->signIn()->assertOk()->assertJsonPath('created', false);
        $this->assertSame(1, User::count());
    }

    public function test_an_existing_account_is_linked_by_verified_email(): void
    {
        $admin = User::factory()->create(['email' => 'jane@gmail.com', 'role' => 'admin']);
        $this->google();
        $this->signIn()->assertOk()->assertJsonPath('user.id', $admin->id)->assertJsonPath('user.role', 'admin');
        $this->assertSame('g-123', $admin->fresh()->google_id);

        $this->google(['sub' => 'someone-else']);
        $this->signIn()->assertStatus(409);
    }

    public function test_first_google_link_requires_verified_local_and_google_hosted_email(): void
    {
        $user = User::factory()->unverified()->create(['email' => 'jane@gmail.com']);
        $this->google();
        $this->signIn()->assertConflict();
        $user->update(['email' => 'jane@example.test']);
        $user->forceFill(['email_verified_at' => now()])->save();
        $this->google(['email' => $user->email]);
        $this->signIn()->assertConflict();
        $this->google(['email' => $user->email, 'hd' => 'example.test']);
        $this->signIn()->assertOk()->assertJsonPath('user.id', $user->id);
    }

    public function test_tokens_for_other_apps_or_unverified_emails_are_rejected(): void
    {
        foreach ([['aud' => 'other-app'], ['email_verified' => 'false'], ['iss' => 'evil.com'], ['exp' => '1']] as $bad) {
            $this->google($bad);
            $this->signIn()->assertUnauthorized();
        }
        $this->googleClaims = ['error' => 'invalid_token'];
        $this->googleStatus = 400;
        $this->signIn()->assertUnauthorized();
        $this->assertSame(0, User::count());
    }
}
