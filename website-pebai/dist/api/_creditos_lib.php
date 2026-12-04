<?php
/*
 * PEBAI · Créditos de Higgsfield (04/12/2026) para Empresa › Créditos.
 * La cuenta de Higgsfield es una y la comparten Daniel y Adrián con el mismo acceso: Higgsfield no dice quién gastó qué.
 * Aquí se guarda una copia de los movimientos (tabla hf_movimientos de la base privada), cada uno con su dueño,
 * y se hace el recuento del reparto a medias:
 *   - Base = lo que había al empezar el reparto = saldo real + gastos netos desde el inicio − recargas desde el inicio.
 *   - Cada uno tiene la mitad de la base más la mitad de cada recarga; gasta lo que se le asigna (gastos − devoluciones).
 *   - Cuadre: saldo de inicio guardado + recargas − gastos + devoluciones (todo desde el inicio) frente al saldo real.
 *
 *   pebai_cred_sincronizar()  → lee saldo y movimientos de Higgsfield (página a página hasta uno ya guardado)
 *   pebai_cred_estado()       → todo lo que pinta la pestaña (recuento, cuadre, movimientos)
 *   pebai_cred_asignar()      → pone o quita el dueño de unos movimientos (los permisos los comprueba quien llama)
 * Sin datos personales ni llaves: la llave vive en private/higgsfield_llave.json (ver _higgsfield_lib.php).
 */
require_once __DIR__ . '/_pebai_lib.php';
require_once __DIR__ . '/_higgsfield_lib.php';

const PEBAI_CRED_PERSONAS = ['daniel' => 'Daniel', 'adrian' => 'Adrián'];
const PEBAI_CRED_CADA = 300;          // se vuelve a leer al abrir la pestaña si la última lectura tiene más de 5 min
const PEBAI_CRED_PAGINAS = 20;        // máximo de páginas por lectura (la primera vez, todo el historial que quepa)
const PEBAI_CRED_TAM = 100;           // movimientos por página
const PEBAI_CRED_DEVOLUCION_S = 600;  // una devolución es del mismo dueño que su gasto si llega dentro de 10 min

function pebai_cred_db(): PDO
{
    static $listo = false;
    $db = pebai_db();
    if (!$listo) {
        $db->exec('CREATE TABLE IF NOT EXISTS hf_movimientos (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            clave TEXT NOT NULL UNIQUE,
            nombre TEXT NOT NULL DEFAULT "",
            creditos REAL NOT NULL DEFAULT 0,
            accion TEXT NOT NULL DEFAULT "",
            fecha TEXT NOT NULL DEFAULT "",
            ts INTEGER NOT NULL DEFAULT 0,
            persona TEXT NOT NULL DEFAULT "",
            asignado_por TEXT NOT NULL DEFAULT "",
            asignado_at TEXT NOT NULL DEFAULT "",
            leido_at TEXT NOT NULL DEFAULT ""
        )');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_hf_mov_ts ON hf_movimientos(ts)');
        $db->exec('CREATE TABLE IF NOT EXISTS hf_estado (clave TEXT PRIMARY KEY, valor TEXT NOT NULL DEFAULT "")');
        $listo = true;
    }
    return $db;
}

function pebai_cred_get(string $k, string $def = ''): string
{
    $q = pebai_cred_db()->prepare('SELECT valor FROM hf_estado WHERE clave = ?');
    $q->execute([$k]);
    $v = pebai_uno($q);
    return $v === false ? $def : (string)$v;
}
function pebai_cred_set(array $pares): void
{
    $q = pebai_cred_db()->prepare('INSERT INTO hf_estado (clave, valor) VALUES (?, ?) ON CONFLICT(clave) DO UPDATE SET valor = excluded.valor');
    foreach ($pares as $k => $v) {
        $q->execute([$k, (string)$v]);
    }
}

/* ------------------------------------------------------------ Lectura del texto de Higgsfield --- */

/** Número de créditos tal como viene («2257.58», «-27», «1,234.5»). */
function pebai_cred_num(string $s): float
{
    $s = trim($s, " \t\"'");
    if (preg_match('/^-?\d{1,3}(,\d{3})+(\.\d+)?$/', $s)) {
        $s = str_replace(',', '', $s);
    }
    return is_numeric($s) ? (float)$s : 0.0;
}

