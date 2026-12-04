<?php
declare(strict_types=1);

namespace ChorFile\Controller;

use ChorFile\Core\ApiException;
use ChorFile\Core\App;
use ChorFile\Core\Request;
use ChorFile\Core\Response;
use PDOException;

final class SongApiController
{
    public function __construct(private readonly App $app) {}

    public function list(Request $request): void
    {
        $this->app->auth()->requireApiUser();
        $pdo = $this->app->db();

        $songs    = $pdo->query('SELECT id, title, artist, tags FROM songs ORDER BY title, id')->fetchAll();
        $variants = $pdo->query(
            'SELECT id, song_id, name, arranger, is_default
               FROM song_variants
              ORDER BY is_default DESC, name, id'
        )->fetchAll();
        $files = $pdo->query(
            'SELECT id, variant_id, display_name, original_filename, mime_type, file_size, created_at
               FROM files
              ORDER BY display_name, id'
        )->fetchAll();

        $filesByVariant = [];
        foreach ($files as $file) {
            $filesByVariant[(int) $file['variant_id']][] = [
                'id'                => (int) $file['id'],
                'variant_id'        => (int) $file['variant_id'],
                'display_name'      => $file['display_name'],
                'original_filename' => $file['original_filename'],
                'ext'               => strtolower(pathinfo((string) $file['original_filename'], PATHINFO_EXTENSION)),
                'mime_type'         => $file['mime_type'],
                'file_size'         => (int) $file['file_size'],
                'created_at'        => $file['created_at'],
            ];
        }

        $variantsBySong = [];
        foreach ($variants as $v) {
            $vid = (int) $v['id'];
            $variantsBySong[(int) $v['song_id']][] = [
                'id'         => $vid,
                'song_id'    => (int) $v['song_id'],
                'name'       => $v['name'],
                'arranger'   => $v['arranger'],
                'is_default' => (int) $v['is_default'] === 1,
                'files'      => $filesByVariant[$vid] ?? [],
            ];
        }

        $result = array_map(static function (array $song) use ($variantsBySong): array {
            $songVars = $variantsBySong[(int) $song['id']] ?? [];
            $totalFiles = 0;
            foreach ($songVars as $v) {
                $totalFiles += count($v['files']);
            }
            return [
                'id'          => (int) $song['id'],
                'title'       => $song['title'],
                'artist'      => $song['artist'],
                'tags'        => $song['tags'],
                'tagList'     => self::splitTags($song['tags']),
                'variants'    => $songVars,
                'total_files' => $totalFiles,
            ];
        }, $songs);

        Response::json(['ok' => true, 'songs' => $result]);
    }

    public function create(Request $request): void
    {
        $user = $this->app->auth()->requireApiUser();
        $this->app->auth()->requirePermission($user, 'can_add_songs');
        $i18n = $this->app->i18n();

        $title       = $request->inputStr('title', $i18n->t('songs.field_title'), 255, true, $i18n);
        $artist      = $request->inputStr('artist', $i18n->t('songs.field_artist'), 255, false, $i18n);
        $tags        = $this->normalizeTags($request->inputStr('tags', $i18n->t('songs.field_tags'), 1000, false, $i18n));
        $variantName = $request->inputStr('variant_name', $i18n->t('variants.field_name'), 150, false, $i18n)
            ?? $i18n->t('variants.default_name');
        $arranger    = $request->inputStr('arranger', $i18n->t('variants.field_arranger'), 255, false, $i18n);

        $pdo = $this->app->db();
        $pdo->beginTransaction();
        $pdo->prepare('INSERT INTO songs (title, artist, tags, created_by) VALUES (?, ?, ?, ?)')
            ->execute([$title, $artist, $tags, $user['id']]);
        $songId = (int) $pdo->lastInsertId();

        $pdo->prepare('INSERT INTO song_variants (song_id, name, arranger, is_default) VALUES (?, ?, ?, 1)')
            ->execute([$songId, $variantName, $arranger]);
        $variantId = (int) $pdo->lastInsertId();
        $pdo->commit();

        Response::json(['ok' => true, 'id' => $songId, 'variant_id' => $variantId], 201);
    }

