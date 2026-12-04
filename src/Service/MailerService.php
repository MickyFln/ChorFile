<?php
declare(strict_types=1);

namespace ChorFile\Service;

use ChorFile\Core\App;
use PHPMailer\PHPMailer\Exception as MailException;
use PHPMailer\PHPMailer\PHPMailer;

/**
 * PHPMailer-Wrapper über SMTP aus .env.
 * Nutzt `choir_name` aus der Datenbank als Absendername und lokalisiert E-Mail-Texte via I18nService.
 */
final class MailerService
{
    public function __construct(
        private readonly App $app,
        private readonly SettingsService $settings,
        private readonly I18nService $i18n,
    ) {}

    public function send(string $toEmail, ?string $toName, string $subject, string $html, string $text): bool
    {
        $mail = new PHPMailer(true);
        try {
            $mail->isSMTP();
            $mail->Host     = (string) $this->app->env('SMTP_HOST');
            $mail->Port     = (int) $this->app->env('SMTP_PORT', 587);
            $mail->Timeout  = 15;
            $mail->CharSet  = PHPMailer::CHARSET_UTF8;
            $mail->Encoding = PHPMailer::ENCODING_BASE64;

            $user = (string) $this->app->env('SMTP_USER', '');
            if ($user !== '') {
                $mail->SMTPAuth = true;
                $mail->Username = $user;
                $mail->Password = (string) $this->app->env('SMTP_PASS', '');
            }

            switch (strtolower((string) $this->app->env('SMTP_SECURE', 'tls'))) {
                case 'ssl':
                    $mail->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS;
                    break;
                case 'none':
                    $mail->SMTPSecure = '';
                    $mail->SMTPAutoTLS = false;
                    break;
                default:
                    $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
            }

            $mail->setFrom((string) $this->app->env('SMTP_FROM_EMAIL'), $this->settings->choirName());
            $mail->addAddress($toEmail, (string) $toName);
            $mail->isHTML(true);
            $mail->Subject = $subject;
            $mail->Body    = $html;
            $mail->AltBody = $text;
            $mail->send();
            return true;
        } catch (MailException) {
            error_log('Mailversand an ' . $toEmail . ' fehlgeschlagen: ' . $mail->ErrorInfo);
            return false;
        }
    }

    public function sendPasswordLink(string $email, ?string $name, string $url, string $type, ?string $lang = null): bool
    {
        $choir = $this->settings->choirName();
        $langCode = ($lang !== null && $this->i18n->isValidLanguage($lang)) ? $lang : $this->i18n->currentLang();
        $t = fn(string $key, array $params = []): string => $this->i18n->t($key, $params, $langCode);
        $e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $greeting = $name ? $t('mail.greeting_name', ['name' => $name]) : $t('mail.greeting');

        if ($type === 'invite') {
            $subject  = $t('mail.invite_subject', ['choir' => $choir]);
            $intro    = $t('mail.invite_intro', ['choir' => $choir]);
            $action   = $t('mail.invite_action');
            $validity = $t('mail.invite_validity');
            $outro    = $t('mail.invite_outro');
        } else {
            $subject  = $t('mail.reset_subject', ['choir' => $choir]);
            $intro    = $t('mail.reset_intro', ['choir' => $choir]);
            $action   = $t('mail.reset_action');
            $validity = $t('mail.reset_validity');
            $outro    = $t('mail.reset_outro');
        }

        $fallbackHint = $t('mail.fallback_link');
        $text = "$greeting\n\n$intro\n\n$action:\n$url\n\n$validity\n$outro\n";

        $buttonColor = $this->settings->themeColor();
        $html = '<!doctype html><html lang="' . $e($langCode) . '"><body style="font-family:Arial,sans-serif;color:#1f2937;line-height:1.5">'
            . '<p>' . $e($greeting) . '</p>'
            . '<p>' . $e($intro) . '</p>'
            . '<p><a href="' . $e($url) . '" style="display:inline-block;background:' . $e($buttonColor) . ';color:#fff;'
            . 'padding:10px 18px;border-radius:6px;text-decoration:none">' . $e($action) . '</a></p>'
            . '<p style="font-size:13px;color:#6b7280">' . $e($fallbackHint) . '<br>' . $e($url) . '</p>'
            . '<p>' . $e($validity) . '<br>' . $e($outro) . '</p>'
            . '</body></html>';

        return $this->send($email, $name, $subject, $html, $text);
    }
}
