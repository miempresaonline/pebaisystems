<?php
/*
 * PEBAI · Panel — Contenido › Contenido diciembre (26/11/2026). Calendario de publicación que pidió Daniel.
 * Reparto semanal: vídeos Dani 2 (Trucos de IA) y Adrián 2 (Empresas); carruseles 1 y 1; historias 6 días (no el sábado):
 * Dani lunes, miércoles y viernes; Adrián martes, jueves y domingo. Las historias son fijas; vídeos y carruseles se mueven.
 * Las ideas iniciales salen del plan de contenido de Adrián (16/11). Se guarda en leads.sqlite (lo usan Daniel y Adrián).
 * Lo incluye panel/index.php después de comprobar la sesión: usa $auth, csrf(), json_out() y pebai_quien().
 *   GET  ?plan=1            → piezas, historias hechas y cifras por semana
 *   POST action=plan op=…   → mover · guardar · crear · borrar · historia · cifra
 */
if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(404);
    exit;
}

const PLAN_DESDE = '2026-11-30';   // lunes de la primera semana
const PLAN_SEMANAS = 4;            // 30/11 – 27/12 (la semana del 28/12 es de descanso y grabación)
const PLAN_AUTORES = ['daniel', 'adrian'];
const PLAN_TIPOS = ['video', 'carrusel'];
const PLAN_CIFRAS = ['vistas', 'comentarios', 'emails', 'consultorias'];

function plan_db(): PDO
{
    static $listo = false;
    $db = pebai_db();
    if ($listo) {
        return $db;
    }
    $db->exec('CREATE TABLE IF NOT EXISTS plan_piezas (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        tipo TEXT NOT NULL,
        autor TEXT NOT NULL,
        codigo TEXT NOT NULL DEFAULT "",
        titulo TEXT NOT NULL,
        palabra TEXT NOT NULL DEFAULT "",
        regalo INTEGER NOT NULL DEFAULT 0,
        fecha TEXT,
        orden INTEGER NOT NULL DEFAULT 0,
        hecho INTEGER NOT NULL DEFAULT 0,
        cambio_at TEXT NOT NULL DEFAULT "",
        cambio_por TEXT NOT NULL DEFAULT ""
    )');
    $db->exec('CREATE TABLE IF NOT EXISTS plan_historias (fecha TEXT PRIMARY KEY, hecho INTEGER NOT NULL DEFAULT 0, por TEXT NOT NULL DEFAULT "")');
    $db->exec('CREATE TABLE IF NOT EXISTS plan_cifras (lunes TEXT PRIMARY KEY, vistas INTEGER, comentarios INTEGER, emails INTEGER, consultorias INTEGER)');
    if (!(int)$db->query('SELECT COUNT(*) FROM plan_piezas')->fetchColumn()) {
        plan_semilla($db);
    }
    $listo = true;
    return $db;
}

/* Ideas del plan de Adrián y su primera colocación: vídeos de Dani lunes y jueves, de Adrián martes y viernes;
   carrusel de Dani el miércoles y de Adrián el domingo. Lo que no cabe se queda en el banco (fecha vacía). */
