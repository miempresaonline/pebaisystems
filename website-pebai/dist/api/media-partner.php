<?php
/*
 * PEBAI Media · solicitud de Media Partner desde media.pebaisystems.es/partner/ (23/12/2026).
 *   POST ev=paso&paso=N&origen=… → suma 1 a ese paso (sin cookies ni identificadores), responde 204
 *   POST JSON                    → valida, guarda, avisa al panel y manda el email al equipo
 */
require __DIR__ . '/_partner_lib.php';
require __DIR__ . '/_media_lib.php';

$origen = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origen === 'https://media.pebaisystems.es') {
    header('Access-Control-Allow-Origin: ' . $origen);
    header('Vary: Origin');
    header('Access-Control-Allow-Methods: POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type');
}
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');

function mp_responder(int $code, array $payload): void
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    mp_responder(405, ['ok' => false, 'error' => 'Método no permitido']);
}

if (($_POST['ev'] ?? '') === 'paso') {
    http_response_code(204);
    $paso = (int)($_POST['paso'] ?? -1);
    $ua = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
    if ($paso >= 0 && $paso <= 5 && $ua !== '' && !preg_match('/bot|crawl|spider|slurp|preview|headless|lighthouse|facebookexternalhit/i', $ua)) {
        try {
            pebai_mp_paso($paso, pebai_mp_origen(is_string($_POST['origen'] ?? null) ? $_POST['origen'] : ''));
        } catch (Throwable $e) {
            pebai_log('PARTNER paso: ' . $e->getMessage());
        }
    }
    exit;
}

$raw = file_get_contents('php://input');
if (strlen($raw) > 8000) {
    mp_responder(413, ['ok' => false, 'error' => 'Demasiados datos']);
}
$d = json_decode($raw, true);
if (!is_array($d)) {
    mp_responder(400, ['ok' => false, 'error' => 'Datos no válidos']);
}
// Trampas anti-bots: campo oculto relleno, sin ningún toque o enviado en menos de 2,5 s. Se responde «ok» para no dar pistas.
if (!empty($d['website']) || empty($d['h']) || (int)($d['t'] ?? 0) < 2500) {
    mp_responder(200, ['ok' => true]);
}
$str = static function ($v, int $max): string {
    $v = is_scalar($v) ? trim((string)$v) : '';
    return mb_substr((string)preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $v), 0, $max);
};
$nombre = $str($d['nombre'] ?? '', 80);
$fallo = media_filtro_nombre($nombre);
if ($fallo !== '') {
    mp_responder(422, ['ok' => false, 'campo' => 'nom', 'error' => $fallo]);
}
$telefono = pebai_mp_telefono($str($d['telefono'] ?? '', 30));
if ($telefono === '') {
    mp_responder(422, ['ok' => false, 'campo' => 'tel', 'error' => 'Revisa el número: le faltan o le sobran cifras.']);
}
if (($d['ok'] ?? false) !== true) {
    mp_responder(422, ['ok' => false, 'campo' => 'ok', 'error' => 'Marca la casilla para poder enviarlo.']);
}
$negocios = array_slice(array_values(array_filter((array)($d['negocios'] ?? []), static fn($k) => is_string($k) && isset(PEBAI_MP_TIPOS[$k]))), 0, 3);
$relacion = $negocios && is_string($d['relacion'] ?? null) && isset(PEBAI_MP_RELACION[$d['relacion']]) ? $d['relacion'] : '';
$trato = $negocios && is_string($d['trato'] ?? null) && isset(PEBAI_MP_TRATO[$d['trato']]) ? $d['trato'] : '';
$primero = in_array($d['primero'] ?? '', $negocios, true) ? $d['primero'] : '';
$mensaje = $negocios ? $str($d['mensaje'] ?? '', 500) : '';
$encaje = pebai_mp_encaje($negocios, $relacion, $trato);
$ip = pebai_ip_hash();

