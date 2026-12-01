<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class StoreLogoSettingsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $permission = Permission::findOrCreate('settings.manage', 'web');
        $user = User::factory()->create(['is_active' => true]);
        $user->givePermissionTo($permission);

        $this->actingAs($user);
    }

    public function test_shop_logo_upload_is_saved_globally_and_replaces_the_previous_file(): void
    {
        $oldPath = 'shop-logos/old-logo.png';
        Storage::disk('public')->put($oldPath, 'old logo');
        Setting::put('shop_logo_path', $oldPath);

        $this->from(route('settings.edit'))
            ->put(route('settings.update'), [
                'shop_name' => 'SuperShop',
                'currency_symbol' => '$',
                'currency_position' => 'before',
                'shop_logo' => UploadedFile::fake()->image('new-logo.png'),
            ])
            ->assertRedirect(route('settings.edit'))
            ->assertSessionHas('success');

        $newPath = Setting::get('shop_logo_path');

        $this->assertNotSame($oldPath, $newPath);
        $this->assertDatabaseHas('settings', ['key' => 'shop_logo_path', 'value' => $newPath]);
        Storage::disk('public')->assertExists($newPath);
        Storage::disk('public')->assertMissing($oldPath);
        $this->assertSame(Storage::disk('public')->url($newPath), shop_logo_url());
    }

    public function test_shop_logo_upload_rejects_non_images_without_replacing_the_saved_logo(): void
    {
        $oldPath = 'shop-logos/current-logo.png';
        Storage::disk('public')->put($oldPath, 'existing logo');
        Setting::put('shop_logo_path', $oldPath);

        $this->from(route('settings.edit'))
            ->put(route('settings.update'), [
                'shop_name' => 'SuperShop',
                'currency_symbol' => '$',
                'currency_position' => 'before',
                'shop_logo' => UploadedFile::fake()->create('not-an-image.txt', 1, 'text/plain'),
            ])
            ->assertRedirect(route('settings.edit'))
            ->assertSessionHasErrors('shop_logo');

        $this->assertSame($oldPath, Setting::get('shop_logo_path'));
        Storage::disk('public')->assertExists($oldPath);
    }

    public function test_saved_global_logo_is_shown_in_settings_and_shared_brand_component(): void
    {
        $path = 'shop-logos/current-logo.png';
        Storage::disk('public')->put($path, 'existing logo');
        Setting::put('shop_logo_path', $path);

        $response = $this->get(route('settings.edit'))->assertOk();
        $response->assertSee(e(shop_logo_url()), false);
        $response->assertSee('enctype="multipart/form-data"', false);
        $response->assertSee('name="shop_logo"', false);

        $brand = view('partials.shop-logo')->render();
        $this->assertStringContainsString(e(shop_logo_url()), $brand);
        $this->assertStringContainsString('shop-logo-image', $brand);
    }
}