function plan_semilla(PDO $db): void
{
    $ideas = [
        // [tipo, autor, código, título, palabra]
        ['video', 'daniel', 'A2', 'Le he pasado a Claude 200 facturas', 'FACTURAS'],
        ['video', 'daniel', 'A1', 'He clonado mi voz y mi cara', 'AVATAR'],
        ['video', 'daniel', 'A4', 'Deja de usar ChatGPT así', 'PROMPTS'],
        ['video', 'daniel', 'A3', 'Este anuncio no lo ha grabado nadie', 'ANUNCIO'],
        ['video', 'daniel', 'A5', 'Tu presentación de la semana en 3 minutos', 'PRESENTACIÓN'],
        ['video', 'daniel', 'A8', '3 herramientas de IA que parecen ilegales', ''],
        ['video', 'daniel', 'A6', 'Tu foto de LinkedIn te está costando clientes', 'FOTO'],
        ['video', 'daniel', 'A9', 'Le he pedido a la IA un negocio con 0 €', 'NEGOCIO'],
        ['video', 'daniel', 'A7', 'Un libro de 300 páginas en 4 minutos', 'LIBRO'],
        ['video', 'daniel', 'A11', 'Convierte cualquier foto en un vídeo de cine', 'CINE'],
        ['video', 'daniel', 'A12', 'Este truco de Claude lo conoce el 1 %', 'TRUCO'],
        ['video', 'daniel', 'A10', 'Tu jefe no sabe que puedes hacer esto', 'CORREO'],
        ['video', 'adrian', 'B1', 'Tu empresa pierde clientes a las 21:00', 'WHATSAPP'],
        ['video', 'adrian', 'B5', 'Lo que nos dijo un cliente antes de automatizar', ''],
        ['video', 'adrian', 'B2', '¿Cuántas horas pierde tu equipo copiando datos?', 'HORAS'],
        ['video', 'adrian', 'B4', 'Si preguntas a ChatGPT por tu sector, ¿sales tú?', 'GEO'],
        ['video', 'adrian', 'B3', 'Así automatizaría yo [empresa conocida]', ''],
        ['video', 'adrian', 'B9', 'La IA no quitará trabajo en tu empresa, sino en tu competencia', ''],
        ['video', 'adrian', 'B8', 'Hemos llamado a 10 empresas: 6 no contestaron', 'LLAMADAS'],
        ['video', 'adrian', 'B10', 'Qué haría con 1.000 € de IA en una pyme', '1000'],
        ['video', 'adrian', 'B6', '3 errores al meter IA en una empresa', ''],
        ['video', 'adrian', 'B7', 'No necesitas un software de 30.000 €', 'SOFTWARE'],
        ['video', 'adrian', 'B11', 'Un día montando un sistema de IA para un cliente', ''],
        ['video', 'adrian', 'B12', 'La pregunta que hacemos a todas las empresas', ''],
        ['carrusel', 'daniel', 'CA1', '10 prompts de Claude que ahorran 5 horas', 'PROMPTS'],
        ['carrusel', 'daniel', 'CA2', 'Un anuncio con IA en 5 pasos', 'ANUNCIO'],
        ['carrusel', 'daniel', 'CA3', 'ChatGPT vs Claude vs Gemini', ''],
        ['carrusel', 'daniel', 'CA5', 'La fórmula del prompt perfecto', 'FORMULA'],
        ['carrusel', 'daniel', 'CA4', '7 herramientas de IA gratis', ''],
        ['carrusel', 'daniel', 'CA6', 'Antes y después: fotos de producto con IA', 'FOTOS'],
        ['carrusel', 'adrian', 'CB1', '5 tareas de tu empresa que la IA ya hace', ''],
        ['carrusel', 'adrian', 'CB3', 'Caso real: de 3 horas al día a 10 minutos', ''],
        ['carrusel', 'adrian', 'CB2', 'Cuánto cuesta NO automatizar', 'HORAS'],
        ['carrusel', 'adrian', 'CB4', 'Checklist: ¿está tu empresa lista para la IA?', ''],
        ['carrusel', 'adrian', 'CB5', 'Qué es GEO y cómo te recomiendan las IAs', 'GEO'],
        ['carrusel', 'adrian', 'CB6', 'Licencias vs software propio a 3 años', ''],
        ['carrusel', 'adrian', 'CB7', '4 señales de que tu atención al cliente necesita IA', 'WHATSAPP'],
    ];
    // Huecos por semana (días desde el lunes) para cada tipo y autor
    $huecos = ['video|daniel' => [0, 3], 'video|adrian' => [1, 4], 'carrusel|daniel' => [2], 'carrusel|adrian' => [6]];
    $fechas = [];
    foreach ($huecos as $k => $dias) {
        for ($s = 0; $s < PLAN_SEMANAS; $s++) {
            foreach ($dias as $d) {
                $fechas[$k][] = date('Y-m-d', strtotime(PLAN_DESDE . ' +' . ($s * 7 + $d) . ' days'));
            }
        }
    }
    $usado = [];
    $ins = $db->prepare('INSERT INTO plan_piezas (tipo, autor, codigo, titulo, palabra, fecha, orden, cambio_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
    $db->beginTransaction();
    foreach ($ideas as $i => [$tipo, $autor, $cod, $tit, $pal]) {
        $k = "$tipo|$autor";
        $n = $usado[$k] ?? 0;
        $usado[$k] = $n + 1;
        $ins->execute([$tipo, $autor, $cod, $tit, $pal, $fechas[$k][$n] ?? null, $i, date('Y-m-d H:i:s')]);
    }
    $db->commit();
}

function plan_estado(): array
{
    $db = plan_db();
    // Lo que quede fuera del calendario (p. ej. la antigua semana 5) vuelve al banco
    $fin = date('Y-m-d', strtotime(PLAN_DESDE . ' +' . (PLAN_SEMANAS * 7 - 1) . ' days'));
    $db->prepare('UPDATE plan_piezas SET fecha = NULL WHERE fecha > ?')->execute([$fin]);
    $piezas = $db->query('SELECT id, tipo, autor, codigo, titulo, palabra, regalo, fecha, orden, hecho, cambio_at, cambio_por FROM plan_piezas ORDER BY orden, id')->fetchAll();
    foreach ($piezas as &$p) {
        foreach (['id', 'regalo', 'orden', 'hecho'] as $k) {
            $p[$k] = (int)$p[$k];
        }
    }
    unset($p);
    $hist = [];
    foreach ($db->query('SELECT fecha, hecho FROM plan_historias WHERE hecho = 1') as $r) {
        $hist[$r['fecha']] = 1;
    }
    $cifras = [];
    foreach ($db->query('SELECT * FROM plan_cifras') as $r) {
        $cifras[$r['lunes']] = array_map(fn($k) => $r[$k] === null ? null : (int)$r[$k], array_combine(PLAN_CIFRAS, PLAN_CIFRAS));
    }
    return ['ok' => true, 'desde' => PLAN_DESDE, 'semanas' => PLAN_SEMANAS, 'hoy' => date('Y-m-d'),
        'historias' => ['daniel' => [0, 2, 4], 'adrian' => [1, 3, 6]],
        'piezas' => $piezas, 'hechas' => (object)$hist, 'cifras' => (object)$cifras];
}

function plan_fecha_ok(?string $f): bool
{
    if ($f === null) {
        return true;
    }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $f)) {
        return false;
    }
    $fin = date('Y-m-d', strtotime(PLAN_DESDE . ' +' . (PLAN_SEMANAS * 7 - 1) . ' days'));
    return $f >= PLAN_DESDE && $f <= $fin;
}