/** «Credits: 2257.58 | Plan: ultra» → ['saldo' => 2257.58, 'plan' => 'ultra']; null si no se entiende. */
function pebai_cred_leer_saldo(string $txt): ?array
{
    if (!preg_match('/Credits\s*:\s*(-?[\d.,]+)/i', $txt, $m)) {
        return null;
    }
    $plan = preg_match('/Plan\s*:\s*([^|\r\n]+)/i', $txt, $p) ? trim($p[1]) : '';
    return ['saldo' => pebai_cred_num($m[1]), 'plan' => $plan];
}

/** Una línea en CSV con comillas: admite "" y \" dentro de las comillas y comas en los nombres entrecomillados. */
function pebai_cred_csv(string $l): array
{
    $out = [];
    $cur = '';
    $dentro = false;
    $n = strlen($l);
    for ($i = 0; $i < $n; $i++) {
        $c = $l[$i];
        if ($dentro) {
            if ($c === '\\' && $i + 1 < $n && ($l[$i + 1] === '"' || $l[$i + 1] === '\\')) {
                $cur .= $l[++$i];
            } elseif ($c === '"' && $i + 1 < $n && $l[$i + 1] === '"') {
                $cur .= '"';
                $i++;
            } elseif ($c === '"') {
                $dentro = false;
            } else {
                $cur .= $c;
            }
        } elseif ($c === '"' && trim($cur) === '') {
            $dentro = true;
            $cur = '';
        } elseif ($c === ',') {
            $out[] = trim($cur);
            $cur = '';
        } else {
            $cur .= $c;
        }
    }
    $out[] = trim($cur);
    return $out;
}

/**
 * Texto de «transactions» → ['items' => [[nombre, creditos (texto), accion, fecha], …], 'next' => cursor|null].
 * Cabecera «items[10]{display_name,credits,action,created_at}:», una línea por movimiento y al final «next_cursor: 10».
 * Si un nombre trae comas sin comillas, lo que sobra se junta en el nombre (créditos, acción y fecha van siempre al final).
 */
function pebai_cred_leer_movimientos(string $txt): ?array
{
    $cols = null;
    $items = [];
    $next = null;
    foreach (preg_split('/\r?\n/', $txt) as $l) {
        if (trim($l) === '') {
            continue;
        }
        if ($cols === null && preg_match('/^\s*items\[\d*\]\{([^}]*)\}\s*:/', $l, $m)) {
            $cols = array_map('trim', explode(',', $m[1]));
            continue;
        }
        if (preg_match('/^\s*next_cursor\s*:\s*(.*)$/', $l, $m)) {
            $c = trim($m[1], " \t\"'");
            $next = ($c === '' || in_array(strtolower($c), ['null', 'none', 'nil', 'false'], true)) ? null : $c;
            continue;
        }
        if ($cols === null) {
            continue;
        }
        $f = pebai_cred_csv(trim($l));
        $nc = count($cols);
        if (count($f) > $nc && ($cols[0] ?? '') === 'display_name') {
            // los últimos campos (créditos, acción, fecha) no llevan comas: el nombre es todo lo de delante, tal cual
            $trozos = explode(',', trim($l));
            $f = array_merge([trim(implode(',', array_slice($trozos, 0, count($trozos) - $nc + 1)))], array_slice($f, count($f) - $nc + 1));
        }
        if (count($f) !== $nc) {
            pebai_log('HIGGSFIELD movimiento sin entender: ' . mb_substr($l, 0, 200));
            continue;
        }
        $r = array_combine($cols, $f);
        $items[] = [(string)($r['display_name'] ?? ''), (string)($r['credits'] ?? '0'), strtolower((string)($r['action'] ?? '')), (string)($r['created_at'] ?? '')];
    }
    if ($cols === null) {
        return null;
    }
    return ['items' => $items, 'next' => $next];
}

/** Créditos con signo y tipo: spend resta (gasto), refund suma (devolución), cualquier otro positivo es una recarga. */
function pebai_cred_tipo(string $accion, float $c): array
{
    if ($accion === 'spend') {
        return [-abs($c), 'gasto'];
    }
    if ($accion === 'refund') {
        return [abs($c), 'devolucion'];
    }
    return $c < 0 ? [$c, 'gasto'] : [$c, 'recarga'];
}

