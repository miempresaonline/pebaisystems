/* PEBAI · Panel — navegación de 7 secciones (23/11/2026, maqueta aprobada por Daniel).
   Resumen · Clientes · Growth Partner · Captación · Contenido · Empresa · Agentes. Cada sección tiene sus partes.
   Por debajo siguen las 14 páginas de siempre (#pb-tabs, oculto, con sus botones data-page y sus contadores): los módulos
   cargan sus datos al abrirse su página (evento pb:page) igual que antes, y quien pulsa un botón de #pb-tabs sigue llegando.
   Aquí solo se decide adónde llevar y se pinta: el menú lateral con la tarjeta flotante, las pestañas de sección, la ruta,
   la barra de abajo del móvil con sus hojas, las teclas 1–7, el deslizar del dedo y el índice para «Saltar a» (buscar.js).
   Permisos: solo se enseña lo que el rol puede ver (window.PB_YO.rol); el servidor ya lo bloquea por su cuenta. */
(() => {
'use strict';
const app = document.getElementById('pb-app');
const legado = document.getElementById('pb-tabs');
const rail = document.getElementById('pb-rail');
if (!app || !legado || !rail) return;
const $ = (s, r) => (r || document).querySelector(s);
const $$ = (s, r) => Array.from((r || document).querySelectorAll(s));
const YO = window.PB_YO || { rol: 'admin' };
const SOCIO = YO.rol !== 'admin';
const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]);
const N = (n) => new Intl.NumberFormat('es-ES').format(n);
const quieto = () => matchMedia('(prefers-reduced-motion: reduce)').matches;
const movil = matchMedia('(max-width: 960px)');
const esMac = /Mac|iPhone|iPad/.test(navigator.platform || navigator.userAgent || '');
const ss = { get(k) { try { return sessionStorage.getItem(k); } catch (e) { return null; } }, set(k, v) { try { sessionStorage.setItem(k, v); } catch (e) { /* nada */ } } };

const ICO = {
  home: '<path d="M3 10.5 12 3l9 7.5"/><path d="M5 9.5V20h14V9.5"/><path d="M10 20v-6h4v6"/>',
  users: '<circle cx="9" cy="8" r="3.5"/><path d="M2.5 20c.6-3.6 3.2-5.5 6.5-5.5s5.9 1.9 6.5 5.5"/><path d="M16 4.6a3.5 3.5 0 0 1 0 6.8M18 14.8c2 .7 3.2 2.4 3.5 5.2"/>',
  hand: '<path d="M7 11.5 10.5 8a2 2 0 0 1 2.8 0l4.2 4.2"/><path d="M2.5 12.5 7 8l3 3"/><path d="M21.5 12.5 17 8"/><path d="M8 15l2.5 2.5a1.6 1.6 0 0 0 2.3-2.3M10.5 13l3.2 3.2a1.6 1.6 0 0 0 2.3-2.3L13 11"/><path d="M5 15.5l2.5 2.5"/>',
  target: '<circle cx="12" cy="12" r="9"/><circle cx="12" cy="12" r="5"/><circle cx="12" cy="12" r="1.4"/>',
  mega: '<path d="M3 10v4h3l7 4V6L6 10H3z"/><path d="M16.5 9a4 4 0 0 1 0 6M19 6.5a7.5 7.5 0 0 1 0 11"/>',
  build: '<rect x="4" y="3" width="11" height="18" rx="1.5"/><path d="M15 9h4.5a.5.5 0 0 1 .5.5V21"/><path d="M8 7h3M8 11h3M8 15h3M3 21h18"/>',
  bot: '<rect x="4" y="8" width="16" height="12" rx="4"/><path d="M12 4v4"/><circle cx="12" cy="3.5" r="1"/><circle cx="9" cy="14" r="1.2"/><circle cx="15" cy="14" r="1.2"/><path d="M2 13v3M22 13v3"/>',
  doc: '<path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"/><path d="M14 3v5h5M9 13h6M9 17h4"/>',
  cal: '<rect x="3.5" y="5" width="17" height="15.5" rx="3"/><path d="M3.5 10h17M8 3v4M16 3v4"/><circle cx="12" cy="15" r="1.3"/>',
  chart: '<path d="M4 20V10M10 20V4M16 20v-7M22 20H2"/>',
  grid: '<rect x="3.5" y="3.5" width="7" height="7" rx="2"/><rect x="13.5" y="3.5" width="7" height="7" rx="2"/><rect x="3.5" y="13.5" width="7" height="7" rx="2"/><rect x="13.5" y="13.5" width="7" height="7" rx="2"/>',
  chat: '<path d="M20 12a8 8 0 0 1-11.6 7.1L4 20l1-4.2A8 8 0 1 1 20 12z"/>',
  map: '<path d="M12 21s-6.5-5.6-6.5-11a6.5 6.5 0 0 1 13 0C18.5 15.4 12 21 12 21z"/><circle cx="12" cy="10" r="2.4"/>',
  qr: '<rect x="3.5" y="3.5" width="6.5" height="6.5" rx="1.2"/><rect x="14" y="3.5" width="6.5" height="6.5" rx="1.2"/><rect x="3.5" y="14" width="6.5" height="6.5" rx="1.2"/><path d="M14 14h2.5v2.5H14zM18 18h2.5v2.5H18zM14 20.5h2M20.5 14v2"/>',
  share: '<circle cx="18" cy="5.5" r="2.5"/><circle cx="6" cy="12" r="2.5"/><circle cx="18" cy="18.5" r="2.5"/><path d="m8.2 10.8 7.6-4.1M8.2 13.2l7.6 4.1"/>',
  globe: '<circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3c2.5 2.7 3.6 5.7 3.6 9s-1.1 6.3-3.6 9c-2.5-2.7-3.6-5.7-3.6-9S9.5 5.7 12 3z"/>',
  euro: '<path d="M17.5 6.5A7 7 0 1 0 17.5 17.5"/><path d="M4 10.5h9M4 13.5h9"/>',
  folder: '<path d="M3 7a2 2 0 0 1 2-2h4l2 2.5h8a2 2 0 0 1 2 2V18a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/>',
  pen: '<path d="M4 20h4L19 9a2.8 2.8 0 0 0-4-4L4 16z"/><path d="M13.5 6.5l4 4"/>',
  coin: '<ellipse cx="12" cy="6.5" rx="7" ry="3"/><path d="M5 6.5v5c0 1.7 3.1 3 7 3s7-1.3 7-3v-5M5 11.5v5c0 1.7 3.1 3 7 3s7-1.3 7-3v-5"/>',
  mail: '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3 7 9 6 9-6"/>',
  alert: '<path d="M12 3.5 2.5 20h19z"/><path d="M12 10v4.5M12 17.5v.1"/>',
};
const ico = (n, cls) => `<svg class="${cls || 'pb-i'}" viewBox="0 0 24 24" aria-hidden="true">${ICO[n] || ''}</svg>`;
const n1 = (n, uno, varios) => `${N(n)} ${n === 1 ? uno : varios}`;

