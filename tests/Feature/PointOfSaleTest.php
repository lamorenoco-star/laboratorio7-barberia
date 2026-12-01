<?php

namespace Tests\Feature;

use App\Models\CashSession;
use App\Models\PosProduct;
use App\Models\Sale;
use App\Models\Service;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PointOfSaleTest extends TestCase
{
    use RefreshDatabase;

    public function test_inventory_filters_by_reference_and_checks_adjustments(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $productData = [
            'name' => 'Pomada de prueba',
            'reference' => 'POS-POM',
            'category' => 'Cabello',
            'sale_price' => 12000,
            'cost_price' => 7000,
            'stock' => 3,
            'min_stock' => 4,
            'active' => true,
        ];

        $this->actingAs($admin)->post(route('pos.products.store'), $productData)
            ->assertRedirect(route('pos.inventory'));
        $product = PosProduct::sole();
        $this->get(route('pos.inventory', ['q' => 'POS-POM']))
            ->assertOk()
            ->assertViewHas('stats', ['count' => 1, 'stock' => 3, 'low' => 1])
            ->assertSee('Pomada de prueba');
        $this->get(route('pos.index'))->assertOk()->assertSee('Pomada de prueba');

        $this->from(route('pos.inventory'))->post(route('pos.products.stock', $product), ['adjustment' => -4])
            ->assertRedirect(route('pos.inventory'))->assertSessionHas('error');
        $this->assertSame(3, $product->fresh()->stock);

        $this->post(route('pos.products.stock', $product), ['adjustment' => 2])
            ->assertRedirect(route('pos.inventory'));
        $this->assertSame(5, $product->fresh()->stock);

        $this->put(route('pos.products.update', $product), array_replace($productData, ['stock' => 5, 'active' => false]))
            ->assertRedirect(route('pos.inventory'));
        $this->get(route('pos.index'))->assertOk()->assertViewHas('products', fn ($items) => $items->isEmpty());
        $this->postJson(route('pos.store'), [
            'payment_method' => 'efectivo',
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ])->assertUnprocessable()->assertJsonValidationErrors('items');

        $this->delete(route('pos.products.destroy', $product))->assertRedirect(route('pos.inventory'));
        $this->assertModelMissing($product);
    }

    public function test_pos_sales_and_returns_update_stock_and_rollback_an_incomplete_sale(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $cash = CashSession::create([
            'opened_by' => $admin->id, 'initial_amount' => 10000, 'status' => 'abierta', 'opened_at' => now(),
        ]);
        $pomade = PosProduct::create(['name' => 'Pomada', 'sale_price' => 10000, 'stock' => 5, 'active' => true]);
        $shampoo = PosProduct::create(['name' => 'Champú', 'sale_price' => 9000, 'stock' => 1, 'active' => true]);

        $this->actingAs($admin)->postJson(route('pos.store'), [
            'payment_method' => 'efectivo',
            'items' => [
                ['product_id' => $pomade->id, 'quantity' => 2],
                ['product_id' => $shampoo->id, 'quantity' => 2],
            ],
        ])->assertUnprocessable()->assertJsonValidationErrors('items');
        $this->assertDatabaseCount('sales', 0);
        $this->assertSame(5, $pomade->fresh()->stock);

        $this->post(route('pos.store'), [
            'payment_method' => 'efectivo', 'client_name' => 'Cliente POS',
            'sold_at' => now()->toDateTimeString(),
            'items' => [['product_id' => $pomade->id, 'quantity' => 3, 'price' => 12000]],
        ])->assertRedirect(route('pos.index'));
        $sale = Sale::sole();
        $item = $sale->items()->sole();
        $this->assertNull($sale->barber_id);
        $this->assertEquals($cash->id, $sale->cash_session_id);
        $this->assertEquals(36000, $sale->total);
        $this->assertEquals(0, $item->commission_amount);
        $this->assertSame(2, $pomade->fresh()->stock);

        $day = now()->toDateString();
        $this->get(route('pos.history', ['from' => $day, 'to' => $day, 'payment_method' => 'efectivo', 'q' => $sale->id]))
            ->assertOk()
            ->assertViewHas('totals', ['count' => 1, 'amount' => 36000.0, 'average' => 36000.0]);

        $this->post(route('sales.items.return', [$sale, $item]), ['quantity' => 1])->assertSessionHas('success');
        $this->assertSame(3, $pomade->fresh()->stock);
        $this->assertEquals(1, $item->fresh()->returned_quantity);
        $this->postJson(route('sales.items.return', [$sale, $item]), ['quantity' => 3])
            ->assertUnprocessable()->assertJsonValidationErrors('quantity');
        $this->assertSame(3, $pomade->fresh()->stock);

        $this->delete(route('sales.destroy', $sale))->assertRedirect(route('sales.index'));
        $this->assertSame(5, $pomade->fresh()->stock);
        $this->assertModelMissing($sale);
    }

    public function test_a_service_sale_applies_its_own_commission_and_uses_barber_permissions(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $barber = User::factory()->create(['role' => 'barbero', 'commission_percentage' => 40, 'active' => true]);
        $other = User::factory()->create(['role' => 'barbero', 'active' => true]);
        $service = Service::create(['name' => 'Corte técnico', 'price' => 25000, 'duration_minutes' => 30, 'active' => true]);
        $barber->serviceCommissions()->attach($service->id, ['percentage' => 25]);
        $day = now()->toDateString();
        $data = [
            'barber_id' => $barber->id, 'client_name' => 'Cliente simulado', 'payment_method' => 'nequi',
            'sold_at' => $day.' 10:00:00', 'notes' => 'Prueba de venta',
            'items' => [['service_id' => $service->id, 'price' => 30000, 'quantity' => 2]],
        ];

        $this->actingAs($other)->post(route('sales.store'), $data)->assertForbidden();
        $this->actingAs($admin)->post(route('sales.store'), array_replace($data, ['barber_id' => $admin->id]))
            ->assertUnprocessable();
        $this->get(route('sales.create'))->assertOk()->assertViewHas('barbers', fn ($items) => $items->contains($barber));

        $result = $this->actingAs($barber)->post(route('sales.store'), $data);
        $sale = Sale::sole();
        $item = $sale->items()->sole();
        $result->assertRedirect(route('sales.show', $sale));
        $this->assertEquals(60000, $sale->total);
        $this->assertEquals(15000, $sale->commission_amount);
        $this->assertEquals(25, $item->commission_percentage);
        $this->assertEquals(15000, $item->commission_amount);
        $this->get(route('sales.show', $sale))->assertOk();
        $this->get(route('sales.receipt', $sale))->assertOk()->assertSee('Corte técnico');
        $this->delete(route('sales.destroy', $sale))->assertForbidden();
        $this->actingAs($other)->get(route('sales.show', $sale))->assertForbidden();
        $this->get(route('sales.index'))->assertOk()->assertViewHas('totals', fn ($totals) => $totals['count'] === 0);

        $filters = ['from' => $day, 'to' => $day, 'barber_id' => $barber->id, 'payment_method' => 'nequi'];
        $this->actingAs($admin)->get(route('sales.index', $filters))
            ->assertOk()->assertViewHas('totals', fn ($totals) => $totals['services'] === 2);
        $this->get(route('invoices.index', $filters + ['q' => $sale->id]))
            ->assertOk()->assertViewHas('totals', ['total' => 60000.0, 'count' => 1]);
        $this->get(route('invoices.show', $sale))->assertOk()->assertSee('Corte técnico');
        $this->post(route('sales.items.return', [$sale, $item]), ['quantity' => 1])->assertSessionHas('error');
    }
}
