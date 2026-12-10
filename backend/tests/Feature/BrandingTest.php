<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BrandingTest extends TestCase
{
    use DatabaseMigrations;

    private string $testStorage;

    protected function setUp(): void
    {
        parent::setUp();
        $this->testStorage = sys_get_temp_dir().'/task-manager-branding-'.bin2hex(random_bytes(8));
        $this->app->useStoragePath($this->testStorage);
        Storage::fake('public');
        Storage::fake('s3', ['url' => 'https://task-manage-images.sgp1.digitaloceanspaces.com']);
        config(['uploads.logo_disk' => 'public']);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->testStorage);
        parent::tearDown();
    }

    private function logo(): string
    {
        return 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a6XcAAAAASUVORK5CYII=';
    }

    public function test_shared_logo_is_stored_in_spaces_visible_to_users_and_removed_from_its_original_disk(): void
    {
        config(['uploads.logo_disk' => 's3']);
        $this->getJson('/api/branding')->assertOk()->assertJsonPath('appLogo', null);
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        $url = $this->putJson('/api/admin/branding', ['appLogo' => $this->logo()])->assertOk()->json('appLogo');
        $row = DB::table('app_branding')->first();
        $this->assertSame('s3', $row->disk);
        $this->assertStringStartsWith('logos/', $row->path);
        $this->assertStringStartsWith('https://task-manage-images.sgp1.digitaloceanspaces.com/logos/', $url);
        $this->assertSame(base64_decode(explode(',', $this->logo(), 2)[1]), Storage::disk('s3')->get($row->path));
        $this->assertSame('public', Storage::disk('s3')->getVisibility($row->path));
        Sanctum::actingAs(User::factory()->create(['role' => 'user']));
        $this->getJson('/api/branding')->assertOk()->assertJsonPath('appLogo', $url)->assertJsonMissingPath('path')->assertJsonMissingPath('disk');
        $this->putJson('/api/admin/branding', ['appLogo' => ''])->assertForbidden();
        $this->getJson('/api/branding')->assertJsonPath('appLogo', $url);
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        config(['uploads.logo_disk' => 'public']);
        $this->putJson('/api/admin/branding', ['appLogo' => ''])->assertOk();
        $this->getJson('/api/branding')->assertJsonPath('appLogo', '');
        Storage::disk('s3')->assertMissing($row->path);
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
        $this->assertCount(0, Storage::disk('public')->allFiles());
    }

    public function test_legacy_migration_only_initializes_branding_once(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        $url = $this->putJson('/api/admin/branding', ['appLogo' => $this->logo(), 'onlyIfUnconfigured' => true])->assertOk()->json('appLogo');
        $this->putJson('/api/admin/branding', ['appLogo' => '', 'onlyIfUnconfigured' => true])->assertOk()->assertJsonPath('appLogo', $url);
        $this->assertCount(1, Storage::disk('public')->allFiles('logos'));
        $this->putJson('/api/admin/branding', ['appLogo' => ''])->assertOk();
        $this->putJson('/api/admin/branding', ['appLogo' => $this->logo(), 'onlyIfUnconfigured' => true])->assertOk()->assertJsonPath('appLogo', '');
        $this->getJson('/api/branding')->assertJsonPath('appLogo', '');
        $this->assertCount(0, Storage::disk('public')->allFiles('logos'));
    }

    public function test_svg_logo_is_written_as_an_svg_file(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><path fill="#123456" d="M0 0h24v24H0z"/></svg>';
        $url = $this->putJson('/api/admin/branding', ['appLogo' => 'data:image/svg+xml;base64,'.base64_encode($svg)])->assertOk()->json('appLogo');
        $row = DB::table('app_branding')->first();
        $this->assertStringEndsWith('.svg', $url);
        $this->assertSame($svg, Storage::disk('public')->get($row->path));
        $this->getJson('/api/branding')->assertJsonPath('appLogo', $url);
    }

    public function test_replacing_a_local_logo_with_spaces_cleans_the_old_local_file(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        $this->putJson('/api/admin/branding', ['appLogo' => $this->logo()])->assertOk();
        $oldPath = DB::table('app_branding')->value('path');
        config(['uploads.logo_disk' => 's3']);
        $this->putJson('/api/admin/branding', ['appLogo' => $this->logo()])->assertOk();
        Storage::disk('public')->assertMissing($oldPath);
        Storage::disk('s3')->assertExists(DB::table('app_branding')->value('path'));
    }

    public function test_embedded_logos_remain_readable_and_failed_upload_does_not_replace_them(): void
    {
        DB::table('app_branding')->insert(['id' => 1, 'logo' => $this->logo()]);
        $this->getJson('/api/branding')->assertOk()->assertJsonPath('appLogo', $this->logo());
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        Storage::shouldReceive('disk')->with('public')->andReturnSelf();
        Storage::shouldReceive('put')->andReturn(false);
        $this->putJson('/api/admin/branding', ['appLogo' => $this->logo()])->assertStatus(500);
        $this->getJson('/api/branding')->assertJsonPath('appLogo', $this->logo());
    }

    public function test_public_disk_logos_use_relative_storage_url_and_resolve_for_active_port(): void
    {
        $filesystems = require config_path('filesystems.php');
        $this->assertSame('/storage', $filesystems['disks']['public']['url']);

        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        $url = $this->putJson('http://localhost:8000/api/admin/branding', ['appLogo' => $this->logo()])->assertOk()->json('appLogo');
        $row = DB::table('app_branding')->first();
        $this->assertSame('http://localhost:8000/storage/'.$row->path, $url);

        // Existing rows saved with a stale host/port resolve against the request origin.
        DB::table('app_branding')->where('id', 1)->update(['logo' => 'http://localhost/storage/'.$row->path]);
        $this->getJson('http://localhost:8000/api/branding')->assertOk()->assertJsonPath('appLogo', 'http://localhost:8000/storage/'.$row->path);
    }

    public function test_only_admins_set_colors_and_everyone_sees_them(): void
    {
        $this->putJson('/api/admin/branding/colors', ['accent' => '#2563eb'])->assertUnauthorized();
        Sanctum::actingAs(User::factory()->create(['role' => 'user']));
        $this->putJson('/api/admin/branding/colors', ['accent' => '#2563eb'])->assertForbidden();

        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        $this->putJson('/api/admin/branding/colors', ['accent' => 'red;'])->assertUnprocessable();
        $this->putJson('/api/admin/branding/colors', ['accent' => '#2563eb'])->assertOk();
        $this->putJson('/api/admin/branding/colors', ['background' => '#ffffff'])->assertOk();
        $this->getJson('/api/branding')->assertJsonPath('accent', '#2563eb')->assertJsonPath('background', '#ffffff');
    }
    public function test_only_admins_can_change_the_shared_system_name(): void
    {
        $this->getJson('/api/branding')->assertOk()->assertJsonPath('appName', 'Task Manager');
        $this->putJson('/api/admin/branding/name', ['appName' => 'Team Desk'])->assertUnauthorized();
        Sanctum::actingAs(User::factory()->create(['role' => 'user']));
        $this->putJson('/api/admin/branding/name', ['appName' => 'Team Desk'])->assertForbidden();
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        $this->putJson('/api/admin/branding/name', ['appName' => '  Team Desk  '])
            ->assertOk()->assertJsonPath('appName', 'Team Desk');
        $this->assertDatabaseHas('app_branding', ['id' => 1, 'app_name' => 'Team Desk']);
        Sanctum::actingAs(User::factory()->create(['role' => 'user']));
        $this->getJson('/api/branding')->assertOk()->assertJsonPath('appName', 'Team Desk');
    }

    public function test_system_name_validation_and_other_branding_changes_preserve_the_name(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        foreach (['', '   ', str_repeat('x', 101), ['invalid']] as $name) {
            $this->putJson('/api/admin/branding/name', ['appName' => $name])
                ->assertUnprocessable()->assertJsonValidationErrors('appName');
        }
        $this->putJson('/api/admin/branding/name', [])->assertUnprocessable();
        $this->putJson('/api/admin/branding/name', ['appName' => 'ក្រុមការងារ'])
            ->assertOk()->assertJsonPath('appName', 'ក្រុមការងារ');
        $this->putJson('/api/admin/branding/colors', ['accent' => '#2563eb'])->assertOk();
        $this->putJson('/api/admin/branding', ['appLogo' => $this->logo()])->assertOk();
        $this->getJson('/api/branding')->assertJsonPath('appName', 'ក្រុមការងារ');
        $this->putJson('/api/admin/branding/name', ['appName' => 'New name'])->assertOk();
        $this->getJson('/api/branding')->assertJsonPath('accent', '#2563eb');
        $this->assertCount(1, Storage::disk('public')->allFiles('logos'));
    }

}