/* ============ las 7 secciones ============ */
// cnt: id del contador que ya existe (lo rellena cada módulo). pend: ese número es trabajo pendiente y suma en el número de la sección.
const SEC = [
  { id: 'resumen', n: 'Resumen', ic: 'home', parts: [
    { id: 'resumen', n: 'Resumen', ic: 'home', page: 'resumen', dato: () => 'de un vistazo' }] },
  { id: 'clientes', n: 'Clientes', ic: 'users', parts: [
    { id: 'solicitudes', n: 'Solicitudes', ic: 'doc', page: 'solicitudes', cnt: 'pb-leads-n', pend: true,
      dato: (n) => (n ? n1(n, 'sin revisar', 'sin revisar') : 'todo revisado'), origen: (n) => n1(n, 'solicitud sin revisar', 'solicitudes sin revisar') },
    { id: 'citas', n: 'Citas', ic: 'cal', page: 'citas', cnt: 'pb-citas-n', pend: true,
      dato: (n) => (n ? n1(n, 'próxima', 'próximas') : 'sin citas'), origen: (n) => n1(n, 'cita próxima', 'citas próximas') }] },
  { id: 'growth', n: 'Growth Partner', corto: 'Growth', ic: 'hand', parts: [
    { id: 'solicitudes', n: 'Solicitudes', ic: 'doc', page: 'growth', sub: 'solicitudes', cnt: 'pb-gp-n', pend: true,
      dato: (n) => (n ? n1(n, 'nueva', 'nuevas') : 'al día'), origen: (n) => n1(n, 'partner nuevo por revisar', 'partners nuevos por revisar') },
    { id: 'estadisticas', n: 'Estadísticas', ic: 'chart', page: 'growth', sub: 'estadisticas', dato: () => 'cifras y origen' }] },
  { id: 'captacion', n: 'Captación', ic: 'target', parts: [
    { id: 'empresas', n: 'Empresas', ic: 'build', page: 'prospectos', cnt: 'pb-pros-n', dato: (n) => (n != null ? n1(n, 'empresa', 'empresas') : 'por nicho y provincia') },
    { id: 'conversaciones', n: 'Conversaciones', ic: 'chat', page: 'conversaciones', cnt: 'pb-conv-n', pend: true,
      dato: (n) => (n ? N(n) + ' te toca' : 'todo contestado'), origen: (n) => n1(n, 'conversación espera tu respuesta', 'conversaciones esperan tu respuesta') },
    { id: 'mapa', n: 'Mapa', ic: 'map', page: 'mapa', dato: () => 'dónde están' },
    { id: 'qrs', n: 'QRs', ic: 'qr', page: 'qr', dato: () => 'escaneos y enlaces' },
    { id: 'email', n: 'Email', ic: 'mail', page: 'email', oculta: true, dato: () => 'agente de email' }] },
  { id: 'contenido', n: 'Contenido', ic: 'mega', parts: [
    { id: 'redes', n: 'Redes', ic: 'share', page: 'redes', dato: () => 'seguidores y publicaciones' },
    { id: 'plan', n: 'Contenido diciembre', corto: 'Diciembre', ic: 'cal', page: 'plan', dato: () => 'qué toca y quién' },
    { id: 'web', n: 'Web', ic: 'globe', page: 'web', dato: () => 'visitas y páginas' }] },
  { id: 'empresa', n: 'Empresa', ic: 'folder', parts: [
    { id: 'caja', n: 'Caja', ic: 'euro', page: 'caja', dato: () => (SOCIO ? 'solo para ver' : 'lo que entra y sale') },
    { id: 'gestoria', n: 'Gestoría', ic: 'doc', page: 'gestoria', dato: () => (SOCIO ? 'tu parte del reparto' : 'facturas e impuestos') },
    { id: 'pactos', n: 'Pactos', ic: 'pen', page: 'gestoria', sub: 'pactos', dato: () => 'acuerdos firmados' },
    { id: 'creditos', n: 'Créditos', ic: 'coin', page: 'creditos', dato: () => datoCreditos() }] },
  { id: 'agentes', n: 'Agentes', ic: 'bot', parts: [
    { id: 'agentes', n: 'Agentes', ic: 'bot', page: 'agentes', dato: () => estadoAgentes() },
    { id: 'gasto', n: 'Gasto IA', ic: 'coin', page: 'gasto', soloAdmin: true, dato: () => 'lo que cuesta la IA' }] },
];
const AVISO_AGENTES = 'Apagados por Daniel el 19/11';
const sec = (id) => SEC.find((s) => s.id === id);
// Una parte existe si su página está en el panel (Gasto IA no se pinta para un socio) y su rol la puede ver
const existe = (p) => !(p.soloAdmin && SOCIO) && !!document.getElementById('page-' + p.page);
const partes = (s) => s.parts.filter(existe);
const visibles = (s) => partes(s).filter((p) => !p.oculta);
const liveEl = () => document.getElementById('pb-ag-live');
const apagados = () => { const l = liveEl(); return !l || l.dataset.s !== 'ok'; };
// Empresa › Créditos: el saldo de Higgsfield guardado (lo pone index.php y lo renueva creditos.js en #page-creditos)
function datoCreditos() { const s = (document.getElementById('page-creditos') || {}).dataset?.saldo; return s != null && s !== '' && isFinite(+s) ? new Intl.NumberFormat('es-ES', { useGrouping: 'always' }).format(Math.round(+s)) + ' créditos' : 'saldo de Higgsfield'; }
function estadoAgentes() { const l = liveEl(); if (!l || !l.dataset.s) return 'apagados'; const t = (l.title || '').replace(/^WhatsApp:\s*/, ''); return l.dataset.s === 'ok' ? (t || 'en marcha') : 'apagados'; }

