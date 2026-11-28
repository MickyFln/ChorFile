<?php
/**
 * Passwort vergessen (ohne Token) bzw. neues Passwort setzen (mit ?token=...).
 * Wird auch für Einladungslinks neuer Benutzer verwendet.
 */

declare(strict_types=1);

require __DIR__ . '/src/bootstrap.php';
require __DIR__ . '/src/layout.php';

header('Cache-Control: no-store');

$token = (string) ($_POST['token'] ?? $_GET['token'] ?? '');
$error = null;
$success = null;
$requestDone = false;
$passwordSet = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if (!csrf_verify()) {
        $error = 'Die Sitzung ist abgelaufen. Bitte versuche es erneut.';
    } elseif ($action === 'request') {
        $email = trim((string) ($_POST['email'] ?? ''));
        $ipKey = hash('sha256', client_ip());
        if (too_many_attempts('reset', $ipKey, RESET_MAX_PER_IP)) {
            $error = 'Zu viele Anfragen. Bitte warte ' . RATE_WINDOW_MINUTES . ' Minuten.';
        } else {
            record_attempt('reset', $ipKey);
            if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
                request_password_reset($email);
            }
            // Immer neutrale Meldung (keine User-Enumeration)
            $success = 'Falls die E-Mail-Adresse existiert, wurde ein Link gesendet.';
            $requestDone = true;
        }
    } elseif ($action === 'set') {
        $password = (string) ($_POST['password'] ?? '');
        $confirm = (string) ($_POST['password_confirm'] ?? '');
        $error = validate_new_password($password, $confirm);
        if ($error === null) {
            $error = reset_password_with_token($token, $password);
            if ($error === null) {
                $passwordSet = true;
                logout_user(); // ggf. bestehende Session eines anderen Kontos beenden
            }
        }
    }
}

$tokenData = ($token !== '' && !$passwordSet) ? find_valid_token($token) : null;
$isInvite = $tokenData && $tokenData['type'] === 'invite';

render_head($isInvite ? 'Passwort festlegen' : 'Passwort zurücksetzen');

if ($passwordSet) {
    render_auth_card_start('Passwort gespeichert');
    render_alert('Dein Passwort wurde gespeichert. Du kannst dich jetzt anmelden.', 'success');
    echo '<a href="index.php" class="block w-full rounded-lg bg-indigo-600 px-4 py-2.5 text-center font-medium text-white hover:bg-indigo-700">Zur Anmeldung</a>';
    render_auth_card_end();
} elseif ($token !== '' && !$tokenData) {
    render_auth_card_start('Link ungültig');
    render_alert($error ?? 'Dieser Link ist ungültig, abgelaufen oder wurde bereits verwendet.');
    echo '<a href="reset.php" class="block w-full rounded-lg bg-indigo-600 px-4 py-2.5 text-center font-medium text-white hover:bg-indigo-700">Neuen Link anfordern</a>';
    echo '<a href="index.php" class="mt-3 block text-center text-sm text-indigo-600 hover:underline">Zur Anmeldung</a>';
    render_auth_card_end();
} elseif ($tokenData) {
    render_auth_card_start($isInvite ? 'Willkommen! Lege dein Passwort fest.' : 'Neues Passwort festlegen');
    render_alert($error);
    ?>
    <form method="post" action="reset.php" class="space-y-4">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="set">
        <input type="hidden" name="token" value="<?= e($token) ?>">
        <div>
            <label class="mb-1 block text-sm font-medium text-slate-700">E-Mail-Adresse</label>
            <input type="email" value="<?= e($tokenData['email']) ?>" autocomplete="username" readonly
                   class="w-full rounded-lg border-slate-300 bg-slate-50 px-3 py-2 text-slate-500 ring-1 ring-slate-200">
        </div>
        <div>
            <label for="password" class="mb-1 block text-sm font-medium text-slate-700">Neues Passwort</label>
            <input id="password" name="password" type="password" required minlength="<?= PASSWORD_MIN_LENGTH ?>"
                   maxlength="<?= PASSWORD_MAX_LENGTH ?>" autocomplete="new-password" autofocus
                   class="w-full rounded-lg px-3 py-2 ring-1 ring-slate-300 focus:outline-none focus:ring-2 focus:ring-indigo-500">
            <p class="mt-1 text-xs text-slate-500">Mindestens <?= PASSWORD_MIN_LENGTH ?> Zeichen.</p>
        </div>
        <div>
            <label for="password_confirm" class="mb-1 block text-sm font-medium text-slate-700">Passwort wiederholen</label>
            <input id="password_confirm" name="password_confirm" type="password" required minlength="<?= PASSWORD_MIN_LENGTH ?>"
                   maxlength="<?= PASSWORD_MAX_LENGTH ?>" autocomplete="new-password"
                   class="w-full rounded-lg px-3 py-2 ring-1 ring-slate-300 focus:outline-none focus:ring-2 focus:ring-indigo-500">
        </div>
        <button type="submit" class="w-full rounded-lg bg-indigo-600 px-4 py-2.5 font-medium text-white hover:bg-indigo-700">Passwort speichern</button>
    </form>
    <?php
    render_auth_card_end();
} else {
    render_auth_card_start('Passwort vergessen');
    render_alert($error);
    render_alert($success, 'success');
    if (!$requestDone) {
        ?>
        <p class="mb-4 text-sm text-slate-600">Gib deine E-Mail-Adresse ein. Wir senden dir einen Link, mit dem du ein neues Passwort festlegen kannst (60 Minuten gültig).</p>
        <form method="post" action="reset.php" class="space-y-4">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="request">
            <div>
                <label for="email" class="mb-1 block text-sm font-medium text-slate-700">E-Mail-Adresse</label>
                <input id="email" name="email" type="email" required autocomplete="email" autofocus
                       class="w-full rounded-lg px-3 py-2 ring-1 ring-slate-300 focus:outline-none focus:ring-2 focus:ring-indigo-500">
            </div>
            <button type="submit" class="w-full rounded-lg bg-indigo-600 px-4 py-2.5 font-medium text-white hover:bg-indigo-700">Link anfordern</button>
        </form>
        <?php
    }
    echo '<a href="index.php" class="mt-4 block text-center text-sm text-indigo-600 hover:underline">Zurück zur Anmeldung</a>';
    render_auth_card_end();
}

render_footer();
