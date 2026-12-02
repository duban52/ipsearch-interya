<?php

// RouterOS REST simulado para las pruebas del cliente (php -S … fake-routeros.php).
// Solo responde rutas de lectura con datos de prueba.

header('Content-Type: application/json');
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

$routes = [
    '/rest/ppp/secret' => [200, [
        ['.id' => '*1', 'name' => '000192', 'password' => 'clave-pppoe-secreta', 'comment' => '15326127  JAIRO ARCESIO HENAO CASTRILLON', 'disabled' => 'false'],
        // Comentario de dos líneas, como lo muestra Winbox.
        ['.id' => '*2', 'name' => 'adriana_b', 'comment' => "43104374 ADRIANA BERNAL ARANGO\nI009877", 'disabled' => 'false'],
        // Escrito en Winbox: la Ñ llega en Windows-1252 (byte 0xD1), no en UTF-8.
        ['.id' => '*3', 'name' => 'patino_c', 'comment' => '52000111 CAMILA PATI__NTILDE__O', 'disabled' => 'false'],
    ]],
    '/rest/ppp/active' => [200, [
        ['.id' => '*A', 'name' => '000192', 'address' => '192.168.21.62', 'caller-id' => '60:D2:DD:60:00:01'],
        ['.id' => '*B', 'name' => 'adriana_b', 'address' => '192.168.146.10', 'caller-id' => '60:D2:DD:10:00:01'],
        ['.id' => '*C', 'name' => 'patino_c', 'address' => '192.168.146.20', 'caller-id' => '60:D2:DD:20:00:01'],
    ]],
    // Tabla que el router no entrega: debe verse como cobertura parcial, no como "vacía".
    '/rest/ip/dhcp-server/lease' => [400, ['error' => 400, 'message' => 'Bad Request', 'detail' => 'unknown parameter']],
    // Menú inexistente en el equipo: normal, no es fallo.
    '/rest/ip/hotspot/ip-binding' => [400, ['error' => 400, 'message' => 'Bad Request', 'detail' => 'no such command or directory (hotspot)']],
    '/rest/ip/arp' => [200, []],
];

[$code, $body] = $routes[$path] ?? [404, ['error' => 404, 'message' => 'Not Found']];
http_response_code($code);
echo str_replace('__NTILDE__', "\xD1", json_encode($body));
