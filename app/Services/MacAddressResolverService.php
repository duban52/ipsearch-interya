<?php

namespace App\Services;

use App\Exceptions\SearchUnauthorizedException;
use App\Models\AuditLog;
use App\Models\MacSearch;
use App\Models\MacSearchResult;
use App\Models\MikrotikRouter;
use App\Models\User;
use App\Services\Mikrotik\MikrotikRestClient;
use Illuminate\Support\Facades\Log;

class MacAddressResolverService
{
    public function __construct(private readonly MikrotikRestClient $mikrotik) {}

    /** Máximo de dispositivos devueltos por una búsqueda por texto. */
    public const TEXT_RESULT_LIMIT = 50;

    /**
     * Resuelve una MAC, o un texto (nombre, documento, número de abonado),
     * en todos los routers activos.
     *
     * - MAC: se consulta DHCP, PPPoE activo, ARP y hotspot filtrando por MAC.
     * - Texto: se busca en el usuario y el comentario de las cuentas PPPoE
     *   (secret y sesión activa) y en el comentario y host name de los leases
     *   DHCP. Solo encuentra equipos que tengan ese dato registrado.
     *
     * @throws SearchUnauthorizedException
     */
    public function resolve(string $input, User $user): array
    {
        if (! $user->isActive()) {
            throw new SearchUnauthorizedException('Se requiere un usuario autenticado y activo.');
        }

        $input = trim($input);
        $type = self::looksLikeMac($input) ? 'mac' : 'text';
        $normalized = null;
        $tokens = [];

        if ($type === 'mac') {
            [$normalized] = self::normalizeMac($input);
        } else {
            $tokens = self::textTokens($input);

            if (mb_strlen(implode('', $tokens)) < 3) {
                throw new \InvalidArgumentException('Escribe una MAC completa, o al menos 3 caracteres de nombre, documento o número de abonado.');
            }
        }

        $started = microtime(true);

        $routers = MikrotikRouter::where('is_active', true)->orderBy('priority')->get();

        $results = [];
        $unresolved = [];
        $reachable = 0;
        $failures = [];
        $partialRouters = [];

        // Todos los routers a la vez: la espera es la del más lento.
        $allSources = match (true) {
            $routers->isEmpty() => [],
            $type === 'mac' => $this->mikrotik->collectSourcesMany($routers, $normalized),
            default => $this->mikrotik->collectDirectory($routers),
        };
        $duration = (int) round((microtime(true) - $started) * 1000);

        foreach ($routers as $router) {
            $sources = $allSources[$router->id] ?? ['error' => 'unreachable', 'error_detail' => null];

            if ($sources['error'] !== null) {
                $router->forceFill([
                    'last_checked_at' => now(),
                    'connectivity_status' => 'fail',
                ])->save();

                $failures[] = [
                    'router' => $router->name,
                    'error' => $sources['error'],
                    'detail' => $sources['error_detail'] ?? null,
                ];

                Log::warning('Mikrotik source error', [
                    'router' => $router->name,
                    'router_id' => $router->id,
                    'error' => $sources['error'],
                ]);

                continue;
            }

            $reachable++;
            $router->forceFill([
                'last_checked_at' => now(),
                'last_success_at' => now(),
                'connectivity_status' => 'ok',
            ])->save();

            if (! empty($sources['partial'])) {
                $partialRouters[] = $router->name;

                Log::warning('Mikrotik partial coverage', [
                    'router' => $router->name,
                    'detail' => $sources['partial_detail'] ?? [],
                ]);
            }

            if ($type === 'mac') {
                $found = $this->searchInSources($sources, $normalized, $router);
            } else {
                [$found, $pending] = $this->searchInDirectory($sources, $tokens, $router);
                array_push($unresolved, ...$pending);
            }

            foreach ($found as $r) {
                $r['response_ms'] = $sources['latency_ms'] ?? $duration;
                $results[] = $r;
            }
        }

        // Un texto corto puede coincidir con cientos de clientes: se recorta y se avisa.
        $truncated = $type === 'text'
            && (count($results) > self::TEXT_RESULT_LIMIT || count($unresolved) > self::TEXT_RESULT_LIMIT);
        if ($type === 'text') {
            usort($results, fn ($a, $b) => $b['is_active_match'] <=> $a['is_active_match']);
            $results = array_slice($results, 0, self::TEXT_RESULT_LIMIT);
            $unresolved = array_slice($unresolved, 0, self::TEXT_RESULT_LIMIT);
        }

        $status = $this->classifyStatus($routers->count(), $reachable, count($results));

        return [
            'search_type' => $type,
            'query' => $input,
            'mac_input' => $input,
            'mac_normalized' => $normalized,
            'unresolved' => $unresolved,
            'truncated' => $truncated,
            'total_routers' => $routers->count(),
            'reachable_routers' => $reachable,
            'result_count' => count($results),
            'status' => $status,
            'duration_ms' => $duration,
            'failures' => $failures,
            'partial_routers' => $partialRouters,
            'results' => $results,
        ];
    }

