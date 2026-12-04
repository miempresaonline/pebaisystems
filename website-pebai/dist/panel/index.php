<?php
/*
 * PEBAI · Panel privado del embudo (panel.pebaisystems.es).
 * Resumen por origen, solicitudes y citas. Acceso con cuenta por persona y rol (api/_usuarios_lib.php, desde el 17/11/2026);
 * mientras no exista la cuenta admin, con la contraseña compartida de antes (hash en private/config.php).
 *
 * Sirve igual como raíz del subdominio (carpeta public_html/panel como document root)
 * que en https://pebaisystems.es/panel/ mientras el subdominio no exista: BASE lo decide.
 * Secciones: Embudo (assets/panel.js, datos en ?data=1), Captación y Agentes (assets/agentes.js, datos en ?agentes=1),
 * Empresa › Caja (assets/caja.js, datos en ?caja=1).
 * Este archivo autentica, sirve los datos y aplica las acciones (POST action=…).
 */
require dirname(__DIR__) . '/api/_pebai_lib.php';
require dirname(__DIR__) . '/api/_agentes_lib.php';
require dirname(__DIR__) . '/api/_caja_lib.php';
require dirname(__DIR__) . '/api/_usuarios_lib.php';

header('X-Robots-Tag: noindex, nofollow');
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header('Cache-Control: no-store');

const PANEL_HOST = 'panel.pebaisystems.es';
$host = strtolower($_SERVER['HTTP_HOST'] ?? '');
define('BASE', $host === PANEL_HOST ? '/' : '/panel/');
// Solo para probar en el ordenador (php -S): las cookies sin «secure», que en http no se guardarían
define('PANEL_LOCAL', (bool)preg_match('/^(localhost|127\.0\.0\.1|\[::1\])(:\d+)?$/', $host));
// Dirección del panel para los enlaces que salen por correo: fija en producción (nunca la que diga la petición)
define('PANEL_URL', PANEL_LOCAL ? 'http://' . $host . BASE : 'https://' . PANEL_HOST . '/');

// El panel vive en panel.pebaisystems.es (activo desde el 14/10/2026): la ruta antigua /panel/ redirige allí.
if (BASE !== '/' && $_SERVER['REQUEST_METHOD'] === 'GET' && in_array($host, ['pebaisystems.es', 'www.pebaisystems.es'], true)) {
    header('Location: https://' . PANEL_HOST . '/' . (($_SERVER['QUERY_STRING'] ?? '') !== '' ? '?' . $_SERVER['QUERY_STRING'] : ''), true, 302);
    exit;
}

session_name('pebai_panel');
session_set_cookie_params(['lifetime' => 0, 'path' => BASE, 'secure' => !PANEL_LOCAL, 'httponly' => true, 'samesite' => 'Strict']);
session_start();

const ESTADOS = ['nuevo', 'contactado', 'cita', 'sesion', 'no_asistio', 'cliente', 'descartado'];

function csrf(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(16));
    }
    return $_SESSION['csrf'];
}

function json_out(array $data, int $code = 200): void
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

$error = '';
$aviso = '';
$dbError = '';
try {
    $db = pebai_db();
} catch (Throwable $e) {
    $db = null;
    $dbError = 'No se puede abrir la base de datos: ' . $e->getMessage();
}

/* ------------------------------------------------------------ Recordarme --- */
/* Daniel, 01/11: «nunca se me guarda el inicio de sesión». La sesión de PHP se pierde al cerrar el navegador y el servidor la borra
   a los ~24 min sin uso; por eso, al entrar se guarda también una llave aleatoria en una cookie de 60 días (solo su huella sha256 en la
   base de datos, con su csrf para que las pestañas abiertas sigan valiendo). Si la sesión se ha perdido y llega esa llave, se entra solo.
   Cada uso alarga los 60 días; «Salir» la borra.
   17/11 (cuentas por usuario): cada llave sabe de quién es y con qué contraseña se creó. Si la cuenta cambia de contraseña o se
   desactiva, la llave deja de valer; las llaves antiguas sin usuario (de la contraseña compartida) caen en cuanto existe la cuenta admin. */
const PEBAI_RECUERDA = 'pebai_recuerda';
const PEBAI_RECUERDA_DIAS = 60;
function pebai_recuerda_db(?PDO $db): ?PDO
{
    if (!$db) {
        return null;
    }
    pebai_recuerdo_tabla($db);
    return $db;
}
function pebai_recuerda_cookie(string $valor, int $hasta): void
{
    setcookie(PEBAI_RECUERDA, $valor, ['expires' => $hasta, 'path' => BASE, 'secure' => !PANEL_LOCAL, 'httponly' => true, 'samesite' => 'Lax']);
}
function pebai_recuerda_poner(?PDO $db): void
{
    if (!($db = pebai_recuerda_db($db))) {
        return;
    }
    $t = bin2hex(random_bytes(32));
    $hasta = time() + PEBAI_RECUERDA_DIAS * 86400;
    $db->prepare('DELETE FROM sesiones_recuerdo WHERE caduca < ?')->execute([time()]);
    $db->prepare('INSERT INTO sesiones_recuerdo (hash, csrf, creada, caduca, ua, usada, usuario, clave) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
       ->execute([hash('sha256', $t), csrf(), date('Y-m-d H:i:s'), $hasta, mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 200), date('Y-m-d H:i:s'),
                  (string)($_SESSION['usuario'] ?? ''), (string)($_SESSION['clave'] ?? '')]);
    pebai_recuerda_cookie($t, $hasta);
}
function pebai_recuerda_entrar(?PDO $db): bool
{
    $t = (string)($_COOKIE[PEBAI_RECUERDA] ?? '');
    if (!preg_match('/^[0-9a-f]{64}$/', $t) || !($db = pebai_recuerda_db($db))) {
        return false;
    }
    $q = $db->prepare('SELECT csrf, caduca, usuario, clave FROM sesiones_recuerdo WHERE hash = ? AND caduca > ?');
    $q->execute([hash('sha256', $t), time()]);
    $r = $q->fetch(PDO::FETCH_ASSOC);
    $q->closeCursor();
    // ¿De quién es la llave y sigue valiendo?
    $u = null;
    if ($r && $r['usuario'] === '') {
        $u = pebai_hay_admin() ? null : ['usuario' => '', 'nombre' => 'Equipo', 'rol' => 'admin', 'hash' => ''];
    } elseif ($r) {
        $c = pebai_usuario($r['usuario']);
        $u = $c && (int)$c['activo'] && $c['hash'] !== '' && hash_equals(pebai_usuario_huella($c['hash']), (string)$r['clave']) ? $c : null;
    }
    if (!$u) {
        if ($r) {
            $db->prepare('DELETE FROM sesiones_recuerdo WHERE hash = ?')->execute([hash('sha256', $t)]);
        }
        pebai_recuerda_cookie('', time() - 3600);   // llave caducada, borrada o de una contraseña que ya no vale: fuera
        return false;
    }
    session_regenerate_id(true);
    pebai_sesion_poner($u);
    $_SESSION['csrf'] = $r['csrf'];   // el mismo csrf de antes: las pestañas abiertas siguen funcionando
    $hasta = time() + PEBAI_RECUERDA_DIAS * 86400;
    $db->prepare('UPDATE sesiones_recuerdo SET caduca = ?, usada = ? WHERE hash = ?')->execute([$hasta, date('Y-m-d H:i:s'), hash('sha256', $t)]);
    pebai_recuerda_cookie($t, $hasta);
    return true;
}
function pebai_recuerda_quitar(?PDO $db): void
{
    $t = (string)($_COOKIE[PEBAI_RECUERDA] ?? '');
    if ($t !== '' && ($db = pebai_recuerda_db($db))) {
        $db->prepare('DELETE FROM sesiones_recuerdo WHERE hash = ?')->execute([hash('sha256', $t)]);
    }
    pebai_recuerda_cookie('', time() - 3600);
}

/* ------------------------------------------------------------ Entrar, «He olvidado mi contraseña» y contraseña nueva --- */
/* 17/11/2026: se entra con «usuario o correo» + contraseña (api/_usuarios_lib.php). Mientras no exista la cuenta admin, la
   contraseña compartida antigua sigue valiendo (sin usuario); la «clave rápida» del atajo de teclado ya no existe. */
$accion = (string)($_POST['action'] ?? '');
$vistaCuenta = '';   // '' = entrar · olvido · olvido_enviado · restablecer · restablecer_mal
$token = '';
$csrfEntrada = in_array($accion, ['login', 'olvido', 'restablecer'], true) && hash_equals(csrf(), (string)($_POST['csrf'] ?? ''));
$caducada = 'La página llevaba mucho rato abierta. Vuelve a intentarlo.';
try {
    if ($accion === 'login') {
        $login = pebai_usuario_normaliza((string)($_POST['usuario'] ?? ''));
        if (!$db) {
            $error = $dbError;
        } elseif (!$csrfEntrada) {
            $error = $caducada;
        } elseif (pebai_intentos_bloqueado('login', $login)) {
            $error = 'Demasiados intentos. Espera 15 minutos.';
        } elseif ($u = pebai_login($login, (string)($_POST['password'] ?? ''))) {
            session_regenerate_id(true);
            pebai_sesion_poner($u);
            $_SESSION['csrf'] = bin2hex(random_bytes(16));
            pebai_recuerda_poner($db);
            $next = (string)($_POST['next'] ?? '');
            header('Location: ' . BASE . ($next !== '' && $next[0] === '?' && strlen($next) < 200 ? $next : ''));
            exit;
        } else {
            $error = pebai_hay_admin() || $login !== '' ? 'Usuario o contraseña incorrectos.' : 'Contraseña incorrecta.';
            pebai_intento_fallido('login', $login);
        }
    } elseif ($accion === 'olvido') {
        // Respuesta siempre igual, exista o no la cuenta: así no se puede saber quién tiene cuenta
        $vistaCuenta = 'olvido_enviado';
        if (!$csrfEntrada) {
            $vistaCuenta = 'olvido';
            $error = $caducada;
        } elseif ($db && !pebai_intentos_bloqueado('olvido', '', 5)) {
            $login = pebai_usuario_normaliza((string)($_POST['usuario'] ?? ''));
            pebai_intento_fallido('olvido', $login);   // cada petición cuenta: 5 por dispositivo cada 15 min
            if ($login !== '') {
                pebai_reset_pedir($login, PANEL_URL);
            }
        }
    } elseif ($accion === 'restablecer') {
        $token = (string)($_POST['token'] ?? '');
        if (!$csrfEntrada) {
            $error = $caducada;
        } elseif (!$db || pebai_intentos_bloqueado('restablecer')) {
            $error = 'Demasiados intentos. Espera 15 minutos.';
        } elseif (($e = pebai_reset_usar($token, (string)($_POST['nueva'] ?? ''), (string)($_POST['repite'] ?? ''))) === '') {
            pebai_sesion_quitar();
            header('Location: ' . BASE . '?clave_nueva=1');
            exit;
        } else {
            $error = $e;
            if (!pebai_reset_buscar($token)) {
                pebai_intento_fallido('restablecer');
            }
        }
        $vistaCuenta = $db && pebai_reset_buscar($token) ? 'restablecer' : 'restablecer_mal';
    }
    if ($accion === '' && $_SERVER['REQUEST_METHOD'] === 'GET') {
        if (isset($_GET['restablecer'])) {
            $token = (string)$_GET['restablecer'];
            $vistaCuenta = $db && pebai_reset_buscar($token) ? 'restablecer' : 'restablecer_mal';
        } elseif (isset($_GET['olvido'])) {
            $vistaCuenta = 'olvido';
        } elseif (isset($_GET['clave_nueva'])) {
            $aviso = 'Contraseña cambiada. Ya puedes entrar con la nueva.';
        }
    }
} catch (Throwable $e) {
    pebai_log('PANEL entrar: ' . $e->getMessage());
    $error = 'No se ha podido comprobar ahora. Vuelve a intentarlo en un momento.';
}

if (isset($_GET['salir'])) {
    pebai_recuerda_quitar($db);   // la llave de este dispositivo, nada más
    $_SESSION = [];
    session_destroy();
    header('Location: ' . BASE);
    exit;
}

