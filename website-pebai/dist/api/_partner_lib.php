<?php
/*
 * PEBAI · Media Partner (23/12/2026): personas que consiguen que un negocio pida una muestra gratis de PEBAI Media.
 *   pebai_mp_db()      → tablas mp_solicitudes y mp_pasos en la base privada del panel (leads.sqlite)
 *   pebai_mp_encaje()  → de 0 a 9 según sus respuestas, para saber a quién escribir primero
 *   pebai_mp_estado()  → lo que enseña el panel en Partners › Media Partner
 * Las visitas a cada paso se guardan sumadas por día, paso y origen: sin cookies ni identificadores.
 */
require_once __DIR__ . '/_pebai_lib.php';

const PEBAI_MP_TIPOS = ['bar' => 'Bar o restaurante', 'clinica' => 'Clínica', 'pelu' => 'Peluquería o estética', 'reformas' => 'Reformas', 'inmo' => 'Inmobiliaria',
    'taller' => 'Taller', 'gym' => 'Gimnasio', 'comercio' => 'Comercio', 'asesoria' => 'Asesoría', 'otro' => 'Otro'];
const PEBAI_MP_RELACION = ['trabajo' => 'Trabaja con ellos', 'cercano' => 'Son familia o amigos', 'cliente' => 'Es cliente', 'vista' => 'Solo de vista'];
const PEBAI_MP_TRATO = ['diario' => 'Casi todos los días', 'semanal' => 'Todas las semanas', 'aveces' => 'De vez en cuando', 'nunca' => 'Casi nunca'];
const PEBAI_MP_PUNTOS = [
    'relacion' => ['trabajo' => 3, 'cercano' => 3, 'cliente' => 2, 'vista' => 0],
    'trato' => ['diario' => 3, 'semanal' => 2, 'aveces' => 1, 'nunca' => 0],
];

function pebai_mp_db(): PDO
{
    static $listo = false;
    $db = pebai_db();
    if (!$listo) {
        $db->exec('CREATE TABLE IF NOT EXISTS mp_solicitudes (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            created_at TEXT NOT NULL,
            estado TEXT NOT NULL DEFAULT "nuevo",
            estado_at TEXT NOT NULL DEFAULT "",
            estado_por TEXT NOT NULL DEFAULT "",
            nombre TEXT NOT NULL,
            telefono TEXT NOT NULL,
            negocios TEXT NOT NULL DEFAULT "",
            relacion TEXT NOT NULL DEFAULT "",
            trato TEXT NOT NULL DEFAULT "",
            primero TEXT NOT NULL DEFAULT "",
            mensaje TEXT NOT NULL DEFAULT "",
            encaje INTEGER NOT NULL DEFAULT 0,
            origen TEXT NOT NULL DEFAULT "",
            ip_hash TEXT NOT NULL DEFAULT ""
        )');
        $db->exec('CREATE TABLE IF NOT EXISTS mp_pasos (
            fecha TEXT NOT NULL,
            paso INTEGER NOT NULL,
            origen TEXT NOT NULL DEFAULT "",
            n INTEGER NOT NULL DEFAULT 0,
            PRIMARY KEY (fecha, paso, origen)
        )');
        $listo = true;
    }
    return $db;
}

/** De 0 a 9: hasta 3 por los negocios que conoce, 3 por la confianza y 3 por la frecuencia. El mensaje lo valora Daniel. */
function pebai_mp_encaje(array $negocios, string $relacion, string $trato): int
{
    return min(3, count($negocios)) + (PEBAI_MP_PUNTOS['relacion'][$relacion] ?? 0) + (PEBAI_MP_PUNTOS['trato'][$trato] ?? 0);
}

/** Teléfono sin adornos y sin el 34 de España. '' si no vale. */
function pebai_mp_telefono(string $v): string
{
    $fuera = (bool)preg_match('/^\s*(\+|00)/', $v);
    $d = preg_replace('/^00/', '', preg_replace('/\D+/', '', $v));
    if (strlen($d) === 11 && str_starts_with($d, '34')) {
        $d = substr($d, 2);
    } elseif ($fuera) {
        return strlen($d) >= 8 && strlen($d) <= 15 ? '+' . $d : '';
    }
    return preg_match('/^[67]\d{8}$/', $d) ? $d : '';
}

function pebai_mp_origen(string $v): string
{
    return substr(preg_replace('/[^a-z0-9_\-]/', '', strtolower($v)), 0, 40);
}

/** Suma 1 al paso (0 = portada, 1 a 5 = preguntas) en el día y origen. */
function pebai_mp_paso(int $paso, string $origen): void
{
    pebai_mp_db()->prepare('INSERT INTO mp_pasos (fecha, paso, origen, n) VALUES (?, ?, ?, 1) ON CONFLICT(fecha, paso, origen) DO UPDATE SET n = n + 1')
        ->execute([date('Y-m-d'), $paso, $origen]);
}

function pebai_mp_estado(): array
{
    $db = pebai_mp_db();
    $filas = $db->query('SELECT id, created_at, estado, estado_por, nombre, telefono, negocios, relacion, trato, primero, mensaje, encaje, origen FROM mp_solicitudes ORDER BY id DESC LIMIT 1000')->fetchAll();
    $cuenta = ['nuevo' => 0, 'contactado' => 0, 'activo' => 0, 'descartado' => 0];
    foreach ($filas as &$f) {
        $f['id'] = (int)$f['id'];
        $f['encaje'] = (int)$f['encaje'];
        $f['negocios'] = array_values(array_map(static fn($k) => PEBAI_MP_TIPOS[$k], array_filter(explode(',', $f['negocios']), static fn($k) => isset(PEBAI_MP_TIPOS[$k]))));
        $f['relacion'] = PEBAI_MP_RELACION[$f['relacion']] ?? '';
        $f['trato'] = PEBAI_MP_TRATO[$f['trato']] ?? '';
        $f['primero'] = PEBAI_MP_TIPOS[$f['primero']] ?? '';
        $cuenta[$f['estado']] = ($cuenta[$f['estado']] ?? 0) + 1;
    }
    unset($f);
    $desde = date('Y-m-d', strtotime('-29 days'));
    $pasos = array_fill(0, 6, 0);
    $q = $db->prepare('SELECT paso, SUM(n) n FROM mp_pasos WHERE fecha >= ? GROUP BY paso');
    $q->execute([$desde]);
    foreach ($q as $r) {
        if (isset($pasos[(int)$r['paso']])) {
            $pasos[(int)$r['paso']] = (int)$r['n'];
        }
    }
    return ['filas' => $filas, 'estados' => $cuenta, 'embudo' => $pasos, 'envios30' => count(array_filter($filas, static fn($f) => $f['created_at'] >= $desde))];
}