/* ============ contadores vivos ============ */
function cuenta(p) {
  if (!p.cnt) return null;
  const e = document.getElementById(p.cnt); if (!e) return null;
  if (e.style.display === 'none') return 0;
  const t = e.textContent.replace(/\./g, '').trim();
  if (t === '') return 0;
  return /^\d+$/.test(t) ? +t : null;
}
const pendiente = (p) => (p.pend ? cuenta(p) || 0 : 0);
const pendSec = (s) => visibles(s).reduce((a, p) => a + pendiente(p), 0);

/* ============ dónde estás ============ */
const subDe = (page) => { const r = (window.PB_SUB || {})[page]; try { return r && r.get ? r.get() : null; } catch (e) { return null; } };
function parteDePagina(page) {
  for (const s of SEC) for (const p of s.parts) {
    if (p.page !== page || !existe(p)) continue;
    if (page === 'growth') { if ((subDe('growth') || 'solicitudes') === p.sub) return [s, p]; continue; }
    if (page === 'gestoria') { if ((subDe('gestoria') === 'pactos') === (p.sub === 'pactos')) return [s, p]; continue; }
    return [s, p];
  }
  return [SEC[0], SEC[0].parts[0]];
}
let cur = { s: 'resumen', p: 'resumen' };
let ultimas = {}; try { ultimas = JSON.parse(ss.get('pb-nav-ultima') || '{}') || {}; } catch (e) { ultimas = {}; }
// En Gestoría se recuerda la última pestaña que no es Pactos (Pactos es su propia parte)
const gsUltima = () => ss.get('pb-nav-gs') || (SOCIO ? 'suparte' : 'resumen');

// Al pulsar una sección: la parte con algo pendiente o, si no hay, la última que visitaste
function entrada(s) {
  const ps = visibles(s);
  const conTrabajo = ps.find((p) => pendiente(p) > 0); if (conTrabajo) return conTrabajo;
  const u = ps.find((p) => p.id === ultimas[s.id]); return u || ps[0];
}

/* ============ ir a una parte ============ */
function abrirParte(p) {
  const R = window.PB_SUB || {};
  if (p.page === 'growth' && R.growth) R.growth.set(p.sub);
  if (p.page === 'gestoria' && R.gestoria) R.gestoria.set(p.sub === 'pactos' ? 'pactos' : gsUltima());
  if (document.body.dataset.page !== p.page) {
    const b = legado.querySelector(`button[data-page="${p.page}"]:not(#pb-nav-control)`);
    if (b) b.click();
  } else { window.scrollTo({ top: 0 }); sync(); }
}
// El contenido cambia con View Transitions (de lado entre pestañas de la misma sección, hacia arriba entre secciones).
// Sin View Transitions: un fundido con transform en la página. Con «reducir movimiento», al momento.
function transicion(fn, dir, page) {
  const html = document.documentElement;
  if (quieto() || document.hidden) { fn(); return; }
  if (document.startViewTransition) {
    html.classList.add('pb-vt');
    let t;
    try { t = document.startViewTransition(fn); } catch (e) { html.classList.remove('pb-vt'); fn(); return; }
    t.ready.then(() => {
      const dx = dir * 28;
      try {
        html.animate({ opacity: [1, 0], transform: ['none', dir ? `translateX(${-dx}px)` : 'translateY(-8px)'] }, { duration: 170, easing: 'ease-in', fill: 'both', pseudoElement: '::view-transition-old(pb-vista)' });
        html.animate({ opacity: [0, 1], transform: [dir ? `translateX(${dx}px)` : 'translateY(14px)', 'none'] }, { duration: 320, easing: 'cubic-bezier(.16,1,.3,1)', fill: 'both', pseudoElement: '::view-transition-new(pb-vista)' });
      } catch (e) { /* sin animación */ }
    }).catch(() => {});
    t.finished.catch(() => {}).finally(() => html.classList.remove('pb-vt'));
    return;
  }
  const pg = document.getElementById('page-' + page);
  const yaVista = !!(pg && window.pbEntradaVista && window.pbEntradaVista(pg.id));
  if (yaVista) html.classList.add('pb-vt');   // glass.js no repite su fundido: lo hace esto
  fn();
  html.classList.remove('pb-vt');
  if (yaVista && pg.animate) pg.animate([{ opacity: 0, transform: dir ? `translateX(${dir * 24}px)` : 'translateY(12px)' }, { opacity: 1, transform: 'none' }], { duration: 300, easing: 'cubic-bezier(.16,1,.3,1)' });
}
function ir(sid, pid) {
  const s = sec(sid); if (!s) return false;
  const ps = partes(s);
  const p = ps.find((x) => x.id === pid) || entrada(s); if (!p) return false;
  if (cur.s === s.id && cur.p === p.id && document.body.dataset.page === p.page) { window.scrollTo({ top: 0, behavior: quieto() ? 'auto' : 'smooth' }); return true; }
  const orden = visibles(s);
  const dir = cur.s === s.id ? Math.sign(orden.indexOf(p) - orden.findIndex((x) => x.id === cur.p)) : 0;
  cerrarFly(); cerrarHoja();
  transicion(() => abrirParte(p), dir, p.page);
  return true;
}
const irSeccion = (sid) => { const s = sec(sid); if (s) ir(s.id, entrada(s).id); };

