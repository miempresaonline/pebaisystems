/* PEBAI · Panel — móvil (≤960 px). Desde el 23/11/2026 la barra de abajo (Resumen, Clientes, Captación, Empresa y Menú),
   el «mantener pulsado» y la hoja con las 7 secciones los pinta nav.js. Aquí solo queda la lupa de «Saltar a» en la barra
   de arriba, junto a la campana (en el móvil el botón grande de arriba no se ve). */
(() => {
'use strict';
const app = document.getElementById('pb-app');
const foot = document.querySelector('.pb-side-foot');
if (!app || !foot) return;
const lupa = document.createElement('button');
lupa.type = 'button'; lupa.className = 'pb-btn icon pb-lupa-movil'; lupa.title = 'Saltar a'; lupa.setAttribute('aria-label', 'Saltar a una sección, parte o empresa');
lupa.innerHTML = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>';
lupa.onclick = () => { const b = document.getElementById('pb-buscar'); if (b) b.click(); };
foot.prepend(lupa);
})();
