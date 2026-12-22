<?php
/*
 * PEBAI Media · «Mi suscripción»: abre el portal de Stripe (facturas, cambiar tarjeta, darse de baja).
 * Con id + k (enlace del email de bienvenida) entra directo; sin ellos, Stripe pide el email y manda un código.
 */
require __DIR__ . '/_stripe_lib.php';

header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');
header('Referrer-Policy: no-referrer');
$destino = stripe_datos()['live']['portal_url'] ?? MEDIA_WEB . '/';
try {
    $k = is_string($_GET['k'] ?? null) ? $_GET['k'] : '';
    $q = media_db_init()->prepare('SELECT clave, modo, stripe_cliente FROM media_pedidos WHERE id = ?');
    $q->execute([(int)($_GET['id'] ?? 0)]);
    $p = pebai_fila($q);
    if ($p && $k !== '' && $p['clave'] !== '' && hash_equals($p['clave'], $k) && $p['stripe_cliente'] !== '') {
        $destino = stripe_api($p['modo'], 'POST', 'billing_portal/sessions', ['customer' => $p['stripe_cliente'],
            'configuration' => stripe_datos()[$p['modo']]['portal'], 'locale' => 'es', 'return_url' => MEDIA_WEB . '/'])['url'];
    }
} catch (Throwable $e) {
    pebai_log('MEDIA cuenta: ' . $e->getMessage());
}
header('Location: ' . $destino, true, 303);
