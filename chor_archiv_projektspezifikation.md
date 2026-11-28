# Projektspezifikation: Chor-Dateiverwaltung (PHP & MySQL)

## 1. Projektziel
Entwicklung einer schlanken, responsiven Web-Anwendung zur Dateiverwaltung (Noten-PDFs, Übungs-Audios etc.) für einen Chor. Die Anwendung ist passwortgeschützt, bietet eine Benutzerverwaltung mit E-Mail-Login, Passwort-Reset-Flow und granularen Rechten, eine Echtzeit-Suche nach Liedern sowie Einzel- und ZIP-Downloads.

---

## 2. Tech-Stack & Rahmenbedingungen
- **Backend:** PHP 8.2+ (ohne schweres Framework, saubere modulare Struktur)
- **Datenbank:** MySQL / MariaDB über **PDO** (zwingend mit Prepared Statements)
- **E-Mail-Versand:** **PHPMailer** (via Composer) über SMTP (konfigurierbar via `.env`)
- **ZIP-Erstellung:** Native PHP-Klasse `ZipArchive`
- **Frontend:** Responsives HTML5 + Tailwind CSS (via CDN) + Vanilla JavaScript (oder Alpine.js) – kein Node.js-Build-Step erforderlich
- **Konfiguration:** `.env`-Datei (über `vlucas/phpdotenv` oder eigenen schlanken `.env`-Parser)

---

## 3. Konfiguration (`.env.example`)
Folgende Parameter müssen über die `.env` steuerbar sein:

```env
APP_URL="https://chor.example.de"

# Datenbank
DB_HOST="localhost"
DB_NAME="chor_archiv"
DB_USER="db_user"
DB_PASS="db_pass"

# SMTP für Passwort-Reset & Einladungen
SMTP_HOST="smtp.example.de"
SMTP_PORT=587
SMTP_USER="noreply@example.de"
SMTP_PASS="smtp_pass"
SMTP_FROM_EMAIL="noreply@example.de"
SMTP_FROM_NAME="Chor-Archiv"

# Upload-Regeln (Kommagetrennte Endungen ohne Punkt, Kleinschreibung)
ALLOWED_EXTENSIONS="pdf,mp3,wav,m4a,ogg,mscz,xml,musicxml,mid"
MAX_UPLOAD_MB=50
```

---

## 4. Rollen- & Rechtekonzept
Es gibt keine Selbstregistrierung. Neue Nutzer werden von jemandem mit dem Recht `can_manage_users` angelegt und erhalten automatisch eine E-Mail mit einem Link zum Setzen ihres Passworts.

Jeder eingeloggte, aktive Nutzer darf:
- Lieder suchen und einsehen
- Einzelne Dateien herunterladen
- Alle Dateien eines Liedes gebündelt als ZIP herunterladen

Zusätzliche granulare Berechtigungen (als Boolean-Flags pro User in der Datenbank):
1. **`can_manage_files`**: Darf Dateien zu Liedern hinzufügen, umbenennen (Anzeigename) und löschen.
2. **`can_add_songs`**: Darf neue Lieder anlegen sowie bestehende Lieder (Metadaten) bearbeiten und löschen.
3. **`can_manage_users`**: Darf neue Benutzer anlegen, Berechtigungen ändern, Benutzer aktivieren/deaktivieren und Passwort-Reset-Links auslösen.

**Wichtige Sicherheitsregeln:**
- Berechtigungen müssen bei jeder schreibenden API-Anfrage **frisch aus der Datenbank** geprüft werden (nicht nur aus der Session lesen).
- Ein Nutzer mit `can_manage_users` darf sich nicht selbst deaktivieren oder sich selbst das Recht `can_manage_users` entziehen.
- Das Passwort-Reset-Formular gibt immer eine neutrale Meldung aus (*„Falls die E-Mail-Adresse existiert, wurde ein Link gesendet.“*), um User-Enumeration zu verhindern.
- Reset-Tokens werden mit `random_bytes(32)` erzeugt, aber **nur als SHA-256-Hash** in der Datenbank gespeichert (Gültigkeit: 60 Minuten, einmalig verwendbar).

---

## 5. Datenbankschema (`schema.sql`)

