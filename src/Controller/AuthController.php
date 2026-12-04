<?php
declare(strict_types=1);

namespace ChorFile\Controller;

use ChorFile\Core\App;
use ChorFile\Core\Request;
use ChorFile\Core\Response;
use ChorFile\Service\AuthService;

final class AuthController
{
    public function __construct(private readonly App $app) {}

    public function login(Request $request): void
    {
        $error = null;
        $email = trim((string) ($request->post['email'] ?? ''));
        $remember = !empty($request->post['remember']);

        if (!$this->app->verifyCsrf($request)) {
            $error = $this->app->i18n()->t('auth.session_expired');
        } else {
            $error = $this->app->auth()->attemptLogin($email, (string) ($request->post['password'] ?? ''), $remember);
            if ($error === null) {
                Response::redirect($this->app->path('/'));
            }
        }

        $this->app->layout()->render('login', [
            'error'    => $error,
            'email'    => $email,
            'remember' => $remember,
        ]);
    }

    public function logout(Request $request): void
    {
        if ($this->app->verifyCsrf($request)) {
            $this->app->auth()->logout();
        }
        Response::redirect($this->app->path('/'));
    }

    public function reset(Request $request): void
    {
        header('Cache-Control: no-store');

        $auth = $this->app->auth();
        $i18n = $this->app->i18n();
        $token = (string) ($request->post['token'] ?? $request->query['token'] ?? '');
        $error = null;
        $success = null;
        $requestDone = false;
        $passwordSet = false;

        if ($request->method === 'POST') {
            $action = (string) ($request->post['action'] ?? '');

            if (!$this->app->verifyCsrf($request)) {
                $error = $i18n->t('auth.session_expired');
            } elseif ($action === 'request') {
                $email = trim((string) ($request->post['email'] ?? ''));
                $ipKey = hash('sha256', $request->ip());
                if ($auth->tooManyAttempts('reset', $ipKey, AuthService::RESET_MAX_PER_IP)) {
                    $error = $i18n->t('auth.too_many_requests', ['minutes' => AuthService::RATE_WINDOW_MINUTES]);
                } else {
                    $auth->recordAttempt('reset', $ipKey);
                    if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
                        $auth->requestPasswordReset($email);
                    }
                    $success = $i18n->t('reset.request_sent');
                    $requestDone = true;
                }
            } elseif ($action === 'set') {
                $password = (string) ($request->post['password'] ?? '');
                $confirm  = (string) ($request->post['password_confirm'] ?? '');
                $error = $auth->validateNewPassword($password, $confirm);
                if ($error === null) {
                    $error = $auth->resetPasswordWithToken($token, $password);
                    if ($error === null) {
                        $passwordSet = true;
                        $auth->logout();
                    }
                }
            }
        }

        $tokenData = ($token !== '' && !$passwordSet) ? $auth->findValidToken($token) : null;

        $this->app->layout()->render('reset', [
            'token'       => $token,
            'tokenData'   => $tokenData,
            'error'       => $error,
            'success'     => $success,
            'requestDone' => $requestDone,
            'passwordSet' => $passwordSet,
        ]);
    }
}
