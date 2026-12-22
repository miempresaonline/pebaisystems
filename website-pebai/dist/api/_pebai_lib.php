<?php
/*
 * PEBAI · Librería compartida del embudo (formulario de diagnóstico + panel).
 * La configuración con credenciales vive FUERA de public_html:
 *   domains/pebaisystems.es/private/config.php
 * (plantilla en website-pebai/private/config.example.php)
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(404);
    exit;
}

date_default_timezone_set('Europe/Madrid');

function pebai_config(): array
{
    static $cfg = null;
    if ($cfg === null) {
        $path = dirname(__DIR__, 2) . '/private/config.php';
        if (!is_file($path)) {
            throw new RuntimeException('Falta private/config.php');
        }
        $cfg = require $path;
    }
    return $cfg;
}

function pebai_private_dir(): string
{
    return dirname(__DIR__, 2) . '/private';
}

function pebai_log(string $msg): void
{
    @file_put_contents(pebai_private_dir() . '/errors.log', '[' . date('Y-m-d H:i:s') . '] ' . $msg . "\n", FILE_APPEND | LOCK_EX);
}

/**
 * Leer y cerrar: con SQLite, una consulta a medio leer deja abierta su «foto» de la base de datos y, si otro proceso escribe
 * mientras tanto (el bot, un cron), la siguiente escritura de este proceso falla con «database is locked» (28/10: por eso no se
 * contestaban los contestadores). Estas dos leen lo que hace falta y cierran la consulta.
 */
function pebai_uno(PDOStatement $q)
{
    $v = $q->fetchColumn();
    $q->closeCursor();
    return $v;
}

function pebai_fila(PDOStatement $q)
{
    $v = $q->fetch();
    $q->closeCursor();
    return $v;
}

/** Añade una columna a una tabla si aún no la tiene (sin perder datos). Mira la tabla una sola vez por petición. */
function pebai_columna(PDO $db, string $tabla, string $col, string $def = "TEXT NOT NULL DEFAULT ''"): void
{
    static $vistas = [];
    $k = spl_object_id($db) . '|' . $tabla;
    if (!isset($vistas[$k])) {
        $vistas[$k] = array_column($db->query("PRAGMA table_info($tabla)")->fetchAll(PDO::FETCH_ASSOC), 'name');
    }
    if (!in_array($col, $vistas[$k], true)) {
        $db->exec("ALTER TABLE $tabla ADD COLUMN $col $def");
        $vistas[$k][] = $col;
    }
}

/**
 * Quién está haciendo esto en el panel (17/11/2026: cuentas por usuario): 'daniel', 'adrian'…
 * Vacío fuera del panel (agentes, cron, formularios de la web) o con la contraseña compartida antigua.
 * Lo usan los registros (historial de solicitudes, actividad de agentes, caja…) para apuntar quién hizo cada cambio.
 */
function pebai_quien(): string
{
    return isset($_SESSION) && is_array($_SESSION) && !empty($_SESSION['auth']) ? (string)($_SESSION['usuario'] ?? '') : '';
}

function pebai_db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $pdo = new PDO('sqlite:' . pebai_private_dir() . '/leads.sqlite');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $pdo->exec('PRAGMA journal_mode = WAL');
        // Varios procesos escriben a la vez (agentes, cron, panel): esperar hasta 5 s en vez de fallar con «database is locked»
        $pdo->exec('PRAGMA busy_timeout = 5000');
        $pdo->exec('CREATE TABLE IF NOT EXISTS leads (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            created_at TEXT NOT NULL,
            estado TEXT NOT NULL DEFAULT "nuevo",
            notas TEXT NOT NULL DEFAULT "",
            empresa TEXT NOT NULL,
            nombre TEXT NOT NULL DEFAULT "",
            telefono TEXT NOT NULL,
            canal TEXT NOT NULL DEFAULT "",
            volumen TEXT NOT NULL DEFAULT "",
            objetivo TEXT NOT NULL DEFAULT "",
            presupuesto TEXT NOT NULL DEFAULT "",
            opcion TEXT NOT NULL DEFAULT "",
            fuente TEXT NOT NULL DEFAULT "",
            medio TEXT NOT NULL DEFAULT "",
            campana TEXT NOT NULL DEFAULT "",
            contenido TEXT NOT NULL DEFAULT "",
            palabra TEXT NOT NULL DEFAULT "",
            cta TEXT NOT NULL DEFAULT "",
            primer_toque TEXT NOT NULL DEFAULT "{}",
            ultimo_toque TEXT NOT NULL DEFAULT "{}",
            pagina TEXT NOT NULL DEFAULT "",
            dispositivo TEXT NOT NULL DEFAULT "",
            ip_hash TEXT NOT NULL DEFAULT "",
            email_enviado INTEGER NOT NULL DEFAULT 0,
            updated_at TEXT NOT NULL DEFAULT ""
        )');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_leads_created ON leads(created_at)');
        // Columnas de la cita (Cal.com), añadidas sin perder datos existentes
        $cols = array_column($pdo->query('PRAGMA table_info(leads)')->fetchAll(), 'name');
        foreach (['cita_inicio', 'cita_fin', 'cita_uid', 'cita_estado', 'cliente_nombre', 'cliente_email', 'visto_at', 'enlace_at', 'equipo',
                  'conocio', 'canal_dueno', 'canal_auto', 'canal_motivo', 'canal_revisar', 'canal_manual', 'tipo',
                  'meta_ok', 'meta_fbp', 'meta_fbc', 'web', 'problema', 'decisor', 'analisis_url', 'analisis_estado'] as $col) {
            if (!in_array($col, $cols, true)) {
                $pdo->exec("ALTER TABLE leads ADD COLUMN $col TEXT NOT NULL DEFAULT ''");
            }
        }
        // Las solicitudes anteriores a la atribución por canal se clasifican una vez con sus utm
        if (!in_array('canal_dueno', $cols, true)) {
            $upd = $pdo->prepare('UPDATE leads SET canal_dueno = ?, canal_auto = ?, canal_motivo = ?, canal_revisar = ? WHERE id = ?');
            foreach ($pdo->query('SELECT * FROM leads')->fetchAll() as $old) {
                $c = pebai_canal($old);
                $upd->execute([$c['canal'], $c['canal'], $c['motivo'], $c['revisar'] ? '1' : '', $old['id']]);
            }
        }
        $pdo->exec('CREATE TABLE IF NOT EXISTS login_attempts (ip_hash TEXT NOT NULL, ts INTEGER NOT NULL)');
        // Citas de Cal.com (una fila por reserva; un cambio de hora crea una fila nueva)
        $pdo->exec('CREATE TABLE IF NOT EXISTS citas (
            uid TEXT PRIMARY KEY,
            lead_id INTEGER NOT NULL DEFAULT 0,
            inicio TEXT NOT NULL DEFAULT "",
            fin TEXT NOT NULL DEFAULT "",
            nombre TEXT NOT NULL DEFAULT "",
            email TEXT NOT NULL DEFAULT "",
            meet_url TEXT NOT NULL DEFAULT "",
            estado TEXT NOT NULL DEFAULT "reservada",
            asistencia TEXT NOT NULL DEFAULT "",
            rec24 INTEGER NOT NULL DEFAULT 0,
            rec1 INTEGER NOT NULL DEFAULT 0,
            created_at TEXT NOT NULL DEFAULT "",
            updated_at TEXT NOT NULL DEFAULT ""
        )');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_citas_inicio ON citas(inicio)');
        $citaCols = array_column($pdo->query('PRAGMA table_info(citas)')->fetchAll(), 'name');
        if (!in_array('telefono', $citaCols, true)) {
            $pdo->exec("ALTER TABLE citas ADD COLUMN telefono TEXT NOT NULL DEFAULT ''");
        }
        // Historial de cada solicitud: cambios de fase (automáticos o a mano) y contactos
        $pdo->exec('CREATE TABLE IF NOT EXISTS eventos (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            lead_id INTEGER NOT NULL,
            ts TEXT NOT NULL,
            tipo TEXT NOT NULL,
            detalle TEXT NOT NULL DEFAULT "",
            auto INTEGER NOT NULL DEFAULT 1
        )');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_eventos_lead ON eventos(lead_id)');
        // Quién lo hizo desde el panel (cuentas por usuario, 17/11/2026); vacío si fue el sistema
        pebai_columna($pdo, 'eventos', 'usuario');
    }
    return $pdo;
}