/* ============ pintar ============ */
function sync() {
  const page = document.body.dataset.page || 'resumen';
  const [s, p] = parteDePagina(page);
  const nuevaSec = s.id !== cur.s;
  cur = { s: s.id, p: p.id };
  if (!p.oculta) { ultimas[s.id] = p.id; ss.set('pb-nav-ultima', JSON.stringify(ultimas)); }
  document.body.dataset.sec = s.id; document.body.dataset.parte = p.id;
  marcarRail(); marcarDock(); pintarTabs(nuevaSec); pintarCrumb();
}
document.addEventListener('pb:page', sync);
// Un módulo cambió su pestaña interna (Gestoría: Pactos sí o no; Growth: Solicitudes o Estadísticas)
document.addEventListener('pb:sub', (e) => {
  const d = e.detail || {};
  if (d.page === 'gestoria' && d.tab && d.tab !== 'pactos') ss.set('pb-nav-gs', d.tab);
  if (d.page === (document.body.dataset.page || '')) sync();
});

/* ---------- ruta de arriba: «Captación / Conversaciones» ---------- */
const crumbEl = document.getElementById('pb-crumb');
function pintarCrumb() {
  if (!crumbEl) return;
  const s = sec(cur.s), p = s.parts.find((x) => x.id === cur.p) || s.parts[0];
  const varias = visibles(s).length > 1 || p.oculta;
  crumbEl.innerHTML = varias ? `<button type="button" class="pb-crumb-s" data-sec="${s.id}">${esc(s.n)}</button><i aria-hidden="true">/</i><b>${esc(p.n)}</b>` : `<b>${esc(s.n)}</b>`;
}
if (crumbEl) crumbEl.addEventListener('click', (e) => { const b = e.target.closest('[data-sec]'); if (b) irSeccion(b.dataset.sec); });

/* ---------- pestañas de sección (con el indicador que viaja de pulido.js) ---------- */
const stW = document.getElementById('pb-st-w'), st = document.getElementById('pb-st'), stAv = document.getElementById('pb-st-aviso');
const tabHtml = (p) => { const n = cuenta(p), pd = p.pend && n > 0; return `${pd ? '<span class="pb-st-dot" aria-hidden="true"></span>' : ''}<span>${esc(p.n)}</span>${n ? `<em>${N(n)}</em>` : ''}`; };
function pintarTabs(nuevaSec) {
  if (!st || !stW) return;
  const s = sec(cur.s), ps = visibles(s);
  const aviso = s.id === 'agentes' && apagados();
  const varias = ps.length > 1;
  stW.hidden = !varias && !aviso;
  document.body.classList.toggle('pb-st-on', !stW.hidden);
  st.hidden = !varias;
  const ids = ps.map((p) => p.id).join(',');
  if (nuevaSec || st.dataset.s !== s.id || st.dataset.ids !== ids) {
    st.querySelectorAll('.pb-ind').forEach((x) => x.remove()); st._pbL = null; st._pbR = null;
    st.querySelectorAll('button').forEach((x) => x.remove());
    ps.forEach((p) => {
      const b = document.createElement('button'); b.type = 'button'; b.setAttribute('role', 'tab'); b.dataset.p = p.id;
      st.append(b);
    });
    st.dataset.s = s.id; st.dataset.ids = ids;
    st.setAttribute('aria-label', 'Partes de ' + s.n);
  }
  st.querySelectorAll('button').forEach((b) => {
    const p = ps.find((x) => x.id === b.dataset.p); if (!p) return;
    const h = tabHtml(p); if (b.innerHTML !== h) b.innerHTML = h;
    const on = p.id === cur.p;
    b.classList.toggle('on', on); b.classList.toggle('pend', !!(p.pend && cuenta(p) > 0));
    b.setAttribute('aria-selected', on ? 'true' : 'false'); b.tabIndex = on ? 0 : -1;
  });
  if (stAv) { stAv.hidden = !aviso; if (aviso) stAv.innerHTML = `${ico('alert')}<span>${AVISO_AGENTES}</span>`; }
  if (window.pbSeg && varias) requestAnimationFrame(() => window.pbSeg(st));
}
if (st) {
  st.addEventListener('click', (e) => { const b = e.target.closest('button[data-p]'); if (b) ir(cur.s, b.dataset.p); });
  st.addEventListener('keydown', (e) => {
    if (e.key !== 'ArrowRight' && e.key !== 'ArrowLeft') return;
    const bs = $$('button[data-p]', st), i = bs.findIndex((b) => b.classList.contains('on')), j = i + (e.key === 'ArrowRight' ? 1 : -1);
    if (j < 0 || j >= bs.length) return;
    e.preventDefault(); ir(cur.s, bs[j].dataset.p); requestAnimationFrame(() => { const n = st.querySelector('button.on'); if (n) n.focus(); });
  });
}

/* ============ menú lateral (escritorio) + tarjeta flotante ============ */
rail.innerHTML = '<span class="pb-rail-hl" aria-hidden="true"></span><span class="pb-rail-act" aria-hidden="true"></span>'
  + SEC.map((s, i) => `<button type="button" class="pb-ri" data-sec="${s.id}" aria-haspopup="menu" aria-keyshortcuts="${i + 1}">${ico(s.ic)}<span class="t">${esc(s.corto || s.n)}</span><em class="pb-ri-n" hidden></em>${s.id === 'agentes' ? '<i class="pb-live pb-ri-live" aria-hidden="true"></i>' : ''}</button>`).join('');
