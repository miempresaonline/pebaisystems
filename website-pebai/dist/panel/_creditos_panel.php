<?php
/*
 * PEBAI · Panel — Empresa › Créditos (04/12/2026): los créditos de Higgsfield que comparten Daniel y Adrián, a medias.
 * Lo incluye panel/index.php después de comprobar la sesión: usa $auth, $accion, csrf() y json_out() de allí.
 *   GET  ?creditos=1                 → recuento, cuadre y movimientos (antes, si la última lectura tiene más de 5 min, lee Higgsfield)
 *   POST action=creditos_asignar     → ids + persona ('' = sin asignar). Un socio solo se asigna a sí mismo y solo quita lo suyo.
 *   POST action=creditos_sincronizar → leer Higgsfield ahora (como mucho una vez por minuto)
 *   POST action=creditos_inicio      → fecha de inicio del reparto (solo Daniel)
 *   POST action=creditos_caduca      → fecha en que caducan los créditos, AAAA-MM-DD o vacía para quitarla (solo Daniel)
 * El recuento está en api/_creditos_lib.php; la conexión con Higgsfield, en api/_higgsfield_lib.php y _higgsfield_panel.php.
 */
if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(404);
    exit;
}
require_once dirname(__DIR__) . '/api/_creditos_lib.php';

if ($auth && isset($_GET['creditos'])) {
    try {
        pebai_cred_sincronizar(false);
    } catch (Throwable $e) {
        pebai_log('CREDITOS sincronizar (panel): ' . $e->getMessage());
    }
    try {
        $est = pebai_cred_estado();
    } catch (Throwable $e) {
        pebai_log('CREDITOS estado: ' . $e->getMessage());
        json_out(['ok' => false, 'error' => 'No se pueden leer los créditos guardados.'], 500);
    }
    json_out(['ok' => true, 'csrf' => csrf(), 'yo' => pebai_cred_yo(), 'admin' => pebai_es_admin(), 'personas' => PEBAI_CRED_PERSONAS] + ['datos' => $est]);
}

if ($auth && in_array($accion, ['creditos_asignar', 'creditos_sincronizar', 'creditos_inicio', 'creditos_caduca'], true)) {
    if (!hash_equals((string)($_SESSION['csrf'] ?? ''), (string)($_POST['csrf'] ?? ''))) {
        json_out(['ok' => false, 'error' => 'Sesión caducada. Recarga la página.'], 400);
    }
    try {
        if ($accion === 'creditos_asignar') {
            $ids = array_map('intval', explode(',', (string)($_POST['id'] ?? '')));
            $persona = (string)($_POST['persona'] ?? '');
            $yo = pebai_cred_yo();
            // Daniel lo asigna todo; un socio, solo a sí mismo y solo lo suyo o lo que está sin asignar (se comprueba fila a fila)
            $r = pebai_cred_asignar($ids, $persona, pebai_quien() !== '' ? pebai_quien() : $yo, pebai_es_admin() ? null : $yo);
            if (!$r['ok']) {
                json_out(['ok' => false, 'error' => $r['error']], $r['code'] ?? 422);
            }
            $quien = $persona === '' ? 'sin asignar' : PEBAI_CRED_PERSONAS[$persona];
            pebai_registro('creditos_asignar', 'id=' . mb_substr(implode(',', array_filter($ids)), 0, 40), $r['n'] . ' movimiento' . ($r['n'] === 1 ? '' : 's') . ' de Higgsfield → ' . $quien);
            json_out(['ok' => true, 'n' => $r['n']]);
        }
        if ($accion === 'creditos_sincronizar') {
            $r = pebai_cred_sincronizar(false, 60);
            json_out(['ok' => true, 'leido' => !empty($r['ok']) && empty($r['saltado']), 'error' => $r['error'] ?? '']);
        }
        if ($accion === 'creditos_caduca') {
            pebai_solo_admin();
            $f = (string)($_POST['caduca'] ?? '');
            $r = pebai_cred_poner_caduca($f);
            if (!$r['ok']) {
                json_out(['ok' => false, 'error' => $r['error']], $r['code'] ?? 422);
            }
            $f = trim($f);
            pebai_registro('creditos_caduca', 'caduca=' . ($f === '' ? '-' : $f), $f === '' ? 'Créditos de Higgsfield: sin fecha de caducidad' : 'Créditos de Higgsfield: caducan el ' . date('d/m/Y', strtotime($f)));
            json_out(['ok' => true]);
        }
        if ($accion === 'creditos_inicio') {
            pebai_solo_admin();
            $f = (string)($_POST['inicio'] ?? '');
            if (!preg_match('/^\d{4}-\d{2}-\d{2}(T\d{2}:\d{2})?$/', $f) || ($ts = strtotime(str_replace('T', ' ', $f))) === false) {
                json_out(['ok' => false, 'error' => 'Fecha no válida.'], 422);
            }
            $r = pebai_cred_poner_inicio($ts);
            if (!$r['ok']) {
                json_out(['ok' => false, 'error' => $r['error']], $r['code'] ?? 422);
            }
            pebai_registro('creditos_inicio', 'inicio=' . date('Y-m-d H:i', $ts), 'Inicio del reparto de créditos: ' . date('d/m/Y H:i', $ts));
            json_out(['ok' => true]);
        }
    } catch (Throwable $e) {
        pebai_log('CREDITOS ' . $accion . ': ' . $e->getMessage());
        json_out(['ok' => false, 'error' => 'No se ha podido guardar.'], 500);
    }
}
