<?php
declare(strict_types=1);

namespace ChorFile\Service;

use ChorFile\Core\ApiException;
use ChorFile\Core\App;
use Normalizer;
use PDO;

/**
 * Dateiverwaltung für geschützte Chor-Dateien (files/) und Branding-Bilder (assets/branding/).
 */
final class FileStorageService
{
    public const MAX_BRANDING_BYTES = 2 * 1024 * 1024; // 2 MB

    private const BRANDING_EXTENSIONS = [
        'logo'    => ['png', 'jpg', 'jpeg', 'webp'],
        'favicon' => ['png', 'jpg', 'jpeg', 'webp', 'ico'],
    ];

    private const BRANDING_MIMES = [
        'png'  => ['image/png'],
        'jpg'  => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'webp' => ['image/webp'],
        'ico'  => ['image/x-icon', 'image/vnd.microsoft.icon', 'image/ico', 'application/octet-stream'],
    ];

    public function __construct(
        private readonly App $app,
        private readonly I18nService $i18n,
    ) {}

    public static function uuidV4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    /** @return array{0:string,1:string} [Basisname, Endung] */
    public static function splitSafeFilename(string $name): array
    {
        $name = mb_convert_encoding($name, 'UTF-8', 'UTF-8');
        if (class_exists(Normalizer::class)) {
            $name = Normalizer::normalize($name, Normalizer::FORM_C) ?: $name;
        }
        $name = basename(str_replace('\\', '/', $name));
        $name = preg_replace('/[\x00-\x1F\x7F<>:"\/\\\\|?*]+/u', '', $name) ?? '';

        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $base = $ext === '' ? $name : mb_substr($name, 0, mb_strlen($name) - mb_strlen($ext) - 1);
        $base = trim(preg_replace('/\s+/u', ' ', $base) ?? '', " .\t");
        $base = mb_substr($base, 0, 150);

        if ($base === '' || preg_match('/^(con|prn|aux|nul|com\d|lpt\d)$/i', $base)) {
            $base = $base === '' ? 'File' : $base . '_';
        }
        return [$base, $ext];
    }

    public static function sanitizeSegment(string $name, string $fallback = 'Item'): string
    {
        $clean = trim(preg_replace('/[\x00-\x1F\x7F<>:"\/\\\\|?*]+/u', '', $name) ?? '', " .");
        return $clean !== '' ? $clean : $fallback;
    }

    public function uniqueFilenameForVariant(PDO $pdo, int $variantId, string $base, string $ext): string
    {
        $stmt = $pdo->prepare('SELECT original_filename FROM files WHERE variant_id = ?');
        $stmt->execute([$variantId]);
        $existing = [];
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $name) {
            $existing[mb_strtolower((string) $name)] = true;
        }