const railItems = $$('.pb-ri', rail);
const railHl = $('.pb-rail-hl', rail), railAct = $('.pb-rail-act', rail);
function marcarRail() {
  railItems.forEach((b) => { const on = b.dataset.sec === cur.s; b.classList.toggle('on', on); if (on) b.setAttribute('aria-current', 'page'); else b.removeAttribute('aria-current'); });
  colocarRail();
}
function colocarRail() { const b = rail.querySelector('.pb-ri.on'); if (b && railAct) sinSalto(railAct, () => { railAct.style.transform = `translateY(${b.offsetTop}px)`; railAct.style.height = b.offsetHeight + 'px'; }); }
// La primera vez (al cargar) el marcador se pone en su sitio sin viajar desde arriba
function sinSalto(el, fn) {
  if (el.dataset.puesto) { fn(); return; }
  el.style.transition = 'none'; fn(); void el.offsetWidth; el.style.transition = '';
  if (el.offsetWidth || el.offsetHeight) el.dataset.puesto = '1';
}

const fly = document.createElement('div'); fly.className = 'pb-fly'; fly.setAttribute('role', 'menu'); fly.setAttribute('aria-hidden', 'true');
document.body.append(fly);
let flySec = null, flyBtn = null, cierre = 0, aimT = 0, ultMov = 0;
const locs = [];
document.addEventListener('mousemove', (e) => { ultMov = performance.now(); locs.push({ x: e.clientX, y: e.clientY }); if (locs.length > 3) locs.shift(); }, { passive: true });
// ¿El ratón va camino de la tarjeta? (triángulo entre el puntero de antes y las esquinas de la tarjeta)
function apuntaATarjeta() {
  if (!fly.classList.contains('on') || locs.length < 2 || performance.now() - ultMov > 220) return false;
  const r = fly.getBoundingClientRect(), a = locs[locs.length - 1], p = locs[0];
  if (a.x >= r.left) return false;
  const up = { x: r.left, y: r.top - 20 }, dn = { x: r.left, y: r.bottom + 20 };
  const sl = (u, v) => (v.y - u.y) / (v.x - u.x || 1e-3);
  return sl(a, up) < sl(p, up) && sl(a, dn) > sl(p, dn) && a.x >= p.x;
}
function lineaOrigen(s) {
  if (s.id === 'agentes' && apagados()) return `<p class="pb-fly-o off">${AVISO_AGENTES}</p>`;
  const n = pendSec(s), pend = visibles(s).filter((p) => pendiente(p) > 0);
  if (!n) return `<p class="pb-fly-o">Nada pendiente · abre en la última que viste</p>`;
  return `<p class="pb-fly-o">El <b>${N(n)}</b> viene de: ${pend.map((p) => `<b>${esc(p.n)}</b> (${esc(p.origen ? p.origen(pendiente(p)) : '')})`).join(' · ')}</p>`;
}
const parteBtn = (s, p, extra) => { const pd = pendiente(p) > 0; return `<button type="button" role="menuitem" class="pb-pt${pd ? ' pend' : ''}${cur.s === s.id && cur.p === p.id ? ' aqui' : ''}" data-sec="${s.id}" data-p="${p.id}">${extra || ''}<span class="ic">${ico(p.ic)}</span><span class="nm">${esc(p.n)}</span>${pd ? '<span class="pb-pdot" aria-hidden="true"></span>' : ''}<span class="dt">${esc(p.dato(cuenta(p)))}</span></button>`; };
function htmlFly(s) {
  const i = SEC.indexOf(s), ps = visibles(s), hay = ps.some((p) => pendiente(p) > 0);
  return `<div class="pb-fly-h"><h3>${esc(s.n)}</h3><kbd>${i + 1}</kbd></div>${lineaOrigen(s)}
    <div class="pb-parts">${ps.map((p) => parteBtn(s, p, '<span class="ring" aria-hidden="true"></span>')).join('')}</div>
    <div class="pb-fly-pie">Clic en «${esc(s.corto || s.n)}» abre ${hay ? 'lo pendiente' : 'la última parte que viste'}.</div>`;
}
function abrirFly(sid, b, origen) {
  if (movil.matches) return;
  clearTimeout(cierre);
  const s = sec(sid); const ya = fly.classList.contains('on');
  flySec = sid; flyBtn = b;
  fly.innerHTML = htmlFly(s);
  fly.classList.toggle('origen', !!origen);
  const br = b.getBoundingClientRect(), h = fly.offsetHeight;
  const x = br.right + 14; let y = br.top - 8; y = Math.max(12, Math.min(y, innerHeight - h - 12));
  fly.style.setProperty('--fl', `${Math.max(14, Math.min(h - 26, br.top + br.height / 2 - y - 6))}px`);
  if (!ya) { fly.style.transition = 'none'; fly.style.left = x + 'px'; fly.style.top = '0px'; fly.style.translate = `0 ${y}px`; void fly.offsetHeight; fly.style.transition = ''; }
  else { fly.style.left = x + 'px'; fly.style.translate = `0 ${y}px`; }
  fly.classList.add('on'); fly.setAttribute('aria-hidden', 'false');
  b.setAttribute('aria-expanded', 'true');
  if (railHl) { railHl.style.transform = `translateY(${b.offsetTop}px)`; railHl.style.height = b.offsetHeight + 'px'; }
}
function cerrarFly() { fly.classList.remove('on', 'origen'); fly.setAttribute('aria-hidden', 'true'); railItems.forEach((b) => b.removeAttribute('aria-expanded')); flySec = null; flyBtn = null; }
function programarCierre() {
  clearTimeout(cierre);
  const chk = () => {
    if (fly.matches(':hover') || fly.contains(document.activeElement) || (flyBtn && flyBtn.matches(':hover'))) return;
    if (apuntaATarjeta()) { cierre = setTimeout(chk, 120); return; }
    cerrarFly();
  };
  cierre = setTimeout(chk, 260);
}
railItems.forEach((b) => {
  b.addEventListener('mouseenter', () => {
    if (railHl) { railHl.style.transform = `translateY(${b.offsetTop}px)`; railHl.style.height = b.offsetHeight + 'px'; }
    const intento = () => {
      clearTimeout(aimT);
      if (!b.matches(':hover')) return;
      if (flySec && flySec !== b.dataset.sec && apuntaATarjeta()) { aimT = setTimeout(intento, 120); return; }
      abrirFly(b.dataset.sec, b, false);
    };
    intento();
  });
  b.addEventListener('mouseleave', programarCierre);
  b.addEventListener('focus', () => { if (b.matches(':focus-visible')) abrirFly(b.dataset.sec, b, false); });
  b.addEventListener('click', () => { cerrarFly(); irSeccion(b.dataset.sec); });
  const bd = b.querySelector('.pb-ri-n');
  bd.addEventListener('mouseenter', () => { if (flySec === b.dataset.sec) fly.classList.add('origen'); else abrirFly(b.dataset.sec, b, true); });
  bd.addEventListener('mouseleave', () => fly.classList.remove('origen'));
});
fly.addEventListener('mouseenter', () => { clearTimeout(cierre); clearTimeout(aimT); });
fly.addEventListener('mouseleave', programarCierre);
fly.addEventListener('click', (e) => { const t = e.target.closest('.pb-pt'); if (!t) return; const s = t.dataset.sec, p = t.dataset.p; cerrarFly(); ir(s, p); });
fly.addEventListener('focusout', (e) => { if (!fly.contains(e.relatedTarget) && !rail.contains(e.relatedTarget)) programarCierre(); });
rail.addEventListener('keydown', (e) => {
  if ((e.key === 'ArrowDown' || e.key === 'ArrowRight') && fly.classList.contains('on') && e.target.closest('.pb-ri')) { const f = fly.querySelector('.pb-pt'); if (f) { e.preventDefault(); f.focus(); } }
});
fly.addEventListener('keydown', (e) => {
  const it = $$('.pb-pt', fly); const i = it.indexOf(document.activeElement);
  if (e.key === 'ArrowDown' || e.key === 'ArrowUp') { e.preventDefault(); it[(i + (e.key === 'ArrowDown' ? 1 : -1) + it.length) % it.length].focus(); }
  else if (e.key === 'Escape' || e.key === 'ArrowLeft') { e.preventDefault(); const b = flyBtn; cerrarFly(); if (b) b.focus(); }
});
window.addEventListener('scroll', () => { if (fly.classList.contains('on') && !fly.matches(':hover')) cerrarFly(); }, { passive: true });

