<?php
/**
 * PHPMailer-Wrapper für Einladungs- und Passwort-Reset-Mails.
 */

declare(strict_types=1);

use PHPMailer\PHPMailer\Exception as MailException;
use PHPMailer\PHPMailer\PHPMailer;

function send_mail(string $toEmail, ?string $toName, string $subject, string $html, string $text): bool
{
    $mail = new PHPMailer(true);
    try {
        $mail->isSMTP();
        $mail->Host     = (string) env('SMTP_HOST');
        $mail->Port     = (int) env('SMTP_PORT', 587);
        $mail->Timeout  = 15;
        $mail->CharSet  = PHPMailer::CHARSET_UTF8;
        $mail->Encoding = PHPMailer::ENCODING_BASE64;

        $user = (string) env('SMTP_USER', '');
        if ($user !== '') {
            $mail->SMTPAuth = true;
            $mail->Username = $user;
            $mail->Password = (string) env('SMTP_PASS', '');
        }

        switch (strtolower((string) env('SMTP_SECURE', 'tls'))) {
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

        $mail->setFrom((string) env('SMTP_FROM_EMAIL'), (string) env('SMTP_FROM_NAME', APP_NAME));
        $mail->addAddress($toEmail, (string) $toName);
        $mail->isHTML(true);
        $mail->Subject = $subject;
        $mail->Body    = $html;
        $mail->AltBody = $text;
        $mail->send();
        return true;
    } catch (MailException $e) {
        error_log('Mailversand an ' . $toEmail . ' fehlgeschlagen: ' . $mail->ErrorInfo);
        return false;
    }
}

/** Verschickt den Link zum (erstmaligen) Setzen bzw. Zurücksetzen des Passworts. */
function send_password_link_mail(string $email, ?string $name, string $url, string $type): bool
{
    $greeting = 'Hallo' . ($name ? ' ' . $name : '') . ',';

    if ($type === 'invite') {
        $subject = 'Einladung zum ' . APP_NAME;
        $intro = 'für dich wurde ein Zugang zum ' . APP_NAME . ' angelegt. '
            . 'Dort findest du Noten und Übungsdateien unseres Chors.';
        $action = 'Passwort festlegen';
        $validity = 'Der Link ist 7 Tage gültig.';
        $outro = 'Danach meldest du dich einfach mit deiner E-Mail-Adresse und deinem Passwort an.';
    } else {
        $subject = 'Passwort zurücksetzen – ' . APP_NAME;
        $intro = 'für dein Konto im ' . APP_NAME . ' wurde das Zurücksetzen des Passworts angefordert.';
        $action = 'Neues Passwort festlegen';
        $validity = 'Der Link ist 60 Minuten gültig und kann nur einmal verwendet werden.';
        $outro = 'Falls du das nicht angefordert hast, kannst du diese E-Mail ignorieren.';
    }

    $text = "$greeting\n\n$intro\n\n$action:\n$url\n\n$validity\n$outro\n";

    $html = '<!doctype html><html lang="de"><body style="font-family:Arial,sans-serif;color:#1f2937;line-height:1.5">'
        . '<p>' . e($greeting) . '</p>'
        . '<p>' . e($intro) . '</p>'
        . '<p><a href="' . e($url) . '" style="display:inline-block;background:#4f46e5;color:#fff;'
        . 'padding:10px 18px;border-radius:6px;text-decoration:none">' . e($action) . '</a></p>'
        . '<p style="font-size:13px;color:#6b7280">Falls der Button nicht funktioniert, kopiere diesen Link in deinen Browser:<br>'
        . e($url) . '</p>'
        . '<p>' . e($validity) . '<br>' . e($outro) . '</p>'
        . '</body></html>';

    return send_mail($email, $name, $subject, $html, $text);
}
