<?php
/* PEBAI Media · plazas de fundador libres y si se puede pagar por la web. Lo lee media.pebaisystems.es/plazas.js. */
require __DIR__ . '/_stripe_lib.php';

$origen = $_SERVER['HTTP_ORIGIN'] ?? '';
if (in_array($origen, ['https://media.pebaisystems.es', 'https://pebaisystems.es'], true)) {
    header('Access-Control-Allow-Origin: ' . $origen);
    header('Vary: Origin');
}
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');
try {
    $modo = stripe_modo($_GET['prueba'] ?? '');
    echo json_encode(['total' => MEDIA_PLAZAS, 'libres' => media_plazas_libres($modo ?: 'live'), 'pago' => $modo !== '']);
} catch (Throwable $e) {
    pebai_log('MEDIA plazas: ' . $e->getMessage());
    http_response_code(500);
    echo '{}';
}
