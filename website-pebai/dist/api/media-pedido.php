<?php
/*
 * PEBAI Media · alta de un pack desde media.pebaisystems.es/alta.html (16/12/2026).
 *   accion=pedido → guarda el pedido como «reservado», avisa al equipo y devuelve id + clave para la bienvenida.
 *                    Con Stripe encendido devuelve además «pago», la página de pago (quien lo marca pagado es stripe-webhook.php).
 *   accion=marca  → la página de bienvenida guarda los datos de marca (id + clave).
 * El precio se calcula aquí con MEDIA_PACKS / MEDIA_EXTRAS, nunca con lo que mande el navegador.
 */
require __DIR__ . '/_stripe_lib.php';

$origen = $_SERVER['HTTP_ORIGIN'] ?? '';
if (in_array($origen, ['https://media.pebaisystems.es', 'https://pebaisystems.es'], true)) {
    header('Access-Control-Allow-Origin: ' . $origen);
    header('Vary: Origin');
    header('Access-Control-Allow-Methods: POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type');
}
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');

function media_responder(int $code, array $payload): void
{
    http_response_code($code);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    media_responder(204, []);
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    media_responder(405, ['ok' => false, 'error' => 'Método no permitido']);
}
$raw = file_get_contents('php://input');
if (strlen($raw) > 12000) {
    media_responder(413, ['ok' => false, 'error' => 'Demasiados datos']);
}
$d = json_decode($raw, true);
if (!is_array($d)) {
    media_responder(400, ['ok' => false, 'error' => 'Datos no válidos']);
}
$str = function ($v, int $max = 200): string {
    $v = is_scalar($v) ? trim((string)$v) : '';
    $v = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $v);
    return mb_substr($v, 0, $max);
};

try {
    $db = media_db_init();
} catch (Throwable $e) {
    pebai_log('MEDIA db: ' . $e->getMessage());
    media_responder(500, ['ok' => false, 'error' => 'No hemos podido guardarlo. Escríbenos por WhatsApp y lo hacemos contigo.']);
}

$accion = $d['accion'] ?? 'pedido';

