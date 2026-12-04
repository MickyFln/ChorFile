<?php
declare(strict_types=1);

namespace ChorFile\Controller;

use ChorFile\Core\ApiException;
use ChorFile\Core\App;
use ChorFile\Core\Request;
use ChorFile\Core\Response;
use ChorFile\Service\AuthService;
use PDOException;

final class UserApiController
{
    public function __construct(private readonly App $app) {}

    public function list(Request $request): void
    {
        $user = $this->app->auth()->requireApiUser();
        $this->app->auth()->requirePermission($user, 'can_manage_users');

        $rows = $this->app->db()->query(
            "SELECT u.id, u.email, u.name, u.is_active,
                    u.can_manage_files, u.can_add_songs, u.can_manage_users, u.can_manage_settings,
                    u.anonymized_at, u.created_at, (u.password_hash IS NOT NULL) AS has_password,
                    (SELECT MAX(pr.expires_at) FROM password_resets pr
                      WHERE pr.user_id = u.id AND pr.type = 'invite' AND pr.used_at IS NULL AND pr.expires_at > NOW()
                    ) AS invite_expires_at
               FROM users u
              ORDER BY (u.anonymized_at IS NOT NULL), u.is_active DESC, COALESCE(u.name, u.email), u.id"
        )->fetchAll();

        $users = array_map(static function (array $row): array {
            $out = [
                'id'                => (int) $row['id'],
                'email'             => $row['email'],
                'name'              => $row['name'],
                'is_active'         => (int) $row['is_active'] === 1,
                'anonymized'        => $row['anonymized_at'] !== null,
                'anonymized_at'     => $row['anonymized_at'],
                'has_password'      => (int) $row['has_password'] === 1,
                'invite_expires_at' => $row['invite_expires_at'],
                'created_at'        => $row['created_at'],
            ];
            foreach (AuthService::PERMISSIONS as $perm) {
                $out[$perm] = (int) $row[$perm] === 1;
            }
            return $out;
        }, $rows);

        Response::json(['ok' => true, 'users' => $users]);
    }

    public function create(Request $request): void
    {
        $user = $this->app->auth()->requireApiUser();
        $this->app->auth()->requirePermission($user, 'can_manage_users');
        $i18n = $this->app->i18n();

        $email = $request->inputEmail($i18n);
        $name  = $request->inputStr('name', $i18n->t('users.field_name'), 150, false, $i18n);
        $perms = [];
        foreach (AuthService::PERMISSIONS as $perm) {
            $perms[$perm] = $request->inputBool($perm) ? 1 : 0;
        }

        $pdo = $this->app->db();
        try {
            $pdo->prepare(
                'INSERT INTO users (email, name, password_hash, is_active, can_manage_files, can_add_songs, can_manage_users, can_manage_settings)
                 VALUES (?, ?, NULL, 1, ?, ?, ?, ?)'
            )->execute([
                $email,
                $name,
                $perms['can_manage_files'],
                $perms['can_add_songs'],
                $perms['can_manage_users'],
                $perms['can_manage_settings'],
            ]);
        } catch (PDOException $e) {
            if (App::isDuplicateKey($e)) {
                throw new ApiException($i18n->t('users.duplicate_email'), 409);
            }
            throw $e;
        }

        $id = (int) $pdo->lastInsertId();
        // Sprache des anlegenden Admins (oder Fallback en)
        $sent = $this->app->auth()->sendPasswordLink(
            ['id' => $id, 'email' => $email, 'name' => $name],
            'invite',
            $i18n->currentLang()
        );

        Response::json(['ok' => true, 'id' => $id, 'mail_sent' => $sent], 201);
    }