/* ------------------------------------------------------------ Sincronización --- */

/** Llamada a Higgsfield. En las pruebas, $GLOBALS['PEBAI_HF_FALSO'] la sustituye (sin red). */
function pebai_cred_hf(array $llamadas): ?array
{
    if (isset($GLOBALS['PEBAI_HF_FALSO']) && is_callable($GLOBALS['PEBAI_HF_FALSO'])) {
        return ($GLOBALS['PEBAI_HF_FALSO'])($llamadas);
    }
    return pebai_hf_llamar($llamadas);
}
/** Texto de un resultado MCP; null si es un error. */
function pebai_cred_texto($r): ?string
{
    if (!is_array($r) || isset($r['error']) || !empty($r['isError'])) {
        return null;
    }
    $t = '';
    foreach ((array)($r['content'] ?? []) as $c) {
        if (is_array($c) && isset($c['text'])) {
            $t .= $c['text'] . "\n";
        }
    }
    return $t;
}
function pebai_cred_tx(?string $cursor): array
{
    $args = ['size' => PEBAI_CRED_TAM];
    if ($cursor !== null) {
        $args['cursor'] = is_numeric($cursor) ? (int)$cursor : $cursor;
    }
    return ['tools/call', ['name' => 'transactions', 'arguments' => $args]];
}

/**
 * Lee saldo y movimientos nuevos. Con $forzar = false no hace nada si la última lectura tiene menos de 5 min.
 * Un bloqueo de archivo evita dos lecturas a la vez. Devuelve ['ok', 'nuevos', 'error', 'saltado'].
 */
function pebai_cred_sincronizar(bool $forzar = false, int $minimo = PEBAI_CRED_CADA): array
{
    $db = pebai_cred_db();
    // También cuenta el último intento fallido: si Higgsfield no responde, no se reintenta en cada apertura de la pestaña
    $ultima = max((int)pebai_cred_get('leido_ts', '0'), (int)pebai_cred_get('error_ts', '0'));
    if (!$forzar && $ultima > time() - $minimo) {
        return ['ok' => true, 'nuevos' => 0, 'saltado' => true];
    }
    $fh = @fopen(pebai_private_dir() . '/higgsfield_sync.lock', 'c');
    if (!$fh || !flock($fh, LOCK_EX | LOCK_NB)) {
        return ['ok' => true, 'nuevos' => 0, 'saltado' => true, 'ocupado' => true];
    }
    try {
        $fallo = static function (string $msg) {
            pebai_cred_set(['error' => $msg, 'error_ts' => time()]);
            return ['ok' => false, 'nuevos' => 0, 'error' => $msg];
        };
        if (!pebai_hf_conectado() && !isset($GLOBALS['PEBAI_HF_FALSO'])) {
            return $fallo('desconectado');
        }
        $res = pebai_cred_hf([['tools/call', ['name' => 'balance', 'arguments' => new stdClass()]], pebai_cred_tx(null)]);
        if ($res === null) {
            return $fallo('desconectado');
        }
        $saldo = pebai_cred_leer_saldo((string)pebai_cred_texto($res[0] ?? null));
        $pag = pebai_cred_leer_movimientos((string)pebai_cred_texto($res[1] ?? null));
        if (!$saldo || !$pag) {
            pebai_log('HIGGSFIELD respuesta sin entender: ' . mb_substr(json_encode($res), 0, 400));
            return $fallo('respuesta');
        }
        $primera = pebai_cred_get('primera_ok') === '';
        $ins = $db->prepare('INSERT OR IGNORE INTO hf_movimientos (clave, nombre, creditos, accion, fecha, ts, leido_at) VALUES (?, ?, ?, ?, ?, ?, ?)');
        $ahora = date('Y-m-d H:i:s');
        $nuevos = 0;
        $paginas = 1;
        $completa = false;
        while (true) {
            $conocido = false;
            foreach ($pag['items'] as [$nombre, $cred, $accion, $fecha]) {
                [$c] = pebai_cred_tipo($accion, pebai_cred_num($cred));
                try {
                    $ts = (new DateTimeImmutable($fecha))->getTimestamp();
                } catch (Throwable $e) {
                    $ts = 0;
                }
                $clave = hash('sha256', $nombre . '|' . $cred . '|' . $accion . '|' . $fecha);
                $ins->execute([$clave, mb_substr($nombre, 0, 200), $c, mb_substr($accion, 0, 40), mb_substr($fecha, 0, 40), $ts, $ahora]);
                if ($ins->rowCount()) {
                    $nuevos++;
                } else {
                    $conocido = true;
                }
            }
            if ($pag['next'] === null || !$pag['items']) {
                $completa = true;
                break;
            }
            if (($conocido && !$primera) || $paginas >= PEBAI_CRED_PAGINAS) {
                break;
            }
            $r = pebai_cred_hf([pebai_cred_tx($pag['next'])]);
            $pag = $r === null ? null : pebai_cred_leer_movimientos((string)pebai_cred_texto($r[0] ?? null));
            if (!$pag) {
                // Lo leído se queda; la primera lectura se repite entera la próxima vez
                pebai_cred_set(['saldo' => $saldo['saldo'], 'plan' => $saldo['plan'], 'leido_ts' => time()]);
                return $fallo($r === null ? 'desconectado' : 'respuesta');
            }
            $paginas++;
        }
        $set = ['saldo' => $saldo['saldo'], 'plan' => $saldo['plan'], 'leido_ts' => time(), 'error' => '', 'error_ts' => ''];
        if ($primera) {
            // El reparto empieza en la primera lectura: el saldo de ahora es el de inicio
            $set += ['primera_ok' => '1', 'inicio_ts' => time(), 'saldo_inicio' => $saldo['saldo'], 'historia_completa' => $completa ? '1' : ''];
        } elseif ($completa) {
            $set['historia_completa'] = '1';
        }
        pebai_cred_set($set);
        pebai_cred_auto_devoluciones();
        return ['ok' => true, 'nuevos' => $nuevos, 'paginas' => $paginas];
    } finally {
        flock($fh, LOCK_UN);
        fclose($fh);
    }
}