/* ---------------------------------------------------------- datos de marca */
if ($accion === 'marca') {
    $id = (int)($d['id'] ?? 0);
    $clave = $str($d['k'] ?? '', 64);
    $q = $db->prepare('SELECT clave, marca FROM media_pedidos WHERE id = ?');
    $q->execute([$id]);
    $fila = $q->fetch(PDO::FETCH_ASSOC);
    if (!$fila || $clave === '' || !hash_equals($fila['clave'], $clave)) {
        media_responder(403, ['ok' => false, 'error' => 'Enlace no válido']);
    }
    $colores = [];
    foreach ((array)($d['colores'] ?? []) as $c) {
        if (is_string($c) && preg_match('/^#[0-9a-fA-F]{6}$/', $c)) {
            $colores[] = strtolower($c);
        }
    }
    $tonos = array_values(array_intersect((array)($d['tono'] ?? []), ['cercano', 'profesional', 'divertido', 'directo', 'elegante', 'tecnico']));
    $marca = [
        'web' => $str($d['web'] ?? '', 200),
        'que' => $str($d['que'] ?? '', 800),
        'cliente' => $str($d['cliente'] ?? '', 500),
        'tono' => $tonos,
        'colores' => array_slice($colores, 0, 4),
        'evitar' => $str($d['evitar'] ?? '', 500),
        'ts' => date('Y-m-d H:i:s'),
    ];
    $db->prepare('UPDATE media_pedidos SET marca = ? WHERE id = ?')
        ->execute([json_encode($marca, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $id]);
    try {
        require_once __DIR__ . '/_avisos_lib.php';
        pebai_aviso('solicitud', 'Media: datos de marca recibidos', $marca['web'] ?: 'Pedido ' . $id, 'media:' . $id, 'media-marca:' . $id);
    } catch (Throwable $e) {
    }
    media_responder(200, ['ok' => true]);
}

/* ------------------------------------------------------------------ pedido */
// Trampas anti-bots: campo oculto relleno, sin ningún toque humano o enviado en menos de 2,5 s.
// Se responde «ok» para que el bot no sepa que se le ha parado.
if (!empty($d['website']) || empty($d['h']) || (int)($d['t'] ?? 0) < 2500) {
    media_responder(200, ['ok' => true, 'id' => 0, 'k' => '']);
}
$pack = $d['pack'] ?? '';
if (!isset(MEDIA_PACKS[$pack])) {
    media_responder(422, ['ok' => false, 'error' => 'Elige un pack.']);
}
$extras = [];
foreach ((array)($d['extras'] ?? []) as $e) {
    if (is_string($e) && isset(MEDIA_EXTRAS[$e]) && in_array($pack, MEDIA_EXTRAS[$e][2], true) && !in_array($e, $extras, true)) {
        $extras[] = $e;
    }
}
$nombre = $str($d['nombre'] ?? '', 120);
$empresa = $str($d['empresa'] ?? '', 120);
$whatsapp = $str($d['whatsapp'] ?? '', 30);
$email = $str($d['email'] ?? '', 160);
foreach ([media_filtro_nombre($nombre), media_filtro_empresa($empresa), media_filtro_whatsapp($whatsapp), media_filtro_email($email)] as $fallo) {
    if ($fallo !== '') {
        media_responder(422, ['ok' => false, 'error' => $fallo]);
    }
}
$email = mb_strtolower($email);
if (empty($d['privacidad'])) {
    media_responder(422, ['ok' => false, 'error' => 'Acepta la política de privacidad para seguir.']);
}
$maxRedes = MEDIA_PACKS[$pack][3] + (in_array('red', $extras, true) ? 1 : 0);
$redes = array_values(array_slice(array_intersect(array_keys(MEDIA_REDES), (array)($d['redes'] ?? [])), 0, $maxRedes));

// Freno: como mucho 5 pedidos por IP y hora
$ip = pebai_ip_hash();
$q = $db->prepare("SELECT COUNT(*) FROM media_pedidos WHERE ip_hash = ? AND creado > datetime('now','localtime','-1 hour')");
$q->execute([$ip]);
if ((int)$q->fetchColumn() >= 5) {
    media_responder(429, ['ok' => false, 'error' => 'Ya hemos recibido tu pedido. Te escribimos por WhatsApp.']);
}

// Con Stripe encendido se paga ahora; si no, solo se reserva
$prueba = $str($d['prueba'] ?? '', 40);
$modo = stripe_modo($prueba);
$fundador = media_plazas_libres($modo ?: 'live') > 0;

// El mismo WhatsApp en las últimas 2 semanas: no se duplica. Si dejó el pago a medias, sigue con el mismo pedido.
$movil = media_movil($whatsapp);
$q = $db->prepare("SELECT id, estado, modo, stripe_ref, stripe_sesion FROM media_pedidos WHERE estado IN ('reservado','pago_pendiente','pagado') AND modo IN (?, ?)
    AND creado > datetime('now','localtime','-14 days') AND replace(replace(replace(whatsapp,' ',''),'+',''),'-','') IN (?, ?) ORDER BY id DESC LIMIT 1");
$q->execute([$modo, $modo === 'test' ? 'test' : '', $movil, '34' . $movil]);
$previo = pebai_fila($q) ?: null;
if ($previo && ($modo === '' || $previo['estado'] !== 'reservado' || $previo['stripe_ref'] !== '')) {
    media_responder(200, ['ok' => true, 'id' => 0, 'k' => '', 'repetido' => true]);
}

[$mes, $luego] = media_precio($pack, $extras, $fundador);
$t = is_array($d['toque'] ?? null) ? $d['toque'] : [];
$origenTxt = implode(' · ', array_filter([$str($t['utm_source'] ?? '', 60), $str($t['utm_medium'] ?? '', 60), $str($t['utm_campaign'] ?? '', 80)]));
$clave = bin2hex(random_bytes(16));

$campos = [
    'nombre' => $nombre, 'empresa' => $empresa, 'whatsapp' => $whatsapp, 'email' => $email, 'redes' => implode(',', $redes), 'cuenta' => $str($d['cuenta'] ?? '', 120),
    'pack' => $pack, 'extras' => json_encode($extras), 'total_mes' => $mes, 'total_luego' => $luego, 'clave' => $clave, 'modo' => $modo, 'fundador' => (int)$fundador,
];
if ($previo) {
    $id = (int)$previo['id'];
    $db->prepare('UPDATE media_pedidos SET ' . implode(' = ?, ', array_keys($campos)) . ' = ? WHERE id = ?')->execute([...array_values($campos), $id]);
} else {
    $campos += ['creado' => date('Y-m-d H:i:s'), 'estado' => 'reservado', 'origen' => $origenTxt ?: 'directo', 'ip_hash' => $ip];
    $db->prepare('INSERT INTO media_pedidos (' . implode(', ', array_keys($campos)) . ') VALUES (' . implode(',', array_fill(0, count($campos), '?')) . ')')
        ->execute(array_values($campos));
    $id = (int)$db->lastInsertId();
}

// Si Stripe falla no se pierde el cliente: queda reservado y se le manda el enlace por WhatsApp, como sin Stripe
$pago = '';
if ($modo !== '') {
    try {
        // Si había otra página de pago abierta de este pedido, se cierra: que no pague el pack de antes
        if ($previo && $previo['stripe_sesion'] !== '' && $previo['modo'] === $modo) {
            try {
                stripe_api($modo, 'POST', 'checkout/sessions/' . $previo['stripe_sesion'] . '/expire');
            } catch (Throwable $e) {
                // ya estaba caducada
            }
        }
        $sesion = stripe_pago_pedido(['id' => $id] + $campos, $modo, $prueba);
        $db->prepare('UPDATE media_pedidos SET stripe_sesion = ? WHERE id = ?')->execute([$sesion['id'], $id]);
        $pago = $sesion['url'];
    } catch (Throwable $e) {
        pebai_log('MEDIA pago (' . $id . '): ' . $e->getMessage());
    }
}

// Respondemos ya; los avisos van después para que el cliente no espere
media_responder_ya(['ok' => true, 'id' => $id, 'k' => $clave] + ($pago !== '' ? ['pago' => $pago] : []));
if ($previo) {
    exit;   // el equipo ya sabe de este pedido
}
if ($modo === 'test') {
    $empresa = '[PRUEBA] ' . $empresa;
}

$packNom = MEDIA_PACKS[$pack][0];
$extrasNom = array_map(fn($e) => MEDIA_EXTRAS[$e][0], $extras);
try {
    require_once __DIR__ . '/_avisos_lib.php';
    pebai_aviso('solicitud', 'Media: ' . $empresa . ' quiere ' . $packNom, 'Aún sin pagar · ' . $nombre . ' · ' . $mes . ' €/mes', 'media:' . $id, 'media:' . $id);
} catch (Throwable $e) {
    pebai_log('MEDIA aviso: ' . $e->getMessage());
}
try {
    $wa = 'https://wa.me/' . pebai_phone_digits($whatsapp);
    $cuerpo = pebai_email_title('PEBAI Media · aún sin pagar', $empresa . ' quiere ' . $packNom,
            h($nombre) . ' · ' . h($whatsapp) . ' · ' . h($email))
        . '<tr><td style="padding:18px 30px 6px;font-size:15px;line-height:1.7;color:#0B0F14">'
        . '<b>' . $mes . ' €/mes</b> + IVA' . ($fundador ? ' los 3 primeros meses, luego ' . $luego . ' €/mes' : '') . '.<br>'
        . ($extrasNom ? 'Extras: ' . h(implode(', ', $extrasNom)) . '<br>' : '')
        . ($redes ? 'Redes: ' . h(implode(', ', array_map(fn($r) => MEDIA_REDES[$r], $redes))) . '<br>' : '')
        . 'Origen: ' . h($origenTxt ?: 'directo')
        . '</td></tr><tr><td style="padding:14px 30px 26px">'
        . pebai_email_button($wa, 'Escribirle por WhatsApp', '#25D366')
        . pebai_email_button('https://panel.pebaisystems.es/', 'Abrir el panel', '#594AF7')
        . '</td></tr>';
    $html = pebai_email_shell('Pedido de PEBAI Media', $empresa . ' quiere ' . $packNom, $cuerpo,
        $pago !== '' ? 'Está en la página de pago. Si no llega otro email diciendo que ha pagado, escríbele: se ha quedado a medias.'
        : 'Aún no ha pagado. Se le pide que confirme por WhatsApp: cuando escriba, mándale el enlace de pago. Si en 48 h no confirma ni paga, la plaza queda libre.');
    $texto = "PEBAI Media · $empresa quiere $packNom\n$nombre · $whatsapp · $email\n$mes €/mes los 3 primeros meses, luego $luego €/mes (+ IVA)\n"
        . ($extrasNom ? 'Extras: ' . implode(', ', $extrasNom) . "\n" : '');
    pebai_smtp_send(pebai_config()['notify_to'], 'PEBAI Media · sin pagar · ' . $empresa . ' · ' . $packNom, $html, $texto);
} catch (Throwable $e) {
    pebai_log('MEDIA email (' . $id . '): ' . $e->getMessage());
}
