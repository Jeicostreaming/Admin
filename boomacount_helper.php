<?php
/**
 * ===============================================================
 * HELPER MODULAR: INTEGRACIÓN BOOMACOUNT API (JEICO STREAMING)
 * - Caché local de catálogo y saldo (TTL 45s) con bloqueo anti-estampida.
 * - Rate limiter propio (máx. 70 req/min en consultas) para respetar
 *   el límite de 100 req/min dejando margen seguro para compras reales.
 * - Compra automática de respaldo cuando falta stock local.
 * - Notificación a Telegram de los Admin con el saldo restante.
 * ===============================================================
 */

if (!defined('BOOMACOUNT_API_URL')) {
    define('BOOMACOUNT_API_URL', 'https://boomacount.net/api_v1.php');
}
if (!defined('BOOMACOUNT_CACHE_TTL')) {
    define('BOOMACOUNT_CACHE_TTL', 45);
}
if (!defined('BOOMACOUNT_STALE_TTL')) {
    define('BOOMACOUNT_STALE_TTL', 300);
}
if (!defined('BOOMACOUNT_CATALOG_RL_MAX')) {
    define('BOOMACOUNT_CATALOG_RL_MAX', 70);
}

/**
 * Crea la columna `servicios.boomacount_producto` si aún no existe.
 */
function asegurarEsquemaBoomacount(PDO $pdo): void {
    try {
        $pdo->exec("ALTER TABLE `servicios` ADD COLUMN `boomacount_producto` VARCHAR(180) DEFAULT ''");
    } catch (Throwable $ignore) {}
}

/**
 * Enmascara una API key para mostrarla de forma segura en el panel Admin.
 */
function enmascararKeyBoomacount(string $key): string {
    $k = trim($key);
    if ($k === '') return '';
    $len = strlen($k);
    if ($len <= 11) {
        return substr($k, 0, 3) . '••••' . substr($k, -2);
    }
    return substr($k, 0, 7) . '••••' . substr($k, -4);
}

/**
 * Lee configuración de Boomacount (ENV BOOMACOUNT_API_KEY tiene prioridad sobre BD).
 * Cacheada en memoria estática por petición HTTP (0 consultas repetidas).
 */
function obtenerConfigBoomacount(PDO $pdo, bool $forzarRefresco = false): array {
    static $cfgCache = null;
    if ($cfgCache !== null && !$forzarRefresco) {
        return $cfgCache;
    }

    $valores = [];
    try {
        $stmt = $pdo->query("SELECT llave, valor FROM configuracion WHERE llave IN ('boomacount_api_key', 'boomacount_activo', 'boomacount_min_saldo_alerta')");
        if ($stmt) {
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $valores[(string)$row['llave']] = (string)$row['valor'];
            }
        }
    } catch (Throwable $ignore) {}

    $envKey = trim((string)(getenv('BOOMACOUNT_API_KEY') ?: ''));
    $dbKey  = trim((string)($valores['boomacount_api_key'] ?? ''));

    if ($envKey !== '') {
        $apiKey    = $envKey;
        $origenKey = 'env';
    } elseif ($dbKey !== '') {
        $apiKey    = $dbKey;
        $origenKey = 'db';
    } else {
        $apiKey    = '';
        $origenKey = 'none';
    }

    $activoRaw = isset($valores['boomacount_activo']) ? trim((string)$valores['boomacount_activo']) : null;
    if ($activoRaw !== null && $activoRaw !== '') {
        $activo = !in_array(strtolower($activoRaw), ['0', 'false', 'no', 'off'], true);
    } else {
        $activo = ($apiKey !== '');
    }

    $minAlerta = isset($valores['boomacount_min_saldo_alerta'])
        ? max(0.0, (float)$valores['boomacount_min_saldo_alerta'])
        : 15000.0;

    $cfgCache = [
        'api_key'          => $apiKey,
        'origen_key'       => $origenKey,
        'activo'           => ($activo && $apiKey !== ''),
        'activo_flag'      => $activo,
        'min_saldo_alerta' => $minAlerta,
    ];
    return $cfgCache;
}

/**
 * Guarda configuración de Boomacount en `configuracion` y limpia caché local.
 */
