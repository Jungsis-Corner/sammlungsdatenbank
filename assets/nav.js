/*
 * nav.js – untere Leiste auf dem iPhone (nav_bottom() in inc_nav.php), auf allen Seiten mit dieser Leiste.
 *  - [data-nav-suche]: springt ins Suchfeld der Liste (andere Seiten verlinken auf index.php#suchfeld)
 *  - [data-nav-mehr]: öffnet den Dialog #mehrDialog, [data-nav-mehr-zu] und ein Tipp auf den Rand schließen ihn
 */
(function () {
  'use strict';
  var feld = document.getElementById('suchfeld');
  function zurSuche() {
    var leiste = document.getElementById('appbar');
    window.scrollTo(0, 0);
    if (leiste) leiste.classList.remove('versteckt');
    if (feld) feld.focus();   // direkt im Tipp-Ereignis, damit iOS die Tastatur öffnet
  }
  Array.prototype.forEach.call(document.querySelectorAll('button[data-nav-suche]'), function (b) { b.addEventListener('click', zurSuche); });
  if (feld && location.hash === '#suchfeld') zurSuche();

  var mehr = document.getElementById('mehrDialog');
  if (!mehr) return;
  function zu() { if (typeof mehr.close === 'function') mehr.close(); else mehr.removeAttribute('open'); }
  Array.prototype.forEach.call(document.querySelectorAll('[data-nav-mehr]'), function (b) {
    b.addEventListener('click', function () { if (typeof mehr.showModal === 'function') mehr.showModal(); else mehr.setAttribute('open', ''); });
  });
  Array.prototype.forEach.call(document.querySelectorAll('[data-nav-mehr-zu]'), function (b) { b.addEventListener('click', zu); });
  mehr.addEventListener('click', function (e) { if (e.target === mehr) zu(); });
})();
