<?php

namespace Tests\Feature;

use App\Models\MacSearch;
use App\Models\MacSearchResult;
use App\Models\MikrotikRouter;
use App\Models\User;
use App\Services\MacAddressResolverService;
use App\Services\Mikrotik\MikrotikRestClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Búsqueda por nombre, documento o número de abonado.
 */
class TextSearchTest extends TestCase
{
    use RefreshDatabase;

    private MikrotikRouter $router;

    protected function setUp(): void
    {
        parent::setUp();

        $this->router = MikrotikRouter::create([
            'name' => 'Router Centro',
            'host' => '10.10.10.1',
            'api_port' => 443,
            'api_user' => 'api-lectura',
            'api_password' => encrypt('secreto'),
            'municipality' => 'Medellín',
            'is_active' => true,
            'priority' => 1,
        ]);
    }

    /** Tablas simuladas del router: cuentas PPPoE, sesiones y leases. */
    private function directory(): void
    {
        $sources = [
            'ppp_secret' => [
                ['.id' => '*1', 'name' => '10234', 'comment' => 'JUAN PÉREZ GÓMEZ CC 1.032.456.789', 'remote-address' => '', 'disabled' => 'false'],
                ['.id' => '*2', 'name' => '10235', 'comment' => 'MARÍA LÓPEZ CC 43555666', 'remote-address' => '100.64.9.9', 'last-caller-id' => 'AA:BB:CC:00:00:09', 'disabled' => 'false'],
            ],
            'ppp' => [
                ['.id' => '*A', 'name' => '10234', 'address' => '100.64.1.10', 'caller-id' => 'AA:BB:CC:00:00:01'],
                // Sesión autenticada por RADIUS: no tiene secret local.
                ['.id' => '*B', 'name' => 'radius-20999', 'address' => '100.64.1.20', 'caller-id' => 'AA:BB:CC:00:00:02'],
            ],
            'dhcp' => [
                ['.id' => '*C', 'address' => '192.168.10.50', 'mac-address' => 'AA:BB:CC:00:00:03', 'host-name' => '30777', 'dynamic' => 'true', 'status' => 'bound'],
                ['.id' => '*D', 'address' => '192.168.10.51', 'mac-address' => 'AA:BB:CC:00:00:04', 'comment' => 'Pedro Ramírez abonado 30888', 'dynamic' => 'false', 'status' => 'bound'],
                // Lease sin comentario ni host name: solo IP y MAC.
                ['.id' => '*E', 'address' => '192.168.10.52', 'mac-address' => 'AA:BB:CC:00:00:05', 'dynamic' => 'true', 'status' => 'bound'],
            ],
            'error' => null,
            'partial' => false,
        ];

        $this->mock(MikrotikRestClient::class)
            ->shouldReceive('collectDirectory')
            ->andReturn([$this->router->id => $sources]);
    }

    private function search(string $query)
    {
        return $this->actingAs(User::factory()->create())->postJson('/search', ['mac' => $query]);
    }

    public function test_nombre_sin_tildes_encuentra_la_sesion_pppoe_por_el_comentario(): void
    {
        $this->directory();

        $this->search('juan perez')
            ->assertOk()
            ->assertJsonPath('search_type', 'text')
            ->assertJsonPath('mac', null)
            ->assertJsonPath('count', 1)
            ->assertJsonPath('results.0.ip_address', '100.64.1.10')
            ->assertJsonPath('results.0.mac_address', 'AA:BB:CC:00:00:01')
            ->assertJsonPath('results.0.mechanism', 'pppoe_active')
            ->assertJsonPath('results.0.matched_field', 'Comentario PPPoE')
            ->assertJsonPath('results.0.matched_value', 'JUAN PÉREZ GÓMEZ CC 1.032.456.789');

        $this->assertDatabaseHas('mac_searches', ['search_type' => 'text', 'mac_input' => 'juan perez', 'mac_normalized' => null]);
        $this->assertDatabaseHas('mac_search_results', ['ip_address' => '100.64.1.10', 'matched_field' => 'Comentario PPPoE']);
    }

    public function test_documento_con_o_sin_puntos_y_abonado_por_usuario_pppoe(): void
    {
        $this->directory();

        $this->search('1032456789')->assertJsonPath('results.0.ip_address', '100.64.1.10');
        $this->search('1.032.456.789')->assertJsonPath('results.0.ip_address', '100.64.1.10');
        $this->search('10234')
            ->assertJsonPath('results.0.ip_address', '100.64.1.10')
            ->assertJsonPath('results.0.matched_field', 'Usuario PPPoE');
    }

    public function test_los_numeros_deben_coincidir_completos(): void
    {
        $this->directory();

        // 1032 es parte del documento 1032456789 y 1023 del abonado 10234: no deben coincidir.
        $this->search('1032')->assertJsonPath('count', 0);
        $this->search('1023')->assertJsonPath('count', 0);
    }

    public function test_una_cuenta_sin_sesion_activa_se_informa_sin_ip(): void
    {
        $this->directory();

        $this->search('maria lopez')
            ->assertOk()
            ->assertJsonPath('count', 0)
            ->assertJsonPath('status', 'no_results')
            ->assertJsonPath('unresolved.0.account', '10235')
            ->assertJsonPath('unresolved.0.reason', 'Cuenta PPPoE sin sesión activa')
            ->assertJsonPath('unresolved.0.fixed_ip', '100.64.9.9')
            ->assertJsonPath('unresolved.0.last_mac', 'AA:BB:CC:00:00:09');

        $this->assertSame('10235', MacSearch::first()->meta['unresolved'][0]['account']);
    }

