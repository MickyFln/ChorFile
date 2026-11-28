# Chor-Archiv

Schlanke, responsive Web-Anwendung zur Verwaltung von Noten-PDFs, Übungs-Audios und weiteren Chor-Dateien (PHP 8.2+ & MySQL/MariaDB, ohne Build-Step).

## Voraussetzungen

- PHP 8.2 oder neuer mit den Extensions: `pdo`, `pdo_mysql`, `zip`, `fileinfo`, `mbstring`
- MySQL 8.0+ oder MariaDB 10.4+
- Apache mit `.htaccess`-Unterstützung (oder äquivalente Sperrregeln bei Nginx)
- Composer
- SMTP-Zugang für Einladungs- und Passwort-Reset-E-Mails

## Installation

1. **Abhängigkeiten installieren:**
   ```bash
   composer install --no-dev --optimize-autoloader
   ```

2. **Datenbank einrichten:**
   Das Schema aus `schema.sql` in MySQL/MariaDB importieren:
   ```bash
   mysql -u <db_user> -p < schema.sql
   ```

3. **Konfiguration anlegen:**
   `.env.example` nach `.env` kopieren und die Zugangsdaten für Datenbank, SMTP sowie `APP_URL` eintragen:
   ```bash
   cp .env.example .env
   ```

4. **Schreibrechte für den Dateiordner prüfen:**
   Der Webserver benötigt Schreibrechte auf `files/`. Der direkte Zugriff über HTTP ist durch `files/.htaccess` und die Root-`.htaccess` gesperrt.

5. **Ersten Administrator anlegen:**
   ```bash
   php seed_admin.php
   ```
   Alternativ direkt mit Einladungs-Mail:
   ```bash
   php seed_admin.php --email=admin@example.de --name="Chorleitung" --invite
   ```

## Hinweise zum Hosting

- **Upload-Limits:** Bei `mod_php` greifen die Einstellungen in `.htaccess`, bei PHP-FPM/CGI die `.user.ini`. Das effektive Limit in der App ist automatisch das Minimum aus `MAX_UPLOAD_MB` (`.env`) und den PHP-Serverlimits.
- **Sicherheit:** Nach dem Deployment kurz prüfen, ob `https://deine-domain/.env` und `https://deine-domain/files/` mit `403 Forbidden` blockiert werden.
- **Benutzer-Anonymisierung:** Deaktivierte Benutzer können in `users.php` unwiderruflich anonymisiert werden (E-Mail und Name werden geleert). Hochgeladene Dateien und angelegte Lieder bleiben dabei erhalten.

## Lizenz

Dieses Projekt steht unter der [MIT-Lizenz](LICENSE) – © 2026 Flurin Noller.
