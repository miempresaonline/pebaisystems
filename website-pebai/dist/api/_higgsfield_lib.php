<?php
/*
 * PEBAI · Conexión con Higgsfield (04/12/2026) para Empresa › Créditos.
 * Usa la conexión oficial de Higgsfield para apps (su servidor MCP, https://mcp.higgsfield.ai/mcp) con permiso OAuth de Daniel:
 *   pebai_hf_url_permiso()  → enlace para dar permiso (PKCE; lo pendiente se guarda en la carpeta privada, no en la sesión)
 *   pebai_hf_vuelta()       → cambia el código por la llave y la guarda en private/higgsfield_llave.json (permisos 600)
 *   pebai_hf_llamar()       → llama a una herramienta de Higgsfield (saldo, movimientos…) renovando la llave si caduca
 * La llave nunca va al repositorio ni al navegador.
 */
require_once __DIR__ . '/_pebai_lib.php';

// Identificador público de la app «PEBAI Panel» registrada en Higgsfield (no es secreto: es un cliente público con PKCE)
const PEBAI_HF_CLIENTE = 'jVq4HH9rlRaKvoAy';
const PEBAI_HF_VUELTA = 'https://panel.pebaisystems.es/?higgsfield=vuelta';
const PEBAI_HF_MCP = 'https://mcp.higgsfield.ai/mcp';
const PEBAI_HF_AUTH = 'https://higgsfield.ai/_clerk/oauth/authorize';
const PEBAI_HF_TOKEN = 'https://higgsfield.ai/_clerk/oauth/token';
const PEBAI_HF_AGENTE = 'PEBAI-Panel/1.0 (+https://pebaisystems.es)';

function pebai_hf_llave_archivo(): string
{
    return pebai_private_dir() . '/higgsfield_llave.json';
}
function pebai_hf_conectado(): bool
{
    return is_file(pebai_hf_llave_archivo());
}
function pebai_hf_b64(string $s): string
{
    return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
}

/** Enlace para que Daniel dé permiso. Lo pendiente (verificador PKCE) vive 15 min en la carpeta privada, por su «state». */
function pebai_hf_url_permiso(): string
{
    $dir = pebai_private_dir() . '/higgsfield_pendiente';
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }
    foreach (glob($dir . '/*.json') ?: [] as $f) {
        if (filemtime($f) < time() - 900) {
            @unlink($f);
        }
    }
    $verif = pebai_hf_b64(random_bytes(48));
    $state = bin2hex(random_bytes(16));
    file_put_contents("$dir/$state.json", json_encode(['v' => $verif, 'ts' => time()]), LOCK_EX);
    @chmod("$dir/$state.json", 0600);
    return PEBAI_HF_AUTH . '?' . http_build_query([
        'response_type' => 'code', 'client_id' => PEBAI_HF_CLIENTE, 'redirect_uri' => PEBAI_HF_VUELTA,
        'scope' => 'openid email offline_access', 'code_challenge' => pebai_hf_b64(hash('sha256', $verif, true)),
        'code_challenge_method' => 'S256', 'state' => $state, 'resource' => PEBAI_HF_MCP, 'prompt' => 'consent',
    ]);
}

function pebai_hf_post(string $url, array $campos): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($campos), CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30,
        CURLOPT_USERAGENT => PEBAI_HF_AGENTE, CURLOPT_HTTPHEADER => ['Accept: application/json', 'Content-Type: application/x-www-form-urlencoded']]);
    $r = (string)curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $j = json_decode($r, true);
    return [$code, is_array($j) ? $j : ['crudo' => mb_substr(strip_tags($r), 0, 300)]];
}

function pebai_hf_guardar(array $t): void
{
    $t['caduca'] = time() + (int)($t['expires_in'] ?? 3600) - 60;
    file_put_contents(pebai_hf_llave_archivo(), json_encode($t), LOCK_EX);
    @chmod(pebai_hf_llave_archivo(), 0600);
}

/** Vuelta del permiso: devuelve '' si todo va bien o el motivo del fallo. */
function pebai_hf_vuelta(string $code, string $state): string
{
    $f = pebai_private_dir() . '/higgsfield_pendiente/' . (preg_match('/^[0-9a-f]{32}$/', $state) ? $state : 'x') . '.json';
    $p = is_file($f) ? json_decode((string)file_get_contents($f), true) : null;
    @unlink($f);
    if (!$p || ($p['ts'] ?? 0) < time() - 900 || $code === '') {
        return 'El permiso ha caducado o no es de este panel. Vuelve a pulsar «Conectar Higgsfield».';
    }
    [$http, $j] = pebai_hf_post(PEBAI_HF_TOKEN, ['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => PEBAI_HF_VUELTA,
        'client_id' => PEBAI_HF_CLIENTE, 'code_verifier' => $p['v'], 'resource' => PEBAI_HF_MCP]);
    if (empty($j['access_token'])) {
        pebai_log('HIGGSFIELD vuelta ' . $http . ': ' . json_encode($j));
        return 'Higgsfield no ha dado la llave (' . $http . ').';
    }
    pebai_hf_guardar($j);
    return '';
}