/* ------------------------------------------- Canal y dueño de cada solicitud --- */

// Reparto del acuerdo de colaboración: cada solicitud pertenece a un canal y cada canal a un dueño.
const PEBAI_CANALES = [
    'salida_adrian' => ['Adrián', 'adrian'],          // cuenta propia de Adrián (salida)
    'salida_daniel' => ['Daniel', 'daniel'],          // cuenta propia de Daniel (salida)
    'seo_geo' => ['SEO/GEO · Daniel', 'daniel'],
    // LinkedIn lo lleva Daniel (la página cuelga de la empresa de su padre y solo él tiene acceso): hasta la revisión de los 3 meses
    'linkedin_daniel' => ['LinkedIn · Daniel', 'daniel'],
    'anuncios' => ['Anuncios', 'compartido'],         // de los dos (5/5)
    'redes' => ['Redes', 'compartido'],               // de los dos (5/5)
    'pendiente' => ['Sin asignar', ''],
];

// Respuestas de "¿Cómo nos conociste?" en /diagnostico/
const PEBAI_CONOCIO = [
    'google' => 'Google', 'ia' => 'ChatGPT u otra IA', 'redes' => 'Instagram, TikTok o YouTube', 'anuncio' => 'Un anuncio',
    'mensaje' => 'Le escribimos (email/WhatsApp)', 'visita' => 'Le llamamos o visitamos', 'recomendacion' => 'Recomendación', 'otro' => 'Otro',
];

// Persona de un toque: ?origen=adrian|daniel, utm_source=adrian o la tarjeta /t/adrian (utm_content).
function pebai_canal_persona(array $t): string
{
    $vals = [$t['origen'] ?? '', $t['utm_source'] ?? ''];
    if (($t['utm_source'] ?? '') === 'tarjeta') {
        $vals[] = $t['utm_content'] ?? '';
    }
    foreach ($vals as $v) {
        $v = mb_strtolower(trim((string)$v));
        if (in_array($v, ['adrian', 'adrián'], true)) {
            return 'adrian';
        }
        if (in_array($v, ['daniel', 'dani'], true)) {
            return 'daniel';
        }
    }
    return '';
}

// Canal que dicen los utm de un toque: [canal, motivo]. Canal '' si no dicen nada (directo, sin consentimiento...).
function pebai_canal_toque(array $t): array
{
    if (!$t) {
        return ['', ''];
    }
    $src = strtolower(trim((string)($t['utm_source'] ?? '')));
    $med = strtolower(trim((string)($t['utm_medium'] ?? '')));
    if ($p = pebai_canal_persona($t)) {
        return ['salida_' . $p, 'enlace de ' . ($p === 'adrian' ? 'Adrián' : 'Daniel') . ($src === 'tarjeta' ? ' (tarjeta)' : '')];
    }
    if (!empty($t['gclid']) || !empty($t['fbclid']) || !empty($t['ttclid'])) {
        return ['anuncios', 'clic de anuncio (' . (!empty($t['gclid']) ? 'gclid' : (!empty($t['fbclid']) ? 'fbclid' : 'ttclid')) . ')'];
    }
    if (preg_match('/^(cpc|ppc|paid|paid_?social|ads?|display|anuncio|sem)$/', $med)) {
        return ['anuncios', 'utm_medium=' . $med];
    }
    if ($src === 'tarjeta' || in_array($med, ['puerta_fria', 'email_frio', 'outbound', 'salida'], true)) {
        return ['salida', 'captación de salida sin persona (' . ($src ?: $med) . ')'];
    }
    if (in_array($src, ['google', 'bing', 'duckduckgo', 'yahoo', 'ecosia', 'chatgpt', 'perplexity', 'gemini', 'copilot', 'claude'], true)) {
        return ['seo_geo', $src . ($med ? ' · ' . $med : '')];
    }
    if (strpos($src, 'linkedin') !== false) {
        return ['linkedin_daniel', $src . ($med ? ' · ' . $med : '')];
    }
    if (preg_match('/instagram|tiktok|youtube|facebook|^x$|twitter|threads/', $src)) {
        return ['redes', $src . ($med ? ' · ' . $med : '')];
    }
    return ['', ''];
}

// Canal que dice la respuesta del formulario ('salida' = captación de salida sin saber de quién).
function pebai_canal_respuesta(string $conocio): string
{
    return ['google' => 'seo_geo', 'ia' => 'seo_geo', 'redes' => 'redes', 'anuncio' => 'anuncios',
            'mensaje' => 'salida', 'visita' => 'salida', 'recomendacion' => 'pendiente'][$conocio] ?? '';
}

