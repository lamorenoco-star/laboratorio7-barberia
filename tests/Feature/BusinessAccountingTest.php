<?php

namespace Tests\Feature;

use App\Models\CashSession;
use App\Models\CommissionPayment;
use App\Models\Expense;
use App\Models\Sale;
use App\Models\Supply;
use App\Models\SupplyDelivery;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BusinessAccountingTest extends TestCase
{
    use RefreshDatabase;

    public function test_cash_counts_cash_sales_and_expenses_but_excludes_electronic_payments(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $cashData = ['initial_amount' => 10000, 'notes' => 'Apertura de prueba'];
        $result = $this->actingAs($admin)->post(route('cash.open'), $cashData);
        $cash = CashSession::sole();
        $result->assertRedirect(route('cash.show', $cash));

        $this->post(route('cash.open'), $cashData)->assertRedirect(route('cash.index'))->assertSessionHas('error');
        $this->assertDatabaseCount('cash_sessions', 1);
        $this->get(route('cash.index'))->assertOk()->assertViewHas('openSession', fn ($session) => $session->is($cash));

        foreach (['efectivo' => 45000, 'nequi' => 15000] as $method => $amount) {
            Sale::create([
                'cash_session_id' => $cash->id, 'payment_method' => $method, 'total' => $amount,
                'commission_percentage' => 0, 'commission_amount' => 0, 'sold_at' => now(),
            ]);
        }

        $expenseData = [
            'category' => 'productos', 'description' => 'Inventario de muestra',
            'amount' => 3000, 'expense_date' => now()->toDateString(),
        ];
        $this->get(route('expenses.create'))->assertOk();
        $this->post(route('expenses.store'), $expenseData)->assertRedirect(route('expenses.index'));
        $expense = Expense::sole();
        $this->assertEquals($cash->id, $expense->cash_session_id);
        $this->get(route('expenses.edit', $expense))->assertOk();
        $this->put(route('expenses.update', $expense), array_replace($expenseData, ['amount' => 5000]))
            ->assertRedirect(route('expenses.index'));
        $this->get(route('expenses.index', [
            'from' => $expenseData['expense_date'], 'to' => $expenseData['expense_date'], 'category' => 'productos',
        ]))->assertOk()->assertViewHas('total', 5000.0);

        $this->get(route('cash.show', $cash))->assertOk()->assertViewHas('expected', 50000.0);
        $this->post(route('cash.close', $cash), ['counted_amount' => 49000, 'notes' => 'Cierre de prueba'])
            ->assertRedirect(route('cash.show', $cash));
        $this->assertDatabaseHas('cash_sessions', [
            'id' => $cash->id, 'status' => 'cerrada', 'closed_by' => $admin->id,
            'expected_amount' => 50000, 'counted_amount' => 49000, 'difference' => -1000,
        ]);
        $this->assertSame("Apertura de prueba\nCierre de prueba", $cash->fresh()->notes);
        $this->get(route('cash.show', $cash))->assertOk()->assertViewHas('expected', 50000.0);
        $this->post(route('cash.close', $cash), ['counted_amount' => 50000])->assertUnprocessable();
        $this->delete(route('expenses.destroy', $expense))->assertRedirect(route('expenses.index'));
        $this->assertModelMissing($expense);
    }

    public function test_supplies_and_payroll_use_the_barber_rate_and_preserve_delivery_history(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $barber = User::factory()->create(['role' => 'barbero', 'active' => true]);
        $day = now()->toDateString();
        $this->actingAs($admin)->get(route('supplies.create'))->assertOk();
        $supplyData = ['name' => 'Insumo de prueba', 'unit' => 'ud', 'cost' => 20000, 'default_percentage' => 10];
        $this->post(route('supplies.store'), $supplyData)->assertRedirect(route('supplies.index'));
        $supply = Supply::sole();
        $this->get(route('supplies.edit', $supply))->assertOk();
        $this->put(route('supplies.update', $supply), $supplyData + ['active' => true])
            ->assertRedirect(route('supplies.index'));
        $barber->supplyPercentages()->attach($supply->id, ['percentage' => 25]);
        $paymentData = ['barber_id' => $barber->id, 'paid_at' => $day, 'amount' => 4000];

        $this->post(route('commissions.store'), $paymentData)->assertSessionHasErrors('amount');
        $deliveryData = ['barber_id' => $barber->id, 'supply_id' => $supply->id, 'quantity' => 2, 'delivered_at' => $day];
        $this->post(route('supplies.deliveries.store'), array_replace($deliveryData, ['barber_id' => $admin->id]))
            ->assertUnprocessable();
        $this->post(route('supplies.deliveries.store'), $deliveryData)->assertRedirect(route('supplies.index'));
        $delivery = SupplyDelivery::sole();
        $this->assertEquals(10000, $delivery->amount);
        $this->assertEquals($admin->id, $delivery->registered_by);

        $this->get(route('supplies.index', ['barber' => $barber->id]))->assertOk()
            ->assertViewHas('deliveries', fn ($items) => $items->total() === 1)
            ->assertViewHas('rates', fn ($rates) => (float) $rates[$barber->id][$supply->id] === 25.0);

        $this->post(route('commissions.store'), array_replace($paymentData, ['amount' => 10001]))
            ->assertSessionHasErrors('amount');
        $this->post(route('commissions.store'), $paymentData)->assertRedirect(route('commissions.index'));
        $payment = CommissionPayment::sole();
        $this->get(route('commissions.index'))->assertOk()->assertViewHas('totalPending', 6000.0);
        $this->get(route('commissions.show', ['barber' => $barber, 'rango' => 'hoy']))
            ->assertOk()->assertViewHas('preset', 'hoy');
        $this->get(route('commissions.show', [
            'barber' => $barber, 'desde' => $day, 'hasta' => now()->addDay()->toDateString(),
        ]))->assertOk()->assertViewHas('pendingAll', 6000.0)
            ->assertViewHas('paidInRange', 4000.0)->assertViewHas('earnedSupplies', 10000.0);
        $this->get(route('commissions.show', $barber))->assertOk()->assertViewHas('preset', 'todo');
        $this->get(route('commissions.show', $admin))->assertNotFound();

        $this->delete(route('supplies.destroy', $supply))->assertRedirect(route('supplies.index'));
        $this->assertFalse($supply->fresh()->active);
        $this->assertModelExists($delivery);
        $this->delete(route('commissions.destroy', $payment))->assertRedirect(route('commissions.index'));
        $this->delete(route('supplies.deliveries.destroy', $delivery))->assertRedirect(route('supplies.index'));
        $this->delete(route('supplies.destroy', $supply))->assertRedirect(route('supplies.index'));
        $this->assertModelMissing($supply);
    }

    public function test_dashboard_respects_barber_scope_and_period_reports_reconcile_movement(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $first = User::factory()->create(['role' => 'barbero', 'active' => true, 'attention_mode' => 'llegada']);
        $second = User::factory()->create(['role' => 'barbero', 'active' => true]);
        $today = now()->toDateString();
        foreach ([[$first, 40000, 14000], [$second, 60000, 19000]] as [$barber, $amount, $commission]) {
            $sale = Sale::create([
                'barber_id' => $barber->id, 'payment_method' => 'efectivo', 'total' => $amount,
                'commission_amount' => $commission, 'commission_percentage' => 35, 'sold_at' => now(),
            ]);
            $sale->items()->create([
                'service_name' => 'Corte de muestra', 'price' => $amount, 'quantity' => 1, 'subtotal' => $amount,
                'commission_amount' => $commission, 'commission_percentage' => 35,
            ]);
        }
        Expense::create([
            'user_id' => $admin->id, 'category' => 'productos', 'description' => 'Prueba de contabilidad',
            'amount' => 12000, 'expense_date' => $today,
        ]);

        $this->actingAs($admin)->get(route('dashboard'))->assertOk()
            ->assertViewHas('salesTotal', 100000.0)->assertViewHas('profitToday', 55000.0);
        $this->actingAs($first)->get(route('dashboard'))->assertOk()
            ->assertViewHas('salesTotal', 40000.0)->assertViewHas('servicesCount', 1)->assertViewHas('isWalkIn', true);
        $this->actingAs($admin)->get(route('reports.index', ['start' => $today, 'end' => now()->addDay()->toDateString()]))
            ->assertOk()->assertViewHas('totalSales', 100000.0)->assertViewHas('salesCount', 2)
            ->assertViewHas('averageTicket', 50000.0)->assertViewHas('profit', 55000.0)
            ->assertViewHas('globalPending', 33000.0)->assertViewHas('byBarber', fn ($rows) => $rows->count() === 2);
    }
}
