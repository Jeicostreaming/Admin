<?php
/**
 * ===============================================================
 * BACKEND API - PANEL ADMINISTRADOR (DIGITAL WORLD)
 * (ACTUALIZADO: ASIGNACIONES MANUALES CON SYNC A GOOGLE SHEETS)
 * ===============================================================
 */

// 🔥 1. PERMISOS CORS (EL PORTERO VIP) 🔥
header('Access-Control-Allow-Origin: *'); 
header('Access-Control-Allow-Methods: POST, GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With');

// Preflight CORS
if ($_SERVER['REQUEST_METHOD'] == 'OPTIONS') {
    http_response_code(200);
    exit();
}

// Para evitar que PHP mande HTML de error y rompa el JSON en el JS
ini_set('display_errors', 0);
ini_set('log_errors', 1);
error_reporting(E_ALL);

// ============================================================
// 🔥 RATE LIMIT ESPEC�FICO PARA LOGIN (ANTI BRUTE-FORCE REAL)
// M�x 5 intentos fallidos por IP en 15 min → bloqueo de 15 min
// ============================================================
function checkLoginBruteForce() {
    try {
        $ip = $_SERVER['HTTP_CLIENT_IP'] ?? $_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
        $ip = explode(',', $ip)[0];

        $tempDir  = sys_get_temp_dir();
        if (!is_writable($tempDir)) return ['bloqueado' => false];

        $archivo  = $tempDir . '/dw_admin_login_bf_' . md5($ip);
        $ahora    = time();
        $VENTANA  = 15 * 60; // 15 minutos en segundos
        $MAX_INT  = 5;        // M�ximo de intentos fallidos

        $datos = ['intentos' => 0, 'primer_intento' => $ahora, 'bloqueado_hasta' => 0];

        if (file_exists($archivo)) {
            $partes = explode('|', @file_get_contents($archivo));
            if (count($partes) === 3) {
                $datos = [
                    'intentos'       => (int)$partes[0],
                    'primer_intento' => (int)$partes[1],
                    'bloqueado_hasta'=> (int)$partes[2]
                ];
            }
        }

        if ($datos['bloqueado_hasta'] > $ahora) {
            $minutosRestantes = ceil(($datos['bloqueado_hasta'] - $ahora) / 60);
            return [
                'bloqueado' => true,
                'msg' => "Demasiados intentos fallidos. Por seguridad, espera $minutosRestantes minuto(s) antes de intentar de nuevo."
            ];
        }

        if (($ahora - $datos['primer_intento']) >= $VENTANA) {
            $datos = ['intentos' => 0, 'primer_intento' => $ahora, 'bloqueado_hasta' => 0];
        }

        return ['bloqueado' => false, '_archivo' => $archivo, '_datos' => $datos, '_ahora' => $ahora, '_VENTANA' => $VENTANA, '_MAX' => $MAX_INT];

    } catch (Throwable $e) {
        return ['bloqueado' => false];
    }
}

function registrarFalloLogin($estado) {
    if (!isset($estado['_archivo'])) return;
    $datos  = $estado['_datos'];
    $ahora  = $estado['_ahora'];
    $MAX    = $estado['_MAX'];
    $VENTANA = $estado['_VENTANA'];

    $datos['intentos']++;
    if ($datos['intentos'] >= $MAX) {
        $datos['bloqueado_hasta'] = $ahora + $VENTANA;
    }
    @file_put_contents($estado['_archivo'], implode('|', [
        $datos['intentos'],
        $datos['primer_intento'],
        $datos['bloqueado_hasta']
    ]));
}

function limpiarFallosLogin($estado) {
    if (!isset($estado['_archivo'])) return;
    @file_put_contents($estado['_archivo'], '0|' . time() . '|0');
}

// ============================================================
// CONEXI�N A TiDB SERVERLESS EN LA NUBE (V�a Render)
// ============================================================
date_default_timezone_set('America/Bogota');

// Recibir datos de la petición ANTES de conectar a TiDB (permite servir caché anti-RUs sin abrir conexión)
$p = $_REQUEST;
$inputJSON = file_get_contents('php://input');
if (!empty($inputJSON)) {
    $decodedJSON = json_decode($inputJSON, TRUE);
    if (is_array($decodedJSON)) {
        $p = array_merge($p, $decodedJSON);
    }
}

$accion = $p['accion'] ?? '';

// 🛡️ OPCIÓN B — CACHÉ ANTI-RUs PARA EL BOT DE RENDER (0 RUs en llamadas repetitivas)
$tempDirBotCache = sys_get_temp_dir();
$cacheBotAdminsFile = $tempDirBotCache . '/dw_bot_admins_tg_cache.json';
$cacheBotAdminsMeta = $tempDirBotCache . '/dw_bot_admins_tg_cache.meta';
if ($accion === 'obtenerAdminsTelegram' && !empty($p['usuario']) && !empty($p['token']) && file_exists($cacheBotAdminsFile) && file_exists($cacheBotAdminsMeta) && (time() - @filemtime($cacheBotAdminsFile)) < 21600) {
    $metaHash = trim((string)@file_get_contents($cacheBotAdminsMeta));
    $reqHash = hash('sha256', $p['usuario'] . '|' . $p['token']);
    if ($metaHash !== '' && hash_equals($metaHash, $reqHash)) {
        header('Content-Type: application/json; charset=UTF-8');
        echo @file_get_contents($cacheBotAdminsFile);
        exit();
    }
}

$cacheBotActivasFile = $tempDirBotCache . '/dw_bot_cuentas_activas_cache.json';
$cacheBotActivasMeta = $tempDirBotCache . '/dw_bot_cuentas_activas_cache.meta';
if ($accion === 'getCuentasActivasBot' && !empty($p['usuario']) && !empty($p['token']) && file_exists($cacheBotActivasFile) && file_exists($cacheBotActivasMeta) && (time() - @filemtime($cacheBotActivasFile)) < 600) {
    $metaHash = trim((string)@file_get_contents($cacheBotActivasMeta));
    $reqHash = hash('sha256', $p['usuario'] . '|' . $p['token']);
    if ($metaHash !== '' && hash_equals($metaHash, $reqHash)) {
        header('Content-Type: application/json; charset=UTF-8');
        echo @file_get_contents($cacheBotActivasFile);
        exit();
    }
}

$host = getenv('DB_HOST');
$dbname = getenv('DB_NAME');
$username = getenv('DB_USER');
$password = getenv('DB_PASS');
$port = getenv('DB_PORT') ?: 4000;

try {
    $dsn = "mysql:host=$host;port=$port;dbname=$dbname;charset=utf8mb4";
    $pdo = new PDO($dsn, $username, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => false,
        PDO::MYSQL_ATTR_SSL_CA => '/etc/ssl/certs/ca-certificates.crt',
        PDO::MYSQL_ATTR_INIT_COMMAND => "SET time_zone = '-05:00'"
    ]);
} catch (PDOException $e) {
    die(json_encode(["success" => false, "msg" => "Fallo crítico de Base de Datos."]));
}

require_once __DIR__ . '/supercategorias_helper.php';
require_once __DIR__ . '/stock_alertas_helper.php';
require_once __DIR__ . '/boomacount_helper.php';

$response = ["success" => false, "msg" => "Acción desconocida: " . $accion];

