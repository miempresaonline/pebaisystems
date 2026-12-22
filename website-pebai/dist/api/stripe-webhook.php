<?php
/*
 * PEBAI Media · avisos de Stripe (22/12/2026). Es lo único que marca un pedido como pagado: la página de gracias no cuenta.
 *   alta pagada      → pedido «pagado», gasta plaza de fundador, email al cliente y al equipo, aviso en el panel
 *   cobro fallido    → pedido «pago_pendiente» y aviso (Stripe reintenta solo)
 *   baja pedida      → se apunta la fecha; al llegar, «cancelado»
 *   devolución, reclamación o sospecha de fraude → aviso al equipo
 * Cada aviso se trata una sola vez (tabla stripe_eventos). Si algo falla se contesta 500 y Stripe lo repite.
 */
require __DIR__ . '/_stripe_lib.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');

function hook_fin(int $cod, string $txt): void
{
    http_response_code($cod);
    echo json_encode(['ok' => $cod === 200, 'nota' => $txt], JSON_UNESCAPED_UNICODE);
    exit;
}

$cuerpo = (string)file_get_contents('php://input', false, null, 0, 600000);
$modo = stripe_firma($cuerpo, (string)($_SERVER['HTTP_STRIPE_SIGNATURE'] ?? ''));
$ev = $modo !== '' ? json_decode($cuerpo, true) : null;
if (!is_array($ev) || !isset($ev['id'], $ev['type'], $ev['data']['object'])) {
    hook_fin(400, 'firma no válida');
}
$o = $ev['data']['object'];

/** Pedido por una columna (id, stripe_ref o stripe_cliente), siempre dentro del mismo modo. */
function hook_pedido(PDO $db, string $modo, string $col, string $valor): ?array
{
    if ($valor === '' || $valor === '0') {
        return null;
    }
    $q = $db->prepare('SELECT * FROM media_pedidos WHERE ' . $col . ' = ? AND modo = ? ORDER BY id DESC LIMIT 1');
    $q->execute([$valor, $modo]);
    return pebai_fila($q) ?: null;
}

/** Primer pago: el UPDATE solo entra una vez, así que los emails salen una vez aunque lleguen dos avisos a la vez. */
function hook_pagado(PDO $db, array $p, string $sub, string $cliente): bool
{
    $q = $db->prepare("UPDATE media_pedidos SET estado = 'pagado', stripe_ref = ?, stripe_cliente = ?, pagado_en = ? WHERE id = ? AND pagado_en = ''");
    $q->execute([$sub, $cliente, date('Y-m-d H:i:s'), $p['id']]);
    return $q->rowCount() === 1;
}

function hook_id($v): string
{
    return is_array($v) ? (string)($v['id'] ?? '') : (string)$v;
}

$despues = [];   // emails y avisos: se mandan cuando Stripe ya tiene su respuesta
try {
    $db = media_db_init();
    $db->exec('CREATE TABLE IF NOT EXISTS stripe_eventos (id TEXT PRIMARY KEY, ts TEXT NOT NULL, tipo TEXT NOT NULL, modo TEXT NOT NULL)');
    $q = $db->prepare('INSERT OR IGNORE INTO stripe_eventos (id, ts, tipo, modo) VALUES (?,?,?,?)');
    $q->execute([$ev['id'], date('Y-m-d H:i:s'), $ev['type'], $modo]);
    if ($q->rowCount() === 0) {
        hook_fin(200, 'repetido');
    }
} catch (Throwable $e) {
    pebai_log('STRIPE db: ' . $e->getMessage());
    hook_fin(500, 'error');
}