if ($auth && isset($_GET['plan'])) {
    session_write_close();
    try {
        json_out(plan_estado() + ['csrf' => csrf()]);
    } catch (Throwable $e) {
        pebai_log('PLAN panel: ' . $e->getMessage());
        json_out(['ok' => false, 'error' => 'No se ha podido cargar el calendario.'], 500);
    }
}

if ($auth && ($_POST['action'] ?? '') === 'plan') {
    if (!hash_equals($_SESSION['csrf'] ?? '', $_POST['csrf'] ?? '')) {
        json_out(['ok' => false, 'error' => 'Sesión caducada. Recarga la página.'], 400);
    }
    $db = plan_db();
    $op = (string)($_POST['op'] ?? '');
    $id = (int)($_POST['id'] ?? 0);
    $ahora = date('Y-m-d H:i:s');
    $quien = pebai_quien();
    $txt = fn(string $k, int $max) => trim(mb_substr(preg_replace('/\s+/u', ' ', (string)($_POST[$k] ?? '')), 0, $max));
    try {
        if ($op === 'mover') {
            $f = ($_POST['fecha'] ?? '') === '' ? null : (string)$_POST['fecha'];
            if (!plan_fecha_ok($f)) {
                json_out(['ok' => false, 'error' => 'Ese día está fuera del calendario.'], 422);
            }
            $db->prepare('UPDATE plan_piezas SET fecha = ?, cambio_at = ?, cambio_por = ? WHERE id = ?')->execute([$f, $ahora, $quien, $id]);
        } elseif ($op === 'guardar' || $op === 'crear') {
            $titulo = $txt('titulo', 140);
            if ($titulo === '') {
                json_out(['ok' => false, 'error' => 'Ponle un título.'], 422);
            }
            $palabra = mb_strtoupper(preg_replace('/[^\p{L}\p{N}]/u', '', $txt('palabra', 24)));
            $regalo = (int)!empty($_POST['regalo']);
            $hecho = (int)!empty($_POST['hecho']);
            if ($op === 'guardar') {
                $db->prepare('UPDATE plan_piezas SET titulo = ?, palabra = ?, regalo = ?, hecho = ?, cambio_at = ?, cambio_por = ? WHERE id = ?')
                    ->execute([$titulo, $palabra, $regalo, $hecho, $ahora, $quien, $id]);
            } else {
                $tipo = (string)($_POST['tipo'] ?? '');
                $autor = (string)($_POST['autor'] ?? '');
                if (!in_array($tipo, PLAN_TIPOS, true) || !in_array($autor, PLAN_AUTORES, true)) {
                    json_out(['ok' => false, 'error' => 'Tipo o persona no válidos.'], 422);
                }
                $orden = (int)$db->query('SELECT COALESCE(MAX(orden), 0) + 1 FROM plan_piezas')->fetchColumn();
                $db->prepare('INSERT INTO plan_piezas (tipo, autor, titulo, palabra, regalo, orden, cambio_at, cambio_por) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
                    ->execute([$tipo, $autor, $titulo, $palabra, $regalo, $orden, $ahora, $quien]);
            }
        } elseif ($op === 'hecho') {
            $db->prepare('UPDATE plan_piezas SET hecho = ?, cambio_at = ?, cambio_por = ? WHERE id = ?')->execute([(int)!empty($_POST['hecho']), $ahora, $quien, $id]);
        } elseif ($op === 'borrar') {
            $db->prepare('DELETE FROM plan_piezas WHERE id = ?')->execute([$id]);
        } elseif ($op === 'historia') {
            $f = (string)($_POST['fecha'] ?? '');
            if (!plan_fecha_ok($f) || $f === '') {
                json_out(['ok' => false, 'error' => 'Día no válido.'], 422);
            }
            $db->prepare('INSERT OR REPLACE INTO plan_historias (fecha, hecho, por) VALUES (?, ?, ?)')
                ->execute([$f, (int)!empty($_POST['hecho']), $quien]);
        } elseif ($op === 'cifra') {
            $lunes = (string)($_POST['lunes'] ?? '');
            $k = (string)($_POST['k'] ?? '');
            if (!plan_fecha_ok($lunes) || !in_array($k, PLAN_CIFRAS, true)) {
                json_out(['ok' => false, 'error' => 'Dato no válido.'], 422);
            }
            $v = trim((string)($_POST['v'] ?? ''));
            $v = $v === '' ? null : max(0, (int)preg_replace('/\D/', '', $v));
            $db->prepare('INSERT OR IGNORE INTO plan_cifras (lunes) VALUES (?)')->execute([$lunes]);
            $db->prepare("UPDATE plan_cifras SET $k = ? WHERE lunes = ?")->execute([$v, $lunes]);
        } else {
            json_out(['ok' => false, 'error' => 'Acción no válida.'], 422);
        }
        json_out(plan_estado());
    } catch (Throwable $e) {
        pebai_log('PLAN guardar: ' . $e->getMessage());
        json_out(['ok' => false, 'error' => 'No se ha podido guardar.'], 500);
    }
}
