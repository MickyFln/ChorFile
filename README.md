# Chor-Archiv

Schlanke, responsive Web-Anwendung zur Verwaltung von Noten-PDFs, Übungs-Audios und weiteren Chor-Dateien (PHP 8.2+ & MySQL/MariaDB, ohne Build-Step).

## Features

- **Lieder & Varianten (`song_variants`):** Mehrere Varianten pro Lied (z. B. SATB, SSAA, C-Dur) mit eigenem Arrangeur, Standard-Variante (`★`), Live-Suche über alle Felder, Tag-Filter, Einzel- & ZIP-Downloads (pro Variante oder alle Varianten in Unterordnern).
- **Benutzer & Rechte:** Einladungs- & Passwort-Reset-Flow per E-Mail, „Angemeldet bleiben“ (30 Tage Inaktivität, pro Gerät), granulare Rechte (`can_manage_files`, `can_add_songs`, `can_manage_users`, `can_manage_settings`), Benutzersuche und DSGVO-Anonymisierung.
- **Branding & Einstellungen (`/settings`):** Dynamischer Chorname (inkl. E-Mail-Absender), Logo & Favicon (mit automatischem Logo-Fallback) sowie optionaler Teilen-Button (Web Share API).
- **Mehrsprachigkeit (i18n):** Sprachdateien unter `lang/` (`de`, `en` – erweiterbar ohne Code-Änderung), Fallback-Kette `User → Cookie → Browser → en`, Sprachschalter-Dropdown im Header.

## Voraussetzungen

- PHP 8.2+ (inkl. PHP 8.5) mit Extensions: `pdo`, `pdo_mysql`, `zip`, `fileinfo`, `mbstring`
- MySQL 8.0+ oder MariaDB 10.4+
- Apache mit `mod_rewrite` und `.htaccess`-Unterstützung
- Composer
- SMTP-Zugang für Einladungs- und Passwort-Reset-E-Mails

## Neuinstallation

1. **Abhängigkeiten & Autoloader installieren:**
   ```bash
   composer install --no-dev --optimize-autoloader
   ```
2. **Datenbank einrichten:**
   ```bash
   mysql -u <db_user> -p < schema.sql
   ```
3. **Konfiguration anlegen:**
   `.env.example` nach `.env` kopieren und Zugangsdaten sowie `APP_URL` eintragen.
4. **Schreibrechte prüfen:**
   Der Webserver benötigt Schreibrechte auf `files/` und `assets/branding/`.
5. **Ersten Administrator anlegen:**
   ```bash
   php seed_admin.php
   ```

## Update einer bestehenden Installation

1. Code aktualisieren (`git pull`) und Autoloader neu erzeugen (`composer dump-autoload --optimize`).
2. `migration_01_update.sql` einmalig in der bestehenden Datenbank ausführen (migriert Lieder & Dateien nicht-destruktiv auf `song_variants`).
3. Optional `SMTP_FROM_NAME` aus `.env` entfernen (wird nun über `choir_name` in `/settings` gesteuert).

## Lizenz

Dieses Projekt steht unter der [MIT-Lizenz](LICENSE) – © 2026 Flurin Noller.