// ¿Hay sesión y sigue valiendo? (cuenta activa, misma contraseña; la compartida antigua solo mientras no haya admin)
$auth = false;
if (!empty($_SESSION['auth'])) {
    try {
        $auth = !$db || pebai_sesion_valida();
    } catch (Throwable $e) {
        pebai_log('PANEL sesión: ' . $e->getMessage());
    }
    if (!$auth) {
        pebai_sesion_quitar();
    }
}
if (!$auth) {
    try {
        $auth = pebai_recuerda_entrar($db);
    } catch (Throwable $e) {
        pebai_log('PANEL recordar: ' . $e->getMessage());
    }
}
// Las lecturas de datos (GET con parámetro, no la página) sueltan la sesión al momento: así varias peticiones a la vez no hacen
// cola esperando el bloqueo de la sesión. El csrf ya existe desde que se cargó la página.
if ($auth && $_SERVER['REQUEST_METHOD'] === 'GET' && $_GET && !isset($_GET['salir']) && !isset($_GET['tab']) && !empty($_SESSION['csrf'])) {
    session_write_close();
}
// ¿Sigue valiendo la sesión? (la llave de 60 días la recupera si el servidor la ha tirado). Lo pide pbCaduca() antes de recargar.
if (isset($_GET['ping'])) {
    json_out(['ok' => $auth]);
}
if (!$auth && (isset($_GET['data']) || isset($_GET['caja']) || isset($_GET['oficina']) || isset($_GET['oficina_resumen']) || isset($_GET['oficina_explica']) || isset($_GET['oficina_parte']) || isset($_GET['qr']) || isset($_GET['mapa']) || isset($_GET['redes']) || isset($_GET['web']) || isset($_GET['gasto']) || isset($_GET['gestoria']) || isset($_GET['creditos']) || isset($_GET['growth']) || isset($_GET['plan']) || isset($_GET['demo_encargo']) || isset($_GET['buscar']) || isset($_GET['push_clave']) || isset($_GET['avisos_ultimos']) || ($accion !== '' && !in_array($accion, ['login', 'olvido', 'restablecer'], true)))) {
    json_out(['ok' => false, 'error' => 'Sesión caducada. Recarga la página.'], 401);
}

/* ------------------------------------------------------------ Permisos por rol --- */
/* admin (Daniel) lo hace todo. socio (Adrián): lo comercial con sus acciones; Agentes y Caja solo para ver; en Gestoría solo los
   pactos y su parte del reparto; nada de Gasto IA ni de lo técnico. Aquí se corta todo lo que no está en la lista (lo nuevo que se
   añada al panel queda solo para Daniel hasta que se diga); además, cada acción solo de Daniel lo vuelve a comprobar en su sitio
   con pebai_solo_admin(). Daniel decide sobre los agentes: ningún agente escribe a terceros sin su OK. */
const PANEL_SOCIO_ACCIONES = [
    // Embudo: solicitudes, citas y Growth Partner
    'update', 'borrar_lead', 'visto', 'contacto', 'canal', 'asistencia', 'vincular', 'growth_estado',
    // Captación: prospectos (lo importado entra en revisión), conversaciones y QRs
    'prospectos_importar', 'prospecto_estado', 'prospecto_notas', 'email_estado', 'email_vista',
    'conv_enviar', 'conv_mio', 'conv_mio_quitar', 'conv_contestado', 'qr_guardar', 'qr_borrar', 'qr_orden',
    // Avisos en su móvil, «Pregunta a PEBAI» (solo responde, no cambia nada) y su contraseña
    'push_alta', 'push_baja', 'push_prueba', 'oficina_preguntar', 'mi_clave',
    // Contenido › Contenido diciembre: los dos mueven y marcan su calendario de publicación
    'plan',
    // Empresa › Créditos: cada uno se asigna sus gastos de Higgsfield (el servidor comprueba que solo a sí mismo) y puede pedir leerlo ya
    'creditos_asignar', 'creditos_sincronizar',
];
const PANEL_SOCIO_GET_NO = ['gasto', 'gestoria_factura'];
if ($auth && !pebai_es_admin()) {
    if ($accion !== '' && !in_array($accion, PANEL_SOCIO_ACCIONES, true) && !in_array($accion, ['login', 'olvido', 'restablecer'], true)) {
        pebai_solo_admin();
    }
    // Devolver una empresa a la cola de un agente es decidir que el agente le escriba: eso solo lo decide Daniel
    if (in_array($accion, ['prospecto_estado', 'email_estado'], true) && ($_POST['estado'] ?? '') === 'pendiente') {
        pebai_solo_admin();
    }
    if ($accion === 'prospectos_importar') {
        $_POST['revision'] = '1';   // lo que importa un socio entra «en revisión»: el agente no escribe hasta que Daniel lo apruebe
    }
    foreach (PANEL_SOCIO_GET_NO as $k) {
        if (isset($_GET[$k])) {
            pebai_solo_admin();
        }
    }
    unset($_GET['fresh'], $_GET['fresco']);   // el parte y los resúmenes de la oficina con IA: el que ya hay (rehacerlos cuesta)
}

/* ------------------------------------------------------------ Registro: quién cambia qué --- */
// Cada acción que cambia algo queda en panel_registro con quién la hizo (si sale bien). Nunca el contenido del formulario.
if ($auth && $db && $accion !== '' && !in_array($accion, ['login', 'olvido', 'restablecer', 'email_vista', 'oficina_preguntar', 'push_prueba'], true)
    && hash_equals((string)($_SESSION['csrf'] ?? ''), (string)($_POST['csrf'] ?? ''))) {
    $ref = '';
    foreach (['id', 'uid', 'slug', 'lote', 'modo', 'estado', 'pausado'] as $k) {
        if (isset($_POST[$k]) && is_scalar($_POST[$k]) && $_POST[$k] !== '') {
            $ref .= ($ref !== '' ? ' ' : '') . $k . '=' . mb_substr((string)$_POST[$k], 0, 40);
        }
    }
    if (isset($_POST['canal']) && is_scalar($_POST['canal'])) {
        $ref .= ' canal=' . mb_substr((string)$_POST['canal'], 0, 20);
    }
    register_shutdown_function(static function () use ($accion, $ref) {
        if (http_response_code() < 400) {
            pebai_registro($accion, trim($ref));
        }
    });
}

// Captación › Email (todo lo del email vive en ese archivo). Condicional: si aún no está subido, el panel sigue funcionando.
if (is_file(__DIR__ . '/_email_panel.php')) {
    require __DIR__ . '/_email_panel.php';
}
// Automático › Oficina (centro de control de los agentes: solo lee, no cambia nada de ellos)
if (is_file(__DIR__ . '/_oficina_panel.php')) {
    require __DIR__ . '/_oficina_panel.php';
}
// Captación › QRs para la calle y › Mapa de prospectos
foreach (['_qr_panel.php', '_mapa_panel.php', '_conversaciones_panel.php', '_global_panel.php', '_redes_panel.php', '_web_panel.php', '_gasto_panel.php', '_avisos_panel.php', '_gestoria_panel.php', '_growth_panel.php', '_plan_panel.php', '_higgsfield_panel.php', '_creditos_panel.php'] as $f) {
    if (is_file(__DIR__ . '/' . $f)) {
        require __DIR__ . '/' . $f;
    }
}