try {
    switch ($ev['type']) {
        case 'checkout.session.completed':
        case 'checkout.session.async_payment_succeeded':
            $p = ($o['metadata']['marca'] ?? '') === 'media' ? hook_pedido($db, $modo, 'id', (string)($o['client_reference_id'] ?? '')) : null;
            if (!$p) {
                break;
            }
            $sub = hook_id($o['subscription'] ?? '');
            $cli = hook_id($o['customer'] ?? '');
            if ($p['stripe_ref'] !== '' && $p['stripe_ref'] !== $sub) {
                $despues[] = ['aviso', $p, 'Media: dos suscripciones del mismo pedido', 'Revisa ' . $sub . ' en Stripe'];
                break;
            }
            if (($o['payment_status'] ?? '') === 'unpaid') {     // domiciliación: el banco tarda unos días
                $db->prepare("UPDATE media_pedidos SET estado = 'pago_pendiente', stripe_ref = ?, stripe_cliente = ? WHERE id = ? AND pagado_en = ''")
                    ->execute([$sub, $cli, $p['id']]);
                $despues[] = ['aviso', $p, 'Media: ' . $p['empresa'] . ' paga por banco', 'El cobro tarda unos días en confirmarse'];
            } elseif (hook_pagado($db, $p, $sub, $cli)) {
                $despues[] = ['alta', $p];
            }
            break;

        case 'checkout.session.async_payment_failed':
            $p = ($o['metadata']['marca'] ?? '') === 'media' ? hook_pedido($db, $modo, 'id', (string)($o['client_reference_id'] ?? '')) : null;
            if ($p) {
                $despues[] = ['fallo', $p];
            }
            break;

        case 'invoice.paid':
        case 'invoice.payment_failed':
            $det = $o['parent']['subscription_details'] ?? [];
            $sub = hook_id($det['subscription'] ?? '');
            // Puede llegar antes que el aviso del alta: entonces se busca por el número de pedido
            $p = hook_pedido($db, $modo, 'stripe_ref', $sub)
                ?? (($det['metadata']['marca'] ?? '') === 'media' ? hook_pedido($db, $modo, 'id', (string)($det['metadata']['pedido'] ?? '')) : null);
            if (!$p || ($p['stripe_ref'] !== '' && $p['stripe_ref'] !== $sub)) {
                break;
            }
            if ($ev['type'] === 'invoice.payment_failed') {
                if ($p['pagado_en'] !== '') {                    // en el alta, el propio cliente ve el error y prueba otra tarjeta
                    $q = $db->prepare("UPDATE media_pedidos SET estado = 'pago_pendiente' WHERE id = ? AND estado = 'pagado'");
                    $q->execute([$p['id']]);
                    if ($q->rowCount()) {                        // un aviso, no uno por cada reintento de Stripe
                        $despues[] = ['fallo', $p];
                    }
                }
                break;
            }
            $fin = max(array_map(static fn($l) => (int)($l['period']['end'] ?? 0), $o['lines']['data'] ?? []) ?: [0]);
            if (hook_pagado($db, $p, $sub, hook_id($o['customer'] ?? ''))) {
                $despues[] = ['alta', $p];
            } else {
                $db->prepare("UPDATE media_pedidos SET estado = 'pagado' WHERE id = ? AND estado = 'pago_pendiente'")->execute([$p['id']]);
            }
            if ($fin > 0) {
                $db->prepare('UPDATE media_pedidos SET cubierto_hasta = MAX(cubierto_hasta, ?) WHERE id = ?')->execute([date('Y-m-d', $fin), $p['id']]);
            }
            break;

        case 'customer.subscription.updated':
            $p = hook_pedido($db, $modo, 'stripe_ref', (string)$o['id']);
            if (!$p) {
                break;
            }
            $baja = !empty($o['cancel_at']) ? date('Y-m-d', (int)$o['cancel_at']) : '';
            if ($baja !== $p['baja_el']) {
                $db->prepare('UPDATE media_pedidos SET baja_el = ? WHERE id = ?')->execute([$baja, $p['id']]);
                $despues[] = $baja !== ''
                    ? ['aviso', $p, 'Media: ' . $p['empresa'] . ' se da de baja', 'Sigue con servicio hasta el ' . date('d/m/Y', strtotime($baja))]
                    : ['aviso', $p, 'Media: ' . $p['empresa'] . ' se queda', 'Ha anulado la baja'];
            }
            break;

        case 'customer.subscription.deleted':
            $p = hook_pedido($db, $modo, 'stripe_ref', (string)$o['id']);
            if ($p && $p['estado'] !== 'cancelado') {
                $db->prepare("UPDATE media_pedidos SET estado = 'cancelado', baja_el = ? WHERE id = ?")->execute([date('Y-m-d'), $p['id']]);
                $despues[] = ['aviso', $p, 'Media: ' . $p['empresa'] . ' ya no es cliente', 'La suscripción ha terminado: deja de publicar'];
            }
            break;

        case 'charge.refunded':
        case 'charge.dispute.created':
        case 'radar.early_fraud_warning.created':
            $cargo = $ev['type'] === 'charge.refunded' ? $o : stripe_api($modo, 'GET', 'charges/' . rawurlencode(hook_id($o['charge'] ?? '')));
            $p = hook_pedido($db, $modo, 'stripe_cliente', hook_id($cargo['customer'] ?? ''));
            if ($p) {
                $txt = ['charge.refunded' => 'dinero devuelto', 'charge.dispute.created' => 'ha reclamado el cobro al banco',
                    'radar.early_fraud_warning.created' => 'posible tarjeta robada'][$ev['type']];
                $despues[] = ['aviso', $p, 'Media: ' . $p['empresa'] . ', ' . $txt, 'Míralo en Stripe' . ($ev['type'] === 'charge.dispute.created' ? ': hay un plazo para contestar' : '')];
            }
            break;
    }
} catch (Throwable $e) {
    pebai_log('STRIPE ' . $ev['type'] . ' ' . $ev['id'] . ': ' . $e->getMessage());
    $db->prepare('DELETE FROM stripe_eventos WHERE id = ?')->execute([$ev['id']]);
    hook_fin(500, 'error');
}

