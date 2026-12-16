<?php
/*
 * PEBAI · Recordatorios de la sesión técnica (24 h y 1 h antes) con la marca de PEBAI.
 * Cal.com gratis no envía recordatorios: este script los manda desde equipo@pebaisystems.es.
 *
 * Lo lanzan dos vías (es idempotente: cada recordatorio se marca como enviado y no se repite):
 *   - GitHub Actions cada 15 min (.github/workflows/recordatorios.yml) con la cabecera X-Cron-Token.
 *   - Respaldo: api/tick.php, que lo ejecuta con las visitas a la web como mucho cada 10 min.
 */
require_once __DIR__ . '/_pebai_lib.php';

$isCli = PHP_SAPI === 'cli';
$isTick = defined('PEBAI_TICK');
if (!$isCli && !$isTick) {
    header('Content-Type: application/json; charset=utf-8');
    header('X-Robots-Tag: noindex');
    $token = (string)($_GET['token'] ?? ($_SERVER['HTTP_X_CRON_TOKEN'] ?? ''));
    $expected = (string)(pebai_config()['cron_token'] ?? '');
    if ($expected === '' || !hash_equals($expected, $token)) {
        http_response_code(403);
        echo json_encode(['status' => 'error']);
        exit;
    }
}

function pebai_reminder_email(array $c, string $tipo): array
{
    $ts = strtotime($c['inicio']);
    $dias = ['domingo', 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado'];
    $meses = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
    $hora = date('H:i', $ts);
    $fin = date('H:i', $ts + 25 * 60);
    $fecha = ucfirst($dias[(int)date('w', $ts)]) . ', ' . date('j', $ts) . ' de ' . $meses[(int)date('n', $ts) - 1];
    $nombre = trim(explode(' ', trim($c['nombre']))[0] ?? '');
    $hola = $nombre !== '' ? 'Hola, ' . $nombre . '. ' : '';
    $meet = (string)($c['meet_url'] ?? '');

    if ($tipo === '24') {
        $subject = 'Mañana a las ' . $hora . ' h · Sesión técnica PEBAI';
        $kicker = 'Recordatorio';
        $titulo = 'Tu sesión técnica es mañana';
        $intro = $hola . 'Te esperamos para revisar los procesos de tu empresa.';
    } else {
        $subject = 'Empezamos en 1 hora (' . $hora . ' h) · Sesión técnica PEBAI';
        $kicker = 'Hoy';
        $titulo = 'Empezamos en 1 hora';
        $intro = $hola . 'Conéctate desde un ordenador con cámara y micrófono.';
    }

    $ficha = '<tr><td style="padding:16px 30px 0"><table role="presentation" width="100%" cellpadding="0" cellspacing="0">'
        . pebai_email_icon_row('calendar', 'Fecha', $fecha)
        . pebai_email_icon_row('clock', 'Hora (Madrid)', $hora . ' – ' . $fin . ' h')
        . pebai_email_icon_row('video', 'Dónde', 'Google Meet', true)
        . '</table></td></tr>';

    $boton = $meet !== ''
        ? '<tr><td style="padding:22px 30px 24px">' . pebai_email_button($meet, 'Entrar en Google Meet', '#0B0F14', 'ic-video-white.png') . '</td></tr>'
        : '<tr><td style="padding:18px 30px 24px;font-size:14px;line-height:1.5;color:#5B6172">El enlace de Google Meet está en el email de confirmación de la reserva.</td></tr>';

    $body = pebai_email_title($kicker, $titulo, h($intro)) . $ficha . $boton;
    $footer = 'PEBAI Systems · <a href="https://pebaisystems.es" style="color:#9AA0AE;text-decoration:none">pebaisystems.es</a>';

    $html = pebai_email_shell($subject, $fecha . ' · ' . $hora . ' h · Google Meet', $body, $footer);

    $text = $titulo . "\n" . $fecha . ' · ' . $hora . ' – ' . $fin . " h (Madrid) · Google Meet\n\n" . $intro . "\n\n"
        . ($meet !== '' ? "Entrar en Google Meet: $meet\n\n" : '')
        . "PEBAI Systems · pebaisystems.es\n";

    return [$subject, $html, $text];
}

$enviados = ['24' => 0, '1' => 0];
$errores = 0;
$sesiones = 0;
try {
    $sesiones = pebai_auto_sesiones();
} catch (Throwable $e) {
    pebai_log('AUTO SESIONES: ' . $e->getMessage());
    $errores++;
}
try {
    $db = pebai_db();
    $now = time();
    $q = $db->query("SELECT * FROM citas WHERE estado = 'reservada' AND email <> '' AND rec1 = 0");
    foreach ($q->fetchAll() as $c) {
        $start = strtotime($c['inicio']);
        if ($start === false || $start <= $now) {
            continue;
        }
        $falta = $start - $now;
        $tipo = null;
        if ($falta <= 75 * 60) {
            $tipo = '1';                        // última hora (con margen por el intervalo del cron)
        } elseif ($falta <= 24 * 3600 && !$c['rec24'] && $falta > 3 * 3600) {
            $tipo = '24';                       // entre 24 h y 3 h antes, una sola vez
        }
        if ($tipo === null) {
            continue;
        }
        try {
            [$subject, $html, $text] = pebai_reminder_email($c, $tipo);
            pebai_smtp_send($c['email'], $subject, $html, $text, 'PEBAI Systems');
            $col = $tipo === '24' ? 'rec24' : 'rec1';
            $db->prepare("UPDATE citas SET $col = 1, updated_at = ? WHERE uid = ?")->execute([date('Y-m-d H:i:s'), $c['uid']]);
            if ($tipo === '1') {
                // Si llega tarde a la ventana de 24 h, no se manda después del de 1 h
                $db->prepare('UPDATE citas SET rec24 = 1 WHERE uid = ?')->execute([$c['uid']]);
                // y nos avisa a nosotros: la sesión empieza en 1 hora
                require_once __DIR__ . '/_avisos_lib.php';
                pebai_aviso('cita', 'Tu cita con ' . ($c['nombre'] ?: 'un cliente') . ' empieza en 1 h', 'A las ' . date('H:i', $start) . ($c['meet_url'] ? ' · con Google Meet' : ''),
                            (int)$c['lead_id'] > 0 ? 'lead:' . (int)$c['lead_id'] : 'pagina:citas', 'cita-1h:' . $c['uid']);
            }
            $enviados[$tipo]++;
        } catch (Throwable $e) {
            $errores++;
            pebai_log('RECORDATORIO ' . $c['uid'] . ': ' . $e->getMessage());
        }
    }
} catch (Throwable $e) {
    pebai_log('RECORDATORIOS: ' . $e->getMessage());
    $errores++;
}

// Avisos importantes que se comprueban cada 15 minutos (Daniel, 02/11)
try {
    require_once __DIR__ . '/_avisos_lib.php';
    // La web no carga (se comprueba por fuera, como la ve un cliente): un aviso por hora como mucho
    $ch = curl_init('https://pebaisystems.es/');
    curl_setopt_array($ch, [CURLOPT_NOBODY => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_FOLLOWLOCATION => true, CURLOPT_USERAGENT => 'PEBAI-vigia/1.0']);
    curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($code < 200 || $code >= 400) {
        pebai_aviso('sistema', 'La web no carga', 'pebaisystems.es responde ' . ($code ?: 'sin conexión') . '. Se pueden perder solicitudes.', '', 'web-caida:' . date('Y-m-d H'));
    }
    // Solicitudes a punto de pasar las 24 h sin enlace ni respuesta (prometemos WhatsApp en 24 h)
    $q = $db->prepare("SELECT id, empresa, nombre FROM leads WHERE tipo <> 'cliente' AND estado IN ('nuevo','contactado') AND enlace_at = '' AND created_at <= ? AND created_at >= ?");
    $q->execute([date('Y-m-d H:i:s', time() - 20 * 3600), date('Y-m-d H:i:s', time() - 24 * 3600)]);
    foreach ($q->fetchAll() as $l) {
        pebai_aviso('plazo', 'Quedan 4 h para contestar a ' . ($l['empresa'] ?: $l['nombre']), 'Lleva 20 h sin respuesta: prometemos escribir por WhatsApp en 24 h.', 'lead:' . $l['id'], 'plazo20:' . $l['id']);
    }
    // Gasto de IA al 80 % del crédito del mes
    require_once __DIR__ . '/_claude_lib.php';
    if (pebai_claude_gasto_mes() >= .8 * PEBAI_CLAUDE_PRESUPUESTO) {
        pebai_aviso('ia', 'Gasto de IA al 80 % del mes', 'Quedan menos de ' . round(.2 * PEBAI_CLAUDE_PRESUPUESTO) . ' $; al llegar al límite todo pasa a Gemini hasta el día 1.', 'pagina:gasto', 'gasto80:' . date('Y-m'));
    }
} catch (Throwable $e) {
    pebai_log('AVISOS CRON: ' . $e->getMessage());
}

// 16/12/2026: Daniel apagó estas dos partes al quitar Agentes y Créditos del panel. Para volver a encenderlas, poner true.
const PEBAI_CRON_VIGILAR_AGENTES = false;
const PEBAI_CRON_CREDITOS_HF = false;

// De paso, vigila que el agente de WhatsApp siga vivo (avisa por email si lleva 30 min sin latido)
if (PEBAI_CRON_VIGILAR_AGENTES) try {
    require_once __DIR__ . '/_agentes_lib.php';
    pebai_agentes_vigilar();
} catch (Throwable $e) {
    pebai_log('VIGILAR AGENTES: ' . $e->getMessage());
}
// Empresa › Créditos: saldo y movimientos de Higgsfield al día (si la última lectura tiene más de 5 min). No con las visitas:
// son varias llamadas a Higgsfield y no deben frenar la web.
if (!$isTick && PEBAI_CRON_CREDITOS_HF) {
    try {
        require_once __DIR__ . '/_creditos_lib.php';
        if (pebai_hf_conectado()) {
            $hf = pebai_cred_sincronizar(false);
            if (empty($hf['ok'])) {
                pebai_log('CREDITOS cron: ' . ($hf['error'] ?? 'sin leer'));
            }
        }
    } catch (Throwable $e) {
        pebai_log('CREDITOS cron: ' . $e->getMessage());
    }
}
// Y deja escritos los próximos mensajes de WhatsApp (la IA lee la web de cada empresa). Solo en el cron, no con las visitas.
if ($isCli) {
    try {
        require_once __DIR__ . '/_ia_lib.php';
        pebai_preparar_whatsapp(4);
        pebai_preparar_email(3);
        require_once __DIR__ . '/_conversaciones_lib.php';
        pebai_conv_clasificar(10);
    } catch (Throwable $e) {
        pebai_log('PREPARAR WHATSAPP: ' . $e->getMessage());
    }
}

$out = ['status' => 'ok', 'enviados_24h' => $enviados['24'], 'enviados_1h' => $enviados['1'], 'sesiones_auto' => $sesiones, 'errores' => $errores];
// Última ejecución de cada vía (cron de hPanel, GitHub/URL o visitas) para comprobar que funcionan
@file_put_contents(pebai_private_dir() . '/recordatorios-' . ($isCli ? 'cron' : ($isTick ? 'visitas' : 'url')) . '.last',
    date('Y-m-d H:i:s') . ' ' . json_encode($out) . "\n");
if (!$isTick) {
    echo $isCli ? json_encode($out) . "\n" : json_encode($out);
}

// Motor del agente de email, colgado de este mismo cron (cada 15 min), porque no se puede crear otra tarea en hPanel.
// Va al final: email-cron.php puede terminar el script si otra vuelta del email está en marcha.
if ($isCli) {
    echo "\n";
    include __DIR__ . '/email-cron.php';
}
