/*
 * zeitschriften.js – Zeitschriftenartikel (zeitschriften.php) und Prüfseite (magazin_pruefung.php).
 *  - Filterbereich: standardmäßig eingeklappt; die eigene Wahl (auf/zu) bleibt über das Neuladen erhalten (localStorage)
 *  - select[data-sort]: Sortierung wählen → Seite neu laden (sort, dir, page=1)
 */
(function () {
  'use strict';

  var box = document.getElementById('filterBox');
  if (box) {
    var MERKER = 'zeitschriftenFilterOffen';
    var offen = !!box.getAttribute('data-aktiv');   // mit aktiven Filtern zunächst offen
    try {
      var gemerkt = window.localStorage.getItem(MERKER);
      if (gemerkt === '1') offen = true; else if (gemerkt === '0') offen = false;
    } catch (_) {}
    box.open = offen;
    var kopf = box.querySelector('summary');
    if (kopf) kopf.addEventListener('click', function () {
      setTimeout(function () {
        try { window.localStorage.setItem(MERKER, box.open ? '1' : '0'); } catch (_) {}
      }, 0);
    });
  }

  var sel = document.querySelector('select[data-sort]');
  if (sel) {
    sel.addEventListener('change', function () {
      var teile = String(sel.value).split(':');
      var u = new URL(window.location.href);
      u.searchParams.set('sort', teile[0]);
      u.searchParams.set('dir', teile[1] === 'asc' ? 'asc' : 'desc');
      u.searchParams.set('page', '1');
      window.location.href = u.toString();
    });
  }
})();