    public function test_sesion_radius_sin_secret_local_se_encuentra_por_usuario(): void
    {
        $this->directory();

        $this->search('20999')
            ->assertJsonPath('count', 1)
            ->assertJsonPath('results.0.ip_address', '100.64.1.20');
    }

    public function test_leases_dhcp_por_host_name_y_por_comentario(): void
    {
        $this->directory();

        $this->search('30777')
            ->assertJsonPath('results.0.ip_address', '192.168.10.50')
            ->assertJsonPath('results.0.matched_field', 'Active host DHCP')
            ->assertJsonPath('results.0.mechanism', 'dhcp_active');

        $this->search('pedro ramirez')
            ->assertJsonPath('results.0.ip_address', '192.168.10.51')
            ->assertJsonPath('results.0.matched_field', 'Comentario DHCP')
            ->assertJsonPath('results.0.mechanism', 'dhcp_static');
    }

    public function test_lease_con_dato_solo_en_active_host_usa_la_ip_y_mac_activas(): void
    {
        $this->mock(MikrotikRestClient::class)
            ->shouldReceive('collectDirectory')
            ->andReturn([$this->router->id => [
                'ppp_secret' => [], 'ppp' => [],
                'dhcp' => [[
                    'address' => '0.0.0.0', 'mac-address' => 'AA:BB:CC:00:00:07',
                    'active-address' => '192.168.10.77', 'active-mac-address' => 'AA:BB:CC:00:00:77',
                    'active-host-name' => 'ABN-40111', 'dynamic' => 'false', 'status' => 'bound',
                ]],
                'error' => null, 'partial' => false,
            ]]);

        $this->search('40111')
            ->assertJsonPath('results.0.ip_address', '192.168.10.77')
            ->assertJsonPath('results.0.mac_address', 'AA:BB:CC:00:00:77')
            ->assertJsonPath('results.0.matched_field', 'Active host DHCP');
    }

    public function test_el_modal_de_novedades_aparece_solo_al_iniciar_sesion(): void
    {
        $user = User::factory()->create(['email' => 'op@interya.com', 'password' => bcrypt('Password#2026')]);

        $this->post('/login', ['email' => 'op@interya.com', 'password' => 'Password#2026'])
            ->assertSessionHas('whats_new');
        $this->get('/')->assertOk()->assertSee('whatsNewModal', false);

        // Siguiente navegación: ya no.
        $this->actingAs($user)->get('/')->assertOk()->assertDontSee('whatsNewModal', false);
    }

    public function test_un_texto_demasiado_corto_se_rechaza_sin_consultar_routers(): void
    {
        $this->mock(MikrotikRestClient::class)->shouldReceive('collectDirectory')->never();

        $this->search('ab')->assertStatus(422)->assertJsonValidationErrors('mac');
        $this->assertSame(0, MacSearch::count());
    }

    public function test_demasiadas_coincidencias_se_recortan_y_se_avisa(): void
    {
        $leases = [];
        foreach (range(1, 60) as $i) {
            $leases[] = ['address' => "10.9.0.{$i}", 'mac-address' => sprintf('AA:BB:CC:DD:00:%02X', $i), 'comment' => "Cliente Gomez {$i}", 'dynamic' => 'true', 'status' => 'bound'];
        }

        $this->mock(MikrotikRestClient::class)
            ->shouldReceive('collectDirectory')
            ->andReturn([$this->router->id => ['ppp_secret' => [], 'ppp' => [], 'dhcp' => $leases, 'error' => null, 'partial' => false]]);

        $this->search('gomez')
            ->assertJsonPath('truncated', true)
            ->assertJsonPath('count', MacAddressResolverService::TEXT_RESULT_LIMIT);
    }

    public function test_el_historial_y_el_detalle_muestran_la_busqueda_por_texto(): void
    {
        $this->directory();
        $user = User::factory()->create();

        $id = $this->actingAs($user)->postJson('/search', ['mac' => 'juan perez'])->json('search_id');

        $this->actingAs($user)->get('/search/history')->assertOk()->assertSee('«juan perez»', false);
        $this->actingAs($user)->get("/search/{$id}")->assertOk()->assertSee('Comentario PPPoE');
    }

    public function test_la_mac_se_sigue_buscando_por_mac(): void
    {
        $this->assertTrue(MacAddressResolverService::looksLikeMac('aa:bb:cc:dd:ee:ff'));
        $this->assertTrue(MacAddressResolverService::looksLikeMac('AA-BB-CC-DD-EE-FF'));
        $this->assertTrue(MacAddressResolverService::looksLikeMac('aabbccddeeff'));
        $this->assertTrue(MacAddressResolverService::looksLikeMac('aabb.ccdd.eeff'));
        // Tiene 12 caracteres hexadecimales, pero es un nombre con documento.
        $this->assertFalse(MacAddressResolverService::looksLikeMac('Abad 1020304050'));
        $this->assertFalse(MacAddressResolverService::looksLikeMac('juan perez'));
    }
}