try {
    // 1. LOGIN ADMIN / TRABAJADOR (Ruta pblica)
    if ($accion === "loginAdmin") {
        $response = loginAdmin($p['usuario'] ?? '', $p['clave'] ?? '');
    }
    else if ($accion === "verify2faAdmin") {
        $response = verify2faAdmin($p['usuario'] ?? '', $p['codigo'] ?? '');
    }
    else {
        // --- PROTECCIN DE RUTAS: Validar que sea Admin o Trabajador vlido ---
        $usuarioAdmin = $p['usuario'] ?? '';
        $tokenAdmin = $p['token'] ?? '';
        
        // Obtenemos los datos completos del admin/trabajador desde la BD
        $datosAdmin = obtenerDatosAdmin($usuarioAdmin, $tokenAdmin);
        
        if (!$datosAdmin) {
            throw new Exception("Acceso denegado. Token inv�lido o sesi�n caducada.");
        }

        $rolActual = $datosAdmin['rol'];
        $permisosActuales = json_decode($datosAdmin['permisos'] ?: '[]', true); 
        if (!is_array($permisosActuales)) $permisosActuales = [];

        // =======================================================
        // EL GUARDIA DE SEGURIDAD (MAPA DE PERMISOS ESTRICTOS)
        // =======================================================
        $permisosRequeridos = [
            'getInventario' => ['mod-inventario', 'mod-productos-todos'],
            'getInventarioVencido' => ['mod-inventario', 'mod-productos-todos'],
            'crearCuenta' => ['mod-inventario', 'mod-productos-todos'],
            'editarCuenta' => ['mod-inventario', 'mod-productos-todos'],
            'eliminarCuenta' => ['mod-inventario', 'mod-productos-todos'],
            'importarCuentasMasivas' => ['mod-inventario', 'mod-productos-todos'],
            'descargarInventario' => ['mod-inventario', 'mod-productos-todos', 'mod-analisis'], 
            'reversarVenta' => ['mod-inventario', 'mod-productos-todos'],
            'editarDiasCuenta' => ['mod-inventario', 'mod-productos-todos'],
    
            'aplicarGarantia' => ['mod-inventario', 'mod-productos-todos'],
            'gestionarCuentaCaducada' => ['mod-inventario', 'mod-productos-todos'],
            
            'getUsuarios' => ['mod-usuarios', 'mod-asignacion'], 
            'getUsuariosAdmin' => ['mod-usuarios-editar', 'mod-asignacion'], 
            'crearUsuario' => 'mod-usuarios-crear',
            'editarUsuarioExistente' => 'mod-usuarios-editar',
            'gestionarApiUsuario' => 'mod-usuarios-editar',
            'eliminarUsuario' => 'del-usuarios',
            'recargarSaldoUsuario' => 'mod-usuarios-recargas',
            
            'getMovimientosUsuarioEspecifico' => ['mod-usuarios-editar', 'mod-analisis-ganancias', 'mod-usuarios-recargas'],
            'getFacturaModalAdmin' => ['mod-usuarios-editar', 'mod-analisis-ganancias', 'mod-usuarios-recargas'],
            
            'getServiciosAdmin' => ['mod-servicios', 'mod-analisis', 'mod-asignacion', 'mod-productos-servicios', 'mod-productos-todos'], 
            'crearServicio' => 'mod-productos-servicios',
            'editarServicio' => 'mod-productos-servicios',
            'eliminarServicio' => 'mod-productos-servicios',
            'getImagenesServidor' => 'mod-productos-servicios',
            'getSupercategoriasAdmin' => ['mod-servicios', 'mod-productos-servicios', 'mod-productos-todos'],
            'guardarSupercategoria' => 'mod-productos-servicios',
            'eliminarSupercategoria' => 'mod-productos-servicios',
            
            'asignarCuentaManual' => 'mod-asignacion',
            'asignarCuentaRegalo' => ['mod-asignacion', 'mod-inventario'], // NUEVA RUTA PERMITIDA
            
            'getAnalisis' => 'mod-analisis-resumen',
            'getFinanzasRaw' => 'mod-analisis-ganancias',
            'getPedidos' => 'mod-analisis-volumen', 
            'getAnalisisVolumen' => 'mod-analisis-volumen',
            'getServiciosAnalisis' => 'mod-analisis-resumen',
            
            'getTickets' => ['mod-tickets-pendientes', 'mod-tickets-resueltos'],
            'responderTicket' => ['mod-tickets-pendientes', 'mod-tickets-resueltos'],
            'getConteoTickets' => ['mod-tickets-pendientes', 'mod-tickets-resueltos'],
            
            'actualizarBranding' => 'admin_only', 
            'borrarBranding' => 'admin_only', 
            'getConfiguracion' => 'admin_only', 
            'setCanalesNotificacion' => 'admin_only', 
            
            // 🪙 TOKEN SYSTEM
            'getTokenConfig'       => 'admin_only',
            'setTokenConfig'       => 'admin_only',
            'getTokensAdmin'       => ['mod-usuarios-editar', 'mod-usuarios-recargas'],
            'ajustarTokensAdmin'   => ['mod-usuarios-recargas'],
            'renovarTokensAdmin'   => ['mod-usuarios-recargas'],
            
            'getRegistrosPapelera' => ['mod-inventario', 'mod-productos-todos', 'mod-usuarios-editar', 'mod-productos-servicios', 'mod-analisis-ganancias'],
            'moverAPapelera' => ['mod-inventario', 'mod-productos-todos', 'mod-usuarios-editar', 'mod-productos-servicios', 'mod-analisis-ganancias'],
            'restaurarRegistro' => ['mod-inventario', 'mod-productos-todos', 'mod-usuarios-editar', 'mod-productos-servicios', 'mod-analisis-ganancias'],
            'eliminarPermanente' => 'del-usuarios',
            'moverAPapeleraMasivo' => ['mod-inventario', 'mod-productos-todos', 'mod-usuarios-editar', 'mod-productos-servicios', 'mod-analisis-ganancias'],
            'buscarCompradorCuenta' => 'admin_only',
            'obtenerAdminsTelegram' => 'admin_only',
            'getNotificacionGlobal' => 'admin_only',
            'guardarNotificacionGlobal' => 'admin_only',
            'eliminarNotificacionGlobal' => 'admin_only',
            'getTasaDolar' => ['mod-usuarios-recargas', 'mod-usuarios-editar'],
            'setTasaDolar' => 'admin_only',
            'auditarSaldoUsuario' => ['mod-usuarios-editar', 'mod-analisis-ganancias'],
            'getRankingAdmin' => 'mod-analisis-resumen',
            'actualizarRankingDiario' => 'mod-analisis-resumen',
            'getCuentasActivasBot' => 'admin_only',
            'getRecomendaciones' => 'mod-productos-servicios',
            'addRecomendacionesMulti' => 'mod-productos-servicios',
            'deleteRecomendacion' => 'mod-productos-servicios',
            'editRecomendacion' => 'mod-productos-servicios',
            'getLlaveSecretaDRM' => 'any_staff',
            'subirImagenDrive' => 'any_staff',
            'getBoomacountConfig' => 'admin_only',
            'guardarBoomacountConfig' => 'admin_only',
            'getBoomacountCatalogo' => ['mod-productos-servicios', 'mod-productos-todos'],
            'guardarMapeosBoomacount' => ['mod-productos-servicios', 'mod-productos-todos'],
            'probarTelegramBoomacount' => 'admin_only'
        ];

        if ($rolActual === 'Trabajador') {
            if (!isset($permisosRequeridos[$accion])) {
                throw new Exception("🛑 ACCESO DENEGADO: Acción no autorizada para el rol Trabajador.");
            }
            $permisoNecesario = $permisosRequeridos[$accion];
            if ($permisoNecesario === 'admin_only') {
                throw new Exception("🛑 ACCESO DENEGADO: Solo el Administrador puede realizar esta acción.");
            }
            if ($permisoNecesario !== 'any_staff') {
                $tienePermiso = false;
                if (is_array($permisoNecesario)) {
                    foreach ($permisoNecesario as $permiso) {
                        if (in_array($permiso, $permisosActuales, true)) {
                            $tienePermiso = true;
                            break;
                        }
                    }
                } else {
                    if (in_array($permisoNecesario, $permisosActuales, true)) {
                        $tienePermiso = true;
                    }
                }
                if (!$tienePermiso) {
                    throw new Exception("🛑 ACCESO DENEGADO: Tu rol de Trabajador no tiene permisos para realizar esta acción.");
                }
            }
        }

        // --- ENRUTADOR DE ACCIONES PROTEGIDAS ---
        switch ($accion) {

            // ==================== NOTIFICACIONES GLOBALES ====================
            case 'getNotificacionGlobal':
                global $pdo;
                try {
                    $stmt = $pdo->query("SELECT id, mensaje, tipo, enlace_wsp, activo, DATE_FORMAT(actualizado_en, '%Y-%m-%d %H:%i:%s') as actualizado_en FROM notificaciones_globales WHERE id = 1 LIMIT 1");
                    $noti = $stmt->fetch(PDO::FETCH_ASSOC);
                    $response = ["success" => true, "notificacion" => $noti ?: null];
                } catch (Exception $e) {
                    $response = ["success" => false, "msg" => "Error al obtener notificación: " . $e->getMessage()];
                }
                break;

            case 'guardarNotificacionGlobal':
                global $pdo;
                try {
                    $pdo->exec("CREATE TABLE IF NOT EXISTS `notificaciones_globales` (
                        `id` int NOT NULL PRIMARY KEY DEFAULT 1,
                        `mensaje` text NOT NULL,
                        `tipo` varchar(30) DEFAULT 'info',
                        `enlace_wsp` varchar(100) DEFAULT NULL,
                        `activo` tinyint(1) DEFAULT 1,
                        `actualizado_en` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;");

                    $mensaje = trim($p['mensaje'] ?? '');
                    $tipo = trim($p['tipo'] ?? 'info');
                    $enlace_wsp = trim($p['enlace_wsp'] ?? '');
                    $activo = isset($p['activo']) ? (int)$p['activo'] : 1;

                    if ($mensaje === '') {
                        $response = ["success" => false, "msg" => "El mensaje de la notificación no puede estar vacío."];
                        break;
                    }

                    $stmt = $pdo->prepare("REPLACE INTO notificaciones_globales (id, mensaje, tipo, enlace_wsp, activo, actualizado_en) VALUES (1, :mensaje, :tipo, :enlace_wsp, :activo, NOW())");
                    $stmt->execute([
                        ':mensaje' => $mensaje,
                        ':tipo' => $tipo,
                        ':enlace_wsp' => $enlace_wsp,
                        ':activo' => $activo
                    ]);

                    $response = ["success" => true, "msg" => "Notificación global publicada exitosamente."];
                } catch (Exception $e) {
                    $response = ["success" => false, "msg" => "Error al guardar notificación: " . $e->getMessage()];
                }
                break;

            case 'eliminarNotificacionGlobal':
                global $pdo;
                try {
                    $pdo->exec("CREATE TABLE IF NOT EXISTS `notificaciones_globales` (
                        `id` int NOT NULL PRIMARY KEY DEFAULT 1,
                        `mensaje` text NOT NULL,
                        `tipo` varchar(30) DEFAULT 'info',
                        `enlace_wsp` varchar(100) DEFAULT NULL,
                        `activo` tinyint(1) DEFAULT 1,
                        `actualizado_en` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;");

                    $stmt = $pdo->prepare("UPDATE notificaciones_globales SET activo = 0, mensaje = '', enlace_wsp = '' WHERE id = 1");
                    $stmt->execute();
                    $response = ["success" => true, "msg" => "Notificación retirada exitosamente."];
                } catch (Exception $e) {
                    $response = ["success" => false, "msg" => "Error al retirar notificación: " . $e->getMessage()];
                }
                break;
            
            // ==================== BRANDING E ICONOS (GOOGLE DRIVE) ====================
            case 'actualizarBranding':
                global $pdo;
                $tipo = $p['tipo'] ?? '';
                $imagen_url = $p['imagen_url'] ?? ''; 
                
                if (!in_array($tipo, ['logo', 'banner', 'netflix', 'amazon', 'disney', 'crunchyroll'])) {
                    $response = ["success" => false, "msg" => "Tipo de imagen inv�lido."];
                    break;
                }

                if (empty($imagen_url)) {
                    $response = ["success" => false, "msg" => "No se recibi� el enlace de la imagen desde Google Drive."];
                    break;
                }

                $stmt = $pdo->prepare("INSERT INTO configuracion (llave, valor) VALUES (?, ?) ON DUPLICATE KEY UPDATE valor = ?");
                if ($stmt->execute([$tipo, $imagen_url, $imagen_url])) {
                    $response = ["success" => true, "msg" => "Imagen actualizada con �xito en la base de datos."];
                } else {
                    $response = ["success" => false, "msg" => "Error al guardar el enlace en la base de datos."];
                }
                break;

            case 'borrarBranding':
                global $pdo;
                $tipo = $p['tipo'] ?? ''; 
                if (!in_array($tipo, ['logo', 'banner', 'netflix', 'amazon', 'disney', 'crunchyroll'])) {
                    $response = ["success" => false, "msg" => "Tipo de imagen inv�lido."];
                    break;
                }
                
                $stmt = $pdo->prepare("UPDATE configuracion SET valor = '' WHERE llave = ?");
                if ($stmt->execute([$tipo])) {
                    $response = ["success" => true, "msg" => "Imagen de $tipo eliminada de la base de datos."];
                } else {
                    $response = ["success" => false, "msg" => "Error al eliminar el enlace de la base de datos."];
                }
                break;

            case 'subirImagenDrive':
                $base64Raw = trim((string)($p['base64'] ?? ''));
                $fileName  = preg_replace('/[^\w.\-]+/', '_', (string)($p['fileName'] ?? ('imagen_' . time() . '.jpg')));
                $mimeType  = trim((string)($p['mimeType'] ?? 'image/jpeg'));
                $mimesPermitidos = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];
                if (!in_array($mimeType, $mimesPermitidos, true)) {
                    $mimeType = 'image/jpeg';
                }
                if ($base64Raw === '' || strlen($base64Raw) > 7000000) {
                    throw new Exception('Imagen vacía o demasiado pesada (máx. ~5 MB).');
                }
                if (!function_exists('curl_init')) {
                    throw new Exception('cURL no está habilitado en el servidor PHP.');
                }

                $driveScriptUrl = getenv('GS_DRIVE_UPLOAD_URL') ?: 'https://script.google.com/macros/s/AKfycbxSFY7ofodKoIzzvHxWOTk_sX9AzuJ6dW37AKO9RkAUsN6XxnO9CLzODHh82dVvEnZ8/exec';
                $drivePayload = json_encode([
                    'fileName' => $fileName,
                    'mimeType' => $mimeType,
                    'base64'   => $base64Raw
                ]);

                $ch = curl_init($driveScriptUrl);
                curl_setopt($ch, CURLOPT_POST, true);
                curl_setopt($ch, CURLOPT_POSTFIELDS, $drivePayload);
                curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: text/plain;charset=utf-8']);
                curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
                curl_setopt($ch, CURLOPT_MAXREDIRS, 5);
                curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
                curl_setopt($ch, CURLOPT_TIMEOUT, 28);
                if (defined('CURL_IPRESOLVE_V4')) {
                    curl_setopt($ch, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4);
                }

                $rawDrive = curl_exec($ch);
                $curlErr  = curl_error($ch);
                $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
                curl_close($ch);

                if ($rawDrive === false || $rawDrive === '') {
                    throw new Exception('No hubo respuesta de Google Drive' . ($curlErr ? (': ' . $curlErr) : '.'));
                }

                $startBrace = strpos($rawDrive, '{');
                $endBrace   = strrpos($rawDrive, '}');
                $jsonDrive  = ($startBrace !== false && $endBrace !== false && $endBrace >= $startBrace)
                    ? substr($rawDrive, $startBrace, $endBrace - $startBrace + 1)
                    : $rawDrive;
                $parsedDrive = json_decode($jsonDrive, true);

                if (!is_array($parsedDrive) || empty($parsedDrive['success']) || empty($parsedDrive['url'])) {
                    $errMsg = is_array($parsedDrive) ? ($parsedDrive['error'] ?? $parsedDrive['msg'] ?? '') : '';
                    throw new Exception($errMsg !== '' ? $errMsg : ("Google Drive respondió HTTP $httpCode sin enlace válido."));
                }

                $response = [
                    'success' => true,
                    'url'     => $parsedDrive['url']
                ];
                break;
                
            case 'getConfiguracion':
                global $pdo;
                $stmt = $pdo->query("SELECT llave, valor FROM configuracion");
                $datos = $stmt->fetchAll(PDO::FETCH_ASSOC);
                
                $configuracion = [];
                foreach ($datos as $fila) {
                    $configuracion[$fila['llave']] = $fila['valor'];
                }
                
                $response = ["success" => true, "datos" => $configuracion];
                break;

            case 'setCanalesNotificacion':
                global $pdo;
                $canales = strtolower(trim($p['canales'] ?? 'ambos'));
                if (!in_array($canales, ['ambos', 'whatsapp', 'telegram'])) {
                    $response = ["success" => false, "msg" => "Opción de canal inválida (ambos, whatsapp, telegram)."];
                    break;
                }
                $stmt = $pdo->prepare("INSERT INTO configuracion (llave, valor) VALUES ('canales_notificacion_activos', ?) ON DUPLICATE KEY UPDATE valor = ?");
                $stmt->execute([$canales, $canales]);
                $response = ["success" => true, "msg" => "Canales de notificación globales actualizados a: " . ucfirst($canales), "canales" => $canales];
                break;

            // ==================== M�DULO INVENTARIO ====================
            case 'getInventario':
                $pagina = isset($p['pagina']) ? (int)$p['pagina'] : 1;
                $limite = isset($p['limite']) ? (int)$p['limite'] : 20;
                $filtro = $p['filtro'] ?? "";
                $response = getInventario($pagina, $limite, $filtro);
                break;
            case 'getInventarioVencido':
                $response = getInventarioVencido();
                break;
            case 'crearCuenta':
                $response = crearCuenta($p['cuenta'], $p['fecha'], $p['dias'], $p['servicio']);
                break;
            case 'editarCuenta': 
                $response = editarCuenta($p['id'], $p['cuenta'], $p['fecha'], $p['dias'], $p['servicio']);
                break;
            case 'eliminarCuenta':
                $response = eliminarRegistro('inventario', $p['id']);
                break;
            case 'descargarInventario':
                $response = descargarInventario();
                break;
            case 'importarCuentasMasivas':
                $response = importarCuentasMasivas($p['cuentas']);
                break;

            case 'obtenerAdminsTelegram':
                global $pdo;
                $stmtAdmins = $pdo->query("SELECT id, usuario, telefono, telegram_id, rol, nombre 
                                          FROM usuarios 
                                          WHERE rol IN ('Admin', 'Trabajador') 
                                          AND telegram_id IS NOT NULL 
                                          AND TRIM(telegram_id) != '' 
                                          AND (papelera = 'no' OR papelera = '' OR papelera IS NULL)");
                $response = [
                    'success' => true,
                    'admins' => $stmtAdmins->fetchAll(PDO::FETCH_ASSOC)
                ];
                @file_put_contents($cacheBotAdminsFile, json_encode($response));
                @file_put_contents($cacheBotAdminsMeta, hash('sha256', $usuarioAdmin . '|' . $tokenAdmin));
                break;

            case 'buscarCompradorCuenta':
                global $pdo;
                $correo = trim($p['correo'] ?? '');

                // Consultar lista dinámica de administradores con Telegram configurado
                $stmtAdmins = $pdo->query("SELECT usuario, telegram_id, rol FROM usuarios 
                                          WHERE rol IN ('Admin', 'Trabajador') 
                                          AND telegram_id IS NOT NULL 
                                          AND TRIM(telegram_id) != '' 
                                          AND (papelera = 'no' OR papelera = '' OR papelera IS NULL)");
                $adminsTelegram = $stmtAdmins->fetchAll(PDO::FETCH_ASSOC);

                if (empty($correo)) {
                    $response = [
                        'success' => false, 
                        'msg' => 'Correo requerido',
                        'admins_telegram' => $adminsTelegram
                    ];
                    break;
                }
                // Buscar TODAS las filas activas asociadas a este correo (excluyendo compras por API)
                $sqlInvPrefix = "SELECT i.id, i.usuario_comprador, i.servicio_nombre, i.fecha_venta, i.dias_cuenta, i.cuenta,
                                  u.telefono, u.telegram_id, u.canal_notificacion, u.Consentimiento
                           FROM inventario i
                           LEFT JOIN usuarios u ON i.usuario_comprador = u.usuario
                           WHERE (i.cuenta LIKE ? OR LOWER(i.cuenta) = LOWER(?))
                             AND (i.papelera = 'no' OR i.papelera = '' OR i.papelera IS NULL)
                             AND (i.order_id IS NULL OR i.order_id NOT LIKE 'API-%')
                             AND (LOWER(i.vendida) IN ('si', 'garantia') OR (i.usuario_comprador IS NOT NULL AND i.usuario_comprador != ''))
                           ORDER BY i.fecha_venta DESC, i.id DESC";

                $stmtPrefix = $pdo->prepare($sqlInvPrefix);
                $stmtPrefix->execute([$correo . '%', $correo]);
                $todasLasFilas = $stmtPrefix->fetchAll(PDO::FETCH_ASSOC);

                // Fallback con %correo% solo si no hubo coincidencia por prefijo
                if (empty($todasLasFilas)) {
                    $sqlInvLike = "SELECT i.id, i.usuario_comprador, i.servicio_nombre, i.fecha_venta, i.dias_cuenta, i.cuenta,
                                      u.telefono, u.telegram_id, u.canal_notificacion, u.Consentimiento
                               FROM inventario i
                               LEFT JOIN usuarios u ON i.usuario_comprador = u.usuario
                               WHERE i.cuenta LIKE ?
                                 AND (i.order_id IS NULL OR i.order_id NOT LIKE 'API-%')
                                 AND (LOWER(i.vendida) IN ('si', 'garantia') OR (i.usuario_comprador IS NOT NULL AND i.usuario_comprador != ''))
                                 AND (i.papelera = 'no' OR i.papelera = '' OR i.papelera IS NULL)
                               ORDER BY i.fecha_venta DESC, i.id DESC";
                    $stmt = $pdo->prepare($sqlInvLike);
                    $stmt->execute(['%' . $correo . '%']);
                    $todasLasFilas = $stmt->fetchAll(PDO::FETCH_ASSOC);

                    // Si no se encuentra con alias y tiene "+", intentar con el correo base (prefijo primero, luego %)
                    if (empty($todasLasFilas) && strpos($correo, '+') !== false) {
                        $correoBase = preg_replace('/\+[^@]+/', '', $correo);
                        $stmtPrefix->execute([$correoBase . '%', $correoBase]);
                        $todasLasFilas = $stmtPrefix->fetchAll(PDO::FETCH_ASSOC);
                        if (empty($todasLasFilas)) {
                            $stmt->execute(['%' . $correoBase . '%']);
                            $todasLasFilas = $stmt->fetchAll(PDO::FETCH_ASSOC);
                        }
                    }
                }

                if (!empty($todasLasFilas)) {
                    $hoyObj = new DateTime();
                    $compradoresMap = [];
                    $hayPantallaFlag = false;

                    foreach ($todasLasFilas as $fila) {
                        $usuario = trim($fila['usuario_comprador'] ?? '');
                        if (empty($usuario)) continue;

                        $diasCuenta = (int)($fila['dias_cuenta'] ?? 30);
                        $activa = true;
                        if (!empty($fila['fecha_venta'])) {
                            try {
                                $fechaVentaObj = new DateTime($fila['fecha_venta']);
                                $diasPasados = $hoyObj->diff($fechaVentaObj)->days;
                                if ($hoyObj > $fechaVentaObj && $diasPasados > $diasCuenta) {
                                    $activa = false;
                                }
                            } catch (Throwable $eF) {
                                $activa = true;
                            }
                        }

                        // Solo tomar en cuenta compradores cuya cuenta/pantalla esté ACTIVA
                        if (!$activa) continue;

                        $srvLower = strtolower($fila['servicio_nombre'] ?? '');
                        $cuentaLower = strtolower($fila['cuenta'] ?? '');
                        $esFilaPantalla = (
                            strpos($srvLower, 'pantalla') !== false || 
                            strpos($srvLower, 'perfil') !== false || 
                            strpos($srvLower, '1p') !== false || 
                            strpos($srvLower, '2p') !== false ||
                            strpos($cuentaLower, 'perfil') !== false ||
                            strpos($cuentaLower, 'pantalla') !== false ||
                            strpos($cuentaLower, 'pin:') !== false
                        );

                        if ($esFilaPantalla) {
                            $hayPantallaFlag = true;
                        }

                        if (!isset($compradoresMap[$usuario])) {
                            $compradoresMap[$usuario] = [
                                'usuario' => $usuario,
                                'servicio_nombre' => $fila['servicio_nombre'],
                                'fecha_venta' => $fila['fecha_venta'],
                                'dias_cuenta' => $diasCuenta,
                                'activa' => true,
                                'cuenta' => $fila['cuenta'],
                                'telefono' => $fila['telefono'],
                                'telegram_id' => trim($fila['telegram_id'] ?? ''),
                                'canal_notificacion' => $fila['canal_notificacion'] ?? 'whatsapp',
                                'consentimiento' => strtolower(trim($fila['Consentimiento'] ?? 'no')),
                                'es_pantalla' => $esFilaPantalla,
                                'cantidad_pantallas' => 1
                            ];
                        } else {
                            $compradoresMap[$usuario]['cantidad_pantallas']++;
                            if ($esFilaPantalla) {
                                $compradoresMap[$usuario]['es_pantalla'] = true;
                            }
                        }
                    }

                    // Si hay más de un comprador activo para el mismo correo, es automáticamente servicio compartido / pantalla
                    $compradoresLista = array_values($compradoresMap);
                    if (count($compradoresLista) > 1) {
                        $hayPantallaFlag = true;
                        foreach ($compradoresLista as &$c) {
                            $c['es_pantalla'] = true;
                        }
                        unset($c);
                    } elseif (count($compradoresLista) === 1 && $hayPantallaFlag) {
                        $compradoresLista[0]['es_pantalla'] = true;
                    }

                    if (!empty($compradoresLista)) {
                        $primerComprador = $compradoresLista[0];
                        $response = [
                            'success' => true,
                            'es_pantalla' => $hayPantallaFlag,
                            'total_compradores' => count($compradoresLista),
                            'compradores' => $compradoresLista,
                            'datos' => $primerComprador, // Retrocompatibilidad
                            'admins_telegram' => $adminsTelegram
                        ];
                    } else {
                        $response = [
                            'success' => false, 
                            'msg' => 'No se encontraron compradores activos para esta cuenta (posiblemente expiradas)',
                            'admins_telegram' => $adminsTelegram
                        ];
                    }
                } else {
                    $response = [
                        'success' => false, 
                        'msg' => 'No se encontró comprador registrado para esta cuenta',
                        'admins_telegram' => $adminsTelegram
                    ];
                }
                break;

            // ==================== ACCIONES POST-VENTA (GARANT�A Y CADUCADAS) ====================
            case 'editarDiasCuenta':
                global $pdo;
                $idCuenta   = $p['id'] ?? 0;
                $nuevosDias = (int)($p['nuevos_dias'] ?? 0);
                $motivo     = trim($p['motivo'] ?? '');
                $ajustarSaldo = (int)($p['ajustar_saldo'] ?? 0);
                $saldoOp    = $p['saldo_op'] ?? 'devolver';     // 'devolver' o 'cobrar'
                $saldoMonto = (float)($p['saldo_monto'] ?? 0);

                if (!$idCuenta || $nuevosDias < 0) {
                    $response = ['success' => false, 'msg' => 'Datos inv�lidos: ID o d�as incorrecto.'];
                    break;
                }

                $stmtCheck = $pdo->prepare("SELECT id, vendida, dias_cuenta, servicio_nombre, usuario_comprador FROM inventario WHERE id = ?");
                $stmtCheck->execute([$idCuenta]);
                $cuentaAEditar = $stmtCheck->fetch(PDO::FETCH_ASSOC);

                if (!$cuentaAEditar) {
                    $response = ['success' => false, 'msg' => 'La cuenta no fue encontrada.'];
                    break;
                }

                $estadoVendida = strtolower($cuentaAEditar['vendida'] ?? '');
                if (!in_array($estadoVendida, ['si', 'garantia', 'garant�a'])) {
                    $response = ['success' => false, 'msg' => 'Solo se pueden editar los d�as de cuentas activamente vendidas.'];
                    break;
                }

                $motivo = $motivo ?: 'Cuenta Ok';

                $pdo->beginTransaction();
                try {
                    // 1. Actualizar d�as
                    $stmtUpdate = $pdo->prepare("UPDATE inventario SET dias_cuenta = ?, notas = CONCAT(IFNULL(notas,''), ?) WHERE id = ?");
                    $stmtUpdate->execute([$nuevosDias, " [$motivo]", $idCuenta]);

                    $msgSaldo = '';

                    // 2. Ajuste de saldo (opcional)
                    if ($ajustarSaldo && $saldoMonto > 0) {
                        $usuarioCliente = $cuentaAEditar['usuario_comprador'];

                        $stmtUser = $pdo->prepare("SELECT id, saldo FROM usuarios WHERE usuario = ? FOR UPDATE");
                        $stmtUser->execute([$usuarioCliente]);
                        $clienteData = $stmtUser->fetch(PDO::FETCH_ASSOC);

                        if (!$clienteData) {
                            throw new Exception("El cliente '$usuarioCliente' no existe en el sistema.");
                        }

                        $saldoActual = (float)$clienteData['saldo'];

                        if ($saldoOp === 'devolver') {
                            $nuevoSaldo  = $saldoActual + $saldoMonto;
                            $movimiento  = $saldoMonto;
                            $motivoMov   = "Devoluci�n: {$cuentaAEditar['servicio_nombre']} ($motivo)";
                            $msgSaldo    = " | Saldo devuelto: $" . number_format($saldoMonto, 0, ',', '.');
                        } else {
                            if ($saldoActual < $saldoMonto) {
                                throw new Exception("El cliente no tiene saldo suficiente (tiene \$$saldoActual).");
                            }
                            $nuevoSaldo  = $saldoActual - $saldoMonto;
                            $movimiento  = -$saldoMonto;
                            $motivoMov   = "Cobro ajuste: {$cuentaAEditar['servicio_nombre']} ($motivo)";
                            $msgSaldo    = " | Cobrado: $" . number_format($saldoMonto, 0, ',', '.');
                        }

                        $pdo->prepare("UPDATE usuarios SET saldo = ? WHERE id = ?")
                            ->execute([$nuevoSaldo, $clienteData['id']]);

                        $orderId = 'ADJ-' . strtoupper(uniqid());
                        $pdo->prepare("INSERT INTO movimientos (usuario, usuario_que_realiza, motivo, movimiento, saldo_nuevo, order_id) VALUES (?, ?, ?, ?, ?, ?)")
                            ->execute([$usuarioCliente, $usuarioAdmin, $motivoMov, $movimiento, $nuevoSaldo, $orderId]);
                    }

                    $pdo->commit();
                    $response = ['success' => true, 'msg' => "✅ D�as actualizados a $nuevosDias para la cuenta #$idCuenta.$msgSaldo"];

                } catch (Exception $e) {
                    $pdo->rollBack();
                    $response = ['success' => false, 'msg' => 'Error: ' . $e->getMessage()];
                }
                break;

            case 'aplicarGarantia':
                global $pdo;
                $idViejo = $p['id_viejo'] ?? 0;
                $tipoGarantia = $p['tipo_garantia'] ?? 'manual'; 
                $nuevasCredenciales = $p['nuevas_credenciales'] ?? ''; 
                $diasRestantes = (int)($p['dias_restantes'] ?? 0);
                
                $pdo->beginTransaction();
                try {
                    // 1. Buscamos la cuenta original que se cay�
                    $stmtOld = $pdo->prepare("SELECT * FROM inventario WHERE id = ? FOR UPDATE");
                    $stmtOld->execute([$idViejo]);
                    $cuentaVieja = $stmtOld->fetch(PDO::FETCH_ASSOC);
                    if(!$cuentaVieja) throw new Exception("La cuenta original no existe.");
                    
                    $servicioNombre = $cuentaVieja['servicio_nombre'];
                    $cuentaStock = null;
                    
                    // 2. Si es Autom�tico, buscamos una libre en el stock
                    if ($tipoGarantia === 'auto') {
                        $stmtStock = $pdo->prepare("SELECT * FROM inventario WHERE servicio_nombre = ? AND vendida = 'no' LIMIT 1 FOR UPDATE");
                        $stmtStock->execute([$servicioNombre]);
                        $cuentaStock = $stmtStock->fetch(PDO::FETCH_ASSOC);
                        
                        if (!$cuentaStock) {
                            throw new Exception("No hay cuentas de $servicioNombre disponibles en el stock.");
                        }
                        $nuevasCredenciales = $cuentaStock['cuenta'];
                    } else {
                        if(empty($nuevasCredenciales)) throw new Exception("Debes escribir las nuevas credenciales.");
                    }
                    
                    // 3. Trazabilidad
                    $notaVieja = "Reemplazada por: " . $nuevasCredenciales;
                    $notaNueva = "Garant�a de la cuenta ID #" . $idViejo . " (" . $cuentaVieja['cuenta'] . ")";
                    $nuevoOrderId = "GAR-" . strtoupper(uniqid());

                    // 4. Archivar la vieja
                    $stmtUpdate = $pdo->prepare("UPDATE inventario SET vendida = 'Reemplazada', notas = ? WHERE id = ?");
                    $stmtUpdate->execute([$notaVieja, $idViejo]);
                    
                    // 5. Asignar la nueva con PRECIO_COMPRA = 0
                    $hasPrecioCompra = true;
                    // Columna precio_compra asumida presente (evita consulta por petición)
                    
                    if ($tipoGarantia === 'auto') {
                        if ($hasPrecioCompra) {
                            $stmtActualizarStock = $pdo->prepare("UPDATE inventario SET dias_cuenta = ?, vendida = 'Garantia', usuario_comprador = ?, fecha_venta = NOW(), order_id = ?, precio_compra = 0, notas = ? WHERE id = ?");
                            $stmtActualizarStock->execute([
                                $diasRestantes, $cuentaVieja['usuario_comprador'], $nuevoOrderId, $notaNueva, $cuentaStock['id']
                            ]);
                        } else {
                            $stmtActualizarStock = $pdo->prepare("UPDATE inventario SET dias_cuenta = ?, vendida = 'Garantia', usuario_comprador = ?, fecha_venta = NOW(), order_id = ?, notas = ? WHERE id = ?");
                            $stmtActualizarStock->execute([
                                $diasRestantes, $cuentaVieja['usuario_comprador'], $nuevoOrderId, $notaNueva, $cuentaStock['id']
                            ]);
                        }
                        // 🔥 L�GICA DE STOCK: Descontar 1 cuenta porque la tomamos del inventario disponible
                        $pdo->prepare("UPDATE servicios SET disponibles = disponibles - 1 WHERE nombre = ? AND disponibles > 0")->execute([$servicioNombre]);

                    } else {
                        $idGarantia = mt_rand(10000000, 99999999); // Generamos ID
                        if ($hasPrecioCompra) {
                            $stmtInsert = $pdo->prepare("INSERT INTO inventario (id, cuenta, fecha_inicio, dias_cuenta, servicio_nombre, vendida, usuario_comprador, fecha_venta, order_id, precio_compra, notas) VALUES (?, ?, NOW(), ?, ?, 'Garantia', ?, NOW(), ?, 0, ?)");
                            $stmtInsert->execute([
                                $idGarantia, $nuevasCredenciales, $diasRestantes, $servicioNombre, 
                                $cuentaVieja['usuario_comprador'], $nuevoOrderId, $notaNueva
                            ]);
                        } else {
                            $stmtInsert = $pdo->prepare("INSERT INTO inventario (id, cuenta, fecha_inicio, dias_cuenta, servicio_nombre, vendida, usuario_comprador, fecha_venta, order_id, notas) VALUES (?, ?, NOW(), ?, ?, 'Garantia', ?, NOW(), ?, ?)");
                            $stmtInsert->execute([
                                $idGarantia, $nuevasCredenciales, $diasRestantes, $servicioNombre, 
                                $cuentaVieja['usuario_comprador'], $nuevoOrderId, $notaNueva
                            ]);
                        }
                    }
                    
                    // 6. Construimos el recibo
                    $fechaHoy = date('Y-m-d');
                    $fechaFin = date('Y-m-d', strtotime("+$diasRestantes days"));
                    
                    $datosGarantia = [
                        'servicio' => $servicioNombre,
                        'cuenta_vieja' => $cuentaVieja['cuenta'],
                        'cuenta_nueva' => $nuevasCredenciales,
                        'fecha_hoy' => $fechaHoy,
                        'fecha_fin' => $fechaFin,
                        'nuevo_order_id' => $nuevoOrderId
                    ];
                    
                    $pdo->commit();
                    $response = ["success" => true, "msg" => "Garant�a aplicada con �xito.", "datosGarantia" => $datosGarantia];
                } catch (Exception $e) {
                    $pdo->rollBack();
                    throw new Exception("Error al aplicar garant�a: " . $e->getMessage());
                }
                break;

            case 'gestionarCuentaCaducada':
                global $pdo;
                $tipoGestion = $p['tipo_gestion'] ?? '';
                $idViejo = $p['id_viejo'] ?? 0;
                
                $servicioRecicladoNotificar = '';
                $pdo->beginTransaction();
                try {
                    $stmtOld = $pdo->prepare("SELECT * FROM inventario WHERE id = ? FOR UPDATE");
                    $stmtOld->execute([$idViejo]);
                    $cuentaVieja = $stmtOld->fetch(PDO::FETCH_ASSOC);
                    if(!$cuentaVieja) throw new Exception("La cuenta original no existe.");
                    
                    $hasPrecioCompra = true;
                    // Columna precio_compra asumida presente (evita consulta por petición)
                    
                    if ($tipoGestion === 'archivar') {
                        // 🔥 MEJORA: Solo dice "Cuenta vencida"
                        $pdo->prepare("UPDATE inventario SET vendida = 'Vencida', notas = 'Cuenta vencida' WHERE id = ?")->execute([$idViejo]);
                        $response = ["success" => true, "msg" => "Cuenta archivada exitosamente."];
                        
                    } else if ($tipoGestion === 'reciclar') {
                        $nuevasCredenciales = $p['nuevas_credenciales'] ?? $cuentaVieja['cuenta'];
                        $nuevosDias = (int)($p['nuevos_dias'] ?? 30);
                        
                        // 🔥 MEJORA: Antigua cuenta "Cuenta vencida", Nueva cuenta "Sin notas"
                        $notaVieja = "Cuenta vencida";
                        $notaNueva = ""; 
                        
                        $pdo->prepare("UPDATE inventario SET vendida = 'Vencida', notas = ? WHERE id = ?")->execute([$notaVieja, $idViejo]);
                        
                        $idReciclada = mt_rand(10000000, 99999999); 
                        $stmtInsert = $pdo->prepare("INSERT INTO inventario (id, cuenta, fecha_inicio, dias_cuenta, servicio_nombre, vendida, notas) VALUES (?, ?, NOW(), ?, ?, 'no', ?)");
                        $stmtInsert->execute([$idReciclada, $nuevasCredenciales, $nuevosDias, $cuentaVieja['servicio_nombre'], $notaNueva]);
                        
                        // Sumar 1 al stock
                        $pdo->prepare("UPDATE servicios SET disponibles = disponibles + 1 WHERE nombre = ?")->execute([$cuentaVieja['servicio_nombre']]);
                        $servicioRecicladoNotificar = $cuentaVieja['servicio_nombre'];

                        $response = ["success" => true, "msg" => "Cuenta enviada al stock como Disponible."];
                        
                    } else if ($tipoGestion === 'renovar') {
                        $nuevasCredenciales = $p['nuevas_credenciales'] ?? $cuentaVieja['cuenta'];
                        $nuevosDias = (int)($p['nuevos_dias'] ?? 30);
                        $precioRenovacion = (float)($p['precio_renovacion'] ?? 0);
                        $usuarioCliente = $cuentaVieja['usuario_comprador'];
                        
                        // 🔥 MEJORA: Antigua cuenta "Cuenta vencida", Nueva cuenta "Sin notas"
                        $notaVieja = "Cuenta vencida";
                        $notaNueva = "";
                        
                        $pdo->prepare("UPDATE inventario SET vendida = 'Vencida', notas = ? WHERE id = ?")->execute([$notaVieja, $idViejo]);
                        
                        $stmtUser = $pdo->prepare("SELECT id, saldo FROM usuarios WHERE usuario = ? FOR UPDATE");
                        $stmtUser->execute([$usuarioCliente]);
                        $clienteData = $stmtUser->fetch(PDO::FETCH_ASSOC);
                        
                        if(!$clienteData) throw new Exception("El cliente original ya no existe.");
                        if((float)$clienteData['saldo'] < $precioRenovacion) throw new Exception("El cliente no tiene saldo suficiente para la renovaci�n.");
                        
                        $nuevoSaldo = (float)$clienteData['saldo'] - $precioRenovacion;
                        $orderId = "REN-" . strtoupper(uniqid());
                        
                        $idRenovada = mt_rand(10000000, 99999999); 
                        $fechaActualBD = date('Y-m-d H:i:s');
                        
                        if ($hasPrecioCompra) {
                            $stmtInsert = $pdo->prepare("INSERT INTO inventario (id, cuenta, fecha_inicio, dias_cuenta, servicio_nombre, vendida, usuario_comprador, fecha_venta, order_id, precio_compra, notas) VALUES (?, ?, ?, ?, ?, 'Si', ?, ?, ?, ?, ?)");
                            $stmtInsert->execute([$idRenovada, $nuevasCredenciales, $fechaActualBD, $nuevosDias, $cuentaVieja['servicio_nombre'], $usuarioCliente, $fechaActualBD, $orderId, $precioRenovacion, $notaNueva]);
                        } else {
                            $stmtInsert = $pdo->prepare("INSERT INTO inventario (id, cuenta, fecha_inicio, dias_cuenta, servicio_nombre, vendida, usuario_comprador, fecha_venta, order_id, notas) VALUES (?, ?, ?, ?, ?, 'Si', ?, ?, ?, ?)");
                            $stmtInsert->execute([$idRenovada, $nuevasCredenciales, $fechaActualBD, $nuevosDias, $cuentaVieja['servicio_nombre'], $usuarioCliente, $fechaActualBD, $orderId, $notaNueva]);
                        }
                        
                        $pdo->prepare("UPDATE usuarios SET saldo = ? WHERE id = ?")->execute([$nuevoSaldo, $clienteData['id']]);
                        
                        $motivo = "Renovaci�n: " . $cuentaVieja['servicio_nombre'];
                        $pdo->prepare("INSERT INTO movimientos (usuario, usuario_que_realiza, motivo, movimiento, saldo_nuevo, order_id) VALUES (?, ?, ?, ?, ?, ?)")
                            ->execute([$usuarioCliente, $usuarioAdmin, $motivo, -$precioRenovacion, $nuevoSaldo, $orderId]);
                            
                        // L�GICA DE WEBHOOK GOOGLE SHEETS
                        $datosParaWebhook = [
                            'accion' => 'nueva_compra',
                            'cuenta' => $nuevasCredenciales,
                            'fecha' => $fechaActualBD,
                            'dias' => $nuevosDias,
                            'servicio' => $cuentaVieja['servicio_nombre']
                        ];
                        
                        $webhookUrl = getenv('GS_WEBHOOK_URL') ?: "https://script.google.com/macros/s/AKfycbxLaIGGpcQN1oFoyo_PkUp9BZYU4tMGGh-Qaia_s7TtUMRR1R7kLbII8vWsLuah_xfj/exec";
                        
                        $ch = curl_init($webhookUrl);
                        curl_setopt($ch, CURLOPT_POST, true);
                        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($datosParaWebhook)); 
                        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                        curl_setopt($ch, CURLOPT_TIMEOUT, 3);
                        curl_exec($ch);
                        curl_close($ch);
                            
                        $response = ["success" => true, "msg" => "Renovaci�n exitosa. Se descont� $".number_format($precioRenovacion)." al cliente y se sincroniz� con Excel."];
                    }
                    
                    $pdo->commit();
                    if (!empty($servicioRecicladoNotificar)) {
                        notificarStockDisponibleTelegram($pdo, $servicioRecicladoNotificar);
                    }
                } catch (Exception $e) {
                    $pdo->rollBack();
                    throw new Exception("Error en la gesti�n: " . $e->getMessage());
                }
                break;

            // ==================== PAPELERA Y BORRADOS (SOFT Y HARD DELETE) ====================
            case 'getRegistrosPapelera':
                global $pdo;
                $tablasPermitidas = ['usuarios', 'servicios', 'inventario', 'movimientos'];
                $tabla = $p['tabla'] ?? '';
                if (!is_string($tabla) || !in_array($tabla, $tablasPermitidas, true)) {
                    $response = ["success" => false, "msg" => "Tabla no permitida."];
                    break;
                }
                validarPermisoTablaTrabajador($tabla, $rolActual, $permisosActuales, 'leer');
                $stmt = $pdo->prepare("SELECT * FROM $tabla WHERE papelera = 'Si' ORDER BY id DESC");
                $stmt->execute();
                $filasPap = $stmt->fetchAll(PDO::FETCH_ASSOC);
                if ($tabla === 'usuarios') {
                    $filasPap = sanitizarFilasUsuariosAdmin($filasPap, $rolActual);
                }
                $response = ["success" => true, "datos" => $filasPap];
                break;

            case 'moverAPapelera':
                global $pdo;
                $tablasPermitidas = ['usuarios', 'servicios', 'inventario', 'movimientos'];
                $tabla = $p['tabla'] ?? '';
                if (!is_string($tabla) || !in_array($tabla, $tablasPermitidas, true)) {
                    $response = ["success" => false, "msg" => "Tabla no permitida."];
                    break;
                }
                validarPermisoTablaTrabajador($tabla, $rolActual, $permisosActuales, 'escribir');
                if ($tabla === 'usuarios' && $rolActual === 'Trabajador') {
                    $stmtRolTarget = $pdo->prepare("SELECT rol FROM usuarios WHERE id = ? LIMIT 1");
                    $stmtRolTarget->execute([$p['id']]);
                    if (in_array((string)$stmtRolTarget->fetchColumn(), ['Admin', 'Trabajador'], true)) {
                        throw new Exception("Acceso denegado: no puedes archivar cuentas de Administrador o Trabajador.");
                    }
                }
                if ($tabla === 'inventario') {
                    $stmtCheck = $pdo->prepare("SELECT servicio_nombre, vendida, papelera FROM inventario WHERE id = ?");
                    $stmtCheck->execute([$p['id']]);
                    $inv = $stmtCheck->fetch(PDO::FETCH_ASSOC);
                    if ($inv && strtolower($inv['vendida']) === 'no' && strtolower($inv['papelera']) === 'no') {
                        $pdo->prepare("UPDATE servicios SET disponibles = disponibles - 1 WHERE nombre = ? AND disponibles > 0")->execute([$inv['servicio_nombre']]);
                    }
                }
                $stmt = $pdo->prepare("UPDATE $tabla SET papelera = 'Si' WHERE id = ?");
                $stmt->execute([$p['id']]);
                $response = ["success" => true, "msg" => "Movido a la papelera."];
                break;

            case 'restaurarRegistro':
                global $pdo;
                $tablasPermitidas = ['usuarios', 'servicios', 'inventario', 'movimientos'];
                $tabla = $p['tabla'] ?? '';
                if (!is_string($tabla) || !in_array($tabla, $tablasPermitidas, true)) {
                    $response = ["success" => false, "msg" => "Tabla no permitida."];
                    break;
                }
                validarPermisoTablaTrabajador($tabla, $rolActual, $permisosActuales, 'escribir');
                $servicioRestauradoNotificar = '';
                if ($tabla === 'inventario') {
                    $stmtCheck = $pdo->prepare("SELECT servicio_nombre, vendida, papelera FROM inventario WHERE id = ?");
                    $stmtCheck->execute([$p['id']]);
                    $inv = $stmtCheck->fetch(PDO::FETCH_ASSOC);
                    if ($inv && strtolower($inv['vendida']) === 'no' && strtolower($inv['papelera']) === 'si') {
                        $pdo->prepare("UPDATE servicios SET disponibles = disponibles + 1 WHERE nombre = ?")->execute([$inv['servicio_nombre']]);
                        $servicioRestauradoNotificar = $inv['servicio_nombre'];
                    }
                }
                $stmt = $pdo->prepare("UPDATE $tabla SET papelera = 'no' WHERE id = ?");
                $stmt->execute([$p['id']]);
                if (!empty($servicioRestauradoNotificar)) {
                    notificarStockDisponibleTelegram($pdo, $servicioRestauradoNotificar);
                }
                $response = ["success" => true, "msg" => "Registro restaurado."];
                break;

            case 'eliminarPermanente':
                global $pdo;
                $tablasPermitidas = ['usuarios', 'servicios', 'inventario', 'movimientos'];
                $tabla = $p['tabla'] ?? '';
                if (!is_string($tabla) || !in_array($tabla, $tablasPermitidas, true)) {
                    $response = ["success" => false, "msg" => "Tabla no permitida."];
                    break;
                }
                validarPermisoTablaTrabajador($tabla, $rolActual, $permisosActuales, 'eliminar');
                if ($tabla === 'usuarios' && $rolActual === 'Trabajador') {
                    $stmtRolTarget = $pdo->prepare("SELECT rol FROM usuarios WHERE id = ? LIMIT 1");
                    $stmtRolTarget->execute([$p['id']]);
                    if (in_array((string)$stmtRolTarget->fetchColumn(), ['Admin', 'Trabajador'], true)) {
                        throw new Exception("Acceso denegado: no puedes eliminar cuentas de Administrador o Trabajador.");
                    }
                }
                if ($tabla === 'servicios') {
                    $stmtFoto = $pdo->prepare("SELECT imagen FROM servicios WHERE id = ?");
                    $stmtFoto->execute([$p['id']]);
                    $foto = $stmtFoto->fetchColumn();
                    eliminarImagenLocalSegura($foto);
                }
                if ($tabla === 'inventario') {
                     $stmtCheck = $pdo->prepare("SELECT servicio_nombre, vendida, papelera FROM inventario WHERE id = ?");
                     $stmtCheck->execute([$p['id']]);
                     $inv = $stmtCheck->fetch(PDO::FETCH_ASSOC);
                     if ($inv && strtolower($inv['vendida']) === 'no' && strtolower($inv['papelera']) === 'no') {
                         $pdo->prepare("UPDATE servicios SET disponibles = disponibles - 1 WHERE nombre = ? AND disponibles > 0")->execute([$inv['servicio_nombre']]);
                     }
                }
                $stmt = $pdo->prepare("DELETE FROM $tabla WHERE id = ?");
                $stmt->execute([$p['id']]);
                $response = ["success" => true, "msg" => "Eliminado definitivamente."];
                break;

            case 'moverAPapeleraMasivo':
                $response = moverAPapeleraMasivo($p['tabla'] ?? '', $p['ids'] ?? [], $rolActual, $permisosActuales);
                break;

            // ==================== MÓDULO USUARIOS ====================
            case 'getUsuarios':
                $response = obtenerTabla('usuarios', $rolActual, false);
                break;

            case 'getUsuariosAdmin':
                $esBotServidor = ($rolActual === 'Admin' && empty($_SERVER['HTTP_ORIGIN']) && empty($_SERVER['HTTP_REFERER']));
                $response = obtenerTabla('usuarios', $rolActual, $esBotServidor);
                break;
                
            case 'crearUsuario':
                $permisos = isset($p['permisos']) ? $p['permisos'] : '[]';
                $response = crearUsuario(
                    $p['nuevo_usuario'] ?? '', 
                    $p['clave'] ?? '', 
                    $p['rol'] ?? 'Cliente', 
                    0, 
                    $p['nombre'] ?? null, 
                    $p['apellido'] ?? null,
                    $p['correo'] ?? null, 
                    $p['telefono'] ?? null,
                    $permisos, 
                    $rolActual,
                    $p['telegram_id'] ?? null,
                    $p['canal_notificacion'] ?? 'whatsapp'
                );
                break;
                
            case 'editarUsuarioExistente':
                $permisos = isset($p['permisos']) ? $p['permisos'] : '[]';
                $response = editarUsuario(
                    $p['id'] ?? 0, 
                    $p['clave'] ?? '', 
                    $p['rol'] ?? 'Cliente', 
                    $p['saldo'] ?? null, 
                    $p['nombre'] ?? null, 
                    $p['apellido'] ?? null,
                    $p['correo'] ?? null, 
                    $p['telefono'] ?? null,
                    $permisos, 
                    $rolActual,
                    $p['telegram_id'] ?? null,
                    $p['canal_notificacion'] ?? 'whatsapp'
                );
                break;
                
            case 'eliminarUsuario':
                $response = eliminarRegistro('usuarios', $p['id'], $rolActual);
                break;

            case 'gestionarApiUsuario':
                $response = gestionarApiUsuario(
                    $p['id'] ?? 0,
                    $p['sub_accion'] ?? 'generar',
                    $p['api_activa'] ?? 1,
                    $rolActual
                );
                break;

            case 'getRedUsuarioAdmin':
                if ($rolActual !== 'Admin') {
                    throw new Exception('Acceso denegado: solo Administradores pueden inspeccionar redes de subusuarios.');
                }
                global $pdo;
                $usuarioObjetivo = trim((string)($p['usuario_objetivo'] ?? ''));
                if ($usuarioObjetivo === '') {
                    throw new Exception('Usuario objetivo requerido.');
                }

                $stmtRoot = $pdo->prepare("
                    SELECT id, usuario, rol, saldo, COALESCE(saldo_usd, 0) AS saldo_usd,
                           patrocinador, puede_crear_red, nivel_red,
                           COALESCE(ganancias_red_acumuladas, 0) AS ganancias_red_acumuladas
                    FROM usuarios
                    WHERE usuario = ? AND (papelera = 'no' OR papelera = '' OR papelera IS NULL)
                    LIMIT 1
                ");
                $stmtRoot->execute([$usuarioObjetivo]);
                $rootUser = $stmtRoot->fetch(PDO::FETCH_ASSOC);
                if (!$rootUser) {
                    throw new Exception('Usuario no encontrado.');
                }

                $sqlDownline = "
                WITH RECURSIVE downline AS (
                    SELECT
                        u.id, u.usuario, u.rol, u.nombre, u.apellido, u.correo, u.telefono,
                        u.saldo, COALESCE(u.saldo_usd, 0) AS saldo_usd,
                        u.nivel_red, u.puede_crear_red, u.patrocinador, u.locked_until,
                        1 AS nivel_distancia, u.fecha
                    FROM usuarios u
                    WHERE u.patrocinador = ? AND (u.papelera = 'no' OR u.papelera = '' OR u.papelera IS NULL)

                    UNION ALL

                    SELECT
                        hijo.id, hijo.usuario, hijo.rol, hijo.nombre, hijo.apellido, hijo.correo, hijo.telefono,
                        hijo.saldo, COALESCE(hijo.saldo_usd, 0) AS saldo_usd,
                        hijo.nivel_red, hijo.puede_crear_red, hijo.patrocinador, hijo.locked_until,
                        padre.nivel_distancia + 1 AS nivel_distancia, hijo.fecha
                    FROM usuarios hijo
                    JOIN downline padre ON hijo.patrocinador = padre.usuario
                    WHERE (hijo.papelera = 'no' OR hijo.papelera = '' OR hijo.papelera IS NULL)
                      AND padre.nivel_distancia < 15
                )
                SELECT
                    d.*,
                    DATE_FORMAT(d.fecha, '%Y-%m-%d %H:%i') AS fecha_registro,
                    (CASE WHEN d.locked_until IS NOT NULL AND d.locked_until > NOW() THEN 1 ELSE 0 END) AS esta_congelado,
                    COALESCE(inv.total_compras, 0) AS total_compras,
                    COALESCE(com_c.ganancia, 0) AS comisiones_generadas,
                    COALESCE(hijos.sub_directos, 0) AS sub_directos
                FROM downline d
                LEFT JOIN (
                    SELECT usuario_comprador, COUNT(*) AS total_compras
                    FROM inventario
                    WHERE vendida = 'Si' AND (papelera = 'no' OR papelera = '' OR papelera IS NULL)
                    GROUP BY usuario_comprador
                ) inv ON inv.usuario_comprador = d.usuario
                LEFT JOIN (
                    SELECT comprador, SUM(ganancia_neta) AS ganancia
                    FROM comisiones_red
                    WHERE beneficiario = ?
                    GROUP BY comprador
                ) com_c ON com_c.comprador = d.usuario
                LEFT JOIN (
                    SELECT patrocinador, COUNT(*) AS sub_directos
                    FROM usuarios
                    WHERE (papelera = 'no' OR papelera = '' OR papelera IS NULL)
                      AND patrocinador IS NOT NULL AND patrocinador != ''
                    GROUP BY patrocinador
                ) hijos ON hijos.patrocinador = d.usuario
                ORDER BY d.nivel_distancia ASC, d.id DESC";

                try {
                    $stmtH = $pdo->prepare($sqlDownline);
                    $stmtH->execute([$rootUser['usuario'], $rootUser['usuario']]);
                    $subusuarios = $stmtH->fetchAll(PDO::FETCH_ASSOC);
                } catch (Throwable $e) {
                    // Fallback seguro sin join a comisiones_red/inventario si alguna tabla auxiliar falla
                    $stmtH = $pdo->prepare("
                        SELECT id, usuario, rol, nombre, apellido, correo, telefono,
                               saldo, COALESCE(saldo_usd, 0) AS saldo_usd,
                               nivel_red, puede_crear_red, patrocinador, locked_until,
                               1 AS nivel_distancia,
                               DATE_FORMAT(fecha, '%Y-%m-%d %H:%i') AS fecha_registro,
                               (CASE WHEN locked_until IS NOT NULL AND locked_until > NOW() THEN 1 ELSE 0 END) AS esta_congelado,
                               0 AS total_compras,
                               0 AS comisiones_generadas,
                               0 AS sub_directos
                        FROM usuarios
                        WHERE patrocinador = ? AND (papelera = 'no' OR papelera = '' OR papelera IS NULL)
                        ORDER BY id DESC
                    ");
                    $stmtH->execute([$rootUser['usuario']]);
                    $subusuarios = $stmtH->fetchAll(PDO::FETCH_ASSOC);
                }

                $saldoTotalCop = 0.0;
                $saldoTotalUsd = 0.0;
                $totalDirectos = 0;
                $totalSubred   = 0;
                $sumaCom       = 0.0;

                foreach ($subusuarios as $sub) {
                    $saldoTotalCop += (float)($sub['saldo'] ?? 0);
                    $saldoTotalUsd += (float)($sub['saldo_usd'] ?? 0);
                    $sumaCom       += (float)($sub['comisiones_generadas'] ?? 0);
                    if ((int)($sub['nivel_distancia'] ?? 1) === 1) {
                        $totalDirectos++;
                    } else {
                        $totalSubred++;
                    }
                }

                $gananciasAcum = max((float)($rootUser['ganancias_red_acumuladas'] ?? 0), $sumaCom);

                $response = [
                    'success' => true,
                    'usuario' => [
                        'id'              => $rootUser['id'],
                        'usuario'         => $rootUser['usuario'],
                        'rol'             => $rootUser['rol'],
                        'patrocinador'    => $rootUser['patrocinador'] ?? '',
                        'puede_crear_red' => $rootUser['puede_crear_red'] ?? 'Si',
                        'nivel_red'       => (int)($rootUser['nivel_red'] ?? 0)
                    ],
                    'resumen' => [
                        'total_subusuarios'    => count($subusuarios),
                        'total_directos'       => $totalDirectos,
                        'total_subred'         => $totalSubred,
                        'saldo_total_red'      => $saldoTotalCop,
                        'saldo_total_red_usd'  => $saldoTotalUsd,
                        'ganancias_acumuladas' => $gananciasAcum
                    ],
                    'subusuarios' => $subusuarios
                ];
                break;
                
            case 'recargarSaldoUsuario':
                $comentario = isset($p['comentario']) ? $p['comentario'] : '';
                $orderId = isset($p['order_id']) ? $p['order_id'] : null; 
                $moneda = isset($p['moneda']) && strtoupper($p['moneda']) === 'USD' ? 'USD' : 'COP';
                $response = recargarSaldoUsuario($p['id'], $p['monto'], $p['operacion'], $usuarioAdmin, $comentario, $orderId, $moneda);
                break;

            // ==================== TASA DE CAMBIO USD/COP ====================
            case 'getTasaDolar':
                global $pdo;
                $response = ['success' => true, 'tasa' => obtenerTasaUsdCopAdmin($pdo)];
                break;

            case 'setTasaDolar':
                global $pdo;
                $tasa = (float)($p['tasa'] ?? 0);
                if ($tasa <= 0) throw new Exception("La tasa de cambio debe ser mayor a 0.");
                $stmt = $pdo->prepare("INSERT INTO configuracion (llave, valor) VALUES ('tasa_usd_cop', ?) ON DUPLICATE KEY UPDATE valor = VALUES(valor)");
                $stmt->execute([$tasa]);
                $response = ['success' => true, 'msg' => 'Tasa de cambio actualizada correctamente.', 'tasa' => $tasa];
                break;

            // ==================== M�DULO MOVIMIENTOS Y FACTURAS ====================
            case 'getMovimientosUsuarioEspecifico':
                $usuarioObjetivo = $p['usuario_objetivo'] ?? '';
                if (empty($usuarioObjetivo)) {
                    $response = ['success' => false, 'msg' => 'Usuario objetivo no especificado'];
                    break;
                }
                
                global $pdo;
                $tasaUsd = obtenerTasaUsdCopAdmin($pdo);

                $stmtRec = $pdo->prepare("SELECT COALESCE(SUM(CASE WHEN COALESCE(moneda, 'COP') = 'USD' THEN CAST(movimiento AS DECIMAL(12,2)) * ? ELSE CAST(movimiento AS DECIMAL(12,2)) END), 0) FROM movimientos WHERE usuario = ? AND CAST(movimiento AS DECIMAL(12,2)) > 0 AND papelera = 'no'");
                $stmtRec->execute([$tasaUsd, $usuarioObjetivo]);
                $totRecargas = (float)$stmtRec->fetchColumn();

                $stmtComp = $pdo->prepare("SELECT COALESCE(SUM(ABS(CASE WHEN COALESCE(moneda, 'COP') = 'USD' THEN CAST(movimiento AS DECIMAL(12,2)) * ? ELSE CAST(movimiento AS DECIMAL(12,2)) END)), 0) FROM movimientos WHERE usuario = ? AND CAST(movimiento AS DECIMAL(12,2)) < 0 AND order_id LIKE 'ORD-%' AND papelera = 'no'");
                $stmtComp->execute([$tasaUsd, $usuarioObjetivo]);
                $totCompras = (float)$stmtComp->fetchColumn();

                $stmtDesc = $pdo->prepare("SELECT COALESCE(SUM(ABS(CASE WHEN COALESCE(moneda, 'COP') = 'USD' THEN CAST(movimiento AS DECIMAL(12,2)) * ? ELSE CAST(movimiento AS DECIMAL(12,2)) END)), 0) FROM movimientos WHERE usuario = ? AND CAST(movimiento AS DECIMAL(12,2)) < 0 AND (order_id NOT LIKE 'ORD-%' OR order_id IS NULL) AND papelera = 'no'");
                $stmtDesc->execute([$tasaUsd, $usuarioObjetivo]);
                $totDescuentos = (float)$stmtDesc->fetchColumn();

                $stmt2 = $pdo->prepare("SELECT motivo, movimiento AS monto, COALESCE(moneda, 'COP') AS moneda, saldo_nuevo AS saldoNuevo, fecha, order_id AS orderId, usuario_que_realiza FROM movimientos WHERE usuario = ? AND papelera = 'no' ORDER BY fecha DESC LIMIT 5000");
                $stmt2->execute([$usuarioObjetivo]);
                $datos = $stmt2->fetchAll(PDO::FETCH_ASSOC);

                $response = [
                    'success'      => true,
                    'tasa_usd_cop' => $tasaUsd,
                    'datos'        => $datos,
                    'totales'      => [
                        'recargas'   => $totRecargas,
                        'compras'    => $totCompras,
                        'descuentos' => $totDescuentos
                    ]
                ];
                break;
                
            case 'getFacturaModalAdmin':
                $orderIdFiltro = $p['filtro'] ?? '';
                if (empty($orderIdFiltro)) {
                    $response = ['success' => false, 'msg' => 'ID de orden no especificado'];
                    break;
                }
                global $pdo;
                
                $hasPrecioCompra = true;
                // Columna precio_compra asumida presente (evita consulta por petición)
                $precioCol = $hasPrecioCompra ? "precio_compra" : "0";
                
                $sqlFac = "SELECT servicio_nombre AS servicio, cuenta, notas, vendida AS estado, $precioCol AS precio 
                           FROM inventario 
                           WHERE vendida IN ('Si', 'Garantia', 'Reemplazada', 'Vencida') AND order_id = ?";
                $stmtFac = $pdo->prepare($sqlFac);
                $stmtFac->execute([$orderIdFiltro]);
                $datosFac = $stmtFac->fetchAll(PDO::FETCH_ASSOC);

                foreach($datosFac as &$item) {
                    $item['precio'] = (float)($item['precio'] ?? 0);
                }

                $response = ['success' => true, 'datos' => $datosFac];
                break;

            case 'getBoomacountConfig':
                global $pdo;
                asegurarEsquemaBoomacount($pdo);
                $cfgBoom = obtenerConfigBoomacount($pdo, true);
                $catBoom = obtenerCatalogoBoomacountCache($pdo, !empty($p['forzar']));
                $stmtSrvsBoom = $pdo->query("SELECT id, nombre, precio, disponibles, oculto, COALESCE(boomacount_producto, '') AS boomacount_producto FROM servicios WHERE (papelera = 'no' OR papelera = '' OR papelera IS NULL) ORDER BY nombre ASC");
                $serviciosTienda = $stmtSrvsBoom ? $stmtSrvsBoom->fetchAll(PDO::FETCH_ASSOC) : [];
                $response = [
                    'success' => true,
                    'config' => [
                        'tiene_key'        => ($cfgBoom['api_key'] !== ''),
                        'key_enmascarada'  => enmascararKeyBoomacount($cfgBoom['api_key']),
                        'origen_key'       => $cfgBoom['origen_key'],
                        'activo'           => $cfgBoom['activo_flag'],
                        'min_saldo_alerta' => $cfgBoom['min_saldo_alerta']
                    ],
                    'estado' => [
                        'activo'          => !empty($catBoom['activo']),
                        'saldo'           => (float)($catBoom['saldo'] ?? 0),
                        'total_productos' => count($catBoom['productos'] ?? []),
                        'productos'       => $catBoom['productos'] ?? [],
                        'updated_at'      => (int)($catBoom['updated_at'] ?? 0),
                        'error'           => (string)($catBoom['error'] ?? '')
                    ],
                    'servicios_tienda' => $serviciosTienda
                ];
                break;

            case 'guardarBoomacountConfig':
                global $pdo;
                asegurarEsquemaBoomacount($pdo);
                $cfgGuardada = guardarConfigBoomacount($pdo, $p);
                $catNueva = obtenerCatalogoBoomacountCache($pdo, true);
                $stmtSrvsBoom = $pdo->query("SELECT id, nombre, precio, disponibles, oculto, COALESCE(boomacount_producto, '') AS boomacount_producto FROM servicios WHERE (papelera = 'no' OR papelera = '' OR papelera IS NULL) ORDER BY nombre ASC");
                $serviciosTienda = $stmtSrvsBoom ? $stmtSrvsBoom->fetchAll(PDO::FETCH_ASSOC) : [];
                $response = [
                    'success' => true,
                    'msg'     => 'Configuración de Boomacount guardada.',
                    'config'  => [
                        'tiene_key'        => ($cfgGuardada['api_key'] !== ''),
                        'key_enmascarada'  => enmascararKeyBoomacount($cfgGuardada['api_key']),
                        'origen_key'       => $cfgGuardada['origen_key'],
                        'activo'           => $cfgGuardada['activo_flag'],
                        'min_saldo_alerta' => $cfgGuardada['min_saldo_alerta']
                    ],
                    'estado' => [
                        'activo'          => !empty($catNueva['activo']),
                        'saldo'           => (float)($catNueva['saldo'] ?? 0),
                        'total_productos' => count($catNueva['productos'] ?? []),
                        'productos'       => $catNueva['productos'] ?? [],
                        'updated_at'      => (int)($catNueva['updated_at'] ?? 0),
                        'error'           => (string)($catNueva['error'] ?? '')
                    ],
                    'servicios_tienda' => $serviciosTienda
                ];
                break;

            case 'guardarMapeosBoomacount':
                global $pdo;
                $mapeos = is_array($p['mapeos'] ?? null) ? $p['mapeos'] : [];
                $response = guardarMapeosBoomacountBatch($pdo, $mapeos);
                break;

            case 'getBoomacountCatalogo':
                global $pdo;
                asegurarEsquemaBoomacount($pdo);
                $catBoom = obtenerCatalogoBoomacountCache($pdo, !empty($p['forzar']));
                $response = [
                    'success'    => true,
                    'activo'     => !empty($catBoom['activo']),
                    'saldo'      => (float)($catBoom['saldo'] ?? 0),
                    'productos'  => $catBoom['productos'] ?? [],
                    'updated_at' => (int)($catBoom['updated_at'] ?? 0),
                    'error'      => (string)($catBoom['error'] ?? '')
                ];
                break;

            case 'probarTelegramBoomacount':
                global $pdo;
                $catBoom = obtenerCatalogoBoomacountCache($pdo, true);
                $enviados = boomacountNotificarSaldoAdminsTelegram($pdo, [
                    'es_prueba'       => true,
                    'saldo_restante'  => !empty($catBoom['activo']) ? (float)($catBoom['saldo'] ?? 0) : null,
                    'total_productos' => count($catBoom['productos'] ?? [])
                ]);
                if ($enviados > 0) {
                    $response = ['success' => true, 'enviados' => $enviados, 'msg' => "Notificación enviada a {$enviados} Admin(s) en Telegram."];
                } else {
                    $response = ['success' => false, 'enviados' => 0, 'msg' => 'No se pudo enviar: verifica que al menos un usuario con rol Admin tenga su Telegram ID guardado.'];
                }
                break;

            // ==================== M�DULO SERVICIOS ====================
            case 'getServiciosAdmin':
                global $pdo;
                // 🔥 L�GICA DE STOCK: Lee la columna disponible directo, sin contar tablas (0 latencia) 🔥
                $stmt = $pdo->query("
                    SELECT s.*, s.disponibles AS stock 
                    FROM servicios s 
                    WHERE s.papelera = 'no' 
                    ORDER BY s.id DESC
                ");
                $servicios = $stmt->fetchAll(PDO::FETCH_ASSOC);
                aplicarStockBoomacountAServicios($pdo, $servicios, false);
                
                foreach ($servicios as &$s) {
                    if (!empty($s['imagen']) && !preg_match('/^http/', $s['imagen']) && !preg_match('/^data:/', $s['imagen'])) {
                        $s['imagen'] = 'https://api-ventas-zzd6.onrender.com/uploads/categorias/' . $s['imagen'];
                    }
                }
                
                $response = ["success" => true, "datos" => $servicios];
                break;
                
            case 'getImagenesServidor':
                $dir = 'uploads/categorias/';
                $imagenes = [];
                $baseUrl = 'https://api-ventas-zzd6.onrender.com/';
                
                if(file_exists($dir)) {
                    $files = scandir($dir);
                    foreach($files as $file) {
                        if($file !== '.' && $file !== '..') {
                            $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
                            if(in_array($ext, ['jpg','jpeg','png','gif','webp'])) {
                                $imagenes[] = $baseUrl . $dir . $file;
                            }
                        }
                    }
                }
                $response = ["success" => true, "datos" => $imagenes];
                break;

            case 'crearServicio':
                $min = isset($p['minimo_compra']) ? (int)$p['minimo_compra'] : 0;
                $max = isset($p['maximo_compra']) ? (int)$p['maximo_compra'] : 0;
                $tipo = $p['tipo'] ?? 'Cuenta';
                $favorito = $p['favorito'] ?? 'no';
                $cuenta_completa = $p['cuenta_completa'] ?? 'No'; 
                $oculto = $p['oculto'] ?? 'No'; 
                $descripcion = $p['descripcion'] ?? '';
                $precios_esp = $p['precios_especiales'] ?? '';
                $ruta_imagen = $p['imagen_url'] ?? ''; 
                $supercategoria = serializarListaSupercategorias($p['supercategoria'] ?? '');
                $boomacount_producto = trim((string)($p['boomacount_producto'] ?? ''));

                $response = crearServicio($p['nombre'], $descripcion, $tipo, $favorito, $precios_esp, $ruta_imagen, $p['precio'], $p['precio_anterior'], $min, $max, $cuenta_completa, $oculto, $supercategoria, $boomacount_producto);
                break;
                
            case 'editarServicio':
                $min = isset($p['minimo_compra']) ? (int)$p['minimo_compra'] : 0;
                $max = isset($p['maximo_compra']) ? (int)$p['maximo_compra'] : 0;
                $tipo = $p['tipo'] ?? 'Cuenta';
                $favorito = $p['favorito'] ?? 'no';
                $cuenta_completa = $p['cuenta_completa'] ?? 'No'; 
                $oculto = $p['oculto'] ?? 'No'; 
                $descripcion = $p['descripcion'] ?? '';
                $precios_esp = $p['precios_especiales'] ?? '';
                $ruta_imagen = !empty($p['imagen_url']) ? $p['imagen_url'] : ($p['imagen_actual'] ?? ''); 
                $supercategoria = serializarListaSupercategorias($p['supercategoria'] ?? '');
                $boomacount_producto = trim((string)($p['boomacount_producto'] ?? ''));

                $response = editarServicio($p['id'], $p['nombre'], $descripcion, $tipo, $favorito, $precios_esp, $ruta_imagen, $p['precio'], $p['precio_anterior'], $min, $max, $cuenta_completa, $oculto, $supercategoria, $boomacount_producto);
                break;

            case 'getSupercategoriasAdmin':
                $response = obtenerSupercategoriasAdmin($pdo);
                break;

            case 'guardarSupercategoria':
                $response = guardarSupercategoriaAdmin($pdo, $p);
                break;

            case 'eliminarSupercategoria':
                $response = eliminarSupercategoriaAdmin($pdo, (int)($p['id'] ?? 0));
                break;
                
            case 'eliminarServicio':
                global $pdo;
                $stmtFoto = $pdo->prepare("SELECT imagen FROM servicios WHERE id = ?");
                $stmtFoto->execute([$p['id']]);
                $foto = $stmtFoto->fetchColumn();
                
                eliminarImagenLocalSegura($foto);
                
                $response = eliminarRegistro('servicios', $p['id'], $rolActual);
                break;

            // ==================== ASIGNACI�N MANUAL / REGALOS ====================
            case 'asignarCuentaManual':
                $response = asignarCuentaManual($p['servicio'], $p['usuario_destino'], $usuarioAdmin);
                break;
                
            case 'asignarCuentaRegalo':
                $response = asignarCuentaRegalo($p, $usuarioAdmin);
                break;

            // ==================== M�DULO AN�LISIS Y PEDIDOS ====================
            case 'getAnalisis':
                $response = obtenerAnalisis();
                break;
                
            case 'getFinanzasRaw':
                global $pdo;
                $tasaUsd = obtenerTasaUsdCopAdmin($pdo);
                $stmt = $pdo->query("SELECT id, usuario, usuario_que_realiza, motivo, movimiento, COALESCE(moneda, 'COP') AS moneda, saldo_nuevo, fecha, order_id FROM movimientos WHERE papelera = 'no' ORDER BY fecha DESC");
                $response = [
                    "success" => true,
                    "tasa_usd_cop" => $tasaUsd,
                    "datos" => $stmt->fetchAll(PDO::FETCH_ASSOC)
                ];
                break;

            case 'getPedidos':
                $pagina = isset($p['pagina']) ? (int)$p['pagina'] : 1;
                $filtro = $p['filtro'] ?? "";
                $limite = isset($p['limite']) ? (int)$p['limite'] : 20; 
                $esAdmin = isset($p['esAdmin']) && ($p['esAdmin'] === true || $p['esAdmin'] === 'true');
                $response = getPedidos($pagina, $limite, $filtro, $esAdmin, $usuarioAdmin);
                break;

            case 'getAnalisisVolumen': 
                $response = descargarInventario();
                break;

            case 'getServiciosAnalisis':
                $response = obtenerTabla('servicios');
                break;
                
            // ==================== AUDITOR�A DE INTEGRIDAD DE SALDO ====================
            // El backend solo entrega datos crudos. El frontend (admin) hace el c�lculo.
            case 'auditarSaldoUsuario':
                global $pdo;
                $usuarioObjetivo = $p['usuario_objetivo'] ?? '';
                if (empty($usuarioObjetivo)) {
                    $response = ["success" => false, "msg" => "Usuario no especificado."];
                    break;
                }

                // 1. Saldo actual COP y USD en la tabla usuarios
                $stmtSaldoReal = $pdo->prepare("SELECT saldo, COALESCE(saldo_usd, 0) AS saldo_usd FROM usuarios WHERE usuario = ?");
                $stmtSaldoReal->execute([$usuarioObjetivo]);
                $saldosUsuario = $stmtSaldoReal->fetch(PDO::FETCH_ASSOC);
                if (!$saldosUsuario) {
                    $response = ["success" => false, "msg" => "Usuario no encontrado."];
                    break;
                }

                // 2. Movimientos crudos ordenados cronol�gicamente (el frontend calcula)
                $stmtMovs = $pdo->prepare(
                    "SELECT id, movimiento, COALESCE(moneda, 'COP') AS moneda, saldo_nuevo, fecha, motivo, order_id 
                     FROM movimientos 
                     WHERE usuario = ? AND papelera = 'no' AND COALESCE(moneda, 'COP') = 'COP' 
                     ORDER BY fecha ASC, id ASC"
                );
                $stmtMovs->execute([$usuarioObjetivo]);

                $response = [
                    "success"        => true,
                    "saldo_real"     => (float)$saldosUsuario['saldo'],
                    "saldo_real_usd" => (float)$saldosUsuario['saldo_usd'],
                    "movimientos"    => $stmtMovs->fetchAll(PDO::FETCH_ASSOC)
                ];
                break;

            // ==================== M�DULO TICKETS ====================
            case 'getTickets':
                if (!isset($p['pagina']) && !isset($p['estado']) && !isset($p['limite'])) {
                    $response = obtenerTabla('tickets');
                    break;
                }
                global $pdo;
                $estadoFiltro = trim((string)($p['estado'] ?? ''));
                $asuntoFiltro = trim((string)($p['asunto'] ?? ''));
                $contextoFiltro = trim((string)($p['contexto'] ?? ''));
                $usuarioFiltro = trim((string)($p['usuario_filtro'] ?? ''));
                $paginar = isset($p['pagina']) || isset($p['limite']);
                $pagina = max(1, (int)($p['pagina'] ?? 1));
                $limite = max(1, min(50, (int)($p['limite'] ?? 10)));

                $where = [];
                $params = [];

                if ($estadoFiltro !== '' && strcasecmp($estadoFiltro, 'Todos') !== 0) {
                    if (strcasecmp($estadoFiltro, 'Abierto') === 0) {
                        $where[] = "estado = 'Abierto'";
                    } elseif (strcasecmp($estadoFiltro, 'Cerrado') === 0) {
                        $where[] = "estado != 'Abierto'";
                    } else {
                        $where[] = "estado = ?";
                        $params[] = $estadoFiltro;
                    }
                }
                if ($asuntoFiltro !== '' && strcasecmp($asuntoFiltro, 'TODOS') !== 0) {
                    $where[] = "tipo_solicitud = ?";
                    $params[] = $asuntoFiltro;
                }
                if ($contextoFiltro !== '') {
                    $ctxClean = ltrim($contextoFiltro, '#');
                    if ($ctxClean !== '' && ctype_digit($ctxClean)) {
                        $where[] = "(id = ? OR contexto LIKE ? OR respuesta LIKE ?)";
                        $params[] = (int)$ctxClean;
                        $params[] = '%' . $contextoFiltro . '%';
                        $params[] = '%' . $contextoFiltro . '%';
                    } else {
                        $where[] = "(contexto LIKE ? OR respuesta LIKE ?)";
                        $params[] = '%' . $contextoFiltro . '%';
                        $params[] = '%' . $contextoFiltro . '%';
                    }
                }
                if ($usuarioFiltro !== '') {
                    $where[] = "usuario LIKE ?";
                    $params[] = '%' . $usuarioFiltro . '%';
                }

                $whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

                if ($paginar) {
                    $stmtCount = $pdo->prepare("SELECT COUNT(*) FROM tickets $whereSql");
                    $stmtCount->execute($params);
                    $total = (int)$stmtCount->fetchColumn();
                    $totalPaginas = max(1, (int)ceil($total / $limite));
                    if ($pagina > $totalPaginas) $pagina = $totalPaginas;
                    $offset = ($pagina - 1) * $limite;

                    $sql = "SELECT id, usuario, tipo_solicitud, contexto, hora, estado, respuesta, imagen_adjunta FROM tickets $whereSql ORDER BY id DESC LIMIT " . (int)$limite . " OFFSET " . (int)$offset;
                    $stmt = $pdo->prepare($sql);
                    $stmt->execute($params);
                    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

                    $asuntos = null;
                    if (!empty($p['incluir_asuntos'])) {
                        $asuntosWhere = strcasecmp($estadoFiltro, 'Abierto') === 0
                            ? "estado = 'Abierto'"
                            : (strcasecmp($estadoFiltro, 'Cerrado') === 0 ? "estado != 'Abierto'" : "1=1");
                        $stmtAsuntos = $pdo->query("SELECT DISTINCT tipo_solicitud FROM tickets WHERE $asuntosWhere AND tipo_solicitud IS NOT NULL AND tipo_solicitud != '' ORDER BY tipo_solicitud ASC");
                        $asuntos = $stmtAsuntos ? $stmtAsuntos->fetchAll(PDO::FETCH_COLUMN) : [];
                    }

                    $response = [
                        'success' => true,
                        'datos' => $rows,
                        'total' => $total,
                        'pagina' => $pagina,
                        'totalPaginas' => $totalPaginas,
                        'limite' => $limite
                    ];
                    if (is_array($asuntos)) {
                        $response['asuntos'] = $asuntos;
                    }
                } else {
                    $sql = "SELECT id, usuario, tipo_solicitud, contexto, hora, estado, respuesta, imagen_adjunta FROM tickets $whereSql ORDER BY id DESC";
                    $stmt = $pdo->prepare($sql);
                    $stmt->execute($params);
                    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
                    $response = [
                        'success' => true,
                        'datos' => $rows,
                        'total' => count($rows)
                    ];
                }
                break;
            case 'responderTicket':
                // Atrapamos la imagen si viene, sino se queda como null (opcional)
                $imagenUrl = $p['imagen_url'] ?? null;
                $response = responderTicket($p['id'], $p['respuesta'], $imagenUrl);
                break;
            case 'getConteoTickets':
                global $pdo;
                $stmt = $pdo->query("SELECT COUNT(*) FROM tickets WHERE estado = 'Abierto'");
                $response = ["success" => true, "count" => (int)$stmt->fetchColumn()];
                break;

            // ==================== 🪙 M�DULO TOKENS ====================
            case 'getTokenConfig':
                global $pdo;
                $stmt = $pdo->query("SELECT llave, valor FROM configuracion WHERE llave IN ('token_rate','token_multiplicador','token_expiracion_meses')");
                $cfg = [];
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) { $cfg[$r['llave']] = $r['valor']; }
                $response = ['success' => true, 'config' => $cfg];
                break;

            case 'setTokenConfig':
                global $pdo;
                $rate   = (float)($p['token_rate'] ?? 2.5);
                $multi  = (int)($p['token_multiplicador'] ?? 100);
                $expMes = (int)($p['token_expiracion_meses'] ?? 6);
                if ($rate < 0 || $rate > 100) throw new Exception('La tasa debe estar entre 0 y 100.');
                if ($multi < 1) throw new Exception('El multiplicador debe ser al menos 1.');
                if ($expMes < 1) throw new Exception('La expiraci�n debe ser al menos 1 mes.');

                $upsert = $pdo->prepare("INSERT INTO configuracion (llave, valor) VALUES (?, ?) ON DUPLICATE KEY UPDATE valor = ?");
                $upsert->execute(['token_rate', $rate, $rate]);
                $upsert->execute(['token_multiplicador', $multi, $multi]);
                $upsert->execute(['token_expiracion_meses', $expMes, $expMes]);

                // Recalcular precio_tokens y tokens_otorgados para TODOS los servicios activos
                $srvs = $pdo->query("SELECT id, precio FROM servicios WHERE (papelera='no' OR papelera='' OR papelera IS NULL)")->fetchAll(PDO::FETCH_ASSOC);
                $stmtUpSrv = $pdo->prepare("UPDATE servicios SET precio_tokens = ?, tokens_otorgados = ? WHERE id = ?");
                foreach ($srvs as $srv) {
                    $precioVenta  = (float)$srv['precio'];
                    $precioTokens = (int)round($precioVenta * $multi);
                    $tokensOtorg  = (int)round($precioVenta * ($rate / 100) * $multi);
                    $stmtUpSrv->execute([$precioTokens, $tokensOtorg, $srv['id']]);
                }
                $response = ['success' => true, 'msg' => 'Configuraci�n guardada y servicios recalculados.', 'servicios_actualizados' => count($srvs)];
                break;

            case 'getTokensAdmin':
                global $pdo;
                $usuarioFiltro = trim((string)($p['usuario_filtro'] ?? ''));
                $tipoFiltro    = trim((string)($p['tipo_filtro'] ?? ''));
                $pagina        = max(1, (int)($p['pagina'] ?? 1));
                $limite        = max(1, min((int)($p['limite'] ?? 10), 50));
                $incluirRes    = !isset($p['incluir_resumen']) || !empty($p['incluir_resumen']);

                $sortMap = [
                    'id'                   => 't.id',
                    'fecha'                => 't.id',
                    'cantidad'             => 't.cantidad',
                    'saldo_activo_usuario' => 'u.token_saldo'
                ];
                $sortKey = (string)($p['sort_col'] ?? 'id');
                $colSql  = $sortMap[$sortKey] ?? 't.id';
                $dirSql  = (strtolower((string)($p['sort_dir'] ?? 'desc')) === 'asc') ? 'ASC' : 'DESC';
                $orderBySql = ($colSql === 't.id') ? "t.id $dirSql" : "$colSql $dirSql, t.id DESC";

                $whereParts = [];
                $params     = [];

                if ($usuarioFiltro !== '') {
                    $idClean = ltrim($usuarioFiltro, '#');
                    if ($idClean !== '' && ctype_digit($idClean)) {
                        $whereParts[] = '(t.id = ? OR t.usuario LIKE ? OR t.motivo LIKE ?)';
                        $params[] = (int)$idClean;
                        $params[] = '%' . $usuarioFiltro . '%';
                        $params[] = '%' . $usuarioFiltro . '%';
                    } else {
                        $whereParts[] = '(t.usuario LIKE ? OR t.motivo LIKE ?)';
                        $params[] = '%' . $usuarioFiltro . '%';
                        $params[] = '%' . $usuarioFiltro . '%';
                    }
                }

                if ($tipoFiltro !== '') {
                    if ($tipoFiltro === 'expirado') {
                        $whereParts[] = "(t.tipo = 'expirado' OR (t.tipo IN ('ganado','bono') AND t.fecha_expiracion IS NOT NULL AND t.fecha_expiracion < NOW()))";
                    } elseif (in_array($tipoFiltro, ['ganado', 'bono', 'canjeado', 'ajuste'], true)) {
                        $whereParts[] = 't.tipo = ?';
                        $params[] = $tipoFiltro;
                    }
                }

                $whereSql = $whereParts ? ('WHERE ' . implode(' AND ', $whereParts)) : '';

                $stmtCount = $pdo->prepare("SELECT COUNT(*) FROM tokens t $whereSql");
                $stmtCount->execute($params);
                $total = (int)$stmtCount->fetchColumn();
                $totalPaginas = max(1, (int)ceil($total / $limite));
                if ($pagina > $totalPaginas) $pagina = $totalPaginas;
                $offset = ($pagina - 1) * $limite;

                $stmt = $pdo->prepare("
                    SELECT t.id, t.usuario, t.cantidad, t.tipo, t.motivo,
                           t.fecha, t.fecha_expiracion, t.order_id,
                           COALESCE(u.token_saldo, 0) AS saldo_activo_usuario
                    FROM tokens t
                    LEFT JOIN usuarios u ON u.usuario = t.usuario
                    $whereSql
                    ORDER BY $orderBySql
                    LIMIT " . (int)$limite . " OFFSET " . (int)$offset
                );
                $stmt->execute($params);
                $datos = $stmt->fetchAll(PDO::FETCH_ASSOC);

                $resumen = null;
                if ($incluirRes) {
                    $stmtRes = $pdo->query("SELECT COUNT(DISTINCT usuario) AS usuarios_con_tokens, COALESCE(SUM(CASE WHEN tipo='ganado' THEN cantidad WHEN tipo='bono' THEN cantidad ELSE 0 END),0) AS total_otorgado, COALESCE(SUM(CASE WHEN tipo='canjeado' THEN ABS(cantidad) ELSE 0 END),0) AS total_canjeado FROM tokens");
                    $resumen = $stmtRes->fetch(PDO::FETCH_ASSOC);
                }

                $response = [
                    'success'      => true,
                    'datos'        => $datos,
                    'total'        => $total,
                    'pagina'       => $pagina,
                    'totalPaginas' => $totalPaginas,
                    'limite'       => $limite
                ];
                if ($resumen !== null) {
                    $response['resumen'] = $resumen;
                }
                break;

            case 'buscarUsuariosTokens':
                global $pdo;
                $q = trim((string)($p['q'] ?? ''));
                if ($q !== '') {
                    $stmtUsr = $pdo->prepare("SELECT usuario, COALESCE(token_saldo, 0) AS saldo FROM usuarios WHERE (papelera='no' OR papelera='' OR papelera IS NULL) AND usuario LIKE ? ORDER BY token_saldo DESC, usuario ASC LIMIT 12");
                    $stmtUsr->execute(['%' . $q . '%']);
                } else {
                    $stmtUsr = $pdo->query("SELECT usuario, COALESCE(token_saldo, 0) AS saldo FROM usuarios WHERE (papelera='no' OR papelera='' OR papelera IS NULL) ORDER BY token_saldo DESC, usuario ASC LIMIT 12");
                }
                $response = ['success' => true, 'datos' => $stmtUsr->fetchAll(PDO::FETCH_ASSOC)];
                break;

            case 'ajustarTokensAdmin':
                global $pdo;
                $usuarioObj   = trim($p['usuario_objetivo'] ?? '');
                $cantidad     = (int)($p['cantidad'] ?? 0);
                $operacion    = $p['operacion'] ?? 'sumar'; // 'sumar' o 'restar'
                $motivoManual = trim($p['motivo'] ?? 'Ajuste manual de tokens');
                if (empty($usuarioObj) || $cantidad <= 0) throw new Exception('Usuario y cantidad son requeridos.');

                $response = ajustarTokensUsuario($usuarioObj, $cantidad, $operacion, $motivoManual, $usuarioAdmin);
                break;

            case 'renovarTokensAdmin':
                global $pdo;
                $tokenId      = (int)($p['token_id'] ?? 0);
                $mesesExtra   = (int)($p['meses_extra'] ?? 6);
                if (!$tokenId) throw new Exception('ID de token requerido.');

                $stmtTk = $pdo->prepare("SELECT id, usuario, fecha_expiracion FROM tokens WHERE id = ? AND tipo IN ('ganado','bono')");
                $stmtTk->execute([$tokenId]);
                $tk = $stmtTk->fetch(PDO::FETCH_ASSOC);
                if (!$tk) throw new Exception('Token no encontrado.');

                $nuevaExp = date('Y-m-d H:i:s', strtotime('+' . $mesesExtra . ' months'));
                $pdo->prepare("UPDATE tokens SET fecha_expiracion = ? WHERE id = ?")->execute([$nuevaExp, $tokenId]);
                $response = ['success' => true, 'msg' => "Token renovado hasta $nuevaExp."];
                break;

            // ==================== RANKING ADMIN (Materialized View) ====================
            case 'getRankingAdmin':
                global $pdo;
                $stmt = $pdo->query("SELECT usuarios, conteo, saldos FROM ranking");
                $response = ["success" => true, "datos" => $stmt->fetchAll(PDO::FETCH_ASSOC)];
                break;
                
            case 'actualizarRankingDiario':
                $response = actualizarRankingDiario();
                break;
            case 'getCuentasActivasBot':
                global $pdo;
                // Solo jalamos las que est�n Vendidas o en Garant�a, y que no est�n en la papelera
                $sql = "SELECT cuenta, fecha_venta, dias_cuenta, servicio_nombre 
                        FROM inventario 
                        WHERE LOWER(vendida) IN ('si', 'garantia') 
                        AND (papelera = 'no' OR papelera = '' OR papelera IS NULL)";
                $stmt = $pdo->query($sql);
                
                $response = ['success' => true, 'datos' => $stmt->fetchAll(PDO::FETCH_ASSOC)];
                @file_put_contents($cacheBotActivasFile, json_encode($response));
                @file_put_contents($cacheBotActivasMeta, hash('sha256', $usuarioAdmin . '|' . $tokenAdmin));
                break;
            case 'reversarVenta':
    global $pdo;
    $idCuenta = $p['id_cuenta'] ?? 0;
    if (!$idCuenta) throw new Exception("ID de cuenta no especificado.");

    $pdo->beginTransaction();
    try {
        $stmtInv = $pdo->prepare("SELECT * FROM inventario WHERE id = ? FOR UPDATE");
        $stmtInv->execute([$idCuenta]);
        $cuenta = $stmtInv->fetch(PDO::FETCH_ASSOC);

        if (!$cuenta) throw new Exception("La cuenta no existe.");
        if (!in_array(strtolower($cuenta['vendida']), ['si', 'garantia'])) {
            throw new Exception("Solo se pueden reversar cuentas activas o en garant�a.");
        }

        $usuarioCliente = $cuenta['usuario_comprador'];
        $precioReembolso = (float)($cuenta['precio_compra'] ?? 0);
        $ordenOriginal = $cuenta['order_id'] ?? 'Sin-orden';
        $servicioNombre = $cuenta['servicio_nombre'];

        if (!empty($usuarioCliente) && $usuarioCliente !== 'GENERICO') {
            $stmtUser = $pdo->prepare("SELECT id, saldo FROM usuarios WHERE usuario = ? FOR UPDATE");
            $stmtUser->execute([$usuarioCliente]);
            $user = $stmtUser->fetch(PDO::FETCH_ASSOC);
            if (!$user) throw new Exception("El cliente no existe en la base de datos.");

            $nuevoSaldo = (float)$user['saldo'] + $precioReembolso;
            $pdo->prepare("UPDATE usuarios SET saldo = ? WHERE id = ?")->execute([$nuevoSaldo, $user['id']]);

            $motivoMov = "Reembolso de orden $ordenOriginal - Servicio: $servicioNombre";
            $pdo->prepare("INSERT INTO movimientos (usuario, usuario_que_realiza, motivo, movimiento, saldo_nuevo, order_id) VALUES (?, ?, ?, ?, ?, ?)")
                ->execute([$usuarioCliente, $usuarioAdmin, $motivoMov, $precioReembolso, $nuevoSaldo, "REV-" . $ordenOriginal]);
        }

        $notaActual = $cuenta['notas'] ?? '';
        $pdo->prepare("UPDATE inventario SET 
            vendida = 'no', 
            usuario_comprador = NULL, 
            fecha_venta = NULL, 
            order_id = NULL, 
            precio_compra = 0,
            notas = NULL
            WHERE id = ?")->execute([$idCuenta]);

        $pdo->prepare("UPDATE servicios SET disponibles = disponibles + 1 WHERE nombre = ?")->execute([$servicioNombre]);

        $pdo->commit();
        notificarStockDisponibleTelegram($pdo, $servicioNombre);
        $response = ["success" => true, "msg" => "Venta reversada. Se reembolsaron $" . number_format($precioReembolso, 0, ',', '.') . " a $usuarioCliente."];
    } catch (Exception $e) {
        $pdo->rollBack();
        throw new Exception("Error al reversar: " . $e->getMessage());
    }
    break;
    // ==================== RECOMENDACIONES VIP ====================
    case 'getRecomendaciones':
        global $pdo;
        $stmt = $pdo->query("SELECT * FROM recomendaciones ORDER BY id DESC");
        $response = ["success" => true, "datos" => $stmt->fetchAll(PDO::FETCH_ASSOC)];
        break;

    case 'addRecomendacionesMulti':
        global $pdo;
        $recomendaciones = $p['recomendaciones'] ?? [];
        
        if (!is_array($recomendaciones) || count($recomendaciones) == 0) {
            $response = ["success" => false, "msg" => "Faltan datos"];
            break;
        }
        
        $stmt = $pdo->prepare("INSERT INTO recomendaciones (titulo, url_imagen, plataforma, categoria, resumen, gancho, color) VALUES (?, ?, ?, ?, ?, ?, ?)");
        $count = 0;
        foreach ($recomendaciones as $r) {
            if ($stmt->execute([
                $r['titulo'] ?? '', 
                $r['url_imagen'] ?? '', 
                $r['plataforma'] ?? '', 
                $r['categoria'] ?? 'General',
                $r['resumen'] ?? '', 
                $r['gancho'] ?? '',
                $r['color'] ?? ''
            ])) {
                $count++;
            }
        }
        $response = ["success" => true, "msg" => "$count recomendaciones a�adidas correctamente"];
        break;

    case 'deleteRecomendacion':
        global $pdo;
        $id = $p['id'] ?? null;
        if (!$id) {
            $response = ["success" => false, "msg" => "Falta ID"];
            break;
        }
        $stmt = $pdo->prepare("DELETE FROM recomendaciones WHERE id = ?");
        if ($stmt->execute([$id])) {
            $response = ["success" => true, "msg" => "Recomendacion eliminada"];
        } else {
            $response = ["success" => false, "msg" => "Error al eliminar"];
        }
        break;

    case 'editRecomendacion':
        global $pdo;
        $id = $p['id'] ?? null;
        if (!$id) {
            $response = ["success" => false, "msg" => "Falta ID"];
            break;
        }
        $stmt = $pdo->prepare("UPDATE recomendaciones SET titulo = ?, url_imagen = ?, plataforma = ?, color = ?, categoria = ?, resumen = ?, gancho = ? WHERE id = ?");
        if ($stmt->execute([
            $p['titulo'] ?? '', 
            $p['url_imagen'] ?? '', 
            $p['plataforma'] ?? '', 
            $p['color'] ?? '',
            $p['categoria'] ?? 'General',
            $p['resumen'] ?? '', 
            $p['gancho'] ?? '',
            $id
        ])) {
            $response = ["success" => true, "msg" => "Recomendacin actualizada correctamente"];
        } else {
            $response = ["success" => false, "msg" => "Error al actualizar"];
        }
        break;

    case 'getLlaveSecretaDRM':
        // NUEVO: Verificador oficial de sesin Admin que retorna la llave para DRM
        $response = ["success" => true, "llave_app" => "DW_Admin_Panel_Secret_Key_2026_Secure"];
        break;

    }
    }
} catch (PDOException $pdoErr) {
    error_log('Error SQL en admin_api: ' . $pdoErr->getMessage());
    $response = ["success" => false, "msg" => "Error interno de base de datos."];
} catch (Throwable $err) {
    $response = ["success" => false, "msg" => $err->getMessage()];
}

// 🔥 LIMPIEZA M�GICA: Borra cualquier warning o texto accidental antes del JSON
ob_clean();
echo json_encode($response);

// Colgamos la "llamada" con TiDB para liberar la RAM y el 0.1 CPU inmediatamente
$pdo = null;


/**
 * =========================================================================
 * FUNCIONES DEL ADMINISTRADOR
 * =========================================================================
 */

function asegurarTokenModoClienteBot(array &$filas, string $usuarioObjetivo = 'brall'): void {
    global $pdo;
    $objetivoLower = strtolower(trim($usuarioObjetivo));
    if ($objetivoLower === '') return;

    foreach ($filas as &$fila) {
        if (!is_array($fila)) continue;
        if (strtolower(trim((string)($fila['usuario'] ?? ''))) !== $objetivoLower) continue;

        $tokenActual = (string)($fila['token'] ?? '');
        $expiraRaw   = trim((string)($fila['token_expires'] ?? ''));
        $expiraTs    = ($expiraRaw !== '') ? @strtotime($expiraRaw) : false;

        if (strlen($tokenActual) >= 16 && $expiraTs !== false && $expiraTs > (time() + 300)) {
            break;
        }

        try {
            $nuevoToken = bin2hex(random_bytes(32));
            if (isset($fila['id'])) {
                $stmtUpd = $pdo->prepare("UPDATE usuarios SET token = ?, token_expires = DATE_ADD(NOW(), INTERVAL 24 HOUR) WHERE id = ?");
                $stmtUpd->execute([$nuevoToken, $fila['id']]);
            } else {
                $stmtUpd = $pdo->prepare("UPDATE usuarios SET token = ?, token_expires = DATE_ADD(NOW(), INTERVAL 24 HOUR) WHERE LOWER(usuario) = ?");
                $stmtUpd->execute([$nuevoToken, $objetivoLower]);
            }
            $fila['token'] = $nuevoToken;
        } catch (Exception $e) {
            error_log('Error renovando token Modo Cliente: ' . $e->getMessage());
        }
        break;
    }
    unset($fila);
}

function sanitizarFilasUsuariosAdmin(array $filas, string $rolQuienPide, array $usuariosPermitidosToken = []): array {
    $camposSensibles = ['clave', 'token', 'codigo_2fa', 'expiracion_2fa', 'token_recuperacion', 'expiracion_token_rec'];
    if ($rolQuienPide !== 'Admin') {
        $camposSensibles[] = 'api_key';
    }
    $permitidos = array_map(static function ($u) {
        return strtolower(trim((string)$u));
    }, $usuariosPermitidosToken);

    foreach ($filas as &$fila) {
        if (!is_array($fila)) continue;
        $usuarioFila = strtolower(trim((string)($fila['usuario'] ?? '')));
        $mantenerToken = ($rolQuienPide === 'Admin' && !empty($permitidos) && in_array($usuarioFila, $permitidos, true));

        foreach ($camposSensibles as $campo) {
            if ($campo === 'token' && $mantenerToken) {
                continue;
            }
            unset($fila[$campo]);
        }
    }
    unset($fila);
    return $filas;
}

function validarPermisoTablaTrabajador(string $tabla, string $rolActual, array $permisosActuales, string $accionModo) {
    if ($rolActual !== 'Trabajador') return;
    if ($tabla === 'movimientos') {
        throw new Exception("🛑 ACCESO DENEGADO: Solo el Administrador puede manipular movimientos financieros.");
    }
    $mapaTabla = [
        'inventario' => ['mod-inventario', 'mod-productos-todos'],
        'servicios'  => ['mod-productos-servicios'],
        'usuarios'   => ($accionModo === 'eliminar') ? ['del-usuarios'] : ['mod-usuarios-editar', 'del-usuarios'],
    ];
    $requeridos = $mapaTabla[$tabla] ?? [];
    foreach ($requeridos as $perm) {
        if (in_array($perm, $permisosActuales, true)) return;
    }
    throw new Exception("🛑 ACCESO DENEGADO: No tienes permisos sobre la tabla '$tabla'.");
}

function eliminarImagenLocalSegura($ruta) {
    if (!is_string($ruta) || trim($ruta) === '' || preg_match('/^https?:\/\//i', $ruta)) return;
    $ext = strtolower(pathinfo($ruta, PATHINFO_EXTENSION));
    if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true)) return;
    $real = @realpath($ruta);
    if ($real === false || !is_file($real)) return;
    $dirsPermitidos = array_filter([@realpath(__DIR__ . '/imagenes'), @realpath(__DIR__ . '/uploads')]);
    foreach ($dirsPermitidos as $base) {
        $baseSlash = rtrim($base, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        if (strpos($real, $baseSlash) === 0) {
            @unlink($real);
            return;
        }
    }
}

function obtenerDatosAdmin($usuario, $token) {
    global $pdo;
    if (!is_string($usuario) || trim($usuario) === '' || !is_string($token) || strlen($token) < 16) return false;
    $stmt = $pdo->prepare("SELECT rol, permisos, token FROM usuarios WHERE usuario = ? AND token = ? AND token_expires >= NOW() AND (papelera = 'no' OR papelera = '' OR papelera IS NULL) AND (locked_until IS NULL OR locked_until <= NOW()) AND rol IN ('Admin', 'Trabajador') LIMIT 1");
    $stmt->execute([$usuario, $token]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row || !hash_equals((string)$row['token'], $token)) return false;
    return ['rol' => $row['rol'], 'permisos' => $row['permisos']];
}

function loginAdmin($usuario, $clave) {
    global $pdo;

    // 🔥 ANTI BRUTE-FORCE REAL (Servidor)
    $estadoBF = checkLoginBruteForce();
    if ($estadoBF['bloqueado']) {
        sleep(2);
        return ['success' => false, 'msg' => $estadoBF['msg']];
    }

    $stmt = $pdo->prepare("SELECT id, token, saldo, rol, permisos, clave, telefono, telegram_id, canal_notificacion FROM usuarios WHERE usuario = ? AND rol IN ('Admin', 'Trabajador') AND (papelera = 'no' OR papelera = '' OR papelera IS NULL) AND (locked_until IS NULL OR locked_until <= NOW())");
    $stmt->execute([$usuario]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($user && (password_verify($clave, $user['clave']) || $user['clave'] === $clave)) {
        // ✅ Login exitoso (clave correcta): limpiar fallos
        limpiarFallosLogin($estadoBF);

        // 🛡️ 2FA para el Administrador 
        if ($user['rol'] === 'Admin') {
            $codigo = random_int(100000, 999999);
            $hash = password_hash($codigo, PASSWORD_BCRYPT);
            $expira2fa = date('Y-m-d H:i:s', strtotime('+5 minutes'));
            
            $pdo->prepare("UPDATE usuarios SET codigo_2fa = ?, expiracion_2fa = ? WHERE id = ?")->execute([$hash, $expira2fa, $user['id']]);
            
            $telAdmin = trim($user['telefono'] ?? '');
            $tgAdmin = trim($user['telegram_id'] ?? '');
            
            // Si no tiene telegram_id configurado aún en BD, fallback al ID de admin autorizado
            if (empty($tgAdmin)) {
                $tgAdmin = '745015554';
            }

            $canalAdmin = strtolower(trim($user['canal_notificacion'] ?? 'ambos'));
            if (!in_array($canalAdmin, ['whatsapp', 'telegram', 'ambos'])) $canalAdmin = 'ambos';

            // Comprobar si hay restricción global por el Master Switch (Kill-Switch)
            try {
                $stmtCfg = $pdo->query("SELECT valor FROM configuracion WHERE llave = 'canales_notificacion_activos' LIMIT 1");
                $globalCanal = strtolower(trim($stmtCfg->fetchColumn() ?: 'ambos'));
                if ($globalCanal === 'whatsapp') {
                    $canalAdmin = 'whatsapp';
                } else if ($globalCanal === 'telegram') {
                    $canalAdmin = 'telegram';
                }
            } catch (Exception $e) {}

            // Disparar Webhook al Bot
            if (!empty($telAdmin) || !empty($tgAdmin)) {
                $botUrl = 'https://wsp-x3j7.onrender.com/webhook/2fa';
                $payload = json_encode([
                    'bot_token' => 'KEY_SECRETA_JEICO_999',
                    'usuario' => $user['usuario'] ?? 'Admin',
                    'telefono_admin' => $telAdmin,
                    'telegram_id' => $tgAdmin,
                    'canal' => $canalAdmin,
                    'codigo' => $codigo
                ]);
                $ch = curl_init($botUrl);
                curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
                curl_setopt($ch, CURLOPT_HTTPHEADER, array('Content-Type:application/json'));
                curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                curl_setopt($ch, CURLOPT_TIMEOUT_MS, 1500); 
                curl_exec($ch);
                curl_close($ch);
            }
            $soloDigitos = preg_replace('/\D/', '', $user['telefono'] ?? '');
            $ultimos4 = strlen($soloDigitos) >= 4 ? substr($soloDigitos, -4) : $soloDigitos;
            $tgMascara = !empty($tgAdmin) ? "ID " . substr($tgAdmin, 0, 3) . "•••" : "";

            $msg2fa = ($canalAdmin === 'telegram')
                ? "Código de seguridad enviado a tu Telegram ($tgMascara)."
                : (($canalAdmin === 'ambos')
                    ? "Código de seguridad enviado a tu WhatsApp y Telegram."
                    : "Código de seguridad enviado a tu WhatsApp.");

            return [
                "success" => true,
                "require_2fa" => true,
                "usuario" => $usuario,
                "canal" => $canalAdmin,
                "ultimos4" => $ultimos4,
                "telegram_id_mascara" => $tgMascara,
                "telefono_mascara" => !empty($ultimos4) ? "•••• " . $ultimos4 : "",
                "msg" => $msg2fa
            ];
        }

        // 🔥 TOKEN TEMPORAL CON EXPIRACIN (24h)
        $token = bin2hex(random_bytes(32)); 
        $expira = date('Y-m-d H:i:s', strtotime('+24 hours'));
        
        $pdo->prepare("UPDATE usuarios SET token = ?, token_expires = ? WHERE id = ?")->execute([$token, $expira, $user['id']]);
        
        return [
            "success" => true, 
            "token" => $token, 
            "usuario" => $usuario,
            "rol" => $user['rol'],
            "permisos" => $user['permisos'],
            "token_expires" => $expira,
            "llave_app" => "DW_Admin_Panel_Secret_Key_2026_Secure"
        ];
    }

    // 🔒 Registrar fallo
    registrarFalloLogin($estadoBF);
    sleep(2);
    return ["success" => false, "msg" => "Credenciales incorrectas o no tienes acceso al panel."];
}

function verify2faAdmin($usuario, $codigo) {
    global $pdo;
    $estadoBF = checkLoginBruteForce();
    if ($estadoBF['bloqueado']) {
        sleep(2);
        return ['success' => false, 'msg' => $estadoBF['msg']];
    }

    $stmt = $pdo->prepare("SELECT id, rol, permisos, codigo_2fa, expiracion_2fa FROM usuarios WHERE usuario = ? AND rol = 'Admin' AND (papelera = 'no' OR papelera = '' OR papelera IS NULL) AND (locked_until IS NULL OR locked_until <= NOW())");
    $stmt->execute([$usuario]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if ($user && $user['codigo_2fa']) {
        if (strtotime($user['expiracion_2fa']) < time()) {
            return ["success" => false, "msg" => "El código ha expirado. Inicia sesión nuevamente."];
        }
        if (password_verify($codigo, $user['codigo_2fa'])) {
            limpiarFallosLogin($estadoBF);
            // Limpiar 2fa
            $pdo->prepare("UPDATE usuarios SET codigo_2fa = NULL, expiracion_2fa = NULL WHERE id = ?")->execute([$user['id']]);
            
            // Iniciar sesión real
            $token = bin2hex(random_bytes(32)); 
            $expira = date('Y-m-d H:i:s', strtotime('+24 hours'));
            $pdo->prepare("UPDATE usuarios SET token = ?, token_expires = ? WHERE id = ?")->execute([$token, $expira, $user['id']]);
            
            return [
                "success" => true, 
                "token" => $token, 
                "usuario" => $usuario,
                "rol" => $user['rol'],
                "permisos" => $user['permisos'],
                "token_expires" => $expira,
                "llave_app" => "DW_Admin_Panel_Secret_Key_2026_Secure"
            ];
        }
    }
    registrarFalloLogin($estadoBF);
    sleep(2);
    return ["success" => false, "msg" => "Código de seguridad incorrecto."];
}

function getInventario($pagina, $limite, $filtro) {
    global $pdo;
    $pagina = max(1, (int)$pagina);
    $limite = max(1, min(5000, (int)$limite));
    $offset = ($pagina - 1) * $limite;
    
    // 🔥 EL BLINDAJE: Ahora lee 'no', campos vacos y valores nulos
    $where = "WHERE (papelera = 'no' OR papelera = '' OR papelera IS NULL) AND LOWER(vendida) NOT IN ('vencida', 'reemplazada')";
    $params = [];
    if ($filtro !== "") {
        $where .= " AND (cuenta LIKE ? OR servicio_nombre LIKE ? OR usuario_comprador LIKE ?)";
        $params = ["%$filtro%", "%$filtro%", "%$filtro%"];
    }

    $stmtCount = $pdo->prepare("SELECT COUNT(*) FROM inventario $where");
    $stmtCount->execute($params);
    $total = $stmtCount->fetchColumn();

    $sql = "SELECT *, 
            (CASE 
                WHEN vendida = 'Si' AND fecha_venta IS NOT NULL THEN DATEDIFF(DATE_ADD(fecha_venta, INTERVAL dias_cuenta DAY), CURDATE())
                ELSE dias_cuenta 
            END) AS dias_restantes
            FROM inventario $where ORDER BY id DESC LIMIT $limite OFFSET $offset";
            
    $stmtData = $pdo->prepare($sql);
    $stmtData->execute($params);

    return [
        "success" => true, 
        "datos" => $stmtData->fetchAll(PDO::FETCH_ASSOC), 
        "total" => $total, 
        "paginas" => ceil($total / $limite)
    ];
}

function getInventarioVencido() {
    global $pdo;
    
    $cacheFile = sys_get_temp_dir() . '/cache_vencidas_' . date('Y-m-d') . '.json';
    
    // Si el caché de hoy existe, devuélvelo inmediatamente y ahorra memoria
    if (file_exists($cacheFile)) {
        $jsonCachado = file_get_contents($cacheFile);
        $datosCachados = json_decode($jsonCachado, true);
        if ($datosCachados) {
            return [
                "success" => true,
                "datos" => $datosCachados,
                "msg" => "Cargado desde caché"
            ];
        }
    }
    
    // Si no existe, consultamos a la BD (SQL pesado)
    $where = "WHERE (papelera = 'no' OR papelera = '' OR papelera IS NULL) AND LOWER(vendida) IN ('vencida', 'reemplazada')";
    $sql = "SELECT *, 
            (CASE 
                WHEN vendida = 'Si' AND fecha_venta IS NOT NULL THEN DATEDIFF(DATE_ADD(fecha_venta, INTERVAL dias_cuenta DAY), CURDATE())
                WHEN vendida = 'Vencida' THEN 0 
                ELSE dias_cuenta 
            END) AS dias_restantes
            FROM inventario $where ORDER BY id DESC";
            
    $stmt = $pdo->prepare($sql);
    $stmt->execute();
    
    $datos = [];
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $datos[] = [
            "id" => $row['id'],
            "servicio_nombre" => $row['servicio_nombre'],
            "cuenta" => $row['cuenta'],
            "fecha_inicio" => $row['fecha_venta'],
            "dias_cuenta" => $row['dias_restantes'],
            "usuario_comprador" => $row['usuario_comprador'],
            "precio_compra" => $row['precio_compra'],
            "vendida" => $row['vendida'],
            "order_id" => $row['order_id'],
            "notas" => $row['notas']
        ];
    }
    
    // Guardamos el JSON temporal para el resto del día
    file_put_contents($cacheFile, json_encode($datos));
    
    return [
        "success" => true,
        "datos" => $datos
    ];
}

function getPedidos($pagina, $limite, $filtro, $esAdmin, $usuarioSolicitante) {
    global $pdo;
    $pagina = max(1, (int)$pagina);
    $limite = max(1, min(5000, (int)$limite));
    $offset = ($pagina - 1) * $limite;

    $where = "WHERE vendida IN ('Si', 'Garantia', 'Reemplazada', 'Vencida')";
    $params = [];

    if (!$esAdmin) {
        $where .= " AND usuario_comprador = ?";
        $params[] = $usuarioSolicitante;
    }

    if (!empty($filtro)) {
        $where .= " AND (order_id LIKE ? OR cuenta LIKE ? OR servicio_nombre LIKE ? OR usuario_comprador LIKE ?)";
        $params[] = "%$filtro%";
        $params[] = "%$filtro%";
        $params[] = "%$filtro%";
        $params[] = "%$filtro%";
    }

    $stmtCount = $pdo->prepare("SELECT COUNT(*) FROM inventario $where");
    $stmtCount->execute($params);
    $total = $stmtCount->fetchColumn();

    $hasPrecioCompra = true;
    // Columna precio_compra asumida presente (evita consulta por petición)
    $precioCol = $hasPrecioCompra ? "precio_compra" : "0 as precio_compra";

    // 🔥 TRADUCTOR MULTIFORMATO PARA EL ORDENAMIENTO EXACTO
    $ordenFechasSQL = "COALESCE(
        STR_TO_DATE(fecha_venta, '%Y-%m-%d %H:%i:%s'),
        STR_TO_DATE(fecha_venta, '%Y-%m-%d'),
        STR_TO_DATE(fecha_venta, '%d/%m/%Y %H:%i:%s'),
        STR_TO_DATE(fecha_venta, '%d/%m/%Y'),
        STR_TO_DATE(fecha_venta, '%e/%c/%Y %H:%i:%s'),
        STR_TO_DATE(fecha_venta, '%e/%c/%Y')
    )";

    $sql = "SELECT 
                order_id AS orderId,
                fecha_venta AS fecha,
                servicio_nombre AS servicio,
                cuenta,
                usuario_comprador AS comprador,
                $precioCol AS precio,
                notas,
                vendida AS estado
            FROM inventario 
            $where 
            ORDER BY $ordenFechasSQL DESC 
            LIMIT $limite OFFSET $offset";

    $stmtData = $pdo->prepare($sql);
    $stmtData->execute($params);

    return [
        "success" => true,
        "datos" => $stmtData->fetchAll(PDO::FETCH_ASSOC),
        "total" => $total,
        "paginaActual" => $pagina,
        "totalPaginas" => ceil($total / $limite),
        "filtroUsado" => $filtro
    ];
}

// 🔥 LGICA DE STOCK: Suma al subir cuenta (Con autogenerador de ID)
function crearCuenta($cuenta, $fecha, $dias, $servicio) {
    global $pdo;
    if(empty($servicio) || empty($cuenta) || empty($fecha) || $dias <= 0) {
        throw new Exception("Todos los campos son obligatorios y los días deben ser mayores a 0.");
    }
    
    // Generamos el ID numérico único
    $idNuevo = mt_rand(10000000, 99999999);
    
    // Inyectamos el ID y forzamos el estado vendida = 'no'
    $stmt = $pdo->prepare("INSERT INTO inventario (id, cuenta, fecha_inicio, dias_cuenta, servicio_nombre, vendida) VALUES (?, ?, ?, ?, ?, 'no')");
    $stmt->execute([$idNuevo, $cuenta, $fecha, $dias, $servicio]);
    
    // Sumamos al stock
    $pdo->prepare("UPDATE servicios SET disponibles = disponibles + 1 WHERE nombre = ?")->execute([$servicio]);
    notificarStockDisponibleTelegram($pdo, $servicio);
    
    return ["success" => true, "msg" => "Producto añadido exitosamente.", "id" => $idNuevo];
}

// 🔥 LÓGICA DE STOCK: Reajuste si el admin cambia la categoría de una cuenta libre
function editarCuenta($id, $cuenta, $fecha, $dias, $servicio) {
    global $pdo;
    if(empty($servicio) || empty($cuenta) || empty($fecha) || $dias <= 0) {
        throw new Exception("Todos los campos son obligatorios.");
    }
    
    $stmtCheck = $pdo->prepare("SELECT servicio_nombre, vendida, papelera FROM inventario WHERE id = ?");
    $stmtCheck->execute([$id]);
    $oldInv = $stmtCheck->fetch(PDO::FETCH_ASSOC);
    
    $reabastecioServicio = false;
    if ($oldInv && strtolower($oldInv['vendida']) === 'no' && strtolower($oldInv['papelera']) === 'no' && $oldInv['servicio_nombre'] !== $servicio) {
        // Le restamos 1 a la categoría vieja y le sumamos 1 a la categoría nueva
        $pdo->prepare("UPDATE servicios SET disponibles = disponibles - 1 WHERE nombre = ? AND disponibles > 0")->execute([$oldInv['servicio_nombre']]);
        $pdo->prepare("UPDATE servicios SET disponibles = disponibles + 1 WHERE nombre = ?")->execute([$servicio]);
        $reabastecioServicio = true;
    }
    
    $stmt = $pdo->prepare("UPDATE inventario SET servicio_nombre = ?, cuenta = ?, fecha_inicio = ?, dias_cuenta = ? WHERE id = ?");
    $stmt->execute([$servicio, $cuenta, $fecha, $dias, $id]);
    if ($reabastecioServicio) {
        notificarStockDisponibleTelegram($pdo, $servicio);
    }
    return ["success" => true, "msg" => "Producto actualizado correctamente."];
}

// 🔥 LÓGICA DE STOCK: Suma en ciclo (Con autogenerador de IDs)
function importarCuentasMasivas($cuentas) {
    global $pdo;
    if(!is_array($cuentas) || count($cuentas) == 0) throw new Exception("No hay datos para importar.");

    $pdo->beginTransaction();
    try {
        // Preparamos la consulta incluyendo el ID y el vendida = 'no'
        $stmt = $pdo->prepare("INSERT INTO inventario (id, cuenta, fecha_inicio, dias_cuenta, servicio_nombre, vendida) VALUES (?, ?, ?, ?, ?, 'no')");
        $insertadas = 0;
        $idsGenerados = [];
        $serviciosImportados = [];
        foreach ($cuentas as $c) {
            $idNuevo = mt_rand(10000000, 99999999); // Genera ID para CADA cuenta del bucle
            $stmt->execute([$idNuevo, $c['cuenta'], $c['fecha'], $c['dias'], $c['servicio']]);
            $pdo->prepare("UPDATE servicios SET disponibles = disponibles + 1 WHERE nombre = ?")->execute([$c['servicio']]);
            $insertadas++;
            $idsGenerados[] = $idNuevo;
            $serviciosImportados[] = $c['servicio'];
        }
        $pdo->commit();
        notificarStockDisponibleTelegram($pdo, $serviciosImportados);
        return ["success" => true, "msg" => "$insertadas productos importados correctamente.", "ids" => $idsGenerados];
    } catch (Exception $e) {
        $pdo->rollBack();
        throw new Exception("Error al importar. Detalles: " . $e->getMessage());
    }
}

function descargarInventario() {
    global $pdo;
    $hasPrecioCompra = true;
    // Columna precio_compra asumida presente (evita consulta por petición)
    $precioCol = $hasPrecioCompra ? "precio_compra" : "0 as precio_compra";

    // 🔥 EL BLINDAJE: Aplica tambi�n para la descarga de Excel
    $stmt = $pdo->query("SELECT cuenta AS Cuenta, fecha_inicio AS FechaInicio, dias_cuenta AS Dias, servicio_nombre AS Servicio, vendida AS Vendida, usuario_comprador AS Comprador, fecha_venta as FechaVenta, order_id, $precioCol FROM inventario WHERE (papelera = 'no' OR papelera = '' OR papelera IS NULL)");
    return ["success" => true, "datos" => $stmt->fetchAll(PDO::FETCH_ASSOC)];
}

// 🔥 L�GICA DE STOCK: Resta 1 porque la cuenta sale manual
function asignarCuentaManual($servicio, $usuarioDestino, $adminUser) {
    global $pdo;
    $pdo->beginTransaction();
    try {
        $stmtInv = $pdo->prepare("SELECT id, cuenta FROM inventario WHERE servicio_nombre = ? AND vendida = 'no' LIMIT 1 FOR UPDATE");
        $stmtInv->execute([$servicio]);
        $cuenta = $stmtInv->fetch(PDO::FETCH_ASSOC);

        if (!$cuenta) throw new Exception("No hay cuentas disponibles de $servicio.");

        $orderId = "MNL-" . strtoupper(uniqid());

        $stmtSrv = $pdo->prepare("SELECT precio FROM servicios WHERE nombre = ?");
        $stmtSrv->execute([$servicio]);
        $srvData = $stmtSrv->fetch(PDO::FETCH_ASSOC);
        if(!$srvData) throw new Exception("El servicio no est� configurado en la tabla de servicios.");

        $precio = (float)$srvData['precio'];

        $hasPrecioCompra = true;
        // Columna precio_compra asumida presente (evita consulta por petición)

        if ($usuarioDestino === 'GENERICO') {
            if ($hasPrecioCompra) {
                $stmtUpdate = $pdo->prepare("UPDATE inventario SET vendida = 'Si', usuario_comprador = 'GENERICO', fecha_venta = NOW(), order_id = ?, precio_compra = ? WHERE id = ?");
                $stmtUpdate->execute([$orderId, $precio, $cuenta['id']]);
            } else {
                $stmtUpdate = $pdo->prepare("UPDATE inventario SET vendida = 'Si', usuario_comprador = 'GENERICO', fecha_venta = NOW(), order_id = ? WHERE id = ?");
                $stmtUpdate->execute([$orderId, $cuenta['id']]);
            }
            $pdo->prepare("UPDATE servicios SET disponibles = disponibles - 1 WHERE nombre = ? AND disponibles > 0")->execute([$servicio]);
            $pdo->commit();
            return ["success" => true, "msg" => "Asignado a Gen�rico.", "datos" => $cuenta];
        }

        $stmtU = $pdo->prepare("SELECT id, saldo FROM usuarios WHERE usuario = ? FOR UPDATE");
        $stmtU->execute([$usuarioDestino]);
        $user = $stmtU->fetch(PDO::FETCH_ASSOC);
        if(!$user) throw new Exception("El usuario '$usuarioDestino' no existe.");

        if ($user['saldo'] < $precio) {
            throw new Exception("El usuario no tiene saldo suficiente. Cuesta $".number_format($precio,0)." y tiene $".number_format($user['saldo'],0).".");
        }

        $nuevoSaldo = $user['saldo'] - $precio;

        if ($hasPrecioCompra) {
            $stmtUpdateInv = $pdo->prepare("UPDATE inventario SET vendida = 'Si', usuario_comprador = ?, fecha_venta = NOW(), order_id = ?, precio_compra = ? WHERE id = ?");
            $stmtUpdateInv->execute([$usuarioDestino, $orderId, $precio, $cuenta['id']]);
        } else {
            $stmtUpdateInv = $pdo->prepare("UPDATE inventario SET vendida = 'Si', usuario_comprador = ?, fecha_venta = NOW(), order_id = ? WHERE id = ?");
            $stmtUpdateInv->execute([$usuarioDestino, $orderId, $cuenta['id']]);
        }

        $pdo->prepare("UPDATE servicios SET disponibles = disponibles - 1 WHERE nombre = ? AND disponibles > 0")->execute([$servicio]);

        $stmtUpdateUser = $pdo->prepare("UPDATE usuarios SET saldo = ? WHERE id = ?");
        $stmtUpdateUser->execute([$nuevoSaldo, $user['id']]);

        $motivo = "Compra por Admin/Staff: $servicio";

        $stmtMov = $pdo->prepare("INSERT INTO movimientos (usuario, usuario_que_realiza, motivo, movimiento, saldo_nuevo, order_id) VALUES (?, ?, ?, ?, ?, ?)");
        $stmtMov->execute([$usuarioDestino, $adminUser, $motivo, -$precio, $nuevoSaldo, $orderId]);

        $pdo->commit();
        
        return ["success" => true, "msg" => "Cuenta asignada y cobrada.", "datos" => $cuenta, "nuevo_saldo" => $nuevoSaldo];

    } catch (Exception $e) {
        $pdo->rollBack();
        throw new Exception($e->getMessage());
    }
}

// 🔥 NUEVA L�GICA: ASIGNAR CUENTA REGALO (CON SYNC A GOOGLE SHEETS) 🔥
function asignarCuentaRegalo($p, $adminUser) {
    global $pdo;
    
    $usuarioDestino = trim($p['usuario_destino'] ?? '');
    $tipoAsignacion = $p['tipo_asignacion'] ?? 'stock';
    $montoUnitario = isset($p['monto']) ? max(0, (float)$p['monto']) : 0.0;
    $permitirNegativo = !empty($p['permitir_negativo']);
    
    if (empty($usuarioDestino)) throw new Exception("Usuario destino no especificado.");
    
    // Columnas cuenta/notas TEXT y precio_compra asumidas ya migradas en BD (evita ALTER TABLE por petición)
    
    $pdo->beginTransaction();
    try {
        // Verificar que el usuario exista
        $stmtU = $pdo->prepare("SELECT id, saldo, usuario FROM usuarios WHERE usuario = ? FOR UPDATE");
        $stmtU->execute([$usuarioDestino]);
        $user = $stmtU->fetch(PDO::FETCH_ASSOC);
        if (!$user) throw new Exception("El usuario '$usuarioDestino' no existe.");

        $hasPrecioCompra = true;
        // Columna precio_compra asumida presente (evita consulta por petición)
        
        $webhookUrl = getenv('GS_WEBHOOK_URL') ?: "https://script.google.com/macros/s/AKfycbxLaIGGpcQN1oFoyo_PkUp9BZYU4tMGGh-Qaia_s7TtUMRR1R7kLbII8vWsLuah_xfj/exec";
        $webhooksPayloads = [];

        if ($tipoAsignacion === 'stock') {
            $idCuenta = $p['id_cuenta'] ?? 0;
            $orderId = "ASIG-" . strtoupper(uniqid());
            
            // Buscar cuenta libre
            $stmtInv = $pdo->prepare("SELECT * FROM inventario WHERE id = ? AND vendida = 'no' FOR UPDATE");
            $stmtInv->execute([$idCuenta]);
            $cuenta = $stmtInv->fetch(PDO::FETCH_ASSOC);
            
            if (!$cuenta) throw new Exception("La cuenta seleccionada ya no está disponible en stock.");
            
            $servicio = $cuenta['servicio_nombre'];
            $credenciales = $cuenta['cuenta'];
            $dias = $cuenta['dias_cuenta'];
            $fecha = date('Y-m-d H:i:s');
            $totalCobro = $montoUnitario;

            // Validar saldo si hay cobro
            if ($totalCobro > 0 && !$permitirNegativo && ((float)$user['saldo'] < $totalCobro)) {
                throw new Exception("Saldo insuficiente del cliente. Requiere $" . number_format($totalCobro, 0, ',', '.') . " y dispone de $" . number_format($user['saldo'], 0, ',', '.') . ".");
            }
            
            // Actualizar cuenta en inventario
            $notaInv = ($totalCobro > 0) ? "Asignación manual con cobro" : "Asignación manual/Regalo";
            if ($hasPrecioCompra) {
                $stmtUpdateInv = $pdo->prepare("UPDATE inventario SET vendida = 'Si', usuario_comprador = ?, fecha_venta = NOW(), order_id = ?, precio_compra = ?, notas = ? WHERE id = ?");
                $stmtUpdateInv->execute([$usuarioDestino, $orderId, $totalCobro, $notaInv, $idCuenta]);
            } else {
                $stmtUpdateInv = $pdo->prepare("UPDATE inventario SET vendida = 'Si', usuario_comprador = ?, fecha_venta = NOW(), order_id = ?, notas = ? WHERE id = ?");
                $stmtUpdateInv->execute([$usuarioDestino, $orderId, $notaInv, $idCuenta]);
            }
            
            // Restar stock
            $pdo->prepare("UPDATE servicios SET disponibles = disponibles - 1 WHERE nombre = ? AND disponibles > 0")->execute([$servicio]);
            
            // Ajustar saldo y registrar movimiento
            $nuevoSaldo = (float)$user['saldo'] - $totalCobro;
            if ($totalCobro > 0) {
                $pdo->prepare("UPDATE usuarios SET saldo = ? WHERE id = ?")->execute([$nuevoSaldo, $user['id']]);
                $motivo = "Asignación Manual: $servicio (1 cuenta - $dias días)";
                $stmtMov = $pdo->prepare("INSERT INTO movimientos (usuario, usuario_que_realiza, motivo, movimiento, saldo_nuevo, order_id) VALUES (?, ?, ?, ?, ?, ?)");
                $stmtMov->execute([$usuarioDestino, $adminUser, $motivo, -$totalCobro, $nuevoSaldo, $orderId]);
            } else {
                $motivo = "Asignación Manual (Gratis): $servicio (1 cuenta - $dias días)";
                $stmtMov = $pdo->prepare("INSERT INTO movimientos (usuario, usuario_que_realiza, motivo, movimiento, saldo_nuevo, order_id) VALUES (?, ?, ?, 0, ?, ?)");
                $stmtMov->execute([$usuarioDestino, $adminUser, $motivo, $user['saldo'], $orderId]);
            }

            $webhooksPayloads[] = [
                'accion' => 'nueva_compra',
                'cuenta' => $credenciales,
                'fecha' => $fecha,
                'dias' => $dias,
                'servicio' => $servicio
            ];

            $msgResultado = "Cuenta de $servicio asignada exitosamente" . ($totalCobro > 0 ? " (Cobrado: $" . number_format($totalCobro, 0, ',', '.') . ")" : " (Gratis)");
            
        } else {
            // ==========================================
            // NUEVAS CUENTAS MANUALES (POR LOTE O INDIVIDUAL)
            // ==========================================
            $servicio = trim($p['servicio'] ?? '');
            $credencialesRaw = trim($p['credenciales'] ?? '');
            $dias = (int)($p['dias'] ?? 30);
            $fecha = $p['fecha'] ?? date('Y-m-d');
            $fechaCompletaParaDB = $fecha . ' ' . date('H:i:s');
            
            if (empty($servicio)) throw new Exception("Por favor seleccione un servicio.");
            if (empty($credencialesRaw)) throw new Exception("Por favor ingrese las credenciales de la(s) cuenta(s).");

            // Obtener lista de cuentas (por array JSON o separando por líneas)
            $cuentas = [];
            if (!empty($p['lista_cuentas']) && is_array($p['lista_cuentas'])) {
                foreach ($p['lista_cuentas'] as $l) {
                    $l = trim((string)$l);
                    if ($l !== '') $cuentas[] = $l;
                }
            }

            if (empty($cuentas)) {
                $credencialesNormalizadas = str_replace(["\r\n", "\r", "\n"], "\n", $credencialesRaw);
                $lineas = preg_split('/[\r\n]+/', $credencialesNormalizadas);
                foreach ($lineas as $l) {
                    $l = trim($l);
                    if ($l === '') continue;
                    // Si se pegaron varias en una misma línea separadas por coma o punto y coma
                    if (preg_match('/@.*\s*[,;]\s*.*@/', $l)) {
                        $sub = preg_split('/[,;]+/', $l);
                        foreach ($sub as $s) {
                            $s = trim($s);
                            if ($s !== '') $cuentas[] = $s;
                        }
                    } else {
                        $cuentas[] = $l;
                    }
                }
            }

            if (empty($cuentas)) throw new Exception("No se detectaron credenciales válidas.");

            $numCuentas = count($cuentas);
            $totalCobro = $montoUnitario * $numCuentas;

            // Validar saldo si hay cobro
            if ($totalCobro > 0 && !$permitirNegativo && ((float)$user['saldo'] < $totalCobro)) {
                throw new Exception("Saldo insuficiente del cliente. Requiere $" . number_format($totalCobro, 0, ',', '.') . " ($numCuentas cuentas x $" . number_format($montoUnitario, 0, ',', '.') . ") y dispone de $" . number_format($user['saldo'], 0, ',', '.') . ".");
            }

            // Un solo Order ID para todo el lote para que se agrupen juntas en el panel del cliente
            $orderId = "ASIG-" . strtoupper(uniqid());

            // Insertar cada cuenta
            foreach ($cuentas as $creds) {
                $idNuevo = mt_rand(10000000, 99999999);
                $nota = ($montoUnitario > 0) ? "Asignación manual con cobro" : "Asignación manual/Regalo";
                
                if ($hasPrecioCompra) {
                    $stmtInsert = $pdo->prepare("INSERT INTO inventario (id, cuenta, fecha_inicio, dias_cuenta, servicio_nombre, vendida, usuario_comprador, fecha_venta, order_id, precio_compra, notas) VALUES (?, ?, ?, ?, ?, 'Si', ?, ?, ?, ?, ?)");
                    $stmtInsert->execute([$idNuevo, $creds, $fechaCompletaParaDB, $dias, $servicio, $usuarioDestino, $fechaCompletaParaDB, $orderId, $montoUnitario, $nota]);
                } else {
                    $stmtInsert = $pdo->prepare("INSERT INTO inventario (id, cuenta, fecha_inicio, dias_cuenta, servicio_nombre, vendida, usuario_comprador, fecha_venta, order_id, notas) VALUES (?, ?, ?, ?, ?, 'Si', ?, ?, ?, ?)");
                    $stmtInsert->execute([$idNuevo, $creds, $fechaCompletaParaDB, $dias, $servicio, $usuarioDestino, $fechaCompletaParaDB, $orderId, $nota]);
                }

                $webhooksPayloads[] = [
                    'accion' => 'nueva_compra',
                    'cuenta' => $creds,
                    'fecha' => $fechaCompletaParaDB,
                    'dias' => $dias,
                    'servicio' => $servicio
                ];
            }

            // Descontar saldo y registrar movimiento
            $nuevoSaldo = (float)$user['saldo'] - $totalCobro;
            if ($totalCobro > 0) {
                $pdo->prepare("UPDATE usuarios SET saldo = ? WHERE id = ?")->execute([$nuevoSaldo, $user['id']]);
                $motivo = "Asignación Manual: $servicio ($numCuentas " . ($numCuentas === 1 ? "cuenta" : "cuentas") . " - $dias días)";
                $stmtMov = $pdo->prepare("INSERT INTO movimientos (usuario, usuario_que_realiza, motivo, movimiento, saldo_nuevo, order_id) VALUES (?, ?, ?, ?, ?, ?)");
                $stmtMov->execute([$usuarioDestino, $adminUser, $motivo, -$totalCobro, $nuevoSaldo, $orderId]);
            } else {
                $motivo = "Asignación Manual (Gratis): $servicio ($numCuentas " . ($numCuentas === 1 ? "cuenta" : "cuentas") . " - $dias días)";
                $stmtMov = $pdo->prepare("INSERT INTO movimientos (usuario, usuario_que_realiza, motivo, movimiento, saldo_nuevo, order_id) VALUES (?, ?, ?, 0, ?, ?)");
                $stmtMov->execute([$usuarioDestino, $adminUser, $motivo, $user['saldo'], $orderId]);
            }

            $msgResultado = "Se asignaron exitosamente $numCuentas cuenta" . ($numCuentas === 1 ? "" : "s") . " de $servicio a $usuarioDestino" . ($totalCobro > 0 ? " (Cobro total: $" . number_format($totalCobro, 0, ',', '.') . ")" : " (Gratis)");
        }

        // Ejecutar webhook de sincronización
        foreach ($webhooksPayloads as $wp) {
            $ch = curl_init($webhookUrl);
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($wp)); 
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_TIMEOUT, 2);
            curl_exec($ch);
            curl_close($ch);
        }

        $pdo->commit();
        return [
            "success" => true,
            "msg" => $msgResultado,
            "total_cuentas" => count($webhooksPayloads),
            "total_cobrado" => $totalCobro,
            "nuevo_saldo" => $nuevoSaldo ?? $user['saldo']
        ];
        
    } catch (Exception $e) {
        $pdo->rollBack();
        throw new Exception($e->getMessage());
    }
}

function obtenerAnalisis() {
    global $pdo;
    $stmtDia = $pdo->query("SELECT DATE(fecha_venta) as fecha, COUNT(*) as cantidad FROM inventario WHERE vendida = 'Si' AND fecha_venta IS NOT NULL GROUP BY DATE(fecha_venta) ORDER BY fecha DESC LIMIT 7");
    $stmtMes = $pdo->query("SELECT DATE_FORMAT(fecha_venta, '%Y-%m') as mes, COUNT(*) as cantidad FROM inventario WHERE vendida = 'Si' AND fecha_venta IS NOT NULL GROUP BY mes ORDER BY mes DESC LIMIT 12");
    $stmtServ = $pdo->query("SELECT servicio_nombre, COUNT(*) as cantidad FROM inventario WHERE vendida = 'Si' GROUP BY servicio_nombre ORDER BY cantidad DESC");

    return [
        "success" => true,
        "ventas_dia" => $stmtDia->fetchAll(PDO::FETCH_ASSOC),
        "ventas_mes" => $stmtMes->fetchAll(PDO::FETCH_ASSOC),
        "ventas_servicio" => $stmtServ->fetchAll(PDO::FETCH_ASSOC)
    ];
}

function obtenerTabla($tabla, $rolQuienPide = 'Admin', $esBotServidor = false) {
    global $pdo;
    $tablasPermitidas = ['usuarios', 'servicios', 'tickets'];
    if(!is_string($tabla) || !in_array($tabla, $tablasPermitidas, true)) throw new Exception("Tabla no permitida");
    
    if ($tabla === 'usuarios' || $tabla === 'servicios') {
        $stmt = $pdo->query("SELECT * FROM $tabla WHERE papelera = 'no' ORDER BY id DESC");
    } else {
        $stmt = $pdo->query("SELECT * FROM $tabla ORDER BY id DESC");
    }
    
    $datos = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if ($tabla === 'usuarios') {
        if ($rolQuienPide === 'Admin' && $esBotServidor) {
            asegurarTokenModoClienteBot($datos, 'brall');
            $datos = sanitizarFilasUsuariosAdmin($datos, (string)$rolQuienPide, ['brall']);
        } else {
            $datos = sanitizarFilasUsuariosAdmin($datos, (string)$rolQuienPide);
        }
    }
    return ["success" => true, "datos" => $datos];
}

// 🔥 LÓGICA DE STOCK: Descuenta si eliminas definitivamente una cuenta que estaba libre
function eliminarRegistro($tabla, $id, $rolQuienPide = 'Admin') {
    global $pdo;
    $tablasPermitidas = ['usuarios', 'servicios', 'inventario'];
    if(!is_string($tabla) || !in_array($tabla, $tablasPermitidas, true)) throw new Exception("Operación no permitida");
    
    if ($tabla === 'usuarios' && $rolQuienPide === 'Trabajador') {
        $stmtRolT = $pdo->prepare("SELECT rol FROM usuarios WHERE id = ? LIMIT 1");
        $stmtRolT->execute([$id]);
        if (in_array((string)$stmtRolT->fetchColumn(), ['Admin', 'Trabajador'], true)) {
            throw new Exception("Acceso denegado: no puedes eliminar cuentas de Administrador o Trabajador.");
        }
    }
    if ($tabla === 'inventario') {
        $stmtCheck = $pdo->prepare("SELECT servicio_nombre, vendida, papelera FROM inventario WHERE id = ?");
        $stmtCheck->execute([$id]);
        $inv = $stmtCheck->fetch(PDO::FETCH_ASSOC);
        if ($inv && strtolower($inv['vendida']) === 'no' && strtolower($inv['papelera']) === 'no') {
            $pdo->prepare("UPDATE servicios SET disponibles = disponibles - 1 WHERE nombre = ? AND disponibles > 0")->execute([$inv['servicio_nombre']]);
        }
    }

    $stmt = $pdo->prepare("DELETE FROM $tabla WHERE id = ?");
    $stmt->execute([$id]);
    return ["success" => true, "msg" => "Registro eliminado exitosamente."];
}

function calcularTokensServicio($precio, $precioCompra, $rate, $multi) {
    $precioVenta  = (float)$precio;
    $precioCompra = (float)$precioCompra;
    $ganancia     = $precioVenta - $precioCompra;
    $precioTokens = (int)round($precioVenta * $multi);
    $tokensOtorg  = (int)round($precioVenta * ($rate / 100) * $multi);
    // Regla de seguridad: tokens < ganancia neta
    if ($precioCompra > 0 && $tokensOtorg >= $ganancia) {
        $tokensOtorg = max(0, (int)floor($ganancia * 0.9));
    }
    return [$precioTokens, $tokensOtorg];
}

function getTokenConfig() {
    global $pdo;
    $stmt = $pdo->query("SELECT llave, valor FROM configuracion WHERE llave IN ('token_rate','token_multiplicador','token_expiracion_meses')");
    $cfg = ['token_rate' => 2.5, 'token_multiplicador' => 100, 'token_expiracion_meses' => 6];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) { $cfg[$r['llave']] = (float)$r['valor']; }
    return $cfg;
}

function crearServicio($nombre, $descripcion, $tipo, $favorito, $precios_esp, $imagen, $precio, $precio_ant, $minimo_compra, $maximo_compra, $cuenta_completa, $oculto, $supercategoria = '', $boomacount_producto = '') {
    global $pdo;
    $cfg = getTokenConfig();
    [$precioTokens, $tokensOtorg] = calcularTokensServicio($precio, 0, $cfg['token_rate'], $cfg['token_multiplicador']);
    $supercategoriaLimpia = serializarListaSupercategorias($supercategoria);
    $boomProdLimpio = trim((string)$boomacount_producto);
    $params = [$nombre, $descripcion, $tipo, $favorito, $precios_esp, $imagen, $precio, $precio_ant, $minimo_compra, $maximo_compra, $cuenta_completa, $oculto, $precioTokens, $tokensOtorg, $supercategoriaLimpia, $boomProdLimpio];
    $sql = "INSERT INTO servicios (nombre, descripcion, tipo, favorito, precios_especiales, imagen, precio, precio_anterior, minimo_compra, maximo_compra, cuenta_completa, oculto, precio_tokens, tokens_otorgados, supercategoria, boomacount_producto) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
    try {
        $pdo->prepare($sql)->execute($params);
    } catch (PDOException $e) {
        if ($e->getCode() === '42S22' || strpos($e->getMessage(), 'Unknown column') !== false) {
            asegurarEsquemaSupercategorias($pdo);
            asegurarEsquemaBoomacount($pdo);
            $pdo->prepare($sql)->execute($params);
        } else {
            throw $e;
        }
    }
    if ($supercategoriaLimpia !== '') {
        sincronizarSupercategoriasDesdeServicio($pdo, $supercategoriaLimpia);
    }
    return ["success" => true, "msg" => "Servicio creado con éxito."];
}

function editarServicio($id, $nombre, $descripcion, $tipo, $favorito, $precios_esp, $imagen, $precio, $precio_ant, $minimo_compra, $maximo_compra, $cuenta_completa, $oculto, $supercategoria = '', $boomacount_producto = '') {
    global $pdo;
    // Leemos precio_compra del registro actual para validar el margen
    $cfg = getTokenConfig();
    [$precioTokens, $tokensOtorg] = calcularTokensServicio($precio, 0, $cfg['token_rate'], $cfg['token_multiplicador']);
    $supercategoriaLimpia = serializarListaSupercategorias($supercategoria);
    $boomProdLimpio = trim((string)$boomacount_producto);
    $params = [$nombre, $descripcion, $tipo, $favorito, $precios_esp, $imagen, $precio, $precio_ant, $minimo_compra, $maximo_compra, $cuenta_completa, $oculto, $precioTokens, $tokensOtorg, $supercategoriaLimpia, $boomProdLimpio, $id];
    $sql = "UPDATE servicios SET nombre = ?, descripcion = ?, tipo = ?, favorito = ?, precios_especiales = ?, imagen = ?, precio = ?, precio_anterior = ?, minimo_compra = ?, maximo_compra = ?, cuenta_completa = ?, oculto = ?, precio_tokens = ?, tokens_otorgados = ?, supercategoria = ?, boomacount_producto = ? WHERE id = ?";
    try {
        $pdo->prepare($sql)->execute($params);
    } catch (PDOException $e) {
        if ($e->getCode() === '42S22' || strpos($e->getMessage(), 'Unknown column') !== false) {
            asegurarEsquemaSupercategorias($pdo);
            asegurarEsquemaBoomacount($pdo);
            $pdo->prepare($sql)->execute($params);
        } else {
            throw $e;
        }
    }
    if ($supercategoriaLimpia !== '') {
        sincronizarSupercategoriasDesdeServicio($pdo, $supercategoriaLimpia);
    }
    return ["success" => true, "msg" => "Servicio actualizado correctamente."];
}

function crearUsuario($user, $pass, $rol, $saldo, $nombre, $apellido, $correo, $telefono, $permisos, $rolQuienPide, $telegram_id = null, $canal_notificacion = 'whatsapp') {
    global $pdo;
    
    if (empty($user) || empty($pass)) {
        throw new Exception("El usuario y la contraseña son obligatorios.");
    }

    if ($rolQuienPide === 'Trabajador') {
        $rol = 'Cliente';
        $saldo = 0;
        $permisos = '[]';
    }

    $claveHash = password_hash($pass, PASSWORD_DEFAULT);
    $canalValido = in_array(strtolower($canal_notificacion), ['whatsapp', 'telegram', 'ambos']) ? strtolower($canal_notificacion) : 'whatsapp';
    $tgLimpio = !empty($telegram_id) ? trim($telegram_id) : null;

    $stmt = $pdo->prepare("INSERT INTO usuarios (usuario, clave, rol, saldo, nombre, apellido, correo, telefono, permisos, telegram_id, canal_notificacion) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
    $stmt->execute([
        $user, 
        $claveHash, 
        $rol ?: 'Cliente', 
        $saldo ?: 0, 
        $nombre, 
        $apellido, 
        $correo, 
        $telefono, 
        $permisos,
        $tgLimpio,
        $canalValido
    ]);
    @unlink(sys_get_temp_dir() . '/dw_bot_admins_tg_cache.json');
    @unlink(sys_get_temp_dir() . '/dw_bot_admins_tg_cache.meta');
    return ["success" => true, "msg" => "Usuario creado exitosamente."];
}

function editarUsuario($id, $pass, $rol, $saldo, $nombre, $apellido, $correo, $telefono, $permisos, $rolQuienPide, $telegram_id = null, $canal_notificacion = 'whatsapp') {
    global $pdo;
    
    $stmtUser = $pdo->prepare("SELECT rol, saldo, permisos, telegram_id, canal_notificacion FROM usuarios WHERE id = ?");
    $stmtUser->execute([$id]);
    $datosOriginales = $stmtUser->fetch(PDO::FETCH_ASSOC);
    if (!$datosOriginales) throw new Exception("Usuario no encontrado.");

    if ($saldo === null || $saldo === '') {
        $saldo = $datosOriginales['saldo'];
    }

    if ($rolQuienPide === 'Trabajador') {
        if (in_array((string)($datosOriginales['rol'] ?? ''), ['Admin', 'Trabajador'], true)) {
            throw new Exception("Acceso denegado: no puedes modificar cuentas de Administrador o Trabajador.");
        }
        $rol = $datosOriginales['rol'];
        $saldo = $datosOriginales['saldo'];
        $permisos = $datosOriginales['permisos'];
    }

    $canalValido = in_array(strtolower($canal_notificacion), ['whatsapp', 'telegram', 'ambos']) ? strtolower($canal_notificacion) : ($datosOriginales['canal_notificacion'] ?? 'whatsapp');
    $tgLimpio = ($telegram_id !== null) ? (empty(trim($telegram_id)) ? null : trim($telegram_id)) : ($datosOriginales['telegram_id'] ?? null);

    if (!empty($pass)) {
        $claveHash = password_hash($pass, PASSWORD_DEFAULT);
        $stmt = $pdo->prepare("UPDATE usuarios SET clave = ?, rol = ?, saldo = ?, nombre = ?, apellido = ?, correo = ?, telefono = ?, permisos = ?, telegram_id = ?, canal_notificacion = ? WHERE id = ?");
        $stmt->execute([$claveHash, $rol, $saldo, $nombre, $apellido, $correo, $telefono, $permisos, $tgLimpio, $canalValido, $id]);
    } else {
        $stmt = $pdo->prepare("UPDATE usuarios SET rol = ?, saldo = ?, nombre = ?, apellido = ?, correo = ?, telefono = ?, permisos = ?, telegram_id = ?, canal_notificacion = ? WHERE id = ?");
        $stmt->execute([$rol, $saldo, $nombre, $apellido, $correo, $telefono, $permisos, $tgLimpio, $canalValido, $id]);
    }
    
    @unlink(sys_get_temp_dir() . '/dw_bot_admins_tg_cache.json');
    @unlink(sys_get_temp_dir() . '/dw_bot_admins_tg_cache.meta');
    return ["success" => true, "msg" => "Usuario actualizado correctamente."];
}

function obtenerTasaUsdCopAdmin($pdo) {
    $tasa = 4200.0;
    try {
        $stmt = $pdo->prepare("SELECT valor FROM configuracion WHERE llave = 'tasa_usd_cop' LIMIT 1");
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row && (float)$row['valor'] > 0) $tasa = (float)$row['valor'];
    } catch (Throwable $e) {}
    return $tasa;
}

function recargarSaldoUsuario($id, $monto, $operacion, $adminUser, $comentario = '', $orderId = null, $moneda = 'COP') {
    global $pdo;

    $moneda = strtoupper((string)$moneda) === 'USD' ? 'USD' : 'COP';

    if ($monto <= 0) throw new Exception("El monto debe ser mayor a cero.");

    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare("SELECT usuario, saldo, saldo_usd FROM usuarios WHERE id = ? FOR UPDATE");
        $stmt->execute([$id]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$user) throw new Exception("Usuario no encontrado.");

        $saldoActual = (float)($moneda === 'USD' ? ($user['saldo_usd'] ?? 0) : $user['saldo']);
        $montoNum = (float)$monto;
        
        $textoComentario = trim($comentario);
        
        if ($operacion === 'sumar') {
            $nuevoSaldo = $saldoActual + $montoNum;
            $motivo = !empty($textoComentario) ? $textoComentario : "Recarga de saldo";
            $movimiento = $montoNum;
        } else if ($operacion === 'restar') {
            $nuevoSaldo = $saldoActual - $montoNum;
            $motivo = !empty($textoComentario) ? $textoComentario : "Descuento de saldo";
            $movimiento = -$montoNum;
        } else {
            throw new Exception("Operaci�n no v�lida.");
        }

        if ($moneda === 'USD') {
            $nuevoSaldo = round($nuevoSaldo, 2);
            $stmtUpdate = $pdo->prepare("UPDATE usuarios SET saldo_usd = ? WHERE id = ?");
            $stmtUpdate->execute([$nuevoSaldo, $id]);

            $stmtMov = $pdo->prepare("INSERT INTO movimientos (usuario, usuario_que_realiza, motivo, movimiento, moneda, saldo_nuevo, order_id) VALUES (?, ?, ?, ?, 'USD', ?, ?)");
            $stmtMov->execute([$user['usuario'], $adminUser, $motivo, $movimiento, $nuevoSaldo, $orderId]);
        } else {
            $stmtUpdate = $pdo->prepare("UPDATE usuarios SET saldo = ? WHERE id = ?");
            $stmtUpdate->execute([$nuevoSaldo, $id]);

            $stmtMov = $pdo->prepare("INSERT INTO movimientos (usuario, usuario_que_realiza, motivo, movimiento, saldo_nuevo, order_id) VALUES (?, ?, ?, ?, ?, ?)");
            $stmtMov->execute([$user['usuario'], $adminUser, $motivo, $movimiento, $nuevoSaldo, $orderId]);
        }

        $pdo->commit();

        return [
            "success" => true,
            "msg" => "Transaccin aplicada correctamente.",
            "nuevo_saldo" => $nuevoSaldo,
            "moneda" => $moneda
        ];

    } catch (Exception $e) {
        $pdo->rollBack();
        throw new Exception("Error en la transaccin: " . $e->getMessage());
    }
}

