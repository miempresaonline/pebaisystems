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
const MEDIA_PLAZAS = 5;   // plazas de fundador (precio de lanzamiento los 3 primeros meses)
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
        // Pago con Stripe (22/12/2026): modo '' (sin pago) | test | live; stripe_ref es la suscripción
        foreach (['modo', 'stripe_sesion', 'stripe_cliente', 'pagado_en', 'cubierto_hasta', 'baja_el'] as $c) {
            pebai_columna($db, 'media_pedidos', $c);
        }
        pebai_columna($db, 'media_pedidos', 'fundador', 'INTEGER NOT NULL DEFAULT 0');
        $hecho = true;
    }
    return $db;
}

/** Contesta ya y cierra la conexión; lo que venga después (emails, avisos) no hace esperar a nadie. */
function media_responder_ya(array $payload): void
{
    ignore_user_abort(true);
    $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    http_response_code(200);
    header('Content-Length: ' . strlen($body));
    header('Connection: close');
    echo $body;
    if (function_exists('litespeed_finish_request')) {
        litespeed_finish_request();
    } elseif (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
    } else {
        while (ob_get_level() > 0) {
            ob_end_flush();
        }
        flush();
    }
}

/** Plazas de fundador libres. Una plaza se gasta al pagar por primera vez y no vuelve, aunque luego se dé de baja. */
function media_plazas_libres(string $modo = 'live'): int
{
    $q = media_db_init()->prepare("SELECT COUNT(*) FROM media_pedidos WHERE fundador = 1 AND pagado_en <> '' AND modo = ?");
    $q->execute([$modo]);
    return max(0, MEDIA_PLAZAS - (int)pebai_uno($q));
}

/** Precio del pedido calculado en el servidor (nunca se fía del navegador): [los 3 primeros meses, después]. */
function media_precio(string $pack, array $extras, bool $fundador = true): array
{
    $p = MEDIA_PACKS[$pack];
    $x = 0;
    foreach ($extras as $e) {
        $x += MEDIA_EXTRAS[$e][1];
    }
    return [($fundador ? $p[2] : $p[1]) + $x, $p[1] + $x];
}

/* ------------------------------------------------------------------------------------------
 * Filtros del alta (16/12/2026): las mismas reglas que media.pebaisystems.es/filtros.js.
 * Devuelven '' si el dato vale o el mensaje amable que ve la persona.
 * ---------------------------------------------------------------------------------------- */
const MEDIA_BASURA = ['test', 'testing', 'tester', 'prueba', 'pruebas', 'probando', 'asdf', 'asd', 'qwerty', 'qwe', 'abc', 'abcd', 'xxx', 'xx', 'x',
    'nombre', 'name', 'apellido', 'empresa', 'negocio', 'mi negocio', 'minegocio', 'tu negocio', 'tunegocio', 'mi empresa', 'nombre y apellido',
    'nada', 'nadie', 'ninguno', 'ninguna', 'no', 'na', 'fake', 'falso', 'hola', 'jaja', 'jajaja', 'lol', 'xd', 'sdf', 'dfg', 'zzz',
    'sin nombre', 'anonimo', 'yo', 'admin', 'user', 'usuario', 'ejemplo', 'example', 'demo', 'fulano', 'mengano', 'perico', 'pepito', 'menganito'];
const MEDIA_DESECHABLES = ['mailinator.com', 'yopmail.com', 'yopmail.fr', 'yopmail.net', '10minutemail.com', '10minutemail.net', 'guerrillamail.com',
    'guerrillamail.net', 'guerrillamailblock.com', 'sharklasers.com', 'grr.la', 'temp-mail.org', 'temp-mail.io', 'tempmail.com', 'tempmail.net',
    'tempmailo.com', 'tempail.com', 'tmpmail.org', 'tmpmail.net', 'tempr.email', 'trashmail.com', 'trashmail.de', 'getnada.com', 'nada.email',
    'maildrop.cc', 'dispostable.com', 'throwawaymail.com', 'fakeinbox.com', 'mohmal.com', 'emailondeck.com', 'mintemail.com', 'spamgourmet.com',
    'mailnesia.com', 'discard.email', 'mail.tm', 'mytemp.email', 'burnermail.io', '1secmail.com', 'inboxkitten.com', 'mailpoof.com',
    'emailfake.com', 'fakemail.net', 'spambox.us', 'mailcatch.com', 'moakt.com', 'tempinbox.com', 'minuteinbox.com', 'luxusmail.org', 'mailsac.com'];
