<?php
/*
 * PEBAI Media · pagos con Stripe (22/12/2026). Sin SDK: llamadas directas a la API.
 * Claves e identificadores en private/stripe.json (lo genera website-pebai/scripts/stripe_media_catalogo.py).
 *   activo = false → la web solo reserva plazas (como hasta ahora). activo = true → cobra en la cuenta real.
 *   token_prueba   → con ?prueba=<token> en alta.html se prueba con el entorno de prueba sin que nadie más lo vea.
 */
require_once __DIR__ . '/_media_lib.php';

const STRIPE_VERSION = '2026-12-16.endive';
const MEDIA_WEB = 'https://media.pebaisystems.es';

function stripe_datos(): array
{
    static $d = null;
    if ($d === null) {
        $f = pebai_private_dir() . '/stripe.json';
        $d = is_file($f) ? (json_decode((string)file_get_contents($f), true) ?: []) : [];
    }
    return $d;
}

/** Modo de pago de esta visita: 'live', 'test' o '' (no se cobra por la web). */
function stripe_modo($prueba = ''): string
{
    $d = stripe_datos();
    if (is_string($prueba) && $prueba !== '' && !empty($d['token_prueba']) && hash_equals($d['token_prueba'], $prueba) && isset($d['test']['clave'])) {
        return 'test';
    }
    return !empty($d['activo']) && isset($d['live']['clave']) ? 'live' : '';
}

/** @throws RuntimeException si Stripe no responde o rechaza la petición */
function stripe_api(string $modo, string $metodo, string $ruta, array $datos = [], string $idem = ''): array
{
    // Los booleanos van como texto: http_build_query los convertiría en 1 y 0
    array_walk_recursive($datos, static function (&$v) {
        $v = is_bool($v) ? ($v ? 'true' : 'false') : $v;
    });
    $q = http_build_query($datos);
    $cab = ['Authorization: Bearer ' . (stripe_datos()[$modo]['clave'] ?? ''), 'Stripe-Version: ' . STRIPE_VERSION];
    if ($idem !== '') {
        $cab[] = 'Idempotency-Key: ' . $idem;
    }
    $ch = curl_init('https://api.stripe.com/v1/' . $ruta . ($metodo === 'GET' && $q !== '' ? '?' . $q : ''));
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 6, CURLOPT_TIMEOUT => 20,
        CURLOPT_CUSTOMREQUEST => $metodo, CURLOPT_HTTPHEADER => $cab] + ($metodo === 'POST' ? [CURLOPT_POSTFIELDS => $q] : []));
    $r = curl_exec($ch);
    $cod = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $fallo = curl_error($ch);
    curl_close($ch);
    $j = is_string($r) ? json_decode($r, true) : null;
    if ($cod < 200 || $cod >= 300 || !is_array($j)) {
        throw new RuntimeException('Stripe ' . $metodo . ' ' . $ruta . ': ' . $cod . ' ' . ($j['error']['message'] ?? $fallo));
    }
    return $j;
}

/** Página de pago de Stripe para un pedido: la sesión, con su «id» y la dirección («url») a la que hay que mandar al cliente. */
function stripe_pago_pedido(array $p, string $modo, string $prueba = ''): array
{
    $c = stripe_datos()[$modo];
    $extras = json_decode((string)$p['extras'], true) ?: [];
    $lineas = [];
    foreach (array_merge([$p['pack']], $extras) as $k) {
        $lineas[] = ['price' => $c['precios'][$k], 'quantity' => 1, 'tax_rates' => [$c['iva']]];
    }
    $cola = $prueba !== '' ? '&prueba=' . rawurlencode($prueba) : '';
    $texto = $p['fundador']
        ? 'Pagas ' . $p['total_mes'] . ' €/mes + IVA los 3 primeros meses. Después, ' . $p['total_luego'] . ' €/mes + IVA. Sin permanencia: te das de baja cuando quieras.'
        : 'Pagas ' . $p['total_luego'] . ' €/mes + IVA. Sin permanencia: te das de baja cuando quieras.';
    $datos = [
        'mode' => 'subscription',
        'locale' => 'es',
        'line_items' => $lineas,
        'customer_email' => $p['email'],
        'client_reference_id' => (string)$p['id'],
        'metadata' => ['marca' => 'media', 'pedido' => (string)$p['id']],
        'subscription_data' => ['metadata' => ['marca' => 'media', 'pedido' => (string)$p['id']]],
        'billing_address_collection' => 'required',          // dirección y NIF para la factura
        'tax_id_collection' => ['enabled' => true],
        'custom_text' => ['submit' => ['message' => $texto]],
        'branding_settings' => ['display_name' => 'PEBAI Media', 'button_color' => '#5B4BFF', 'border_style' => 'rounded'],
        'integration_identifier' => 'pebai_media_alta_qmvtzhrk',
        'success_url' => MEDIA_WEB . '/bienvenida.html?id=' . $p['id'] . '&k=' . $p['clave'] . '&pack=' . $p['pack'] . '&pagado=1',
        'cancel_url' => MEDIA_WEB . '/alta.html?pack=' . $p['pack'] . '&extras=' . implode(',', $extras) . '&volver=1' . $cola,
    ];
    if ($p['fundador']) {
        $datos['discounts'] = [['coupon' => $c['cupones'][$p['pack']]]];
    }
    return stripe_api($modo, 'POST', 'checkout/sessions', $datos);
}

/** Comprueba la firma de un aviso de Stripe (con 5 minutos de margen). Devuelve el modo de la clave que cuadra o ''. */
function stripe_firma(string $cuerpo, string $cabecera): string
{
    $t = 0;
    $firmas = [];
    foreach (explode(',', $cabecera) as $x) {
        [$k, $v] = array_pad(explode('=', trim($x), 2), 2, '');
        if ($k === 't') {
            $t = (int)$v;
        } elseif ($k === 'v1') {
            $firmas[] = $v;
        }
    }
    if (abs(time() - $t) > 300) {
        return '';
    }
    foreach (['live', 'test'] as $modo) {
        $s = stripe_datos()[$modo]['webhook'] ?? '';
        if ($s === '') {
            continue;
        }
        $buena = hash_hmac('sha256', $t . '.' . $cuerpo, $s);
        foreach ($firmas as $f) {
            if (hash_equals($buena, $f)) {
                return $modo;
            }
        }
    }
    return '';
}