```sql
CREATE DATABASE IF NOT EXISTS chor_archiv
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE chor_archiv;

CREATE TABLE users (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    email VARCHAR(255) NOT NULL UNIQUE,
    name VARCHAR(150) DEFAULT NULL,
    password_hash VARCHAR(255) DEFAULT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    can_manage_files TINYINT(1) NOT NULL DEFAULT 0,
    can_add_songs TINYINT(1) NOT NULL DEFAULT 0,
    can_manage_users TINYINT(1) NOT NULL DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE password_resets (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id INT UNSIGNED NOT NULL,
    token_hash CHAR(64) NOT NULL, -- SHA-256 Hash des Klartext-Tokens
    expires_at DATETIME NOT NULL,
    used_at DATETIME DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_token_hash (token_hash),
    CONSTRAINT fk_reset_user
        FOREIGN KEY (user_id) REFERENCES users(id)
        ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE songs (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    title VARCHAR(255) NOT NULL,
    artist VARCHAR(255) DEFAULT NULL,
    arranger VARCHAR(255) DEFAULT NULL,
    tags VARCHAR(255) DEFAULT NULL, -- Kommagetrennte Tags, z.B. "Konzert 2024, Weihnachten"
    created_by INT UNSIGNED DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_title (title),
    CONSTRAINT fk_song_creator
        FOREIGN KEY (created_by) REFERENCES users(id)
        ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE files (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    song_id INT UNSIGNED NOT NULL,
    display_name VARCHAR(255) NOT NULL,
    original_filename VARCHAR(255) NOT NULL, -- Eindeutig pro Lied (ggf. mit _2, _3 Suffix)
    stored_filename VARCHAR(64) NOT NULL,    -- UUID + Endung auf dem Dateisystem
    mime_type VARCHAR(100) NOT NULL,
    file_size INT UNSIGNED NOT NULL,
    uploaded_by INT UNSIGNED DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_song_filename (song_id, original_filename),
    CONSTRAINT fk_file_song
        FOREIGN KEY (song_id) REFERENCES songs(id)
        ON DELETE CASCADE,
    CONSTRAINT fk_file_uploader
        FOREIGN KEY (uploaded_by) REFERENCES users(id)
        ON DELETE SET NULL
) ENGINE=InnoDB;
```

---

## 6. Dateihandling & Namenskollisionen
- **Geschützter Speicherort:** Hochgeladene Dateien werden in `/uploads/` unter einem zufälligen Dateinamen (UUID + Dateiendung) gespeichert. Der direkte Zugriff auf `/uploads/` und `.env` wird über `.htaccess` (`Require all denied` / `RedirectMatch 403`) blockiert.
- **Erlaubte Formate:** Beim Upload wird die Dateiendung gegen `ALLOWED_EXTENSIONS` aus der `.env` geprüft sowie die Dateigröße gegen `MAX_UPLOAD_MB`.
- **Automatische Suffix-Vergabe bei doppelten Dateinamen:**
  - Existiert für dieselbe `song_id` bereits eine Datei mit demselben `original_filename` (z. B. `Sopran.pdf`), hängt das Backend automatisch einen Zähler vor der Dateiendung an: `Sopran_2.pdf`, `Sopran_3.pdf` usw.
  - Dadurch sind Dateinamen pro Lied immer eindeutig und es gibt keine Überschreibungen beim ZIP-Export.
- **Downloads (`download.php`):**
  - Nur für eingeloggte Nutzer zugänglich.
  - `?file_id={id}`: Streamt die einzelne Datei mit `Content-Disposition: attachment; filename="<original_filename>"`.
  - `?song_id={id}&zip=1`: Packt alle Dateien des Liedes mit `ZipArchive` in eine temporäre ZIP-Datei (unter Verwendung von `original_filename`), sendet sie als `<Liedtitel>.zip` und löscht die temporäre Datei sofort danach.

---

## 7. Projektstruktur