function guardarConfigBoomacount(PDO $pdo, array $p): array {
    $activo = !empty($p['activo']) && !in_array(strtolower((string)$p['activo']), ['0', 'false', 'no', 'off'], true);
    $minAlerta = isset($p['min_saldo_alerta']) ? max(0.0, (float)$p['min_saldo_alerta']) : 15000.0;
    $apiKeyNueva = trim((string)($p['api_key'] ?? ''));

    $stmtUpsert = $pdo->prepare("INSERT INTO configuracion (llave, valor) VALUES (?, ?) ON DUPLICATE KEY UPDATE valor = VALUES(valor)");
    $stmtUpsert->execute(['boomacount_activo', $activo ? '1' : '0']);
    $stmtUpsert->execute(['boomacount_min_saldo_alerta', (string)$minAlerta]);

    if ($apiKeyNueva !== '') {
        $stmtUpsert->execute(['boomacount_api_key', $apiKeyNueva]);
    }

    $cacheFile = sys_get_temp_dir() . '/dw_boomacount_catalog_cache.json';
    if (file_exists($cacheFile)) {
        @unlink($cacheFile);
    }

    return obtenerConfigBoomacount($pdo, true);
}

/**
 * Rate limiter deslizante de 60s para no exceder 100 req/min en Boomacount.
 * Reserva al menos ~30 req/min exclusivamente para compras reales.
 */
function boomacountRegistrarYValidarRateLimit(bool $esCompra): bool {
    $tempDir = sys_get_temp_dir();
    if (!@is_writable($tempDir)) {
        return true;
    }

    $rlFile = $tempDir . '/dw_boomacount_rl.json';
    $ahora  = microtime(true);
    $limite = $esCompra ? 96 : BOOMACOUNT_CATALOG_RL_MAX;

    $fp = @fopen($rlFile, 'c+');
    if (!$fp) {
        return true;
    }

    $permitido = true;
    if (@flock($fp, LOCK_EX)) {
        $raw = stream_get_contents($fp);
        $reqs = json_decode((string)$raw, true);
        if (!is_array($reqs)) $reqs = [];

        $recientes = [];
        foreach ($reqs as $ts) {
            $t = (float)$ts;
            if ($t >= ($ahora - 60.0)) {
                $recientes[] = $t;
            }
        }

        if (count($recientes) >= $limite) {
            $permitido = false;
        } else {
            $recientes[] = $ahora;
            ftruncate($fp, 0);
            rewind($fp);
            fwrite($fp, json_encode($recientes));
            fflush($fp);
        }
        @flock($fp, LOCK_UN);
    }
    fclose($fp);

    return $permitido;
}

/**
 * Ejecuta una petición HTTP contra Boomacount API v1.
 */