function responderTicket($id, $respuesta, $imagenUrl = null) {
    global $pdo;
    $stmt = $pdo->prepare("SELECT id, usuario, contexto FROM tickets WHERE id = ? AND estado = 'Abierto'");
    $stmt->execute([$id]);
    $ticket = $stmt->fetch();
    if(!$ticket) throw new Exception("El ticket no existe o ya ha sido cerrado.");

    // Actualizamos agregando la nueva columna
    $update = $pdo->prepare("UPDATE tickets SET respuesta = ?, imagen_adjunta = ?, estado = 'Cerrado' WHERE id = ?");
    $update->execute([$respuesta, $imagenUrl, $id]);

    // OBTENER TELÉFONO / TELEGRAM Y DISPARAR WEBHOOK (Notificar al cliente)
    try {
        $stmtUser = $pdo->prepare("SELECT telefono, Consentimiento, telegram_id, canal_notificacion FROM usuarios WHERE usuario = ?");
        $stmtUser->execute([$ticket['usuario']]);
        $row = $stmtUser->fetch(PDO::FETCH_ASSOC);
        
        if ($row) {
            $consent = strtolower(trim($row['Consentimiento'] ?? 'No'));
            $tel = $row['telefono'] ?? '';
            $tgId = $row['telegram_id'] ?? '';
            $canal = strtolower(trim($row['canal_notificacion'] ?? 'whatsapp'));

            // Master Switch Global
            try {
                $stmtCfg = $pdo->query("SELECT valor FROM configuracion WHERE llave = 'canales_notificacion_activos' LIMIT 1");
                $globalCanal = strtolower(trim($stmtCfg->fetchColumn() ?: 'ambos'));
                if ($globalCanal === 'whatsapp') $canal = 'whatsapp';
                else if ($globalCanal === 'telegram') $canal = 'telegram';
            } catch (Exception $e) {}

            if (in_array($consent, ['si', 'sí']) && (!empty($tel) || !empty($tgId))) {
                $botUrl = 'https://wsp-x3j7.onrender.com/webhook/ticket';
                $payload = json_encode([
                    'bot_token' => 'KEY_SECRETA_JEICO_999',
                    'usuario' => $ticket['usuario'] ?? 'Cliente',
                    'telefono_cliente' => $tel,
                    'telegram_id' => $tgId,
                    'canal' => $canal,
                    'contexto_ticket' => $ticket['contexto'],
                    'respuesta_admin' => $respuesta
                ]);
                $ch = curl_init($botUrl);
                curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
                curl_setopt($ch, CURLOPT_HTTPHEADER, array('Content-Type:application/json'));
                curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                curl_setopt($ch, CURLOPT_TIMEOUT_MS, 1500); // 1.5s max
                curl_exec($ch);
                curl_close($ch);
            }
        }
    } catch(Exception $e) {}

    return ["success" => true, "msg" => "Respuesta enviada. El ticket ha sido cerrado."];
}