```text
/
├── .env                  # Konfiguration (nicht in Git)
├── .env.example          # Vorlage
├── .htaccess             # Sperrt /uploads/, .env, composer.* & setzt PHP-Upload-Limits
├── composer.json         # phpmailer/phpmailer, vlucas/phpdotenv
├── schema.sql            # Datenbankstruktur
├── seed_admin.php        # CLI-Skript zum Anlegen des ersten Admin-Users
├── src/
│   ├── bootstrap.php     # Lädt .env, Session (HttpOnly, SameSite=Lax), CSRF-Helper
│   ├── db.php            # PDO-Verbindung
│   ├── auth.php          # Login, Logout, Rechteprüfung, Token-Generierung
│   └── mailer.php        # PHPMailer-Wrapper für Passwort-Reset-Mails
├── public/               # Webroot (alternativ alles im Root mit .htaccess-Schutz)
│   ├── index.php         # Login-Screen oder Hauptansicht (Liederliste & Suche)
│   ├── reset.php         # Passwort-vergessen-Anfrage & neues Passwort setzen (?token=...)
│   ├── users.php         # Admin-Ansicht für Benutzerverwaltung (nur can_manage_users)
│   ├── api.php           # JSON-Endpunkte (CRUD für Lieder, Dateien, Benutzer)
│   ├── download.php      # Geschützter Einzel- und ZIP-Download
│   └── assets/
│       └── app.js        # Live-Suche, Tag-Filter, AJAX-Uploads, Modals
└── uploads/              # Geschützter Ordner für physische Dateien
```

---

## 8. Benutzeroberfläche (UI / UX)
1. **Login-Seite:** E-Mail, Passwort, Link „Passwort vergessen?“.
2. **Passwort-Reset-Seite (`reset.php`):**
   - Ohne Token: E-Mail-Eingabe zum Anfordern eines Reset-Links (Gültigkeit: 60 Minuten).
   - Mit gültigem Token: Eingabe und Bestätigung des neuen Passworts (min. 8 Zeichen).
3. **Hauptansicht (`index.php`):**
   - Header mit App-Titel, Link zur Benutzerverwaltung (nur sichtbar bei `can_manage_users`) und Logout-Button.
   - Prominente **Echtzeit-Suchleiste**, die gleichzeitig nach **Titel, Interpret, Arrangeur und Tags** filtert.
   - Klickbare **Tag-Badges** an den Liedern zum schnellen Filtern.
   - Button **„+ Neues Lied“** (nur sichtbar bei `can_add_songs`).
   - Aufklappbare Lied-Karten (Akkordeon):
     - Metadaten (Titel, Interpret, Arrangeur, Tags) + Editier-/Lösch-Button (bei `can_add_songs`).
     - Button **„Alle als ZIP herunterladen“**.
     - Dateiliste mit Dateityp-Icon (PDF/Audio/Sonstiges), Anzeigename, Dateigröße, Download-Button und (bei `can_manage_files`) Umbenennen-/Löschen-Button.
     - Upload-Formular direkt im Lied (bei `can_manage_files`) mit `accept`-Attribut aus `ALLOWED_EXTENSIONS` und optionalem Feld für den Anzeigenamen.
4. **Benutzerverwaltung (`users.php`):**
   - Tabelle aller Benutzer mit E-Mail, Name, Status (aktiv/inaktiv) und Checkboxen für die drei Rechte.
   - Formular „Neuen Benutzer anlegen“ (sendet automatisch eine E-Mail mit Passwort-Setzen-Link).

---

## 9. Umsetzungsreihenfolge für den KI-Agenten
1. `composer.json`, `.env.example`, `.htaccess` und `schema.sql` erstellen.
2. `src/bootstrap.php`, `src/db.php`, `src/auth.php` (inkl. CSRF-Schutz) und `src/mailer.php` implementieren.
3. `seed_admin.php` (CLI-Skript) bauen, um den ersten Benutzer mit allen Rechten anzulegen.
4. Authentifizierung (`index.php` Login, `reset.php` Passwort-Reset-Flow) umsetzen.
5. `api.php` für Lieder-CRUD, Datei-Upload (inkl. Suffix-Logik & `.env`-Endungsprüfung), Datei-Bearbeitung/-Löschung und Benutzerverwaltung implementieren.
6. `download.php` (Einzeldatei + ZIP-Export) umsetzen.
7. Frontend (`index.php`, `users.php`, `assets/app.js`) mit responsivem Tailwind-Design, Live-Suche, Tag-Filter und Modals fertigstellen.