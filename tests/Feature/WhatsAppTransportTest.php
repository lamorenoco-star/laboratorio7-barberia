<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\WhatsApp\EvolutionClient;
use App\Services\WhatsAppService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Mockery\MockInterface;
use Tests\TestCase;

class WhatsAppTransportTest extends TestCase
{
    use RefreshDatabase;

    public function test_cloud_plain_text_and_templates_use_only_the_fake_http_transport(): void
    {
        config([
            'services.whatsapp.driver' => 'cloud',
            'services.whatsapp.token' => 'ficticio-en-pruebas',
            'services.whatsapp.phone_number_id' => 'sandbox-local',
            'services.whatsapp.default_country' => '57',
            'services.whatsapp.template_language' => 'es_CO',
        ]);
        $url = 'https://graph.facebook.com/v20.0/sandbox-local/messages';
        Http::preventStrayRequests();
        Http::fake([
            $url => Http::sequence()->push(['messages' => []], 200)->push([], 400)
                ->push(['messages' => []], 200)->push([], 400),
        ]);

        $sender = app(WhatsAppService::class);
        $this->assertTrue($sender->usesTemplates());
        $this->assertTrue($sender->isConfigured());
        $this->assertFalse($sender->sendText('', 'Ignorado'));
        $this->assertTrue($sender->sendText('300 000 0000', 'Aviso simulado'));
        $this->assertFalse($sender->sendText('+573000000000', 'Rechazado por la API ficticia'));
        $this->assertTrue($sender->sendTemplate('300 000 0000', 'recordatorio_prueba', ['Ana', 30]));
        $this->assertFalse($sender->sendTemplate('+573000000000', 'otra_plantilla', [], 'es'));
        $this->assertFalse($sender->sendTemplate('', 'sin_destinatario'));

        Http::assertSentCount(4);
        Http::assertSent(fn (Request $request) => $request->url() === $url
            && ($request['type'] ?? null) === 'text'
            && $request['to'] === '573000000000'
            && $request['text']['body'] === 'Aviso simulado');
        Http::assertSent(fn (Request $request) => ($request['type'] ?? null) === 'template'
            && $request['template']['name'] === 'recordatorio_prueba'
            && $request['template']['language']['code'] === 'es_CO'
            && $request['template']['components'][0]['parameters'] === [
                ['type' => 'text', 'text' => 'Ana'], ['type' => 'text', 'text' => '30'],
            ]);

        config(['services.whatsapp.token' => null, 'services.whatsapp.phone_number_id' => null]);
        $this->assertFalse($sender->isConfigured());
        $this->assertFalse($sender->sendText('300 000 0000', 'Sin configuración'));
        $this->assertFalse($sender->sendTemplate('300 000 0000', 'sin_configuracion'));
        Http::assertSentCount(4);
    }

    public function test_evolution_falls_back_to_text_and_admin_uses_only_the_fake_client(): void
    {
        Http::preventStrayRequests();
        Http::fake();
        $webhook = 'https://barberia-laboratorio.invalid/webhook';
        config(['services.whatsapp.driver' => 'evolution', 'services.evolution.webhook_url' => $webhook]);

        $this->mock(EvolutionClient::class, function (MockInterface $client) use ($webhook): void {
            $client->shouldReceive('isConfigured')->andReturn(true);
            $client->shouldReceive('sendText')->once()->with('573000000000', 'Texto alternativo')->andReturn(true);
            $client->shouldReceive('instance')->andReturn('laboratorio');
            $client->shouldReceive('baseUrl')->andReturn('https://evolution.invalid');
            $client->shouldReceive('state')->andReturn('open');
            $client->shouldReceive('findWebhook')->once()->andReturn(['url' => $webhook]);
            $client->shouldReceive('ensureInstance')->twice()->andReturn(true);
            $client->shouldReceive('ensureWebhook')->once()->with($webhook)->andReturn(true);
            $client->shouldReceive('connect')->once()->andReturn([
                'state' => 'open', 'qr' => null, 'pairing_code' => null, 'count' => null,
            ]);
            $client->shouldReceive('setWebhook')->once()->with($webhook, true)->andReturn(true);
            $client->shouldReceive('resetInstance')->once()->with($webhook)->andReturn(true);
        });

        $sender = app(WhatsAppService::class);
        $this->assertFalse($sender->usesTemplates());
        $this->assertTrue($sender->isConfigured());
        $this->assertTrue($sender->sendTemplate('300 000 0000', 'plantilla', ['Ana', 'Texto alternativo']));
        $this->assertFalse($sender->sendTemplate('300 000 0000', 'plantilla'));

        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->get(route('whatsapp.index'))->assertOk()->assertViewHas('configured', true);
        $this->getJson(route('whatsapp.status'))->assertOk()
            ->assertJson(['connected' => true, 'instance' => 'laboratorio']);
        $this->postJson(route('whatsapp.connect'))->assertOk()->assertJsonPath('state', 'open');
        $this->post(route('whatsapp.webhook'))->assertRedirect(route('whatsapp.index'))->assertSessionHas('success');
        $this->post(route('whatsapp.logout'))->assertRedirect(route('whatsapp.index'))->assertSessionHas('success');
        Http::assertNothingSent();
    }
}