    /**
     * Resultados para la respuesta JSON: sin la fila cruda del router
     * (se conserva en la base de datos, no hace falta en el navegador).
     *
     * @param  list<array<string,mixed>>  $results
     * @return list<array<string,mixed>>
     */
    public static function forResponse(array $results): array
    {
        return array_map(fn (array $r) => \Illuminate\Support\Arr::except($r, ['raw']), $results);
    }

    /**
     * Guarda la búsqueda, sus resultados y audita la operación.
     */
    public function persist(array $resolved, User $user, ?string $requestIp, ?string $userAgent = null): MacSearch
    {
        $firstActive = collect($resolved['results'])->firstWhere('is_active_match', true);
        $first = $firstActive ?? ($resolved['results'][0] ?? null);

        $type = $resolved['search_type'] ?? 'mac';

        $search = MacSearch::create([
            'user_id' => $user->id,
            'search_type' => $type,
            'mac_normalized' => $resolved['mac_normalized'],
            'mac_input' => mb_substr($resolved['mac_input'], 0, 100),
            'total_routers' => $resolved['total_routers'],
            'reachable_routers' => $resolved['reachable_routers'],
            'result_count' => $resolved['result_count'],
            'status' => $resolved['status'],
            'duration_ms' => $resolved['duration_ms'],
            'ip_address' => $first['ip_address'] ?? null,
            'request_ip' => $requestIp,
            'user_agent' => substr((string) $userAgent, 0, 255),
            'meta' => [
                'failures' => $resolved['failures'],
                'partial_routers' => $resolved['partial_routers'] ?? [],
                'unresolved' => $resolved['unresolved'] ?? [],
                'truncated' => $resolved['truncated'] ?? false,
            ],
        ]);

        foreach ($resolved['results'] as $r) {
            MacSearchResult::create([
                'mac_search_id' => $search->id,
                'router_id' => $r['router_id'],
                'router_name' => $r['router_name'],
                'municipality' => $r['municipality'] ?? null,
                'ip_address' => $r['ip_address'],
                'mac_address' => $r['mac_address'],
                'mechanism' => $r['mechanism'],
                'mechanisms' => $r['mechanisms'] ?? [$r['mechanism']],
                'status_label' => $r['status_label'],
                'hostname' => $r['hostname'],
                'server' => $r['server'],
                'interface' => $r['interface'],
                'comment' => $r['comment'] !== null ? mb_substr($r['comment'], 0, 255) : null,
                'matched_field' => $r['matched_field'] ?? null,
                'matched_value' => isset($r['matched_value']) ? mb_substr($r['matched_value'], 0, 255) : null,
                'is_active_match' => $r['is_active_match'],
                'response_ms' => $r['response_ms'],
                'raw' => $r['raw'],
            ]);
        }

        $label = $type === 'mac' ? $resolved['mac_normalized'] : '«'.mb_substr($resolved['mac_input'], 0, 100).'»';

        AuditLog::record(
            'mac_search',
            $user,
            "Búsqueda {$label} — {$resolved['result_count']} resultado(s), {$resolved['reachable_routers']}/{$resolved['total_routers']} routers",
            $requestIp,
            'success',
            (string) $search->id,
            ['type' => $type, 'query' => $label, 'results' => $resolved['result_count']],
        );

        return $search;
    }