// 🔥 L�GICA DE STOCK: Descuenta a todas de golpe si estaban libres
function moverAPapeleraMasivo($tabla, $ids, $rolActual = 'Admin', $permisosActuales = []) {
    global $pdo;
    $permitidas = ['inventario', 'usuarios', 'servicios', 'movimientos'];
    if(!is_string($tabla) || !in_array($tabla, $permitidas, true)) throw new Exception("Tabla no permitida.");
    validarPermisoTablaTrabajador($tabla, (string)$rolActual, is_array($permisosActuales) ? $permisosActuales : [], 'escribir');
    if(!is_array($ids)) throw new Exception("No hay registros seleccionados.");
    $ids = array_values(array_filter(array_map('strval', $ids), function($v) { return $v !== ''; }));
    if(count($ids) === 0) throw new Exception("No hay registros seleccionados.");
    
    $placeholders = implode(',', array_fill(0, count($ids), '?'));

    if ($tabla === 'usuarios' && $rolActual === 'Trabajador') {
        $stmtChkAdm = $pdo->prepare("SELECT COUNT(*) FROM usuarios WHERE rol IN ('Admin', 'Trabajador') AND id IN ($placeholders)");
        $stmtChkAdm->execute($ids);
        if ((int)$stmtChkAdm->fetchColumn() > 0) {
            throw new Exception("Acceso denegado: la selección incluye cuentas de Administrador o Trabajador.");
        }
    }

    if ($tabla === 'inventario') {
        $stmtCheck = $pdo->prepare("SELECT servicio_nombre FROM inventario WHERE LOWER(vendida) = 'no' AND (papelera = 'no' OR papelera = '' OR papelera IS NULL) AND id IN ($placeholders)");
        $stmtCheck->execute($ids);
        $cuentasParaDescontar = $stmtCheck->fetchAll(PDO::FETCH_COLUMN);

        foreach ($cuentasParaDescontar as $srv) {
            $pdo->prepare("UPDATE servicios SET disponibles = disponibles - 1 WHERE nombre = ? AND disponibles > 0")->execute([$srv]);
        }
    }

    $stmt = $pdo->prepare("UPDATE $tabla SET papelera = 'Si' WHERE id IN ($placeholders)");
    $stmt->execute($ids);
    
    return ["success" => true, "msg" => count($ids) . " registros movidos a la papelera."];
}