function boomacountHttpRequest(string $apiKey, string $accion, string $method = 'GET', ?array $body = null, bool $esCompra = false): array {
    if ($apiKey === '') {
        return ['ok' => false, 'http' => 0, 'data' => null, 'error' => 'API Key de Boomacount no configurada.'];
    }
    if (!function_exists('curl_init')) {
        return ['ok' => false, 'http' => 0, 'data' => null, 'error' => 'cURL no está habilitado en PHP.'];
    }
    if (!boomacountRegistrarYValidarRateLimit($esCompra)) {
        return ['ok' => false, 'http' => 429, 'data' => null, 'error' => 'Límite local preventivo de peticiones Boomacount alcanzado.'];
    }

    $url = BOOMACOUNT_API_URL . '?accion=' . urlencode($accion);
    $headers = [
        'X-API-Key: ' . $apiKey,
        'Accept: application/json',
        'Accept-Language: es-CO,es;q=0.9'
    ];

    $respHeaders = [];
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    curl_setopt($ch, CURLOPT_MAXREDIRS, 3);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, $esCompra ? 6 : 3);
    curl_setopt($ch, CURLOPT_TIMEOUT, $esCompra ? 20 : 5);
    curl_setopt($ch, CURLOPT_USERAGENT, 'curl/8.7.1');
    curl_setopt($ch, CURLOPT_HEADERFUNCTION, static function ($curl, $headerLine) use (&$respHeaders) {
        $len = strlen($headerLine);
        $parts = explode(':', $headerLine, 2);
        if (count($parts) === 2) {
            $respHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
        }
        return $len;
    });
    if (defined('CURL_IPRESOLVE_V4')) {
        curl_setopt($ch, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4);
    }

    if (strtoupper($method) === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
        $jsonBody = json_encode($body ?? []);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $jsonBody);
        $headers[] = 'Content-Type: application/json';
    }

    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    $raw = curl_exec($ch);
    $curlErr = curl_error($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($raw === false || $raw === '') {
        return ['ok' => false, 'http' => $httpCode, 'data' => null, 'error' => $curlErr !== '' ? $curlErr : 'Sin respuesta de Boomacount.'];
    }

    $start = strpos($raw, '{');
    $end   = strrpos($raw, '}');
    $jsonTxt = ($start !== false && $end !== false && $end >= $start)
        ? substr($raw, $start, $end - $start + 1)
        : $raw;

    $decoded = json_decode($jsonTxt, true);
    if (!is_array($decoded)) {
        $esCloudflareBlock = !empty($respHeaders['cf-mitigated'])
            || stripos($raw, 'Just a moment') !== false
            || stripos($raw, 'Attention Required') !== false
            || stripos($raw, 'cloudflare') !== false;
        if ($httpCode === 403 && $esCloudflareBlock) {
            return [
                'ok'    => false,
                'http'  => 403,
                'data'  => null,
                'error' => 'Cloudflare de boomacount.net bloqueó la IP de tu servidor en Render (HTTP 403 - WAF/Bot Fight Mode). Pide al soporte de Boomacount excluir /api_v1.php del firewall de Cloudflare o permitir peticiones desde Render.'
            ];
        }
        $titleHint = '';
        if (preg_match('/<title[^>]*>(.*?)<\/title>/is', $raw, $mTitle)) {
            $tClean = trim(strip_tags($mTitle[1]));
            if ($tClean !== '') $titleHint = ' - ' . $tClean;
        }
        return ['ok' => false, 'http' => $httpCode, 'data' => null, 'error' => "Respuesta no válida de Boomacount (HTTP {$httpCode}{$titleHint})."];
    }

    $ok = ($httpCode >= 200 && $httpCode < 300 && !empty($decoded['success']));
    return [
        'ok'    => $ok,
        'http'  => $httpCode,
        'data'  => $decoded,
        'error' => $ok ? '' : (string)($decoded['msg'] ?? $decoded['error'] ?? "Error Boomacount HTTP $httpCode")
    ];
}

/**
 * Obtiene catálogo + saldo de Boomacount usando caché compartida (45s TTL).
 */