    /**
     * @return array{0: string, 1: string|null}
     */
    public static function normalizeMac(string $mac): array
    {
        $clean = strtoupper(preg_replace('/[^0-9A-Fa-f]/', '', $mac) ?? '');

        if (strlen($clean) !== 12 || ! ctype_xdigit($clean)) {
            return ['', 'La dirección MAC ingresada no tiene un formato válido. Verifica que contenga 12 caracteres hexadecimales.'];
        }

        return [implode(':', str_split($clean, 2)), null];
    }

    /**
     * ¿El texto es una MAC completa? (AA:BB:CC:DD:EE:FF, AA-BB-…, AABBCCDDEEFF
     * o AABB.CCDD.EEFF). Más estricto que normalizeMac(): "Abad 1020304050"
     * tiene 12 caracteres hexadecimales y es un nombre, no una MAC.
     */
    public static function looksLikeMac(string $input): bool
    {
        $input = trim($input);

        return (bool) preg_match('/^[0-9a-f]{2}([:\-][0-9a-f]{2}){5}$/i', $input)
            || (bool) preg_match('/^[0-9a-f]{12}$/i', $input)
            || (bool) preg_match('/^[0-9a-f]{4}\.[0-9a-f]{4}\.[0-9a-f]{4}$/i', $input);
    }

    /**
     * Minúsculas, sin tildes, sin separadores de miles en números
     * ("1.032.456" → "1032456") y espacios simples.
     */
    public static function normalizeText(?string $text): string
    {
        $text = mb_strtolower(\Illuminate\Support\Str::ascii((string) $text));
        $text = preg_replace('/(?<=\d)[.,](?=\d)/', '', $text) ?? '';

        return trim(preg_replace('/\s+/', ' ', $text) ?? '');
    }

    /**
     * @return list<string>
     */
    public static function textTokens(string $query): array
    {
        $tokens = preg_split('/[^a-z0-9]+/', self::normalizeText($query), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_unique($tokens));
    }

    /**
     * Un registro coincide si TODOS los términos aparecen en alguno de sus
     * campos. Los números deben coincidir completos (el abonado 123 no
     * encuentra al 1234), ignorando ceros a la izquierda; el texto puede ser
     * parcial ("rodri" encuentra "Rodríguez").
     *
     * @param  array<string,?string>  $fields  etiqueta => valor
     * @return array{0: string, 1: string}|null  [campo, valor] que coincidió
     */
    public static function matchFields(array $fields, array $tokens): ?array
    {
        $normalized = array_map(fn ($v) => self::normalizeText($v), $fields);
        $haystack = implode(' | ', $normalized);

        $contains = function (string $text, string $token): bool {
            if (ctype_digit($token)) {
                $digits = ltrim($token, '0') ?: '0';

                return (bool) preg_match('/(?<!\d)0*'.preg_quote($digits, '/').'(?!\d)/', $text);
            }

            return str_contains($text, $token);
        };

        foreach ($tokens as $token) {
            if (! $contains($haystack, $token)) {
                return null;
            }
        }

        foreach ($normalized as $label => $value) {
            foreach ($tokens as $token) {
                if ($value !== '' && $contains($value, $token)) {
                    return [$label, (string) $fields[$label]];
                }
            }
        }

        return null;
    }

