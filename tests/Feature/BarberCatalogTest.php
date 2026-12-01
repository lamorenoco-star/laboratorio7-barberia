<?php

namespace Tests\Feature;

use App\Models\Sale;
use App\Models\Service;
use App\Models\Supply;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class BarberCatalogTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_creates_and_filters_a_barber_and_preserves_sales_when_deactivating(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $service = Service::create(['name' => 'Corte piloto', 'price' => 25000, 'duration_minutes' => 30, 'active' => true]);
        $supply = Supply::create(['name' => 'Insumo piloto', 'cost' => 2000, 'default_percentage' => 10, 'active' => true]);
        $this->actingAs($admin)->get(route('barbers.create'))->assertOk();
        $this->post(route('barbers.store'), [
            'name' => 'Barbero piloto', 'specialty' => 'Corte de prueba',
            'attention_mode' => 'citas', 'offered_services_present' => 1,
            'offered_services' => [$service->id => $service->id],
            'service_commissions' => [$service->id => 31],
            'supply_percentages' => [$supply->id => 30],
        ])->assertRedirect(route('barbers.index'));
        $barber = User::barbers()->sole();
        $this->assertTrue($barber->active);
        $this->assertStringEndsWith('@sin-acceso.local', $barber->email);
        $this->assertEquals(31, $barber->commissionPercentFor($service->id));
        $this->assertEquals(30, $barber->supplyPercentFor($supply));
        $this->assertTrue($barber->offeredServices()->get()->contains($service));
        $this->get(route('barbers.index', ['search' => 'Corte de prueba']))->assertOk()
            ->assertViewHas('users', fn ($users) => $users->total() === 1)
            ->assertSee('Barbero piloto');

        $this->patch(route('barbers.toggle', $barber))->assertRedirect(route('barbers.index'));
        $this->assertFalse($barber->fresh()->active);
        $this->patch(route('barbers.toggle', $barber))->assertRedirect(route('barbers.index'));
        $this->assertTrue($barber->fresh()->active);
        $this->patch(route('barbers.toggle', $admin))->assertNotFound();
        $this->delete(route('barbers.destroy', $admin))->assertForbidden();

        $sale = Sale::create([
            'barber_id' => $barber->id, 'total' => 25000, 'payment_method' => 'efectivo',
            'commission_amount' => 7500, 'commission_percentage' => 30, 'sold_at' => now(),
        ]);
        $this->delete(route('barbers.destroy', $barber))->assertRedirect(route('barbers.index'));
        $this->assertModelExists($sale);
        $this->assertFalse($barber->fresh()->active);
        $this->assertModelExists($barber);
    }

    public function test_admin_replaces_a_profile_photo_and_removes_files_for_a_barber_without_sales(): void
    {
        Storage::fake('public');
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->post(route('barbers.store'), [
            'name' => 'Perfil con foto',
            'photo' => UploadedFile::fake()->image('retrato.jpg', 18, 18),
        ])->assertRedirect(route('barbers.index'));
        $barber = User::barbers()->sole();
        $old = $barber->photo_path;
        Storage::disk('public')->assertExists($old);

        $this->put(route('barbers.update', $barber), [
            'name' => $barber->name, 'active' => true, 'photo' => UploadedFile::fake()->image('nuevo.jpg', 19, 19),
        ])->assertRedirect(route('barbers.index'));
        $new = $barber->fresh()->photo_path;
        $this->assertNotSame($old, $new);
        Storage::disk('public')->assertMissing($old);
        Storage::disk('public')->assertExists($new);

        $this->delete(route('barbers.destroy', $barber))->assertRedirect(route('barbers.index'));
        $this->assertModelMissing($barber);
        Storage::disk('public')->assertMissing($new);
    }

    public function test_service_catalog_search_and_media_lifecycle(): void
    {
        Storage::fake('public');
        $admin = User::factory()->create(['role' => 'admin']);
        $data = ['name' => 'Corte básico de prueba', 'price' => 25000, 'duration_minutes' => 30];
        $this->actingAs($admin)->get(route('services.create'))->assertOk();
        $this->post(route('services.store'), $data + [
            'image' => UploadedFile::fake()->image('servicio.jpg', 20, 20),
        ])->assertRedirect(route('services.index'));
        $service = Service::sole();
        $original = $service->image_path;
        Storage::disk('public')->assertExists($original);
        $this->get(route('services.index', ['search' => 'básico de prueba']))->assertOk()->assertSee($service->name);
        $this->get(route('services.edit', $service))->assertOk();
        $this->put(route('services.update', $service), $data + [
            'active' => true, 'image' => UploadedFile::fake()->image('servicio-nuevo.jpg', 25, 25),
        ])->assertRedirect(route('services.index'));
        $replacement = $service->fresh()->image_path;
        Storage::disk('public')->assertMissing($original);
        Storage::disk('public')->assertExists($replacement);
        $this->delete(route('services.destroy', $service))->assertRedirect(route('services.index'));
        $this->assertModelMissing($service);
        Storage::disk('public')->assertMissing($replacement);
    }
}
