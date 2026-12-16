/* PEBAI · Panel — Contenido › Web: lo publicado de las dos marcas como un esquema.
   Arriba, dos fichas (16/12/2026): PEBAI Systems (pebaisystems.es) y PEBAI Media (media.pebaisystems.es). Debajo, el esquema
   de la marca elegida: su web principal y, de ella, las ramas (en Systems: embudo, servicios, tarjetas, enlaces cortos y legal,
   y aparte las URLs antiguas; en Media: el recorrido de compra y lo demás). Datos en index.php?web=1 (ver _web_panel.php), leídos del servidor al momento.
   Todo texto que viene de los datos pasa por esc(). */
(() => {
'use strict';
const app = document.getElementById('pb-app');
const raiz = document.getElementById('pb-web');
if (!app || !raiz) return;
const BASE = app.dataset.base;
const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const N = (n) => new Intl.NumberFormat('es-ES').format(n || 0);
const ico = (p) => `<svg class="pb-i" viewBox="0 0 24 24">${p}</svg>`;
const I = {
  web: '<circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3a14 14 0 0 1 0 18M12 3a14 14 0 0 0 0 18"/>',
  embudo: '<path d="M3 4h18l-7 9v6l-4 2v-8z"/>',
  servicios: '<rect x="3" y="3" width="7" height="7" rx="2"/><rect x="14" y="3" width="7" height="7" rx="2"/><rect x="3" y="14" width="7" height="7" rx="2"/><rect x="14" y="14" width="7" height="7" rx="2"/>',
  qr: '<rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/><path d="M14 14h3v3h-3zM20 20h.01M17 20h.01M20 17h.01"/>',
  cortos: '<path d="M10 14a4 4 0 0 0 5.7 0l3-3a4 4 0 0 0-5.7-5.7l-1 1"/><path d="M14 10a4 4 0 0 0-5.7 0l-3 3a4 4 0 0 0 5.7 5.7l1-1"/>',
  legal: '<path d="M12 3 4 6v6c0 5 3.4 8 8 9 4.6-1 8-4 8-9V6z"/>',
  antiguas: '<path d="M4 12h12M12 6l6 6-6 6"/><path d="M4 5v14" opacity=".5"/>',
  abrir: '<path d="M14 4h6v6M20 4l-9 9M18 14v5a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V7a1 1 0 0 1 1-1h5"/>',
  copiar: '<rect x="8" y="8" width="12" height="12" rx="2"/><path d="M16 8V5a1 1 0 0 0-1-1H5a1 1 0 0 0-1 1v10a1 1 0 0 0 1 1h3"/>',
};
// Las ramas del esquema. Una página nueva que no encaje en ninguna cae en «Servicios y contenido».
const EMBUDO = ['/consultoria-gratuita/', '/diagnostico/', '/formulario-completado/', '/reservar/', '/confirmacion-de-llamada/'];
const PASOS = ['Vídeo', 'Formulario', 'Gracias', 'Elegir día', 'Llamada confirmada'];
const LEGAL = ['/aviso-legal/', '/privacidad/', '/politica-de-cookies/', '/baja/'];
const RAMAS = [
  { id: 'embudo', n: 'Embudo', d: 'De la consultoría gratuita a la llamada', c: '#B7FF3C' },
  { id: 'servicios', n: 'Servicios y contenido', d: 'Lo que leen Google y las IAs', c: '#3FD5FF' },
  { id: 'qr', n: 'Tarjetas y reseñas', d: 'Para la calle y los clientes', c: '#FFB547' },
  { id: 'cortos', n: 'Enlaces cortos', d: 'Bio de redes y mensajes', c: '#9C93FF' },
  { id: 'legal', n: 'Legal y bajas', d: 'Obligatorias, ocultas a Google', c: '#8C8FA3' },
];
// PEBAI Media: el recorrido de compra, en orden. Una página nueva cae en «Otras páginas».
const MEDIA_FLUJO = ['/', '/precios.html', '/alta.html', '/bienvenida.html'];
const MEDIA_PASOS = ['Portada', 'Precios', 'Tu plaza', 'Plaza reservada'];
const MARCAS = {
  systems: { n: 'PEBAI Systems', dom: 'pebaisystems.es', que: 'Sistemas con IA a medida', c: '#6A5CFF' },
  media: { n: 'PEBAI Media', dom: 'media.pebaisystems.es', que: 'Packs de contenido para redes', c: '#B7FF3C' },
};
let marcaGuardada = ''; try { marcaGuardada = sessionStorage.getItem('pb-web-marca') || ''; } catch (e) { /* nada */ }
const S = { cargado: false, datos: null, filtro: '', marca: MARCAS[marcaGuardada] ? marcaGuardada : 'systems' };

const dominio = () => (S.marca === 'media' ? S.datos.media.dominio : S.datos.dominio);
const url = (r) => (r.startsWith('http') ? r : dominio() + r);
const corta = (u) => { const [p, q] = String(u).split('?'); const src = q && new URLSearchParams(q).get('utm_source'); return { p, src }; };
const estado = (p) => p.oculta ? ['gris', 'Oculta a Google'] : p.sitemap || S.marca === 'media' ? ['verde', 'En Google'] : ['ambar', 'Fuera del sitemap'];
// Nombre corto: el título hasta los dos puntos o la barra, sin «PEBAI Systems»
const corto = (t) => String(t || '').split(/\s[|·]\s|:\s/u).filter((x) => !/^PEBAI (Systems|Media)$/u.test(x.trim()))[0]?.replace(/PEBAI (Systems|Media)/u, '').trim() || '';
const OJO = '<path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/>';

function acciones(r) {
  return `<span class="wb-acc"><a href="${esc(url(r))}" target="_blank" rel="noopener" title="Abrir en otra pestaña">${ico(I.abrir)}</a><button type="button" data-copiar="${esc(url(r))}" title="Copiar el enlace">${ico(I.copiar)}</button></span>`;
}
function tarjetaPagina(p, extra) {
  const [cls, txt] = estado(p);
  const pista = `${txt} · subida el ${p.modificado.slice(8, 10)}/${p.modificado.slice(5, 7)}${p.titulo ? ' · ' + p.titulo : ''}`;
  return `<div class="wb-pag${extra && extra.hija ? ' hija' : ''}" data-q="${esc((p.ruta + ' ' + p.titulo).toLowerCase())}" title="${esc(pista)}">
    ${extra && extra.paso ? `<span class="wb-paso">${extra.paso}</span>` : ''}
    <div class="wb-pag-t"><i class="wb-dot ${cls}"></i><b>${esc(extra && extra.nombre || corto(p.titulo) || p.ruta)}</b>
      ${p.visitas == null ? '' : `<span class="wb-vis" title="Visitas en 30 días">${ico(OJO)}${N(p.visitas)}</span>`}${acciones(p.ruta)}</div>
    <code>${esc(p.ruta)}</code>
  </div>`;
}
function tarjetaCorto(c) {
  const { p, src } = corta(c.a);
  // adónde lleva, en una palabra (la dirección completa sale al pasar el ratón)
  const DESTINOS = { '/consultoria-gratuita/': 'Consultoría', '/resena/': 'Reseñas', '/posicionamiento-en-ia/': 'GEO', '/agentes-ia/': 'Agentes IA', '/ia-para-empresas/': 'IA empresas', '/': 'Portada' };
  const destino = c.a.startsWith('https://wa.me') ? 'WhatsApp' : DESTINOS[p] || p;
  return `<div class="wb-corto" data-q="${esc((c.de + ' ' + c.a).toLowerCase())}">
    <code>${esc(c.de)}</code><span class="wb-a" title="${esc(c.a)}">→ ${esc(destino)}</span>${src ? `<em>${esc(src)}</em>` : ''}${acciones(c.de)}
  </div>`;
}
function tarjetaQr(q) {
  return `<div class="wb-pag corto" data-q="${esc((q.slug + ' ' + q.titulo).toLowerCase())}">
    <div class="wb-pag-t"><b><i class="wb-qrdot" style="background:${esc(q.color)}"></i>${esc(q.titulo)}</b>${acciones('/q/' + q.slug)}</div>
    <div class="wb-flecha"><code>/q/${esc(q.slug)}</code> → <span>${esc(q.destino.startsWith('https://wa.me') ? 'WhatsApp' : q.destino)}</span></div>
    <div class="wb-pag-m"><span>${N(q.escaneos)} escaneos</span></div>
  </div>`;
}

function arbolSystems() {
  const D = S.datos, por = Object.fromEntries(D.paginas.map((p) => [p.ruta, p]));
  const home = por['/'];
  const usadas = new Set(['/', ...EMBUDO, ...LEGAL]);
  const enRama = { embudo: [], servicios: [], qr: [], cortos: [], legal: [] };
  EMBUDO.forEach((r, i) => { if (por[r]) enRama.embudo.push(tarjetaPagina(por[r], { paso: i + 1, nombre: PASOS[i] })); });
  D.paginas.filter((p) => p.ruta.startsWith('/t/') || p.ruta === '/resena/').forEach((p) => { usadas.add(p.ruta); enRama.qr.push(tarjetaPagina(p)); });
  // servicios: cada página con sus hijas debajo (/agentes-ia/ → /agentes-ia/whatsapp/)
  // Páginas que Google puede ver pero que no están en el sitemap: suelen ser versiones viejas que siguen subidas
  const resto = D.paginas.filter((p) => !usadas.has(p.ruta));
  resto.filter((p) => !resto.some((o) => o !== p && p.ruta.startsWith(o.ruta))).forEach((p) => {
    enRama.servicios.push(tarjetaPagina(p));
    resto.filter((h) => h !== p && h.ruta.startsWith(p.ruta)).forEach((h) => enRama.servicios.push(tarjetaPagina(h, { hija: true })));
  });
  const cortos = D.cortos.filter((c) => !c.antiguas && !c.permanente);
  cortos.forEach((c) => enRama.cortos.push(tarjetaCorto(c)));
  LEGAL.forEach((r) => { if (por[r]) enRama.legal.push(tarjetaPagina(por[r])); });
  // URLs viejas (301): las de la lista «(a|b|c)» y las sueltas como /nueva o /sesion-estrategica
  const antiguas = D.cortos.filter((c) => c.antiguas || c.permanente).map((c) => (c.antiguas ? c : { ...c, antiguas: [c.de + '/'] }));
  const nAnt = antiguas.reduce((t, c) => t + c.antiguas.length, 0);
  const total = { paginas: D.paginas.length, cortos: cortos.length, qrs: D.qrs.length };

  return `
    <div class="wb-arbol">
      <svg class="wb-lineas" aria-hidden="true"></svg>
      <div class="wb-raiz">
        ${home ? `<div class="wb-home" data-q="${esc(('/ ' + home.titulo).toLowerCase())}">
          <span class="wb-home-i">${ico(I.web)}</span>
          <div><small>Web de PEBAI Systems</small><b>pebaisystems.es</b>
          <div class="wb-pag-m"><span class="wb-est ${estado(home)[0]}"><i></i>${estado(home)[1]}</span><span class="wb-vis">${ico(OJO)}${N(home.visitas)}</span></div></div>
          ${acciones('/')}
        </div>` : ''}
      </div>
      <div class="wb-ramas">
        ${RAMAS.map((r) => `<section class="wb-rama${r.id === 'embudo' ? ' flujo' : ''}" style="--c:${r.c}" data-rama="${r.id}">
          <header><span class="wb-rama-i">${ico(I[r.id])}</span><b>${r.n}</b><em>${enRama[r.id].length}</em></header>
          <div class="wb-hojas">${enRama[r.id].join('') || '<p class="wb-vacio">Nada todavía</p>'}</div>
        </section>`).join('')}
      </div>
    </div>
    ${antiguas.length ? `<details class="wb-antiguas"><summary>${ico(I.antiguas)}<b>URLs antiguas</b><em class="wb-n">${nAnt}</em><span>llevan a la página buena</span></summary>
      <div class="wb-ant-g">${antiguas.map((c) => `<div><p>→ <code>${esc(c.a)}</code> <em>${c.antiguas.length}</em></p><ul>${c.antiguas.map((a) => `<li data-q="${esc(a)}"><code>${esc(a)}</code></li>`).join('')}</ul></div>`).join('')}</div>
    </details>` : ''}`;
}

// PEBAI Media: su portada arriba y dos ramas (recorrido de compra y otras páginas)
function arbolMedia() {
  const M = S.datos.media || { paginas: [] }, por = Object.fromEntries(M.paginas.map((p) => [p.ruta, p]));
  const home = por['/'];
  const flujo = MEDIA_FLUJO.map((r, i) => (por[r] ? tarjetaPagina(por[r], { paso: i + 1, nombre: MEDIA_PASOS[i] }) : '')).filter(Boolean);
  const otras = M.paginas.filter((p) => !MEDIA_FLUJO.includes(p.ruta)).map((p) => tarjetaPagina(p));
  const ramas = [
    { id: 'embudo', n: 'Recorrido de compra', c: '#B7FF3C', hojas: flujo, flujo: true },
    { id: 'servicios', n: 'Otras páginas', c: '#3FD5FF', hojas: otras },
  ];
  if (!M.paginas.length) return '<p class="wb-vacio">Aún no se ve ninguna página de PEBAI Media en el servidor (carpeta media de public_html).</p>';
  return `
    <div class="wb-arbol">
      <svg class="wb-lineas" aria-hidden="true"></svg>
      <div class="wb-raiz">
        ${home ? `<div class="wb-home media" data-q="${esc(('/ ' + home.titulo).toLowerCase())}">
          <span class="wb-home-i">${ico(I.web)}</span>
          <div><small>Web de PEBAI Media</small><b>media.pebaisystems.es</b>
          <div class="wb-pag-m"><span class="wb-est ${estado(home)[0]}"><i></i>${estado(home)[1]}</span></div></div>
          ${acciones('/')}
        </div>` : ''}
      </div>
      <div class="wb-ramas dos">
        ${ramas.map((r) => `<section class="wb-rama${r.flujo ? ' flujo' : ''}" style="--c:${r.c}" data-rama="${r.id}">
          <header><span class="wb-rama-i">${ico(I[r.id])}</span><b>${r.n}</b><em>${r.hojas.length}</em></header>
          <div class="wb-hojas">${r.hojas.join('') || '<p class="wb-vacio">Nada todavía</p>'}</div>
        </section>`).join('')}
      </div>
    </div>`;
}

// Las dos fichas de arriba: una por marca, con sus cifras. La elegida se queda marcada.
function fichas() {
  const D = S.datos, M = D.media || { paginas: [] }, ped = M.pedidos;
  const vis = D.paginas.reduce((t, p) => t + (p.visitas || 0), 0), enG = D.paginas.filter((p) => !p.oculta && p.sitemap).length;
  const datos = {
    systems: [[N(D.paginas.length), 'páginas'], [N(enG), 'en Google'], [N(vis), 'visitas en 30 días']],
    media: [[N(M.paginas.length), 'páginas'], ped ? [N(ped.mes), ped.mes === 1 ? 'pedido este mes' : 'pedidos este mes'] : ['—', 'pedidos'], ped ? [N(ped.pagados), ped.pagados === 1 ? 'pagado' : 'pagados'] : ['—', 'pagados']],
  };
  return `<div class="wb-marcas" role="tablist" aria-label="Marca">${Object.entries(MARCAS).map(([k, m]) => `
    <button type="button" class="wb-marca${S.marca === k ? ' on' : ''}" role="tab" aria-selected="${S.marca === k}" data-marca="${k}" style="--c:${m.c}">
      <span class="wb-marca-t"><span class="wb-marca-i">${ico(I.web)}</span><span><b>${m.n}</b><small>${m.dom}</small></span></span>
      <span class="wb-marca-q">${m.que}</span>
      <span class="wb-marca-n">${datos[k].map(([v, t]) => `<span><b>${v}</b>${t}</span>`).join('')}</span>
    </button>`).join('')}</div>`;
}

function pintar() {
  raiz.innerHTML = `
    ${fichas()}
    <div class="wb-cab">
      <div class="wb-ley"><span><i class="wb-dot verde"></i>En Google</span><span><i class="wb-dot gris"></i>Oculta a Google</span></div>
      <label class="wb-busca">${ico('<circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/>')}<input type="search" placeholder="Buscar una URL o una página de ${esc(MARCAS[S.marca].n)}" value="${esc(S.filtro)}"></label>
    </div>
    <div class="wb-cuerpo">${S.marca === 'media' ? arbolMedia() : arbolSystems()}</div>`;
  raiz.querySelector('.wb-busca input').addEventListener('input', (e) => { S.filtro = e.target.value; filtrar(); });
  filtrar();
  requestAnimationFrame(lineas); setTimeout(lineas, 650);   // otra vez cuando las ramas terminan de entrar
}

function filtrar() {
  const q = S.filtro.trim().toLowerCase();
  raiz.classList.toggle('filtrando', !!q);
  raiz.querySelectorAll('[data-q]').forEach((el) => el.classList.toggle('wb-ok', !!q && el.dataset.q.includes(q)));
  if (q) raiz.querySelectorAll('.wb-antiguas').forEach((d) => { if (d.querySelector('.wb-ok')) d.open = true; });
}

// Líneas del esquema: de la web principal a la cabecera de cada rama (se recalculan al cambiar el tamaño)
function lineas() {
  const svg = raiz.querySelector('.wb-lineas'), arbol = raiz.querySelector('.wb-arbol'), home = raiz.querySelector('.wb-home');
  if (!svg || !home) return;
  const R = arbol.getBoundingClientRect(), h = home.getBoundingClientRect();
  svg.setAttribute('width', R.width); svg.setAttribute('height', R.height); svg.setAttribute('viewBox', `0 0 ${R.width} ${R.height}`);
  const x0 = h.left + h.width / 2 - R.left, y0 = h.bottom - R.top;
  svg.innerHTML = [...raiz.querySelectorAll('.wb-rama')].map((r, i) => {
    const b = r.querySelector('header').getBoundingClientRect(), x1 = b.left + b.width / 2 - R.left, y1 = b.top - R.top;
    if (y1 - y0 > 260) return '';   // ramas de la fila de abajo (pantallas estrechas): sin línea
    const ym = y0 + (y1 - y0) / 2, c = getComputedStyle(r).getPropertyValue('--c');
    return `<path d="M${x0} ${y0} C${x0} ${ym} ${x1} ${ym} ${x1} ${y1}" stroke="${c}" style="animation-delay:${i * 80}ms"/>`;
  }).join('');
}
let rLineas = 0;
window.addEventListener('resize', () => { if (rLineas || !S.cargado || document.body.dataset.page !== 'web') return; rLineas = requestAnimationFrame(() => { rLineas = 0; lineas(); }); });

raiz.addEventListener('click', async (e) => {
  const m = e.target.closest('[data-marca]');
  if (m && S.datos) {
    if (m.dataset.marca === S.marca) return;
    S.marca = m.dataset.marca; S.filtro = '';
    try { sessionStorage.setItem('pb-web-marca', S.marca); } catch (er) { /* nada */ }
    pintar(); return;
  }
  const b = e.target.closest('[data-copiar]'); if (!b) return;
  try { await navigator.clipboard.writeText(b.dataset.copiar); b.classList.add('ok'); setTimeout(() => b.classList.remove('ok'), 1200); } catch (err) { /* sin portapapeles */ }
});

async function cargar() {
  if (!S.cargado) raiz.innerHTML = '<div class="wb-cargando"><i></i><i></i><i></i></div>';
  try {
    const r = await fetch(BASE + '?web=1', { credentials: 'same-origin', headers: { Accept: 'application/json' } });
    if (r.status === 401) { pbCaduca(); return; }
    const j = await r.json();
    if (!j.ok) throw new Error('sin datos');
    S.datos = j; S.cargado = true; pintar();
  } catch (e) {
    raiz.innerHTML = '<p class="wb-vacio">No se ha podido leer la web ahora. Prueba otra vez en un momento.</p>';
  }
}
const abre = (p) => { if (p === 'web') cargar(); };
document.addEventListener('pb:page', (e) => abre(e.detail));
if (document.body.dataset.page === 'web' || window.PB_TAB === 'web') abre('web');
})();