function obtenerCatalogoBoomacountCache(PDO $pdo, bool $forzar = false): array {
    $cfg = obtenerConfigBoomacount($pdo);
    $vacio = ['activo' => false, 'saldo' => 0.0, 'productos' => [], 'mapa' => [], 'updated_at' => 0, 'error' => ''];

    if (!$cfg['activo'] || $cfg['api_key'] === '') {
        return $vacio;
    }

    $keyHash   = hash('sha256', $cfg['api_key']);
    $tempDir   = sys_get_temp_dir();
    $cacheFile = $tempDir . '/dw_boomacount_catalog_cache.json';
    $lockFile  = $tempDir . '/dw_boomacount_catalog_cache.lock';
    $ahora     = time();

    $leerCache = static function () use ($cacheFile, $keyHash) {
        if (!file_exists($cacheFile)) return null;
        $data = json_decode((string)@file_get_contents($cacheFile), true);
        if (!is_array($data) || ($data['key_hash'] ?? '') !== $keyHash) return null;
        return $data;
    };

    $cached = $leerCache();
    if (!$forzar && $cached !== null && ($ahora - (int)($cached['updated_at'] ?? 0)) < BOOMACOUNT_CACHE_TTL) {
        return $cached;
    }

    $lockFp = @fopen($lockFile, 'c');
    if ($lockFp) {
        @flock($lockFp, LOCK_EX);
        // Doble chequeo tras adquirir el bloqueo (evita estampida)
        $cached2 = $leerCache();
        if (!$forzar && $cached2 !== null && (time() - (int)($cached2['updated_at'] ?? 0)) < BOOMACOUNT_CACHE_TTL) {
            @flock($lockFp, LOCK_UN);
            fclose($lockFp);
            return $cached2;
        }
    }

    $resProds = boomacountHttpRequest($cfg['api_key'], 'productos', 'GET', null, false);
    $resSaldo = boomacountHttpRequest($cfg['api_key'], 'saldo', 'GET', null, false);

    if ($resProds['ok'] && is_array($resProds['data']['productos'] ?? null)) {
        $lista = [];
        $mapa  = [];
        foreach ($resProds['data']['productos'] as $p) {
            if (!is_array($p)) continue;
            $nom = trim((string)($p['producto'] ?? ''));
            if ($nom === '') continue;
            $item = [
                'producto'   => $nom,
                'plataforma' => trim((string)($p['plataforma'] ?? '')),
                'tipo'       => trim((string)($p['tipo'] ?? 'Cuenta')),
                'precio'     => (float)($p['precio'] ?? 0),
                'stock'      => max(0, (int)($p['stock'] ?? 0)),
            ];
            $lista[] = $item;
            $mapa[strtolower($nom)] = $item;
        }

        $saldoActual = $resSaldo['ok']
            ? (float)($resSaldo['data']['saldo'] ?? 0)
            : (float)($cached['saldo'] ?? 0);

        $nuevoCache = [
            'activo'     => true,
            'key_hash'   => $keyHash,
            'usuario'    => (string)($resProds['data']['usuario'] ?? ($resSaldo['data']['usuario'] ?? '')),
            'saldo'      => $saldoActual,
            'productos'  => $lista,
            'mapa'       => $mapa,
            'updated_at' => time(),
            'error'      => ''
        ];

        @file_put_contents($cacheFile, json_encode($nuevoCache), LOCK_EX);
        if ($lockFp) {
            @flock($lockFp, LOCK_UN);
            fclose($lockFp);
        }
        return $nuevoCache;
    }

    if ($lockFp) {
        @flock($lockFp, LOCK_UN);
        fclose($lockFp);
    }

    // Si Boomacount falló momentáneamente pero tenemos caché reciente (<5 min), úsala
    if ($cached !== null && ($ahora - (int)($cached['updated_at'] ?? 0)) < BOOMACOUNT_STALE_TTL) {
        $cached['error'] = $resProds['error'] ?? '';
        return $cached;
    }

    $vacio['activo'] = true;
    $vacio['error']  = $resProds['error'] ?: ($resSaldo['error'] ?: 'No se pudo consultar Boomacount.');
    return $vacio;
}

/**
 * Actualiza caché local inmediatamente tras una compra para evitar esperar 45s.
 */
function actualizarCacheTrasCompraBoomacount(string $productoBoom, int $cantidadComprada, ?float $nuevoSaldo): void {
    $cacheFile = sys_get_temp_dir() . '/dw_boomacount_catalog_cache.json';
    if (!file_exists($cacheFile)) return;

    $fp = @fopen($cacheFile, 'c+');
    if (!$fp) return;

    if (@flock($fp, LOCK_EX)) {
        $data = json_decode((string)stream_get_contents($fp), true);
        if (is_array($data)) {
            if ($nuevoSaldo !== null) {
                $data['saldo'] = $nuevoSaldo;
            }
            $clave = strtolower(trim($productoBoom));
            if (isset($data['mapa'][$clave])) {
                $data['mapa'][$clave]['stock'] = max(0, (int)($data['mapa'][$clave]['stock'] ?? 0) - $cantidadComprada);
            }
            if (isset($data['productos']) && is_array($data['productos'])) {
                foreach ($data['productos'] as &$prod) {
                    if (strtolower(trim((string)($prod['producto'] ?? ''))) === $clave) {
                        $prod['stock'] = max(0, (int)($prod['stock'] ?? 0) - $cantidadComprada);
                    }
                }
                unset($prod);
            }
            ftruncate($fp, 0);
            rewind($fp);
            fwrite($fp, json_encode($data));
            fflush($fp);
        }
        @flock($fp, LOCK_UN);
    }
    fclose($fp);
}

