# Reglas del repositorio PEBAI Systems

Mapa de proyectos y despliegues: ver `README.md`.

## El repositorio de GitHub es PÚBLICO
- Prohibido commitear credenciales, tokens, URLs de webhooks, IPs o usuarios de servidor. Se leen de `.env` (raíz) o de `C:/programacion/APIs/`.
- Prohibido commitear datos personales: leads, conversaciones, contratos, presupuestos (`documentos/`).
- `privado/`, `scratch/`, `documentos/` y `assets/clients/` son solo locales. Nunca `git add -f`.
- Antes de cada commit: revisar la lista de archivos y pasar un escaneo de secretos sobre lo que se va a subir.
- Nuevas variables de entorno → añadirlas vacías a `.env.example` correspondiente.

## Ahorro de tokens
- Un chat por tema; al cambiar de tema, `/clear` o chat nuevo.
- `Grep`/`Glob` antes de `Read`, y leer solo el trozo necesario; no releer archivos.
- Capturas a escala 0,5; para leer webs, texto en vez de capturas.
- Sin subagentes ni sesiones nuevas salvo que se pidan. Respuestas cortas.
- Contexto: se autocompacta al 50 %. Solo se memoriza lo que Daniel pide con «memoriza esto».
- Skills nunca usadas apagadas en `.claude/settings.local.json`; las que se usan no se tocan.

## Orden
- Archivos de prueba, capturas, vídeos y dumps van a `scratch/`, no a la raíz ni a los proyectos.
- Documentación en `docs/`, ideas de negocio en `ideas/`, scripts de despliegue en `deploy/`.
- Commits pequeños por proyecto (`feat(website): …`, `fix(carousel-engine): …`), push directo a `main`.

## Hostinger
- `website-pebai/dist/` es la web en producción; se sube con `website-pebai/scripts/deploy.py`.
- **Auto-despliegue (22/10/2026):** el servidor publica solo lo que llega a `main`. Cada 2 min `pebai-autodeploy` (PM2 en Hostinger, `deploy/autodeploy.sh`) copia a public_html los archivos de `website-pebai/dist/` cambiados (HTML al final) y avisa a IndexNow; no borra nada. Hacer push a `main` de algo en `dist/` = publicarlo. Log en `~/pebai-autodeploy/deploy.log`.
- Desplegar a mano (desde el ordenador, si hace falta antes de 2 min o para borrar): `python website-pebai/scripts/deploy_changed.py <commit>` (una sola conexión SFTP, HTML al final). `--private` sube además `website-pebai/private/config.php` (SMTP, hash del panel) a `domains/pebaisystems.es/private/`, fuera de public_html.
- Embudo: VSL `/consultoria-gratuita/` → `/diagnostico/` → `api/lead.php` (email HTML a equipo@ + SQLite privada) → `/formulario-completado/` (WhatsApp en 24 h) → el equipo cualifica y envía `/reservar/?s=<id>` (Cal.com embebido, evento oculto `pebai-systems/sesion-tecnica`) → al reservar redirige a `/confirmacion-de-llamada/?startTime=…`; `api/calcom-webhook.php` marca la cita en el panel. Recordatorios de 24 h y 1 h: cron de hPanel cada 15 min → `api/recordatorios.php` (respaldo: `api/tick.php` con las visitas). (La redirección nativa de Cal.com es de pago: no usarla.) Solicitudes en https://panel.pebaisystems.es (subdominio con carpeta `public_html/panel`; contraseña `PANEL_PASSWORD` del `.env`; `/panel/` redirige allí). Origen del tráfico: `/utm.js` en todas las páginas. Canal y dueño de cada solicitud (acuerdo Adrián–Daniel): `pebai_canal()` en `api/_pebai_lib.php` con los utm + la pregunta "¿Cómo nos conociste?"; si no cuadran manda el formulario y sale "revisar"; se corrige en la ficha del panel (reglas en `docs/enlaces-y-utm.md`).
- No hay publicación automática de GEO (eliminada el 14/10/2026). El único bot es el agente de WhatsApp (`agente-whatsapp/`, pedido el 15/10/2026): corre 24/7 en Hostinger con PM2 y lo controla el panel (Captación › Prospectos, Automático › Agentes) vía `api/agente.php`. Sus reglas legales están en `docs/agente-whatsapp.md` y no se relajan. No crear otros bots sin que se pida.