        $candidate = "$base.$ext";
        for ($n = 2; isset($existing[mb_strtolower($candidate)]); $n++) {
            $candidate = "{$base}_{$n}.$ext";
        }
        return $candidate;
    }

    public function detectMime(string $path, string $ext): string
    {
        if (function_exists('finfo_open')) {
            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            $mime = $finfo ? finfo_file($finfo, $path) : false;
            if (is_string($mime) && $mime !== '') {
                return $mime;
            }
        }
        return match ($ext) {
            'pdf' => 'application/pdf',
            'mp3' => 'audio/mpeg',
            'wav' => 'audio/wav',
            'm4a' => 'audio/mp4',
            'ogg' => 'audio/ogg',
            'mid', 'midi' => 'audio/midi',
            'xml', 'musicxml' => 'application/xml',
            default => 'application/octet-stream',
        };
    }

    public function storedPath(string $storedFilename): string
    {
        return $this->app->filesDir . DIRECTORY_SEPARATOR . basename($storedFilename);
    }

    /** @param list<string> $storedFilenames */
    public function deleteStoredFiles(array $storedFilenames): void
    {
        foreach ($storedFilenames as $stored) {
            $path = $this->storedPath((string) $stored);
            if (is_file($path) && !@unlink($path)) {
                error_log('Datei konnte nicht gelöscht werden: ' . $path);
            }
        }
    }

    /**
     * Validiert und speichert eine hochgeladene Chor-Datei in files/.
     * @return array{base:string, ext:string, stored:string, target:string, mime:string, size:int}
     */
    public function storeUploadedSongFile(mixed $upload): array
    {
        $this->assertValidUpload($upload, $this->app->maxUploadBytes());

        [$base, $ext] = self::splitSafeFilename((string) $upload['name']);
        $allowed = $this->app->allowedExtensions();
        if ($ext === '' || !in_array($ext, $allowed, true)) {
            throw new ApiException($this->i18n->t('files.err_ext', ['exts' => implode(', ', $allowed)]));
        }

        $size = (int) $upload['size'];
        $maxBytes = (int) $this->app->env('MAX_UPLOAD_MB', 50) * 1024 * 1024;
        if ($size <= 0) {
            throw new ApiException($this->i18n->t('files.err_empty'));
        }
        if ($size > $maxBytes) {
            throw new ApiException($this->i18n->t('files.err_too_large', ['max' => $this->app->env('MAX_UPLOAD_MB') . ' MB']), 413);
        }

        $mime = $this->detectMime((string) $upload['tmp_name'], $ext);
        $stored = self::uuidV4() . '.' . $ext;
        $target = $this->storedPath($stored);

        if (!is_dir($this->app->filesDir) || !move_uploaded_file((string) $upload['tmp_name'], $target)) {
            throw new ApiException($this->i18n->t('files.err_save'), 500);
        }

        return [
            'base'   => $base,
            'ext'    => $ext,
            'stored' => $stored,
            'target' => $target,
            'mime'   => mb_substr($mime, 0, 100),
            'size'   => $size,
        ];
    }

    /**
     * Validiert und speichert Logo oder Favicon in assets/branding/ (kein SVG, max. 2 MB).
     * Gibt den relativen Pfad zurück (z. B. "assets/branding/logo.png").
     */
    public function storeBrandingImage(string $type, mixed $upload, ?string $previousRelativePath = null): string
    {
        if (!isset(self::BRANDING_EXTENSIONS[$type])) {
            throw new ApiException($this->i18n->t('settings.branding_invalid_type'));
        }
        $allowed = self::BRANDING_EXTENSIONS[$type];
        $this->assertValidUpload($upload, self::MAX_BRANDING_BYTES);

        [, $ext] = self::splitSafeFilename((string) $upload['name']);
        $size = (int) $upload['size'];
        if ($ext === '' || !in_array($ext, $allowed, true) || $size <= 0 || $size > self::MAX_BRANDING_BYTES) {
            throw new ApiException($this->i18n->t('settings.branding_invalid_file', ['exts' => strtoupper(implode(', ', $allowed))]));
        }

        $tmp = (string) $upload['tmp_name'];
        $mime = strtolower($this->detectMime($tmp, $ext));
        $allowedMimes = self::BRANDING_MIMES[$ext] ?? [];
        if (!in_array($mime, $allowedMimes, true) || str_contains($mime, 'svg')) {
            throw new ApiException($this->i18n->t('settings.branding_invalid_file', ['exts' => strtoupper(implode(', ', $allowed))]));
        }
        if ($ext !== 'ico' && @getimagesize($tmp) === false) {
            throw new ApiException($this->i18n->t('settings.branding_invalid_file', ['exts' => strtoupper(implode(', ', $allowed))]));
        }

        if (!is_dir($this->app->brandingDir) && !@mkdir($this->app->brandingDir, 0755, true)) {
            throw new ApiException($this->i18n->t('files.err_save'), 500);
        }

        // Alle früheren Dateien desselben Typs entfernen (z. B. logo.jpg vor logo.png)
        foreach (glob($this->app->brandingDir . DIRECTORY_SEPARATOR . $type . '.*') ?: [] as $old) {
            @unlink($old);
        }
        if ($previousRelativePath !== null) {
            $this->deleteBrandingImage($previousRelativePath);
        }

        $filename = $type . '.' . $ext;
        $target = $this->app->brandingDir . DIRECTORY_SEPARATOR . $filename;
        if (!move_uploaded_file($tmp, $target)) {
            throw new ApiException($this->i18n->t('files.err_save'), 500);
        }

        return 'assets/branding/' . $filename;
    }

    public function deleteBrandingImage(?string $relativePath): void
    {
        if ($relativePath === null || $relativePath === '') {
            return;
        }
        $filename = basename($relativePath);
        $full = $this->app->brandingDir . DIRECTORY_SEPARATOR . $filename;
        if (is_file($full)) {
            @unlink($full);
        }
    }

    private function assertValidUpload(mixed $upload, int $maxBytes): void
    {
        if (!is_array($upload) || is_array($upload['error'] ?? null)) {
            throw new ApiException($this->i18n->t('files.err_none'));
        }
        switch ((int) $upload['error']) {
            case UPLOAD_ERR_OK:
                break;
            case UPLOAD_ERR_INI_SIZE:
            case UPLOAD_ERR_FORM_SIZE:
                throw new ApiException($this->i18n->t('files.err_too_large', ['max' => App::formatBytes($maxBytes)]), 413);
            case UPLOAD_ERR_PARTIAL:
                throw new ApiException($this->i18n->t('files.err_partial'));
            case UPLOAD_ERR_NO_FILE:
                throw new ApiException($this->i18n->t('files.err_no_file'));
            default:
                throw new ApiException($this->i18n->t('files.err_server', ['code' => (int) $upload['error']]), 500);
        }
        if (!is_uploaded_file((string) $upload['tmp_name'])) {
            throw new ApiException($this->i18n->t('files.err_invalid'));
        }
    }
}