// ============================================================
// 🧠 MOTOR DE RANKING DEL MES (B�SQUEDA DE TEXTO Y SUMA MULTIFORMATO)
// ============================================================
function actualizarRankingDiario() {
    global $pdo;
    $pdo->beginTransaction();
    try {
        // 1. Vaciamos la tabla vieja (Respeta transacciones)
        $pdo->exec("DELETE FROM ranking");

        // 2. Cruzamos usuarios con inventario rastreando las fechas en los 4 formatos posibles
        $sqlActualizar = "
            INSERT INTO ranking (usuarios, conteo, saldos)
            SELECT 
                u.usuario, 
                COUNT(i.id) as conteo, 
                COALESCE(SUM(CAST(NULLIF(TRIM(i.precio_compra), '') AS DECIMAL(10,2))), 0) as saldos
            FROM usuarios u 
            LEFT JOIN inventario i 
                ON TRIM(u.usuario) = TRIM(i.usuario_comprador) 
                AND LOWER(TRIM(i.vendida)) IN ('si', 'garantia', 'reemplazada', 'vencida')
                AND (i.papelera = 'no' OR i.papelera = '' OR i.papelera IS NULL)
                AND (
                    /* Formato: 2026-04-04 */
                    i.fecha_venta LIKE CONCAT(YEAR(CURRENT_DATE()), '-', LPAD(MONTH(CURRENT_DATE()), 2, '0'), '-%') 
                    OR 
                    /* Formato: 2026-4-04 */
                    i.fecha_venta LIKE CONCAT(YEAR(CURRENT_DATE()), '-', MONTH(CURRENT_DATE()), '-%')
                    OR 
                    /* Formato: 04/04/2026 */
                    i.fecha_venta LIKE CONCAT('%/', LPAD(MONTH(CURRENT_DATE()), 2, '0'), '/', YEAR(CURRENT_DATE()), '%')
                    OR 
                    /* Formato: 4/4/2026 */
                    i.fecha_venta LIKE CONCAT('%/', MONTH(CURRENT_DATE()), '/', YEAR(CURRENT_DATE()), '%')
                )
            WHERE u.rol = 'Cliente' AND (LOWER(u.papelera) = 'no' OR u.papelera IS NULL OR u.papelera = '')
            GROUP BY u.usuario 
            ORDER BY saldos DESC
        ";
        $pdo->exec($sqlActualizar);
        
        $pdo->commit();
        return ['success' => true, 'msg' => 'Ranking del MES actualizado. �Todos los formatos de fecha procesados!'];
    } catch (Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return ['success' => false, 'msg' => 'Error calculando ranking: ' . $e->getMessage()];
    }
}

