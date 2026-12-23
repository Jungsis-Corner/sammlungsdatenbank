<?php
declare(strict_types=1);

// museum/start.php – Einstieg in den Museum-Modus (QR-Code, installierte Museums-App): Gast-Session mit Museum-Flag.
require_once __DIR__ . '/../inc_errors.php';
require_once __DIR__ . '/../boot.php';                // gemeinsame Session-Konfiguration
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../inc_guest.php';

header('X-Robots-Tag: noindex, nofollow');

// Admins behalten ihre Anmeldung und landen in der normalen Ansicht
if (!empty($_SESSION['logged_in']) && empty($_SESSION['is_guest'])) {
    header('Location: /sammlung/index.php');
    exit;
}

// Nur beim ersten Start dieser Sitzung anmelden (neue Sitzungs-ID, Zähler), nicht bei jedem Öffnen der installierten App
if (empty($_SESSION['museum_mode'])) {
    start_guest_session('museum_pwa');
    $_SESSION['museum_mode'] = true;
}

header('Location: /sammlung/index.php?museum=1');
exit;