/* ============ móvil: barra de abajo, mantener pulsado y «Menú» ============ */
const DOCK = ['resumen', 'clientes', 'captacion', 'empresa', 'menu'];
const dock = document.createElement('nav'); dock.className = 'pb-dock'; dock.setAttribute('aria-label', 'Secciones');
dock.innerHTML = '<span class="pb-dock-act" aria-hidden="true"></span>' + DOCK.map((id) => {
  if (id === 'menu') return `<button type="button" class="pb-di" data-d="menu" aria-label="Menú con las 7 secciones">${ico('grid')}<span>Menú</span><em class="pb-ri-n" hidden></em></button>`;
  const s = sec(id);
  return `<button type="button" class="pb-di" data-d="${id}" aria-label="${esc(s.n)}. Mantén pulsado para ver sus partes">${ico(s.ic)}<span>${esc(s.corto || s.n)}</span><em class="pb-ri-n" hidden></em></button>`;
}).join('');
document.body.append(dock);
const dockAct = $('.pb-dock-act', dock);
function marcarDock() {
  const k = DOCK.includes(cur.s) ? cur.s : 'menu';
  const bs = $$('.pb-di', dock); bs.forEach((b) => b.classList.toggle('on', b.dataset.d === k));
  const i = bs.findIndex((b) => b.classList.contains('on'));
  if (dockAct && i >= 0) sinSalto(dockAct, () => { dockAct.style.transform = `translateX(${i * 100}%)`; });
}
$$('.pb-di', dock).forEach((b) => {
  const id = b.dataset.d;
  let tm = 0, x0 = 0, y0 = 0, disparado = false;
  const limpiar = () => { clearTimeout(tm); b.classList.remove('pulsando'); };
  b.addEventListener('pointerdown', (e) => {
    if (id === 'menu' || e.button > 0) return;
    disparado = false; x0 = e.clientX; y0 = e.clientY; b.classList.add('pulsando');
    tm = setTimeout(() => { disparado = true; b.classList.remove('pulsando'); try { if (navigator.vibrate) navigator.vibrate(12); } catch (er) { /* nada */ } abrirHojaSeccion(id); }, 380);
  });
  b.addEventListener('pointermove', (e) => { if (Math.hypot(e.clientX - x0, e.clientY - y0) > 10) limpiar(); });
  ['pointerup', 'pointercancel', 'pointerleave'].forEach((ev) => b.addEventListener(ev, limpiar));
  b.addEventListener('contextmenu', (e) => e.preventDefault());
  b.addEventListener('click', (e) => {
    if (disparado) { e.preventDefault(); disparado = false; return; }
    if (id === 'menu') { if (hoja.classList.contains('on') && hoja.dataset.tipo === 'menu') cerrarHoja(); else abrirMenu(); return; }
    cerrarHoja(); irSeccion(id);
  });
});

