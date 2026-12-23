<?php
// zeitschriften.php — alle Artikel der Zeitschriftenindizes (Retro Gamer, RETURN), durchsuchbar. Nur für Admins.

require_once __DIR__ . '/inc_errors.php';
require_once __DIR__ . '/inc_icons.php';
require_once __DIR__ . '/require_login.php';
require_once __DIR__ . '/inc_security.php';
require_once __DIR__ . '/inc_filter.php';
require_once __DIR__ . '/inc_magazin.php';
require_once __DIR__ . '/inc_admin_ui.php';
if (!is_admin()) { error_page(403, 'Kein Zugriff', 'Dieser Bereich ist nur für Administratoren.'); }

require_once __DIR__ . '/config.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$conn = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME);
$conn->set_charset('utf8mb4');
date_default_timezone_set('Europe/Berlin');

const ZEITSCHRIFTEN_PRO_SEITE = 50;

/* =================== Parameter =================== */
$q        = trim(mb_substr((string)($_GET['q'] ?? ''), 0, 100));
$magazin  = (string)($_GET['magazin'] ?? '');
$typ      = (string)($_GET['typ'] ?? '');
$rubrik   = trim((string)($_GET['rubrik'] ?? ''));
$ausgabe  = trim((string)($_GET['ausgabe'] ?? ''));
$treffer  = (string)($_GET['treffer'] ?? '');            // '' | ja | nein
$sort     = (string)($_GET['sort'] ?? 'ausgabe');
$dir      = strtolower((string)($_GET['dir'] ?? 'desc'));
if (!isset(MAGAZINE[$magazin])) $magazin = '';
if (!isset(MAGAZIN_TYPEN[$typ])) $typ = '';
if (!in_array($treffer, ['ja', 'nein'], true)) $treffer = '';
if (!in_array($dir, ['asc', 'desc'], true)) $dir = 'desc';
$sortMap = [
    'ausgabe' => 'a.`Magazin`, a.`AusgabeSort`',
    'titel'   => 'a.`Titel`',
    'rubrik'  => 'a.`Rubrik`, a.`Titel`',
];
if (!isset($sortMap[$sort])) $sort = 'ausgabe';
$orderSql = implode(', ', array_map(fn($c) => trim($c) . ' ' . strtoupper($dir), explode(',', $sortMap[$sort]))) . ', a.`ID` DESC';