/**
 * Calcula cuántas unidades reales podemos surtir de Boomacount (limitado por stock y saldo).
 */
function calcularStockEfectivoBoomacount(string $boomProducto, array $cache): int {
    if (empty($cache['activo'])) return 0;
    $clave = strtolower(trim($boomProducto));
    if ($clave === '' || !isset($cache['mapa'][$clave])) return 0;

    $item      = $cache['mapa'][$clave];
    $apiStock  = max(0, (int)($item['stock'] ?? 0));
    $apiPrecio = (float)($item['precio'] ?? 0);
    $apiSaldo  = max(0.0, (float)($cache['saldo'] ?? 0));

    if ($apiStock <= 0) return 0;
    if ($apiPrecio > 0) {
        $pagables = (int)floor($apiSaldo / $apiPrecio);
        return max(0, min($apiStock, $pagables));
    }
    return $apiStock;
}

/**
 * Inyecta stock y precio de Boomacount en filas de `servicios`.
 * Si ningún servicio tiene `boomacount_producto` mapeado, retorna con 0 llamadas HTTP.
 */
function aplicarStockBoomacountAServicios(PDO $pdo, array &$rows, bool $sumarAlStock = true): array {
    $hayMapeados = false;
    foreach ($rows as $r) {
        if (trim((string)($r['boomacount_producto'] ?? '')) !== '') {
            $hayMapeados = true;
            break;
        }
    }

    if (!$hayMapeados) {
        return ['activo' => false, 'saldo' => 0.0, 'productos' => [], 'mapa' => [], 'updated_at' => 0];
    }

    $cache = obtenerCatalogoBoomacountCache($pdo, false);
    if (empty($cache['activo'])) {
        return $cache;
    }

    foreach ($rows as &$row) {
        $boomNom = trim((string)($row['boomacount_producto'] ?? ''));
        if ($boomNom === '') {
            $row['boomacount_stock']  = 0;
            $row['boomacount_precio'] = 0.0;
            continue;
        }

        $clave      = strtolower($boomNom);
        $item       = $cache['mapa'][$clave] ?? null;
        $stockApiEf = calcularStockEfectivoBoomacount($boomNom, $cache);

        $row['boomacount_stock']  = $stockApiEf;
        $row['boomacount_precio'] = $item ? (float)($item['precio'] ?? 0) : 0.0;

        if ($sumarAlStock && $stockApiEf > 0) {
            if (isset($row['stock'])) {
                $row['stock'] = (int)$row['stock'] + $stockApiEf;
            }
            if (isset($row['disponibles'])) {
                $row['disponibles'] = (int)$row['disponibles'] + $stockApiEf;
            }
        }
    }
    unset($row);

    return $cache;
}

/**
 * Ejecuta compra automática en Boomacount (POST ?accion=comprar).
 */
function boomacountComprarCuentas(PDO $pdo, string $boomProducto, int $cantidad): array {
    $cfg = obtenerConfigBoomacount($pdo);
    if (!$cfg['activo'] || $cfg['api_key'] === '') {
        return ['success' => false, 'msg' => 'La integración con Boomacount no está activa.', 'saldo_insuficiente' => false];
    }

    $productoLimpio = trim($boomProducto);
    $cantidad = max(1, (int)$cantidad);
    if ($productoLimpio === '') {
        return ['success' => false, 'msg' => 'Producto Boomacount no asignado.', 'saldo_insuficiente' => false];
    }

    $res = boomacountHttpRequest(
        $cfg['api_key'],
        'comprar',
        'POST',
        ['producto' => $productoLimpio, 'cantidad' => $cantidad],
        true
    );

    $data = $res['data'] ?? [];
    if ($res['ok'] && is_array($data['items'] ?? null) && count($data['items']) >= $cantidad) {
        $orderIdBoom    = (string)($data['order_id'] ?? ('BM-' . time()));
        $totalBoom      = (float)($data['total'] ?? 0);
        $nuevoSaldoBoom = isset($data['saldo']) ? (float)$data['saldo'] : null;

        actualizarCacheTrasCompraBoomacount($productoLimpio, $cantidad, $nuevoSaldoBoom);

        return [
            'success'  => true,
            'order_id' => $orderIdBoom,
            'items'    => array_slice($data['items'], 0, $cantidad),
            'total'    => $totalBoom,
            'saldo'    => $nuevoSaldoBoom,
            'producto' => $productoLimpio
        ];
    }

    $errMsg = (string)($res['error'] ?: ($data['msg'] ?? 'Error al comprar en Boomacount.'));
    return [
        'success'            => false,
        'msg'                => $errMsg,
        'saldo_insuficiente' => (stripos($errMsg, 'saldo') !== false)
    ];
}