media_responder_ya(['ok' => true]);

require_once __DIR__ . '/_avisos_lib.php';
foreach ($despues as $d) {
    [$que, $p] = $d;
    $pre = $modo === 'test' ? '[PRUEBA] ' : '';
    if ($que === 'aviso') {
        pebai_aviso('solicitud', $pre . $d[2], $d[3], 'media:' . $p['id'], 'stripe:' . $ev['id']);
        continue;
    }
    if ($que === 'fallo') {
        pebai_aviso('solicitud', $pre . 'Media: cobro fallido de ' . $p['empresa'], 'Stripe lo reintenta solo. Si no entra, escríbele', 'media:' . $p['id'], 'stripe:' . $ev['id']);
        if ($p['pagado_en'] !== '') {                            // ya era cliente: que pueda cambiar la tarjeta él mismo
            $cuenta = 'https://pebaisystems.es/api/media-cuenta.php?id=' . $p['id'] . '&k=' . $p['clave'];
            $asunto = 'No hemos podido cobrar tu cuota de PEBAI Media';
            try {
                pebai_smtp_send($p['email'], $asunto, pebai_email_shell($asunto, 'Cambia la tarjeta en un minuto',
                    pebai_email_title('PEBAI Media', 'No hemos podido cobrar tu cuota', 'Suele ser una tarjeta caducada o sin saldo. Lo volveremos a intentar en unos días.')
                    . '<tr><td style="padding:20px 30px 26px">' . pebai_email_button($cuenta, 'Cambiar la tarjeta', '#594AF7') . '</td></tr>',
                    '¿Dudas? Responde a este email o escríbenos por WhatsApp al 624 84 27 99.'), "No hemos podido cobrar tu cuota. Cambia la tarjeta aquí: $cuenta", 'PEBAI Media');
            } catch (Throwable $e) {
                pebai_log('STRIPE email fallo (' . $p['id'] . '): ' . $e->getMessage());
            }
        }
        continue;
    }
    // Alta pagada
    $pack = MEDIA_PACKS[$p['pack']][0];
    $extras = array_map(static fn($e) => MEDIA_EXTRAS[$e][0], json_decode((string)$p['extras'], true) ?: []);
    pebai_aviso('solicitud', $pre . 'Media: ' . $p['empresa'] . ' ha PAGADO ' . $pack, $p['nombre'] . ' · ' . $p['total_mes'] . ' €/mes', 'media:' . $p['id'], 'stripe:' . $ev['id']);
    $marca = MEDIA_WEB . '/bienvenida.html?id=' . $p['id'] . '&k=' . $p['clave'] . '&pack=' . $p['pack'] . '&pagado=1';
    $cuenta = 'https://pebaisystems.es/api/media-cuenta.php?id=' . $p['id'] . '&k=' . $p['clave'];
    $precio = $p['fundador'] ? $p['total_mes'] . ' €/mes + IVA los 3 primeros meses. Después, ' . $p['total_luego'] . ' €/mes + IVA.' : $p['total_luego'] . ' €/mes + IVA.';
    $envios = [
        [$p['email'], 'Tu plaza en PEBAI Media está confirmada',
            pebai_email_title('PEBAI Media', '¡Bienvenido a PEBAI Media, ' . explode(' ', trim($p['nombre']))[0] . '!', 'Hemos recibido tu pago. Tu pack ' . h($pack) . ' ya está en marcha.')
            . '<tr><td style="padding:18px 30px 6px;font-size:15px;line-height:1.7;color:#0B0F14"><b>Siguiente paso:</b> cuéntanos cómo es tu marca (2 minutos) y empezamos a preparar tu primer mes. Lo verás antes de que se publique nada.<br><br>'
            . h($precio) . ($extras ? '<br>Extras: ' . h(implode(', ', $extras)) : '') . '</td></tr><tr><td style="padding:14px 30px 26px">'
            . pebai_email_button($marca, 'Contaros mi marca', '#594AF7') . pebai_email_button($cuenta, 'Facturas y baja') . '</td></tr>',
            'Sin permanencia: te das de baja cuando quieras desde «Facturas y baja». ¿Dudas? Responde a este email o escríbenos por WhatsApp al 624 84 27 99.',
            "Hemos recibido tu pago. Tu pack $pack ya está en marcha.\nCuéntanos tu marca: $marca\nFacturas y baja: $cuenta\n$precio", 'PEBAI Media'],
        [pebai_config()['notify_to'], $pre . 'PAGADO · PEBAI Media · ' . $p['empresa'] . ' · ' . $pack,
            pebai_email_title($pre . 'PEBAI Media · pagado', $p['empresa'] . ' ha pagado ' . $pack, h($p['nombre']) . ' · ' . h($p['whatsapp']) . ' · ' . h($p['email']))
            . '<tr><td style="padding:18px 30px 6px;font-size:15px;line-height:1.7;color:#0B0F14">' . h($precio) . ($extras ? '<br>Extras: ' . h(implode(', ', $extras)) : '')
            . '</td></tr><tr><td style="padding:14px 30px 26px">' . pebai_email_button('https://wa.me/' . pebai_phone_digits($p['whatsapp']), 'Darle la bienvenida', '#25D366')
            . pebai_email_button('https://panel.pebaisystems.es/', 'Abrir el panel', '#594AF7') . '</td></tr>',
            'Escríbele en menos de 24 h para empezar su primer mes.', $p['empresa'] . " ha pagado $pack\n" . $p['nombre'] . ' · ' . $p['whatsapp'] . "\n$precio", null],
    ];
    foreach ($envios as [$a, $asunto, $html, $pie, $txt, $de]) {
        try {
            pebai_smtp_send($a, $asunto, pebai_email_shell($asunto, $asunto, $html, $pie), $txt, $de);
        } catch (Throwable $e) {
            pebai_log('STRIPE email (' . $p['id'] . '): ' . $e->getMessage());
        }
    }
}
