/* PEBAI · Panel — Contenido › Contenido diciembre (26/11/2026). Calendario de publicación de redes que pidió Daniel.
   Historias fijas (Dani lunes, miércoles y viernes; Adrián martes, jueves y domingo; sábado libre). Vídeos y carruseles
   se arrastran entre días y el banco de ideas: con el ratón al moverlo, con el dedo manteniendo pulsado un momento.
   Datos en index.php?plan=1 (ver _plan_panel.php). Todo texto de los datos pasa por esc(). */
(() => {
'use strict';
const app = document.getElementById('pb-app');
const raiz = document.getElementById('pb-plan');
if (!app || !raiz) return;
const BASE = app.dataset.base;
const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const N = (n) => new Intl.NumberFormat('es-ES').format(n || 0);
const MES = ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];
const DIA = ['Lun', 'Mar', 'Mié', 'Jue', 'Vie', 'Sáb', 'Dom'];
const P = { daniel: { n: 'Dani', l: 'Trucos de IA' }, adrian: { n: 'Adrián', l: 'Empresas' } };
const T = { video: 'Vídeo', carrusel: 'Carrusel' };
const toast = (msg, err) => { const t = document.getElementById('pb-toast'); if (!t) return; t.querySelector('span').textContent = msg; t.classList.toggle('err', !!err); t.classList.add('on'); clearTimeout(toast.h); toast.h = setTimeout(() => t.classList.remove('on'), 3200); };

let D = null, csrf = '';
const ISO = (d) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
const masDias = (iso, n) => { const d = new Date(iso + 'T12:00:00'); d.setDate(d.getDate() + n); return ISO(d); };
const corta = (iso) => { const [, m, d] = iso.split('-'); return `${+d} ${MES[+m - 1]}`; };

async function cargar() {
  const r = await fetch(BASE + '?plan=1', { credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' } });
  if (r.status === 401) { if (window.pbCaduca) pbCaduca(); return; }
  const j = await r.json(); if (!j.ok) throw new Error(j.error || 'Sin datos');
  csrf = j.csrf || csrf; D = j;
}
async function enviar(datos) {
  const r = await fetch(BASE, { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json' }, body: new URLSearchParams({ action: 'plan', csrf: csrf || app.dataset.csrf, ...datos }) });
  if (r.status === 401) { if (window.pbCaduca) pbCaduca(); throw new Error('Sesión caducada'); }
  const j = await r.json().catch(() => ({ ok: false, error: 'Respuesta inesperada del servidor.' }));
  if (!j.ok) throw new Error(j.error || 'No se ha podido guardar.');
  D = { ...j, csrf }; return j;
}
async function guardar(datos, msg) {
  try { await enviar(datos); pintar(); if (msg) toast(msg); }
  catch (e) { toast(e.message, true); await cargar().catch(() => {}); pintar(); }
}

/* ============ cálculos ============ */
const semanas = () => Array.from({ length: D.semanas }, (_, s) => { const lunes = masDias(D.desde, s * 7); return { s, lunes, dias: Array.from({ length: 7 }, (_, d) => masDias(lunes, d)) }; });
const quienHistoria = (diaSemana) => Object.keys(D.historias).find((k) => D.historias[k].includes(diaSemana)) || '';
const delDia = (iso) => D.piezas.filter((p) => p.fecha === iso).sort((a, b) => (a.tipo === b.tipo ? a.orden - b.orden : a.tipo === 'video' ? -1 : 1));
function cuentaSemana(sem, autor) {
  let tot = 0, hechas = 0;
  sem.dias.forEach((iso, i) => {
    const qh = quienHistoria(i);
    if (qh && (!autor || qh === autor)) { tot++; if (D.hechas[iso]) hechas++; }
    delDia(iso).forEach((p) => { if (!autor || p.autor === autor) { tot++; if (p.hecho) hechas++; } });
  });
  return { tot, hechas };
}
const semanaHoy = () => { const ss = semanas(); return ss.find((s) => s.dias.includes(D.hoy)) || (D.hoy < D.desde ? ss[0] : ss[ss.length - 1]); };
function avisos(p) {
  const a = [];
  if (!p.fecha) return a;
  if (p.palabra && !p.regalo && p.fecha <= masDias(D.hoy, 1) && !p.hecho) a.push(['rojo', 'Falta el regalo']);
  if (p.fecha < D.hoy && !p.hecho) a.push(['ambar', 'Atrasado']);
  return a;
}

/* ============ piezas ============ */
const anillo = (v, tot, c) => {
  const r = 46, L = 2 * Math.PI * r, f = tot ? v / tot : 0;
  return `<svg class="pl-ring" viewBox="0 0 120 120" role="img" aria-label="${v} de ${tot}"><circle cx="60" cy="60" r="${r}" class="pl-ring-f"/><circle cx="60" cy="60" r="${r}" class="pl-ring-v" style="stroke:${c};stroke-dasharray:${(L * f).toFixed(1)} ${L.toFixed(1)}"/><text x="60" y="58" class="g1">${v}</text><text x="60" y="78" class="g2">de ${tot}</text></svg>`;
};
const ICO_V = '<svg viewBox="0 0 24 24"><rect x="3" y="5" width="14" height="14" rx="3"/><path d="m17 10 4-2.5v9L17 14"/></svg>';
const ICO_C = '<svg viewBox="0 0 24 24"><rect x="6" y="4" width="12" height="16" rx="2.5"/><path d="M3 7v10M21 7v10"/></svg>';
const ICO_H = '<svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="9" stroke-dasharray="4 2.2"/><circle cx="12" cy="12" r="4"/></svg>';
const CHECK = '<svg viewBox="0 0 24 24"><path d="m5 12.5 4.5 4.5L19 7.5"/></svg>';

function pieza(p) {
  const av = avisos(p);
  return `<div class="pl-p ${p.autor} ${p.hecho ? 'hecho' : ''}" data-id="${p.id}" tabindex="0" role="button" aria-label="${esc(T[p.tipo] + ' de ' + P[p.autor].n + ': ' + p.titulo)}">
    <button type="button" class="pl-chk" data-hecho="${p.id}" aria-label="${p.hecho ? 'Marcar sin hacer' : 'Marcar hecho'}">${CHECK}</button>
    <div class="pl-p-t"><small>${p.tipo === 'video' ? ICO_V : ICO_C}${T[p.tipo]}${p.codigo ? ` · ${esc(p.codigo)}` : ''}<span class="pl-quien"> · ${P[p.autor].n}</span></small><b>${esc(p.titulo)}</b>
    ${p.palabra || av.length ? `<span class="pl-tags">${p.palabra ? `<em class="pl-pal ${p.regalo ? 'ok' : ''}" title="${p.regalo ? 'Regalo listo' : 'Regalo sin preparar'}">${esc(p.palabra)}${p.regalo ? ' ✓' : ''}</em>` : ''}${av.map(([c, t]) => `<em class="pl-av ${c}">${t}</em>`).join('')}</span>` : ''}</div></div>`;
}
function historia(iso, i) {
  const q = quienHistoria(i);
  if (!q) return '<div class="pl-libre">Libre</div>';
  const h = !!D.hechas[iso];
  return `<button type="button" class="pl-h ${q} ${h ? 'hecho' : ''}" data-historia="${iso}" aria-label="Historia de ${P[q].n}${h ? ', hecha' : ''}"><span class="pl-chk">${CHECK}</span><span class="pl-h-t"><small>Historia</small>${P[q].n}</span></button>`;
}

/* ============ pintar ============ */
function cabecera() {
  const sem = semanaHoy(), t = cuentaSemana(sem), d = cuentaSemana(sem, 'daniel'), a = cuentaSemana(sem, 'adrian');
  const barra = (c, k) => `<div class="pl-bar ${k}"><span><b>${P[k].n}</b> · ${P[k].l}</span><div><i style="width:${c.tot ? c.hechas / c.tot * 100 : 0}%"></i></div><em>${c.hechas}/${c.tot}</em></div>`;
  return `<header class="pbx-cab"><div><h2 class="pbx-h1">Contenido <i>diciembre</i></h2><p class="pbx-sub">Cada semana: <b>4 vídeos</b>, <b>2 carruseles</b> y <b>6 historias</b> (el sábado, libre). Las historias son fijas; los vídeos y carruseles se arrastran.</p></div></header>
  <section class="pbx-c pbx-heroe pl-heroe">
    <div class="pl-hz">${anillo(t.hechas, t.tot, 'var(--lime)')}<div><span class="pbx-tag">Esta semana</span><p>${corta(sem.lunes)} – ${corta(sem.dias[6])}</p></div></div>
    <div class="pl-hd">${barra(d, 'daniel')}${barra(a, 'adrian')}
      <div class="pl-rep"><span class="daniel"><i></i>Dani: 2 vídeos, 1 carrusel y 3 historias (lun, mié y vie)</span><span class="adrian"><i></i>Adrián: 2 vídeos, 1 carrusel y 3 historias (mar, jue y dom)</span></div></div>
  </section>`;
}
function descanso() {
  const l = masDias(D.desde, D.semanas * 7);
  return `<div class="pl-descanso"><b>${corta(l)} – ${corta(masDias(l, 6))}</b> · Semana de descanso: grabar los vídeos de enero.</div>`;
}

function semanaHtml(sem) {
  const c = cuentaSemana(sem), cif = D.cifras[sem.lunes] || {};
  const esta = sem.dias.includes(D.hoy);
  const campo = (k, n) => `<label><span>${n}</span><input inputmode="numeric" data-cifra="${k}" data-lunes="${sem.lunes}" value="${cif[k] == null ? '' : N(cif[k])}" placeholder="—"></label>`;
  return `<section class="pbx-c pl-sem ${esta ? 'actual' : ''}">
    <div class="pbx-ch"><h3>Semana ${sem.s + 1} <span class="pbx-muted">· ${corta(sem.lunes)} – ${corta(sem.dias[6])}</span>${esta ? '<em class="pl-hoy">Ahora</em>' : ''}</h3>
      <span class="pl-prog"><i style="width:${c.tot ? c.hechas / c.tot * 100 : 0}%"></i></span><small>${c.hechas} de ${c.tot} hechas</small></div>
    <div class="pl-grid">${sem.dias.map((iso, i) => `<div class="pl-dia ${iso === D.hoy ? 'hoy' : ''} ${iso < D.hoy ? 'pasado' : ''} ${i === 5 ? 'sab' : ''}" data-dia="${iso}">
      <div class="pl-dia-c"><span>${DIA[i]}</span><b>${+iso.slice(8)}</b>${iso.slice(5, 7) !== '12' ? `<small>${MES[+iso.slice(5, 7) - 1]}</small>` : ''}</div>
      <div class="pl-dia-b">${delDia(iso).length && !quienHistoria(i) ? '' : historia(iso, i)}${delDia(iso).map(pieza).join('')}</div></div>`).join('')}</div>
    <div class="pl-cif"><span class="pl-cif-t">Cifras del viernes</span>${campo('vistas', 'Vistas')}${campo('comentarios', 'Comentarios con palabra')}${campo('emails', 'Emails')}${campo('consultorias', 'Consultorías')}</div>
  </section>`;
}
function banco() {
  const col = (k) => {
    const ps = D.piezas.filter((p) => !p.fecha && p.autor === k);
    return `<div class="pl-bc ${k}" data-banco="${k}"><div class="pl-bc-h"><b>${P[k].n}</b><span>${P[k].l} · ${ps.length} ${ps.length === 1 ? 'idea' : 'ideas'}</span><button type="button" class="pbx-btn ghost sm" data-nueva="${k}">+ Idea</button></div>
      <div class="pl-bc-l">${ps.length ? ps.map(pieza).join('') : '<p class="pl-vacio">Sin ideas pendientes. Arrastra aquí lo que quieras quitar del calendario.</p>'}</div></div>`;
  };
  return `<section class="pbx-c pl-banco"><div class="pbx-ch"><h3>Banco de ideas</h3><small>Del plan de contenido de Adrián. Arrástralas a un día.</small></div><div class="pl-bc-g">${col('daniel')}${col('adrian')}</div></section>`;
}
function pintar() {
  if (!D || document.body.dataset.page !== 'plan') return;
  const y = window.scrollY;
  raiz.innerHTML = cabecera() + semanas().map(semanaHtml).join('') + descanso() + banco();
  window.scrollTo(0, y);
}

/* ============ editor ============ */
function editor(p, nuevo) {
  cerrarEditor();
  const m = document.createElement('div');
  m.className = 'pl-modal-fondo'; m.id = 'pl-modal';
  const tipoSel = nuevo ? `<label><span>Tipo</span><select name="tipo"><option value="video">Vídeo</option><option value="carrusel">Carrusel</option></select></label>` : '';
  m.innerHTML = `<form class="pl-modal ${p.autor}" role="dialog" aria-modal="true" aria-label="${nuevo ? 'Nueva idea' : 'Editar pieza'}">
    <header><small>${nuevo ? 'Nueva idea' : T[p.tipo]} · ${P[p.autor].n} · ${P[p.autor].l}</small><button type="button" class="pl-x" data-cerrar aria-label="Cerrar">×</button></header>
    ${tipoSel}<label><span>Título</span><input name="titulo" maxlength="140" required value="${esc(p.titulo || '')}"></label>
    <label><span>Palabra clave («Comenta…»)</span><input name="palabra" maxlength="24" value="${esc(p.palabra || '')}" placeholder="Por ejemplo, FACTURAS"></label>
    <label class="pl-sw"><input type="checkbox" name="regalo" ${p.regalo ? 'checked' : ''}><span>El regalo (guía o PDF) está listo</span></label>
    ${nuevo ? '' : `<label class="pl-sw"><input type="checkbox" name="hecho" ${p.hecho ? 'checked' : ''}><span>Publicado</span></label>
    <p class="pl-dato">${p.fecha ? 'En el calendario: ' + corta(p.fecha) : 'En el banco de ideas'}${p.cambio_por ? ` · último cambio de ${esc((window.PB_USUARIOS || {})[p.cambio_por] || p.cambio_por)}` : ''}</p>`}
    <footer>${nuevo ? '' : `<button type="button" class="pbx-btn ghost sm pl-borrar" data-borrar>Borrar</button>${p.fecha ? '<button type="button" class="pbx-btn ghost sm" data-al-banco>Al banco</button>' : ''}`}<button type="submit" class="pbx-btn sm">${nuevo ? 'Añadir' : 'Guardar'}</button></footer></form>`;
  document.body.appendChild(m);
  const f = m.querySelector('form');
  setTimeout(() => f.querySelector('[name=titulo]').focus(), 30);
  m.addEventListener('click', async (e) => {
    if (e.target === m || e.target.closest('[data-cerrar]')) return cerrarEditor();
    if (e.target.closest('[data-borrar]')) { if (!confirm('¿Borrar esta pieza del plan?')) return; cerrarEditor(); return guardar({ op: 'borrar', id: p.id }, 'Borrada.'); }
    if (e.target.closest('[data-al-banco]')) { cerrarEditor(); return guardar({ op: 'mover', id: p.id, fecha: '' }, 'Devuelta al banco de ideas.'); }
  });
  f.addEventListener('submit', (e) => {
    e.preventDefault();
    const fd = new FormData(f), datos = { op: nuevo ? 'crear' : 'guardar', id: p.id || 0, autor: p.autor, titulo: fd.get('titulo'), palabra: fd.get('palabra'), regalo: fd.get('regalo') ? 1 : '', hecho: fd.get('hecho') ? 1 : '' };
    if (nuevo) datos.tipo = fd.get('tipo');
    cerrarEditor(); guardar(datos, nuevo ? 'Idea añadida al banco.' : 'Guardado.');
  });
}
const cerrarEditor = () => { const m = document.getElementById('pl-modal'); if (m) m.remove(); };
document.addEventListener('keydown', (e) => { if (e.key === 'Escape') cerrarEditor(); });

/* ============ clics ============ */
raiz.addEventListener('click', (e) => {
  if (arr.acabaDeSoltar) return;
  const ch = e.target.closest('[data-hecho]');
  if (ch) { const p = D.piezas.find((x) => x.id === +ch.dataset.hecho); if (!p) return; p.hecho = p.hecho ? 0 : 1; pintar(); return guardar({ op: 'hecho', id: p.id, hecho: p.hecho ? 1 : '' }); }
  const h = e.target.closest('[data-historia]');
  if (h) { const f = h.dataset.historia, ya = !!D.hechas[f]; if (ya) delete D.hechas[f]; else D.hechas[f] = 1; pintar(); return guardar({ op: 'historia', fecha: f, hecho: ya ? '' : 1 }); }
  const nv = e.target.closest('[data-nueva]');
  if (nv) return editor({ autor: nv.dataset.nueva, titulo: '', palabra: '', regalo: 0 }, true);
  const pz = e.target.closest('.pl-p');
  if (pz) { const p = D.piezas.find((x) => x.id === +pz.dataset.id); if (p) editor(p, false); }
});
raiz.addEventListener('keydown', (e) => { if ((e.key === 'Enter' || e.key === ' ') && e.target.matches('.pl-p')) { e.preventDefault(); e.target.click(); } });
raiz.addEventListener('change', (e) => {
  const i = e.target.closest('[data-cifra]'); if (!i) return;
  guardar({ op: 'cifra', lunes: i.dataset.lunes, k: i.dataset.cifra, v: i.value.replace(/\D/g, '') }, 'Cifra guardada.');
});

/* ============ arrastrar ============ */
// Ratón: se arrastra al moverlo 5 px. Dedo: manteniendo pulsado 300 ms (así se puede seguir haciendo scroll).
const arr = { p: null, el: null, fantasma: null, x0: 0, y0: 0, dx: 0, dy: 0, activo: false, t: 0, destino: null, acabaDeSoltar: false, raf: 0, vy: 0 };
function empieza() {
  arr.activo = true;
  const r = arr.el.getBoundingClientRect();
  const g = arr.el.cloneNode(true);
  g.classList.add('pl-fantasma'); g.style.width = r.width + 'px';
  document.body.appendChild(g); arr.fantasma = g;
  arr.dx = arr.x0 - r.left; arr.dy = arr.y0 - r.top;
  arr.el.classList.add('pl-origen'); document.body.classList.add('pl-arrastrando');
  if (navigator.vibrate && arr.tipo === 'touch') navigator.vibrate(12);
  mueve(arr.x0, arr.y0);
  const auto = () => { if (!arr.activo) return; if (arr.vy) window.scrollBy(0, arr.vy); arr.raf = requestAnimationFrame(auto); };
  arr.raf = requestAnimationFrame(auto);
}
function mueve(x, y) {
  arr.fantasma.style.transform = `translate(${x - arr.dx}px,${y - arr.dy}px) rotate(-1.5deg)`;
  arr.vy = y < 70 ? -14 : y > innerHeight - 70 ? 14 : 0;
  arr.fantasma.style.visibility = 'hidden';
  const bajo = document.elementFromPoint(x, y);
  arr.fantasma.style.visibility = '';
  const z = bajo && bajo.closest('[data-dia],[data-banco]');
  if (z !== arr.destino) { if (arr.destino) arr.destino.classList.remove('pl-sobre'); arr.destino = z; if (z) z.classList.add('pl-sobre'); }
}
function acaba(soltar) {
  clearTimeout(arr.t);
  if (arr.activo) {
    cancelAnimationFrame(arr.raf);
    if (arr.fantasma) arr.fantasma.remove();
    if (arr.el) arr.el.classList.remove('pl-origen');
    document.body.classList.remove('pl-arrastrando');
    const z = arr.destino; if (z) z.classList.remove('pl-sobre');
    arr.acabaDeSoltar = true; setTimeout(() => { arr.acabaDeSoltar = false; }, 50);
    if (soltar && z) {
      const p = D.piezas.find((x) => x.id === +arr.el.dataset.id);
      const fecha = z.dataset.dia || '';
      if (p && (p.fecha || '') !== fecha) {
        p.fecha = fecha || null; pintar();
        guardar({ op: 'mover', id: p.id, fecha }, fecha ? 'Movido al ' + corta(fecha) + '.' : 'Devuelto al banco de ideas.');
      }
    }
  }
  Object.assign(arr, { p: null, el: null, fantasma: null, activo: false, destino: null, vy: 0 });
}
raiz.addEventListener('pointerdown', (e) => {
  if (e.button > 0 || e.target.closest('.pl-chk,input,button:not(.pl-p)')) return;
  const el = e.target.closest('.pl-p'); if (!el) return;
  Object.assign(arr, { p: e.pointerId, el, x0: e.clientX, y0: e.clientY, tipo: e.pointerType, activo: false });
  if (e.pointerType === 'touch') arr.t = setTimeout(() => { if (arr.el) empieza(); }, 300);
});
window.addEventListener('pointermove', (e) => {
  if (!arr.el || e.pointerId !== arr.p) return;
  if (!arr.activo) {
    const lejos = Math.hypot(e.clientX - arr.x0, e.clientY - arr.y0) > (arr.tipo === 'touch' ? 9 : 5);
    if (!lejos) return;
    if (arr.tipo === 'touch') { acaba(false); return; }   // con el dedo, moverse antes de tiempo es hacer scroll
    empieza();
  }
  mueve(e.clientX, e.clientY);
});
window.addEventListener('pointerup', (e) => { if (arr.el && e.pointerId === arr.p) acaba(true); });
window.addEventListener('pointercancel', (e) => { if (arr.el && e.pointerId === arr.p) acaba(false); });
// Mientras se arrastra con el dedo, la página no hace scroll (lo hace el borde de la pantalla)
document.addEventListener('touchmove', (e) => { if (arr.activo) e.preventDefault(); }, { passive: false });
raiz.addEventListener('contextmenu', (e) => { if (e.target.closest('.pl-p')) e.preventDefault(); });

/* ============ arranque ============ */
const refrescar = () => cargar().then(pintar).catch((er) => { if (document.body.dataset.page === 'plan') raiz.innerHTML = `<p class="pbx-vacio">No se ha podido cargar el calendario: ${esc(er.message)}</p>`; });
document.addEventListener('pb:page', (e) => { if (e.detail === 'plan') { if (D) pintar(); refrescar(); } });
setInterval(() => { if (!document.hidden && document.body.dataset.page === 'plan' && !arr.el && !document.getElementById('pl-modal') && !raiz.contains(document.activeElement && document.activeElement.matches('input') ? document.activeElement : null)) refrescar(); }, 60000);
if (document.body.dataset.page === 'plan' || window.PB_TAB === 'plan') refrescar();
})();
