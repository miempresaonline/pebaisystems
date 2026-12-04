/* PEBAI · Panel — Empresa › Créditos (rediseño del 04/12/2026).
   Créditos es el sitio de las apps con las que colaboramos: una portada con cada app (logo y dato vivo) y, al pulsarla, su vista.
   Hoy solo hay una, Higgsfield: datos en index.php?creditos=1 (ver _creditos_panel.php y api/_creditos_lib.php). El servidor hace
   el recuento y el cuadre; aquí solo se pinta y se asignan movimientos («Es mío», «De Adrián», en bloque y desde el historial).
   Permisos: un socio solo se asigna a sí mismo y solo quita lo suyo (el servidor lo vuelve a comprobar). Todo texto de los datos pasa por esc().
   Movimiento (reglas de fluidez): solo opacity y transform (y los trazos SVG), sin backdrop-filter, repinta solo si cambian los datos,
   y con prefers-reduced-motion todo aparece quieto. Para añadir una app: una entrada más en APPS. */
(() => {
'use strict';
const app = document.getElementById('pb-app');
const raiz = document.getElementById('pb-creditos');
const pagina = document.getElementById('page-creditos');
if (!app || !raiz || !window.PBX) return;
const BASE = app.dataset.base;
const { esc, ico } = window.PBX;
const html = document.documentElement;
const QUIETO = matchMedia('(prefers-reduced-motion: reduce)');
const quieto = () => QUIETO.matches;
const fmt2 = new Intl.NumberFormat('es-ES', { minimumFractionDigits: 0, maximumFractionDigits: 2, useGrouping: 'always' });
const fmt2f = new Intl.NumberFormat('es-ES', { minimumFractionDigits: 2, maximumFractionDigits: 2, useGrouping: 'always' });
const fmt0 = new Intl.NumberFormat('es-ES', { maximumFractionDigits: 0, useGrouping: 'always' });
const C = (n) => fmt2.format(+n || 0);
const C0 = (n) => fmt0.format(Math.round(+n || 0));
const MES = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
const MES3 = MES.map((m) => m.slice(0, 3));
const FC = (f) => (f ? `${+f.slice(8, 10)} ${MES3[+f.slice(5, 7) - 1]} · ${f.slice(11, 16)}` : '—');
const FD = (f) => (f ? `${+f.slice(8, 10)} ${MES3[+f.slice(5, 7) - 1]}` : '—');
const toast = (msg, err) => { const t = document.getElementById('pb-toast'); if (!t) { if (err) alert(msg); return; } t.querySelector('span').textContent = msg; t.classList.toggle('err', !!err); t.classList.add('on'); clearTimeout(toast.h); toast.h = setTimeout(() => t.classList.remove('on'), 3200); };
// Daniel y Adrián con dos colores fijos (en creditos.css, con su versión para el tema claro)
const COL = { daniel: 'var(--cr-dan)', adrian: 'var(--cr-adr)', '': 'var(--cr-sin)' };

/* ============ registro de apps ============
   id, nombre, logo (archivo de panel/assets, descargado, nunca en caliente), color de marca, qué es, endpoint de datos
   y dato(j) → lo que enseña su tarjeta en la portada. */
const APPS = [
  {
    id: 'higgsfield', nombre: 'Higgsfield', logo: 'logo-higgsfield.png', color: '#D4FF1F', que: 'Vídeo e imagen con IA',
    endpoint: '?creditos=1',
    dato: (j) => {
      const d = j.datos;
      if (!d.hay) return { vacio: d.conectado ? 'Leyendo por primera vez…' : 'Sin conectar' };
      return { cifra: d.saldo, unidad: 'créditos', sello: sello(d), caduca: d.caduca || '',
        partes: ['daniel', 'adrian'].map((k) => ({ k, nombre: d.personas[k].nombre, v: d.personas[k].queda })) };
    },
  },
];

let R = null, firma = '', pintadoCon = null, pintadoVista = null;
const ui = { app: sessionStorage.getItem('cr-app') || '', sel: false, marcados: new Set(), persona: 'todos', mes: '', ver: 80, cuenta: null };
if (!APPS.some((a) => a.id === ui.app)) ui.app = '';
const D = () => R.datos;
const nombre = (p) => (p ? (R.personas[p] || p) : 'Sin asignar');
const yo = () => R.yo;
const otro = () => (yo() === 'daniel' ? 'adrian' : 'daniel');
const sinAsignar = () => D().movimientos.filter((m) => m.persona === '' && m.tipo !== 'recarga' && m.creditos !== 0 && !m.antes);

function hace(seg) {
  if (seg == null) return 'nunca';
  if (seg < 60) return 'ahora mismo';
  const m = Math.round(seg / 60); if (m < 60) return `hace ${m} min`;
  const h = Math.round(m / 60); if (h < 48) return `hace ${h} h`;
  return `hace ${Math.round(h / 24)} días`;
}
// Para la tarjeta del menú (nav.js): «2.258 créditos»
const ponSaldo = () => { if (pagina && R && D().hay) pagina.dataset.saldo = String(D().saldo); };

async function cargar() {
  const r = await fetch(BASE + APPS[0].endpoint, { credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' } });
  if (r.status === 401) { window.pbCaduca && pbCaduca(); throw new Error('Sesión caducada'); }
  const j = await r.json(); if (!j.ok) throw new Error(j.error || 'Sin datos');
  const { csrf, ...sin } = j; firma = JSON.stringify(sin, (k, v) => (k === 'leido_hace' ? undefined : v)); R = j;
  ponSaldo();
}
async function post(action, campos) {
  const r = await fetch(BASE, { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json' },
    body: new URLSearchParams({ action, csrf: (R && R.csrf) || app.dataset.csrf, ...campos }) });
  if (r.status === 401) { window.pbCaduca && pbCaduca(); throw new Error('Sesión caducada'); }
  const j = await r.json().catch(() => ({ ok: false, error: 'Respuesta inesperada del servidor.' }));
  if (!j.ok) throw new Error(j.error || 'No se ha podido guardar.');
  await cargar(); pintar(false);
  return j;
}

/* ============ permisos (los mismos que comprueba el servidor) ============ */
const puedeTocar = (m) => m.tipo !== 'recarga' && (R.admin || m.persona === '' || m.persona === yo());
const opcionesDe = () => (R.admin ? ['', 'daniel', 'adrian'] : ['', yo()]);

/* ============ piezas comunes ============ */
// Cifra que rueda: se pinta ya con su valor final (se lee aunque no haya animación) y luego rueda desde el valor anterior
const roll = (key, v, f = 'c0') => `<span class="cr-roll" data-roll="${key}" data-v="${+v || 0}" data-f="${f}">${fmtRoll(+v || 0, f)}</span>`;
function fmtRoll(v, f) {
  if (f === 'c2s') { const [e, dd] = fmt2f.format(v).split(','); return `${e}<small>,${dd}</small>`; }
  return f === 'c2' ? C(v) : C0(v);
}
// Estado del cuadre: ok (check), dif (marca y la diferencia) o off (Higgsfield desconectado)
function sello(d) {
  const off = !d.conectado || !!d.error;
  return { estado: off ? 'off' : d.total.cuadra ? 'ok' : 'dif', dif: d.total.diferencia };
}
const TXT_SELLO = {
  ok: () => 'Cuadra: el saldo de Higgsfield es el que sale de las cuentas',
  dif: (s) => `No cuadra: Higgsfield tiene ${C(Math.abs(s.dif))} créditos ${s.dif < 0 ? 'menos' : 'más'} de lo que sale de las cuentas`,
  off: () => 'Higgsfield desconectado: es el último saldo guardado',
};
function selloSvg(s, grande) {
  const marca = s.estado === 'ok' ? '<path class="cr-s-m" pathLength="1" d="M13 20.5l4.6 4.6L27.5 15"/>'
    : s.estado === 'dif' ? '<path class="cr-s-m" pathLength="1" d="M20 12.5v9"/><circle class="cr-s-p" cx="20" cy="27" r="1.6"/>'
    : '<path class="cr-s-m" pathLength="1" d="M15.5 13v4M24.5 13v4M13 17h14v3a7 7 0 0 1-14 0zM20 27v3"/>';
  return `<svg class="cr-s ${s.estado}${grande ? ' gr' : ''}" viewBox="0 0 40 40" aria-hidden="true"><circle class="cr-s-t" cx="20" cy="20" r="17"/><circle class="cr-s-a" cx="20" cy="20" r="17" pathLength="1"/>${marca}</svg>`;
}
// Caducidad: días que faltan (null si no hay fecha) y su nivel
function caducidad(f) {
  if (!f) return null;
  const hoy = new Date(); hoy.setHours(0, 0, 0, 0);
  const dias = Math.round((new Date(+f.slice(0, 4), +f.slice(5, 7) - 1, +f.slice(8, 10)) - hoy) / 864e5);
  const nivel = dias <= 2 ? 'rojo' : dias <= 7 ? 'ambar' : 'normal';
  const texto = dias < 0 ? `Caducaron el ${FD(f)}` : dias === 0 ? 'Caducan hoy' : dias === 1 ? 'Caducan mañana' : `Caducan en ${dias} días`;
  return { dias, nivel, texto, fecha: FD(f) };
}
function rayitas(dias, total, n = 30) {
  // Una rayita por día hasta la caducidad: encendidas las que quedan
  const tot = Math.max(1, Math.min(n, total || n));
  const vivas = Math.max(0, Math.min(tot, dias));
  return `<span class="cr-ray" aria-hidden="true">${Array.from({ length: tot }, (_, i) => `<i style="--k:${i}"${i >= tot - vivas ? ' class="on"' : ''}></i>`).join('')}</span>`;
}
const logo = (a, cls = '') => `<img class="cr-logo ${cls}" src="${esc(BASE)}assets/${esc(a.logo)}" alt="" width="48" height="48" decoding="async" style="--vt:cr-logo-${a.id}">`;

/* ============ portada: las apps ============ */
function portada() {
  const tarjetas = APPS.map((a, i) => {
    const d = a.id === 'higgsfield' && R ? a.dato(R) : { vacio: 'Cargando…' };
    let cuerpo;
    if (d.vacio) cuerpo = `<p class="cr-app-vacio">${esc(d.vacio)}</p>`;
    else {
      const tot = d.partes.reduce((s, p) => s + Math.max(0, p.v), 0) || 1;
      const cad = caducidad(d.caduca);
      cuerpo = `<div class="cr-app-cifra"><b class="cr-serif${d.sello.estado === 'off' ? ' apagada' : ''}">${roll('p-' + a.id, d.cifra, 'c0')}</b><span>${esc(d.unidad)}</span>
          <span class="cr-app-sello" role="img" aria-label="${esc(TXT_SELLO[d.sello.estado](d.sello))}">${selloSvg(d.sello)}${d.sello.estado === 'dif' ? `<em>${d.sello.dif > 0 ? '+' : '−'}${C(Math.abs(d.sello.dif))}</em>` : ''}</span></div>
        <div class="cr-app-par" aria-hidden="true">${d.partes.map((p) => `<i style="--c:${COL[p.k]};--w:${(Math.max(0, p.v) / tot * 100).toFixed(2)}%"></i>`).join('')}</div>
        <div class="cr-app-ley">${d.partes.map((p) => `<span style="--c:${COL[p.k]}"><i></i>${esc(p.nombre)} <b>${C0(p.v)}</b></span>`).join('')}</div>
        ${cad ? `<div class="cr-app-cad ${cad.nivel}">${rayitas(cad.dias, 30, 30)}<span>${esc(cad.texto)}</span></div>` : ''}`;
    }
    return `<button type="button" class="cr-app cr-in" style="--n:${i + 1};--app:${a.color}" data-app="${a.id}">
      <span class="cr-app-cab">${logo(a)}<span class="cr-app-n"><b style="--vt:cr-nombre-${a.id}">${esc(a.nombre)}</b><small>${esc(a.que)}</small></span>
        <svg class="cr-app-ir" viewBox="0 0 24 24" aria-hidden="true"><path d="M9 6l6 6-6 6"/></svg></span>
      ${cuerpo}
    </button>`;
  }).join('');
  return `<header class="cr-port-cab cr-in" style="--n:0"><h2>Créditos</h2><p>Las apps con las que colaboramos</p></header>
    <div class="cr-apps">${tarjetas}</div>`;
}

/* ============ vista de Higgsfield ============ */
function cabApp() {
  const a = APPS[0], d = D();
  const plan = d.plan ? esc(d.plan.charAt(0).toUpperCase() + d.plan.slice(1)) : '';
  return `<header class="cr-app-top cr-in" style="--n:0">
    <button type="button" class="cr-volver" data-volver aria-label="Volver a las apps"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M15 6l-6 6 6 6"/></svg>Apps</button>
    <div class="cr-app-id">${logo(a, 'gr')}<div><h2 style="--vt:cr-nombre-${a.id}">${esc(a.nombre)}</h2>${plan ? `<span>Plan ${plan}</span>` : ''}</div></div>
    <button type="button" class="cr-leer" id="cr-leer" title="Leer Higgsfield ahora"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20 11a8 8 0 1 0-2.3 5.7M20 5v6h-6"/></svg><span class="cr-leido">${esc(hace(d.leido_hace))}</span></button>
  </header>`;
}
function aviso() {
  const d = D();
  if (d.conectado && !d.error) return '';
  const txt = d.error === 'respuesta' ? 'Higgsfield ha respondido algo que el panel no entiende' : 'Higgsfield desconectado';
  const btn = R.admin ? `<a class="pbx-btn lime sm" href="${esc(BASE)}?higgsfield=conectar">Conectar</a>` : '<span>Solo Daniel puede volver a conectarlo</span>';
  return `<div class="cr-aviso cr-in" style="--n:1" role="status"><b>${txt}</b><span>${d.hay ? `Lo de abajo es lo último guardado, ${esc(hace(d.leido_hace))}.` : 'Aún no hay nada guardado.'}</span>${btn}</div>`;
}
function heroe() {
  const d = D(), t = d.total, s = sello(d);
  const abierta = ui.cuenta == null ? s.estado === 'dif' : ui.cuenta;
  const op = (signo, v, et) => `<span class="cr-op"><i>${signo}</i><b>${C(v)}</b><small>${et}</small></span>`;
  return `<section class="cr-heroe cr-in" style="--n:1">
    <div class="cr-saldo">
      <b class="cr-serif cr-big${s.estado === 'off' ? ' apagada' : ''}">${roll('saldo', d.saldo, 'c2s')}</b>
      <button type="button" class="cr-sello" id="cr-sello" aria-expanded="${abierta}" aria-controls="cr-cuenta" title="${esc(TXT_SELLO[s.estado](s))}">
        ${selloSvg(s, true)}<span class="cr-sr">${esc(TXT_SELLO[s.estado](s))}. Ver la cuenta</span>
        ${s.estado === 'dif' ? `<em class="cr-dif">${s.dif > 0 ? '+' : '−'}${C(Math.abs(s.dif))}</em>` : ''}
      </button>
    </div>
    <span class="cr-uni">créditos</span>
    <div class="cr-cuenta" id="cr-cuenta"${abierta ? '' : ' hidden'}>
      ${op('', d.saldo_inicio, `al empezar, ${esc(FD(d.inicio))}`)}${op('+', t.recargas, 'recargas')}${op('−', t.gastos, 'gastos')}${op('+', t.devoluciones, 'devoluciones')}
      <span class="cr-op tot"><i>=</i><b>${C(t.esperado)}</b><small>según las cuentas</small></span>
      ${s.estado === 'dif' ? `<span class="cr-op mal"><i>≠</i><b>${C(d.saldo)}</b><small>en Higgsfield</small></span>` : ''}
    </div>
  </section>`;
}
function bandaCaduca() {
  const d = D(), cad = caducidad(d.caduca);
  if (!cad) return '';
  const total = d.inicio ? Math.round((new Date(+d.caduca.slice(0, 4), +d.caduca.slice(5, 7) - 1, +d.caduca.slice(8, 10)) - new Date(d.inicio.slice(0, 10))) / 864e5) : 30;
  const pers = ['daniel', 'adrian'].map((k) => `<span style="--c:${COL[k]}"><i></i>${esc(d.personas[k].nombre)} <b>${C0(Math.max(0, d.personas[k].queda))}</b></span>`).join('');
  return `<section class="cr-cad ${cad.nivel} cr-in" style="--n:2" aria-label="${esc(cad.texto)}">
    <div class="cr-cad-n">${cad.dias >= 0 ? `<b class="cr-serif">${roll('cad', cad.dias, 'c0')}</b><span>${cad.dias === 1 ? 'día' : 'días'}</span>` : `<b class="cr-serif">0</b><span>días</span>`}</div>
    <div class="cr-cad-t"><b>${esc(cad.dias < 0 ? cad.texto : cad.dias === 0 ? 'Caducan hoy' : 'Caducan el ' + cad.fecha)}</b><span class="cr-cad-p">${cad.dias < 0 ? 'Lo que quedaba se perdió.' : 'Ese día se pierde lo que quede. Por gastar antes:'} ${cad.dias < 0 ? '' : pers}</span>${rayitas(cad.dias, total, 45)}</div>
  </section>`;
}
// Recarga con la que empieza el reparto (la de la suscripción): la que cae en la fecha de inicio
function recargaInicio() {
  const d = D(); if (!d.inicio) return null;
  const ini = new Date(d.inicio).getTime();
  return d.movimientos.find((m) => m.tipo === 'recarga' && !m.antes && Math.abs(new Date(m.fecha.replace(' ', 'T')).getTime() - ini) <= 120000) || null;
}
function arco(lado, f) {
  // Media vuelta de 92 de radio: Daniel a la izquierda y Adrián a la derecha, de arriba abajo, con un hueco de 4° en cada polo
  const R0 = 92, c = 110, g = 4 * Math.PI / 180;
  const a0 = -Math.PI / 2 + (lado === 'der' ? g : -g), a1 = Math.PI / 2 + (lado === 'der' ? -g : g);
  const p = (a) => `${(c + R0 * Math.cos(a)).toFixed(2)} ${(c + R0 * Math.sin(a)).toFixed(2)}`;
  return `M${p(a0)} A${R0} ${R0} 0 0 ${lado === 'der' ? 1 : 0} ${p(a1)}`;
}
function reparto() {
  const d = D(), P = d.personas, cad = caducidad(d.caduca);
  const mitad = (k, lado) => {
    const p = P[k], tope = Math.max(0, p.mitad), f = tope > 0 ? Math.max(0, Math.min(1, p.queda / tope)) : 0;
    return { k, lado, p, f };
  };
  const L = mitad('daniel', 'izq'), Rr = mitad('adrian', 'der');
  const col = (x) => `<div class="cr-mitad ${x.lado}" data-mitad="${x.k}" style="--c:${COL[x.k]}">
      <span class="cr-quien"><i></i>${esc(x.p.nombre)}${x.k === yo() ? '<em>tú</em>' : ''}</span>
      <span class="cr-et">${cad && cad.dias >= 0 ? `por gastar antes del ${esc(cad.fecha)}` : 'le queda'}</span>
      <b class="cr-serif cr-mnum${x.p.queda < 0 ? ' neg' : ''}">${roll('q-' + x.k, x.p.queda, 'c0')}</b>
      <span class="cr-msub"><span>gastado <b>${roll('g-' + x.k, x.p.gastado, 'c2')}</b></span><span class="cr-pt">·</span><span>esta semana <b>${C(x.p.semana)}</b></span></span>
    </div>`;
  const arcoDe = (x) => `<path class="cr-pista" d="${arco(x.lado)}" style="--c:${COL[x.k]}"/>
      <path class="cr-arc" data-arc="${x.k}" data-f="${x.f.toFixed(4)}" pathLength="1" stroke-dasharray="${x.f.toFixed(4)} 1" d="${arco(x.lado)}" style="--c:${COL[x.k]}"/>`;
  const rc = recargaInicio();
  const desde = rc ? `El reparto empieza en la recarga «${esc(rc.nombre)}» del ${esc(FD(rc.fecha))}: ${C0(rc.creditos / 2)} para cada uno${d.saldo_inicio ? ` y la mitad de los ${C0(d.saldo_inicio)} que ya había` : ''}`
    : `El reparto empieza el ${esc(FD(d.inicio))}: ${C0(P.daniel.mitad)} para cada uno`;
  const t = d.total;
  return `<section class="cr-reparto cr-in" style="--n:3" aria-label="Reparto a medias">
    ${col(L)}
    <div class="cr-aro">
      <svg viewBox="0 0 220 220" role="img" aria-label="Le queda a ${esc(P.daniel.nombre)} ${C0(P.daniel.queda)} de ${C0(P.daniel.mitad)}; a ${esc(P.adrian.nombre)} ${C0(P.adrian.queda)} de ${C0(P.adrian.mitad)}">${arcoDe(L)}${arcoDe(Rr)}</svg>
      <div class="cr-aro-c"><b class="cr-serif">${roll('mitad', P.daniel.mitad, 'c0')}</b><span>para cada uno</span></div>
    </div>
    ${col(Rr)}
    <p class="cr-desde">${desde}${t.sin_n ? `<button type="button" class="cr-sin-l" data-ir="cr-bandeja"><i></i>${t.sin_n} sin asignar · ${C(t.sin_creditos)}</button>` : ''}</p>
  </section>`;
}
function grafDias() {
  const d = D(), dias = d.diario;
  const tot = { daniel: 0, adrian: 0, sin: 0 };
  dias.forEach((x) => { tot.daniel += Math.max(0, x.daniel); tot.adrian += Math.max(0, x.adrian); tot.sin += Math.max(0, x.sin); });
  const max0 = Math.max(1, ...dias.map((x) => Math.max(0, x.daniel) + Math.max(0, x.adrian) + Math.max(0, x.sin)));
  const paso = max0 <= 10 ? 5 : max0 <= 50 ? 10 : max0 <= 100 ? 25 : max0 <= 250 ? 50 : 100;
  const max = Math.ceil(max0 / paso) * paso;
  const W = 600, H = 168, ab = 22, n = dias.length, cw = W / n, bw = Math.max(4, cw * .58);
  const y = (v) => (H - ab) * (1 - v / max);
  const cols = dias.map((x, i) => {
    let base = H - ab; const seg = [];
    [['daniel', x.daniel], ['adrian', x.adrian], ['sin', x.sin]].forEach(([k, v]) => {
      v = Math.max(0, v); if (!v) return;
      const h = Math.max(1.5, (H - ab) * v / max);
      seg.push(`<rect x="${(i * cw + (cw - bw) / 2).toFixed(1)}" y="${(base - h).toFixed(1)}" width="${bw.toFixed(1)}" height="${h.toFixed(1)}" rx="2" class="s-${k}"/>`);
      base -= h + 1;
    });
    return `<g class="cr-col" style="--i:${i}">${seg.join('')}</g>`;
  }).join('');
  const ejes = dias.map((x, i) => ((i % 7 === 0 && i < n - 4) || i === n - 1) ? `<text x="${(i * cw + cw / 2).toFixed(1)}" y="${H - 6}" text-anchor="middle">${+x.dia.slice(8)} ${MES3[+x.dia.slice(5, 7) - 1]}</text>` : '').join('');
  const guias = [max / 2, max].map((v) => `<line x1="0" x2="${W}" y1="${y(v).toFixed(1)}" y2="${y(v).toFixed(1)}"/><text x="${W}" y="${(y(v) - 5).toFixed(1)}" text-anchor="end">${C0(v)}</text>`).join('');
  const ley = [['daniel', R.personas.daniel || 'Daniel'], ['adrian', R.personas.adrian || 'Adrián']].map(([k, nm]) => `<span style="--c:${COL[k]}"><i></i>${esc(nm)} <b>${C0(tot[k])}</b></span>`).join('')
    + (tot.sin ? `<span style="--c:${COL['']}"><i class="r"></i>Sin asignar <b>${C0(tot.sin)}</b></span>` : '');
  return `<div class="cr-g cr-g-dias">
    <div class="cr-g-cab"><h3>Últimos 30 días</h3><div class="cr-ley">${ley}</div></div>
    <div class="cr-dias" tabindex="0" role="img" aria-label="Gasto de cada día de los últimos 30 días. Usa las flechas para ver cada día.">
      <svg viewBox="0 0 ${W} ${H}" preserveAspectRatio="none" class="cr-dias-svg"><defs><pattern id="cr-raya" width="4" height="4" patternUnits="userSpaceOnUse" patternTransform="rotate(45)"><rect width="2" height="4" class="s-sin-r"/></pattern></defs><g class="cr-guias">${guias}</g>${cols}<g class="cr-ejes">${ejes}</g>
        <rect class="cr-foco" x="0" y="0" width="${cw.toFixed(1)}" height="${H - ab}" rx="6"/></svg>
      <div class="cr-tip" hidden></div>
    </div>
  </div>`;
}
function grafHerr() {
  const d = D(), hs = (d.herramientas || []).slice();
  if (!hs.length) return `<div class="cr-g cr-g-herr"><div class="cr-g-cab"><h3>Por herramienta</h3></div><p class="cr-nada">Aún no hay gasto desde el ${esc(FD(d.inicio))}.</p></div>`;
  let top = hs.slice(0, 7);
  if (hs.length > 7) {
    const resto = hs.slice(7).reduce((a, h) => ({ nombre: `Otras ${hs.length - 7}`, total: a.total + h.total, daniel: a.daniel + h.daniel, adrian: a.adrian + h.adrian, sin: a.sin + h.sin, n: a.n + h.n }), { total: 0, daniel: 0, adrian: 0, sin: 0, n: 0 });
    top = top.concat(resto);
  }
  const max = Math.max(...top.map((h) => h.total)), suma = hs.reduce((a, h) => a + h.total, 0) || 1;
  const filas = top.map((h, i) => {
    const w = (v) => (Math.max(0, v) / max * 100).toFixed(2);
    return `<li style="--i:${i}" title="${esc(h.nombre)}: ${esc(R.personas.daniel)} ${C(h.daniel)} · ${esc(R.personas.adrian)} ${C(h.adrian)}${h.sin ? ' · sin asignar ' + C(h.sin) : ''}">
      <span class="cr-h-n">${esc(h.nombre)}</span><b class="cr-h-v">${C0(h.total)}<small>${Math.round(h.total / suma * 100)} %</small></b>
      <span class="cr-h-b"><span class="cr-h-in"><i class="s-daniel" style="--w:${w(h.daniel)}%"></i><i class="s-adrian" style="--w:${w(h.adrian)}%"></i><i class="s-sin" style="--w:${w(h.sin)}%"></i></span></span>
    </li>`;
  }).join('');
  return `<div class="cr-g cr-g-herr"><div class="cr-g-cab"><h3>Por herramienta</h3><span>desde el ${esc(FD(d.inicio))}</span></div><ol class="cr-herr">${filas}</ol></div>`;
}
function botonesAsignar(m) {
  if (!puedeTocar(m)) return '';
  const b = [`<button type="button" class="cr-mio" data-asignar="${m.id}" data-p="${yo()}" style="--c:${COL[yo()]}">Es mío</button>`];
  if (R.admin) b.push(`<button type="button" class="cr-de-otro" data-asignar="${m.id}" data-p="${otro()}" style="--c:${COL[otro()]}">De ${esc(nombre(otro()))}</button>`);
  return b.join('');
}
const signo = (v) => (v > 0 ? '+' : v < 0 ? '−' : '');
function bandeja() {
  const lista = sinAsignar();
  const marcados = lista.filter((m) => ui.marcados.has(m.id)).length;
  const sel = ui.sel && lista.length;
  return `<section class="cr-sec cr-bandeja cr-in" id="cr-bandeja" style="--n:5">
    <div class="cr-sec-cab"><h3>Sin asignar${lista.length ? ` <span class="cr-cnt">${lista.length}</span>` : ''}</h3>
      ${lista.length > 1 ? `<button type="button" class="cr-txt-btn" id="cr-sel">${sel ? 'Hecho' : 'Elegir varios'}</button>` : ''}</div>
    ${sel ? `<div class="cr-bloque"><label><input type="checkbox" id="cr-todos"${marcados === lista.length ? ' checked' : ''}> Todos</label>
      <span>${marcados} elegido${marcados === 1 ? '' : 's'}</span>
      <button type="button" class="cr-mio" data-bloque="${yo()}" style="--c:${COL[yo()]}"${marcados ? '' : ' disabled'}>Son míos</button>
      ${R.admin ? `<button type="button" class="cr-de-otro" data-bloque="${otro()}" style="--c:${COL[otro()]}"${marcados ? '' : ' disabled'}>De ${esc(nombre(otro()))}</button>` : ''}</div>` : ''}
    ${lista.length ? `<div class="cr-lista">${lista.map((m) => `<div class="cr-mov${ui.marcados.has(m.id) ? ' on' : ''}" data-flip="m${m.id}">
        ${sel ? `<input type="checkbox" data-marca="${m.id}"${ui.marcados.has(m.id) ? ' checked' : ''} aria-label="Elegir ${esc(m.nombre)}">` : ''}
        <div class="cr-n"><b>${esc(m.nombre || '—')}</b><span>${esc(FC(m.fecha))}${m.tipo === 'devolucion' ? ' · devolución' : ''}</span></div>
        <b class="cr-cr${m.creditos > 0 ? ' pos' : ''}">${signo(m.creditos)}${C(Math.abs(m.creditos))}</b>
        ${sel ? '' : `<div class="cr-acc">${botonesAsignar(m)}</div>`}
      </div>`).join('')}</div>` : `<p class="cr-todo">${selloSvg({ estado: 'ok' })}Todo asignado</p>`}
  </section>`;
}
function historial() {
  const d = D();
  const lista = d.movimientos.filter((m) => (ui.persona === 'todos' || (ui.persona === 'sin' ? m.persona === '' && m.tipo !== 'recarga' : m.persona === ui.persona)) && (!ui.mes || m.mes === ui.mes));
  const chips = [['todos', 'Todos', 'var(--fg)'], ['daniel', R.personas.daniel || 'Daniel', COL.daniel], ['adrian', R.personas.adrian || 'Adrián', COL.adrian], ['sin', 'Sin asignar', COL['']]]
    .map(([k, t, c]) => `<button type="button" class="cr-chip${ui.persona === k ? ' on' : ''}" style="--c:${c}" data-filtro="${k}" aria-pressed="${ui.persona === k}">${esc(t)}</button>`).join('');
  const meses = `<select id="cr-mes" class="cr-selm" aria-label="Mes"><option value="">Todos los meses</option>${d.meses.map((m) => `<option value="${esc(m)}"${ui.mes === m ? ' selected' : ''}>${MES[+m.slice(5) - 1]} ${m.slice(0, 4)}</option>`).join('')}</select>`;
  const quien = (m) => {
    if (m.tipo === 'recarga') return '<span class="cr-de-q medias">A medias</span>';
    if (!puedeTocar(m)) return `<span class="cr-de-q" style="--c:${COL[m.persona]}"><i></i>${esc(nombre(m.persona))}</span>`;
    return `<select class="cr-selm cr-re" data-reasignar="${m.id}" aria-label="De quién es ${esc(m.nombre)}" style="--c:${COL[m.persona]}">${opcionesDe(m).map((p) => `<option value="${p}"${m.persona === p ? ' selected' : ''}>${esc(p === '' ? 'Sin asignar' : nombre(p) + (p === yo() ? ' (tú)' : ''))}</option>`).join('')}</select>`;
  };
  const TIPO = { gasto: 'gasto', devolucion: 'devolución', recarga: 'recarga' };
  const filas = lista.slice(0, ui.ver).map((m) => `<div class="cr-fila${m.antes ? ' antes' : ''} t-${m.tipo}" data-flip="h${m.id}">
      <div class="cr-n"><b>${esc(m.nombre || '—')}</b><span>${esc(FC(m.fecha))} · ${TIPO[m.tipo] || 'gasto'}${m.antes ? ' · antes del reparto' : ''}${m.auto ? ' · va con su gasto' : ''}</span></div>
      <b class="cr-cr${m.creditos > 0 ? ' pos' : ''}">${signo(m.creditos)}${C(Math.abs(m.creditos))}</b>
      <div class="cr-de">${quien(m)}</div>
    </div>`).join('');
  return `<section class="cr-sec cr-hist cr-in" style="--n:6">
    <div class="cr-sec-cab"><h3>Historial</h3><span class="cr-mute">${lista.length} de ${d.total_movimientos}</span></div>
    <div class="cr-filtros"><div class="cr-chips">${chips}</div>${meses}</div>
    ${lista.length ? `<div class="cr-tabla">${filas}</div>` : '<p class="cr-nada">Nada con este filtro.</p>'}
    ${lista.length > ui.ver ? `<div class="cr-mas"><button type="button" class="cr-txt-btn" id="cr-mas">Ver ${Math.min(200, lista.length - ui.ver)} más</button></div>` : ''}
  </section>`;
}
function ajustes() {
  if (!R.admin || !D().hay) return '';
  const d = D(), rc = recargaInicio();
  const hoy = new Date(Date.now() - new Date().getTimezoneOffset() * 6e4).toISOString();
  return `<details class="cr-aj cr-in" style="--n:7">
    <summary>Ajustes (solo tú)</summary>
    <div class="cr-aj-in">
      <div class="cr-aj-b">
        <p>${rc ? `Ahora empieza en la recarga «${esc(rc.nombre)}» del ${esc(FC(rc.fecha))}: ${C0(d.personas.daniel.mitad - (d.total.recargas - rc.creditos) / 2)} para cada uno.` : `Ahora empieza el ${esc(FC(d.inicio.replace('T', ' ')))}.`} Desde el inicio, cada recarga también va a medias. Al cambiarlo, el saldo de inicio se recalcula con el saldo de ahora y los movimientos guardados${d.historia_desde ? ` (hay desde el ${esc(FC(d.historia_desde))})` : ''}.</p>
        <div class="cr-aj-f"><label>Inicio del reparto<input type="datetime-local" id="cr-inicio" value="${esc(d.inicio)}" max="${esc(hoy.slice(0, 16))}"></label>
          <button type="button" class="pbx-btn sm lime" id="cr-inicio-g">Guardar</button></div>
      </div>
      <div class="cr-aj-b">
        <p>Si la suscripción se cancela, lo que quede se pierde el último día. Con fecha, aquí y en la portada sale la cuenta atrás.</p>
        <div class="cr-aj-f"><label>Caducan los créditos<input type="date" id="cr-caduca" value="${esc(d.caduca || '')}"></label>
          <button type="button" class="pbx-btn sm lime" id="cr-caduca-g">Guardar</button>${d.caduca ? '<button type="button" class="pbx-btn sm" id="cr-caduca-q">Quitar</button>' : ''}</div>
      </div>
    </div>
  </details>`;
}
function vistaHF() {
  if (!D().hay) return `${cabApp()}${aviso()}<p class="cr-nada cr-in" style="--n:2">${D().conectado ? 'Leyendo Higgsfield por primera vez…' : 'Cuando Daniel conecte Higgsfield, aquí saldrán el saldo y los movimientos.'}</p>`;
  return cabApp() + aviso() + heroe() + bandaCaduca() + reparto()
    + `<section class="cr-graf cr-in" style="--n:4">${grafDias()}${grafHerr()}</section>`
    + bandeja() + historial() + ajustes();
}

/* ============ movimiento ============ */
const previo = new Map();   // último valor pintado de cada cifra y de cada arco (para rodar desde ahí)
const easeOut = (t) => 1 - Math.pow(1 - t, 4);
function animarCifras(desdeCero) {
  const els = raiz.querySelectorAll('.cr-roll');
  const lista = [];
  els.forEach((el) => {
    const k = el.dataset.roll, v = +el.dataset.v, f = el.dataset.f;
    const desde = previo.has(k) ? previo.get(k) : desdeCero ? 0 : v;
    previo.set(k, v);
    if (quieto() || desde === v) return;
    lista.push({ el, desde, v, f });
    el.innerHTML = fmtRoll(desde, f);
  });
  if (!lista.length) return;
  const t0 = performance.now(), dur = 900;
  const paso = (t) => {
    const p = Math.min(1, (t - t0) / dur), e = easeOut(p);
    lista.forEach((x) => { if (x.el.isConnected) x.el.innerHTML = fmtRoll(p >= 1 ? x.v : x.desde + (x.v - x.desde) * e, x.f); });
    if (p < 1) requestAnimationFrame(paso);
  };
  requestAnimationFrame(paso);
}
function animarArcos(desdeCero) {
  raiz.querySelectorAll('.cr-arc').forEach((el) => {
    const k = 'arc-' + el.dataset.arc, f = +el.dataset.f;
    const desde = previo.has(k) ? previo.get(k) : desdeCero ? 0 : f;
    previo.set(k, f);
    if (quieto() || Math.abs(desde - f) < 1e-4) return;
    el.animate({ strokeDasharray: [`${desde} 1`, `${f} 1`] }, { duration: 1100, easing: 'cubic-bezier(.16,1,.3,1)', delay: desdeCero ? 250 : 0, fill: 'backwards' });
  });
}
// FLIP: las filas que siguen se recolocan deslizándose (solo transform) en vez de saltar
function medirFilas() { const m = new Map(); raiz.querySelectorAll('[data-flip]').forEach((el, i) => { if (i < 80) m.set(el.dataset.flip, el.getBoundingClientRect().top); }); return m; }
function flip(antes) {
  if (!antes || quieto()) return;
  raiz.querySelectorAll('[data-flip]').forEach((el) => {
    const y0 = antes.get(el.dataset.flip); if (y0 == null) return;
    const dy = y0 - el.getBoundingClientRect().top;
    if (Math.abs(dy) > 1 && Math.abs(dy) < 600) el.animate({ transform: [`translateY(${dy}px)`, 'none'] }, { duration: 420, easing: 'cubic-bezier(.16,1,.3,1)' });
  });
}

/* ============ pintar ============ */
function pintar(entra, cero = entra) {
  if (!R && ui.app) return;
  const vista = ui.app || 'portada';
  const nueva = entra || pintadoVista !== vista;
  const antes = nueva ? null : medirFilas();
  pintadoCon = firma; pintadoVista = vista;
  raiz.dataset.vista = vista;
  raiz.innerHTML = ui.app === 'higgsfield' ? vistaHF() : portada();
  if (nueva && !quieto()) { raiz.classList.remove('cr-entra'); void raiz.offsetWidth; raiz.classList.add('cr-entra'); clearTimeout(pintar.h); pintar.h = setTimeout(() => raiz.classList.remove('cr-entra'), 1600); }
  animarCifras(nueva || cero); animarArcos(nueva || cero); flip(antes);
}
// Portada ⇄ app con View Transitions (el logo viaja de la tarjeta a la cabecera); sin ellas, un fundido corto
function irA(id) {
  const hacer = () => { ui.app = id; sessionStorage.setItem('cr-app', id); ui.sel = false; ui.marcados.clear(); pintar(true); };
  if (quieto()) { hacer(); return; }
  if (!document.startViewTransition) { hacer(); raiz.animate({ opacity: [0, 1], transform: ['translateY(10px)', 'none'] }, { duration: 320, easing: 'cubic-bezier(.16,1,.3,1)' }); return; }
  html.classList.add('cr-vt');
  let t; try { t = document.startViewTransition(hacer); } catch (e) { html.classList.remove('cr-vt'); hacer(); return; }
  const ida = !!id;
  t.ready.then(() => {
    html.animate({ opacity: [1, 0], transform: ['none', `scale(${ida ? .985 : 1.01})`] }, { duration: 180, easing: 'ease-in', fill: 'both', pseudoElement: '::view-transition-old(cr-vista)' });
    html.animate({ opacity: [0, 1], transform: [`translateY(${ida ? 14 : -10}px)`, 'none'] }, { duration: 380, delay: 60, easing: 'cubic-bezier(.16,1,.3,1)', fill: 'both', pseudoElement: '::view-transition-new(cr-vista)' });
  }).catch(() => {});
  t.finished.catch(() => {}).finally(() => html.classList.remove('cr-vt'));
  window.scrollTo({ top: 0 });
}

/* ============ tooltip de los 30 días ============ */
function tipDia(caja, i) {
  const d = D(), dias = d.diario; if (!dias[i]) return;
  const x = dias[i], tip = caja.querySelector('.cr-tip'), svg = caja.querySelector('svg'), foco = svg.querySelector('.cr-foco');
  const n = dias.length, W = 600, cw = W / n;
  foco.setAttribute('x', (i * cw).toFixed(1)); foco.classList.add('on');
  svg.querySelectorAll('.cr-col').forEach((g, k) => g.classList.toggle('apagada', k !== i));
  const tot = Math.max(0, x.daniel) + Math.max(0, x.adrian) + Math.max(0, x.sin);
  tip.innerHTML = `<b>${+x.dia.slice(8)} de ${MES[+x.dia.slice(5, 7) - 1]}</b>
    <span style="--c:${COL.daniel}"><i></i>${esc(R.personas.daniel)}<em>${C(x.daniel)}</em></span>
    <span style="--c:${COL.adrian}"><i></i>${esc(R.personas.adrian)}<em>${C(x.adrian)}</em></span>
    ${x.sin ? `<span style="--c:${COL['']}"><i></i>Sin asignar<em>${C(x.sin)}</em></span>` : ''}
    <span class="tot">Total<em>${C(tot)}</em></span>`;
  tip.hidden = false;
  const w = caja.clientWidth, px = (i + .5) / n * w, tw = tip.offsetWidth;
  tip.style.transform = `translateX(${Math.max(0, Math.min(w - tw, px - tw / 2)).toFixed(0)}px)`;
  caja.dataset.i = i;
}
function tipFuera(caja) {
  const tip = caja.querySelector('.cr-tip'); if (tip) tip.hidden = true;
  caja.querySelectorAll('.cr-col.apagada').forEach((g) => g.classList.remove('apagada'));
  const f = caja.querySelector('.cr-foco'); if (f) f.classList.remove('on');
  delete caja.dataset.i;
}
const idxDe = (caja, ev) => { const r = caja.getBoundingClientRect(); return Math.max(0, Math.min(D().diario.length - 1, Math.floor((ev.clientX - r.left) / r.width * D().diario.length))); };
raiz.addEventListener('pointermove', (e) => { const c = e.target.closest('.cr-dias'); if (c && R) tipDia(c, idxDe(c, e)); });
raiz.addEventListener('pointerdown', (e) => { const c = e.target.closest('.cr-dias'); if (c && R) tipDia(c, idxDe(c, e)); });
raiz.addEventListener('pointerout', (e) => { const c = e.target.closest('.cr-dias'); if (c && e.pointerType === 'mouse' && !c.contains(e.relatedTarget)) tipFuera(c); });
raiz.addEventListener('keydown', (e) => {
  const c = e.target.closest('.cr-dias'); if (!c || !R || !['ArrowLeft', 'ArrowRight', 'Escape'].includes(e.key)) return;
  e.preventDefault();
  if (e.key === 'Escape') { tipFuera(c); return; }
  const n = D().diario.length, i = c.dataset.i == null ? n - 1 : Math.max(0, Math.min(n - 1, +c.dataset.i + (e.key === 'ArrowLeft' ? -1 : 1)));
  tipDia(c, i);
});
raiz.addEventListener('focusout', (e) => { const c = e.target.closest('.cr-dias'); if (c) tipFuera(c); });

/* ============ «Es mío»: la fila vuela a la mitad de quien la coge ============ */
function vuela(fila, p) {
  if (quieto() || !fila) return;
  const destino = raiz.querySelector(`[data-mitad="${p}"] .cr-mnum`);
  const cr = fila.querySelector('.cr-cr'); if (!cr) return;
  const a = cr.getBoundingClientRect();
  let bx = innerWidth / 2, by = 40;
  if (destino) { const b = destino.getBoundingClientRect(); bx = b.left + b.width / 2; by = Math.max(24, Math.min(innerHeight - 24, b.top + b.height / 2)); }
  const ficha = document.createElement('div');
  ficha.className = 'cr-ficha'; ficha.textContent = cr.textContent; ficha.style.setProperty('--c', COL[p]);
  ficha.style.left = a.left + 'px'; ficha.style.top = a.top + 'px';
  document.body.appendChild(ficha);
  const fw = ficha.offsetWidth, fh = ficha.offsetHeight;
  const dx = bx - (a.left + fw / 2), dy = by - (a.top + fh / 2);
  ficha.animate([
    { transform: 'translate(0,0) scale(1)', opacity: 1 },
    { transform: `translate(${dx * .55}px,${dy * .45 - 40}px) scale(.9)`, opacity: 1, offset: .55 },
    { transform: `translate(${dx}px,${dy}px) scale(.45)`, opacity: 0 },
  ], { duration: 720, easing: 'cubic-bezier(.45,0,.2,1)' }).finished.finally(() => ficha.remove());
  fila.animate({ opacity: [1, 0], transform: ['none', `translateX(${p === 'daniel' ? -28 : 28}px)`] }, { duration: 260, easing: 'ease-in', fill: 'forwards' });
  setTimeout(() => { const m = raiz.querySelector(`[data-mitad="${p}"] .cr-mnum`); if (m) m.animate({ transform: ['scale(1)', 'scale(1.06)', 'scale(1)'] }, { duration: 420, easing: 'cubic-bezier(.16,1,.3,1)' }); }, 700);
}

/* ============ eventos ============ */
const hacer = async (fn) => { try { await fn(); } catch (e) { toast(e.message, true); } };
const asignar = (ids, p, filas) => hacer(async () => {
  ui.marcados.clear(); ui.sel = false;   // en bloque: al terminar se sale de «Elegir varios»
  try {
    const j = await post('creditos_asignar', { id: ids.join(','), persona: p });
    toast(p === '' ? 'Quitado' : `${j.n} movimiento${j.n === 1 ? '' : 's'} para ${nombre(p)}`);
  } catch (e) { (filas || []).forEach((f) => f.getAnimations().forEach((a) => a.cancel())); throw e; }
});
raiz.addEventListener('click', (e) => {
  const b = e.target.closest('button'); if (!b) return;
  const d = b.dataset;
  if (d.app) { irA(d.app); return; }
  if ('volver' in d) { irA(''); return; }
  if (!R) return;
  if (d.ir) { const t = document.getElementById(d.ir); if (t) t.scrollIntoView({ behavior: quieto() ? 'auto' : 'smooth', block: 'start' }); return; }
  if (b.id === 'cr-sello') { ui.cuenta = b.getAttribute('aria-expanded') !== 'true'; b.setAttribute('aria-expanded', ui.cuenta); const c = document.getElementById('cr-cuenta'); if (c) { c.hidden = !ui.cuenta; if (ui.cuenta && !quieto()) c.animate({ opacity: [0, 1], transform: ['translateY(-6px)', 'none'] }, { duration: 260, easing: 'cubic-bezier(.16,1,.3,1)' }); } return; }
  if (d.asignar) {
    const fila = b.closest('.cr-mov'); fila && fila.querySelectorAll('button').forEach((x) => { x.disabled = true; });
    vuela(fila, d.p); asignar([+d.asignar], d.p, fila ? [fila] : []); return;
  }
  if (b.id === 'cr-sel') { ui.sel = !ui.sel; ui.marcados.clear(); pintar(false); return; }
  if (d.bloque) {
    if (!ui.marcados.size) return;
    const filas = [...ui.marcados].map((id) => raiz.querySelector(`[data-flip="m${id}"]`)).filter(Boolean);
    filas.slice(0, 6).forEach((f) => vuela(f, d.bloque));
    asignar([...ui.marcados], d.bloque, filas); return;
  }
  if (d.filtro) { ui.persona = d.filtro; ui.ver = 80; pintar(false); return; }
  if (b.id === 'cr-mas') { ui.ver += 200; pintar(false); return; }
  if (b.id === 'cr-leer') return hacer(async () => {
    b.disabled = true; b.classList.add('gira');
    try {
      const j = await post('creditos_sincronizar', {});
      toast(j.error ? 'Higgsfield no responde: enseño lo último guardado' : j.leido ? 'Leído ahora mismo' : 'Ya estaba al día (se lee como mucho una vez por minuto)', !!j.error);
    } finally { const x = document.getElementById('cr-leer'); if (x) { x.disabled = false; x.classList.remove('gira'); } }
  });
  if (b.id === 'cr-inicio-g') return hacer(async () => {
    const v = document.getElementById('cr-inicio').value; if (!v) return;
    if (!confirm('¿Cambiar el inicio del reparto? La mitad de cada uno se vuelve a contar desde esa fecha.')) return;
    await post('creditos_inicio', { inicio: v }); toast('Inicio del reparto cambiado');
  });
  if (b.id === 'cr-caduca-g' || b.id === 'cr-caduca-q') return hacer(async () => {
    const v = b.id === 'cr-caduca-q' ? '' : document.getElementById('cr-caduca').value;
    if (b.id === 'cr-caduca-g' && !v) return;
    await post('creditos_caduca', { caduca: v }); toast(v ? 'Fecha de caducidad guardada' : 'Fecha de caducidad quitada');
  });
});
raiz.addEventListener('change', (e) => {
  const t = e.target; if (!R) return;
  if (t.dataset.marca) { const id = +t.dataset.marca; if (t.checked) ui.marcados.add(id); else ui.marcados.delete(id); pintar(false); return; }
  if (t.id === 'cr-todos') { sinAsignar().forEach((m) => { if (t.checked) ui.marcados.add(m.id); else ui.marcados.delete(m.id); }); pintar(false); return; }
  if (t.id === 'cr-mes') { ui.mes = t.value; ui.ver = 80; pintar(false); return; }
  if (t.dataset.reasignar) { t.disabled = true; asignar([+t.dataset.reasignar], t.value); }
});

async function abrir() {
  const primera = !raiz.dataset.vista;
  if (primera) { pintadoVista = null; if (!ui.app) pintar(true); else raiz.innerHTML = '<div class="ga-cargando"><i></i><i></i><i></i></div>'; }
  // Solo repinta si cambian los datos (o no hay nada pintado); en modo «Elegir varios» no se toca
  try {
    await cargar();
    if (primera) pintar(!!ui.app, true);   // la portada ya entró: ahora solo ruedan sus cifras
    else if (!ui.sel && pintadoCon !== firma) pintar(false);
    else { const l = raiz.querySelector('.cr-leido'); if (l) l.textContent = hace(D().leido_hace); }
  } catch (e) { pintadoCon = null; if (!ui.app) return toast('No se han podido leer los créditos: ' + e.message, true); raiz.innerHTML = `<p class="cr-nada">No se han podido abrir los créditos: ${esc(e.message)}</p>`; }
}
document.addEventListener('pb:page', (e) => { if (e.detail === 'creditos') abrir(); });
if (document.body.dataset.page === 'creditos' || window.PB_TAB === 'creditos') abrir();
})();