/* ------------------------------------------------------------ Acciones (JSON) --- */
if ($auth && $accion !== '' && !in_array($accion, ['login', 'olvido', 'restablecer'], true)) {
    if (!$db) {
        json_out(['ok' => false, 'error' => $dbError], 500);
    }
    if (!hash_equals($_SESSION['csrf'] ?? '', $_POST['csrf'] ?? '')) {
        json_out(['ok' => false, 'error' => 'Sesión caducada. Recarga la página.'], 400);
    }
    $now = date('Y-m-d H:i:s');
    switch ($_POST['action']) {
        case 'mi_clave':
            // «Cambiar mi contraseña» (menú de usuario): pide la actual. Las demás sesiones y llaves de esa cuenta dejan de valer.
            $yo = pebai_yo();
            if ($yo['usuario'] === '') {
                json_out(['ok' => false, 'error' => 'Has entrado con la contraseña compartida: entra con tu usuario para cambiar la tuya.'], 422);
            }
            if (pebai_intentos_bloqueado('clave', $yo['usuario'], 5)) {
                json_out(['ok' => false, 'error' => 'Demasiados intentos. Espera 15 minutos.'], 429);
            }
            $u = pebai_usuario($yo['usuario']);
            if (!$u || !password_verify((string)($_POST['actual'] ?? ''), $u['hash'])) {
                pebai_intento_fallido('clave', $yo['usuario']);
                json_out(['ok' => false, 'error' => 'La contraseña actual no es correcta.'], 422);
            }
            $nueva = (string)($_POST['nueva'] ?? '');
            if ($nueva !== (string)($_POST['repite'] ?? '')) {
                json_out(['ok' => false, 'error' => 'Las dos contraseñas nuevas no coinciden.'], 422);
            }
            if (($e = pebai_clave_valida($nueva)) !== '') {
                json_out(['ok' => false, 'error' => $e], 422);
            }
            if (password_verify($nueva, $u['hash'])) {
                json_out(['ok' => false, 'error' => 'La nueva tiene que ser distinta de la actual.'], 422);
            }
            $llave = (string)($_COOKIE[PEBAI_RECUERDA] ?? '');
            pebai_usuario_poner_clave($u['usuario'], $nueva, preg_match('/^[0-9a-f]{64}$/', $llave) ? hash('sha256', $llave) : '');
            session_regenerate_id(true);
            pebai_sesion_poner(pebai_usuario($u['usuario']));
            json_out(['ok' => true]);
        case 'update':
            $id = (int)($_POST['id'] ?? 0);
            $estado = in_array($_POST['estado'] ?? '', ESTADOS, true) ? $_POST['estado'] : 'nuevo';
            $notas = mb_substr(trim($_POST['notas'] ?? ''), 0, 5000);
            $q = $db->prepare('SELECT estado FROM leads WHERE id = ?');
            $q->execute([$id]);
            $antes = $q->fetchColumn();
            $db->prepare('UPDATE leads SET estado = ?, notas = ?, updated_at = ? WHERE id = ?')
                ->execute([$estado, $notas, $now, $id]);
            if ($antes !== false && $antes !== $estado) {
                pebai_evento($id, $estado, 'Cambiado a mano en el panel', false);
            }
            json_out(['ok' => true]);
        case 'borrar_lead':
            // Borrar una solicitud (pruebas o duplicadas), con sus eventos; sus citas se quedan, sin unir
            $id = (int)($_POST['id'] ?? 0);
            $q = $db->prepare('SELECT empresa, nombre FROM leads WHERE id = ?');
            $q->execute([$id]);
            if ($b = pebai_fila($q)) {
                pebai_registro('borrar_lead', 'id=' . $id, 'Solicitud borrada: ' . trim($b['empresa'] . ' · ' . $b['nombre'], ' ·'));
            }
            $db->prepare('DELETE FROM eventos WHERE lead_id = ?')->execute([$id]);
            $db->prepare('UPDATE citas SET lead_id = 0 WHERE lead_id = ?')->execute([$id]);
            $db->prepare('DELETE FROM leads WHERE id = ?')->execute([$id]);
            json_out(['ok' => true]);
        case 'visto':
            // Abrir la ficha de una solicitud nueva la pasa a "En revisión" (fase 2)
            $id = (int)($_POST['id'] ?? 0);
            $db->prepare("UPDATE leads SET visto_at = ? WHERE id = ? AND visto_at = ''")->execute([$now, $id]);
            $movida = pebai_avanzar($id, 'contactado', 'Abierta en el panel');
            json_out(['ok' => true, 'movida' => $movida]);
        case 'contacto':
            // Pulsar WhatsApp o copiar el enlace de reserva queda en el historial
            $id = (int)($_POST['id'] ?? 0);
            $tipo = (string)($_POST['tipo'] ?? '');
            $tipos = ['whatsapp' => 'Abrió WhatsApp', 'enlace' => 'Enlace de reserva enviado', 'seguimiento' => 'Seguimiento enviado',
                      'reprogramar' => 'Mensaje para reprogramar', 'no_encaja' => 'Mensaje de no encaja', 'copiar' => 'Copió el enlace de reserva'];
            if (!isset($tipos[$tipo])) {
                json_out(['ok' => false, 'error' => 'Tipo no válido.'], 400);
            }
            if (in_array($tipo, ['enlace', 'copiar'], true)) {
                $db->prepare('UPDATE leads SET enlace_at = ? WHERE id = ?')->execute([$now, $id]);
            }
            pebai_evento($id, 'contacto', $tipos[$tipo], false);
            pebai_avanzar($id, 'contactado', $tipos[$tipo]);
            json_out(['ok' => true]);
        case 'canal':
            // Corrección a mano del canal y dueño (o confirmar el automático: quita el aviso de revisar)
            $id = (int)($_POST['id'] ?? 0);
            $canal = (string)($_POST['canal'] ?? '');
            if (!isset(PEBAI_CANALES[$canal])) {
                json_out(['ok' => false, 'error' => 'Canal no válido.'], 400);
            }
            $q = $db->prepare('SELECT canal_dueno, canal_auto FROM leads WHERE id = ?');
            $q->execute([$id]);
            $antes = $q->fetch();
            if (!$antes) {
                json_out(['ok' => false, 'error' => 'No existe la solicitud #' . $id . '.'], 404);
            }
            $db->prepare('UPDATE leads SET canal_dueno = ?, canal_manual = ?, canal_revisar = ?, updated_at = ? WHERE id = ?')
                ->execute([$canal, $canal === $antes['canal_auto'] ? '' : '1', $canal === 'pendiente' ? '1' : '', $now, $id]);
            pebai_evento($id, 'canal', ($antes['canal_dueno'] === $canal ? 'Canal confirmado: ' : 'Canal cambiado a: ') . PEBAI_CANALES[$canal][0]
                . ($antes['canal_dueno'] !== $canal && isset(PEBAI_CANALES[$antes['canal_dueno']]) ? ' (antes ' . PEBAI_CANALES[$antes['canal_dueno']][0] . ')' : ''), false);
            json_out(['ok' => true]);
        case 'asistencia':
            $uid = (string)($_POST['uid'] ?? '');
            $valor = ($_POST['valor'] ?? '') === 'asistio' ? 'asistio' : (($_POST['valor'] ?? '') === 'no_asistio' ? 'no_asistio' : '');
            $db->prepare('UPDATE citas SET asistencia = ?, updated_at = ? WHERE uid = ?')->execute([$valor, $now, $uid]);
            $q = $db->prepare('SELECT lead_id FROM citas WHERE uid = ?');
            $q->execute([$uid]);
            $leadId = (int)$q->fetchColumn();
            if ($leadId && $valor !== '') {
                $db->prepare("UPDATE leads SET estado = CASE WHEN estado = 'cliente' THEN estado ELSE ? END, updated_at = ? WHERE id = ?")
                    ->execute([$valor === 'asistio' ? 'sesion' : 'no_asistio', $now, $leadId]);
                pebai_evento($leadId, $valor === 'asistio' ? 'sesion' : 'no_asistio', $valor === 'asistio' ? 'Asistencia confirmada' : 'No se presentó', false);
            }
            json_out(['ok' => true]);
        case 'vincular':
            $uid = (string)($_POST['uid'] ?? '');
            $leadId = (int)($_POST['lead_id'] ?? 0);
            $q = $db->prepare('SELECT COUNT(*) FROM leads WHERE id = ?');
            $q->execute([$leadId]);
            if (!$leadId || (int)$q->fetchColumn() !== 1) {
                json_out(['ok' => false, 'error' => 'No existe la solicitud #' . $leadId . '.'], 404);
            }
            $db->prepare('UPDATE citas SET lead_id = ?, updated_at = ? WHERE uid = ?')->execute([$leadId, $now, $uid]);
            pebai_evento($leadId, 'unida', 'Reserva unida a mano en el panel', false);
            $q = $db->prepare('SELECT * FROM citas WHERE uid = ?');
            $q->execute([$uid]);
            if ($cita = $q->fetch()) {
                pebai_cita_sync_lead($cita);
            }
            json_out(['ok' => true]);
        /* ---- Captación y agentes ---- */
        case 'prospectos_importar':
            $raw = (string)($_POST['texto'] ?? '');
            if (!empty($_FILES['archivo']['tmp_name']) && is_uploaded_file($_FILES['archivo']['tmp_name'])) {
                if ($_FILES['archivo']['size'] > 5 * 1024 * 1024) {
                    json_out(['ok' => false, 'error' => 'El archivo pasa de 5 MB.'], 400);
                }
                $raw = (string)file_get_contents($_FILES['archivo']['tmp_name']);
                if (!mb_check_encoding($raw, 'UTF-8')) {
                    $raw = mb_convert_encoding($raw, 'UTF-8', 'Windows-1252');
                }
            }
            if (trim($raw) === '') {
                json_out(['ok' => false, 'error' => 'Sube un CSV o pega la lista.'], 400);
            }
            $origen = mb_substr(trim((string)($_POST['origen'] ?? '')), 0, 120);
            if ($origen === '') {
                json_out(['ok' => false, 'error' => 'Indica de dónde salen los números (p. ej. «Google Maps, ficha pública»).'], 400);
            }
            $lote = mb_substr(trim((string)($_POST['lote'] ?? '')), 0, 80) ?: date('d/m H:i');
            $enRevision = ($_POST['revision'] ?? '') === '1';
            $res = pebai_prospectos_importar($raw, $origen, $lote, $enRevision ? 'revision' : 'pendiente');
            $res['revision'] = $enRevision;
            pebai_actividad('whatsapp', 'cambio', 'Importados ' . $res['nuevos'] . ' prospectos nuevos (lote ' . $lote . ')', json_encode($res, JSON_UNESCAPED_UNICODE));
            json_out(['ok' => true, 'res' => $res]);
        case 'prospectos_aprobar':
            // Aprueba de golpe las que están en revisión (todas o las de un lote): pasan a la cola del agente. Solo Daniel.
            pebai_solo_admin();
            $lote = (string)($_POST['lote'] ?? '');
            $q = pebai_agentes_db()->prepare("UPDATE prospectos SET estado = 'pendiente', updated_at = ? WHERE estado = 'revision'" . ($lote !== '' ? ' AND lote = ?' : ''));
            $q->execute($lote !== '' ? [$now, $lote] : [$now]);
            pebai_actividad('whatsapp', 'cambio', 'Aprobados ' . $q->rowCount() . ' prospectos en revisión' . ($lote !== '' ? ' (lote ' . $lote . ')' : ''));
            json_out(['ok' => true, 'aprobados' => $q->rowCount()]);
        case 'prospecto_estado':
            $id = (int)($_POST['id'] ?? 0);
            $estado = (string)($_POST['estado'] ?? '');
            if (!in_array($estado, ['pendiente', 'descartado', 'baja', 'respondio'], true)) {
                json_out(['ok' => false, 'error' => 'Estado no válido.'], 400);
            }
            if ($estado === 'pendiente') {
                pebai_solo_admin();   // volver a la cola del agente = que le escriba: lo decide Daniel
            }
            $q = pebai_agentes_db()->prepare('SELECT telefono FROM prospectos WHERE id = ?');
            $q->execute([$id]);
            $tel = $q->fetchColumn();
            if ($tel === false) {
                json_out(['ok' => false, 'error' => 'No existe el prospecto.'], 404);
            }
            if ($estado === 'baja') {
                pebai_wa_baja($tel, 'Marcado a mano en el panel');
                pebai_actividad('whatsapp', 'cambio', 'Baja marcada a mano en el panel', '', 'wa:' . $id);
                json_out(['ok' => true]);
            }
            $q = pebai_agentes_db()->prepare('SELECT COUNT(*) FROM bajas WHERE telefono = ?');
            $q->execute([$tel]);
            if ((int)$q->fetchColumn()) {
                json_out(['ok' => false, 'error' => 'Pidió la baja: no se le puede volver a escribir.'], 400);
            }
            pebai_agentes_db()->prepare("UPDATE prospectos SET estado = ?, error = '', updated_at = ? WHERE id = ?")->execute([$estado, $now, $id]);
            json_out(['ok' => true]);
        case 'prospecto_notas':
            $id = (int)($_POST['id'] ?? 0);
            pebai_agentes_db()->prepare('UPDATE prospectos SET notas = ?, updated_at = ? WHERE id = ?')
                ->execute([mb_substr(trim((string)($_POST['notas'] ?? '')), 0, 3000), $now, $id]);
            json_out(['ok' => true]);
        case 'agente_pausa':
            pebai_solo_admin();
            pebai_agentes_db()->prepare("UPDATE agente_estado SET pausado = ? WHERE agente = 'whatsapp'")->execute([($_POST['pausado'] ?? '') === '1' ? 1 : 0]);
            pebai_actividad('whatsapp', 'cambio', ($_POST['pausado'] ?? '') === '1' ? 'Pausado desde el panel' : 'Reanudado desde el panel');
            json_out(['ok' => true]);
        case 'agente_config':
            pebai_solo_admin();
            $cfg = pebai_wa_config();
            $cfg['limite_dia'] = max(0, min(200, (int)($_POST['limite_dia'] ?? $cfg['limite_dia'])));
            // Días y horario son fijos (PEBAI_WA_HORARIO, 3/11): desde el panel solo se cambian el cupo y las esperas
            if (isset($_POST['pausa_min'], $_POST['pausa_max'])) {
                $cfg['pausa_min'] = max(2, min(120, (int)$_POST['pausa_min'])) * 60;
                $cfg['pausa_max'] = max($cfg['pausa_min'] / 60, min(180, (int)$_POST['pausa_max'])) * 60;
            }
            // Plantillas por nicho: un cuadro por nicho, variantes separadas por una línea "---" y con su letra delante ("A: …").
            $nichos = [];
            foreach ((array)($_POST['plantillas'] ?? []) as $k => $txt) {
                if (!isset(PEBAI_WA_NICHOS[$k])) {
                    continue;
                }
                $vars = [];
                $letra = 'A';
                foreach (array_filter(array_map('trim', preg_split('/\n\s*-{3,}\s*\n/', str_replace("\r", '', (string)$txt)))) as $bloque) {
                    if (preg_match('/^([A-Z])\s*:\s*/u', $bloque, $m)) {
                        $letra = $m[1];
                        $bloque = trim(substr($bloque, strlen($m[0])));
                    }
                    if (!str_contains($bloque, 'Daniel') || !preg_match('/no (te |os |le )?(vuelvo|volver|molest|escrib)/iu', $bloque)) {
                        json_out(['ok' => false, 'error' => 'Cada plantilla debe decir quién escribe (Daniel) y ofrecer no volver a escribir. Es lo que nos mantiene dentro de la ley.'], 400);
                    }
                    $vars[$letra] = $bloque;
                    $letra = chr(ord($letra) + 1);
                }
                if ($vars) {
                    $nichos[$k] = ['plantillas' => $vars];
                }
            }
            pebai_agentes_db()->prepare("UPDATE agente_estado SET config = ? WHERE agente = 'whatsapp'")
                ->execute([json_encode(['limite_dia' => $cfg['limite_dia'], 'pausa_min' => $cfg['pausa_min'], 'pausa_max' => $cfg['pausa_max'],
                                        'nichos' => $nichos ?: (json_decode(pebai_agente('whatsapp')['config'] ?: '{}', true)['nichos'] ?? [])], JSON_UNESCAPED_UNICODE)]);
            pebai_actividad('whatsapp', 'cambio', 'Ajustes cambiados: ' . $cfg['limite_dia'] . ' al día, entre ' . ($cfg['pausa_min'] / 60) . ' y ' . ($cfg['pausa_max'] / 60) . ' min entre mensajes');
            json_out(['ok' => true, 'caben' => pebai_wa_caben($cfg)]);
        /* ---- Empresa › Caja ---- */
        case 'caja_guardar':
            pebai_solo_admin();   // la caja, para los socios, solo se ve
            $cdb = pebai_caja_db();
            $id = (int)($_POST['id'] ?? 0);
            $tipo = ($_POST['tipo'] ?? '') === 'ingreso' ? 'ingreso' : 'gasto';
            $importe = pebai_caja_cent((string)($_POST['importe'] ?? ''));
            $fecha = pebai_caja_fecha((string)($_POST['fecha'] ?? ''));
            $concepto = mb_substr(trim((string)($_POST['concepto'] ?? '')), 0, 200);
            if ($importe === null) {
                json_out(['ok' => false, 'error' => 'Escribe un importe válido, por ejemplo 1.250,00.'], 422);
            }
            if ($fecha === null) {
                json_out(['ok' => false, 'error' => 'La fecha no es válida.'], 422);
            }
            if ($concepto === '') {
                json_out(['ok' => false, 'error' => 'Pon un concepto: qué es este movimiento.'], 422);
            }
            $forma = in_array($_POST['forma'] ?? '', CAJA_FORMAS, true) ? $_POST['forma'] : '';
            $campos = [
                'tipo' => $tipo, 'fecha' => $fecha, 'importe' => $importe, 'concepto' => $concepto,
                'categoria' => mb_substr(trim((string)($_POST['categoria'] ?? '')), 0, 80),
                'servicio' => $tipo === 'ingreso' ? mb_substr(trim((string)($_POST['servicio'] ?? '')), 0, 120) : '',
                'cliente' => mb_substr(trim((string)($_POST['cliente'] ?? '')), 0, 160),
                'lead_id' => max(0, (int)($_POST['lead_id'] ?? 0)),
                'forma' => $forma,
                'cobrado' => ($_POST['cobrado'] ?? '1') === '0' ? 0 : 1,
                'notas' => mb_substr(trim((string)($_POST['notas'] ?? '')), 0, 2000),
                'usuario' => pebai_quien(),
            ];
            if ($id > 0) {
                $set = implode(', ', array_map(fn($k) => "$k = ?", array_keys($campos)));
                $cdb->prepare("UPDATE caja_movimientos SET $set, updated_at = ? WHERE id = ?")->execute(array_merge(array_values($campos), [$now, $id]));
            } else {
                $campos['created_at'] = $now;
                $cols = array_keys($campos);
                $cdb->prepare('INSERT INTO caja_movimientos (' . implode(',', $cols) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')')
                    ->execute(array_values($campos));
                $id = (int)$cdb->lastInsertId();
            }
            json_out(['ok' => true, 'id' => $id]);
        case 'caja_borrar':
            pebai_solo_admin();
            $cdb = pebai_caja_db();
            $id = (int)($_POST['id'] ?? 0);
            // Un cargo de suscripción no se borra: se anula, para que no vuelva a apuntarse solo
            $cdb->prepare("UPDATE caja_movimientos SET tipo = 'anulado', updated_at = ? WHERE id = ? AND suscripcion_id > 0")->execute([$now, $id]);
            $cdb->prepare('DELETE FROM caja_movimientos WHERE id = ? AND suscripcion_id = 0')->execute([$id]);
            json_out(['ok' => true]);
        case 'sus_guardar':
            pebai_solo_admin();
            $cdb = pebai_caja_db();
            $id = (int)($_POST['id'] ?? 0);
            $nombre = mb_substr(trim((string)($_POST['nombre'] ?? '')), 0, 120);
            $importe = pebai_caja_cent((string)($_POST['importe'] ?? ''));
            $inicio = pebai_caja_fecha((string)($_POST['inicio'] ?? ''));
            $fin = trim((string)($_POST['fin'] ?? '')) === '' ? '' : pebai_caja_fecha((string)$_POST['fin']);
            if ($nombre === '' || $importe === null || $inicio === null || $fin === null) {
                json_out(['ok' => false, 'error' => 'Revisa el nombre, el importe y las fechas.'], 422);
            }
            $campos = [
                'nombre' => $nombre, 'importe' => $importe,
                'categoria' => mb_substr(trim((string)($_POST['categoria'] ?? '')), 0, 80) ?: 'Herramientas y software',
                'periodo' => ($_POST['periodo'] ?? '') === 'anual' ? 'anual' : 'mensual',
                'dia' => max(1, min(28, (int)($_POST['dia'] ?? 1))),
                'inicio' => $inicio, 'fin' => $fin,
                'activa' => ($_POST['activa'] ?? '1') === '0' ? 0 : 1,
                'forma' => in_array($_POST['forma'] ?? '', CAJA_FORMAS, true) ? $_POST['forma'] : 'tarjeta',
                'notas' => mb_substr(trim((string)($_POST['notas'] ?? '')), 0, 1000),
                'usuario' => pebai_quien(),
            ];
            if ($id > 0) {
                $set = implode(', ', array_map(fn($k) => "$k = ?", array_keys($campos)));
                $cdb->prepare("UPDATE caja_suscripciones SET $set, updated_at = ? WHERE id = ?")->execute(array_merge(array_values($campos), [$now, $id]));
            } else {
                $campos['created_at'] = $now;
                $cols = array_keys($campos);
                $cdb->prepare('INSERT INTO caja_suscripciones (' . implode(',', $cols) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')')
                    ->execute(array_values($campos));
            }
            pebai_caja_suscripciones_al_dia();
            json_out(['ok' => true]);
        case 'sus_borrar':
            pebai_solo_admin();
            // Los cargos ya apuntados se quedan en la caja: fueron gastos reales
            pebai_caja_db()->prepare('DELETE FROM caja_suscripciones WHERE id = ?')->execute([(int)($_POST['id'] ?? 0)]);
            json_out(['ok' => true]);
        case 'caja_ajuste':
            pebai_solo_admin();
            $raw = trim((string)($_POST['saldo_inicial'] ?? ''));
            $neg = strpos($raw, '-') === 0;
            $cent = $raw === '' || preg_match('/^-?0+([.,]0+)?$/', $raw) ? 0 : pebai_caja_cent(ltrim($raw, '-'));
            $fecha = pebai_caja_fecha((string)($_POST['saldo_fecha'] ?? ''));
            if ($cent === null || $fecha === null) {
                json_out(['ok' => false, 'error' => 'Revisa el importe y la fecha del saldo inicial.'], 422);
            }
            $up = pebai_caja_db()->prepare('INSERT INTO caja_ajustes (clave, valor) VALUES (?, ?) ON CONFLICT(clave) DO UPDATE SET valor = excluded.valor');
            $up->execute(['saldo_inicial', (string)($neg ? -$cent : $cent)]);
            $up->execute(['saldo_fecha', $fecha]);
            json_out(['ok' => true]);
    }
    json_out(['ok' => false, 'error' => 'Acción desconocida.'], 400);
}

