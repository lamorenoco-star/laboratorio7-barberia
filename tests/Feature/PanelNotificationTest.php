<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\PushSubscription;
use App\Models\Service;
use App\Models\Turn;
use App\Models\User;
use App\Services\PushSender;
use App\Services\WhatsAppService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

class PanelNotificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_service_reminders_mark_only_successful_deliveries_during_their_window(): void
    {
        $this->travelTo(Carbon::parse('2026-12-01 10:30:00', config('app.timezone')));
        $barber = User::factory()->create(['role' => 'barbero']);
        $service = Service::create(['name' => 'Corte de prueba', 'price' => 25000, 'duration_minutes' => 30]);
        $appointmentData = [
            'barber_id' => $barber->id, 'service_id' => $service->id, 'service_price' => 25000,
            'client_name' => 'Cliente de prueba', 'appointment_date' => now()->toDateString(),
            'attendance_status' => 'presente', 'status' => 'confirmada',
        ];
        $due = Appointment::create($appointmentData + [
            'client_phone' => '3000000001', 'started_at' => now()->subMinutes(20), 'appointment_time' => '10:00:00',
        ]);
        $early = Appointment::create($appointmentData + [
            'client_phone' => '3000000002', 'started_at' => now()->subMinutes(4), 'appointment_time' => '10:30:00',
        ]);
        $turn = Turn::create([
            'barber_id' => $barber->id, 'service_id' => $service->id, 'service_price' => 25000,
            'client_name' => 'Turno de prueba', 'client_phone' => '3000000003',
            'turn_date' => now()->toDateString(), 'turn_number' => 1,
            'status' => 'atendiendo', 'started_at' => now()->subMinutes(22),
        ]);

        Http::preventStrayRequests();
        Http::fake();
        $this->mock(WhatsAppService::class, function (MockInterface $service): void {
            $service->shouldReceive('sendText')->once()->with('3000000001', Mockery::on(
                fn ($message) => str_contains($message, 'tu cita'),
            ))->andReturn(true);
            $service->shouldReceive('sendText')->twice()->with('3000000003', Mockery::on(
                fn ($message) => str_contains($message, 'tu turno'),
            ))->andReturn(false);
        });

        $this->artisan('app:send-service-reminders')->expectsOutput('Recordatorios enviados: 1')->assertSuccessful();
        $this->assertNotNull($due->fresh()->reminder_sent_at);
        $this->assertNull($early->fresh()->reminder_sent_at);
        $this->assertNull($turn->fresh()->reminder_sent_at);
        $this->artisan('app:send-service-reminders')->expectsOutput('Recordatorios enviados: 0')->assertSuccessful();
        Http::assertNothingSent();
    }

    public function test_panel_push_refreshes_a_device_and_records_success_without_sending_any_network_request(): void
    {
        Http::preventStrayRequests();
        Http::fake();
        $this->mock(PushSender::class, function (MockInterface $sender): void {
            $sender->shouldReceive('isConfigured')->once()->andReturn(true);
            $sender->shouldReceive('send')->once()->withArgs(
                fn (PushSubscription $subscription, array $message, int $ttl) =>
                    $message['title'] === 'Avisos del equipo activados' && $ttl === 60,
            )->andReturn(['ok' => true, 'gone' => false, 'error' => null]);
            $sender->shouldReceive('send')->once()->withArgs(
                fn (PushSubscription $subscription, array $message, int $ttl) =>
                    $message['title'] === 'Prueba de avisos' && $ttl === 120,
            )->andReturn(['ok' => true, 'gone' => false, 'error' => null]);
        });

        $admin = User::factory()->create(['role' => 'admin']);
        $payload = [
            'endpoint' => 'https://fcm.googleapis.com/send/dispositivo-ficticio-lab',
            'keys' => ['p256dh' => 'clave-publica-ficticia', 'auth' => 'auth-ficticia'],
            'contentEncoding' => 'aes128gcm',
        ];
        $this->actingAs($admin)->postJson(route('staff.push.test'))->assertUnprocessable();
        $this->postJson(route('staff.push.store'), $payload)->assertOk()->assertJson(['ok' => true]);

        $payload['keys']['auth'] = 'auth-renovada-ficticia';
        $this->postJson(route('staff.push.store'), $payload)->assertOk();
        $subscription = $admin->pushSubscriptions()->sole();
        $this->assertSame('auth-renovada-ficticia', $subscription->auth);

        $this->postJson(route('staff.push.test'))->assertOk()->assertJson(['devices' => 1, 'sent' => 1, 'errors' => []]);
        $this->assertNotNull($subscription->fresh()->last_success_at);
        $this->deleteJson(route('staff.push.destroy'), ['endpoint' => $payload['endpoint']])->assertOk();
        $this->assertModelMissing($subscription);
        Http::assertNothingSent();
    }
}