/**
 * Inserta las cuentas entregadas por Boomacount en `inventario` ya vendidas al cliente final.
 */
function insertarCuentasBoomacountEnInventario(
    PDO $pdo,
    array $boomItems,
    string $boomOrderId,
    string $servicioTienda,
    string $usuarioComprador,
    string $orderIdTienda,
    float $precioVentaUnitario,
    string $etiquetaExtra = ''
): array {
    $sql = "INSERT INTO inventario (id, cuenta, fecha_inicio, dias_cuenta, servicio_nombre, vendida, usuario_comprador, fecha_venta, order_id, notas, precio_compra, papelera)
            VALUES (?, ?, ?, '30', ?, 'Si', ?, NOW(), ?, ?, ?, 'no')";
    $stmt = $pdo->prepare($sql);
    $fechaHoy = date('Y-m-d');
    $insertadas = [];

    foreach (array_values($boomItems) as $idx => $item) {
        $invId = 'BM-' . strtoupper(bin2hex(random_bytes(5))) . '-' . ($idx + 1);
        $cuentaStr = trim((string)($item['cuenta'] ?? ''));
        $costoBoom = number_format((float)($item['precio'] ?? 0), 0, ',', '.');
        $nota = "Boomacount #{$boomOrderId} | Costo: \${$costoBoom}";
        if ($etiquetaExtra !== '') {
            $nota .= " | {$etiquetaExtra}";
        }

        $stmt->execute([
            $invId,
            $cuentaStr,
            $fechaHoy,
            $servicioTienda,
            $usuarioComprador,
            $orderIdTienda,
            $nota,
            $precioVentaUnitario
        ]);

        $insertadas[] = [
            'id'     => $invId,
            'cuenta' => $cuentaStr,
            'dias'   => 30
        ];
    }

    return $insertadas;
}

/**
 * Obtiene los chat_id válidos de Telegram de los usuarios con rol = 'Admin'.
 */
function obtenerAdminsTelegramSoloAdmin(PDO $pdo): array {
    $stmt = $pdo->query("SELECT usuario, telegram_id FROM usuarios
                         WHERE rol = 'Admin'
                           AND telegram_id IS NOT NULL
                           AND TRIM(telegram_id) != ''
                           AND (papelera = 'no' OR papelera = '' OR papelera IS NULL)");
    $admins = [];
    $vistos = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $tgId = preg_replace('/\s+/', '', trim((string)($row['telegram_id'] ?? '')));
        if (!preg_match('/^-?\d{5,15}$/', $tgId) || isset($vistos[$tgId])) {
            continue;
        }
        $vistos[$tgId] = true;
        $admins[] = [
            'usuario'     => (string)($row['usuario'] ?? 'Admin'),
            'telegram_id' => $tgId
        ];
    }
    return $admins;
}

/**
 * Envía un mensaje HTML por Telegram a todos los Admin registrados.
 */