/*
 * Canal y dueño de una solicitud:
 *  1) Enlace con persona (?origen=adrian|daniel, /t/adrian) → captación de salida de esa persona.
 *  2) gclid/fbclid/ttclid o utm_medium de pago → anuncios (5/5).
 *  3) google, bing, chatgpt, perplexity, gemini → SEO/GEO (Daniel).   4) LinkedIn → Daniel; resto de redes orgánicas → 5/5.
 *  5) Sin señal en los utm (directo, sin consentimiento) → lo dice la respuesta del formulario.
 *  6) Si utm y respuesta no coinciden, decide la respuesta y se marca "revisar".
 * Salida sin persona o recomendación quedan "Sin asignar" y se revisan; sin ningún dato, redes (acuerdo).
 * Devuelve ['canal' => clave de PEBAI_CANALES, 'revisar' => bool, 'motivo' => texto].
 */
function pebai_canal(array $lead): array
{
    $leer = function ($j): array {
        $d = is_array($j) ? $j : json_decode((string)$j, true);
        return is_array($d) ? $d : [];
    };
    $first = $leer($lead['primer_toque'] ?? '');
    $last = $leer($lead['ultimo_toque'] ?? '');

    // Manda la primera visita (quién los trajo); si no dice nada, la última.
    // Un enlace con persona en cualquiera de las dos gana a lo demás.
    $p1 = pebai_canal_persona($first);
    $p2 = pebai_canal_persona($last);
    [$utm, $porque] = pebai_canal_toque(!$p1 && $p2 ? $last : $first);
    if ($utm === '') {
        [$utm, $porque] = pebai_canal_toque($last);
    }
    $choque = $p1 && $p2 && $p1 !== $p2;
    if ($choque) {
        $porque .= ' · también hay un enlace de ' . ($p2 === 'adrian' ? 'Adrián' : 'Daniel');
    }

    $conocio = (string)($lead['conocio'] ?? '');
    $resp = pebai_canal_respuesta($conocio);
    $respTxt = $conocio !== '' ? 'respuesta «' . (PEBAI_CONOCIO[$conocio] ?? $conocio) . '»' : '';
    $asignar = function (string $c): string {
        return $c === 'salida' ? 'pendiente' : $c;
    };

    if ($utm === '' && $resp === '') {
        return ['canal' => 'redes', 'revisar' => $conocio === 'otro',
                'motivo' => 'sin origen registrado' . ($respTxt ? ' · ' . $respTxt : '') . ' → redes por acuerdo'];
    }
    if ($resp === '') {
        $c = $asignar($utm);
        return ['canal' => $c, 'revisar' => $choque || $c === 'pendiente', 'motivo' => $porque];
    }
    if ($utm === '') {
        $c = $asignar($resp);
        return ['canal' => $c, 'revisar' => $c === 'pendiente', 'motivo' => $respTxt . ' (sin utm)' . ($c === 'pendiente' ? ' · falta saber de quién' : '')];
    }
    $coinciden = $utm === $resp
        || ($resp === 'salida' && strpos($utm, 'salida') === 0)
        || (in_array($utm, ['anuncios', 'redes'], true) && in_array($resp, ['anuncios', 'redes'], true)) // mismo reparto 5/5
        || ($utm === 'linkedin_daniel' && $resp === 'redes'); // dijo «redes» y vino de LinkedIn
    if ($coinciden) {
        $c = $asignar($utm);
        return ['canal' => $c, 'revisar' => $choque || $c === 'pendiente', 'motivo' => $porque . ' · ' . $respTxt . ' coincide'];
    }
    $c = $asignar($resp);
    return ['canal' => $c, 'revisar' => true,
            'motivo' => 'conflicto: los utm dicen ' . (PEBAI_CANALES[$asignar($utm)][0] ?? $utm) . ' (' . $porque . ') y la ' . $respTxt . ' → decide el formulario'];
}

function pebai_ip_hash(): string
{
    $cfg = pebai_config();
    return hash('sha256', ($cfg['salt'] ?? 'pebai') . '|' . ($_SERVER['REMOTE_ADDR'] ?? ''));
}

/* ------------------------------------------- Meta: API de Conversiones --- */

// Mismo píxel que dist/consent.js. El token va en private/config.php ('meta' => ['capi_token' => …]).
const PEBAI_META_PIXEL_ID = '1097490073163217';

// IP real del visitante (Hostinger va detrás de Cloudflare). Solo se manda a Meta, no se guarda.
function pebai_client_ip(): string
{
    $ip = $_SERVER['HTTP_CF_CONNECTING_IP'] ?? ($_SERVER['REMOTE_ADDR'] ?? '');
    return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '';
}

// Teléfono en formato internacional sin '+', como pide Meta (9 cifras españolas → 34…).
function pebai_meta_phone(string $tel): string
{
    $d = preg_replace('/\D+/', '', $tel);
    if (strpos($d, '00') === 0) {
        $d = substr($d, 2);
    }
    if (strlen($d) === 9 && strpos('6789', $d[0]) !== false) {
        $d = '34' . $d;
    }
    return $d;
}

/*
 * Envía un evento a Meta desde el servidor. Solo para personas que aceptaron la publicidad
 * en el aviso de cookies (meta_ok). $user: telefono, email, nombre, lead_id, ip, ua, fbp, fbc.
 * El eventId es el mismo que manda el píxel desde el navegador, así Meta no lo cuenta dos veces.
 * Sin token configurado no hace nada. Devuelve true si Meta lo aceptó.
 */
function pebai_meta_event(string $event, string $eventId, string $url, array $user): bool
{
    $meta = pebai_config()['meta'] ?? [];
    $token = (string)($meta['capi_token'] ?? '');
    if ($token === '') {
        return false;
    }
    $sha = fn(string $v): string => hash('sha256', $v);
    $ud = ['country' => [$sha('es')]];
    $ph = pebai_meta_phone((string)($user['telefono'] ?? ''));
    if (strlen($ph) >= 9) {
        $ud['ph'] = [$sha($ph)];
    }
    $em = mb_strtolower(trim((string)($user['email'] ?? '')));
    if ($em !== '' && strpos($em, '@') !== false) {
        $ud['em'] = [$sha($em)];
    }
    $fn = mb_strtolower(explode(' ', trim((string)($user['nombre'] ?? '')))[0]);
    if ($fn !== '') {
        $ud['fn'] = [$sha($fn)];
    }
    if (!empty($user['lead_id'])) {
        $ud['external_id'] = [$sha('pebai-lead-' . (int)$user['lead_id'])];
    }
    foreach (['ip' => 'client_ip_address', 'ua' => 'client_user_agent', 'fbp' => 'fbp', 'fbc' => 'fbc'] as $k => $field) {
        if (!empty($user[$k])) {
            $ud[$field] = mb_substr((string)$user[$k], 0, 400);
        }
    }
    $body = [
        'data' => [[
            'event_name' => $event,
            'event_time' => time(),
            'event_id' => $eventId,
            'action_source' => 'website',
            'event_source_url' => $url,
            'user_data' => $ud,
        ]],
    ];
    if (!empty($meta['test_event_code'])) {
        $body['test_event_code'] = (string)$meta['test_event_code'];
    }
    $endpoint = 'https://graph.facebook.com/' . ($meta['api_version'] ?? 'v24.0') . '/' . ($meta['pixel_id'] ?? PEBAI_META_PIXEL_ID)
        . '/events?access_token=' . rawurlencode($token);
    $ch = curl_init($endpoint);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 8,
    ]);
    $res = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($code !== 200) {
        pebai_log('META ' . $event . ' ' . $eventId . ': HTTP ' . $code . ' ' . mb_substr((string)$res, 0, 300));
        return false;
    }
    return true;
}

