<?php

namespace Tests\Feature;

use App\Models\MikrotikRouter;
use App\Models\User;
use App\Services\Mikrotik\MikrotikRestClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Tests\TestCase;

/**
 * El cliente real (curl_multi) contra un RouterOS simulado en localhost.
 */
class RouterClientResponsesTest extends TestCase
{
    use RefreshDatabase;

    private static $server;

    private static int $port;

    public static function setUpBeforeClass(): void
    {
        $sock = stream_socket_server('tcp://127.0.0.1:0');
        self::$port = (int) explode(':', stream_socket_get_name($sock, false))[1];
        fclose($sock);

        $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        self::$server = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:'.self::$port, __DIR__.'/../Fixtures/fake-routeros.php'],
            [['pipe', 'r'], ['file', $null, 'w'], ['file', $null, 'w']],
            $pipes,
        );

        // Esperar a que el servidor acepte conexiones.
        for ($i = 0; $i < 50; $i++) {
            if ($c = @fsockopen('127.0.0.1', self::$port, $e, $s, 0.1)) {
                fclose($c);

                return;
            }
            usleep(100_000);
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (is_resource(self::$server)) {
            proc_terminate(self::$server);
        }
    }

    private function router(): MikrotikRouter
    {
        return MikrotikRouter::create([
            'name' => 'Simulado',
            'host' => '127.0.0.1',
            'api_port' => self::$port,
            'api_user' => 'api',
            'api_password' => Crypt::encryptString('x'),
            'use_ssl' => false,
            'verify_ssl' => false,
            'is_active' => true,
            'priority' => 1,
            'connect_timeout_ms' => 2000,
            'read_timeout_ms' => 5000,
        ]);
    }

    public function test_un_400_inesperado_es_cobertura_parcial_y_la_contrasena_se_descarta(): void
    {
        $router = $this->router();

        $out = app(MikrotikRestClient::class)->collectDirectory([$router])[$router->id];

        $this->assertNull($out['error']);
        $this->assertTrue($out['partial'], 'Una tabla con HTTP 400 no puede pasar como "sin coincidencias".');
        $this->assertStringContainsString('HTTP 400', $out['partial_detail'][0]);
        $this->assertStringContainsString('unknown parameter', $out['partial_detail'][0]);

        $this->assertCount(3, $out['ppp_secret'], 'Una Ñ en Windows-1252 no puede vaciar la tabla.');
        $this->assertArrayNotHasKey('password', $out['ppp_secret'][0]);
        $this->assertSame('52000111 CAMILA PATIÑO', $out['ppp_secret'][2]['comment']);
    }

    public function test_parte_del_comentario_pppoe_de_dos_lineas_resuelve_la_ip(): void
    {
        $this->router();
        $user = User::factory()->create();

        $this->actingAs($user)->postJson('/search', ['mac' => 'I009877'])
            ->assertJsonPath('results.0.ip_address', '192.168.146.10')
            ->assertJsonPath('results.0.matched_field', 'Comentario PPPoE');

        $this->actingAs($user)->postJson('/search', ['mac' => 'adriana bernal'])
            ->assertJsonPath('results.0.ip_address', '192.168.146.10');

        // Con tilde o sin ella, aunque el router la guardó en Windows-1252.
        $this->actingAs($user)->postJson('/search', ['mac' => 'patino'])
            ->assertJsonPath('results.0.ip_address', '192.168.146.20');
        $this->actingAs($user)->postJson('/search', ['mac' => 'Patiño'])
            ->assertJsonPath('results.0.ip_address', '192.168.146.20');
    }

    public function test_decodificacion_mixta_utf8_y_windows_1252(): void
    {
        $rows = MikrotikRestClient::decodeJson("[{\"a\":\"Jos\u{e9}\"},{\"a\":\"MU\xD1OZ\"}]");

        $this->assertSame('José', $rows[0]['a'], 'El UTF-8 válido no debe tocarse.');
        $this->assertSame('MUÑOZ', $rows[1]['a']);
        $this->assertNull(MikrotikRestClient::decodeJson('<html>no es json</html>'));
    }

    public function test_un_menu_inexistente_no_es_fallo(): void
    {
        $router = $this->router();

        // Búsqueda MAC: hotspot responde "no such command" (equipo sin hotspot).
        $out = app(MikrotikRestClient::class)->collectSourcesMany([$router], 'AA:BB:CC:DD:EE:FF')[$router->id];

        $this->assertNull($out['error']);
        foreach ($out['partial_detail'] as $detail) {
            $this->assertStringNotContainsString('hotspot', $detail);
        }
    }

    public function test_la_cedula_del_comentario_pppoe_resuelve_la_ip_de_extremo_a_extremo(): void
    {
        $this->router();

        $this->actingAs(User::factory()->create())
            ->postJson('/search', ['mac' => '15326127'])
            ->assertOk()
            ->assertJsonPath('search_type', 'text')
            ->assertJsonPath('results.0.ip_address', '192.168.21.62')
            ->assertJsonPath('results.0.mac_address', '60:D2:DD:60:00:01')
            ->assertJsonPath('results.0.matched_field', 'Comentario PPPoE')
            ->assertJsonPath('partial_routers', ['Simulado'])
            ->assertJsonMissingPath('results.0.raw');
    }
}
