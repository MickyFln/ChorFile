# Chor-Archiv

Schlanke, responsive Web-Anwendung zur Verwaltung von Noten-PDFs, Übungs-Audios und weiteren Chor-Dateien – umgesetzt mit modernem PHP 8.2+ (inkl. PHP 8.5), MySQL/MariaDB, lokal gebautem Tailwind CSS (Theming via CSS-Variablen) und lokal ausgeliefertem Alpine.js – ohne externe CDNs und mit strikter Content-Security-Policy.

## Features

- **Lieder & Varianten:** Mehrere Varianten pro Lied (z. B. `SATB`, `SSAA`, `C-Dur`) mit eigenem Arrangeur und Standard-Variante (`★`). Echtzeit-Suche über Titel, Interpret, Arrangeur, Variantenname und Tags sowie klickbare Tag-Filter.
- **Dateiverwaltung & Downloads:** Geschützter Speicherort (`files/`), konfigurierbare Dateiendungen & Größenlimits, automatische Suffix-Vergabe (`_2`, `_3`) bei Namenskollisionen, Einzel-Downloads, Varianten-ZIP sowie Gesamt-ZIP aller Varianten mit Unterordnern. Optionaler **Teilen-Button (Web Share API)** für Mobilgeräte und Tablets.
- **Benutzer & Rechte:** Einladungs- (7 Tage) und Passwort-Reset-Links (60 Minuten) per E-Mail, „Angemeldet bleiben“ (30 Tage Inaktivität, Multi-Device mit Token-Rotation), Echtzeit-Benutzersuche, DSGVO-Anonymisierung deaktivierter Konten sowie 4 granulare Rechte:
  - `can_manage_files` – Dateien hochladen, umbenennen und löschen
  - `can_add_songs` – Lieder und Varianten anlegen, bearbeiten und löschen
  - `can_manage_users` – Benutzer verwalten, aktivieren/deaktivieren und anonymisieren
  - `can_manage_settings` – Chorname, Branding, Theme-Farbe und Einstellungen verwalten
- **Branding & Einstellungen (`/settings`):** Dynamischer Chorname (auch als E-Mail-Absendername), Logo (Header & Login-Seite), Favicon (mit automatischem Logo-Fallback), wählbare **Theme-Farbe** (8 Presets + freier Color-Picker für UI & E-Mails) und Web-Share-Schalter.
- **Mehrsprachigkeit (i18n):** Sprachdateien unter `lang/` (`de`, `en` – weitere Sprachen ohne Code-Änderung ergänzbar), Fallback-Kette `Benutzer → Cookie → Browser → en` und Sprachschalter-Dropdown im Header.

## Projektstruktur

```text
├── index.php            # Front-Controller & Routenregistrierung
├── .htaccess            # Rewrite auf index.php & Schutz interner Verzeichnisse
├── .user.ini            # PHP-Upload-Limits für PHP-FPM/CGI
├── schema.sql           # Datenbankschema für Neuinstallationen
├── seed_admin.php       # CLI-Skript zum Anlegen des ersten Administrators
├── lang/                # Sprachdateien (en.php, de.php)
├── templates/           # HTML-Views (login, reset, songs, users, settings)
├── resources/css/       # Tailwind-CSS-Quelldatei (app.css)
├── assets/              # Gebautes CSS (app.css), Frontend-JS (app.js, lang-switch.js), lokales Alpine.js (vendor/) & Branding (branding/)
├── files/               # Geschützte Chor-Dateien (kein direkter HTTP-Zugriff)
└── src/
    ├── Core/            # App, Router, Request, Response, ApiException
    ├── Service/         # Auth, Settings, I18n, Mailer, FileStorage
    ├── Controller/      # Auth, Pages, Songs/Variants, Files, Users, Settings, Download
    └── View/            # Layout (Header, Branding, Theme-Config, Footer)
```

## Voraussetzungen

- PHP 8.2+ (getestet bis PHP 8.5) mit den Extensions `pdo`, `pdo_mysql`, `zip`, `fileinfo`, `mbstring`
- MySQL 8.0+ oder MariaDB 10.4+
- Apache mit `mod_rewrite` und `.htaccess`-Unterstützung
- Composer
- SMTP-Zugang für Einladungs- und Passwort-Reset-E-Mails

## Installation

1. **Abhängigkeiten & Autoloader installieren:**
   ```bash
   composer install --no-dev --optimize-autoloader
   ```
2. **Datenbank einrichten:**
   ```bash
   mysql -u <db_user> -p < schema.sql
   ```
3. **Konfiguration anlegen:**
   `.env.example` nach `.env` kopieren und Datenbank-, SMTP-Daten sowie `APP_URL` eintragen.
4. **Schreibrechte prüfen:**
   Der Webserver benötigt Schreibrechte auf `files/` und `assets/branding/`.
5. **Ersten Administrator anlegen:**
   ```bash
   php seed_admin.php
   ```
   Alternativ direkt mit Einladungs-Mail:
   ```bash
   php seed_admin.php --email=admin@example.de --name="Chorleitung" --invite
   ```

## Update auf dem Server

```bash
git pull && composer install --no-dev --optimize-autoloader
```

## Frontend-Assets neu bauen (nur bei Entwicklung)

Die gebauten Assets (`assets/app.css` und `assets/vendor/alpine.min.js`) liegen fertig im Repository, sodass auf dem Webserver **kein Node.js** benötigt wird. Nach Änderungen an Tailwind-Klassen oder bei einem Alpine-Update lokal neu bauen:

```bash
npm install && npm run build
```

## Datenschutz & Hosting-Hinweise

- **Cookies:** Die Anwendung nutzt ausschließlich technisch notwendige Cookies (`CHORSID` für Session/CSRF, optional `CHORREM` bei „Angemeldet bleiben“ und `lang` für die gewählte Sprache) – kein Tracking, kein Analytics.
- **Upload-Limits:** Bei `mod_php` greifen die Einstellungen in `.htaccess`, bei PHP-FPM/CGI die `.user.ini`. Das effektive Limit ist das Minimum aus `MAX_UPLOAD_MB` (`.env`) und den Server-Limits.
- **Schutzprüfung:** Nach dem Deployment kurz prüfen, dass `/.env`, `/files/`, `/src/`, `/templates/` und `/lang/` mit `403 Forbidden` blockiert werden.

## Lizenz

Dieses Projekt steht unter der [MIT-Lizenz](LICENSE) – © 2026 Flurin Noller.
