<?php
/**
 * Geschützter Download.
 *   download.php?file_id={id}          Einzeldatei
 *   download.php?song_id={id}&zip=1    Alle Dateien eines Liedes als ZIP
 */

declare(strict_types=1);

require __DIR__ . '/src/bootstrap.php';

// Binärdownloads dürfen niemals durch PHP-Warnungen/Notices korrumpiert werden
ini_set('display_errors', '0');

if (current_user() === null) {
    redirect('index.php');
}
// Session freigeben, damit parallele Requests während langer Downloads nicht blockieren
session_write_close();

function abort_download(int $status, string $message): never
{
    http_response_code($status);
    header('Content-Type: text/plain; charset=utf-8');
    exit($message);
}

/** Content-Disposition mit ASCII-Fallback und RFC-5987-Kodierung (Umlaute etc.). */
function content_disposition(string $filename): string
{
    $fallback = preg_replace('/[^\x20-\x7E]/', '_', $filename) ?? 'download';
    $fallback = str_replace(['"', '\\'], '_', $fallback);
    return 'attachment; filename="' . $fallback . '"; filename*=UTF-8\'\'' . rawurlencode($filename);
}

function stream_file(string $path, string $downloadName, string $mime): void
{
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: ' . ($mime !== '' ? $mime : 'application/octet-stream'));
    header('Content-Disposition: ' . content_disposition($downloadName));
    header('Content-Length: ' . filesize($path));
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');

    $handle = fopen($path, 'rb');
    if ($handle === false) {
        return;
    }
    while (!feof($handle) && !connection_aborted()) {
        echo fread($handle, 1024 * 256);
        flush();
    }
    fclose($handle);
}

function file_path(string $stored): string
{
    return FILES_DIR . DIRECTORY_SEPARATOR . basename($stored);
}

if (function_exists('set_time_limit')) {
    @set_time_limit(0);
}

// --- Einzeldatei -----------------------------------------------------------------
if (isset($_GET['file_id'])) {
    $id = filter_var($_GET['file_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($id === false) {
        abort_download(400, 'Ungültige Anfrage.');
    }
    $stmt = db()->prepare('SELECT original_filename, stored_filename, mime_type FROM files WHERE id = ?');
    $stmt->execute([$id]);
    $file = $stmt->fetch();
    if (!$file || !is_file(file_path($file['stored_filename']))) {
        abort_download(404, 'Datei nicht gefunden.');
    }
    stream_file(file_path($file['stored_filename']), $file['original_filename'], $file['mime_type']);
    exit;
}

// --- ZIP eines Liedes ------------------------------------------------------------
if (isset($_GET['song_id']) && ($_GET['zip'] ?? '') === '1') {
    if (!class_exists(ZipArchive::class)) {
        abort_download(500, 'ZIP-Unterstützung (PHP-Erweiterung "zip") ist auf dem Server nicht verfügbar.');
    }
    $songId = filter_var($_GET['song_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($songId === false) {
        abort_download(400, 'Ungültige Anfrage.');
    }
    $stmt = db()->prepare('SELECT title FROM songs WHERE id = ?');
    $stmt->execute([$songId]);
    $title = $stmt->fetchColumn();
    if ($title === false) {
        abort_download(404, 'Lied nicht gefunden.');
    }
    $stmt = db()->prepare('SELECT original_filename, stored_filename FROM files WHERE song_id = ? ORDER BY original_filename');
    $stmt->execute([$songId]);
    $files = $stmt->fetchAll();
    if ($files === []) {
        abort_download(404, 'Für dieses Lied sind keine Dateien vorhanden.');
    }

    $tmp = tempnam(sys_get_temp_dir(), 'chorzip');
    if ($tmp === false) {
        abort_download(500, 'Temporäre Datei konnte nicht angelegt werden.');
    }
    // Temporäre Datei in jedem Fall löschen – auch bei Abbruch durch den Client
    ignore_user_abort(true);
    register_shutdown_function(static function () use ($tmp): void {
        if (is_file($tmp)) {
            @unlink($tmp);
        }
    });

    $zip = new ZipArchive();
    if ($zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        abort_download(500, 'ZIP-Datei konnte nicht erstellt werden.');
    }
    // Bereits komprimierte Formate nur speichern (spart Rechenzeit ohne Größennachteil)
    $storeOnly = ['mp3', 'm4a', 'ogg', 'mscz', 'zip', 'jpg', 'jpeg', 'png'];
    $added = 0;
    foreach ($files as $file) {
        $path = file_path($file['stored_filename']);
        if (!is_file($path)) {
            error_log('Fehlende Datei beim ZIP-Export: ' . $path);
            continue;
        }
        $zip->addFile($path, $file['original_filename']);
        $ext = strtolower(pathinfo($file['original_filename'], PATHINFO_EXTENSION));
        if (in_array($ext, $storeOnly, true)) {
            $zip->setCompressionName($file['original_filename'], ZipArchive::CM_STORE);
        }
        $added++;
    }
    if (!$zip->close() || $added === 0) {
        abort_download(500, 'ZIP-Datei konnte nicht erstellt werden.');
    }

    $zipName = trim(preg_replace('/[\x00-\x1F\x7F<>:"\/\\\\|?*]+/u', '', (string) $title) ?? '', " .");
    stream_file($tmp, ($zipName !== '' ? $zipName : 'Lied') . '.zip', 'application/zip');
    @unlink($tmp);
    exit;
}

abort_download(400, 'Ungültige Anfrage.');
