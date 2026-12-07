<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BrandingTest extends TestCase
{
    use RefreshDatabase;

    private function logo(): string
    {
        return 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a6XcAAAAASUVORK5CYII=';
    }

    public function test_shared_logo_is_visible_without_admin_access_and_can_be_removed(): void
    {
        $this->getJson('/api/branding')->assertOk()->assertJsonPath('appLogo', null);
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        $this->putJson('/api/admin/branding', ['appLogo' => $this->logo()])->assertOk();
        Sanctum::actingAs(User::factory()->create(['role' => 'user']));
        $this->getJson('/api/branding')->assertOk()->assertJsonPath('appLogo', $this->logo());
        $this->putJson('/api/admin/branding', ['appLogo' => ''])->assertForbidden();
        $this->getJson('/api/branding')->assertJsonPath('appLogo', $this->logo());
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        $this->putJson('/api/admin/branding', ['appLogo' => ''])->assertOk();
        $this->getJson('/api/branding')->assertJsonPath('appLogo', '');
    }

    public function test_logo_update_requires_authentication(): void
    {
        $this->putJson('/api/admin/branding', ['appLogo' => $this->logo()])->assertUnauthorized();
    }

    public function test_invalid_and_oversized_logos_are_rejected(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        foreach (['javascript:alert(1)', 'data:image/png;base64,'.base64_encode('not an image'), 'data:image/png;base64,'.base64_encode(str_repeat('x', 512 * 1024 + 1)), 'data:image/svg+xml;base64,'.base64_encode('<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>')] as $logo) {
            $this->putJson('/api/admin/branding', ['appLogo' => $logo])->assertUnprocessable();
        }
        $this->assertDatabaseCount('app_branding', 0);
    }

    public function test_legacy_migration_only_initializes_branding_once(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        $this->putJson('/api/admin/branding', ['appLogo' => $this->logo(), 'onlyIfUnconfigured' => true])->assertOk()->assertJsonPath('appLogo', $this->logo());
        $this->putJson('/api/admin/branding', ['appLogo' => '', 'onlyIfUnconfigured' => true])->assertOk()->assertJsonPath('appLogo', $this->logo());
        $this->putJson('/api/admin/branding', ['appLogo' => ''])->assertOk();
        $this->putJson('/api/admin/branding', ['appLogo' => $this->logo(), 'onlyIfUnconfigured' => true])->assertOk()->assertJsonPath('appLogo', '');
        $this->getJson('/api/branding')->assertJsonPath('appLogo', '');
    }

    public function test_simple_svg_logo_can_be_saved(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        $logo = 'data:image/svg+xml;base64,'.base64_encode('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><path fill="#123456" d="M0 0h24v24H0z"/></svg>');
        $this->putJson('/api/admin/branding', ['appLogo' => $logo])->assertOk();
        $this->getJson('/api/branding')->assertJsonPath('appLogo', $logo);
    }
}