function enviarMensajeTelegramAdminsBoomacount(PDO $pdo, string $htmlMensaje): int {
    if (!function_exists('curl_init')) return 0;

    try {
        $admins = obtenerAdminsTelegramSoloAdmin($pdo);
        if (empty($admins)) return 0;

        $botToken = function_exists('obtenerTokenBotTelegramAlertas')
            ? obtenerTokenBotTelegramAlertas()
            : (getenv('TELEGRAM_BOT_TOKEN') ?: '8687609805:AAH2gi-DqMrszodDjEmxrmS1hj5C-CAlRhI');
        $endpoint = "https://api.telegram.org/bot{$botToken}/sendMessage";

        $enviados = 0;
        if (function_exists('curl_multi_init') && count($admins) > 1) {
            $mh = curl_multi_init();
            $handles = [];
            foreach ($admins as $adm) {
                $payload = json_encode([
                    'chat_id'                  => $adm['telegram_id'],
                    'text'                     => $htmlMensaje,
                    'parse_mode'               => 'HTML',
                    'disable_web_page_preview' => true
                ]);
                $ch = curl_init($endpoint);
                curl_setopt($ch, CURLOPT_POST, true);
                curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
                curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
                curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                curl_setopt($ch, CURLOPT_TIMEOUT_MS, 2500);
                curl_multi_add_handle($mh, $ch);
                $handles[] = $ch;
            }
            $running = null;
            do {
                curl_multi_exec($mh, $running);
                if ($running) curl_multi_select($mh, 0.2);
            } while ($running > 0);
            foreach ($handles as $ch) {
                if ((int)curl_getinfo($ch, CURLINFO_HTTP_CODE) === 200) {
                    $enviados++;
                }
                curl_multi_remove_handle($mh, $ch);
                curl_close($ch);
            }
            curl_multi_close($mh);
        } else {
            foreach ($admins as $adm) {
                $payload = json_encode([
                    'chat_id'                  => $adm['telegram_id'],
                    'text'                     => $htmlMensaje,
                    'parse_mode'               => 'HTML',
                    'disable_web_page_preview' => true
                ]);
                $ch = curl_init($endpoint);
                curl_setopt($ch, CURLOPT_POST, true);
                curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
                curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
                curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                curl_setopt($ch, CURLOPT_TIMEOUT_MS, 2500);
                curl_exec($ch);
                if ((int)curl_getinfo($ch, CURLINFO_HTTP_CODE) === 200) {
                    $enviados++;
                }
                curl_close($ch);
            }
        }
        return $enviados;
    } catch (Throwable $e) {
        error_log('Error enviarMensajeTelegramAdminsBoomacount: ' . $e->getMessage());
        return 0;
    }
}

/**
 * Envía al Telegram de los Admin el saldo restante en Boomacount tras cada compra API.
 */
function boomacountNotificarSaldoAdminsTelegram(PDO $pdo, array $info): int {
    $cfg            = obtenerConfigBoomacount($pdo);
    $saldoRestante  = isset($info['saldo_restante']) && $info['saldo_restante'] !== null ? (float)$info['saldo_restante'] : null;
    $saldoFmt       = $saldoRestante !== null ? ('$ ' . number_format($saldoRestante, 0, ',', '.')) : 'No reportado';
    $esPrueba       = !empty($info['es_prueba']);

    if ($esPrueba) {
        $html = "🧪 <b>Prueba de conexión Boomacount API</b>\n\n"
              . "📡 Estado: <b>" . ($cfg['activo'] ? 'Activo' : 'Pausado') . "</b>\n"
              . "📦 Productos disponibles en catálogo: <b>" . (int)($info['total_productos'] ?? 0) . "</b>\n"
              . "💰 Saldo actual en Boomacount: <b>{$saldoFmt}</b>\n"
              . "⚠️ Alerta saldo bajo configurada en: <b>\$ " . number_format((float)$cfg['min_saldo_alerta'], 0, ',', '.') . "</b>";
        return enviarMensajeTelegramAdminsBoomacount($pdo, $html);
    }

    $srvTienda   = htmlspecialchars((string)($info['servicio_tienda'] ?? ''), ENT_QUOTES, 'UTF-8');
    $prodBoom    = htmlspecialchars((string)($info['producto_boom'] ?? ''), ENT_QUOTES, 'UTF-8');
    $comprador   = htmlspecialchars((string)($info['usuario'] ?? ''), ENT_QUOTES, 'UTF-8');
    $orderTienda = htmlspecialchars((string)($info['order_tienda'] ?? ''), ENT_QUOTES, 'UTF-8');
    $orderBoom   = htmlspecialchars((string)($info['order_boom'] ?? ''), ENT_QUOTES, 'UTF-8');
    $cantApi     = (int)($info['cantidad_api'] ?? 1);
    $costoBoom   = number_format((float)($info['costo_boom'] ?? 0), 0, ',', '.');
    $ventaTexto  = isset($info['venta_texto'])
        ? htmlspecialchars((string)$info['venta_texto'], ENT_QUOTES, 'UTF-8')
        : ('$ ' . number_format((float)($info['venta_cliente'] ?? 0), 0, ',', '.'));

    $alertaBajo = ($saldoRestante !== null && $cfg['min_saldo_alerta'] > 0 && $saldoRestante <= $cfg['min_saldo_alerta'])
        ? "\n\n⚠️ <b>SALDO BAJO EN BOOMACOUNT:</b> Recarga tu cuenta proveedor para no detener ventas automáticas."
        : '';

    $html = "⚡ <b>Compra surtida vía Boomacount API</b>\n\n"
          . "📺 Servicio tienda: <b>{$srvTienda}</b> (x{$cantApi})\n"
          . "🔗 Producto Boomacount: <b>{$prodBoom}</b>\n"
          . "👤 Cliente: <b>{$comprador}</b> | Orden: <code>#{$orderTienda}</code>\n"
          . "🧾 Ref. Boomacount: <code>{$orderBoom}</code>\n"
          . "💸 Costo Boomacount: <b>\$ {$costoBoom}</b> | Venta tienda: <b>{$ventaTexto}</b>\n"
          . "💰 <b>Saldo restante en Boomacount: {$saldoFmt}</b>"
          . $alertaBajo;

    return enviarMensajeTelegramAdminsBoomacount($pdo, $html);
}