const velo = document.createElement('div'); velo.className = 'pb-hoja-velo';
const hoja = document.createElement('div'); hoja.className = 'pb-hoja'; hoja.setAttribute('role', 'dialog'); hoja.setAttribute('aria-modal', 'true'); hoja.setAttribute('aria-hidden', 'true');
document.body.append(velo, hoja);
let hojaT = 0;
function abrirHoja(html, tipo, titulo) {
  hoja.innerHTML = '<div class="pb-hoja-asa" aria-hidden="true"><i></i></div>' + html;
  hoja.dataset.tipo = tipo; hoja.setAttribute('aria-label', titulo);
  hoja.scrollTop = 0; hojaT = performance.now();
  hoja.classList.add('on'); velo.classList.add('on'); hoja.setAttribute('aria-hidden', 'false');
  document.body.classList.add('pb-hoja-on');
  const m = dock.querySelector('[data-d="menu"]'); if (m) m.classList.toggle('abierto', tipo === 'menu');
}
function cerrarHoja() {
  if (!hoja.classList.contains('on')) return;
  hoja.classList.remove('on'); velo.classList.remove('on'); hoja.setAttribute('aria-hidden', 'true');
  document.body.classList.remove('pb-hoja-on');
  const m = dock.querySelector('[data-d="menu"]'); if (m) m.classList.remove('abierto');
}
velo.addEventListener('click', () => { if (performance.now() - hojaT > 350) cerrarHoja(); });
function htmlHojaSeccion(s) {
  const n = pendSec(s), pend = visibles(s).filter((p) => pendiente(p) > 0);
  const linea = s.id === 'agentes' && apagados() ? `<p class="pb-fly-o off">${AVISO_AGENTES}</p>`
    : n ? `<p class="pb-fly-o">El <b>${N(n)}</b> viene de: ${pend.map((p) => `<b>${esc(p.n)}</b> (${esc(p.origen(pendiente(p)))})`).join(' · ')}</p>` : '<p class="pb-fly-o">Elige una parte</p>';
  return `<h3>${esc(s.n)}</h3>${linea}<div class="pb-parts">${visibles(s).map((p) => parteBtn(s, p)).join('')}</div>`;
}
function abrirHojaSeccion(sid) { const s = sec(sid); abrirHoja(htmlHojaSeccion(s), 'sec:' + sid, s.n); }
function htmlMenu() {
  const tema = document.documentElement.dataset.theme === 'light' ? 'Tema oscuro' : 'Tema claro';
  return `<h3>Todas las secciones</h3><p class="pb-fly-o">Toca una sección o ve directo a una parte.</p><div class="pb-grid7">${SEC.map((s) => {
    const n = pendSec(s), ps = visibles(s), off = s.id === 'agentes' && apagados();
    return `<div class="pb-cel${off ? ' off' : ''}"><button type="button" class="pb-cel-s" data-secir="${s.id}">${ico(s.ic)}<span>${esc(s.n)}</span>${n ? `<em>${N(n)}</em>` : ''}</button>${off ? `<small>${AVISO_AGENTES}</small>` : ''}${ps.length > 1 ? `<div class="pb-chips7">${ps.map((p) => `<button type="button" class="${pendiente(p) > 0 ? 'pend' : ''}" data-sec="${s.id}" data-p="${p.id}">${pendiente(p) > 0 ? '<span class="pb-pdot" aria-hidden="true"></span>' : ''}${esc(p.n)}</button>`).join('')}</div>` : ''}</div>`;
  }).join('')}</div><div class="pb-hoja-pie"><button type="button" class="pb-btn" data-hoja="tema">${tema}</button><a class="pb-btn ghost" href="${esc(app.dataset.base)}?salir=1">Salir</a></div>`;
}
function abrirMenu() { abrirHoja(htmlMenu(), 'menu', 'Todas las secciones'); }
hoja.addEventListener('click', (e) => {
  const a = e.target.closest('[data-secir]'); if (a) { cerrarHoja(); irSeccion(a.dataset.secir); return; }
  const p = e.target.closest('[data-p]'); if (p) { cerrarHoja(); ir(p.dataset.sec, p.dataset.p); return; }
  if (e.target.closest('[data-hoja="tema"]')) { const t = document.getElementById('pb-theme'); cerrarHoja(); if (t) t.click(); }
});
// Deslizar la hoja hacia abajo la cierra
{ let y0 = null; hoja.addEventListener('touchstart', (e) => { y0 = hoja.scrollTop <= 0 ? e.touches[0].clientY : null; }, { passive: true });
  hoja.addEventListener('touchmove', (e) => { if (y0 != null && e.touches[0].clientY - y0 > 70) { y0 = null; cerrarHoja(); } }, { passive: true }); }

/* ---------- deslizar el dedo sobre el contenido cambia de pestaña ---------- */
const mainEl = $('.pb-main');
// No se cuenta como deslizar lo que ya se desliza solo: mapas, la oficina 3D, campos, chats y filas con scroll de lado
function noDesliza(el) {
  for (let n = el; n && n !== mainEl && n.nodeType === 1; n = n.parentElement) {
    if (/^(INPUT|TEXTAREA|SELECT|CANVAS)$/.test(n.tagName) || n.isContentEditable) return true;
    if (n.matches('.pb-mapa,#pb-of,.pb-of-wrap,.maplibregl-map,.leaflet-container,[data-sin-deslizar],.pc-panel,.pb-drawer')) return true;
    if (n.scrollWidth > n.clientWidth + 2) { const ox = getComputedStyle(n).overflowX; if (ox === 'auto' || ox === 'scroll') return true; }
  }
  return false;
}
let sw = null;
if (mainEl) {
  mainEl.addEventListener('touchstart', (e) => {
    if (!movil.matches || e.touches.length !== 1 || noDesliza(e.target)) { sw = null; return; }
    const t = e.touches[0]; sw = { x: t.clientX, y: t.clientY, t: Date.now() };
  }, { passive: true });
  mainEl.addEventListener('touchend', (e) => {
    if (!sw) return; const t = e.changedTouches[0]; const dx = t.clientX - sw.x, dy = t.clientY - sw.y, dt = Date.now() - sw.t; sw = null;
    if (Math.abs(dx) < 60 || Math.abs(dx) < Math.abs(dy) * 1.6 || dt > 700) return;
    const ps = visibles(sec(cur.s)), i = ps.findIndex((p) => p.id === cur.p), j = i + (dx < 0 ? 1 : -1);
    if (i < 0 || j < 0 || j >= ps.length) return;
    ir(cur.s, ps[j].id);
  }, { passive: true });
}