    /**
     * Búsqueda por texto en las cuentas PPPoE y los leases DHCP de un router.
     *
     * Devuelve [dispositivos con IP, coincidencias sin IP]. Una cuenta PPPoE
     * sin sesión activa se informa aparte: el cliente existe pero hoy no
     * tiene IP que abrir.
     *
     * @param  array<string,mixed>  $sources
     * @param  list<string>  $tokens
     * @return array{0: list<array<string,mixed>>, 1: list<array<string,mixed>>}
     */
    private function searchInDirectory(array $sources, array $tokens, MikrotikRouter $router): array
    {
        $found = [];
        $unresolved = [];

        $activeByName = [];
        foreach ($sources['ppp'] ?? [] as $row) {
            if (filled($row['name'] ?? null)) {
                $activeByName[mb_strtolower($row['name'])] = $row;
            }
        }
        $usedSessions = [];

        // 1. Cuentas PPPoE (/ppp/secret): usuario y comentario.
        foreach ($sources['ppp_secret'] ?? [] as $secret) {
            $match = self::matchFields([
                'Usuario PPPoE' => $secret['name'] ?? null,
                'Comentario PPPoE' => $secret['comment'] ?? null,
            ], $tokens);

            if ($match === null) {
                continue;
            }

            $name = (string) ($secret['name'] ?? '');
            $session = $activeByName[mb_strtolower($name)] ?? null;

            if ($session !== null) {
                $usedSessions[$session['.id'] ?? $name] = true;
                $row = $this->pppSessionRow($router, $session, $secret['comment'] ?? null, $match);

                if ($row !== []) {
                    $found[] = $row;

                    continue;
                }
            }

            $disabled = filter_var($secret['disabled'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $unresolved[] = [
                'router_name' => $router->name,
                'municipality' => $router->municipality,
                'source' => 'Cuenta PPPoE',
                'account' => $name,
                'comment' => $secret['comment'] ?? null,
                'matched_field' => $match[0],
                'matched_value' => $match[1],
                'reason' => $disabled ? 'Cuenta PPPoE deshabilitada' : 'Cuenta PPPoE sin sesión activa',
                'fixed_ip' => filter_var($secret['remote-address'] ?? '', FILTER_VALIDATE_IP) ?: null,
                'last_mac' => self::normalizeMac((string) ($secret['last-caller-id'] ?? ''))[0] ?: null,
            ];
        }

        // 2. Sesiones activas sin secret local (p. ej. autenticadas por RADIUS).
        foreach ($sources['ppp'] ?? [] as $session) {
            if (isset($usedSessions[$session['.id'] ?? ($session['name'] ?? '')])) {
                continue;
            }

            $match = self::matchFields([
                'Usuario PPPoE' => $session['name'] ?? null,
                'Comentario sesión PPPoE' => $session['comment'] ?? null,
            ], $tokens);

            if ($match !== null) {
                $row = $this->pppSessionRow($router, $session, $session['comment'] ?? null, $match);
                if ($row !== []) {
                    $found[] = $row;
                }
            }
        }

        // 3. Leases DHCP: comentario y active host (muchos no tienen ninguno).
        //    "Active Host Name" de Winbox llega por la API como host-name.
        foreach ($sources['dhcp'] ?? [] as $lease) {
            $match = self::matchFields([
                'Comentario DHCP' => $lease['comment'] ?? null,
                'Active host DHCP' => $lease['host-name'] ?? ($lease['active-host-name'] ?? null),
            ], $tokens);

            if ($match === null) {
                continue;
            }

            $dynamic = filter_var($lease['dynamic'] ?? true, FILTER_VALIDATE_BOOLEAN);
            $disabled = filter_var($lease['disabled'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $status = strtolower((string) ($lease['status'] ?? ''));

            $row = $this->row(
                $router,
                self::normalizeMac((string) ($lease['active-mac-address'] ?? $lease['mac-address'] ?? ''))[0] ?: null,
                $lease['active-address'] ?? $lease['address'] ?? null,
                $dynamic ? 'dhcp_active' : 'dhcp_static',
                $status ?: ($disabled ? 'disabled' : ($dynamic ? 'bound' : 'static')),
                [
                    'hostname' => $lease['host-name'] ?? null,
                    'server' => $lease['server'] ?? null,
                    'comment' => $lease['comment'] ?? null,
                    'raw' => $lease,
                    'is_active_match' => ! $disabled && $status === 'bound',
                    'matched_field' => $match[0],
                    'matched_value' => $match[1],
                ],
            );

            if ($row !== []) {
                $found[] = $row;
            }
        }

        return [$this->consolidate($found), $unresolved];
    }

    /**
     * @param  array<string,mixed>  $session  fila de /ppp/active
     * @param  array{0: string, 1: string}  $match
     * @return array<string,mixed>
     */
    private function pppSessionRow(MikrotikRouter $router, array $session, ?string $comment, array $match): array
    {
        return $this->row(
            $router,
            self::normalizeMac((string) ($session['caller-id'] ?? ''))[0] ?: null,
            $session['address'] ?? null,
            'pppoe_active',
            'active',
            [
                'hostname' => $session['name'] ?? null,
                'comment' => $comment,
                'raw' => $session,
                'is_active_match' => true,
                'matched_field' => $match[0],
                'matched_value' => $match[1],
            ],
        );
    }

    /**
     * @param  array<string,mixed>  $sources
     * @return list<array<string,mixed>>
     */
    private function searchInSources(array $sources, string $normalized, MikrotikRouter $router): array
    {
        $found = [];

        // PPPoE activo: la MAC aparece en caller-id.
        foreach ($sources['ppp'] ?? [] as $row) {
            $caller = $row['caller-id'] ?? null;
            if (! $caller) {
                continue;
            }

            [$norm] = self::normalizeMac($caller);
            if ($norm !== $normalized) {
                continue;
            }

            $found[] = $this->row($router, $normalized, $row['address'] ?? null, 'pppoe_active', 'active', [
                'hostname' => $row['name'] ?? null,
                'raw' => $row,
                'is_active_match' => true,
            ]);
        }

        // Leases DHCP (dinámicos y estáticos).
        foreach ($sources['dhcp'] ?? [] as $row) {
            $mac = $row['mac-address'] ?? null;
            if (! $mac) {
                continue;
            }

            [$norm] = self::normalizeMac($mac);
            if ($norm !== $normalized) {
                continue;
            }

            $dynamic = filter_var($row['dynamic'] ?? true, FILTER_VALIDATE_BOOLEAN);
            $disabled = filter_var($row['disabled'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $status = strtolower((string) ($row['status'] ?? ''));

            $found[] = $this->row(
                $router,
                $normalized,
                $row['address'] ?? null,
                $dynamic ? 'dhcp_active' : 'dhcp_static',
                $status ?: ($disabled ? 'disabled' : ($dynamic ? 'bound' : 'static')),
                [
                    'hostname' => $row['host-name'] ?? null,
                    'server' => $row['server'] ?? null,
                    'comment' => $row['comment'] ?? null,
                    'raw' => $row,
                    'is_active_match' => $dynamic && ! $disabled && $status === 'bound',
                ],
            );
        }

        // Tabla ARP.
        foreach ($sources['arp'] ?? [] as $row) {
            $mac = $row['mac-address'] ?? null;
            if (! $mac) {
                continue;
            }

            [$norm] = self::normalizeMac($mac);
            if ($norm !== $normalized) {
                continue;
            }

            $complete = filter_var($row['complete'] ?? true, FILTER_VALIDATE_BOOLEAN);

            $found[] = $this->row($router, $normalized, $row['address'] ?? null, 'arp_complete', $complete ? 'complete' : 'incomplete', [
                'interface' => $row['interface'] ?? null,
                'raw' => $row,
                'is_active_match' => $complete,
            ]);
        }

        // Hotspot IP bindings (asociaciones estáticas MAC → IP).
        foreach ($sources['hotspot_binding'] ?? [] as $row) {
            $mac = $row['mac-address'] ?? null;
            if (! $mac) {
                continue;
            }

            [$norm] = self::normalizeMac($mac);
            if ($norm !== $normalized) {
                continue;
            }

            $toAddress = $row['to-address'] ?? null;
            $address = $row['address'] ?? null;
            $ip = ($toAddress && $toAddress !== '0.0.0.0') ? $toAddress : $address;

            $type = strtolower((string) ($row['type'] ?? 'regular'));
            $disabled = filter_var($row['disabled'] ?? false, FILTER_VALIDATE_BOOLEAN);

            $found[] = $this->row($router, $normalized, $ip, 'hotspot_binding', $type, [
                'server' => $row['server'] ?? null,
                'comment' => $row['comment'] ?? null,
                'raw' => $row,
                'is_active_match' => ! $disabled && $type === 'bypassed',
            ]);
        }

        // Descartar filas sin IP válida, duplicados exactos y consolidar por IP:
        // una misma IP confirmada por DHCP y ARP es un solo dispositivo.
        $found = array_values(array_filter($found, fn ($row) => $row !== []));
        $found = array_values(array_unique($found, SORT_REGULAR));

        return $this->consolidate($found);
    }

    /**
     * Agrupa por router + IP y deja un solo resultado por dispositivo.
     *
     * El mecanismo principal es el más específico (DHCP activo > DHCP estático >
     * PPPoE > hotspot > ARP) y los demás se conservan como confirmación.
     * Los resultados activos van primero.
     *
     * @param  list<array<string,mixed>>  $rows
     * @return list<array<string,mixed>>
     */
    private function consolidate(array $rows): array
    {
        $weights = [
            'dhcp_active' => 1,
            'dhcp_static' => 2,
            'pppoe_active' => 3,
            'hotspot_binding' => 4,
            'arp_complete' => 5,
        ];

        $grouped = [];

        foreach ($rows as $row) {
            $key = ($row['router_id'] ?? 0).'|'.($row['ip_address'] ?? '');

            if (! isset($grouped[$key])) {
                $row['mechanisms'] = [$row['mechanism']];
                $grouped[$key] = $row;

                continue;
            }

            $current = $grouped[$key];

            $mechanisms = array_values(array_unique(array_merge(
                [$current['mechanism']],
                $current['mechanisms'] ?? [],
                [$row['mechanism']],
            )));

            $active = $current['is_active_match'] || $row['is_active_match'];

            $moreSpecific = ($weights[$row['mechanism']] ?? 99) < ($weights[$current['mechanism']] ?? 99);
            $winsOnActive = ! $current['is_active_match'] && $row['is_active_match'];

            if ($moreSpecific || $winsOnActive) {
                $merged = $row;

                // Heredar datos que el ganador no traiga.
                foreach (['hostname', 'server', 'interface', 'comment'] as $field) {
                    if (blank($merged[$field] ?? null) && filled($current[$field] ?? null)) {
                        $merged[$field] = $current[$field];
                    }
                }
            } else {
                $merged = $current;

                foreach (['hostname', 'server', 'interface', 'comment'] as $field) {
                    if (blank($merged[$field] ?? null) && filled($row[$field] ?? null)) {
                        $merged[$field] = $row[$field];
                    }
                }

                if (blank($merged['raw'] ?? null) && filled($row['raw'] ?? null)) {
                    $merged['raw'] = $row['raw'];
                }
            }

            $merged['mechanisms'] = $mechanisms;
            $merged['is_active_match'] = $active;
            $grouped[$key] = $merged;
        }

        // El resultado principal primero: activo y con el mecanismo más específico.
        $results = array_values($grouped);

        usort($results, function (array $a, array $b) use ($weights) {
            if ($a['is_active_match'] !== $b['is_active_match']) {
                return $a['is_active_match'] ? -1 : 1;
            }

            return ($weights[$a['mechanism']] ?? 99) <=> ($weights[$b['mechanism']] ?? 99);
        });

        return $results;
    }

    /**
     * @return array<string,mixed>
     */
    private function row(MikrotikRouter $router, ?string $mac, ?string $ip, string $mechanism, string $statusLabel, array $extra): array
    {
        if ($ip === null || filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return [];
        }

        return array_merge([
            'router_id' => $router->id,
            'router_name' => $router->name,
            'municipality' => $router->municipality,
            'ip_address' => $ip,
            'mac_address' => $mac,
            'mechanism' => $mechanism,
            'mechanisms' => [$mechanism],
            'status_label' => $statusLabel,
            'hostname' => null,
            'server' => null,
            'interface' => null,
            'comment' => null,
            'is_active_match' => false,
            'matched_field' => null,
            'matched_value' => null,
            'raw' => null,
        ], $extra);
    }

    private function classifyStatus(int $total, int $reachable, int $resultCount): string
    {
        if ($total === 0) {
            return 'no_routers';
        }

        if ($reachable === 0) {
            return 'error';
        }

        if ($resultCount === 0) {
            return 'no_results';
        }

        return $reachable < $total ? 'partial' : 'completed';
    }
}
