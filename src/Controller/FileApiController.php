<?php
declare(strict_types=1);

namespace ChorFile\Controller;

use ChorFile\Core\ApiException;
use ChorFile\Core\App;
use ChorFile\Core\Request;
use ChorFile\Core\Response;
use PDOException;
use Throwable;

final class FileApiController
{
    public function __construct(private readonly App $app) {}

    public function upload(Request $request): void
    {
        $user = $this->app->auth()->requireApiUser();
        $this->app->auth()->requirePermission($user, 'can_manage_files');
        $i18n = $this->app->i18n();

        if (empty($request->files) && $request->contentLength() > App::iniBytes((string) ini_get('post_max_size'))) {
            throw new ApiException($i18n->t('files.err_too_large', ['max' => App::formatBytes($this->app->maxUploadBytes())]), 413);
        }

        $variantId = $request->inputInt('variant_id', $i18n);
        $pdo = $this->app->db();
        $exists = $pdo->prepare('SELECT 1 FROM song_variants WHERE id = ?');
        $exists->execute([$variantId]);
        if (!$exists->fetchColumn()) {
            throw new ApiException($i18n->t('variants.not_found'), 404);
        }

        $displayName = $request->inputStr('display_name', $i18n->t('files.display_name'), 255, false, $i18n);
        $storage = $this->app->storage();
        $saved = $storage->storeUploadedSongFile($request->files['file'] ?? null);

        try {
            for ($attempt = 1; ; $attempt++) {
                $filename = $storage->uniqueFilenameForVariant($pdo, $variantId, $saved['base'], $saved['ext']);
                try {
                    $pdo->prepare(
                        'INSERT INTO files (variant_id, display_name, original_filename, stored_filename, mime_type, file_size, uploaded_by)
                         VALUES (?, ?, ?, ?, ?, ?, ?)'
                    )->execute([
                        $variantId,
                        $displayName ?? pathinfo($filename, PATHINFO_FILENAME),
                        $filename,
                        $saved['stored'],
                        $saved['mime'],
                        $saved['size'],
                        $user['id'],
                    ]);
                    break;
                } catch (PDOException $e) {
                    if (!App::isDuplicateKey($e) || $attempt >= 5) {
                        throw $e;
                    }
                }
            }
        } catch (Throwable $e) {
            @unlink($saved['target']);
            throw $e;
        }

        Response::json(['ok' => true, 'id' => (int) $pdo->lastInsertId(), 'original_filename' => $filename], 201);
    }

    public function rename(Request $request, array $params): void
    {
        $user = $this->app->auth()->requireApiUser();
        $this->app->auth()->requirePermission($user, 'can_manage_files');
        $i18n = $this->app->i18n();

        $id = filter_var($params['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            throw new ApiException($i18n->t('validation.invalid_int', ['field' => 'id']));
        }
        $name = $request->inputStr('display_name', $i18n->t('files.display_name'), 255, true, $i18n);

        $pdo = $this->app->db();
        $exists = $pdo->prepare('SELECT 1 FROM files WHERE id = ?');
        $exists->execute([$id]);
        if (!$exists->fetchColumn()) {
            throw new ApiException($i18n->t('files.not_found'), 404);
        }
        $pdo->prepare('UPDATE files SET display_name = ? WHERE id = ?')->execute([$name, $id]);

        Response::json(['ok' => true]);
    }

    public function delete(Request $request, array $params): void
    {
        $user = $this->app->auth()->requireApiUser();
        $this->app->auth()->requirePermission($user, 'can_manage_files');
        $i18n = $this->app->i18n();

        $id = filter_var($params['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            throw new ApiException($i18n->t('validation.invalid_int', ['field' => 'id']));
        }

        $pdo = $this->app->db();
        $stmt = $pdo->prepare('SELECT stored_filename FROM files WHERE id = ?');
        $stmt->execute([$id]);
        $stored = $stmt->fetchColumn();
        if ($stored === false) {
            throw new ApiException($i18n->t('files.not_found'), 404);
        }
        $pdo->prepare('DELETE FROM files WHERE id = ?')->execute([$id]);
        $this->app->storage()->deleteStoredFiles([(string) $stored]);

        Response::json(['ok' => true]);
    }
}