    public function update(Request $request, array $params): void
    {
        $user = $this->app->auth()->requireApiUser();
        $this->app->auth()->requirePermission($user, 'can_add_songs');
        $i18n = $this->app->i18n();

        $id = $this->routeId($params);
        $this->ensureSongExists($id);

        $title  = $request->inputStr('title', $i18n->t('songs.field_title'), 255, true, $i18n);
        $artist = $request->inputStr('artist', $i18n->t('songs.field_artist'), 255, false, $i18n);
        $tags   = $this->normalizeTags($request->inputStr('tags', $i18n->t('songs.field_tags'), 1000, false, $i18n));

        $this->app->db()->prepare('UPDATE songs SET title = ?, artist = ?, tags = ? WHERE id = ?')
            ->execute([$title, $artist, $tags, $id]);

        Response::json(['ok' => true]);
    }

    public function delete(Request $request, array $params): void
    {
        $user = $this->app->auth()->requireApiUser();
        $this->app->auth()->requirePermission($user, 'can_add_songs');

        $id = $this->routeId($params);
        $this->ensureSongExists($id);

        $pdo = $this->app->db();
        $pdo->beginTransaction();
        $stmt = $pdo->prepare(
            'SELECT f.stored_filename
               FROM files f
               JOIN song_variants v ON v.id = f.variant_id
              WHERE v.song_id = ?'
        );
        $stmt->execute([$id]);
        $stored = $stmt->fetchAll(\PDO::FETCH_COLUMN);
        $pdo->prepare('DELETE FROM songs WHERE id = ?')->execute([$id]);
        $pdo->commit();

        $this->app->storage()->deleteStoredFiles($stored);
        Response::json(['ok' => true]);
    }

    // --- Varianten -----------------------------------------------------------

    public function createVariant(Request $request, array $params): void
    {
        $user = $this->app->auth()->requireApiUser();
        $this->app->auth()->requirePermission($user, 'can_add_songs');
        $i18n = $this->app->i18n();

        $songId = $this->routeId($params);
        $this->ensureSongExists($songId);

        $name      = $request->inputStr('name', $i18n->t('variants.field_name'), 150, true, $i18n);
        $arranger  = $request->inputStr('arranger', $i18n->t('variants.field_arranger'), 255, false, $i18n);
        $isDefault = $request->inputBool('is_default') === true;

        $pdo = $this->app->db();
        $pdo->beginTransaction();
        try {
            if ($isDefault) {
                $pdo->prepare('UPDATE song_variants SET is_default = 0 WHERE song_id = ?')->execute([$songId]);
            }
            $pdo->prepare('INSERT INTO song_variants (song_id, name, arranger, is_default) VALUES (?, ?, ?, ?)')
                ->execute([$songId, $name, $arranger, $isDefault ? 1 : 0]);
            $variantId = (int) $pdo->lastInsertId();
            $pdo->commit();
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if (App::isDuplicateKey($e)) {
                throw new ApiException($i18n->t('variants.duplicate_name'), 409);
            }
            throw $e;
        }

        Response::json(['ok' => true, 'id' => $variantId], 201);
    }

    public function updateVariant(Request $request, array $params): void
    {
        $user = $this->app->auth()->requireApiUser();
        $this->app->auth()->requirePermission($user, 'can_add_songs');
        $i18n = $this->app->i18n();

        $id = $this->routeId($params);
        $variant = $this->loadVariant($id);

        $name      = $request->inputStr('name', $i18n->t('variants.field_name'), 150, true, $i18n);
        $arranger  = $request->inputStr('arranger', $i18n->t('variants.field_arranger'), 255, false, $i18n);
        $setDefault = $request->inputBool('is_default');

        $pdo = $this->app->db();
        $pdo->beginTransaction();
        try {
            if ($setDefault === true) {
                $pdo->prepare('UPDATE song_variants SET is_default = 0 WHERE song_id = ?')
                    ->execute([$variant['song_id']]);
            }
            $newDefault = $setDefault === true ? 1 : (int) $variant['is_default'];
            $pdo->prepare('UPDATE song_variants SET name = ?, arranger = ?, is_default = ? WHERE id = ?')
                ->execute([$name, $arranger, $newDefault, $id]);
            $pdo->commit();
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if (App::isDuplicateKey($e)) {
                throw new ApiException($i18n->t('variants.duplicate_name'), 409);
            }
            throw $e;
        }

        Response::json(['ok' => true]);
    }