// ============================================================
// 🪙 FUNCIONES DEL SISTEMA DE TOKENS
// ============================================================
function ajustarTokensUsuario($usuario, $cantidad, $operacion, $motivo, $adminUser, $orderId = null) {
    global $pdo;
    $pdo->beginTransaction();
    try {
        $stmtU = $pdo->prepare("SELECT id, token_saldo FROM usuarios WHERE usuario = ? FOR UPDATE");
        $stmtU->execute([$usuario]);
        $user = $stmtU->fetch(PDO::FETCH_ASSOC);
        if (!$user) throw new Exception("Usuario '$usuario' no encontrado.");

        $saldoActual = (int)$user['token_saldo'];

        if ($operacion === 'sumar') {
            $nuevoSaldo   = $saldoActual + $cantidad;
            $cantidadReg  = $cantidad;
            $tipo         = 'bono';
            $msgOp        = "Bono de $cantidad tokens otorgado";
            // Fecha expiraci�n: leer config
            $cfg = getTokenConfig();
            $fechaExp = date('Y-m-d H:i:s', strtotime('+' . (int)$cfg['token_expiracion_meses'] . ' months'));
        } else if ($operacion === 'restar') {
            if ($saldoActual < $cantidad) throw new Exception("El usuario solo tiene $saldoActual tokens activos.");
            $nuevoSaldo   = $saldoActual - $cantidad;
            $cantidadReg  = -$cantidad;
            $tipo         = 'ajuste';
            $fechaExp     = null;
            $msgOp        = "Se restaron $cantidad tokens";
        } else {
            throw new Exception('Operaci�n inv�lida. Usa sumar o restar.');
        }

        $pdo->prepare("UPDATE usuarios SET token_saldo = ? WHERE id = ?")->execute([$nuevoSaldo, $user['id']]);

        $motivoFinal = !empty($motivo) ? $motivo : $msgOp;
        $pdo->prepare("INSERT INTO tokens (usuario, cantidad, tipo, motivo, fecha_expiracion, order_id) VALUES (?, ?, ?, ?, ?, ?)")
            ->execute([$usuario, $cantidadReg, $tipo, "[Admin: $adminUser] $motivoFinal", $fechaExp ?? null, $orderId]);

        $pdo->commit();
        return ['success' => true, 'msg' => "$msgOp. Saldo actual: $nuevoSaldo tokens.", 'nuevo_saldo_tokens' => $nuevoSaldo];
    } catch (Exception $e) {
        $pdo->rollBack();
        throw new Exception($e->getMessage());
    }
}