/**
 * Cada devolución sin dueño puesto a mano toma el del gasto que devuelve: mismo nombre, mismos créditos con signo contrario,
 * hecho como mucho 10 min antes. Si hay varios, el más cercano que no se haya llevado ya otra devolución.
 */
function pebai_cred_auto_devoluciones(): void
{
    $db = pebai_cred_db();
    $devs = $db->query("SELECT id, nombre, creditos, ts, persona, asignado_por FROM hf_movimientos WHERE accion = 'refund' ORDER BY ts, id")->fetchAll();
    if (!$devs) {
        return;
    }
    $q = $db->prepare("SELECT id, persona FROM hf_movimientos WHERE accion <> 'refund' AND creditos < 0 AND nombre = ? AND ABS(creditos + ?) < 0.005 AND ts <= ? AND ts >= ? ORDER BY ts DESC, id DESC");
    $upd = $db->prepare("UPDATE hf_movimientos SET persona = ?, asignado_por = 'auto', asignado_at = ? WHERE id = ?");
    $usados = [];
    $ahora = date('Y-m-d H:i:s');
    foreach ($devs as $d) {
        if ($d['asignado_por'] !== '' && $d['asignado_por'] !== 'auto') {
            continue;   // puesto a mano: manda la persona
        }
        $q->execute([$d['nombre'], (float)$d['creditos'], (int)$d['ts'], (int)$d['ts'] - PEBAI_CRED_DEVOLUCION_S]);
        $gasto = null;
        foreach ($q->fetchAll() as $g) {
            if (!isset($usados[$g['id']])) {
                $gasto = $g;
                break;
            }
        }
        if (!$gasto) {
            continue;
        }
        $usados[$gasto['id']] = true;
        if ($gasto['persona'] !== $d['persona']) {
            if ($gasto['persona'] === '') {
                $db->prepare("UPDATE hf_movimientos SET persona = '', asignado_por = '', asignado_at = '' WHERE id = ?")->execute([$d['id']]);
            } else {
                $upd->execute([$gasto['persona'], $ahora, $d['id']]);
            }
        }
    }
}

/* ------------------------------------------------------------ Asignar --- */

