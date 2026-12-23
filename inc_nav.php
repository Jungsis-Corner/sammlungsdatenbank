<?php
/**
 * Navigation der Anwendung (Phase 5b, Rollout 3).
 *
 *   nav_links($o)        Menüpunkte als Array [['label','href','icon'], …] (Einkäufe [nur Admin], Statistik, Zeitschriften [nur Admin], Export, Einstellungen, Abmelden, …)
 *   nav_appnav($o)       <nav> der oberen Leiste (ab 600 px sichtbar)
 *   nav_bottom($o)       untere Leiste auf dem iPhone (unter 600 px) mit „Mehr“-Dialog; braucht nav.css und nav.js
 *
 * Optionen $o: is_guest, is_admin, museum, export (bool: Export erlaubt), params (Filterparameter für Export und „Hinzufügen“),
 *              neu_href (Link „Hinzufügen“ oder '' ohne; Standard edit.php für Admins), active ('sammlung' = Liste mit Suchfeld)
 * Zugriffsregeln wie bisher: Einstellungen nur Admin, Export nur wenn erlaubt, Statistik nicht im Museum-Modus.
 */
require_once __DIR__ . '/inc_icons.php';

function nav_links(array $o): array {
    $items = [];
    if (!empty($o['museum'])) {
        $items[] = ['label' => 'Museum beenden', 'href' => '/sammlung/museum/exit.php', 'icon' => 'close'];
        return $items;
    }
    if (!empty($o['is_admin'])) {
        $items[] = ['label' => 'Einkäufe', 'href' => 'einkauf.php', 'icon' => 'cart'];
    }
    $items[] = ['label' => 'Statistik', 'href' => 'statistik.php', 'icon' => 'stats'];
    if (!empty($o['is_admin'])) {
        $items[] = ['label' => 'Zeitschriften', 'href' => 'zeitschriften.php', 'icon' => 'book'];
    }
    if (!empty($o['export'])) {
        $items[] = ['label' => 'Excel-Export', 'href' => 'export.php?' . http_build_query($o['params'] ?? []), 'icon' => 'export'];
    }
    if (!empty($o['is_admin'])) {
        $items[] = ['label' => 'Einstellungen', 'href' => 'einstellungen.php', 'icon' => 'settings'];
    }
    $items[] = ['label' => !empty($o['is_guest']) ? 'Zur Anmeldung' : 'Abmelden', 'href' => 'logout.php', 'icon' => 'logout'];
    return $items;
}

/** Zeigt der Menüpunkt auf die Seite, auf der wir sind? */
function nav_hier(string $href): bool {
    $aktuell = basename((string)parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH));
    return $aktuell !== '' && basename((string)strtok($href, '?')) === $aktuell;
}

function nav_appnav(array $o): string {
    $e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $out = '<nav class="appnav" aria-label="Hauptnavigation">';
    foreach (nav_links($o) as $it) {
        $out .= '<a href="' . $e($it['href']) . '"' . (nav_hier($it['href']) ? ' aria-current="page"' : '') . '>' . icon($it['icon']) . ' ' . $e($it['label']) . '</a>';
    }
    return $out . '</nav>';
}

function nav_bottom(array $o): string {
    $e      = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $punkt  = fn(string $href, string $icon, string $label, bool $hier): string =>
        '<a href="' . $e($href) . '"' . ($hier ? ' aria-current="page"' : '') . '>' . icon($icon) . '<span>' . $e($label) . '</span></a>';
    $liste  = ($o['active'] ?? '') === 'sammlung';
    $home   = $o['home_href'] ?? 'index.php';
    $admin  = !empty($o['is_admin']) && empty($o['museum']);
    $neu    = $o['neu_href'] ?? ($admin ? 'edit.php' : '');
    $out  = '<nav class="bottomnav" aria-label="Hauptnavigation unten">';
    $out .= $punkt($home, 'menu', 'Sammlung', $liste);
    $out .= $liste ? '<button type="button" data-nav-suche>' . icon('search') . '<span>Suche</span></button>'
                   : $punkt($home . '#suchfeld', 'search', 'Suche', false);
    if ($neu !== '') $out .= $punkt($neu, 'plus', 'Hinzufügen', false);
    if ($admin)      $out .= $punkt('einkauf.php', 'cart', 'Einkäufe', nav_hier('einkauf.php'));
    $out .= '<button type="button" data-nav-mehr aria-haspopup="dialog" aria-controls="mehrDialog">' . icon('chevron-up') . '<span>Mehr</span></button>';
    $out .= '</nav>';
    $out .= '<dialog id="mehrDialog" class="mehr-dialog" aria-label="Mehr"><div class="mehr-liste">';
    foreach (nav_links($o) as $it) {
        if ($it['href'] === 'einkauf.php') continue;   // steht schon in der Leiste
        $out .= '<a href="' . $e($it['href']) . '"' . (nav_hier($it['href']) ? ' aria-current="page"' : '') . '>' . icon($it['icon']) . ' ' . $e($it['label']) . '</a>';
    }
    $out .= '<button type="button" class="btn" data-nav-mehr-zu>Schließen</button></div></dialog>';
    return $out;
}
