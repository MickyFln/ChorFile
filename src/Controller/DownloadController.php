<?php
declare(strict_types=1);

namespace ChorFile\Controller;

use ChorFile\Core\App;
use ChorFile\Core\Request;
use ChorFile\Core\Response;
use ChorFile\Service\FileStorageService;
use ZipArchive;

final class DownloadController
{
    private const STORE_ONLY_EXT = ['mp3', 'm4a', 'ogg', 'mscz', 'zip', 'jpg', 'jpeg', 'png'];

    public function __construct(private readonly App $app) {}

    public function file(Request $request, array $params): void
    {
        $this->prepareDownload();
        $id = $this->parseId($params['id'] ?? null);

        $stmt = $this->app->db()->prepare('SELECT original_filename, stored_filename, mime_type FROM files WHERE id = ?');
        $stmt->execute([$id]);
        $file = $stmt->fetch();

        $path = $file ? $this->app->storage()->storedPath((string) $file['stored_filename']) : '';
        if (!$file || !is_file($path)) {
            Response::text($this->app->i18n()->t('files.not_found'), 404);
        }

        Response::streamFile($path, (string) $file['original_filename'], (string) $file['mime_type']);
        exit;
    }

    public function variantZip(Request $request, array $params): void
    {
        $this->prepareDownload();
        $variantId = $this->parseId($params['id'] ?? null);
        $pdo = $this->app->db();

        $stmt = $pdo->prepare(
            'SELECT v.name AS variant_name, s.title AS song_title
               FROM song_variants v
               JOIN songs s ON s.id = v.song_id
              WHERE v.id = ?'
        );
        $stmt->execute([$variantId]);
        $meta = $stmt->fetch();
        if (!$meta) {
            Response::text($this->app->i18n()->t('variants.not_found'), 404);
        }

        $filesStmt = $pdo->prepare(
            'SELECT original_filename, stored_filename FROM files WHERE variant_id = ? ORDER BY original_filename'
        );
        $filesStmt->execute([$variantId]);
        $files = $filesStmt->fetchAll();
        if ($files === []) {
            Response::text($this->app->i18n()->t('download.no_files'), 404);
        }

        $entries = array_map(static fn(array $f): array => [
            'stored'   => (string) $f['stored_filename'],
            'zip_name' => (string) $f['original_filename'],
        ], $files);

        $songPart = FileStorageService::sanitizeSegment((string) $meta['song_title'], 'Song');
        $varPart  = FileStorageService::sanitizeSegment((string) $meta['variant_name'], 'Variant');
        $this->streamZip($entries, $songPart . '_' . $varPart . '.zip');
    }

    public function songZip(Request $request, array $params): void
    {
        $this->prepareDownload();
        $songId = $this->parseId($params['id'] ?? null);
        $pdo = $this->app->db();

        $stmt = $pdo->prepare('SELECT title FROM songs WHERE id = ?');
        $stmt->execute([$songId]);
        $title = $stmt->fetchColumn();
        if ($title === false) {
            Response::text($this->app->i18n()->t('songs.not_found'), 404);
        }

        $varCountStmt = $pdo->prepare('SELECT COUNT(*) FROM song_variants WHERE song_id = ?');
        $varCountStmt->execute([$songId]);
        $multiVariant = (int) $varCountStmt->fetchColumn() > 1;

        $filesStmt = $pdo->prepare(
            'SELECT v.name AS variant_name, f.original_filename, f.stored_filename
               FROM files f
               JOIN song_variants v ON v.id = f.variant_id
              WHERE v.song_id = ?
              ORDER BY v.is_default DESC, v.name, f.original_filename'
        );
        $filesStmt->execute([$songId]);
        $files = $filesStmt->fetchAll();
        if ($files === []) {
            Response::text($this->app->i18n()->t('download.no_files'), 404);
        }

        $entries = [];
        foreach ($files as $f) {
            $zipName = (string) $f['original_filename'];
            if ($multiVariant) {
                $folder = FileStorageService::sanitizeSegment((string) $f['variant_name'], 'Variant');
                $zipName = $folder . '/' . $zipName;
            }
            $entries[] = [
                'stored'   => (string) $f['stored_filename'],
                'zip_name' => $zipName,
            ];
        }

        $songPart = FileStorageService::sanitizeSegment((string) $title, 'Song');
        $this->streamZip($entries, $songPart . '.zip');
    }

    private function prepareDownload(): void
    {
        ini_set('display_errors', '0');
        if ($this->app->auth()->currentUser() === null) {
            Response::redirect($this->app->path('/'));
        }
        session_write_close();
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }
    }

    private function parseId(mixed $raw): int
    {
        $id = filter_var($raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            Response::text($this->app->i18n()->t('download.invalid'), 400);
        }
        return $id;
    }

    /** @param list<array{stored:string, zip_name:string}> $entries */
    private function streamZip(array $entries, string $downloadFilename): never
    {
        $i18n = $this->app->i18n();
        if (!class_exists(ZipArchive::class)) {
            Response::text($i18n->t('download.zip_unavailable'), 500);
        }

        $tmp = tempnam(sys_get_temp_dir(), 'chorzip');
        if ($tmp === false) {
            Response::text($i18n->t('download.zip_tmp_failed'), 500);
        }

        ignore_user_abort(true);
        register_shutdown_function(static function () use ($tmp): void {
            if (is_file($tmp)) {
                @unlink($tmp);
            }
        });

        $zip = new ZipArchive();
        if ($zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            Response::text($i18n->t('download.zip_failed'), 500);
        }

        $added = 0;
        $storage = $this->app->storage();
        foreach ($entries as $entry) {
            $path = $storage->storedPath($entry['stored']);
            if (!is_file($path)) {
                error_log('Fehlende Datei beim ZIP-Export: ' . $path);
                continue;
            }
            $zip->addFile($path, $entry['zip_name']);
            $ext = strtolower(pathinfo($entry['zip_name'], PATHINFO_EXTENSION));
            if (in_array($ext, self::STORE_ONLY_EXT, true)) {
                $zip->setCompressionName($entry['zip_name'], ZipArchive::CM_STORE);
            }
            $added++;
        }

        if (!$zip->close() || $added === 0) {
            Response::text($i18n->t('download.zip_failed'), 500);
        }

        Response::streamFile($tmp, $downloadFilename, 'application/zip');
        @unlink($tmp);
        exit;
    }
}
