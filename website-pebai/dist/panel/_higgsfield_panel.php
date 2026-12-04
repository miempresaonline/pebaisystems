<?php
/*
 * PEBAI · Panel — Conectar Higgsfield (04/12/2026). Solo Daniel. Lo incluye panel/index.php después de comprobar la sesión.
 *   GET ?higgsfield=conectar  → manda a Higgsfield a dar permiso
 *   GET ?higgsfield=vuelta    → Higgsfield vuelve aquí con el código; el servidor lo cambia por la llave (private/, nunca al navegador)
 */
if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(404);
    exit;
}
require_once dirname(__DIR__) . '/api/_higgsfield_lib.php';

if (isset($_GET['higgsfield'])) {
    $paso = (string)$_GET['higgsfield'];
    if ($paso === 'conectar') {
        if (!$auth) {
            header('Location: ' . BASE);
            exit;
        }
        pebai_solo_admin();
        header('Location: ' . pebai_hf_url_permiso());
        exit;
    }
    // La vuelta llega sin la cookie de sesión (es SameSite=Strict y viene de higgsfield.ai): lo que prueba que la pidió Daniel
    // es el «state», que solo se crea con su sesión de admin en «conectar», y el verificador PKCE que nunca sale del servidor.
    if ($paso === 'vuelta') {
        $err = isset($_GET['error']) ? 'Has cancelado el permiso en Higgsfield.' : pebai_hf_vuelta((string)($_GET['code'] ?? ''), (string)($_GET['state'] ?? ''));
        $ok = $err === '';
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');
        echo '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Higgsfield · PEBAI</title>'
            . '<body style="margin:0;min-height:100vh;display:grid;place-items:center;background:#070911;color:#EFEDE7;font:16px/1.5 system-ui,sans-serif;text-align:center;padding:24px">'
            . '<div><p style="font-size:46px;margin:0">' . ($ok ? '✓' : '✕') . '</p><h1 style="font-weight:600;font-size:24px">' . ($ok ? 'Higgsfield conectado' : 'No se ha podido conectar') . '</h1>'
            . '<p style="color:#9A9CB0">' . htmlspecialchars($ok ? 'El panel ya puede leer el saldo y los movimientos de créditos.' : $err, ENT_QUOTES, 'UTF-8') . '</p>'
            . '<p><a href="' . BASE . '" style="color:#B7FF3C">Volver al panel</a></p></div></body>';
        exit;
    }
}