/**
 * Avisa a los Admin si Boomacount falla por saldo insuficiente o si falló el commit tras cobrar.
 */
function boomacountNotificarErrorAdminsTelegram(PDO $pdo, string $titulo, string $detalle): int {
    $t = htmlspecialchars($titulo, ENT_QUOTES, 'UTF-8');
    $d = htmlspecialchars($detalle, ENT_QUOTES, 'UTF-8');
    $html = "🚨 <b>{$t}</b>\n\n{$d}";
    return enviarMensajeTelegramAdminsBoomacount($pdo, $html);
}

/**
 * Guarda en lote los enlaces manuales entre productos de Boomacount y categorías de la tienda.
 */
function guardarMapeosBoomacountBatch(PDO $pdo, array $mapeos): array {
    asegurarEsquemaBoomacount($pdo);

    $limpios = [];
    $serviciosUsados = [];
    foreach ($mapeos as $item) {
        if (!is_array($item)) continue;
        $prodBoom = trim((string)($item['producto_boom'] ?? ''));
        $srvId    = (int)($item['servicio_id'] ?? 0);
        if ($prodBoom === '') continue;

        if ($srvId > 0) {
            if (isset($serviciosUsados[$srvId])) {
                return ['success' => false, 'msg' => 'No puedes asignar la misma categoría de tu tienda a dos productos distintos de Boomacount.'];
            }
            $serviciosUsados[$srvId] = $prodBoom;
        }
        $limpios[] = [
            'producto_boom' => $prodBoom,
            'servicio_id'   => max(0, $srvId)
        ];
    }

    if (empty($limpios)) {
        return ['success' => false, 'msg' => 'No se recibieron enlaces válidos para guardar.'];
    }

    $pdo->beginTransaction();
    try {
        $stmtClear = $pdo->prepare("UPDATE servicios SET boomacount_producto = '' WHERE LOWER(TRIM(COALESCE(boomacount_producto, ''))) = LOWER(?)");
        $stmtSet   = $pdo->prepare("UPDATE servicios SET boomacount_producto = ? WHERE id = ? AND (papelera = 'no' OR papelera = '' OR papelera IS NULL)");

        $vinculados = 0;
        foreach ($limpios as $m) {
            $stmtClear->execute([$m['producto_boom']]);
            if ($m['servicio_id'] > 0) {
                $stmtSet->execute([$m['producto_boom'], $m['servicio_id']]);
                $vinculados++;
            }
        }
        $pdo->commit();
        return [
            'success'    => true,
            'vinculados' => $vinculados,
            'msg'        => "Enlaces guardados correctamente ({$vinculados} producto(s) vinculados)."
        ];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}
?>
