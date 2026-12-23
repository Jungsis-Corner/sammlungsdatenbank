<?php
// magazin_pruefung.php — Zeitschriftenindex: Abgleich starten, Vorschläge bestätigen/ablehnen, Artikel von Hand zuordnen. Nur für Admins.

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

const PRUEFUNG_PRO_SEITE = 50;

/* =================== Aktionen (POST mit CSRF) =================== */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_post_csrf();
    $aktion = (string)($_POST['action'] ?? '');
    $zurueck = safe_back_url($_POST['back'] ?? null, 'magazin_pruefung.php');
    try {
        if ($aktion === 'abgleich') {
            $z = magazin_abgleich($conn);
            flash_set('Abgleich fertig: ' . $z['automatisch'] . ' automatische und ' . $z['vorschlag'] . ' vorgeschlagene Verknüpfungen neu, '
                . $z['hefte_zugeordnet'] . ' Hefte zugeordnet (' . $z['hefte_neu'] . ' neue Hefte, ' . $z['norm'] . ' Titel normalisiert).', 'success');
        } elseif ($aktion === 'entscheiden' && preg_match('/^(bestaetigt|abgelehnt|vorschlag):(\d+):(\d+)$/', (string)($_POST['e'] ?? ''), $m)) {
            $status = $m[1]; $sid = (int)$m[2]; $aid = (int)$m[3];
            $st = $conn->prepare('UPDATE `Sammlung_Artikel` SET `Status` = ? WHERE `SammlungID` = ? AND `ArtikelID` = ?');
            $st->bind_param('sii', $status, $sid, $aid);
            $st->execute();
            flash_set(['bestaetigt' => 'Verknüpfung bestätigt.', 'abgelehnt' => 'Vorschlag abgelehnt.', 'vorschlag' => 'Zurück auf „Vorschlag“ gesetzt.'][$status], 'success');
        } elseif ($aktion === 'zuordnen') {
            $aid = (int)($_POST['artikel'] ?? 0);
            $sid = (int)($_POST['sammlung_id'] ?? 0);
            $ok = false;
            if ($aid > 0 && $sid > 0) {
                $c = $conn->prepare('SELECT (SELECT COUNT(*) FROM `Magazin_Artikel` WHERE `ID` = ?) + (SELECT COUNT(*) FROM `Sammlung` WHERE `ID` = ?)');
                $c->bind_param('ii', $aid, $sid);
                $c->execute();
                $ok = ((int)$c->get_result()->fetch_row()[0] === 2);
            }
            if ($ok) {
                $st = $conn->prepare("INSERT INTO `Sammlung_Artikel` (`SammlungID`, `ArtikelID`, `Status`, `Trefferwert`) VALUES (?, ?, 'bestaetigt', 100)
                                      ON DUPLICATE KEY UPDATE `Status` = 'bestaetigt'");
                $st->bind_param('ii', $sid, $aid);
                $st->execute();
                flash_set('Artikel dem Eintrag zugeordnet.', 'success');
            } else {
                flash_set('Bitte einen Eintrag der Sammlung aus der Vorschlagsliste wählen.', 'error');
            }
        } else {
            flash_set('Ungültige Anfrage.', 'error');
        }
    } catch (mysqli_sql_exception $ex) {
        error_log('magazin_pruefung.php: ' . $ex->getMessage());
        flash_set('Die Aktion konnte nicht ausgeführt werden (Zeitschriftenindex eingerichtet?).', 'error');
    }
    header('Location: ' . $zurueck);
    exit;
}

/* =================== Anzeige =================== */
$e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$artikelId = (int)($_GET['artikel'] ?? 0);
$status    = (string)($_GET['status'] ?? 'vorschlag');
$magazin   = (string)($_GET['magazin'] ?? '');
$q         = trim(mb_substr((string)($_GET['q'] ?? ''), 0, 100));
if (!isset(MAGAZIN_STATUS[$status])) $status = 'vorschlag';
if (!isset(MAGAZINE[$magazin])) $magazin = '';
$self = 'magazin_pruefung.php' . ($_GET ? '?' . http_build_query($_GET) : '');