const MEDIA_INVENTADOS = ['example.com', 'example.es', 'test.com', 'test.es', 'prueba.com', 'prueba.es', 'correo.com', 'dominio.com', 'dominio.es',
    'tunegocio.es', 'tunegocio.com', 'negocio.es', 'negocio.com', 'empresa.com', 'empresa.es', 'asdf.com', 'aaa.com', 'abc.com', 'email.es'];
const MEDIA_ERRATAS = ['gmial.com', 'gmal.com', 'gmai.com', 'gamil.com', 'gmil.com', 'gnail.com', 'gmaill.com', 'gmail.co', 'gmail.cm', 'gmail.con',
    'gmail.es', 'gmail.om', 'gmail.comm', 'gmali.com', 'gmaul.com', 'gimail.com', 'hotmial.com', 'hotmal.com', 'hotmai.com', 'hotmil.com',
    'homail.com', 'hotamil.com', 'hotmail.co', 'hotmail.con', 'hotmail.cm', 'hotmaill.com', 'hotmial.es', 'hotmal.es', 'hotmai.es', 'hotmail.e',
    'outlok.com', 'outllok.com', 'outloo.com', 'outlook.co', 'outlook.con', 'outlok.es', 'yaho.com', 'yahooo.com', 'yahoo.co', 'yahoo.con',
    'yaho.es', 'iclod.com', 'icoud.com', 'icloud.co', 'icloud.con'];
const MEDIA_BASURA_EMAIL = ['test', 'testing', 'tester', 'prueba', 'pruebas', 'asdf', 'qwerty', 'fake', 'falso', 'xxx', 'abc', 'example', 'ejemplo', 'nadie', 'noreply', 'no-reply', 'nombre', 'tuemail', 'tucorreo'];
// Dominios grandes: existen seguro, no hace falta preguntar al DNS
const MEDIA_GRANDES = ['gmail.com', 'hotmail.com', 'hotmail.es', 'outlook.com', 'outlook.es', 'live.com', 'yahoo.com', 'yahoo.es', 'icloud.com',
    'me.com', 'msn.com', 'protonmail.com', 'proton.me', 'telefonica.net', 'movistar.es', 'orange.es', 'vodafone.es'];

