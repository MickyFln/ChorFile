<?php
/**
 * Front-Controller: Zentrale Routenregistrierung und Dispatch über ChorFile\Core\Router.
 */

declare(strict_types=1);

if (!is_file(__DIR__ . '/vendor/autoload.php')) {
    http_response_code(500);
    exit('Abhängigkeiten fehlen. Bitte "composer install" im Projektverzeichnis ausführen.');
}
require __DIR__ . '/vendor/autoload.php';

use ChorFile\Controller\AuthController;
use ChorFile\Controller\DownloadController;
use ChorFile\Controller\FileApiController;
use ChorFile\Controller\PageController;
use ChorFile\Controller\SettingsApiController;
use ChorFile\Controller\SongApiController;
use ChorFile\Controller\UserApiController;
use ChorFile\Core\ApiException;
use ChorFile\Core\App;
use ChorFile\Core\Request;
use ChorFile\Core\Response;
use ChorFile\Core\Router;

$app     = new App(__DIR__);
$request = $app->request();
$router  = new Router();

// Eingeloggten Benutzer früh prüfen (setzt auch users.language für i18n)
$app->auth()->currentUser();

/** Wrapper für alle JSON-API-Endpunkte: Output-Buffering, CSRF-Prüfung (POST), einheitliche JSON-Fehler. */
$api = static function (callable $handler, bool $requireCsrf = true) use ($app): callable {
    return static function (Request $req, array $params) use ($app, $handler, $requireCsrf): void {
        ini_set('display_errors', '0');
        ob_start();
        try {
            if ($req->method === 'POST' && $requireCsrf && !$app->verifyCsrf($req)) {
                throw new ApiException($app->i18n()->t('auth.invalid_csrf'), 403);
            }
            $handler($req, $params);
        } catch (ApiException $e) {
            Response::json(['ok' => false, 'error' => $e->getMessage()], $e->status);
        } catch (Throwable $e) {
            try {
                if ($app->db()->inTransaction()) {
                    $app->db()->rollBack();
                }
            } catch (Throwable) {
                /* ignorieren */
            }
            error_log((string) $e);
            Response::json([
                'ok'    => false,
                'error' => $app->debug ? $e->getMessage() : $app->i18n()->t('common.internal_error'),
            ], 500);
        }
    };
};

// --- Seiten & Auth -----------------------------------------------------------
$pages = new PageController($app);
$auth  = new AuthController($app);

$router->get('/', fn(Request $r) => $pages->home($r));
$router->post('/login', fn(Request $r) => $auth->login($r));
$router->post('/logout', fn(Request $r) => $auth->logout($r));
$router->get('/reset', fn(Request $r) => $auth->reset($r));
$router->post('/reset', fn(Request $r) => $auth->reset($r));
$router->get('/users', fn(Request $r) => $pages->users($r));
$router->get('/settings', fn(Request $r) => $pages->settings($r));

// Abwärtskompatibilität für alte Links / Bookmarks (z. B. verschickte reset.php?token=...)
$router->get('/index.php', fn() => Response::redirect($app->path('/'), 301));
$router->get('/users.php', fn() => Response::redirect($app->path('/users'), 301));
$router->get('/settings.php', fn() => Response::redirect($app->path('/settings'), 301));
$router->get('/reset.php', static function (Request $r) use ($app): void {
    $qs = $r->query !== [] ? '?' . http_build_query($r->query) : '';
    Response::redirect($app->path('/reset') . $qs, 302);
});

// --- Downloads ---------------------------------------------------------------
$downloads = new DownloadController($app);
$router->get('/download/file/{id:\d+}', fn(Request $r, array $p) => $downloads->file($r, $p));
$router->get('/download/variant/{id:\d+}/zip', fn(Request $r, array $p) => $downloads->variantZip($r, $p));
$router->get('/download/song/{id:\d+}/zip', fn(Request $r, array $p) => $downloads->songZip($r, $p));

// --- JSON-API: Lieder & Varianten --------------------------------------------
$songsApi = new SongApiController($app);
$router->get('/api/songs', $api(fn(Request $r) => $songsApi->list($r)));
$router->post('/api/songs', $api(fn(Request $r) => $songsApi->create($r)));
$router->post('/api/songs/{id:\d+}', $api(fn(Request $r, array $p) => $songsApi->update($r, $p)));
$router->post('/api/songs/{id:\d+}/delete', $api(fn(Request $r, array $p) => $songsApi->delete($r, $p)));
$router->post('/api/songs/{id:\d+}/variants', $api(fn(Request $r, array $p) => $songsApi->createVariant($r, $p)));
$router->post('/api/variants/{id:\d+}', $api(fn(Request $r, array $p) => $songsApi->updateVariant($r, $p)));
$router->post('/api/variants/{id:\d+}/delete', $api(fn(Request $r, array $p) => $songsApi->deleteVariant($r, $p)));

// --- JSON-API: Dateien -------------------------------------------------------
$filesApi = new FileApiController($app);
$router->post('/api/files/upload', $api(fn(Request $r) => $filesApi->upload($r)));
$router->post('/api/files/{id:\d+}/rename', $api(fn(Request $r, array $p) => $filesApi->rename($r, $p)));
$router->post('/api/files/{id:\d+}/delete', $api(fn(Request $r, array $p) => $filesApi->delete($r, $p)));

// --- JSON-API: Benutzer ------------------------------------------------------
$usersApi = new UserApiController($app);
$router->get('/api/users', $api(fn(Request $r) => $usersApi->list($r)));
$router->post('/api/users', $api(fn(Request $r) => $usersApi->create($r)));
$router->post('/api/users/{id:\d+}', $api(fn(Request $r, array $p) => $usersApi->update($r, $p)));
$router->post('/api/users/{id:\d+}/send-link', $api(fn(Request $r, array $p) => $usersApi->sendLink($r, $p)));
$router->post('/api/users/{id:\d+}/anonymize', $api(fn(Request $r, array $p) => $usersApi->anonymize($r, $p)));

// --- JSON-API: Einstellungen, Branding & Sprache -----------------------------
$settingsApi = new SettingsApiController($app);
$router->post('/api/settings', $api(fn(Request $r) => $settingsApi->save($r)));
$router->post('/api/settings/branding', $api(fn(Request $r) => $settingsApi->uploadBranding($r)));
$router->post('/api/settings/branding/delete', $api(fn(Request $r) => $settingsApi->deleteBranding($r)));
$router->post('/api/language', $api(fn(Request $r) => $settingsApi->setLanguage($r)));

// --- 404 & 405 ---------------------------------------------------------------
$router->onNotFound(static function (Request $r) use ($app): void {
    $msg = $app->i18n()->t('common.not_found');
    if ($r->isApi()) {
        Response::json(['ok' => false, 'error' => $msg], 404);
    }
    Response::text($msg, 404);
});

$router->onMethodNotAllowed(static function (Request $r) use ($app): void {
    $msg = $app->i18n()->t('common.method_not_allowed');
    if ($r->isApi()) {
        Response::json(['ok' => false, 'error' => $msg], 405);
    }
    Response::text($msg, 405);
});

$router->dispatch($request);