// Firma corta del enlace de reserva (/reservar/?s=ID&t=FIRMA) para que nadie pueda
// asignar citas a solicitudes ajenas cambiando el número.
function pebai_booking_token(int $id): string
{
    return substr(hash_hmac('sha256', 'reservar|' . $id, pebai_config()['salt'] ?? 'pebai'), 0, 12);
}

function pebai_booking_url(int $id): string
{
    return 'https://pebaisystems.es/reservar/?s=' . $id . '&t=' . pebai_booking_token($id);
}

function h($s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function pebai_fecha(string $datetime): string
{
    $ts = strtotime($datetime);
    $dias = ['domingo', 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado'];
    return ucfirst($dias[(int)date('w', $ts)]) . ' ' . date('d/m/Y · H:i', $ts);
}

function pebai_phone_digits(string $tel): string
{
    $d = preg_replace('/\D+/', '', $tel);
    if (strlen($d) === 9) {
        $d = '34' . $d; // número español sin prefijo
    }
    return $d;
}

/* --------------------------------------------------------------- Citas --- */

/**
 * Crea o actualiza una cita por su uid de Cal.com. Solo sobrescribe los campos que llegan
 * con valor, así el webhook y la página de reserva pueden completar la misma fila en cualquier orden.
 */
function pebai_cita_save(string $uid, array $f): ?array
{
    if ($uid === '') {
        return null;
    }
    $db = pebai_db();
    $now = date('Y-m-d H:i:s');
    $q = $db->prepare('SELECT * FROM citas WHERE uid = ?');
    $q->execute([$uid]);
    $row = $q->fetch();
    $allowed = ['lead_id', 'inicio', 'fin', 'nombre', 'email', 'meet_url', 'estado', 'telefono'];
    $data = [];
    foreach ($allowed as $k) {
        if (isset($f[$k]) && $f[$k] !== '' && $f[$k] !== 0) {
            $data[$k] = $f[$k];
        }
    }
    if ($row) {
        if (!empty($row['lead_id'])) {
            unset($data['lead_id']);  // una cita ya unida no cambia de solicitud
        }
        if ($data) {
            $set = implode(', ', array_map(fn($k) => "$k = ?", array_keys($data)));
            $db->prepare("UPDATE citas SET $set, updated_at = ? WHERE uid = ?")
                ->execute(array_merge(array_values($data), [$now, $uid]));
        }
    } else {
        $data += ['uid' => $uid, 'created_at' => $now, 'updated_at' => $now];
        $cols = array_keys($data);
        $db->prepare('INSERT INTO citas (' . implode(',', $cols) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')')
            ->execute(array_values($data));
    }
    $q->execute([$uid]);
    $cita = $q->fetch();
    if ($cita && !empty($cita['lead_id'])) {
        pebai_cita_sync_lead($cita);
    }
    return $cita ?: null;
}

/** Refleja la cita en la solicitud (estado y datos visibles en el panel). */
function pebai_cita_sync_lead(array $cita): void
{
    $db = pebai_db();
    $q = $db->prepare('SELECT estado, cita_uid FROM leads WHERE id = ?');
    $q->execute([(int)$cita['lead_id']]);
    $lead = $q->fetch();
    if (!$lead) {
        return;
    }
    $now = date('Y-m-d H:i:s');
    $leadId = (int)$cita['lead_id'];
    if ($cita['estado'] === 'reservada' && $lead['cita_uid'] !== $cita['uid']) {
        pebai_evento($leadId, $lead['cita_uid'] === '' ? 'reserva' : 'reprogramada', (string)$cita['inicio']);
    } elseif ($cita['estado'] === 'cancelada' && $lead['cita_uid'] === $cita['uid']) {
        pebai_evento($leadId, 'cancelada', (string)$cita['inicio']);
    }
    if ($cita['estado'] === 'reservada') {
        // Una sesión ya hecha o un cliente no vuelven atrás por una cita nueva
        $estado = in_array($lead['estado'], ['sesion', 'cliente'], true) ? $lead['estado'] : 'cita';
        $db->prepare('UPDATE leads SET estado = ?, cita_uid = ?, cita_inicio = ?, cita_fin = ?, cita_estado = ?,
                      cliente_nombre = CASE WHEN ? <> "" THEN ? ELSE cliente_nombre END,
                      cliente_email = CASE WHEN ? <> "" THEN ? ELSE cliente_email END, updated_at = ? WHERE id = ?')
            ->execute([$estado, $cita['uid'], $cita['inicio'], $cita['fin'], 'reservada',
                       $cita['nombre'], $cita['nombre'], $cita['email'], $cita['email'], $now, (int)$cita['lead_id']]);
    } elseif ($cita['estado'] === 'cancelada' && $lead['cita_uid'] === $cita['uid']) {
        $estado = $lead['estado'] === 'cita' ? 'contactado' : $lead['estado'];
        $db->prepare('UPDATE leads SET estado = ?, cita_estado = ?, updated_at = ? WHERE id = ?')
            ->execute([$estado, 'cancelada', $now, (int)$cita['lead_id']]);
    }
}

/** Apunta un hito en el historial de la solicitud (auto = 1 si lo hizo el sistema). */
function pebai_evento(int $leadId, string $tipo, string $detalle = '', bool $auto = true): void
{
    if ($leadId <= 0) {
        return;
    }
    try {
        pebai_db()->prepare('INSERT INTO eventos (lead_id, ts, tipo, detalle, auto, usuario) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$leadId, date('Y-m-d H:i:s'), $tipo, mb_substr($detalle, 0, 300), $auto ? 1 : 0, pebai_quien()]);
    } catch (Throwable $e) {
        pebai_log('EVENTO: ' . $e->getMessage());
    }
}

/** Pasa la solicitud a otra fase solo si va hacia delante (nunca pisa sesión, cliente ni descartado). */
function pebai_avanzar(int $leadId, string $a, string $motivo, bool $auto = true): bool
{
    $orden = ['nuevo' => 1, 'contactado' => 2, 'cita' => 3, 'sesion' => 4, 'no_asistio' => 4, 'cliente' => 5, 'descartado' => 5];
    $db = pebai_db();
    $q = $db->prepare('SELECT estado FROM leads WHERE id = ?');
    $q->execute([$leadId]);
    $actual = $q->fetchColumn();
    if ($actual === false || ($orden[$actual] ?? 0) >= ($orden[$a] ?? 0)) {
        return false;
    }
    $db->prepare('UPDATE leads SET estado = ?, updated_at = ? WHERE id = ?')->execute([$a, date('Y-m-d H:i:s'), $leadId]);
    pebai_evento($leadId, $a, $motivo, $auto);
    return true;
}

/**
 * Fase 4 automática: cuando termina una sesión reservada que nadie ha marcado, la cita queda
 * "asistencia = auto" y la solicitud pasa a "Sesión hecha". El equipo puede corregirlo con
 * "No se presentó". La llaman el cron de recordatorios y el panel al cargar datos.
 */
function pebai_auto_sesiones(): int
{
    $db = pebai_db();
    $n = 0;
    $q = $db->query("SELECT uid, lead_id, inicio, fin FROM citas WHERE estado = 'reservada' AND asistencia = '' AND lead_id > 0");
    foreach ($q->fetchAll() as $c) {
        $fin = strtotime($c['fin'] ?: '') ?: (strtotime($c['inicio']) + 25 * 60);
        if (!$fin || $fin > time()) {
            continue;
        }
        $db->prepare("UPDATE citas SET asistencia = 'auto', updated_at = ? WHERE uid = ? AND asistencia = ''")
            ->execute([date('Y-m-d H:i:s'), $c['uid']]);
        pebai_avanzar((int)$c['lead_id'], 'sesion', 'La hora de la sesión ya pasó');
        $n++;
    }
    return $n;
}

/**
 * Busca la solicitud de una reserva hecha sin el enlace del panel. Solo devuelve una si hay un
 * único candidato claro: mismo teléfono, mismo email de una cita anterior, o mismo nombre en una
 * solicitud reciente sin cita. Devuelve [id, motivo] o [0, ''].
 */
function pebai_match_lead(string $telefono, string $email, string $nombre): array
{
    $db = pebai_db();
    $dig = substr(preg_replace('/\D+/', '', $telefono), -9);
    if (strlen($dig) === 9) {
        $ids = [];
        foreach ($db->query("SELECT id, telefono FROM leads WHERE estado NOT IN ('cliente','descartado') ORDER BY id DESC LIMIT 500") as $r) {
            if (substr(preg_replace('/\D+/', '', $r['telefono']), -9) === $dig) {
                $ids[] = (int)$r['id'];
            }
        }
        if (count($ids) === 1) {
            return [$ids[0], 'teléfono'];
        }
    }
    if ($email !== '') {
        $q = $db->prepare('SELECT DISTINCT lead_id FROM citas WHERE lead_id > 0 AND lower(email) = lower(?)');
        $q->execute([$email]);
        $ids = $q->fetchAll(PDO::FETCH_COLUMN);
        if (count($ids) === 1) {
            return [(int)$ids[0], 'email'];
        }
    }
    $norm = function (string $s): string {
        $s = mb_strtolower(trim($s));
        $s = strtr($s, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);
        return preg_replace('/\s+/', ' ', $s);
    };
    $n = $norm($nombre);
    if ($n !== '') {
        $q = $db->prepare("SELECT id, nombre FROM leads WHERE estado IN ('nuevo','contactado') AND cita_uid = '' AND created_at >= ?");
        $q->execute([date('Y-m-d H:i:s', time() - 45 * 86400)]);
        $ids = [];
        foreach ($q->fetchAll() as $r) {
            $ln = $norm($r['nombre']);
            // "Laura" en el formulario y "Laura Gómez" en Cal.com cuentan como la misma persona
            if ($ln !== '' && ($ln === $n || strpos($n . ' ', $ln . ' ') === 0)) {
                $ids[] = (int)$r['id'];
            }
        }
        if (count($ids) === 1) {
            return [$ids[0], 'nombre'];
        }
    }
    return [0, ''];
}

/* ---------------------------------------------------------------- SMTP --- */

function pebai_smtp_send(string $to, string $subject, string $html, string $text, ?string $fromName = null): void
{
    $cfg = pebai_config()['smtp'];
    $fromName = $fromName ?? $cfg['from_name'];
    $fp = @stream_socket_client('ssl://' . $cfg['host'] . ':' . $cfg['port'], $errno, $errstr, 15);
    if (!$fp) {
        throw new RuntimeException("SMTP connect: $errstr ($errno)");
    }
    stream_set_timeout($fp, 15);

    $read = function () use ($fp): string {
        $data = '';
        while (($line = fgets($fp, 515)) !== false) {
            $data .= $line;
            if (strlen($line) < 4 || $line[3] === ' ') {
                break;
            }
        }
        return $data;
    };
    $cmd = function (?string $line, array $okCodes) use ($fp, $read): void {
        if ($line !== null) {
            fwrite($fp, $line . "\r\n");
        }
        $resp = $read();
        if (!in_array((int)substr($resp, 0, 3), $okCodes, true)) {
            throw new RuntimeException('SMTP ' . ($line === null ? 'greeting' : (preg_match('/^(EHLO|AUTH|MAIL|RCPT|DATA|QUIT)\b/', $line, $v) ? $v[1] : 'datos'))   /* nunca la línea: puede llevar la contraseña */ . ': ' . trim($resp));
        }
    };

    $boundary = 'pebai_' . bin2hex(random_bytes(8));
    $from = $cfg['user'];
    $headers = [
        'Date: ' . date('r'),
        'From: =?UTF-8?B?' . base64_encode($fromName) . '?= <' . $from . '>',
        'Reply-To: <' . $from . '>',
        'To: <' . $to . '>',
        'Subject: =?UTF-8?B?' . base64_encode($subject) . '?=',
        'Message-ID: <' . bin2hex(random_bytes(12)) . '@pebaisystems.es>',
        'MIME-Version: 1.0',
        'Content-Type: multipart/alternative; boundary="' . $boundary . '"',
    ];
    $body = implode("\r\n", $headers) . "\r\n\r\n"
        . "--$boundary\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
        . chunk_split(base64_encode($text)) . "\r\n"
        . "--$boundary\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
        . chunk_split(base64_encode($html)) . "\r\n"
        . "--$boundary--\r\n";

    try {
        $cmd(null, [220]);
        $cmd('EHLO pebaisystems.es', [250]);
        $cmd('AUTH LOGIN', [334]);
        $cmd(base64_encode($cfg['user']), [334]);
        $cmd(base64_encode($cfg['pass']), [235]);
        $cmd('MAIL FROM:<' . $from . '>', [250]);
        $cmd('RCPT TO:<' . $to . '>', [250, 251]);
        $cmd('DATA', [354]);
        // base64 nunca produce una línea con solo "." pero se escapa por seguridad
        $cmd(preg_replace('/^\./m', '..', $body) . "\r\n.", [250]);
        fwrite($fp, "QUIT\r\n");
    } finally {
        fclose($fp);
    }
}

/* ------------------------------------------------------ Plantilla común --- */

const PEBAI_EMAIL_ASSETS = 'https://pebaisystems.es/brand/email/';
const PEBAI_EMAIL_V = '?v=2';

/**
 * Esqueleto de todos los emails de PEBAI: tarjeta blanca con el logo (PNG con fondo blanco opaco,
 * se lee igual en modo claro y oscuro), una franja con los colores de la marca, cuerpo y pie.
 * $body son filas <tr> ya montadas.
 */
function pebai_email_shell(string $title, string $preheader, string $body, string $footer): string
{
    $font = "-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif";
    return '<!doctype html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<meta name="color-scheme" content="light"><meta name="supported-color-schemes" content="light"><title>' . h($title) . '</title></head>'
        . '<body style="margin:0;padding:0;background:#EEF0F4;font-family:' . $font . ';-webkit-text-size-adjust:100%">'
        . '<div style="display:none;max-height:0;overflow:hidden;opacity:0;color:#EEF0F4">' . h($preheader) . '</div>'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" bgcolor="#EEF0F4" style="background:#EEF0F4"><tr><td align="center" style="padding:28px 12px">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" bgcolor="#FFFFFF" style="max-width:560px;background:#FFFFFF;border-radius:18px;overflow:hidden">'
        . '<tr><td style="padding:26px 30px 22px"><img src="' . PEBAI_EMAIL_ASSETS . 'logo-email.png' . PEBAI_EMAIL_V . '" width="140" height="41" alt="PEBAI Systems" style="display:block;border:0"></td></tr>'
        . '<tr><td style="padding:0;font-size:0;line-height:0"><table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr>'
        . '<td width="50%" height="3" bgcolor="#B7FF3C" style="background:#B7FF3C;font-size:0;line-height:0">&nbsp;</td>'
        . '<td width="50%" height="3" bgcolor="#594AF7" style="background:#594AF7;font-size:0;line-height:0">&nbsp;</td>'
        . '</tr></table></td></tr>'
        . $body
        . '<tr><td style="padding:18px 30px 22px;border-top:1px solid #EEF0F4;color:#9AA0AE;font-size:12px;line-height:1.6">' . $footer . '</td></tr>'
        . '</table></td></tr></table></body></html>';
}

/** Etiqueta pequeña y título grande. */
function pebai_email_title(string $kicker, string $title, string $sub = ''): string
{
    return '<tr><td style="padding:28px 30px 0">'
        . '<div style="font-size:11px;font-weight:800;letter-spacing:.16em;color:#594AF7;text-transform:uppercase">' . h($kicker) . '</div>'
        . '<div style="margin-top:8px;font-size:26px;line-height:1.2;font-weight:800;color:#0B0F14">' . h($title) . '</div>'
        . ($sub !== '' ? '<div style="margin-top:8px;font-size:15px;line-height:1.55;color:#5B6172">' . $sub . '</div>' : '')
        . '</td></tr>';
}

/** Botón (tabla para que Outlook respete el fondo), con icono PNG opcional. */
function pebai_email_button(string $href, string $label, string $bg = '#0B0F14', string $icon = ''): string
{
    $img = $icon !== ''
        ? '<img src="' . PEBAI_EMAIL_ASSETS . $icon . PEBAI_EMAIL_V . '" width="20" height="20" alt="" style="display:inline-block;vertical-align:middle;border:0;margin-right:10px">'
        : '';
    return '<table role="presentation" cellpadding="0" cellspacing="0" style="display:inline-table;margin:0 8px 8px 0"><tr>'
        . '<td bgcolor="' . $bg . '" style="background:' . $bg . ';border-radius:12px">'
        . '<a href="' . h($href) . '" style="display:inline-block;padding:14px 24px;color:#FFFFFF;text-decoration:none;font-weight:700;font-size:15px;line-height:20px">'
        . $img . '<span style="vertical-align:middle">' . h($label) . '</span></a>'
        . '</td></tr></table>';
}

/** Fila con icono en cuadrado lila + texto (ficha de la cita). */
function pebai_email_icon_row(string $icon, string $label, string $value, bool $last = false): string
{
    $border = $last ? '' : 'border-bottom:1px solid #EEF0F4;';
    return '<tr><td width="56" valign="middle" style="padding:12px 0;' . $border . '">'
        . '<img src="' . PEBAI_EMAIL_ASSETS . 'ic-' . $icon . '-tile.png' . PEBAI_EMAIL_V . '" width="40" height="40" alt="" style="display:block;border:0"></td>'
        . '<td valign="middle" style="padding:12px 0;' . $border . '">'
        . '<div style="font-size:12px;color:#9AA0AE">' . h($label) . '</div>'
        . '<div style="margin-top:2px;font-size:16px;font-weight:700;color:#0B0F14">' . h($value) . '</div></td></tr>';
}

/* ------------------------------------------------------- Email del lead --- */

/**
 * Aviso al equipo: solo la empresa y un botón al panel (allí está toda la ficha).
 * Sin imágenes: el webmail de Hostinger bloquea las externas y enseña las incrustadas como adjuntos.
 */
const PEBAI_DECISOR = ['si' => 'Sí, decide quien escribe', 'varios' => 'Lo deciden entre varios', 'otro' => 'Lo decide otra persona', 'no' => 'No'];

/** Filas «Lo que les quita tiempo / Web / ¿Decide?» del email de una solicitud. */
function pebai_lead_email_bloque(array $lead): string
{
    $filas = [];
    if (($lead['tipo'] ?? '') === 'contacto' && ($lead['objetivo'] ?? '') !== '') {
        $filas[] = ['Mensaje', nl2br(h($lead['objetivo']))];
    }
    if (($lead['problema'] ?? '') !== '') {
        $filas[] = ['Lo que les quita tiempo', h($lead['problema'])];
    }
    if (($lead['web'] ?? '') !== '') {
        $filas[] = ['Web', '<a href="' . h($lead['web']) . '" style="color:#594AF7">' . h(preg_replace('~^https?://|/$~', '', $lead['web'])) . '</a> <span style="color:#9AA0AE">· análisis en marcha, sale en el panel</span>'];
    } elseif (($lead['problema'] ?? '') !== '') {   // solo el formulario nuevo pregunta la web
        $filas[] = ['Web', 'No tienen web'];
    }
    if (($lead['decisor'] ?? '') !== '') {
        $filas[] = ['¿Decide?', PEBAI_DECISOR[$lead['decisor']] ?? $lead['decisor']];
    }
    if (!$filas) {
        return '';
    }
    $out = '<tr><td style="padding:22px 30px 0">';
    foreach ($filas as [$k, $v]) {
        $out .= '<div style="margin-top:10px;font-size:12px;font-weight:700;letter-spacing:.06em;text-transform:uppercase;color:#9AA0AE">' . h($k) . '</div>'
              . '<div style="margin-top:3px;font-size:15px;line-height:1.45;color:#0B0F14">' . $v . '</div>';
    }
    return $out . '</td></tr>';
}

function pebai_lead_email(array $lead, int $id): array
{
    $qualified = $lead['opcion'] === 'A';
    $contacto = ($lead['tipo'] ?? '') === 'contacto';
    $panel = 'https://panel.pebaisystems.es/?id=' . $id;
    $font = "-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif";
    $etiqueta = $contacto ? 'Contacto (botón «Contactar»)' : ($qualified ? 'Con presupuesto' : 'Explorando');
    $punto = $contacto ? '#594AF7' : ($qualified ? '#7BC21A' : '#9AA0AE');
    $canal = PEBAI_CANALES[$lead['canal_dueno'] ?? ''][0] ?? '';

    $html = '<!doctype html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<meta name="color-scheme" content="light"><title>Nueva solicitud</title></head>'
        . '<body style="margin:0;padding:0;background:#F2F3F6;font-family:' . $font . '">'
        . '<div style="display:none;max-height:0;overflow:hidden;opacity:0">' . h($lead['empresa'] . ' · ' . $etiqueta) . '</div>'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" bgcolor="#F2F3F6" style="background:#F2F3F6">'
        . '<tr><td align="center" style="padding:32px 14px">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" bgcolor="#FFFFFF" style="max-width:480px;background:#FFFFFF;border:1px solid #E4E6EC;border-radius:14px">'
        // Marca en texto, con los colores del logo
        . '<tr><td style="padding:26px 30px 0">'
        . '<table role="presentation" cellpadding="0" cellspacing="0"><tr>'
        . '<td width="6" height="18" bgcolor="#B7FF3C" style="background:#B7FF3C;font-size:0;line-height:0">&nbsp;</td>'
        . '<td width="3" style="font-size:0;line-height:0">&nbsp;</td>'
        . '<td width="6" height="18" bgcolor="#594AF7" style="background:#594AF7;font-size:0;line-height:0">&nbsp;</td>'
        . '<td style="padding-left:10px;font-size:15px;font-weight:800;letter-spacing:.12em;color:#0B0F14">PEBAI'
        . '<span style="font-weight:600;color:#9AA0AE"> SYSTEMS</span></td>'
        . '</tr></table></td></tr>'
        // Aviso
        . '<tr><td style="padding:28px 30px 0">'
        . '<div style="font-size:12px;font-weight:700;letter-spacing:.14em;text-transform:uppercase;color:#594AF7">' . ($contacto ? 'Nuevo contacto' : 'Nueva solicitud') . '</div>'
        . '<div style="margin-top:8px;font-size:24px;line-height:1.25;font-weight:800;color:#0B0F14">' . h($lead['empresa']) . '</div>'
        . '<div style="margin-top:10px;font-size:14px;color:#5B6172">'
        . '<span style="color:' . $punto . ';font-size:16px">&#9679;</span>&nbsp;' . h($etiqueta) . ' &middot; ' . h(pebai_fecha($lead['created_at'])) . '</div>'
        . ($canal !== '' ? '<div style="margin-top:4px;font-size:14px;color:#5B6172">Canal: <b style="color:#0B0F14">' . h($canal) . '</b>'
            . (!empty($lead['canal_revisar']) ? ' <span style="color:#C2410C;font-weight:700">&middot; revisar</span>' : '') . '</div>' : '')
        . '</td></tr>'
        // Lo que nos cuenta (formulario de diagnóstico de 5 pasos, 29/10/2026)
        . pebai_lead_email_bloque($lead)
        // Botón
        . '<tr><td style="padding:26px 30px 30px">'
        . '<table role="presentation" cellpadding="0" cellspacing="0"><tr><td bgcolor="#0B0F14" style="background:#0B0F14;border-radius:10px">'
        . '<a href="' . h($panel) . '" style="display:inline-block;padding:14px 26px;font-size:15px;font-weight:700;color:#FFFFFF;text-decoration:none">Ver en el panel &rarr;</a>'
        . '</td></tr></table></td></tr>'
        . '</table>'
        . '<div style="max-width:480px;padding:14px 0 0;font-size:12px;color:#9AA0AE">Solicitud #' . $id . ' &middot; pebaisystems.es</div>'
        . '</td></tr></table></body></html>';

    $text = "Nueva solicitud: {$lead['empresa']} ($etiqueta)\n"
        . (($lead['problema'] ?? '') !== '' ? "Lo que les quita tiempo: {$lead['problema']}\n" : '')
        . (($lead['web'] ?? '') !== '' ? "Web: {$lead['web']} (análisis en marcha, sale en el panel)\n" : '')
        . (($lead['decisor'] ?? '') !== '' ? 'Decide: ' . (PEBAI_DECISOR[$lead['decisor']] ?? $lead['decisor']) . "\n" : '')
        . ($canal !== '' ? "Canal: $canal" . (!empty($lead['canal_revisar']) ? ' (revisar)' : '') . "\n" : '')
        . "\nVer en el panel: $panel\n";
    $subject = ($contacto ? 'Nuevo contacto: ' : 'Nueva solicitud: ') . $lead['empresa'] . ($qualified ? ' · con presupuesto' : '');

    return [$subject, $html, $text];
}

/* ------------------------------------------- Medición propia sin cookies --- */

/*
 * Contador agregado de visitas (api/visita.php, lo llama utm.js en cada página vista).
 * Medición propia, solo estadística y agregada (guía de cookies de la AEPD, 05/2024):
 * sin IP, sin navegador, sin identificador y sin hora; solo cuántas visitas hubo cada día
 * por página, origen, dominio de procedencia y campaña. Declarado en /politica-de-cookies/.
 */
const PEBAI_VISITAS_MAX_FILAS_DIA = 3000; // tope de combinaciones nuevas por día (anti-abuso)

function pebai_visitas_tabla(PDO $db): void
{
    $db->exec('CREATE TABLE IF NOT EXISTS visitas_dia (
        fecha TEXT NOT NULL,
        path TEXT NOT NULL,
        paso TEXT NOT NULL DEFAULT "",
        origen TEXT NOT NULL DEFAULT "",
        dominio TEXT NOT NULL DEFAULT "",
        utm_source TEXT NOT NULL DEFAULT "",
        utm_medium TEXT NOT NULL DEFAULT "",
        utm_campaign TEXT NOT NULL DEFAULT "",
        visitas INTEGER NOT NULL DEFAULT 0,
        PRIMARY KEY (fecha, path, origen, dominio, utm_source, utm_medium, utm_campaign)
    )');
}

// Paso del embudo según la página (lo decide el servidor, no el navegador).
function pebai_visita_paso(string $path): string
{
    $map = ['/' => 'portada', '/consultoria-gratuita/' => 'vsl', '/diagnostico/' => 'diagnostico',
            '/formulario-completado/' => 'formulario_completado', '/reservar/' => 'reservar',
            '/confirmacion-de-llamada/' => 'confirmacion'];
    if (isset($map[$path])) {
        return $map[$path];
    }
    return strpos($path, '/t/') === 0 ? 'tarjeta' : 'otra';
}

/*
 * Origen de la visita, alineado con utm.js y pebai_canal_toque():
 * interno (navegación dentro de la web), ia, email, redes, google, bing, directo u otros.
 */
function pebai_visita_origen(string $dominio, string $src, string $med): string
{
    if ($dominio !== '' && preg_match('/(^|\.)pebaisystems\.es$/', $dominio)) {
        return 'interno';
    }
    if (preg_match('/^(chatgpt\.com|chat\.openai\.com|perplexity\.ai|gemini\.google\.com|copilot\.microsoft\.com|copilot\.com|claude\.ai)$/', $dominio)
        || preg_match('/chatgpt|openai|perplexity|gemini|copilot|claude/', $src)) {
        return 'ia';
    }
    if (preg_match('/e-?mail|newsletter|correo/', $src . ' ' . $med)
        || preg_match('/^(mail\.|webmail\.|outlook\.)/', $dominio)) {
        return 'email';
    }
    if (preg_match('/instagram|facebook|tiktok|linkedin|youtube|twitter|threads|^x$/', $src)
        || preg_match('/(^|\.)(instagram\.com|facebook\.com|fb\.com|fb\.me|tiktok\.com|linkedin\.com|lnkd\.in|youtube\.com|youtu\.be|t\.co|x\.com|twitter\.com|threads\.net)$/', $dominio)) {
        return 'redes';
    }
    if ($src === 'google' || preg_match('/(^|\.)google\.[a-z]{2,3}(\.[a-z]{2})?$/', $dominio)) {
        return 'google';
    }
    if ($src === 'bing' || preg_match('/(^|\.)bing\.com$/', $dominio)) {
        return 'bing';
    }
    if ($dominio === '' && $src === '') {
        return 'directo';
    }
    return 'otros';
}

// Suma una visita a la fila agregada del día. Devuelve false si se descarta.
function pebai_visita_contar(string $path, string $dominio, string $src, string $med, string $camp): bool
{
    $db = pebai_db();
    pebai_visitas_tabla($db);
    $fila = [date('Y-m-d'), $path, pebai_visita_origen($dominio, $src, $med), $dominio, $src, $med, $camp];
    $upd = $db->prepare('UPDATE visitas_dia SET visitas = visitas + 1
        WHERE fecha = ? AND path = ? AND origen = ? AND dominio = ? AND utm_source = ? AND utm_medium = ? AND utm_campaign = ?');
    $upd->execute($fila);
    if ($upd->rowCount() > 0) {
        return true;
    }
    $q = $db->prepare('SELECT COUNT(*) FROM visitas_dia WHERE fecha = ?');
    $q->execute([$fila[0]]);
    if ((int)$q->fetchColumn() >= PEBAI_VISITAS_MAX_FILAS_DIA) {
        return false;
    }
    $ins = $db->prepare('INSERT INTO visitas_dia (fecha, path, origen, dominio, utm_source, utm_medium, utm_campaign, paso, visitas)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1)
        ON CONFLICT (fecha, path, origen, dominio, utm_source, utm_medium, utm_campaign) DO UPDATE SET visitas = visitas + 1');
    $ins->execute(array_merge($fila, [pebai_visita_paso($path)]));
    return true;
}

/*
 * Lectura para el panel: visitas entre dos fechas (YYYY-MM-DD, incluidas) agrupadas por los campos pedidos.
 * Ej.: pebai_visitas_resumen('2026-10-01', '2026-10-31', ['origen'])  → [['origen' => 'ia', 'visitas' => 12], ...]
 *      pebai_visitas_resumen($desde, $hasta, ['paso', 'origen'], true) → solo entradas (sin navegación interna)
 */
function pebai_visitas_resumen(string $desde, string $hasta, array $por = ['fecha', 'origen'], bool $soloEntradas = false): array
{
    $validos = ['fecha', 'path', 'paso', 'origen', 'dominio', 'utm_source', 'utm_medium', 'utm_campaign'];
    $por = array_values(array_intersect($por, $validos)) ?: ['fecha'];
    $cols = implode(', ', $por);
    $db = pebai_db();
    pebai_visitas_tabla($db);
    $q = $db->prepare("SELECT $cols, SUM(visitas) AS visitas FROM visitas_dia
        WHERE fecha BETWEEN ? AND ?" . ($soloEntradas ? " AND origen <> 'interno'" : '') . "
        GROUP BY $cols ORDER BY $cols");
    $q->execute([$desde, $hasta]);
    return $q->fetchAll();
}