/** La persona del reparto de quien está dentro: su usuario si es daniel o adrian; si no, por su rol. */
function pebai_cred_yo(): string
{
    $yo = function_exists('pebai_yo') ? pebai_yo() : null;
    $u = (string)($yo['usuario'] ?? '');
    if (isset(PEBAI_CRED_PERSONAS[$u])) {
        return $u;
    }
    return ($yo['rol'] ?? '') === 'admin' ? 'daniel' : 'adrian';
}

/**
 * Pone $persona ('' = sin asignar) a los movimientos $ids. Las recargas no se asignan (son a medias).
 * $soloDe: si no es null, solo se pueden tocar movimientos sin dueño o de esa persona, y solo darlos a esa persona o quitarlos
 * (es lo que puede un socio). Devuelve ['ok' => bool, 'n' => cambiados, 'error' => …, 'code' => http].
 */
function pebai_cred_asignar(array $ids, string $persona, string $quien, ?string $soloDe = null): array
{
    if ($persona !== '' && !isset(PEBAI_CRED_PERSONAS[$persona])) {
        return ['ok' => false, 'error' => 'Persona desconocida.', 'code' => 422];
    }
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn($x) => $x > 0)));
    if (!$ids || count($ids) > 500) {
        return ['ok' => false, 'error' => 'Elige entre 1 y 500 movimientos.', 'code' => 422];
    }
    if ($soloDe !== null && $persona !== '' && $persona !== $soloDe) {
        return ['ok' => false, 'error' => 'Solo puedes asignarte movimientos a ti.', 'code' => 403];
    }
    $db = pebai_cred_db();
    $q = $db->prepare('SELECT id, persona, creditos, accion FROM hf_movimientos WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
    $q->execute($ids);
    $filas = $q->fetchAll();
    if (count($filas) !== count($ids)) {
        return ['ok' => false, 'error' => 'Algún movimiento ya no existe. Recarga la pestaña.', 'code' => 404];
    }
    foreach ($filas as $f) {
        if ($soloDe !== null && $f['persona'] !== '' && $f['persona'] !== $soloDe) {
            return ['ok' => false, 'error' => 'Ese movimiento es de otra persona: solo Daniel lo puede cambiar.', 'code' => 403];
        }
    }
    $ahora = date('Y-m-d H:i:s');
    $upd = $db->prepare('UPDATE hf_movimientos SET persona = ?, asignado_por = ?, asignado_at = ? WHERE id = ?');
    $n = 0;
    $db->beginTransaction();
    foreach ($filas as $f) {
        [, $tipo] = pebai_cred_tipo((string)$f['accion'], (float)$f['creditos']);
        if ($tipo === 'recarga') {
            continue;
        }
        $upd->execute([$persona, $persona === '' ? '' : ($quien !== '' ? $quien : 'panel'), $persona === '' ? '' : $ahora, (int)$f['id']]);
        $n++;
    }
    $db->commit();
    pebai_cred_auto_devoluciones();
    return ['ok' => true, 'n' => $n];
}

/** Cambia la fecha de inicio del reparto (solo Daniel). El saldo de inicio se recalcula con el saldo real y lo guardado. */
function pebai_cred_poner_inicio(int $ts): array
{
    $db = pebai_cred_db();
    if (pebai_cred_get('primera_ok') === '') {
        return ['ok' => false, 'error' => 'Aún no se ha leído Higgsfield ni una vez.', 'code' => 422];
    }
    if ($ts > time() + 60) {
        return ['ok' => false, 'error' => 'La fecha de inicio no puede ser futura.', 'code' => 422];
    }
    $minTs = (int)pebai_uno($db->query('SELECT COALESCE(MIN(ts), 0) FROM hf_movimientos'));
    if (pebai_cred_get('historia_completa') === '' && $minTs && $ts < $minTs) {
        return ['ok' => false, 'error' => 'Solo hay movimientos guardados desde el ' . date('d/m/Y H:i', $minTs) . ': elige esa fecha o una posterior.', 'code' => 422];
    }
    $q = $db->prepare('SELECT COALESCE(SUM(creditos), 0) FROM hf_movimientos WHERE ts >= ?');
    $q->execute([$ts]);
    $neto = (float)pebai_uno($q);   // recargas + devoluciones − gastos desde la nueva fecha
    $saldo = (float)pebai_cred_get('saldo', '0');
    pebai_cred_set(['inicio_ts' => $ts, 'saldo_inicio' => round($saldo - $neto, 2)]);
    return ['ok' => true];
}