/* ============ teclas 1–7 (nunca mientras se escribe ni con algo abierto encima) ============ */
const escribiendo = (el) => !!el && (el.isContentEditable || /^(INPUT|TEXTAREA|SELECT)$/.test(el.tagName));
const hayCapa = () => !!($('.pb-bus:not([hidden])') || $('.pb-cj-veil') || $('.pb-yo-menu') || $('.pb-bell-menu') || hoja.classList.contains('on') || document.body.classList.contains('pb-locked'));
document.addEventListener('keydown', (e) => {
  if (!/^[1-7]$/.test(e.key) || e.ctrlKey || e.metaKey || e.altKey || e.repeat) return;
  if (escribiendo(document.activeElement) || escribiendo(e.target) || hayCapa()) return;
  // Va antes que los atajos de la oficina 3D (1–9 abren sus salas): las teclas 1–7 son de las secciones
  e.preventDefault(); e.stopImmediatePropagation();
  irSeccion(SEC[+e.key - 1].id);
}, true);
document.addEventListener('keydown', (e) => { if (e.key === 'Escape') { if (hoja.classList.contains('on')) cerrarHoja(); if (fly.classList.contains('on')) { const b = flyBtn; cerrarFly(); if (b && fly.contains(document.activeElement)) b.focus(); } } });

/* ============ números vivos: los contadores de siempre, sumados por sección ============ */
function pintarNumeros() {
  SEC.forEach((s) => {
    const n = pendSec(s);
    const b = rail.querySelector(`.pb-ri[data-sec="${s.id}"]`);
    if (b) {
      const em = b.querySelector('.pb-ri-n'); em.hidden = !n; em.textContent = n ? (n > 99 ? '99+' : N(n)) : '';
      b.setAttribute('aria-label', `${s.n}${n ? `, ${N(n)} pendientes` : ''}${s.id === 'agentes' && apagados() ? ', apagados' : ''} (tecla ${SEC.indexOf(s) + 1})`);
      b.classList.toggle('off', s.id === 'agentes' && apagados());
    }
    const d = dock.querySelector(`.pb-di[data-d="${s.id}"]`);
    if (d) { const em = d.querySelector('.pb-ri-n'); em.hidden = !n; em.textContent = n ? (n > 99 ? '99+' : N(n)) : ''; }
  });
  const fuera = SEC.filter((s) => !DOCK.includes(s.id)).reduce((a, s) => a + pendSec(s), 0);
  const m = dock.querySelector('[data-d="menu"] .pb-ri-n'); if (m) { m.hidden = !fuera; m.textContent = fuera ? (fuera > 99 ? '99+' : N(fuera)) : ''; }
  // el punto de estado de los agentes, también en el menú nuevo
  const l = liveEl(), rl = rail.querySelector('.pb-ri-live'); if (l && rl) { if (l.dataset.s) rl.dataset.s = l.dataset.s; else delete rl.dataset.s; }
  pintarTabs(false);
  if (fly.classList.contains('on') && flySec && flyBtn && !fly.contains(document.activeElement)) abrirFly(flySec, flyBtn, fly.classList.contains('origen'));
  if (hoja.classList.contains('on')) { const t = hoja.dataset.tipo || ''; if (t === 'menu') hoja.innerHTML = '<div class="pb-hoja-asa" aria-hidden="true"><i></i></div>' + htmlMenu(); else if (t.startsWith('sec:')) hoja.innerHTML = '<div class="pb-hoja-asa" aria-hidden="true"><i></i></div>' + htmlHojaSeccion(sec(t.slice(4))); }
}
let numT = 0;
const alCambiar = () => { if (numT) return; numT = requestAnimationFrame(() => { numT = 0; pintarNumeros(); }); };
const vigilar = (el) => { if (el) new MutationObserver(alCambiar).observe(el, { childList: true, characterData: true, subtree: true, attributes: true, attributeFilter: ['style', 'data-s', 'title'] }); };
SEC.forEach((s) => s.parts.forEach((p) => { if (p.cnt) vigilar(document.getElementById(p.cnt)); }));
vigilar(liveEl());

/* ============ índice para «Saltar a» (Ctrl+K o ⌘K, en buscar.js) ============ */
function indice() {
  const out = [];
  SEC.forEach((s, i) => {
    const ps = visibles(s); if (!ps.length) return;
    const off = s.id === 'agentes' && apagados();
    out.push({ tipo: 'Sección', titulo: s.n, sub: (off ? AVISO_AGENTES + ' · ' : '') + (ps.length > 1 ? ps.map((p) => p.n).join(' · ') : 'Una sola vista') + ' · tecla ' + (i + 1), nav: [s.id, ''], claves: s.n + ' ' + (s.corto || '') });
    if (ps.length > 1) ps.forEach((p) => out.push({ tipo: 'Parte', titulo: p.n, sub: `${s.n} / ${p.n} · ${p.dato(cuenta(p))}`, nav: [s.id, p.id], claves: p.n + ' ' + s.n }));
  });
  return out;
}

/* ============ arranque ============ */
window.PB_NAV = { SEC, ir, irSeccion, indice, actual: () => ({ ...cur }) };
{ const k = $('#pb-buscar kbd'); if (k) k.textContent = esMac ? '⌘K' : 'Ctrl K'; const b = $('#pb-buscar'); if (b) b.title = 'Saltar a una sección, parte o empresa (' + (esMac ? '⌘K' : 'Ctrl+K') + ')'; }
// ?tab= de algo que tu rol no tiene (p. ej. Gasto IA para un socio): al Resumen
{ const pg = document.body.dataset.page; if (pg && !document.getElementById('page-' + pg)) { const b = legado.querySelector('button[data-page="resumen"]'); if (b) b.click(); } }
sync(); pintarNumeros();
window.addEventListener('resize', () => { colocarRail(); marcarDock(); if (window.pbSeg && st && !st.hidden) window.pbSeg(st); if (!movil.matches) cerrarHoja(); else cerrarFly(); });
if (document.fonts && document.fonts.ready) document.fonts.ready.then(() => { colocarRail(); if (window.pbSeg && st && !st.hidden) window.pbSeg(st); });
// ?tab=pactos abre Empresa › Pactos (panel.js ya abre Gestoría con esa pestaña); el resto de ?tab= lo resuelve panel.js como siempre
})();