    public function deleteVariant(Request $request, array $params): void
    {
        $user = $this->app->auth()->requireApiUser();
        $this->app->auth()->requirePermission($user, 'can_add_songs');
        $i18n = $this->app->i18n();

        $id = $this->routeId($params);
        $variant = $this->loadVariant($id);
        $songId = (int) $variant['song_id'];

        $pdo = $this->app->db();
        $pdo->beginTransaction();

        $countStmt = $pdo->prepare('SELECT COUNT(*) FROM song_variants WHERE song_id = ? FOR UPDATE');
        $countStmt->execute([$songId]);
        if ((int) $countStmt->fetchColumn() <= 1) {
            $pdo->rollBack();
            throw new ApiException($i18n->t('variants.cannot_delete_last'), 422);
        }

        $filesStmt = $pdo->prepare('SELECT stored_filename FROM files WHERE variant_id = ?');
        $filesStmt->execute([$id]);
        $stored = $filesStmt->fetchAll(\PDO::FETCH_COLUMN);

        $pdo->prepare('DELETE FROM song_variants WHERE id = ?')->execute([$id]);

        if ((int) $variant['is_default'] === 1) {
            $nextStmt = $pdo->prepare('SELECT id FROM song_variants WHERE song_id = ? ORDER BY id ASC LIMIT 1');
            $nextStmt->execute([$songId]);
            $nextId = $nextStmt->fetchColumn();
            if ($nextId !== false) {
                $pdo->prepare('UPDATE song_variants SET is_default = 1 WHERE id = ?')->execute([(int) $nextId]);
            }
        }
        $pdo->commit();

        $this->app->storage()->deleteStoredFiles($stored);
        Response::json(['ok' => true]);
    }

    // --- Helfer --------------------------------------------------------------

    private function routeId(array $params): int
    {
        $id = filter_var($params['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            throw new ApiException($this->app->i18n()->t('validation.invalid_int', ['field' => 'id']));
        }
        return $id;
    }

    private function ensureSongExists(int $id): void
    {
        $stmt = $this->app->db()->prepare('SELECT 1 FROM songs WHERE id = ?');
        $stmt->execute([$id]);
        if (!$stmt->fetchColumn()) {
            throw new ApiException($this->app->i18n()->t('songs.not_found'), 404);
        }
    }

    private function loadVariant(int $id): array
    {
        $stmt = $this->app->db()->prepare('SELECT id, song_id, name, arranger, is_default FROM song_variants WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!$row) {
            throw new ApiException($this->app->i18n()->t('variants.not_found'), 404);
        }
        return $row;
    }

    private function normalizeTags(?string $raw): ?string
    {
        $seen = [];
        $tags = [];
        foreach (explode(',', (string) $raw) as $tag) {
            $tag = trim($tag);
            $key = mb_strtolower($tag);
            if ($tag === '' || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $tags[] = $tag;
        }
        $result = implode(', ', $tags);
        if (mb_strlen($result) > 255) {
            throw new ApiException($this->app->i18n()->t('validation.tags_too_long'));
        }
        return $result === '' ? null : $result;
    }

    /** @return list<string> */
    private static function splitTags(?string $tags): array
    {
        return array_values(array_filter(array_map('trim', explode(',', (string) $tags)), static fn($t) => $t !== ''));
    }
}