/* ------------------------------------------------------- Exportar CSV --- */
if ($auth && $db && isset($_GET['csv'])) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="solicitudes-pebai-' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    $cols = ['id', 'created_at', 'estado', 'empresa', 'nombre', 'telefono', 'equipo', 'canal', 'volumen', 'objetivo', 'presupuesto',
             'opcion', 'fuente', 'medio', 'campana', 'contenido', 'palabra', 'cta', 'conocio', 'canal_dueno', 'canal_revisar', 'canal_motivo',
             'cita_inicio', 'cliente_email', 'notas', 'web', 'problema', 'decisor', 'analisis_url'];
    fputcsv($out, $cols, ';');
    foreach ($db->query('SELECT ' . implode(',', $cols) . ' FROM leads ORDER BY id DESC') as $r) {
        fputcsv($out, $r, ';');
    }
    exit;
}

/* --------------------------------------------------------- Datos (JSON) --- */
if ($auth && isset($_GET['data'])) {
    if (!$db) {
        json_out(['ok' => false, 'error' => $dbError], 500);
    }
    try {
        pebai_auto_sesiones();
    } catch (Throwable $e) {
        pebai_log('AUTO SESIONES (panel): ' . $e->getMessage());
    }
    $cols = ['id', 'created_at', 'estado', 'notas', 'empresa', 'nombre', 'telefono', 'equipo', 'canal', 'volumen', 'objetivo', 'presupuesto', 'opcion',
             'fuente', 'medio', 'campana', 'contenido', 'palabra', 'cta', 'primer_toque', 'ultimo_toque', 'pagina', 'dispositivo',
             'email_enviado', 'updated_at', 'cita_inicio', 'cita_fin', 'cita_uid', 'cita_estado', 'cliente_nombre', 'cliente_email', 'visto_at', 'enlace_at',
             'conocio', 'canal_dueno', 'canal_auto', 'canal_motivo', 'canal_revisar', 'canal_manual', 'tipo',
             'web', 'problema', 'decisor', 'analisis_url', 'analisis_estado'];
    $leads = $db->query('SELECT ' . implode(',', $cols) . ' FROM leads ORDER BY id DESC LIMIT 3000')->fetchAll();
    foreach ($leads as &$l) {
        $l['id'] = (int)$l['id'];
        $l['email_enviado'] = (int)$l['email_enviado'];
        $l['booking_url'] = pebai_booking_url($l['id']);
    }
    unset($l);
    $citas = $db->query('SELECT * FROM citas ORDER BY inicio DESC LIMIT 3000')->fetchAll();
    foreach ($citas as &$c) {
        $c['lead_id'] = (int)$c['lead_id'];
        $c['rec24'] = (int)$c['rec24'];
        $c['rec1'] = (int)$c['rec1'];
    }
    unset($c);
    $eventos = $db->query('SELECT lead_id, ts, tipo, detalle, auto, usuario FROM eventos ORDER BY id DESC LIMIT 20000')->fetchAll();
    foreach ($eventos as &$e) {
        $e['lead_id'] = (int)$e['lead_id'];
        $e['auto'] = (int)$e['auto'];
    }
    unset($e);
    $canales = [];
    foreach (PEBAI_CANALES as $k => [$label, $dueno]) {
        $canales[] = ['clave' => $k, 'label' => $label, 'dueno' => $dueno];
    }
    json_out(['ok' => true, 'canales' => $canales, 'conocio' => PEBAI_CONOCIO, 'eventos' => $eventos, 'ahora' => date('Y-m-d H:i:s'), 'ahora_utc' => gmdate('Y-m-d\TH:i:s\Z'), 'csrf' => csrf(), 'leads' => $leads, 'citas' => $citas]);
}

/* ------------------------------------------- Datos de Captación y Agentes --- */
/* ------------------------------------------------------ Caja (JSON) --- */
if ($auth && isset($_GET['caja'])) {
    try {
        pebai_caja_suscripciones_al_dia();
        $cdb = pebai_caja_db();
        $movs = $cdb->query("SELECT * FROM caja_movimientos WHERE tipo IN ('ingreso','gasto') ORDER BY fecha DESC, id DESC")->fetchAll();
        foreach ($movs as &$m) {
            foreach (['id', 'importe', 'lead_id', 'cobrado', 'suscripcion_id'] as $k) {
                $m[$k] = (int)$m[$k];
            }
        }
        unset($m);
        $subs = $cdb->query('SELECT * FROM caja_suscripciones ORDER BY activa DESC, importe DESC')->fetchAll();
        foreach ($subs as &$x) {
            foreach (['id', 'importe', 'dia', 'activa'] as $k) {
                $x[$k] = (int)$x[$k];
            }
        }
        unset($x);
        $aj = $cdb->query('SELECT clave, valor FROM caja_ajustes')->fetchAll(PDO::FETCH_KEY_PAIR);
        // Solo empresa y fase: para elegir a quién se le vendió sin escribirlo a mano
        $clientes = $cdb->query("SELECT id, empresa, estado FROM leads ORDER BY CASE estado WHEN 'cliente' THEN 0 ELSE 1 END, id DESC LIMIT 2000")->fetchAll();
    } catch (Throwable $e) {
        json_out(['ok' => false, 'error' => 'No se puede abrir la caja: ' . $e->getMessage()], 500);
    }
    json_out(['ok' => true, 'csrf' => csrf(), 'hoy' => date('Y-m-d'), 'movimientos' => $movs, 'suscripciones' => $subs,
              'saldo_inicial' => (int)($aj['saldo_inicial'] ?? 0), 'saldo_fecha' => (string)($aj['saldo_fecha'] ?? ''), 'clientes' => $clientes]);
}