/**
 * Fecha en que caducan los créditos (AAAA-MM-DD; '' = no caducan). Solo Daniel (lo comprueba quien llama).
 * Con la suscripción cancelada, lo que quede en Higgsfield se pierde ese día: la pestaña enseña la cuenta atrás.
 */
function pebai_cred_poner_caduca(string $f): array
{
    $f = trim($f);
    if ($f !== '' && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $f) || !checkdate((int)substr($f, 5, 2), (int)substr($f, 8, 2), (int)substr($f, 0, 4)))) {
        return ['ok' => false, 'error' => 'Fecha no válida.', 'code' => 422];
    }
    pebai_cred_set(['caduca' => $f]);
    return ['ok' => true];
}

/* ------------------------------------------------------------ Recuento --- */

/** Todo lo que pinta la pestaña Créditos. Cuentas en centésimas para no arrastrar decimales. */
function pebai_cred_estado(int $limite = 2000): array
{
    $db = pebai_cred_db();
    $c = static fn($x) => (int)round(((float)$x) * 100);
    $cr = static fn(int $x) => round($x / 100, 2);
    $saldo = $c(pebai_cred_get('saldo', '0'));
    $hay = pebai_cred_get('primera_ok') !== '';
    $inicio = (int)pebai_cred_get('inicio_ts', '0');
    $saldoInicio = $c(pebai_cred_get('saldo_inicio', '0'));
    $leido = (int)pebai_cred_get('leido_ts', '0');
    $error = pebai_cred_get('error');
    $lunes = strtotime('monday this week');
    $hace30 = strtotime('today') - 29 * 86400;

    $tot = ['gastos' => 0, 'devoluciones' => 0, 'recargas' => 0];
    $per = [];
    foreach (array_keys(PEBAI_CRED_PERSONAS) + [2 => ''] as $p) {
        $per[$p] = ['gastado' => 0, 'semana' => 0, 'n' => 0];
    }
    $sinN = 0;
    $diario = [];
    for ($t = $hace30; $t <= time(); $t += 86400) {
        $diario[date('Y-m-d', $t)] = ['daniel' => 0, 'adrian' => 0, '' => 0];
    }
    $movs = [];
    $meses = [];
    $herr = [];
    $todos = $db->query('SELECT id, nombre, creditos, accion, fecha, ts, persona, asignado_por, asignado_at FROM hf_movimientos ORDER BY ts DESC, id DESC')->fetchAll();
    foreach ($todos as $m) {
        $cent = $c($m['creditos']);
        [, $tipo] = pebai_cred_tipo((string)$m['accion'], (float)$m['creditos']);
        $ts = (int)$m['ts'];
        $dentro = $hay && $ts >= $inicio;
        $p = isset($per[$m['persona']]) ? $m['persona'] : '';
        if ($dentro) {
            if ($tipo === 'gasto') {
                $tot['gastos'] += -$cent;
            } elseif ($tipo === 'devolucion') {
                $tot['devoluciones'] += $cent;
            } else {
                $tot['recargas'] += $cent;
            }
            if ($tipo !== 'recarga') {
                // Gasto por herramienta (nombre del modelo en Higgsfield), desde el inicio del reparto y por persona
                $hk = $m['nombre'] !== '' ? $m['nombre'] : '—';
                $herr[$hk] ??= ['total' => 0, 'daniel' => 0, 'adrian' => 0, '' => 0, 'n' => 0];
                $herr[$hk]['total'] += -$cent;
                $herr[$hk][$p] += -$cent;
                if ($cent !== 0) {
                    $herr[$hk]['n']++;
                }
                $per[$p]['gastado'] += -$cent;   // gasto suma, devolución resta
                if ($ts >= $lunes) {
                    $per[$p]['semana'] += -$cent;
                }
                if ($cent !== 0) {
                    $per[$p]['n']++;
                }
            }
        }
        if ($tipo !== 'recarga' && $ts >= $hace30) {
            $dia = date('Y-m-d', $ts);
            if (isset($diario[$dia])) {
                $diario[$dia][$p] += -$cent;
            }
        }
        $mes = date('Y-m', $ts);
        $meses[$mes] = true;
        if (count($movs) < $limite) {
            $movs[] = ['id' => (int)$m['id'], 'nombre' => $m['nombre'], 'creditos' => $cr($cent), 'tipo' => $tipo, 'fecha' => date('Y-m-d H:i', $ts), 'mes' => $mes,
                       'persona' => $p, 'auto' => $m['asignado_por'] === 'auto', 'por' => $m['asignado_por'], 'antes' => !$dentro];
        }
    }
    $neto = $tot['gastos'] - $tot['devoluciones'];
    $base = $saldo + $neto - $tot['recargas'];
    $esperado = $saldoInicio + $tot['recargas'] - $tot['gastos'] + $tot['devoluciones'];
    $dif = $saldo - $esperado;
    $mitad = intdiv($base + $tot['recargas'], 2);
    $personas = [];
    foreach (PEBAI_CRED_PERSONAS as $k => $nombre) {
        $personas[$k] = ['nombre' => $nombre, 'mitad' => $cr($mitad), 'gastado' => $cr($per[$k]['gastado']), 'queda' => $cr($mitad - $per[$k]['gastado']),
                         'semana' => $cr($per[$k]['semana']), 'n' => $per[$k]['n']];
    }
    $dias = [];
    foreach ($diario as $d => $v) {
        $dias[] = ['dia' => $d, 'daniel' => $cr($v['daniel']), 'adrian' => $cr($v['adrian']), 'sin' => $cr($v[''])];
    }
    uasort($herr, static fn($x, $y) => $y['total'] <=> $x['total']);
    $herramientas = [];
    foreach ($herr as $nom => $h) {
        if ($h['total'] <= 0) {
            continue;   // sin gasto neto (p. ej. modelos gratis o devueltos enteros)
        }
        $herramientas[] = ['nombre' => (string)$nom, 'total' => $cr($h['total']), 'daniel' => $cr($h['daniel']), 'adrian' => $cr($h['adrian']), 'sin' => $cr($h['']), 'n' => $h['n']];
    }
    $minTs = $todos ? (int)end($todos)['ts'] : 0;
    krsort($meses);
    return [
        'hay' => $hay,
        'conectado' => pebai_hf_conectado() || isset($GLOBALS['PEBAI_HF_FALSO']),
        'error' => $error,
        'saldo' => $cr($saldo), 'plan' => pebai_cred_get('plan'),
        'leido' => $leido ? date('Y-m-d H:i:s', $leido) : '', 'leido_hace' => $leido ? time() - $leido : null,
        'inicio' => $inicio ? date('Y-m-d\TH:i', $inicio) : '', 'saldo_inicio' => $cr($saldoInicio),
        'caduca' => pebai_cred_get('caduca'),   // AAAA-MM-DD o '' (añadido el 04/12/2026)
        'historia_desde' => $minTs ? date('Y-m-d H:i', $minTs) : '', 'historia_completa' => pebai_cred_get('historia_completa') !== '',
        'total' => ['base' => $cr($base), 'gastos' => $cr($tot['gastos']), 'devoluciones' => $cr($tot['devoluciones']), 'recargas' => $cr($tot['recargas']),
                    'neto' => $cr($neto), 'esperado' => $cr($esperado), 'diferencia' => $cr($dif), 'cuadra' => abs($dif) < 1,
                    'sin_n' => $per['']['n'], 'sin_creditos' => $cr($per['']['gastado'])],
        'personas' => $personas,
        'diario' => $dias,
        'herramientas' => $herramientas,   // añadido el 04/12/2026 (gasto por herramienta, de más a menos)
        'meses' => array_keys($meses),
        'movimientos' => $movs, 'total_movimientos' => count($todos),
    ];
}

/** Saldo guardado (para la tarjeta del menú) sin leer Higgsfield; null si aún no hay lectura. */
function pebai_cred_saldo_guardado(): ?float
{
    try {
        return pebai_cred_get('primera_ok') === '' ? null : (float)pebai_cred_get('saldo', '0');
    } catch (Throwable $e) {
        return null;
    }
}