/** Llave vigente (la renueva con el refresh_token si ha caducado); null si no hay conexión o Higgsfield la ha retirado. */
function pebai_hf_llave(): ?string
{
    if (!pebai_hf_conectado()) {
        return null;
    }
    $t = json_decode((string)file_get_contents(pebai_hf_llave_archivo()), true) ?: [];
    if (($t['caduca'] ?? 0) > time() && !empty($t['access_token'])) {
        return $t['access_token'];
    }
    if (empty($t['refresh_token'])) {
        return null;
    }
    [$http, $j] = pebai_hf_post(PEBAI_HF_TOKEN, ['grant_type' => 'refresh_token', 'refresh_token' => $t['refresh_token'], 'client_id' => PEBAI_HF_CLIENTE, 'resource' => PEBAI_HF_MCP]);
    if (empty($j['access_token'])) {
        pebai_log('HIGGSFIELD renovar ' . $http . ': ' . json_encode($j));
        return null;
    }
    if (empty($j['refresh_token'])) {
        $j['refresh_token'] = $t['refresh_token'];
    }
    pebai_hf_guardar($j);
    return $j['access_token'];
}

/** Una petición JSON-RPC al servidor MCP de Higgsfield. Acepta respuesta JSON o en flujo (text/event-stream). */
function pebai_hf_rpc(string $llave, array $msg, ?string &$sesion): ?array
{
    $cab = ['Content-Type: application/json', 'Accept: application/json, text/event-stream', 'Authorization: Bearer ' . $llave, 'MCP-Protocol-Version: 2025-06-18'];
    if ($sesion) {
        $cab[] = 'Mcp-Session-Id: ' . $sesion;
    }
    $nueva = null;
    $ch = curl_init(PEBAI_HF_MCP);
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($msg), CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 45,
        CURLOPT_USERAGENT => PEBAI_HF_AGENTE, CURLOPT_HTTPHEADER => $cab,
        CURLOPT_HEADERFUNCTION => static function ($c, $h) use (&$nueva) {
            if (stripos($h, 'mcp-session-id:') === 0) {
                $nueva = trim(substr($h, 15));
            }
            return strlen($h);
        }]);
    $r = (string)curl_exec($ch);
    $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($nueva) {
        $sesion = $nueva;
    }
    if (!isset($msg['id'])) {
        return [];
    }
    $j = json_decode($r, true);
    if (!is_array($j)) {   // flujo SSE: el último «data:» con nuestro id
        foreach (preg_split('/\r?\n/', $r) as $l) {
            if (strpos($l, 'data:') === 0) {
                $x = json_decode(trim(substr($l, 5)), true);
                if (is_array($x) && ($x['id'] ?? null) === $msg['id']) {
                    $j = $x;
                }
            }
        }
    }
    if (!is_array($j)) {
        pebai_log('HIGGSFIELD rpc ' . $http . ': ' . mb_substr($r, 0, 300));
        return null;
    }
    return $j;
}

/** Abre sesión MCP y ejecuta una lista de llamadas [[método, params], …]. Devuelve los resultados en el mismo orden (null si falla). */
function pebai_hf_llamar(array $llamadas): ?array
{
    $llave = pebai_hf_llave();
    if (!$llave) {
        return null;
    }
    $s = null;
    $ini = pebai_hf_rpc($llave, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => [
        'protocolVersion' => '2025-06-18', 'capabilities' => new stdClass(), 'clientInfo' => ['name' => 'PEBAI Panel', 'version' => '1.0']]], $s);
    if (!$ini || isset($ini['error'])) {
        return null;
    }
    pebai_hf_rpc($llave, ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], $s);
    $out = [];
    foreach ($llamadas as $i => [$metodo, $params]) {
        $r = pebai_hf_rpc($llave, ['jsonrpc' => '2.0', 'id' => $i + 2, 'method' => $metodo, 'params' => $params ?: new stdClass()], $s);
        $out[] = $r['result'] ?? ($r ? ['error' => $r['error'] ?? 'sin resultado'] : null);
    }
    return $out;
}