if ($auth && isset($_GET['agentes'])) {
    if (!$db) {
        json_out(['ok' => false, 'error' => $dbError], 500);
    }
    $adb = pebai_agentes_db();
    $pros = $adb->query("SELECT id, created_at, updated_at, empresa, nombre, telefono, sector, ciudad, web, origen_dato, lote, notas, estado, enviado_at, respondido_at, error, plantilla, mensaje, nicho
                         FROM prospectos WHERE estado <> 'descartado' ORDER BY id DESC")->fetchAll();
    $descartadas = (int)$adb->query("SELECT COUNT(*) FROM prospectos WHERE estado = 'descartado'")->fetchColumn();
    foreach ($pros as &$p) {
        $p['id'] = (int)$p['id'];
    }
    unset($p);
    $msgs = $adb->query("SELECT m.id, m.ts, m.prospecto_id, m.sentido, m.texto, p.empresa, p.telefono FROM agente_mensajes m
                         LEFT JOIN prospectos p ON p.id = m.prospecto_id WHERE m.agente = 'whatsapp' ORDER BY m.id DESC LIMIT 400")->fetchAll();
    foreach ($msgs as &$m) {
        $m['id'] = (int)$m['id'];
        $m['prospecto_id'] = (int)$m['prospecto_id'];
    }
    unset($m);
    $wa = pebai_agente('whatsapp');
    $cfg = pebai_wa_config();
    $vent = pebai_wa_ventana();
    $q = $adb->prepare("SELECT substr(ts, 1, 10) d, sentido, COUNT(*) n FROM agente_mensajes WHERE agente = 'whatsapp' AND ts >= ? GROUP BY d, sentido");
    $q->execute([date('Y-m-d', strtotime('-29 days'))]);
    $nichosOut = [];
    foreach ($cfg['nichos'] as $k => $n) {
        $nichosOut[] = ['clave' => $k, 'nombre' => $n['nombre'], 'plantillas' => $n['plantillas']];
    }
    // Las de email se ven en la misma lista de Prospectos (canal «email»): sin descartadas
    try {
        $emailPros = $adb->query("SELECT id, created_at, empresa, nombre, email, telefono, sector, nicho, ciudad, web, lote, estado, enviado1_at, respondido_at, error
                                  FROM email_prospectos WHERE estado <> 'descartado' ORDER BY id DESC")->fetchAll();
    } catch (Throwable $e) {
        $emailPros = [];
    }
    foreach ($emailPros as &$p) {
        $p['id'] = (int)$p['id'];
    }
    unset($p);
    // Gráficas: primeros mensajes y respuestas por día y canal (60 días) y en qué punto está cada conversación
    $q2 = $adb->prepare("SELECT substr(ts, 1, 10) d, agente, sentido, COUNT(*) n FROM agente_mensajes
                         WHERE ts >= ? AND prospecto_id > 0 AND plantilla NOT IN ('manual', 'respuesta', 'cortesia') GROUP BY d, agente, sentido");
    $q2->execute([date('Y-m-d', strtotime('-59 days'))]);
    $graf = ['dias' => array_values(array_filter($q2->fetchAll(), fn($r) => $r['sentido'] === 'sale')), 'estados' => []];
    // Respuestas = empresas que contestan (el día de su primera respuesta), sin contar los contestadores automáticos
    $q3 = $adb->prepare("SELECT substr(MIN(m.ts), 1, 10) d, m.agente, 'entra' sentido, m.prospecto_id FROM agente_mensajes m
                         LEFT JOIN conversaciones c ON c.canal = m.agente AND c.prospecto_id = m.prospecto_id
                         WHERE m.sentido = 'entra' AND m.prospecto_id > 0 AND COALESCE(c.clasificacion, '') <> 'auto' GROUP BY m.agente, m.prospecto_id");
    try {
        $q3->execute();
        $por = [];
        foreach ($q3->fetchAll() as $r) {
            if ($r['d'] >= date('Y-m-d', strtotime('-59 days'))) {
                $k = $r['d'] . '|' . $r['agente'];
                $por[$k] = ($por[$k] ?? 0) + 1;
            }
        }
        foreach ($por as $k => $n) {
            [$d, $ag] = explode('|', $k);
            $graf['dias'][] = ['d' => $d, 'agente' => $ag, 'sentido' => 'entra', 'n' => $n];
        }
    } catch (Throwable $e) {
        pebai_log('GRAFICAS respuestas: ' . $e->getMessage());
    }
    try {
        require_once dirname(__DIR__) . '/api/_conversaciones_lib.php';
        foreach (pebai_conv_datos() as $f) {
            $graf['estados'][$f['estado'] === 'pendiente_ia' ? 'pregunta' : $f['estado']] = ($graf['estados'][$f['estado'] === 'pendiente_ia' ? 'pregunta' : $f['estado']] ?? 0) + 1;
        }
    } catch (Throwable $e) {
        pebai_log('GRAFICAS: ' . $e->getMessage());
    }
    $scraper = null;
    try {
        $scraper = function_exists('of_scraper_seguimiento') ? of_scraper_seguimiento() : null;
    } catch (Throwable $e) {
        pebai_log('SEGUIMIENTO SCRAPER: ' . $e->getMessage());
    }
    json_out(['ok' => true, 'ahora' => date('Y-m-d H:i:s'), 'csrf' => csrf(), 'graficas' => $graf, 'scraper' => $scraper, 'prospectos' => $pros, 'descartadas' => $descartadas ?? 0, 'email_prospectos' => $emailPros, 'mensajes' => $msgs, 'por_dia' => $q->fetchAll(),
              'bajas' => (int)$adb->query('SELECT COUNT(*) FROM bajas')->fetchColumn(),
              'nichos' => $nichosOut, 'stats' => pebai_wa_stats(), 'actividad' => pebai_actividad_ultimas('whatsapp', 150),
              'whatsapp' => ['estado' => $wa['estado'], 'latido_at' => $wa['latido_at'], 'detalle' => $wa['detalle'], 'codigo' => $wa['codigo'], 'pausado' => (int)$wa['pausado'],
                             'enviados_hoy' => pebai_wa_enviados_hoy(), 'limite_dia' => $cfg['limite_dia'], 'ventanas' => $cfg['ventanas'], 'horario' => $cfg['horario'],
                             'dias' => $cfg['dias'], 'pausa_min' => $cfg['pausa_min'], 'pausa_max' => $cfg['pausa_max'], 'caben' => pebai_wa_caben($cfg),
                             'abierta' => $vent['abierta'], 'proxima' => $vent['proxima'] ? date('Y-m-d H:i:s', $vent['proxima']) : '']]);
}

$v = '160';
$next = ($_SERVER['QUERY_STRING'] ?? '') !== '' && !preg_match('/(^|&)(restablecer|olvido|clave_nueva|salir)=/', $_SERVER['QUERY_STRING']) ? '?' . $_SERVER['QUERY_STRING'] : '';
// Quién está dentro (para el menú, los permisos de la interfaz y rellenar solo «quién lo enseña», el origen de los enlaces…)
$yo = pebai_yo() ?? ['usuario' => '', 'nombre' => 'Equipo', 'rol' => 'admin'];
$esAdmin = $yo['rol'] === 'admin';
?><!doctype html>
<html lang="es" data-theme="dark">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<meta name="robots" content="noindex,nofollow">
<meta name="theme-color" content="#070911">
<title>Panel · PEBAI</title>
<link rel="icon" href="<?= BASE ?>assets/favicon-32.png" sizes="32x32" type="image/png">
<link rel="icon" href="<?= BASE ?>assets/favicon-192.png" sizes="192x192" type="image/png">
<link rel="apple-touch-icon" href="<?= BASE ?>assets/apple-touch-icon.png">
<link rel="manifest" href="<?= BASE ?>manifest.json">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-title" content="PEBAI">
<meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
<link rel="preload" href="<?= BASE ?>assets/Manrope-latin-variable.woff2" as="font" type="font/woff2" crossorigin>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Instrument+Serif:ital@0;1&display=swap" rel="stylesheet">
<link rel="stylesheet" href="<?= BASE ?>assets/panel.css?v=<?= $v ?>">
<link rel="stylesheet" href="<?= BASE ?>assets/oficina.css?v=<?= $v ?>">
<link rel="stylesheet" href="<?= BASE ?>assets/qr.css?v=<?= $v ?>">
<link rel="stylesheet" href="<?= BASE ?>assets/mapa.css?v=<?= $v ?>">
<link rel="stylesheet" href="<?= BASE ?>assets/conversaciones.css?v=<?= $v ?>">
<link rel="stylesheet" href="<?= BASE ?>assets/global.css?v=<?= $v ?>">
<link rel="stylesheet" href="<?= BASE ?>assets/cajas.css?v=<?= $v ?>">
<link rel="stylesheet" href="<?= BASE ?>assets/redes.css?v=<?= $v ?>">
<link rel="stylesheet" href="<?= BASE ?>assets/web.css?v=<?= $v ?>">
<link rel="stylesheet" href="<?= BASE ?>assets/gasto.css?v=<?= $v ?>">
<link rel="stylesheet" href="<?= BASE ?>assets/gestoria.css?v=<?= $v ?>">
<link rel="stylesheet" href="<?= BASE ?>assets/creditos.css?v=<?= $v ?>">
<link rel="stylesheet" href="<?= BASE ?>assets/growth.css?v=<?= $v ?>">
<link rel="stylesheet" href="<?= BASE ?>assets/plan.css?v=<?= $v ?>">
<link rel="stylesheet" href="<?= BASE ?>assets/buscar.css?v=<?= $v ?>">
<link rel="stylesheet" href="<?= BASE ?>assets/movil.css?v=<?= $v ?>">
<link rel="stylesheet" href="<?= BASE ?>assets/solicitudes.css?v=<?= $v ?>">
<link rel="stylesheet" href="<?= BASE ?>assets/comun.css?v=<?= $v ?>">
<link rel="stylesheet" href="<?= BASE ?>assets/glass.css?v=<?= $v ?>">
<link rel="stylesheet" href="<?= BASE ?>assets/pulido.css?v=<?= $v ?>">
<link rel="stylesheet" href="<?= BASE ?>assets/nav.css?v=<?= $v ?>">
<script type="importmap">{"imports":{"three":"https://cdn.jsdelivr.net/npm/three@0.160.0/build/three.module.js","three/addons/":"https://cdn.jsdelivr.net/npm/three@0.160.0/examples/jsm/"}}</script>
<link rel="stylesheet" href="<?= BASE ?>assets/email.css?v=<?= $v ?>">
<script>try{var t=localStorage.getItem('pebai-panel-theme');if(t)document.documentElement.dataset.theme=t}catch(e){}</script>
<script>
/* Si una petición dice «sesión caducada», antes de recargar (y ver otra vez la animación de entrada) se pregunta al servidor:
   casi siempre la llave de 60 días ya la ha recuperado y basta con seguir. Solo si de verdad hay que entrar, se recarga. */
window.pbCaduca = (function () { var enCurso = null; return function () {
  if (enCurso) return enCurso;
  enCurso = fetch('<?= BASE ?>?ping=1', { credentials: 'same-origin', cache: 'no-store' }).then(function (r) { return r.json(); })
    .then(function (j) { if (!j.ok) location.reload(); }).catch(function () {})
    .finally(function () { setTimeout(function () { enCurso = null; }, 5000); });
  return enCurso;
}; })();
</script>
</head>
<body<?= $auth ? ' data-rol="' . h($yo['rol']) . '"' : '' ?>>
<div class="pb-bg"><i></i><i></i><i></i></div>
<?php if ($dbError): ?><div class="pb-shell"><div class="pb-err"><?= h($dbError) ?></div></div><?php endif; ?>

<?php if (!$auth || $vistaCuenta !== ''):
    $hayAdmin = false;
    try {
        $hayAdmin = $db && pebai_hay_admin();
    } catch (Throwable $e) {
        // sin base: como antes
    }
    $escrito = (string)($_POST['usuario'] ?? ''); ?>
<main class="pb-login-wrap">
  <form class="pb-login" method="post" action="<?= BASE ?>">
    <div class="pb-brand"><img class="pb-mark" src="<?= BASE ?>assets/pebai-mark.png" width="122" height="144" alt=""><svg class="pb-word" viewBox="30 15 700 112" aria-label="PEBAI" role="img"><g fill="currentColor"><g transform="translate(30 15) scale(2.72003 1.55556) translate(-7 72)"><path d="M12.7500 0L7 0L7-72L34.1500-72Q35.2000-72 36.4250-71.9250Q37.6500-71.8500 39-71.6000L39-71.6000Q44.4000-70.7500 48.2750-67.7250Q52.1500-64.7000 54.2000-60.1250Q56.2500-55.5500 56.2500-50.0500L56.2500-50.0500Q56.2500-44.5000 54.2000-39.9250Q52.1500-35.3500 48.2750-32.3250Q44.4000-29.3000 39-28.4500L39-28.4500Q37.6500-28.2500 36.4250-28.1500Q35.2000-28.0500 34.1500-28.0500L34.1500-28.0500L12.7500-28.0500L12.7500 0ZM12.7500-66.4000L12.7500-33.7000L34.0500-33.7000Q34.9500-33.7000 36.1250-33.8000Q37.3000-33.9000 38.5000-34.1000L38.5000-34.1000Q42.4000-34.9000 45-37.2750Q47.6000-39.6500 48.9000-43Q50.2000-46.3500 50.2000-50.0500L50.2000-50.0500Q50.2000-53.7500 48.9000-57.0750Q47.6000-60.4000 45-62.7750Q42.4000-65.1500 38.5000-65.9500L38.5000-65.9500Q37.3000-66.2000 36.1250-66.3000Q34.9500-66.4000 34.0500-66.4000L34.0500-66.4000L12.7500-66.4000Z"/><path d="M113.7500 0L69.2500 0L69.2500-72L113.7500-72L113.7500-66.4000L75-66.4000L75-39.0500L107.7500-39.0500L107.7500-33.4500L75-33.4500L75-5.6000L113.7500-5.6000L113.7500 0Z"/><path d="M158.4000 0L128.7500 0L128.7500-72L156.3000-72Q161.9000-72 166.3750-69.6250Q170.8500-67.2500 173.4250-63.1500Q176-59.0500 176-53.9000L176-53.9000Q176-48.1000 172.8000-43.4750Q169.6000-38.8500 164.3000-37L164.3000-37L164.1000-39.4000Q171.2000-37.2500 175.3750-32.2250Q179.5500-27.2000 179.5500-19.8000L179.5500-19.8000Q179.5500-13.6000 176.8250-9.1750Q174.1000-4.7500 169.3000-2.3750Q164.5000 0 158.4000 0L158.4000 0ZM134.5500-35.1000L134.5500-5.6500L156.5000-5.6500Q161.3000-5.6500 165.1250-7.3000Q168.9500-8.9500 171.1750-12.0500Q173.4000-15.1500 173.4000-19.5500L173.4000-19.5500Q173.4000-23.9000 171.3750-27.4250Q169.3500-30.9500 165.9000-33.0250Q162.4500-35.1000 158.1500-35.1000L158.1500-35.1000L134.5500-35.1000ZM134.5500-66.4500L134.5500-40.6500L156.2500-40.6500Q160-40.6500 163.1250-42.4000Q166.2500-44.1500 168.1000-47.1750Q169.9500-50.2000 169.9500-54.1000L169.9500-54.1000Q169.9500-59.6500 166.0250-63.0500Q162.1000-66.4500 156.2500-66.4500L156.2500-66.4500L134.5500-66.4500Z"/><path d="M193.5500 0L187.4500 0L212.9500-72L220.1000-72L245.6000 0L239.5000 0L215-69L217.9000-69L193.5500 0ZM235-18.1000L198-18.1000L198-23.5500L235-23.5500L235-18.1000Z"/><path d="M264.3500 0L258.6000 0L258.6000-72L264.3500-72L264.3500 0Z"/></g></g></svg></div>
    <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
<?php if ($vistaCuenta === 'olvido' || $vistaCuenta === 'olvido_enviado'): ?>
    <h1>¿Has olvidado <i>tu contraseña?</i></h1>
<?php if ($vistaCuenta === 'olvido_enviado'): ?>
    <p class="muted">Si existe una cuenta con ese usuario o correo y tiene un correo apuntado, te acaba de llegar un enlace para poner una contraseña nueva. Vale 1 hora.</p>
    <a class="pb-btn primary wide pb-login-btn" href="<?= BASE ?>">Volver a entrar</a>
<?php else: ?>
    <p class="muted">Escribe tu usuario o tu correo y te mandamos un enlace para poner una nueva.</p>
    <?php if ($error): ?><div class="pb-err"><?= h($error) ?></div><?php endif; ?>
    <input type="hidden" name="action" value="olvido">
    <label class="pb-field"><span>Usuario o correo</span><input name="usuario" autocomplete="username" autocapitalize="none" spellcheck="false" required autofocus value="<?= h($escrito) ?>"></label>
    <button class="pb-btn primary wide" type="submit">Enviarme el enlace</button>
    <p class="pb-login-pie"><a href="<?= BASE ?>">Volver a entrar</a></p>
<?php endif; ?>
<?php elseif ($vistaCuenta === 'restablecer'): ?>
    <h1>Pon tu <i>contraseña nueva</i></h1>
    <p class="muted">Al menos <?= PEBAI_CLAVE_MIN ?> caracteres. Al guardarla se cierran las sesiones que tengas abiertas.</p>
    <?php if ($error): ?><div class="pb-err"><?= h($error) ?></div><?php endif; ?>
    <input type="hidden" name="action" value="restablecer">
    <input type="hidden" name="token" value="<?= h($token) ?>">
    <label class="pb-field"><span>Contraseña nueva</span><input type="password" name="nueva" autocomplete="new-password" minlength="<?= PEBAI_CLAVE_MIN ?>" required autofocus></label>
    <label class="pb-field"><span>Repítela</span><input type="password" name="repite" autocomplete="new-password" minlength="<?= PEBAI_CLAVE_MIN ?>" required></label>
    <button class="pb-btn primary wide" type="submit">Guardar la contraseña</button>
<?php elseif ($vistaCuenta === 'restablecer_mal'): ?>
    <h1>Este enlace <i>ya no vale</i></h1>
    <p class="muted">Ha caducado (dura 1 hora) o ya se ha usado. Pide otro y usa el último que te llegue.</p>
    <?php if ($error): ?><div class="pb-err"><?= h($error) ?></div><?php endif; ?>
    <a class="pb-btn primary wide pb-login-btn" href="<?= BASE ?>?olvido=1">Pedir otro enlace</a>
    <p class="pb-login-pie"><a href="<?= BASE ?>">Volver a entrar</a></p>
<?php else: ?>
    <h1>Panel del <i>embudo</i></h1>
    <p class="muted">Solicitudes, citas y origen de cada cliente.</p>
    <?php if ($aviso): ?><div class="pb-err pb-ok"><?= h($aviso) ?></div><?php endif; ?>
    <?php if ($error): ?><div class="pb-err"><?= h($error) ?></div><?php endif; ?>
    <input type="hidden" name="action" value="login">
    <input type="hidden" name="next" value="<?= h($next) ?>">
    <label class="pb-field"><span>Usuario o correo</span><input name="usuario" autocomplete="username" autocapitalize="none" spellcheck="false"<?= $hayAdmin ? ' required' : '' ?><?= $escrito === '' ? ' autofocus' : '' ?> value="<?= h($escrito) ?>"></label>
    <label class="pb-field"><span>Contraseña</span><input type="password" name="password" autocomplete="current-password" required<?= $escrito !== '' ? ' autofocus' : '' ?>></label>
    <button class="pb-btn primary wide" type="submit">Entrar</button>
    <p class="pb-login-pie"><a href="<?= BASE ?>?olvido=1">He olvidado mi contraseña</a></p>
<?php endif; ?>
  </form>
</main>

<?php else: ?>
<?php require __DIR__ . '/_intro.php'; ?>
<div class="pb-app" id="pb-app" data-base="<?= h(BASE) ?>" data-csrf="<?= h(csrf()) ?>" data-rol="<?= h($yo['rol']) ?>">
<script>window.PB_YO = <?= json_encode(['usuario' => $yo['usuario'], 'nombre' => $yo['nombre'], 'rol' => $yo['rol'], 'roles' => PEBAI_ROLES], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>; window.PB_USUARIOS = <?= json_encode((object)pebai_usuarios_nombres(), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;</script>

<aside class="pb-side" aria-label="Secciones del panel">
  <a class="pb-brand" href="<?= BASE ?>" aria-label="Panel PEBAI">
      <img class="pb-mark" src="<?= BASE ?>assets/pebai-mark.png" width="122" height="144" alt=""><svg class="pb-word" viewBox="30 15 700 112" aria-label="PEBAI" role="img"><g fill="currentColor"><g transform="translate(30 15) scale(2.72003 1.55556) translate(-7 72)"><path d="M12.7500 0L7 0L7-72L34.1500-72Q35.2000-72 36.4250-71.9250Q37.6500-71.8500 39-71.6000L39-71.6000Q44.4000-70.7500 48.2750-67.7250Q52.1500-64.7000 54.2000-60.1250Q56.2500-55.5500 56.2500-50.0500L56.2500-50.0500Q56.2500-44.5000 54.2000-39.9250Q52.1500-35.3500 48.2750-32.3250Q44.4000-29.3000 39-28.4500L39-28.4500Q37.6500-28.2500 36.4250-28.1500Q35.2000-28.0500 34.1500-28.0500L34.1500-28.0500L12.7500-28.0500L12.7500 0ZM12.7500-66.4000L12.7500-33.7000L34.0500-33.7000Q34.9500-33.7000 36.1250-33.8000Q37.3000-33.9000 38.5000-34.1000L38.5000-34.1000Q42.4000-34.9000 45-37.2750Q47.6000-39.6500 48.9000-43Q50.2000-46.3500 50.2000-50.0500L50.2000-50.0500Q50.2000-53.7500 48.9000-57.0750Q47.6000-60.4000 45-62.7750Q42.4000-65.1500 38.5000-65.9500L38.5000-65.9500Q37.3000-66.2000 36.1250-66.3000Q34.9500-66.4000 34.0500-66.4000L34.0500-66.4000L12.7500-66.4000Z"/><path d="M113.7500 0L69.2500 0L69.2500-72L113.7500-72L113.7500-66.4000L75-66.4000L75-39.0500L107.7500-39.0500L107.7500-33.4500L75-33.4500L75-5.6000L113.7500-5.6000L113.7500 0Z"/><path d="M158.4000 0L128.7500 0L128.7500-72L156.3000-72Q161.9000-72 166.3750-69.6250Q170.8500-67.2500 173.4250-63.1500Q176-59.0500 176-53.9000L176-53.9000Q176-48.1000 172.8000-43.4750Q169.6000-38.8500 164.3000-37L164.3000-37L164.1000-39.4000Q171.2000-37.2500 175.3750-32.2250Q179.5500-27.2000 179.5500-19.8000L179.5500-19.8000Q179.5500-13.6000 176.8250-9.1750Q174.1000-4.7500 169.3000-2.3750Q164.5000 0 158.4000 0L158.4000 0ZM134.5500-35.1000L134.5500-5.6500L156.5000-5.6500Q161.3000-5.6500 165.1250-7.3000Q168.9500-8.9500 171.1750-12.0500Q173.4000-15.1500 173.4000-19.5500L173.4000-19.5500Q173.4000-23.9000 171.3750-27.4250Q169.3500-30.9500 165.9000-33.0250Q162.4500-35.1000 158.1500-35.1000L158.1500-35.1000L134.5500-35.1000ZM134.5500-66.4500L134.5500-40.6500L156.2500-40.6500Q160-40.6500 163.1250-42.4000Q166.2500-44.1500 168.1000-47.1750Q169.9500-50.2000 169.9500-54.1000L169.9500-54.1000Q169.9500-59.6500 166.0250-63.0500Q162.1000-66.4500 156.2500-66.4500L156.2500-66.4500L134.5500-66.4500Z"/><path d="M193.5500 0L187.4500 0L212.9500-72L220.1000-72L245.6000 0L239.5000 0L215-69L217.9000-69L193.5500 0ZM235-18.1000L198-18.1000L198-23.5500L235-23.5500L235-18.1000Z"/><path d="M264.3500 0L258.6000 0L258.6000-72L264.3500-72L264.3500 0Z"/></g></g></svg>
    </a>
  <!-- Navegación de 7 secciones (23/11/2026): la pinta assets/nav.js. Debajo, #pb-tabs (oculto) guarda las 14 páginas de siempre y sus contadores. -->
  <nav class="pb-rail" id="pb-rail" aria-label="Secciones del panel"></nav>
  <nav class="pb-nav" id="pb-tabs" hidden aria-hidden="true">
    <div class="grp"><small>Embudo</small>
      <button data-page="resumen" type="button"><svg class="pb-i" viewBox="0 0 24 24"><path d="M3 3v18h18"/><path d="m7 15 4-4 3 3 5-6"/></svg><span>Resumen</span></button>
      <button data-page="solicitudes" type="button"><svg class="pb-i" viewBox="0 0 24 24"><path d="M4 4h16v16H4z"/><path d="M8 9h8M8 13h8M8 17h5"/></svg><span>Solicitudes</span><em id="pb-leads-n">—</em><i class="pb-dot" id="pb-leads-dot" hidden></i></button>
      <button data-page="citas" type="button"><svg class="pb-i" viewBox="0 0 24 24"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 10h18"/></svg><span>Citas</span><em id="pb-citas-n">—</em></button>
      <button data-page="growth" type="button"><svg class="pb-i" viewBox="0 0 24 24"><path d="M3 17l6-6 4 4 8-8"/><path d="M14 7h7v7"/></svg><span>Growth Partner</span><em id="pb-gp-n">—</em></button>
    </div>
    <div class="grp"><small>Captación</small>
      <button data-page="conversaciones" type="button"><svg class="pb-i" viewBox="0 0 24 24"><path d="M21 12a8 8 0 0 1-11.6 7.1L4 20l1-4.6A8 8 0 1 1 21 12z"/><path d="M8 11h8M8 14h5"/></svg><span>Conversaciones</span><em id="pb-conv-n">—</em></button>
      <button data-page="prospectos" type="button"><svg class="pb-i" viewBox="0 0 24 24"><circle cx="9" cy="8" r="4"/><path d="M2 21a7 7 0 0 1 14 0"/><path d="M19 8v6M16 11h6"/></svg><span>Prospectos</span><em id="pb-pros-n">—</em></button>
      <button data-page="mapa" type="button"><svg class="pb-i" viewBox="0 0 24 24"><path d="M9 4 3 6v14l6-2 6 2 6-2V4l-6 2z"/><path d="M9 4v14M15 6v14"/></svg><span>Mapa</span></button>
      <button data-page="qr" type="button"><svg class="pb-i" viewBox="0 0 24 24"><rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/><path d="M14 14h3v3h-3zM20 14v.01M14 20h.01M17 17h3v4h-3"/></svg><span>QRs</span></button>
    </div>
    <div class="grp"><small>Contenido</small>
      <button data-page="redes" type="button"><svg class="pb-i" viewBox="0 0 24 24"><rect x="6" y="2" width="12" height="20" rx="3"/><path d="m10.5 9 4 3-4 3z"/></svg><span>Redes</span></button>
      <button data-page="plan" type="button"><svg class="pb-i" viewBox="0 0 24 24"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 10h18M8 14h3M8 17h6"/></svg><span>Contenido diciembre</span></button>
      <button data-page="web" type="button"><svg class="pb-i" viewBox="0 0 24 24"><circle cx="12" cy="5" r="2.5"/><circle cx="5" cy="19" r="2.5"/><circle cx="12" cy="19" r="2.5"/><circle cx="19" cy="19" r="2.5"/><path d="M12 7.5v9M12 12H5v4.5M12 12h7v4.5"/></svg><span>Web</span></button>
    </div>
    <div class="grp"><small>Empresa</small>
      <button data-page="caja" type="button"><svg class="pb-i" viewBox="0 0 24 24"><rect x="2" y="6" width="20" height="14" rx="3"/><path d="M16 13h.01"/><path d="M2 10h20"/><path d="M6 6V5a2 2 0 0 1 2-2h8a2 2 0 0 1 2 2v1"/></svg><span>Caja</span></button>
      <button data-page="gestoria" type="button"><svg class="pb-i" viewBox="0 0 24 24"><path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"/><path d="M14 3v5h5"/><path d="M9 13h6M9 17h4"/></svg><span>Gestoría</span></button>
      <button data-page="creditos" type="button"><svg class="pb-i" viewBox="0 0 24 24"><ellipse cx="12" cy="6.5" rx="7" ry="3"/><path d="M5 6.5v5c0 1.7 3.1 3 7 3s7-1.3 7-3v-5M5 11.5v5c0 1.7 3.1 3 7 3s7-1.3 7-3v-5"/></svg><span>Créditos</span></button>
    </div>
    <div class="grp"><small>Automático</small>
      <button data-page="agentes" type="button"><svg class="pb-i" viewBox="0 0 24 24"><rect x="4" y="8" width="16" height="12" rx="3"/><path d="M12 4v4M9 13h.01M15 13h.01M9 17h6"/></svg><span>Agentes</span><i class="pb-live" id="pb-ag-live" title="Estado de los agentes"></i></button>
<?php if ($esAdmin): ?>
      <button data-page="gasto" type="button"><svg class="pb-i" viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="M12 3v9l6.4 6.4"/><path d="M12 12h9"/></svg><span>Gasto IA</span></button>
      <button data-page="agentes" id="pb-nav-control" type="button" hidden><svg class="pb-i" viewBox="0 0 24 24"><path d="M4 6h10M18 6h2M4 12h4M12 12h8M4 18h12M20 18h0"/><circle cx="16" cy="6" r="2"/><circle cx="10" cy="12" r="2"/><circle cx="18" cy="18" r="2"/></svg><span>Control de envíos</span></button>
<?php endif; ?>
    </div>
  </nav>
  <div class="pb-side-foot">
    <button class="pb-btn icon" id="pb-avisos" title="Activar avisos de nuevas solicitudes" type="button"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9"/><path d="M10.3 21a1.94 1.94 0 0 0 3.4 0"/></svg></button>
    <button class="pb-btn icon" id="pb-theme" title="Cambiar tema" type="button"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M12 3a9 9 0 1 0 9 9 7 7 0 0 1-9-9z"/></svg></button>
    <button class="pb-btn icon pb-yo" id="pb-yo" type="button" title="<?= h($yo['nombre'] . ' · ' . (PEBAI_ROLES[$yo['rol']] ?? $yo['rol'])) ?>" aria-label="Tu cuenta: <?= h($yo['nombre']) ?>" aria-haspopup="menu" aria-expanded="false"><b><?= h(mb_strtoupper(mb_substr($yo['nombre'] !== '' ? $yo['nombre'] : 'E', 0, 1))) ?></b></button>
    <a class="pb-btn ghost" href="<?= BASE ?>?salir=1">Salir</a>
  </div>
</aside>

<main class="pb-shell pb-main">
  <div class="pb-top">
    <nav class="pb-crumb" id="pb-crumb" aria-label="Estás en"><b>Resumen</b></nav>
    <button class="pb-btn pb-buscar" id="pb-buscar" type="button" title="Saltar a una sección, parte o empresa (Ctrl+K)" aria-label="Saltar a"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg><span>Saltar a…</span><kbd>Ctrl K</kbd></button>
    <div class="pb-seg pb-only-embudo" id="pb-periodo" aria-label="Periodo">
      <button data-p="7">7 días</button><button data-p="30">30 días</button><button data-p="90">90 días</button><button data-p="todo">Todo</button>
    </div>
    <a class="pb-btn pb-only-embudo" href="<?= BASE ?>?csv=1"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3v12m0 0 4-4m-4 4-4-4M4 17v2a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-2"/></svg>Exportar CSV</a>
  </div>
  <div class="pb-st-w" id="pb-st-w" hidden><nav class="pb-seg pb-st" id="pb-st" role="tablist" aria-label="Partes de la sección"></nav><span class="pb-st-aviso" id="pb-st-aviso" role="status" hidden></span></div>

  <section class="pb-page" id="page-resumen" data-page="resumen">
    <div class="pbx-cab pgx-cab">
      <div><h1 class="pb-h1"><span id="pb-saludo">Hola</span>, <i><?= h($yo["usuario"] !== "" ? $yo["nombre"] : "equipo") ?></i></h1><p class="pbx-sub" id="pb-res-linea"></p></div>
      <div class="pb-plazas" id="pb-plazas-resumen"></div>
    </div>
    <div id="pb-global" class="pg"></div>
  </section>

  <section class="pb-page" id="page-solicitudes" data-page="solicitudes">
    <!-- Rediseño 17/11: el embudo arriba (pulsar un paso filtra), primero lo que te toca, filas de una línea y la ficha al lado (debajo de la fila en el móvil) -->
    <div class="pbx-cab"><h1 class="pbx-h1">Solicitudes, <i>en marcha</i></h1></div>
    <div class="so-top">
      <div id="so-etapas"></div>
      <aside class="pbx-c so-fuera" id="so-fuera"></aside>
    </div>
    <div class="so-main">
      <div class="so-lista">
        <div class="pb-filters so-filtros">
          <div class="grow"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg><input id="pb-q" type="search" placeholder="Buscar empresa, teléfono o email" aria-label="Buscar"><span class="pb-kbd">/</span></div>
          <details class="pb-masfiltros"><summary class="pb-btn ghost">Filtros</summary><div>
            <select id="pb-f-fuente" aria-label="Fuente"><option value="">Todas las fuentes</option></select>
            <select id="pb-f-opcion" aria-label="Opción"><option value="">Con y sin presupuesto</option><option value="A">Con presupuesto</option><option value="B">Explorando</option></select>
            <select id="pb-f-canal" aria-label="De quién es"><option value="">Todos</option></select>
            <button class="pb-btn ghost" id="pb-limpiar" type="button">Limpiar</button>
          </div></details>
        </div>
        <div id="so-activo"></div>
        <div class="so-filas" id="pb-leads"></div>
      </div>
      <aside class="pbx-c so-ficha" id="so-ficha" aria-label="Ficha de la solicitud"></aside>
    </div>
    <div class="pb-sol-abajo">
    <details class="pb-analisis" id="pb-analisis">
      <summary><b>Análisis de las solicitudes</b><span>Embudo, ritmo de entrada y de dónde vienen · periodo de arriba</span></summary>
      <p class="pb-lead" id="pb-takeaway">—</p>
    <div class="pb-grid k" id="pb-kpis">
      <div class="pb-card pb-kpi hero pb-anim" style="--i:0"><div class="l">Solicitudes</div><div class="v" data-k="total">—</div><div class="d"><span class="delta" data-k="d_total">—</span><span>vs periodo anterior</span></div><div class="spark"><svg></svg></div></div>
      <div class="pb-card pb-kpi pb-anim" style="--i:1"><div class="l">Con presupuesto (A)</div><div class="v" data-k="con_presupuesto">—</div><div class="d"><span class="lime mono" data-k="p_presupuesto">—</span><span>de las solicitudes</span></div></div>
      <div class="pb-card pb-kpi pb-anim" style="--i:2"><div class="l">Revisadas</div><div class="v" data-k="contactadas">—</div><div class="d"><span class="lime mono" data-k="p_contactadas">—</span><span>de las solicitudes</span></div></div>
      <div class="pb-card pb-kpi pb-anim" style="--i:3"><div class="l">Con cita</div><div class="v" data-k="citas">—</div><div class="d"><span class="delta" data-k="d_citas">—</span><span>vs anterior</span></div></div>
      <div class="pb-card pb-kpi pb-anim" style="--i:4"><div class="l">Sesiones hechas</div><div class="v" data-k="sesiones">—</div><div class="d"><span class="lime mono" data-k="p_sesiones">—</span><span>de las citas</span></div></div>
      <div class="pb-card pb-kpi pb-anim" style="--i:5"><div class="l">Clientes</div><div class="v" data-k="clientes">—</div><div class="d"><span class="delta" data-k="d_clientes">—</span><span>vs anterior</span></div></div>
    </div>
    <div class="pb-grid two" style="margin-bottom:14px">
      <div class="pb-card pb-anim" style="--i:6">
        <div class="hd"><div><h2>Embudo</h2><p class="note">Cada paso frente al periodo anterior (barra fina). La mayor pérdida, en rojo.</p></div></div>
        <div class="pb-chart pb-funnel" id="pb-embudo"></div>
      </div>
      <div class="pb-card pb-anim" style="--i:7">
        <div class="hd"><div><h2>Ritmo de entrada</h2><p class="note" id="pb-ritmo-note">Solicitudes por día y cuántas llevan presupuesto.</p></div></div>
        <div class="pb-chart" id="pb-ritmo"><div class="pb-tip" id="pb-tip"></div></div>
        <div class="pb-legend"><span><i style="background:var(--violet)"></i>Solicitudes</span><span><i style="background:var(--lime)"></i>Con presupuesto</span></div>
      </div>
    </div>
    <div class="pb-grid pb-uno">
      <div class="pb-card pb-anim" style="--i:8">
        <div class="hd"><div><h2>De dónde vienen</h2><p class="note">Origen de cada solicitud en el periodo. Pulsa una fila para ver sus solicitudes.</p></div>
          <div class="pb-subtabs" id="pb-dim"><button data-d="fuente" class="on" type="button">Fuente · medio</button><button data-d="campana" type="button">Campaña</button><button data-d="palabra" type="button">Palabra</button><button data-d="canal" type="button">Canal · dueño</button></div></div>
        <div class="pb-scroll">
          <table class="pb-table" id="pb-origen">
            <thead><tr><th data-field="clave">Origen</th><th class="n" data-field="total">Solicitudes</th><th class="n" data-field="con_presupuesto">Con presup.</th><th class="n" data-field="citas">Citas</th><th class="n" data-field="sesiones">Sesiones</th><th class="n" data-field="clientes">Clientes</th><th class="n" data-field="p_cita">% a cita</th></tr></thead>
            <tbody></tbody>
          </table>
        </div>
      </div>
      <div class="pb-card pb-anim" style="--i:9">
        <div class="hd"><div><h2>Próximas citas</h2><p class="note">Las cinco siguientes sesiones técnicas reservadas.</p></div><button class="pb-btn ghost" data-go="citas" type="button">Ver todas →</button></div>
        <div class="pb-agenda" id="pb-proximas-mini"></div>
      </div>
    </div>
    </details>
    </div>
  </section>

  <section class="pb-page" id="page-citas" data-page="citas">
    <!-- Rediseño 17/11: la próxima cita manda, la semana en calendario y de las pasadas solo las que falta marcar -->
    <div class="pbx-cab"><h1 class="pbx-h1">Agenda de <i>sesiones técnicas</i></h1><div class="pb-plazas ci-plazas" id="pb-plazas-citas"></div></div>
    <div class="ci-top">
      <article class="pbx-c pbx-heroe ci-prox" id="ci-prox"></article>
      <article class="pbx-c ci-sem" id="ci-semana"></article>
    </div>
    <div class="ci-mid">
      <article class="pbx-c" id="ci-marcar"></article>
      <article class="pbx-c" id="ci-asis"></article>
    </div>
    <div id="ci-sinsol"></div>
    <details class="pbx-pleg ci-hist" id="ci-hist"><summary>Citas pasadas <em id="ci-hist-n"></em></summary><div class="pbx-pleg-in"><div class="pb-agenda" id="pb-pasadas"></div></div></details>
  </section>

  <section class="pb-page" id="page-conversaciones" data-page="conversaciones">
    <div class="pbx-cab pc-cab"><div>
      <h1 class="pbx-h1">Conversaciones, <i>una a una</i></h1>
      <p class="pbx-sub">Lo que escriben los agentes y lo que contesta cada empresa. La IA solo lo lee y lo clasifica.</p>
    </div></div>
    <div class="pc-etapas" id="pc-etapas"></div>
    <div class="pc-bar">
      <div class="pbx-chips una pc-estados" id="pc-estados" role="group" aria-label="Estado"></div>
      <div class="pc-tools">
        <div class="pc-search"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg><input id="pc-q" type="search" placeholder="Buscar empresa, ciudad…" aria-label="Buscar conversaciones"></div>
        <div class="pc-mas">
          <button class="pbx-btn ico" id="pc-filtro" type="button" title="Canal y periodo" aria-label="Canal y periodo" aria-expanded="false" aria-controls="pc-pop"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 3H2l8 9.46V19l4 2v-8.54z"/></svg><i class="pc-punto" hidden></i></button>
          <div class="pc-pop" id="pc-pop" hidden>
            <small>Canal</small>
            <div class="pb-seg" id="pc-canal" aria-label="Canal"><button data-c="" type="button">Todos</button><button data-c="whatsapp" type="button">WhatsApp</button><button data-c="email" type="button">Email</button></div>
            <small>Periodo</small>
            <div class="pb-seg" id="pc-periodo" aria-label="Periodo"><button data-p="hoy" type="button">Hoy</button><button data-p="7" type="button">7 días</button><button data-p="30" type="button">30 días</button><button data-p="todo" type="button">Todo</button></div>
          </div>
        </div>
      </div>
    </div>
    <div class="pc-bandeja">
      <div class="pbx-c pc-lista" id="pc-lista" role="list" aria-label="Conversaciones"></div>
      <div class="pbx-c pc-panel" id="pc-panel" aria-label="Conversación abierta"></div>
    </div>
  </section>

  <section class="pb-page" id="page-prospectos" data-page="prospectos">
    <div class="pb-pagehead">
      <div>
        <div class="pb-eyebrow">Captación · Salida en frío</div>
        <h1 class="pb-h1">Prospectos, <i>uno a uno</i></h1>
        <p class="pb-lead">Todas las empresas buenas de cada nicho, en una sola lista. Las que tienen móvil van por <b>WhatsApp</b>; las que solo tienen email, por <b>email</b>. Las descartadas no salen ni cuentan. Quien pide la baja no vuelve a recibir nada.</p>
      </div>
      <button class="pb-btn primary big" id="pb-imp-abrir" type="button"><svg class="pb-i" viewBox="0 0 24 24"><path d="M12 5v14M5 12h14"/></svg>Añadir prospectos</button>
    </div>
    <div class="pb-grid k" id="pb-pros-kpis"></div>
    <div class="pb-card pb-import" id="pb-import" hidden>
      <div class="hd"><div><h2>Importar lista</h2><p class="note">CSV de Google Sheets o Excel, o pégala tal cual. Columnas: <b>empresa, telefono</b> y, si las tienes, nombre, sector, ciudad, web, origen, notas. Solo entran móviles; los repetidos se ignoran.</p></div>
        <button class="pb-btn ghost icon" id="pb-imp-cerrar" type="button" title="Cerrar"><svg class="pb-i" viewBox="0 0 24 24"><path d="M18 6 6 18M6 6l12 12"/></svg></button></div>
      <form id="pb-imp-form" class="pb-imp-grid">
        <label class="pb-drop" id="pb-drop">
          <input type="file" name="archivo" accept=".csv,.tsv,.txt,text/csv" hidden>
          <svg class="pb-i" viewBox="0 0 24 24"><path d="M12 16V4m0 0 4 4m-4-4-4 4"/><path d="M4 16v3a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-3"/></svg>
          <b id="pb-drop-t">Suelta aquí el CSV</b><small>o pulsa para elegirlo</small>
        </label>
        <textarea name="texto" placeholder="…o pega la lista:&#10;empresa;telefono;sector;ciudad&#10;Clínica Dental Sonrisa;612345678;Clínicas;Valencia"></textarea>
        <label class="pb-field"><span>De dónde salen los números <em class="req">obligatorio</em></span><input name="origen" required placeholder="Google Maps · ficha pública del negocio" value="Google Maps · ficha pública del negocio"></label>
        <label class="pb-field"><span>Nombre del lote</span><input name="lote" placeholder="Clínicas Valencia, octubre"></label>
        <label class="pb-check" style="grid-column:1/-1;display:flex;gap:10px;align-items:flex-start;font-size:13.5px"><input type="checkbox" name="revision" value="1" checked style="width:auto;margin-top:3px"><span><b>Entrar en revisión</b> · el agente no les escribe hasta que las apruebes aquí (botón «Aprobar» o «Aprobar todas»). Desmárcalo solo si la lista ya está revisada.</span></label>
        <div class="pb-imp-foot"><p class="note">Solo números publicados por la empresa como contacto comercial. Se guarda el origen de cada uno por si alguien pregunta de dónde lo sacamos.</p><button class="pb-btn primary" type="submit">Importar</button></div>
      </form>
    </div>
    <div class="pb-chips" id="pb-pros-chips"></div>
    <div class="pb-filters">
      <div class="grow"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg><input id="pb-pros-q" type="search" placeholder="Buscar empresa, teléfono, sector, ciudad…" aria-label="Buscar prospectos"></div>
      <select id="pb-pros-lote" aria-label="Lote"><option value="">Todos los lotes</option></select>
    </div>
    <div class="pb-list" id="pb-pros-list"></div>
  </section>

  <section class="pb-page" id="page-mapa" data-page="mapa"><div class="pb-mapa" id="pb-mapa"></div></section>

  <section class="pb-page" id="page-qr" data-page="qr"><div class="pb-qr" id="pb-qr"></div></section>

  <section class="pb-page" id="page-redes" data-page="redes"><div class="rd" id="pb-redes"></div></section>
  <section class="pb-page" id="page-plan" data-page="plan"><div id="pb-plan"></div></section>
  <section class="pb-page" id="page-web" data-page="web"><div class="wb" id="pb-web"></div></section>
<?php if ($esAdmin): ?>
  <section class="pb-page" id="page-gasto" data-page="gasto"><div class="ga" id="pb-gasto"></div></section>
<?php endif; ?>
  <section class="pb-page" id="page-gestoria" data-page="gestoria"><div class="gs" id="pb-gestoria"></div></section>
  <section class="pb-page" id="page-creditos" data-page="creditos"<?php $credSaldo = function_exists('pebai_cred_saldo_guardado') ? pebai_cred_saldo_guardado() : null; if ($credSaldo !== null): ?> data-saldo="<?= h((string)$credSaldo) ?>"<?php endif; ?>><div class="cr" id="pb-creditos"></div></section>
  <section class="pb-page" id="page-growth" data-page="growth"><div class="gp" id="pb-growth"></div></section>

  <section class="pb-page" id="page-caja" data-page="caja">
    <div class="pb-pagehead">
      <div>
        <div class="pb-eyebrow">Empresa · Caja</div>
        <h1 class="pb-h1">La caja, <i>al día</i></h1>
        <p class="pb-lead">Lo que entra, por qué entra y lo que sale. Las suscripciones se apuntan solas cada mes.</p>
      </div>
<?php if ($esAdmin): ?>
      <div class="pb-cj-acts">
        <button class="pb-btn primary big" data-cj-nuevo="ingreso" type="button"><svg class="pb-i" viewBox="0 0 24 24"><path d="M12 5v14M5 12h14"/></svg>Ingreso</button>
        <button class="pb-btn big" data-cj-nuevo="gasto" type="button"><svg class="pb-i" viewBox="0 0 24 24"><path d="M5 12h14"/></svg>Gasto</button>
      </div>
<?php else: ?>
      <span class="pbx-pill pb-solo-ver">Solo para ver</span>
<?php endif; ?>
    </div>
    <div class="pb-cj-mes">
      <button class="pb-btn icon" id="pb-cj-prev" type="button" title="Mes anterior"><svg class="pb-i" viewBox="0 0 24 24"><path d="m15 18-6-6 6-6"/></svg></button>
      <b id="pb-cj-mes">—</b>
      <button class="pb-btn icon" id="pb-cj-next" type="button" title="Mes siguiente"><svg class="pb-i" viewBox="0 0 24 24"><path d="m9 18 6-6-6-6"/></svg></button>
      <button class="pb-btn ghost" id="pb-cj-hoy" type="button">Este mes</button>
    </div>
    <div id="pb-cj"></div>
  </section>

  <section class="pb-page" id="page-agentes" data-page="agentes">
    <div class="pb-of-wrap" id="pb-of">
      <div class="pb-of-load" id="pb-of-load"><img src="<?= BASE ?>assets/pebai-mark.png" alt=""><span>Conectando con los agentes…</span></div>
      <div class="pb-of-hud" id="pb-of-hud"></div>
      <aside class="pb-of-side" id="pb-of-side"><button class="x" id="pb-of-x" type="button" aria-label="Cerrar">×</button><div id="pb-of-sidein"></div></aside>
      <div class="pb-of-ask" id="pb-of-ask">
        <div class="pb-of-ans" id="pb-of-ans"></div>
        <div class="pb-of-sug" id="pb-of-sug"></div>
        <form class="pb-of-box" id="pb-of-askf"><img src="<?= BASE ?>assets/pebai-mark.png" alt=""><input id="pb-of-q" placeholder="Pregunta a PEBAI sobre cualquier departamento…" autocomplete="off" maxlength="500"><button type="submit">Preguntar</button></form>
      </div>
    </div>
    <div class="pb-ag-ajustes-v" id="pb-ag-ajustes">
      <button class="pb-btn ghost pb-of-volver" id="pb-of-volver" type="button">← Volver a la oficina</button>
    <div class="pb-pagehead">
      <div>
        <div class="pb-eyebrow">Automático · 24/7 en el servidor</div>
        <h1 class="pb-h1">Tu equipo <i>que no duerme</i></h1>
        <p class="pb-lead" id="pb-ag-lead">Los agentes que trabajan solos, por departamento. Aquí ves si están vivos, qué han hecho hoy y a quién han escrito.</p>
      </div>
    </div>
    <div class="pb-dept">
      <div class="pb-dept-h"><span class="pb-ico lime"><svg class="pb-i" viewBox="0 0 24 24"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg></span><div><h2>Captación</h2><p>Primer contacto con empresas nuevas</p></div></div>
      <div id="pb-ag-wa"></div>
      <div class="pb-grid two pb-soon-row">
        <div class="pb-card pb-soon"><span class="pb-tile" style="background:linear-gradient(135deg,#6A5CFF,#3FD5FF)"><svg class="pb-i" viewBox="0 0 24 24"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3 7 9 6 9-6"/></svg></span><div><b>Agente de email</b><small>Secuencias en frío · próximamente</small></div></div>
      </div>
    </div>
    <div class="pb-dept">
      <div class="pb-dept-h"><span class="pb-ico"><svg class="pb-i" viewBox="0 0 24 24"><rect x="3" y="3" width="18" height="18" rx="4"/><path d="M8 3v18M3 9h5"/></svg></span><div><h2>Redes</h2><p>Contenido que se publica solo</p></div></div>
      <div class="pb-grid two pb-soon-row">
        <div class="pb-card pb-soon"><span class="pb-tile" style="background:linear-gradient(45deg,#F58529,#DD2A7B 45%,#8134AF 75%,#515BD4)"><svg class="pb-i" viewBox="0 0 24 24"><rect x="2" y="6" width="14" height="14" rx="2"/><path d="M6 2h14a2 2 0 0 1 2 2v14"/></svg></span><div><b>Agente de carruseles</b><small>Radar diario y diseño automático · próximamente</small></div></div>
      </div>
    </div>
    </div>
  </section>
</main>
</div>

<div class="pb-veil" id="pb-veil"></div>
<aside class="pb-drawer" id="pb-drawer" aria-label="Ficha de la solicitud">
  <div class="in">
    <div class="top"><button class="pb-btn ghost" id="pb-cerrar" type="button">← Volver</button><div class="nav"><span class="muted">↑ ↓ para cambiar · Esc para cerrar</span><button class="pb-btn icon" id="pb-prev" type="button" title="Solicitud anterior"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="m18 15-6-6-6 6"/></svg></button><button class="pb-btn icon" id="pb-next" type="button" title="Solicitud siguiente"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="m6 9 6 6 6-6"/></svg></button></div></div>
    <div id="pb-detalle"></div>
  </div>
</aside>
<div class="pb-toast" id="pb-toast"><i></i><span></span></div>

<script src="https://cdnjs.cloudflare.com/ajax/libs/d3/7.9.0/d3.min.js" crossorigin="anonymous"></script>
<script src="<?= BASE ?>assets/icons.js?v=<?= $v ?>" defer></script>
<script src="<?= BASE ?>assets/comun.js?v=<?= $v ?>" defer></script>
<script src="<?= BASE ?>assets/cuenta.js?v=<?= $v ?>" defer></script>
<script src="<?= BASE ?>assets/panel.js?v=<?= $v ?>" defer></script>
<script>window.PB_TAB = new URLSearchParams(location.search).get('tab');</script>
<script src="<?= BASE ?>assets/agentes.js?v=<?= $v ?>" defer></script>
<script src="<?= BASE ?>assets/pulido.js?v=<?= $v ?>" defer></script>
<script src="<?= BASE ?>assets/conversaciones.js?v=<?= $v ?>" defer></script>
<script src="<?= BASE ?>assets/global.js?v=<?= $v ?>" defer></script>
<script src="<?= BASE ?>assets/caja.js?v=<?= $v ?>" defer></script>
<script src="<?= BASE ?>assets/redes.js?v=<?= $v ?>" defer></script>
<script src="<?= BASE ?>assets/web.js?v=<?= $v ?>" defer></script>
<script src="<?= BASE ?>assets/gasto.js?v=<?= $v ?>" defer></script>
<script src="<?= BASE ?>assets/gestoria.js?v=<?= $v ?>" defer></script>
<script src="<?= BASE ?>assets/creditos.js?v=<?= $v ?>" defer></script>
<script src="<?= BASE ?>assets/growth.js?v=<?= $v ?>" defer></script>
<script src="<?= BASE ?>assets/plan.js?v=<?= $v ?>" defer></script>
<script src="<?= BASE ?>assets/buscar.js?v=<?= $v ?>" defer></script>
<script src="<?= BASE ?>assets/movil.js?v=<?= $v ?>" defer></script>
<script src="<?= BASE ?>assets/glass.js?v=<?= $v ?>" defer></script>
<script src="https://cdn.jsdelivr.net/npm/qrcode-generator@1.4.4/qrcode.js" defer></script>
<script src="<?= BASE ?>assets/qr.js?v=<?= $v ?>" defer></script>
<script src="<?= BASE ?>assets/mapa.js?v=<?= $v ?>" defer></script>
<script src="<?= BASE ?>assets/email.js?v=<?= $v ?>" defer></script>
<script src="<?= BASE ?>assets/nav.js?v=<?= $v ?>" defer></script>
<script type="module" src="<?= BASE ?>assets/oficina.js?v=<?= $v ?>"></script>
<script>
(() => {
  const vista = (ajustes) => { document.body.classList.toggle('pb-ag-ajustes', ajustes); try { sessionStorage.setItem('pb-ag-vista', ajustes ? 'ajustes' : 'oficina'); } catch (e) {} document.dispatchEvent(new CustomEvent('pb:agview')); window.scrollTo({ top: 0 }); };
  const ir = document.getElementById('pb-of-ajustes'), vuelve = document.getElementById('pb-of-volver');
  if (ir) ir.addEventListener('click', (e) => { e.stopPropagation(); vista(true); });
  if (vuelve) vuelve.addEventListener('click', () => vista(false));
  // Menú: «Agentes» abre la oficina; «Control de envíos» va directo al cupo, el horario, la espera y las gráficas
  const nav = document.querySelector('#pb-tabs button[data-page="agentes"]:not(#pb-nav-control)'), ctl = document.getElementById('pb-nav-control');
  const marca = () => { const on = document.body.dataset.page === 'agentes'; const aj = document.body.classList.contains('pb-ag-ajustes'); if (nav) nav.classList.toggle('on', on && !aj); if (ctl) ctl.classList.toggle('on', on && aj); };
  if (nav) nav.addEventListener('click', () => { vista(false); setTimeout(marca, 0); });
  if (ctl) ctl.addEventListener('click', () => { vista(true); setTimeout(() => { marca(); const t = document.querySelector('.pw-ctl'); if (t) t.scrollIntoView({ behavior: 'smooth', block: 'start' }); }, 120); });
  document.addEventListener('pb:page', () => setTimeout(marca, 0));
  document.addEventListener('pb:agview', () => setTimeout(marca, 0));
  // Control de envíos ya va dentro de la ficha de cada agente (pestañas Ajustes y Rendimiento): siempre se abre la oficina
  try { sessionStorage.removeItem('pb-ag-vista'); } catch (e) {}
})();
</script>
<?php endif; ?>
</body>
</html>
