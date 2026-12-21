/* PEBAI · Panel — Contenido › Accesos (21/12/2026): cómo se entra en cada red, con usuario y contraseña.
   Antes era la ventana «Accesos» de Contenido › Redes (que salió del panel el 16/12); ahora es su propia parte de Contenido.
   Datos en index.php?redes_accesos=1 y el lápiz guarda con action=redes_accesos_clave (ver _redes_panel.php; solo Daniel).
   Los datos viven en private/redes_accesos.json del servidor, nunca en el repositorio. Las contraseñas van ocultas hasta pulsar «Ver». */
(() => {
'use strict';
const app = document.getElementById('pb-app');
const raiz = document.getElementById('pb-accesos');
if (!app || !raiz) return;
const BASE = app.dataset.base;
const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const S = { cargado: false };
// Logos de cada red: los de icons.js (Simple Icons, CC0) y Pinterest y Threads aquí
const EXTRA = {
  pinterest: { bg: '#E60023', d: 'M12.017 0C5.396 0 .029 5.367.029 11.987c0 5.079 3.158 9.417 7.618 11.162-.105-.949-.199-2.403.041-3.439.219-.937 1.406-5.957 1.406-5.957s-.359-.72-.359-1.781c0-1.663.967-2.911 2.168-2.911 1.024 0 1.518.769 1.518 1.688 0 1.029-.653 2.567-.992 3.992-.285 1.193.6 2.165 1.775 2.165 2.128 0 3.768-2.245 3.768-5.487 0-2.861-2.063-4.869-5.008-4.869-3.41 0-5.409 2.562-5.409 5.199 0 1.033.394 2.143.889 2.741.099.12.112.225.085.345-.09.375-.293 1.199-.334 1.363-.053.225-.172.271-.401.165-1.495-.69-2.433-2.878-2.433-4.646 0-3.776 2.748-7.252 7.92-7.252 4.158 0 7.392 2.967 7.392 6.923 0 4.135-2.607 7.462-6.233 7.462-1.214 0-2.354-.629-2.758-1.379l-.749 2.848c-.269 1.045-1.004 2.352-1.498 3.146 1.123.345 2.306.535 3.55.535 6.607 0 11.985-5.365 11.985-11.987C23.97 5.39 18.592.026 11.985.026L12.017 0z' },
  threads: { bg: '#000000', trazo: '<path d="M16.5 11.2c-.3-2.6-2-4-4.6-4-2.8 0-4.6 2-4.6 4.8s1.8 4.8 4.6 4.8c2.4 0 3.9-1.3 3.9-3.2 0-1.8-1.4-2.8-3.4-2.8-1.6 0-2.7.8-2.7 2 0 1.1.9 1.8 2.1 1.8 2.6 0 3.4-2.3 3.4-5.4"/><path d="M20 12c0 5-3.2 8-8 8s-8-3-8-8 3.2-8 8-8c3.6 0 6.3 1.7 7.4 4.7"/>' },
};
const BG = { instagram: 'linear-gradient(45deg,#F58529,#DD2A7B 45%,#8134AF 75%,#515BD4)', tiktok: '#000000', youtube: '#FF0000', facebook: '#1877F2', linkedin: '#0A66C2', x: '#000000', google: '#FFFFFF' };
function marca(k, tam) {
  const b = (window.PB_ICONS && window.PB_ICONS.brands && window.PB_ICONS.brands[k]) || EXTRA[k];
  if (!b) return `<span class="rd-marca ${tam || ''}">${ico('<circle cx="12" cy="12" r="8"/>')}</span>`;
  const fondo = (EXTRA[k] && EXTRA[k].bg) || BG[k] || b.bg || '#3a3d52';
  const dib = b.trazo ? `<svg viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="1.8" stroke-linecap="round">${b.trazo}</svg>`
    : `<svg viewBox="0 0 24 24"><path fill="${k === 'google' ? '#4285F4' : '#fff'}" d="${b.d}"/></svg>`;
  return `<span class="rd-marca ${tam || ''}" style="background:${fondo}">${dib}</span>`;
}
const ico = (path, cls) => `<svg class="pb-i ${cls || ''}" viewBox="0 0 24 24">${path}</svg>`;

async function pintar() {
  if (!S.cargado) raiz.innerHTML = '<div class="wb-cargando"><i></i><i></i><i></i></div>';
  let j;
  try {
    const r = await fetch(BASE + '?redes_accesos=1', { credentials: 'same-origin', cache: 'no-store' });
    if (r.status === 401) { pbCaduca(); return; }
    j = await r.json();
  } catch (e) { j = { ok: false }; }
  const R = j.redes || [];
  const por = (n) => R.find((x) => x.red.toLowerCase() === n);
  const ig = por('instagram'), tt = por('tiktok');
  const conIg = R.filter((x) => x.metodo === 'instagram');
  const conG = R.filter((x) => x.google === true);
  const g0 = conG.find((x) => x.usuario) || {};
  const otras = R.filter((x) => x !== ig && x !== tt && !conIg.includes(x) && !conG.includes(x));
  const claves = [];
  const dato = (etq, v, oculto, red) => {
    if (!v) return '';
    const k = claves.push(v) - 1;
    const lapiz = oculto && red && j.admin ? `<button type="button" class="rd-acc-ed" data-edita="${k}" data-red="${red}" title="Cambiar la contraseña" aria-label="Cambiar la contraseña">✏️</button>` : '';
    return `<div class="rd-acc-c"><small>${etq}</small><code ${oculto ? `data-clave="${k}"` : ''}>${oculto ? '••••••••••' : esc(v)}</code>`
      + (oculto ? `<button type="button" data-ver="${k}" title="Mostrar">Ver</button>` : '') + `<button type="button" data-copia="${k}" title="Copiar">Copiar</button>${lapiz}</div>`;
  };
  const hijos = (lista) => lista.length ? `<div class="rd-acc-arbol"><small>Con esta cuenta entras en</small><div>${lista.map((x) => `<span class="rd-acc-hijo">${marca(x.icono, 'sm')}<b>${esc(x.red)}</b></span>`).join('')}</div></div>` : '';
  const tarjeta = (logo, titulo, cuerpo) => `<section class="rd-acc-t"><header>${marca(logo)}<b>${titulo}</b></header>${cuerpo}</section>`;
  const html = [
    ig && tarjeta('instagram', 'Cuenta de Instagram', '<p class="rd-acc-como">Se entra con usuario y contraseña</p>' + dato('Usuario', ig.usuario) + dato('Contraseña', ig.clave, true, 'instagram') + hijos(conIg)),
    g0.usuario && tarjeta('google', 'Cuenta de Google', '<p class="rd-acc-como">Se entra con Google, usando este correo</p>' + dato('Correo', g0.usuario) + dato('Contraseña', g0.clave, true, 'google')
      + (g0.nota ? `<p class="rd-acc-n">${esc(g0.nota)}</p>` : '') + hijos(conG)),
    tt && tarjeta('tiktok', 'TikTok', '<p class="rd-acc-como">Se entra con el número de teléfono</p>' + dato('Teléfono', tt.usuario) + dato('Contraseña', tt.clave, true, 'tiktok')
      + '<p class="rd-acc-av">No usar Google: crearía otra cuenta con otro número.</p>'),
  ].filter(Boolean).join('');
  const pie = otras.map((x) => `<span class="rd-acc-otra">${marca(x.icono, 'xs')}<b>${esc(x.red)}</b> ${esc(x.nota || x.como || '')}</span>`).join('');
  S.cargado = true;
  raiz.innerHTML = `<header class="ac-cab"><h1 class="pbx-h1">Accesos, <i>a mano</i></h1><p class="pbx-sub">Cómo se entra en cada red, con su usuario y contraseña.</p></header>`
    + (j.ok && html ? `<div class="rd-acc-g">${html}</div>` : '<p class="rd-acc-n">Todavía no hay accesos guardados en el servidor.</p>')
    + (pie ? `<div class="rd-acc-pie2">${pie}</div>` : '')
    + '<p class="rd-acc-pie">Solo se ven con la sesión del panel iniciada. Nunca se guardan en el código.</p>';
  raiz.onclick = (e) => {
    const v = e.target.closest('[data-ver]');
    if (v) { const c = raiz.querySelector(`[data-clave="${v.dataset.ver}"]`), ver = v.textContent === 'Ver'; c.textContent = ver ? claves[+v.dataset.ver] : '••••••••••'; v.textContent = ver ? 'Ocultar' : 'Ver'; return; }
    const ed = e.target.closest('[data-edita]');
    if (ed) { editaClave(ed); return; }
    const cp = e.target.closest('[data-copia]');
    if (cp) navigator.clipboard.writeText(claves[+cp.dataset.copia]).then(() => { cp.textContent = 'Copiado'; setTimeout(() => { cp.textContent = 'Copiar'; }, 1500); }).catch(() => {});
  };
  /* Lápiz: la fila pasa a un campo de contraseña; al guardar va al servidor (solo Daniel) y se queda en el archivo privado. */
  function editaClave(b) {
    const fila = b.closest('.rd-acc-c'), k = +b.dataset.edita, antes = fila.innerHTML;
    const etq = fila.querySelector('small').textContent;
    fila.innerHTML = `<small>${esc(etq)}</small><input type="password" class="rd-acc-in-c" autocomplete="new-password" placeholder="Contraseña nueva" aria-label="Contraseña nueva">`
      + '<button type="button" class="rd-acc-ok">Guardar</button><button type="button" class="rd-acc-no">Cancelar</button>';
    const inp = fila.querySelector('input'), ok = fila.querySelector('.rd-acc-ok');
    const vuelve = (msg) => { fila.innerHTML = antes; if (msg) { const c = fila.querySelector('code'); c.textContent = msg; setTimeout(() => { c.textContent = '••••••••••'; }, 1800); } };
    const guarda = async () => {
      const clave = inp.value;
      if (!clave) { inp.focus(); return; }
      ok.disabled = true; ok.textContent = 'Guardando…';
      try {
        const r = await fetch(BASE, { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json' }, body: new URLSearchParams({ action: 'redes_accesos_clave', csrf: j.csrf, red: b.dataset.red, clave }) });
        if (r.status === 401) { pbCaduca(); return; }
        const x = await r.json();
        if (!x.ok) throw new Error(x.error || 'No se ha podido guardar.');
        claves[k] = clave;
        vuelve('Guardada ✓');
      } catch (err) { ok.disabled = false; ok.textContent = 'Guardar'; inp.setCustomValidity(err.message); inp.reportValidity(); setTimeout(() => inp.setCustomValidity(''), 2500); }
    };
    ok.addEventListener('click', guarda);
    fila.querySelector('.rd-acc-no').addEventListener('click', () => vuelve());
    inp.addEventListener('keydown', (e) => { if (e.key === 'Enter') guarda(); if (e.key === 'Escape') { e.stopPropagation(); vuelve(); } });
    inp.focus();
  }
}


// Se piden al abrir la parte (y cada vez que se vuelve: así nunca se queda una contraseña vieja en pantalla)
document.addEventListener('pb:page', (e) => { if (e.detail === 'accesos') pintar(); });
if (document.body.dataset.page === 'accesos') pintar();
})();
