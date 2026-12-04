<?php
declare(strict_types=1);

namespace ChorFile\Controller;

use ChorFile\Core\App;
use ChorFile\Core\Request;
use ChorFile\Core\Response;

final class PageController
{
    public function __construct(private readonly App $app) {}

    public function home(Request $request): void
    {
        $user = $this->app->auth()->currentUser();
        if ($user === null) {
            $this->app->layout()->render('login', [
                'error'    => null,
                'email'    => '',
                'remember' => false,
            ]);
            return;
        }

        $this->app->layout()->render('songs', ['user' => $user]);
    }

    public function users(Request $request): void
    {
        $user = $this->app->auth()->requireLogin();
        if (!$user['can_manage_users']) {
            Response::redirect($this->app->path('/'));
        }
        $this->app->layout()->render('users', ['user' => $user]);
    }

    public function settings(Request $request): void
    {
        $user = $this->app->auth()->requireLogin();
        if (!$user['can_manage_settings']) {
            Response::redirect($this->app->path('/'));
        }
        $this->app->layout()->render('settings', [
            'user'            => $user,
            'choirName'       => $this->app->settings()->choirName(),
            'enableWebShare'  => $this->app->settings()->webShareEnabled(),
            'themeColor'      => $this->app->settings()->themeColor(),
            'logoUrl'         => $this->app->settings()->versionedPath('logo_path'),
            'faviconUrl'      => $this->app->settings()->versionedPath('favicon_path'),
        ]);
    }
}
