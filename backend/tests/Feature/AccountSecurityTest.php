<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\PasswordResetCode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class AccountSecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_password_and_email_changes_require_the_current_password(): void
    {
        $user = User::factory()->create(['password' => Hash::make('original-password')]);
        $session = $user->createToken('current');
        $user->createToken('other');
        $this->withToken($session->plainTextToken);
        $change = ['password' => 'new-password', 'password_confirmation' => 'new-password'];
        $this->postJson('/api/auth/change-password', $change)->assertUnprocessable();
        $this->putJson('/api/auth/profile', ['email' => 'updated@example.test'])->assertUnprocessable();
        $this->postJson('/api/auth/change-password', $change + ['current_password' => 'original-password'])->assertOk();
        $this->assertSame([$session->accessToken->id], $user->tokens()->pluck('id')->all());
    }

    public function test_recovery_emails_one_use_code_and_revokes_sessions(): void
    {
        Notification::fake();
        config(['mail.default' => 'smtp']);
        $user = User::factory()->create();
        $user->createToken('session');
        $response = $this->postJson('/api/auth/forgot-password', ['email' => $user->email])->assertOk()->json();
        $this->assertSame(['message'], array_keys($response));
        $this->postJson('/api/auth/forgot-password', ['email' => 'unknown@example.test'])->assertExactJson($response);
        $code = null;
        Notification::assertSentOnDemand(PasswordResetCode::class, function ($notice, $channels, $recipient) use ($user, &$code) {
            $code = $notice->toMail($recipient)->introLines[1];
            return $recipient->routes['mail'] === $user->email;
        });
        $reset = ['email' => $user->email, 'token' => $code, 'password' => 'new-password', 'password_confirmation' => 'new-password'];
        $this->postJson('/api/auth/reset-password', $reset)->assertOk();
        $this->assertTrue(Hash::check('new-password', $user->fresh()->password));
        $this->assertSame(0, $user->tokens()->count());
        $this->postJson('/api/auth/reset-password', $reset)->assertUnprocessable();
    }

    public function test_log_mailer_disables_reset_code_generation(): void
    {
        config(['mail.default' => 'log']);
        $user = User::factory()->create();
        $this->postJson('/api/auth/forgot-password', ['email' => $user->email])->assertServiceUnavailable();
        $this->assertDatabaseCount('password_reset_tokens', 0);
    }
}