$fehler = false; $zahlen = []; $rows = []; $total = 0; $page = 1; $pages = 1; $artikel = null; $verknuepft = [];
try {
    if ($artikelId > 0) {
        /* ----- Einzelner Artikel: bisherige Verknüpfungen und Zuordnung von Hand ----- */
        $st = $conn->prepare('SELECT * FROM `Magazin_Artikel` WHERE `ID` = ?');
        $st->bind_param('i', $artikelId); $st->execute();
        $artikel = $st->get_result()->fetch_assoc();
        if (!$artikel) { error_page(404, 'Nicht gefunden', 'Diesen Artikel gibt es nicht.', 'zeitschriften.php', 'Zu den Zeitschriften'); }
        $st = $conn->prepare('SELECT sa.`SammlungID`, sa.`Status`, sa.`Trefferwert`, S.`Bezeichnung`, S.`Jahr`, S.`Seriennummer`, K.`Kategorie` AS KategorieName
                                FROM `Sammlung_Artikel` sa JOIN `Sammlung` S ON S.`ID` = sa.`SammlungID` LEFT JOIN `Kategorie` K ON K.`ID` = S.`Kategorie`
                               WHERE sa.`ArtikelID` = ? ORDER BY sa.`Status`, S.`Bezeichnung`');
        $st->bind_param('i', $artikelId); $st->execute();
        $verknuepft = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    } else {
        /* ----- Liste der Verknüpfungen eines Status ----- */
        foreach ($conn->query('SELECT `Status`, COUNT(*) FROM `Sammlung_Artikel` GROUP BY `Status`')->fetch_all() as [$s, $n]) { $zahlen[$s] = (int)$n; }
        $where = ['sa.`Status` = ?']; $args = [$status]; $types = 's';
        if ($magazin !== '') { $where[] = 'a.`Magazin` = ?'; $args[] = $magazin; $types .= 's'; }
        foreach (preg_split('/\s+/u', $q, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $wort) {
            $where[] = '(a.`Titel` LIKE ? OR S.`Bezeichnung` LIKE ?)';
            $like = '%' . like_escape($wort) . '%';
            array_push($args, $like, $like); $types .= 'ss';
        }
        $from = 'FROM `Sammlung_Artikel` sa JOIN `Magazin_Artikel` a ON a.`ID` = sa.`ArtikelID` JOIN `Sammlung` S ON S.`ID` = sa.`SammlungID`
                 LEFT JOIN `Kategorie` K ON K.`ID` = S.`Kategorie` WHERE ' . implode(' AND ', $where);
        $st = $conn->prepare("SELECT COUNT(*) $from"); $st->bind_param($types, ...$args); $st->execute();
        $total = (int)$st->get_result()->fetch_row()[0];
        $pages = max(1, (int)ceil($total / PRUEFUNG_PRO_SEITE));
        $page  = min(max(1, (int)($_GET['page'] ?? 1)), $pages);
        $st = $conn->prepare("SELECT sa.`SammlungID`, sa.`ArtikelID`, sa.`Trefferwert`, a.`Magazin`, a.`Titel`, a.`Rubrik`, a.`Typ`, a.`Plattform`, a.`Ausgabe`, a.`NurPruefung`,
                                     S.`Bezeichnung`, S.`Jahr`, S.`Seriennummer`, K.`Kategorie` AS KategorieName
                              $from ORDER BY sa.`Trefferwert` DESC, a.`Titel`, a.`ID` LIMIT " . PRUEFUNG_PRO_SEITE . ' OFFSET ' . (($page - 1) * PRUEFUNG_PRO_SEITE));
        $st->bind_param($types, ...$args); $st->execute();
        $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    }
} catch (mysqli_sql_exception $ex) {
    error_log('magazin_pruefung.php: ' . $ex->getMessage());
    $fehler = true;
}
$listParams = $_GET; unset($listParams['page']);

/** Zeile unter dem Namen eines Sammlungseintrags: Kategorie, Jahr, Seriennummer und ID (damit gleich benannte Einträge unterscheidbar sind). */
function pruef_objekt_info(array $r): string {
    $teile = [];
    if (trim((string)($r['KategorieName'] ?? '')) !== '') $teile[] = (string)$r['KategorieName'];
    if ((int)($r['Jahr'] ?? 0) > 0) $teile[] = (string)(int)$r['Jahr'];
    if (trim((string)($r['Seriennummer'] ?? '')) !== '') $teile[] = 'SN: ' . trim((string)$r['Seriennummer']);
    $teile[] = '#' . (int)$r['SammlungID'];
    return htmlspecialchars(implode(' · ', $teile), ENT_QUOTES, 'UTF-8');
}

/** Knopf einer Entscheidung (Formular je Knopf, POST mit CSRF). */
function pruef_knopf(string $wert, string $text, string $icon, string $klasse, string $back): string {
    $h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    return '<form method="post" class="zp-aktion">' . csrf_field() . '<input type="hidden" name="action" value="entscheiden"><input type="hidden" name="back" value="' . $h($back) . '">'
         . '<button type="submit" class="btn ' . $klasse . '" name="e" value="' . $h($wert) . '">' . icon($icon) . ' ' . $h($text) . '</button></form>';
}
?>
<!DOCTYPE html>
<html lang="de">
<head>
  <?php $page_title = 'Zeitschriften prüfen'; include __DIR__ . '/inc_head_admin.php'; ?>
  <script src="/sammlung/assets/typeahead.js?v=4" defer></script>
  <script src="/sammlung/assets/zeitschriften.js?v=1" defer></script>
  <link rel="stylesheet" href="/sammlung/assets/einkauf.css?v=2">
  <link rel="stylesheet" href="/sammlung/assets/zeitschriften.css?v=2">
  <link rel="stylesheet" href="/sammlung/assets/typeahead.css?v=1">
</head>
<body class="admin-page einkauf-page">
<?= admin_header([['Zeitschriften', 'zeitschriften.php'], ['Abgleich und Prüfung', '']], null, false) ?>

<main id="inhalt" tabindex="-1">
  <h1>Zeitschriften: Abgleich und Prüfung</h1>
  <?= admin_flash() ?>

  <?php if ($fehler): ?>
    <div class="msg-box error" role="alert">Der Zeitschriftenindex ist noch nicht eingerichtet (Migration <code>2026-12-11_01_magazin_artikel.sql</code> einspielen).</div>

  <?php elseif ($artikel): ?>
    <section class="v-karte" aria-labelledby="azTitel">
      <h2 id="azTitel"><?= $e($artikel['Titel']) ?></h2>
      <p class="v-unter"><?= $e(MAGAZINE[$artikel['Magazin']] ?? $artikel['Magazin']) ?> <?= $e(magazin_ausgabe_label($artikel['Magazin'], $artikel['Ausgabe'])) ?>
        · <?= $e($artikel['Rubrik']) ?> · <?= $e(MAGAZIN_TYPEN[$artikel['Typ']] ?? $artikel['Typ']) ?><?= $artikel['Plattform'] ? ' · ' . $e($artikel['Plattform']) : '' ?></p>
    </section>

    <section class="v-karte" aria-labelledby="vkTitel">
      <h2 id="vkTitel">Bisherige Verknüpfungen</h2>
      <?php if (!$verknuepft): ?>
        <p class="v-unter">Noch keine.</p>
      <?php else: ?>
        <table class="zs-tabelle">
          <caption class="sr-only">Verknüpfungen dieses Artikels</caption>
          <thead><tr><th scope="col" class="c-titel">Eintrag</th><th scope="col" class="c-rubrik">Status</th><th scope="col" class="c-slg">Aktion</th></tr></thead>
          <tbody>
          <?php foreach ($verknuepft as $v): $sid = (int)$v['SammlungID']; ?>
            <tr>
              <td class="c-titel"><a href="view.php?id=<?= $sid ?>"><?= $e($v['Bezeichnung']) ?></a><span class="zs-meta"><?= pruef_objekt_info($v) ?></span></td>
              <td class="c-rubrik"><?= $e(MAGAZIN_STATUS[$v['Status']] ?? $v['Status']) ?> <span class="zp-wert"><?= (int)$v['Trefferwert'] ?> %</span></td>
              <td class="c-slg">
                <?php if ($v['Status'] !== 'bestaetigt') echo pruef_knopf('bestaetigt:' . $sid . ':' . $artikelId, 'Bestätigen', 'check', 'save', $self); ?>
                <?php if ($v['Status'] !== 'abgelehnt')  echo pruef_knopf('abgelehnt:' . $sid . ':' . $artikelId, 'Ablehnen', 'close', 'delete', $self); ?>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      <?php endif; ?>
    </section>

    <section class="v-karte" aria-labelledby="zuTitel">
      <h2 id="zuTitel">Von Hand zuordnen</h2>
      <form method="post" class="zp-zuordnen">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="zuordnen">
        <input type="hidden" name="artikel" value="<?= $artikelId ?>">
        <input type="hidden" name="back" value="<?= $e($self) ?>">
        <div class="v-feld">
          <label for="zp_sammlung">Eintrag der Sammlung</label>
          <input type="text" id="zp_sammlung" placeholder="Tippen zum Suchen …" autocomplete="off" data-ta="sammlung" data-ta-hidden="zp_sid">
          <input type="hidden" id="zp_sid" name="sammlung_id" value="">
        </div>
        <div class="v-knoepfe">
          <button type="submit" class="btn save"><?= icon('plus') ?> Zuordnen</button>
          <a class="btn" href="zeitschriften.php">Zurück zur Übersicht</a>
        </div>
      </form>
    </section>

  <?php else: ?>
    <section class="v-karte" aria-labelledby="abTitel">
      <h2 id="abTitel">Abgleich mit der Sammlung</h2>
      <p>Vergleicht alle Artikel mit den Bezeichnungen der Sammlung und ordnet die Hefte zu. Es werden nur <strong>neue</strong> Verknüpfungen angelegt;
         bestätigte und abgelehnte Entscheidungen bleiben unverändert. Nach jedem neuen Import und nach neuen Einträgen in der Sammlung erneut starten.</p>
      <form method="post" class="v-knoepfe">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="abgleich">
        <input type="hidden" name="back" value="<?= $e($self) ?>">
        <button type="submit" class="btn save"><?= icon('flash') ?> Abgleich starten</button>
      </form>
    </section>

    <ul class="zp-zahlen" aria-label="Verknüpfungen nach Status">
      <?php foreach (MAGAZIN_STATUS as $k => $n): ?>
        <li><a href="magazin_pruefung.php?status=<?= $e($k) ?>"<?= $status === $k ? ' aria-current="true"' : '' ?>><?= $e($n) ?>: <?= number_format((int)($zahlen[$k] ?? 0), 0, ',', '.') ?></a></li>
      <?php endforeach; ?>
    </ul>

    <form method="get" class="v-suche" action="magazin_pruefung.php" role="search">
      <input type="hidden" name="status" value="<?= $e($status) ?>">
      <label class="sr-only" for="zp_q">Suche</label>
      <input type="search" id="zp_q" name="q" value="<?= $e($q) ?>" placeholder="Artikel oder Eintrag …" autocomplete="off">
      <label class="sr-only" for="zp_mag">Magazin</label>
      <select id="zp_mag" name="magazin">
        <option value="">alle Magazine</option>
        <?php foreach (MAGAZINE as $k => $n): ?><option value="<?= $e($k) ?>"<?= $magazin === $k ? ' selected' : '' ?>><?= $e($n) ?></option><?php endforeach; ?>
      </select>
      <button type="submit" class="btn"><?= icon('search') ?> Suchen</button>
    </form>

    <h2>Verknüpfungen mit Status „<?= $e(MAGAZIN_STATUS[$status]) ?>“: <?= number_format($total, 0, ',', '.') ?></h2>
    <table class="zs-tabelle">
      <caption class="sr-only">Verknüpfungen mit Status <?= $e(MAGAZIN_STATUS[$status]) ?> (<?= number_format($total, 0, ',', '.') ?>), Seite <?= $page ?> von <?= $pages ?></caption>
      <thead>
        <tr>
          <th scope="col" class="c-titel">Artikel</th>
          <th scope="col" class="c-rubrik">Eintrag in der Sammlung</th>
          <th scope="col" class="c-seite">Treffer</th>
          <th scope="col" class="c-slg">Entscheidung</th>
        </tr>
      </thead>
      <tbody>
      <?php if (!$rows): ?>
        <tr class="leer"><td colspan="4" class="v-leer">Keine Verknüpfungen mit diesem Status.</td></tr>
      <?php endif; ?>
      <?php foreach ($rows as $r): $sid = (int)$r['SammlungID']; $aid = (int)$r['ArtikelID']; ?>
        <tr>
          <td class="c-titel">
            <a href="magazin_pruefung.php?artikel=<?= $aid ?>"><?= $e($r['Titel']) ?></a>
            <span class="zs-meta"><?= $e(MAGAZINE[$r['Magazin']] ?? $r['Magazin']) ?> <?= $e(magazin_ausgabe_label($r['Magazin'], $r['Ausgabe'])) ?> · <?= $e($r['Rubrik']) ?> · <?= $e(MAGAZIN_TYPEN[$r['Typ']] ?? $r['Typ']) ?><?= $r['Plattform'] ? ' · ' . $e($r['Plattform']) : '' ?><?= (int)$r['NurPruefung'] === 1 ? ' · Serie/Sammelartikel' : '' ?></span>
          </td>
          <td class="c-rubrik"><a href="view.php?id=<?= $sid ?>"><?= $e($r['Bezeichnung']) ?></a><span class="zs-meta"><?= pruef_objekt_info($r) ?></span></td>
          <td class="c-seite"><span class="zp-wert"><?= (int)$r['Trefferwert'] ?> %</span></td>
          <td class="c-slg">
            <?php if ($status !== 'bestaetigt') echo pruef_knopf('bestaetigt:' . $sid . ':' . $aid, 'Bestätigen', 'check', 'save', $self); ?>
            <?php if ($status !== 'abgelehnt')  echo pruef_knopf('abgelehnt:' . $sid . ':' . $aid, 'Ablehnen', 'close', 'delete', $self); ?>
            <?php if ($status === 'abgelehnt')  echo pruef_knopf('vorschlag:' . $sid . ':' . $aid, 'Zurücksetzen', 'back', '', $self); ?>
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
