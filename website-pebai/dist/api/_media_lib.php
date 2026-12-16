<?php
/*
 * PEBAI Media · pedidos de packs (16/12/2026).
 * Tabla media_pedidos dentro de leads.sqlite. La escribe api/media-pedido.php
 * (formulario de alta de media.pebaisystems.es) y el panel solo la lee para la bandeja de solicitudes.
 */
require_once __DIR__ . '/_pebai_lib.php';

// Precios en euros al mes, sin IVA: [normal, lanzamiento los 3 primeros meses]
const MEDIA_PACKS = [
    'presencia'   => ['Presencia', 100, 50, 1],
    'crecimiento' => ['Crecimiento', 200, 125, 2],
    'lider'       => ['Líder', 400, 300, 3],
];
// Extras: precio al mes y packs en los que se pueden sumar (los que no lo traen incluido)
const MEDIA_EXTRAS = [
    'stories'    => ['Stories, 3 a la semana', 40, ['presencia']],
    'respuestas' => ['Respuestas automáticas a comentarios y mensajes', 50, ['presencia', 'crecimiento']],
    'anuncios'   => ['Gestión de tus anuncios de Meta', 150, ['presencia', 'crecimiento']],
    'red'        => ['Una red social más', 40, ['presencia', 'crecimiento', 'lider']],
    'pubs'       => ['4 publicaciones más al mes', 50, ['presencia', 'crecimiento', 'lider']],
    'persona'    => ['Otra persona con clon', 50, ['presencia', 'crecimiento', 'lider']],
];
const MEDIA_REDES = ['instagram' => 'Instagram', 'facebook' => 'Facebook', 'tiktok' => 'TikTok', 'linkedin' => 'LinkedIn', 'youtube' => 'YouTube'];
const MEDIA_ESTADOS = ['reservado', 'pago_pendiente', 'pagado', 'cancelado'];

function media_db_init(): PDO
{
    $db = pebai_db();
    static $hecho = false;
    if (!$hecho) {
        $db->exec('CREATE TABLE IF NOT EXISTS media_pedidos (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            creado TEXT NOT NULL,
            nombre TEXT NOT NULL DEFAULT "",
            empresa TEXT NOT NULL DEFAULT "",
            whatsapp TEXT NOT NULL DEFAULT "",
            email TEXT NOT NULL DEFAULT "",
            redes TEXT NOT NULL DEFAULT "",
            pack TEXT NOT NULL DEFAULT "",
            extras TEXT NOT NULL DEFAULT "[]",
            total_mes INTEGER NOT NULL DEFAULT 0,
            total_luego INTEGER NOT NULL DEFAULT 0,
            estado TEXT NOT NULL DEFAULT "reservado",
            stripe_ref TEXT NOT NULL DEFAULT "",
            origen TEXT NOT NULL DEFAULT "",
            notas TEXT NOT NULL DEFAULT ""
        )');
        // Columnas añadidas por la web: cuenta de redes, clave del enlace de bienvenida y datos de marca
        pebai_columna($db, 'media_pedidos', 'cuenta');
        pebai_columna($db, 'media_pedidos', 'clave');
        pebai_columna($db, 'media_pedidos', 'marca', "TEXT NOT NULL DEFAULT '{}'");
        pebai_columna($db, 'media_pedidos', 'ip_hash');
        $hecho = true;
    }
    return $db;
}

/** Precio del pedido calculado en el servidor (nunca se fía del navegador). */
function media_precio(string $pack, array $extras): array
{
    $p = MEDIA_PACKS[$pack];
    $x = 0;
    foreach ($extras as $e) {
        $x += MEDIA_EXTRAS[$e][1];
    }
    return [$p[2] + $x, $p[1] + $x];
}