/* =================== Abfrage =================== */
$where = []; $args = []; $types = '';
foreach (preg_split('/\s+/u', $q, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $wort) {
    $where[] = '(a.`Titel` LIKE ? OR a.`Rubrik` LIKE ? OR a.`Autor` LIKE ?)';
    $like = '%' . like_escape($wort) . '%';
    array_push($args, $like, $like, $like);
    $types .= 'sss';
}
if ($magazin !== '') { $where[] = 'a.`Magazin` = ?'; $args[] = $magazin; $types .= 's'; }
if ($typ !== '')     { $where[] = 'a.`Typ` = ?';     $args[] = $typ;     $types .= 's'; }
if ($rubrik !== '')  { $where[] = 'a.`Rubrik` = ?';  $args[] = $rubrik;  $types .= 's'; }
if ($ausgabe !== '') { $where[] = 'a.`Ausgabe` = ?'; $args[] = $ausgabe; $types .= 's'; }
$trefferSql = "EXISTS (SELECT 1 FROM `Sammlung_Artikel` sa WHERE sa.`ArtikelID` = a.`ID` AND sa.`Status` IN ('automatisch','bestaetigt'))";
if ($treffer === 'ja')   { $where[] = $trefferSql; }
if ($treffer === 'nein') { $where[] = 'NOT ' . $trefferSql; }
$whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

$bind = function (mysqli_stmt $st) use ($types, $args): void { if ($types !== '') { $st->bind_param($types, ...$args); } };

$tabellenFehlen = false;
$rows = []; $total = 0; $rubriken = []; $ausgaben = [];
try {
    $st = $conn->prepare("SELECT COUNT(*) FROM `Magazin_Artikel` a $whereSql");
    $bind($st); $st->execute();
    $total = (int)$st->get_result()->fetch_row()[0];
    $pages = max(1, (int)ceil($total / ZEITSCHRIFTEN_PRO_SEITE));
    $page  = min(max(1, (int)($_GET['page'] ?? 1)), $pages);

    $st = $conn->prepare(
        "SELECT a.`ID`, a.`Magazin`, a.`Titel`, a.`Rubrik`, a.`Typ`, a.`Plattform`, a.`Ausgabe`, a.`Startseite`, a.`Autor`,
                (SELECT MIN(sa.`SammlungID`) FROM `Sammlung_Artikel` sa WHERE sa.`ArtikelID` = a.`ID` AND sa.`Status` IN ('automatisch','bestaetigt')) AS ErstesObjekt,
                (SELECT COUNT(*)            FROM `Sammlung_Artikel` sa WHERE sa.`ArtikelID` = a.`ID` AND sa.`Status` IN ('automatisch','bestaetigt')) AS Objekte,
                h.`SammlungID` AS HeftObjekt
           FROM `Magazin_Artikel` a
           LEFT JOIN `Magazin_Heft` h ON h.`Magazin` = a.`Magazin` AND h.`Ausgabe` = a.`Ausgabe`
           $whereSql
          ORDER BY $orderSql
          LIMIT " . ZEITSCHRIFTEN_PRO_SEITE . ' OFFSET ' . (($page - 1) * ZEITSCHRIFTEN_PRO_SEITE));
    $bind($st); $st->execute();
    $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);

    $rubriken = array_column($conn->query('SELECT DISTINCT `Rubrik` FROM `Magazin_Artikel` ORDER BY `Rubrik`')->fetch_all(MYSQLI_ASSOC), 'Rubrik');
    $ausgaben = $conn->query('SELECT `Magazin`, `Ausgabe` FROM `Magazin_Artikel` GROUP BY `Magazin`, `Ausgabe` ORDER BY `Magazin`, MAX(`AusgabeSort`) DESC')->fetch_all(MYSQLI_ASSOC);
} catch (mysqli_sql_exception $ex) {
    error_log('zeitschriften.php: ' . $ex->getMessage());
    $tabellenFehlen = true;
    $pages = 1; $page = 1;
}

$e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
function zs_href(array $set): string {
    $p = $_GET; unset($p['page']);
    foreach ($set as $k => $v) { if ($v === null) unset($p[$k]); else $p[$k] = $v; }
    return 'zeitschriften.php' . ($p ? '?' . http_build_query($p) : '');
}
function zs_sortlink(string $label, string $key, string $sort, string $dir): string {
    $neu = ($sort === $key && $dir === 'asc') ? 'desc' : 'asc';
    $pfeil = $sort === $key ? ($dir === 'asc' ? ' ▲' : ' ▼') : '';
    return '<a href="' . htmlspecialchars(zs_href(['sort' => $key, 'dir' => $neu]), ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . $pfeil . '</a>';
}

$chips = [];
if ($q !== '')       $chips[] = ['Suche: ' . $q, ['q' => null]];
if ($magazin !== '') $chips[] = ['Magazin: ' . MAGAZINE[$magazin], ['magazin' => null]];
if ($typ !== '')     $chips[] = ['Typ: ' . MAGAZIN_TYPEN[$typ], ['typ' => null]];
if ($rubrik !== '')  $chips[] = ['Rubrik: ' . $rubrik, ['rubrik' => null]];
if ($ausgabe !== '') $chips[] = ['Ausgabe: ' . $ausgabe, ['ausgabe' => null]];
if ($treffer !== '') $chips[] = [$treffer === 'ja' ? 'In meiner Sammlung' : 'Nicht in meiner Sammlung', ['treffer' => null]];
$listParams = $_GET; unset($listParams['page']);
$sortSpalten = ['ausgabe' => 'Ausgabe', 'titel' => 'Titel', 'rubrik' => 'Rubrik'];
?>
<!DOCTYPE html>
<html lang="de">
<head>
  <?php $page_title = 'Zeitschriften'; include __DIR__ . '/inc_head_admin.php'; ?>
  <script src="/sammlung/assets/zeitschriften.js?v=1" defer></script>
  <link rel="stylesheet" href="/sammlung/assets/einkauf.css?v=2">
  <link rel="stylesheet" href="/sammlung/assets/zeitschriften.css?v=2">
</head>
<body class="admin-page einkauf-page">
<?= admin_header([['Zeitschriften', '']], null, false) ?>

<main id="inhalt" tabindex="-1">
  <h1>Zeitschriften</h1>
  <?= admin_flash() ?>

  <?php if ($tabellenFehlen): ?>
    <div class="msg-box error" role="alert">Der Zeitschriftenindex ist noch nicht eingerichtet (Migration <code>2026-12-11_01_magazin_artikel.sql</code> einspielen).</div>
  <?php else: ?>

  <div class="v-knoepfe ek-kopf">
    <a class="btn" href="magazin_pruefung.php"><?= icon('check') ?> Abgleich und Prüfung</a>
    <span class="v-unter" aria-live="polite"><?= number_format($total, 0, ',', '.') ?> Artikel<?= $chips ? ' (gefiltert)' : '' ?></span>
  </div>

  <details class="filterbox" id="filterBox"<?= $chips ? ' data-aktiv="1"' : '' ?>>
    <summary>Suche und Filter<?= $chips ? ' (' . count($chips) . ')' : '' ?></summary>
    <form method="get" class="ek-filter" action="zeitschriften.php">
      <input type="hidden" name="sort" value="<?= $e($sort) ?>">
      <input type="hidden" name="dir" value="<?= $e($dir) ?>">
      <div class="v-feld ek-breit">
        <label for="f_q">Suche</label>
        <input type="search" id="f_q" name="q" value="<?= $e($q) ?>" placeholder="Titel, Rubrik oder Autor …" autocomplete="off">
      </div>
      <div class="v-feld">
        <label for="f_mag">Magazin</label>
        <select id="f_mag" name="magazin">
          <option value="">alle</option>
          <?php foreach (MAGAZINE as $k => $n): ?><option value="<?= $e($k) ?>"<?= $magazin === $k ? ' selected' : '' ?>><?= $e($n) ?></option><?php endforeach; ?>
        </select>
      </div>
      <div class="v-feld">
        <label for="f_typ">Typ</label>
        <select id="f_typ" name="typ">
          <option value="">alle</option>
          <?php foreach (MAGAZIN_TYPEN as $k => $n): ?><option value="<?= $e($k) ?>"<?= $typ === $k ? ' selected' : '' ?>><?= $e($n) ?></option><?php endforeach; ?>
        </select>
      </div>
      <div class="v-feld">
        <label for="f_rubrik">Rubrik</label>
        <select id="f_rubrik" name="rubrik">
          <option value="">alle</option>
          <?php foreach ($rubriken as $r): ?><option value="<?= $e($r) ?>"<?= $rubrik === $r ? ' selected' : '' ?>><?= $e($r) ?></option><?php endforeach; ?>
        </select>
      </div>
      <div class="v-feld">
        <label for="f_ausgabe">Ausgabe</label>
        <select id="f_ausgabe" name="ausgabe">
          <option value="">alle</option>
          <?php foreach ($ausgaben as $au): ?>
            <option value="<?= $e($au['Ausgabe']) ?>"<?= $ausgabe === $au['Ausgabe'] ? ' selected' : '' ?>><?= $e((MAGAZINE[$au['Magazin']] ?? $au['Magazin']) . ' ' . magazin_ausgabe_label($au['Magazin'], $au['Ausgabe'])) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="v-feld">
        <label for="f_treffer">In meiner Sammlung</label>
        <select id="f_treffer" name="treffer">
          <option value="">egal</option>
          <option value="ja"<?= $treffer === 'ja' ? ' selected' : '' ?>>nur Artikel mit Treffer</option>
          <option value="nein"<?= $treffer === 'nein' ? ' selected' : '' ?>>nur Artikel ohne Treffer</option>
        </select>
      </div>
      <div class="v-knoepfe ek-breit">
        <button class="btn save" type="submit"><?= icon('search') ?> Suchen</button>
        <a class="btn" href="zeitschriften.php">Zurücksetzen</a>
      </div>
    </form>
  </details>

  <?php if ($chips): ?>
    <ul class="ek-chips" aria-label="Aktive Filter">
      <?php foreach ($chips as [$text, $weg]): ?>
        <li><a class="chip" href="<?= $e(zs_href($weg)) ?>" title="Filter entfernen"><?= $e($text) ?> <?= icon('close', 'entfernen') ?></a></li>
      <?php endforeach; ?>
    </ul>
  <?php endif; ?>

  <div class="ek-sortwahl">
    <label for="f_sort">Sortieren nach</label>
    <select id="f_sort" data-sort>
      <?php foreach ($sortSpalten as $k => $lbl): foreach (['asc' => 'aufsteigend', 'desc' => 'absteigend'] as $d => $dl): ?>
        <option value="<?= $e($k . ':' . $d) ?>"<?= ($sort === $k && $dir === $d) ? ' selected' : '' ?>><?= $e($lbl . ' (' . $dl . ')') ?></option>
      <?php endforeach; endforeach; ?>
    </select>
  </div>

  <table class="zs-tabelle">
    <caption class="sr-only">Zeitschriftenartikel (<?= number_format($total, 0, ',', '.') ?>), Seite <?= $page ?> von <?= $pages ?></caption>
    <thead>
      <tr>
        <th scope="col" class="c-titel"><?= zs_sortlink('Titel', 'titel', $sort, $dir) ?></th>
        <th scope="col" class="c-rubrik"><?= zs_sortlink('Rubrik', 'rubrik', $sort, $dir) ?></th>
        <th scope="col" class="c-heft"><?= zs_sortlink('Ausgabe', 'ausgabe', $sort, $dir) ?></th>
        <th scope="col" class="c-seite">Seite</th>
        <th scope="col" class="c-autor">Autor</th>
        <th scope="col" class="c-slg">In der Sammlung</th>
      </tr>
    </thead>
    <tbody>
    <?php if (!$rows): ?>
      <tr class="leer"><td colspan="6" class="v-leer">
        <?php if ($total === 0 && !$chips): ?>Noch keine Artikel eingespielt (Importdatei in phpMyAdmin einspielen, siehe <code>tools/magazin_import.py</code>).
        <?php else: ?>Keine Artikel zu diesen Filtern. <a href="zeitschriften.php">Filter zurücksetzen</a><?php endif; ?>
      </td></tr>
    <?php endif; ?>
    <?php foreach ($rows as $r):
        $n = (int)$r['Objekte'];
        $seite = trim((string)($r['Startseite'] ?? ''));
        if ($seite === '0') $seite = ''; ?>
      <tr>
        <td class="c-titel">
          <?= $e($r['Titel']) ?>
          <span class="zs-meta"><?= $e(MAGAZIN_TYPEN[$r['Typ']] ?? $r['Typ']) ?><?= $r['Plattform'] ? ' · ' . $e($r['Plattform']) : '' ?></span>
        </td>
        <td class="c-rubrik"><?= $e($r['Rubrik']) ?></td>
        <td class="c-heft"><span class="zs-mag"><?= $e(MAGAZINE[$r['Magazin']] ?? $r['Magazin']) ?></span> <?= $e(magazin_ausgabe_label($r['Magazin'], $r['Ausgabe'])) ?>
          <?php if ($r['HeftObjekt']): ?><a class="zs-heft" href="view.php?id=<?= (int)$r['HeftObjekt'] ?>"><?= icon('book') ?> Heft vorhanden</a><?php endif; ?>
        </td>
        <td class="c-seite"><?= $e($seite) ?></td>
        <td class="c-autor"><?= $e($r['Autor']) ?></td>
        <td class="c-slg">
          <?php if ($n > 0): ?>
            <a href="view.php?id=<?= (int)$r['ErstesObjekt'] ?>"><?= icon('check') ?> <?= $n === 1 ? 'Ansehen' : $n . ' Einträge, erster' ?></a>
          <?php elseif (in_array($r['Typ'], ['spiel', 'hardware', 'offen'], true)): ?>
            <a class="zs-zu" href="magazin_pruefung.php?artikel=<?= (int)$r['ID'] ?>">Zuordnen</a>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>

  <?= admin_pagination($page, $pages, $listParams) ?>
  <?php endif; ?>
</main>
</body>
</html>