/**
 * Gestión de Llave API para revendedores desde el panel Admin
 */
function gestionarApiUsuario($idUsuario, $subAccion = 'generar', $estadoActivo = 1, $rolQuienPide = 'Admin') {
    global $pdo;
    $idUsuario = (int)$idUsuario;
    if ($idUsuario <= 0) {
        throw new Exception("ID de usuario inválido.");
    }

    $stmtTarget = $pdo->prepare("SELECT id, usuario, rol FROM usuarios WHERE id = ? AND (papelera = 'no' OR papelera = '' OR papelera IS NULL) LIMIT 1");
    $stmtTarget->execute([$idUsuario]);
    $targetUser = $stmtTarget->fetch(PDO::FETCH_ASSOC);
    if (!$targetUser) {
        throw new Exception("Usuario no encontrado.");
    }
    if ($rolQuienPide === 'Trabajador' && ($targetUser['rol'] ?? '') === 'Admin') {
        throw new Exception("No tienes permisos para gestionar la API de un Administrador.");
    }

    $subAccion = strtolower(trim((string)$subAccion));

    $ejecutarCambio = function() use ($pdo, $idUsuario, $subAccion, $estadoActivo) {
        if ($subAccion === 'generar') {
            $nuevaKey = 'jk_live_' . bin2hex(random_bytes(24));
            $stmt = $pdo->prepare("UPDATE usuarios SET api_key = ?, api_activa = 1 WHERE id = ?");
            $stmt->execute([$nuevaKey, $idUsuario]);
            return [
                'success' => true,
                'msg' => 'Llave API generada y activada.',
                'api_key' => $nuevaKey,
                'api_activa' => 1
            ];
        } elseif ($subAccion === 'toggle') {
            $nuevoEstado = !empty($estadoActivo) ? 1 : 0;
            $stmt = $pdo->prepare("UPDATE usuarios SET api_activa = ? WHERE id = ?");
            $stmt->execute([$nuevoEstado, $idUsuario]);
            return [
                'success' => true,
                'msg' => $nuevoEstado ? 'API activada.' : 'API pausada.',
                'api_activa' => $nuevoEstado
            ];
        } elseif ($subAccion === 'revocar') {
            $stmt = $pdo->prepare("UPDATE usuarios SET api_key = NULL, api_activa = 0 WHERE id = ?");
            $stmt->execute([$idUsuario]);
            return [
                'success' => true,
                'msg' => 'Llave API revocada y eliminada.',
                'api_key' => '',
                'api_activa' => 0
            ];
        } else {
            throw new Exception("Sub-acción de API no válida.");
        }
    };

    try {
        return $ejecutarCambio();
    } catch (PDOException $e) {
        // Auto-migración única si las columnas aún no existen en BD de producción
        if (strpos($e->getMessage(), 'Unknown column') !== false || $e->getCode() === '42S22') {
            try { $pdo->exec("ALTER TABLE usuarios ADD COLUMN api_key VARCHAR(80) DEFAULT NULL"); } catch (Throwable $ignore) {}
            try { $pdo->exec("ALTER TABLE usuarios ADD COLUMN api_activa TINYINT(1) NOT NULL DEFAULT 0"); } catch (Throwable $ignore) {}
            try { $pdo->exec("ALTER TABLE usuarios ADD INDEX idx_usuarios_api_key (api_key)"); } catch (Throwable $ignore) {}
            return $ejecutarCambio();
        }
        throw $e;
    }
}
?>