function media_norm(string $v): string
{
    $v = mb_strtolower(trim($v));
    if (class_exists('Normalizer')) {
        $v = preg_replace('/\p{Mn}/u', '', Normalizer::normalize($v, Normalizer::FORM_D));
    } else {
        $v = strtr($v, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n', 'à' => 'a', 'è' => 'e', 'ò' => 'o', 'ç' => 'c']);
    }
    return preg_replace('/\s+/', ' ', $v);
}

function media_basura(string $v): bool
{
    $n = media_norm($v);
    $c = preg_replace('/[^a-z0-9]/', '', $n);
    if ($c === '' || in_array($n, MEDIA_BASURA, true) || in_array($c, MEDIA_BASURA, true) || preg_match('/^(.)\1+$/', $c)) {
        return true;
    }
    return strlen($c) >= 4 && (str_contains('qwertyuiopasdfghjklzxcvbnm', $c) || str_contains('1234567890', $c));
}

function media_filtro_nombre(string $v): string
{
    $v = trim($v);
    if (mb_strlen($v) < 2) {
        return 'Dinos cómo te llamas.';
    }
    if (!preg_match("/^\\p{L}[\\p{L}' .-]*$/u", $v)) {
        return 'Solo letras, sin números.';
    }
    $n = media_norm($v);
    if (media_basura($v) || preg_match('/([a-z])\1\1/', $n)) {
        return 'Pon tu nombre de verdad, para saber a quién escribimos.';
    }
    foreach (preg_split('/[ .-]+/', $n) as $p) {
        if (strlen($p) >= 4 && !preg_match('/[aeiouy]/', $p)) {
            return 'Pon tu nombre de verdad, para saber a quién escribimos.';
        }
    }
    return '';
}

function media_filtro_empresa(string $v): string
{
    if (mb_strlen(preg_replace('/[^\p{L}]/u', '', $v)) < 2) {
        return 'Falta el nombre de tu negocio.';
    }
    return media_basura($v) ? 'Pon el nombre real de tu negocio, así preparamos tu muestra de marca.' : '';
}

/** Móvil español en 9 cifras (sin +34), o '' si no se puede sacar. */
function media_movil(string $v): string
{
    $d = preg_replace('/\D/', '', $v);
    if (strlen($d) === 11 && str_starts_with($d, '34')) {
        $d = substr($d, 2);
    }
    return $d;
}

function media_filtro_whatsapp(string $v): string
{
    $d = media_movil($v);
    if (strlen($d) !== 9) {
        return 'Revisa tu WhatsApp: son 9 cifras.';
    }
    if (!preg_match('/^[67]/', $d)) {
        return 'Pon un móvil (empieza por 6 o 7): es para WhatsApp.';
    }
    if ($d === '624842799') {
        return 'Ese es nuestro número. Pon el tuyo.';
    }
    $sube = $baja = 1;
    $escalera = false;
    for ($i = 1; $i < 9; $i++) {
        $sube = ((int)$d[$i] === (int)$d[$i - 1] + 1) ? $sube + 1 : 1;
        $baja = ((int)$d[$i] === (int)$d[$i - 1] - 1) ? $baja + 1 : 1;
        if ($sube >= 6 || $baja >= 6) {
            $escalera = true;
        }
    }
    if ($escalera || preg_match('/(\d)\1{5}/', $d) || count(array_unique(str_split($d))) <= 2 || $d === '612345678') {
        return 'Ese número no parece real. Revísalo.';
    }
    return '';
}

function media_filtro_email(string $v): string
{
    $v = mb_strtolower(trim($v));
    if (!filter_var($v, FILTER_VALIDATE_EMAIL) || !preg_match('/^([^\s@]+)@([^\s@]+\.[a-z]{2,})$/', $v, $m)) {
        return 'Revisa tu email.';
    }
    [, $u, $dom] = $m;
    if (in_array($dom, MEDIA_ERRATAS, true) || str_ends_with($dom, '.con')) {
        return 'Revisa cómo está escrito tu email.';
    }
    if (in_array($dom, MEDIA_DESECHABLES, true)) {
        return 'Pon un email que uses: ahí te llega la factura.';
    }
    $uu = preg_replace('/[^a-z0-9-]/', '', $u);
    if (in_array($dom, MEDIA_INVENTADOS, true) || $uu === '' || in_array($uu, MEDIA_BASURA_EMAIL, true) || preg_match('/^(.)\1+$/', $uu)
        || (strlen($uu) >= 4 && (str_contains('qwertyuiopasdfghjklzxcvbnm', $uu) || str_contains('1234567890', $uu)))) {
        return 'Ese email no parece real. Revísalo.';
    }
    // El dominio tiene que poder recibir correo (MX, o A como respaldo)
    if (!in_array($dom, MEDIA_GRANDES, true) && function_exists('checkdnsrr') && !checkdnsrr($dom, 'MX') && !checkdnsrr($dom, 'A')) {
        return 'Ese email no existe. Revisa cómo está escrito.';
    }
    return '';
}