    public function update(Request $request, array $params): void
    {
        $user = $this->app->auth()->requireApiUser();
        $this->app->auth()->requirePermission($user, 'can_manage_users');
        $i18n = $this->app->i18n();

        $id = $this->routeId($params);
        $target = $this->loadTargetUser($id);
        if ($target['anonymized_at'] !== null) {
            throw new ApiException($i18n->t('users.err_anonymized'));
        }
        $isSelf = $id === $user['id'];
        $body = $request->body();

        $sets = [];
        $values = [];

        if (array_key_exists('email', $body)) {
            $sets[] = 'email = ?';
            $values[] = $request->inputEmail($i18n);
        }
        if (array_key_exists('name', $body)) {
            $sets[] = 'name = ?';
            $values[] = $request->inputStr('name', $i18n->t('users.field_name'), 150, false, $i18n);
        }
        foreach (AuthService::PERMISSIONS as $perm) {
            $val = $request->inputBool($perm);
            if ($val === null) {
                continue;
            }
            if ($isSelf && $perm === 'can_manage_users' && !$val) {
                throw new ApiException($i18n->t('users.err_self_demote'));
            }
            $sets[] = "$perm = ?";
            $values[] = $val ? 1 : 0;
        }

        $active = $request->inputBool('is_active');
        $deactivating = false;
        if ($active !== null) {
            if ($isSelf && !$active) {
                throw new ApiException($i18n->t('users.err_self_deactivate'));
            }
            $deactivating = !$active && (int) $target['is_active'] === 1;
            $sets[] = 'is_active = ?';
            $values[] = $active ? 1 : 0;
            if ($deactivating) {
                $sets[] = 'session_version = session_version + 1';
            }
        }

        if ($sets === []) {
            throw new ApiException($i18n->t('users.err_no_changes'));
        }

        $values[] = $id;
        $pdo = $this->app->db();
        try {
            $pdo->prepare('UPDATE users SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($values);
        } catch (PDOException $e) {
            if (App::isDuplicateKey($e)) {
                throw new ApiException($i18n->t('users.duplicate_email'), 409);
            }
            throw $e;
        }

        if ($deactivating) {
            $pdo->prepare('UPDATE password_resets SET used_at = NOW() WHERE user_id = ? AND used_at IS NULL')->execute([$id]);
            $this->app->auth()->revokeAllRememberTokens($id);
        }

        Response::json(['ok' => true]);
    }

    public function sendLink(Request $request, array $params): void
    {
        $user = $this->app->auth()->requireApiUser();
        $this->app->auth()->requirePermission($user, 'can_manage_users');
        $i18n = $this->app->i18n();

        $target = $this->loadTargetUser($this->routeId($params));
        if ($target['anonymized_at'] !== null || (int) $target['is_active'] !== 1) {
            throw new ApiException($i18n->t('users.err_link_inactive'));
        }

        $type = $target['password_hash'] === null ? 'invite' : 'reset';
        $lang = ($target['language'] && $i18n->isValidLanguage($target['language']))
            ? $target['language']
            : $i18n->currentLang();

        if (!$this->app->auth()->sendPasswordLink($target, $type, $lang)) {
            throw new ApiException($i18n->t('users.err_mail_failed'), 502);
        }

        Response::json(['ok' => true, 'type' => $type]);
    }

    public function anonymize(Request $request, array $params): void
    {
        $user = $this->app->auth()->requireApiUser();
        $this->app->auth()->requirePermission($user, 'can_manage_users');
        $i18n = $this->app->i18n();

        $id = $this->routeId($params);
        if ($id === $user['id']) {
            throw new ApiException($i18n->t('users.err_self_anonymize'));
        }
        $target = $this->loadTargetUser($id);
        if ($target['anonymized_at'] !== null) {
            throw new ApiException($i18n->t('users.err_already_anonymized'));
        }
        if ((int) $target['is_active'] === 1) {
            throw new ApiException($i18n->t('users.err_anonymize_active'));
        }

        $pdo = $this->app->db();
        $pdo->beginTransaction();
        $pdo->prepare(
            'UPDATE users SET email = NULL, name = NULL, language = NULL, password_hash = NULL, is_active = 0,
                              can_manage_files = 0, can_add_songs = 0, can_manage_users = 0, can_manage_settings = 0,
                              session_version = session_version + 1, anonymized_at = NOW()
              WHERE id = ?'
        )->execute([$id]);
        $pdo->prepare('DELETE FROM password_resets WHERE user_id = ?')->execute([$id]);
        $this->app->auth()->revokeAllRememberTokens($id);
        $pdo->commit();

        Response::json(['ok' => true]);
    }

    private function routeId(array $params): int
    {
        $id = filter_var($params['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            throw new ApiException($this->app->i18n()->t('validation.invalid_int', ['field' => 'id']));
        }
        return $id;
    }

    private function loadTargetUser(int $id): array
    {
        $stmt = $this->app->db()->prepare(
            'SELECT id, email, name, language, is_active, password_hash, anonymized_at FROM users WHERE id = ?'
        );
        $stmt->execute([$id]);
        $target = $stmt->fetch();
        if (!$target) {
            throw new ApiException($this->app->i18n()->t('users.not_found'), 404);
        }
        return $target;
    }
}