try {
    $db = pebai_mp_db();
    $q = $db->prepare('SELECT COUNT(*) FROM mp_solicitudes WHERE ip_hash = ? AND created_at >= ?');
    $q->execute([$ip, date('Y-m-d H:i:s', time() - 600)]);
    if ((int)$q->fetchColumn() >= 5) {
        mp_responder(429, ['ok' => false, 'error' => 'Demasiados envíos seguidos. Prueba en unos minutos.']);
    }
    // El mismo WhatsApp no se apunta dos veces. Si aún no se le ha escrito y vuelve con mejores respuestas, se actualizan.
    $q = $db->prepare('SELECT id, estado, encaje FROM mp_solicitudes WHERE telefono = ? ORDER BY id DESC LIMIT 1');
    $q->execute([$telefono]);
    $previa = $q->fetch() ?: null;
    $q->closeCursor();
    if ($previa) {
        if ($previa['estado'] === 'nuevo' && $encaje >= (int)$previa['encaje']) {
            $db->prepare('UPDATE mp_solicitudes SET negocios = ?, relacion = ?, trato = ?, primero = ?, mensaje = ?, encaje = ? WHERE id = ?')
                ->execute([implode(',', $negocios), $relacion, $trato, $primero, $mensaje, $encaje, $previa['id']]);
        }
        mp_responder(200, ['ok' => true]);
    }
    $db->prepare('INSERT INTO mp_solicitudes (created_at, nombre, telefono, negocios, relacion, trato, primero, mensaje, encaje, origen, ip_hash) VALUES (?,?,?,?,?,?,?,?,?,?,?)')
        ->execute([date('Y-m-d H:i:s'), $nombre, $telefono, implode(',', $negocios), $relacion, $trato, $primero, $mensaje, $encaje, pebai_mp_origen($str($d['origen'] ?? '', 40)), $ip]);
    $id = (int)$db->lastInsertId();
} catch (Throwable $e) {
    pebai_log('PARTNER db: ' . $e->getMessage());
    mp_responder(500, ['ok' => false, 'error' => 'No se ha podido guardar.']);
}

header('Content-Type: application/json; charset=utf-8');
media_responder_ya(['ok' => true]);

$tipos = $negocios ? implode(', ', array_map(static fn($k) => PEBAI_MP_TIPOS[$k], $negocios)) : 'Ninguno todavía';
try {
    require_once __DIR__ . '/_avisos_lib.php';
    pebai_aviso('growth', 'Media Partner: ' . $nombre, 'Encaje ' . $encaje . ' de 9 · ' . $tipos, 'pagina:growth', 'mp:' . $id);
} catch (Throwable $e) {
    pebai_log('PARTNER aviso: ' . $e->getMessage());
}
try {
    $fila = static fn(string $t, string $v) => '<tr><td style="padding:9px 0;border-bottom:1px solid #EEF0F4;font-size:13px;color:#6B7280;width:38%">' . h($t) . '</td><td style="padding:9px 0;border-bottom:1px solid #EEF0F4;font-size:14px;color:#0B0F14;font-weight:600">' . h($v) . '</td></tr>';
    $cuerpo = pebai_email_title('Media Partner', $nombre . ' quiere ser Media Partner', $mensaje !== '' ? '«' . h($mensaje) . '»' : 'Aún no tiene un negocio en mente.')
        . '<tr><td style="padding:18px 30px 6px"><table role="presentation" width="100%" cellpadding="0" cellspacing="0">'
        . $fila('WhatsApp', $telefono) . $fila('Negocios que conoce', $tipos) . $fila('De qué los conoce', PEBAI_MP_RELACION[$relacion] ?? '—')
        . $fila('Habla con negocios', PEBAI_MP_TRATO[$trato] ?? '—') . $fila('Encaje', $encaje . ' de 9')
        . '</table></td></tr><tr><td style="padding:16px 30px 26px">' . pebai_email_button('https://panel.pebaisystems.es/?tab=growth', 'Ver en el panel') . '</td></tr>';
    $html = pebai_email_shell('Nueva solicitud de Media Partner', $nombre . ' quiere ser Media Partner', $cuerpo, 'Formulario media.pebaisystems.es/partner/ · solicitud #' . $id);
    pebai_smtp_send(pebai_config()['notify_to'], 'Media Partner: ' . $nombre, $html, "Media Partner: $nombre\nWhatsApp: $telefono\nNegocios: $tipos\nMensaje: $mensaje\nEncaje: $encaje de 9");
} catch (Throwable $e) {
    pebai_log('PARTNER email (' . $id . '): ' . $e->getMessage());
}
