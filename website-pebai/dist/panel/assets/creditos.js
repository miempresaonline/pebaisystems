/* PEBAI · Panel — Empresa › Créditos (04/12/2026): los créditos de Higgsfield que comparten Daniel y Adrián, a medias.
   Datos en index.php?creditos=1 (ver _creditos_panel.php y api/_creditos_lib.php): el servidor hace el recuento y el cuadre;
   aquí solo se pinta y se asignan movimientos («Es mío», «De Adrián», en bloque y desde el historial).
   Permisos: un socio solo se asigna a sí mismo y solo quita lo suyo (el servidor lo vuelve a comprobar). Todo texto de los datos pasa por esc(). */
(() => {
'use strict';
const app = document.getElementById('pb-app');
const raiz = document.getElementById('pb-creditos');
const pagina = document.getElementById('page-creditos');
if (!app || !raiz || !window.PBX) return;
const BASE = app.dataset.base;
const { esc, ico } = window.PBX;
const fmt2 = new Intl.NumberFormat('es-ES', { maximumFractionDigits: 2, useGrouping: 'always' });
const fmt0 = new Intl.NumberFormat('es-ES', { maximumFractionDigits: 0, useGrouping: 'always' });
const C = (n) => fmt2.format(+n || 0);
const C0 = (n) => fmt0.format(Math.round(+n || 0));
const MES = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
const MES3 = MES.map((m) => m.slice(0, 3));
const FC = (f) => (f ? `${+f.slice(8, 10)} ${MES3[+f.slice(5, 7) - 1]} · ${f.slice(11, 16)}` : '—');
const FD = (f) => (f ? `${+f.slice(8, 10)} ${MES3[+f.slice(5, 7) - 1]} ${f.slice(0, 4)}` : '—');
const toast = (msg, err) => { const t = document.getElementById('pb-toast'); if (!t) { if (err) alert(msg); return; } t.querySelector('span').textContent = msg; t.classList.toggle('err', !!err); t.classList.add('on'); clearTimeout(toast.h); toast.h = setTimeout(() => t.classList.remove('on'), 3200); };
const COL = { daniel: 'var(--lime)', adrian: '#9C93FF', '': 'var(--amber)' };
const TIPO = { gasto: ['Gasto', 'var(--red)'], devolucion: ['Devolución', 'var(--cyan)'], recarga: ['Recarga', 'var(--lime)'] };

let R = null, firma = '', pintadoCon = null;
const ui = { sel: false, marcados: new Set(), persona: 'todos', mes: '', ver: 80 };
const D = () => R.datos;
const nombre = (p) => (p ? (R.personas[p] || p) : 'Sin asignar');
const yo = () => R.yo;
const otro = () => (yo() === 'daniel' ? 'adrian' : 'daniel');

function hace(seg) {
  if (seg == null) return 'nunca';
  if (seg < 60) return 'hace un momento';
  const m = Math.round(seg / 60); if (m < 60) return `hace ${m} min`;
  const h = Math.round(m / 60); if (h < 48) return `hace ${h} h`;
  return `hace ${Math.round(h / 24)} días`;
}
// Para la tarjeta del menú (nav.js): «2.258 créditos»
const ponSaldo = () => { if (pagina && R && D().hay) pagina.dataset.saldo = String(D().saldo); };

async function cargar() {
  const r = await fetch(BASE + '?creditos=1', { credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' } });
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
  await cargar(); pintar();
  return j;
}

/* ============ permisos (los mismos que comprueba el servidor) ============ */
const puedeTocar = (m) => m.tipo !== 'recarga' && (R.admin || m.persona === '' || m.persona === yo());
const opcionesDe = (m) => (R.admin ? ['', 'daniel', 'adrian'] : ['', yo()]);

/* ============ piezas ============ */
function cabecera() {
  return `<header class="pbx-cab cr-cab">
    <div><h2 class="pbx-h1">Créditos, <i>a medias</i></h2>
      <p class="pbx-sub">Higgsfield no dice quién gasta: cada uno marca lo suyo y el recuento cuadra solo.</p></div>
    <button type="button" class="pbx-btn sm" id="cr-leer">${ico('undo')}Leer Higgsfield ahora</button>
  </header>`;
}
function aviso() {
  const d = D();
  if (d.conectado && !d.error) return '';
  const txt = d.error === 'respuesta' ? 'Higgsfield ha respondido algo que el panel no entiende.' : 'Higgsfield desconectado.';
  const btn = R.admin ? `<a class="pbx-btn lime sm" href="${esc(BASE)}?higgsfield=conectar">Conectar Higgsfield</a>` : '<span class="pbx-muted">Solo Daniel puede volver a conectarlo.</span>';
  return `<div class="cr-aviso pbg-n" style="--n:0">${ico('alert')}<div><b>${txt}</b><span>${d.hay ? `Enseño lo último guardado (${esc(hace(d.leido_hace))}).` : 'Aún no hay nada guardado.'}</span></div>${btn}</div>`;
}
function heroe() {
  const d = D(), t = d.total;
  const [ent, dec] = C(d.saldo).split(',');
  const cuadre = t.cuadra
    ? `<span class="pbx-pill" style="--c:var(--green)">Cuadra</span>`
    : `<span class="pbx-pill" style="--c:var(--red)">No cuadra: diferencia de ${C(Math.abs(t.diferencia))} créditos</span>`;
  const sin = t.sin_n ? `<button type="button" class="pbx-pill" style="--c:var(--amber)" data-ir="cr-bandeja">${t.sin_n} movimiento${t.sin_n === 1 ? '' : 's'} sin asignar (${C(t.sin_creditos)} créditos)</button>` : '';
  return `<section class="pbx-c pbx-heroe cr-heroe pbg-n" style="--n:1">
    <div class="cr-izq">
      <span class="pbx-tag">Saldo real en Higgsfield</span>
      <div class="pbx-big cr-big">${ent}${dec ? `<small>,${dec}</small>` : ''}</div>
      <p class="cr-meta">créditos${d.plan ? ` · plan <b>${esc(d.plan.charAt(0).toUpperCase() + d.plan.slice(1))}</b>` : ''} · Actualizado ${esc(hace(d.leido_hace))}</p>
    </div>
    <div class="cr-der">
      <div class="cr-cuadre">${cuadre}${sin}</div>
      <dl class="cr-cuentas">
        <div><dt>Al empezar (${esc(FD(d.inicio))})</dt><dd>${C(d.saldo_inicio)}</dd></div>
        <div><dt>+ Recargas</dt><dd>${C(t.recargas)}</dd></div>
        <div><dt>− Gastos</dt><dd>${C(t.gastos)}</dd></div>
        <div><dt>+ Devoluciones</dt><dd>${C(t.devoluciones)}</dd></div>
        <div class="tot"><dt>Debería haber</dt><dd>${C(t.esperado)}</dd></div>
      </dl>
    </div>
  </section>`;
}
function persona(k, i) {
  const p = D().personas[k], mitad = Math.max(0, p.mitad), queda = p.queda;
  const w = mitad > 0 ? Math.max(0, Math.min(100, queda / mitad * 100)) : 0;
  const c = queda < 0 ? 'var(--red)' : w < 20 ? 'var(--amber)' : COL[k];
  return `<article class="pbx-c cr-per pbg-n" style="--n:${2 + i};--c:${COL[k]}">
    <header>${PBX.cara(p.nombre, '', 'sm')}<h3>${esc(p.nombre)}${k === yo() ? ' <em>tú</em>' : ''}</h3><span>Su mitad <b>${C0(p.mitad)}</b></span></header>
    <div class="cr-queda"><span>Le queda</span><b class="${queda < 0 ? 'pbx-rojo' : ''}">${C0(queda)}</b></div>
    <span class="pbx-bar" style="--c:${c}"><i style="--w:${w.toFixed(1)}%"></i></span>
    <div class="cr-per-pie"><span>Gastado <b>${C(p.gastado)}</b></span><span>Esta semana <b>${C(p.semana)}</b></span></div>
  </article>`;
}
function graficas() {
  const d = D(), P = d.personas, sin = d.total.sin_creditos;
  const partes = [[Math.max(0, P.daniel.gastado), COL.daniel], [Math.max(0, P.adrian.gastado), COL.adrian], [Math.max(0, sin), COL['']]];
  const tot = partes.reduce((a, x) => a + x[0], 0);
  const ley = [['daniel', P.daniel.gastado], ['adrian', P.adrian.gastado], ['', sin]].map(([k, v]) =>
    `<span><i class="pbx-dot" style="--c:${COL[k]}"></i>${esc(nombre(k))} <b>${C0(v)}</b>${tot ? `<small>${Math.round(Math.max(0, v) / tot * 100)} %</small>` : ''}</span>`).join('');
  const dias = d.diario.map((x) => Math.max(0, Math.round(x.daniel + x.adrian + x.sin)));
  const titulos = d.diario.map((x) => `${+x.dia.slice(8)} ${MES3[+x.dia.slice(5, 7) - 1]} · Daniel ${C0(x.daniel)} · Adrián ${C0(x.adrian)}${x.sin ? ' · sin asignar ' + C0(x.sin) : ''} ·`);
  const ejes = d.diario.map((x, i) => [i, `${+x.dia.slice(8)}/${+x.dia.slice(5, 7)}`]).filter((x, i, a) => (i % 7 === 0 && i < a.length - 4) || i === a.length - 1);
  return `<div class="cr-graf">
    <article class="pbx-c cr-donut pbg-n" style="--n:4"><div class="pbx-ch"><h3>Gasto por persona</h3><span>desde el ${esc(FD(d.inicio))}</span></div>
      <div class="cr-donut-in">${PBX.donut(partes, C0(tot), 'créditos')}<div class="pbx-ley cr-ley">${ley}</div></div></article>
    <article class="pbx-c cr-dias pbg-n" style="--n:5"><div class="pbx-ch"><h3>Gasto de cada día</h3><span>últimos 30 días · los dos</span></div>
      ${PBX.barras(dias, { titulos, ejes, h: 150 })}</article>
  </div>`;
}
function botonesAsignar(m) {
  if (!puedeTocar(m)) return '';
  const b = [`<button type="button" class="pbx-btn sm lime" data-asignar="${m.id}" data-p="${yo()}">Es mío</button>`];
  if (R.admin) b.push(`<button type="button" class="pbx-btn sm" data-asignar="${m.id}" data-p="${otro()}">De ${esc(nombre(otro()))}</button>`);
  return b.join('');
}
function bandeja() {
  const lista = D().movimientos.filter((m) => m.persona === '' && m.tipo !== 'recarga' && m.creditos !== 0 && !m.antes);
  const marcados = lista.filter((m) => ui.marcados.has(m.id)).length;
  const sel = ui.sel && lista.length;
  return `<section class="pbx-c cr-bandeja pbg-n" id="cr-bandeja" style="--n:6">
    <div class="pbx-ch"><h3>${ico('inbox')}Sin asignar</h3>
      <span>${lista.length ? `${lista.length} movimiento${lista.length === 1 ? '' : 's'} · ${C(D().total.sin_creditos)} créditos` : ''}
      ${lista.length > 1 ? `<button type="button" class="pbx-btn sm ghost" id="cr-sel">${sel ? 'Hecho' : 'Seleccionar varios'}</button>` : ''}</span></div>
    ${sel ? `<div class="cr-bloque"><label><input type="checkbox" id="cr-todos"${marcados === lista.length ? ' checked' : ''}> Todos</label>
      <span>${marcados} elegido${marcados === 1 ? '' : 's'}</span>
      <button type="button" class="pbx-btn sm lime" data-bloque="${yo()}"${marcados ? '' : ' disabled'}>Son míos</button>
      ${R.admin ? `<button type="button" class="pbx-btn sm" data-bloque="${otro()}"${marcados ? '' : ' disabled'}>De ${esc(nombre(otro()))}</button>` : ''}</div>` : ''}
    ${lista.length ? `<div class="cr-lista">${lista.map((m) => `<div class="cr-mov${ui.marcados.has(m.id) ? ' on' : ''}">
        ${sel ? `<input type="checkbox" data-marca="${m.id}"${ui.marcados.has(m.id) ? ' checked' : ''} aria-label="Elegir">` : ''}
        <div class="cr-n"><b>${esc(m.nombre || '—')}</b><span>${esc(FC(m.fecha))}${m.tipo === 'devolucion' ? ' · devolución' : ''}</span></div>
        <b class="cr-cr ${m.creditos < 0 ? 'neg' : 'pos'}">${m.creditos > 0 ? '+' : '−'}${C(Math.abs(m.creditos))}</b>
        ${sel ? '' : `<div class="cr-acc">${botonesAsignar(m)}</div>`}
      </div>`).join('')}</div>` : `<p class="cr-todo">${ico('check')}Todo asignado: el recuento de cada uno está al día.</p>`}
  </section>`;
}
function historial() {
  const d = D();
  const lista = d.movimientos.filter((m) => (ui.persona === 'todos' || (ui.persona === 'sin' ? m.persona === '' && m.tipo !== 'recarga' : m.persona === ui.persona)) && (!ui.mes || m.mes === ui.mes));
  const chips = [['todos', 'Todos', 'var(--violet-2)'], ['daniel', 'Daniel', COL.daniel], ['adrian', 'Adrián', COL.adrian], ['sin', 'Sin asignar', COL['']]]
    .map(([k, t, c]) => `<button type="button" class="pbx-chip${ui.persona === k ? ' on' : ''}" style="--c:${c}" data-filtro="${k}">${t}</button>`).join('');
  const meses = `<select id="cr-mes" class="cr-sel" aria-label="Mes"><option value="">Todos los meses</option>${d.meses.map((m) => `<option value="${esc(m)}"${ui.mes === m ? ' selected' : ''}>${MES[+m.slice(5) - 1]} ${m.slice(0, 4)}</option>`).join('')}</select>`;
  const quien = (m) => {
    if (m.tipo === 'recarga') return '<span class="cr-quien medias">A medias</span>';
    if (!puedeTocar(m)) return `<span class="cr-quien" style="--c:${COL[m.persona]}"><i class="pbx-dot r" style="--c:${COL[m.persona]}"></i>${esc(nombre(m.persona))}</span>`;
    return `<select class="cr-sel cr-re" data-reasignar="${m.id}" aria-label="De quién" style="--c:${COL[m.persona]}">${opcionesDe(m).map((p) => `<option value="${p}"${m.persona === p ? ' selected' : ''}>${esc(p === '' ? 'Sin asignar' : nombre(p) + (p === yo() ? ' (tú)' : ''))}</option>`).join('')}</select>`;
  };
  const filas = lista.slice(0, ui.ver).map((m) => { const [t, c] = TIPO[m.tipo] || TIPO.gasto; return `<div class="cr-fila${m.antes ? ' antes' : ''}">
      <div class="cr-n"><b>${esc(m.nombre || '—')}</b><span>${esc(FC(m.fecha))}${m.antes ? ' · antes del reparto' : ''}${m.auto ? ' · con su gasto' : ''}</span></div>
      <span class="pbx-pill sin cr-tipo" style="--c:${c}">${t}</span>
      <b class="cr-cr ${m.creditos < 0 ? 'neg' : m.creditos > 0 ? 'pos' : ''}">${m.creditos > 0 ? '+' : m.creditos < 0 ? '−' : ''}${C(Math.abs(m.creditos))}</b>
      <div class="cr-de">${quien(m)}</div>
    </div>`; }).join('');
  return `<section class="pbx-c cr-hist pbg-n" style="--n:7">
    <div class="pbx-ch"><h3>${ico('history')}Historial</h3><span>${lista.length} de ${d.total_movimientos} movimientos</span></div>
    <div class="cr-filtros"><div class="pbx-chips una">${chips}</div>${meses}</div>
    ${lista.length ? `<div class="cr-tabla"><div class="cr-fila cab"><span>Modelo y fecha</span><span>Tipo</span><span>Créditos</span><span>De quién</span></div>${filas}</div>` : '<p class="pbx-vacio">Nada con este filtro.</p>'}
    ${lista.length > ui.ver ? `<div class="cr-mas"><button type="button" class="pbx-btn sm" id="cr-mas">Ver ${Math.min(200, lista.length - ui.ver)} más</button></div>` : ''}
  </section>`;
}
function ajustes() {
  if (!R.admin || !D().hay) return '';
  const d = D();
  return `<details class="pbx-pleg cr-aj">
    <summary>Ajustes del reparto (solo tú)</summary>
    <div class="pbx-pleg-in">
      <p class="cr-nota">El reparto a medias cuenta desde esta fecha: lo que había entonces se parte por la mitad y, desde ahí, cada recarga también. Al cambiarla, el saldo de inicio se recalcula con el saldo de ahora y los movimientos guardados${d.historia_desde ? ` (hay desde el ${esc(FC(d.historia_desde))})` : ''}.</p>
      <div class="cr-aj-f"><label>Inicio del reparto<input type="datetime-local" id="cr-inicio" value="${esc(d.inicio)}" max="${esc(new Date(Date.now() - new Date().getTimezoneOffset() * 6e4).toISOString().slice(0, 16))}"></label>
        <button type="button" class="pbx-btn sm lime" id="cr-inicio-g">Guardar</button></div>
    </div>
  </details>`;
}
function vacio() {
  return `${cabecera()}${aviso()}<section class="pbx-c cr-vacio"><p class="pbx-vacio">${R.datos.conectado ? 'Leyendo Higgsfield por primera vez…' : 'Cuando Daniel conecte Higgsfield, aquí saldrán el saldo y los movimientos.'}</p></section>`;
}

/* ============ pintar y eventos ============ */
function pintar() {
  if (!R) return;
  pintadoCon = firma;
  if (!D().hay) { raiz.innerHTML = vacio(); return; }
  raiz.innerHTML = cabecera() + aviso() + heroe()
    + `<div class="cr-pers">${persona('daniel', 0)}${persona('adrian', 1)}</div>`
    + graficas() + bandeja() + historial() + ajustes();
}

const hacer = async (fn) => { try { await fn(); } catch (e) { toast(e.message, true); } };
const asignar = (ids, p) => hacer(async () => {
  ui.marcados.clear(); ui.sel = false;   // en bloque: al terminar se sale de «Seleccionar varios»
  const j = await post('creditos_asignar', { id: ids.join(','), persona: p });
  toast(p === '' ? 'Quitado' : `${j.n} movimiento${j.n === 1 ? '' : 's'} para ${nombre(p)}`);
});
raiz.addEventListener('click', (e) => {
  const b = e.target.closest('button'); if (!b || !R) return;
  const d = b.dataset;
  if (d.ir) { const t = document.getElementById(d.ir); if (t) t.scrollIntoView({ behavior: 'smooth', block: 'start' }); return; }
  if (d.asignar) { b.disabled = true; asignar([+d.asignar], d.p); return; }
  if (b.id === 'cr-sel') { ui.sel = !ui.sel; ui.marcados.clear(); pintar(); return; }
  if (d.bloque) { if (ui.marcados.size) asignar([...ui.marcados], d.bloque); return; }
  if (d.filtro) { ui.persona = d.filtro; ui.ver = 80; pintar(); return; }
  if (b.id === 'cr-mas') { ui.ver += 200; pintar(); return; }
  if (b.id === 'cr-leer') return hacer(async () => {
    b.disabled = true;
    const j = await post('creditos_sincronizar', {});
    toast(j.error ? 'Higgsfield no responde: enseño lo último guardado' : j.leido ? 'Leído ahora mismo' : 'Ya estaba al día (se lee como mucho una vez por minuto)', !!j.error);
  });
  if (b.id === 'cr-inicio-g') return hacer(async () => {
    const v = document.getElementById('cr-inicio').value; if (!v) return;
    if (!confirm('¿Cambiar el inicio del reparto? La mitad de cada uno se vuelve a contar desde esa fecha.')) return;
    await post('creditos_inicio', { inicio: v }); toast('Inicio del reparto cambiado');
  });
});
raiz.addEventListener('change', (e) => {
  const t = e.target; if (!R) return;
  if (t.dataset.marca) { const id = +t.dataset.marca; if (t.checked) ui.marcados.add(id); else ui.marcados.delete(id); pintar(); return; }
  if (t.id === 'cr-todos') {
    D().movimientos.filter((m) => m.persona === '' && m.tipo !== 'recarga' && m.creditos !== 0 && !m.antes).forEach((m) => { if (t.checked) ui.marcados.add(m.id); else ui.marcados.delete(m.id); });
    pintar(); return;
  }
  if (t.id === 'cr-mes') { ui.mes = t.value; ui.ver = 80; pintar(); return; }
  if (t.dataset.reasignar) { t.disabled = true; asignar([+t.dataset.reasignar], t.value); }
});

async function abrir() {
  if (!raiz.firstChild) raiz.innerHTML = '<div class="ga-cargando"><i></i><i></i><i></i></div>';
  // Solo repinta si cambian los datos (o no hay nada pintado); en modo «Seleccionar varios» no se toca
  try { await cargar(); if (!raiz.querySelector('.cr-cab') || (!ui.sel && pintadoCon !== firma)) pintar(); else { const m = raiz.querySelector('.cr-meta'); if (m) m.innerHTML = m.innerHTML.replace(/Actualizado .*$/, 'Actualizado ' + esc(hace(D().leido_hace))); } }
  catch (e) { pintadoCon = null; raiz.innerHTML = `<p class="pbx-vacio">No se han podido abrir los créditos: ${esc(e.message)}</p>`; }
}
document.addEventListener('pb:page', (e) => { if (e.detail === 'creditos') abrir(); });
if (document.body.dataset.page === 'creditos' || window.PB_TAB === 'creditos') abrir();
})();
