<?php

/**
 * First-run setup and administrator page for registering Visit Prep.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

use OpenEMR\VisitPrep\Config;
use OpenEMR\VisitPrep\Registration;
use OpenEMR\VisitPrep\SetupActions;
use OpenEMR\VisitPrep\Setup;
use OpenEMR\VisitPrep\View;

start_page();
$notice = null;
$post = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
if ($post && !hash_equals((string)($_SESSION['csrf'] ?? ''), is_string($_POST['csrf'] ?? null) ? $_POST['csrf'] : '')) {
    View::error(400, 'Please try again', 'This page was open too long. Reload it and try again.', true);
}
$_SESSION['csrf'] ??= bin2hex(random_bytes(24));
$text = static fn(string $name): string => is_string($_POST[$name] ?? null) ? $_POST[$name] : '';

if (!Config::isSetUp()) {
    try {
        Setup::key();
    } catch (RuntimeException $exception) {
        View::error(500, 'Setup cannot start', $exception->getMessage(), true);
    }
    if ($post) {
        try {
            Setup::claim($text('key'), $text('password'), $text('confirm'));
            header('Location: setup.php?welcome=1');
            exit;
        } catch (InvalidArgumentException | RuntimeException $exception) {
            $notice = $exception->getMessage();
        }
    }
    View::header('Set up Visit Prep', true);
    echo '<div class="row justify-content-center"><div class="col-lg-10">'
        . '<header class="text-center mb-4"><span class="badge text-bg-primary mb-2">First-time setup</span>'
        . '<h1 class="display-6 fw-semibold">Set up Visit Prep</h1>'
        . '<p class="lead text-secondary">Create an administrator password to protect registration settings.</p></header>'
        . '<section class="card shadow-sm border-0"><div class="card-body p-4">';
    if ($notice !== null) {
        echo '<p class="alert alert-warning" role="alert">' . h($notice) . '</p>';
    }
    echo '<p class="alert alert-info">Read the one-time setup key from <code>var/setup-key.txt</code> on the server. With Compose, run '
        . '<code>docker compose exec app cat /var/lib/visitprep/setup-key.txt</code>.</p>'
        . '<form method="post" class="vstack gap-3">'
        . '<input type="hidden" name="csrf" value="' . h($_SESSION['csrf']) . '">'
        . '<div><label class="form-label" for="setup-key">Setup key</label><input class="form-control" id="setup-key" name="key" required autocomplete="off"></div>'
        . '<div><label class="form-label" for="setup-password">Administrator password</label><input class="form-control" id="setup-password" type="password" name="password" required minlength="12" autocomplete="new-password">'
        . '<div class="form-text">Use at least 12 characters.</div></div>'
        . '<div><label class="form-label" for="setup-confirm">Password again</label><input class="form-control" id="setup-confirm" type="password" name="confirm" required minlength="12" autocomplete="new-password"></div>'
        . '<button class="btn btn-primary btn-lg" type="submit">Create administrator</button></form>'
        . '</div></section></div></div>';
    View::footer();
    exit;
}

if ($post && $text('action') === 'signin') {
    if (Setup::signIn($text('password'))) {
        header('Location: setup.php');
        exit;
    }
    $notice = 'That password is not right.';
} elseif ($post && $text('action') === 'signout') {
    unset($_SESSION['admin']);
} elseif (Setup::isAdmin() && $post) {
    try {
        switch ($text('action')) {
            case 'register':
                $url = rtrim(trim($text('app_url')), '/');
                if (filter_var($url, FILTER_VALIDATE_URL) === false || !preg_match('~^https://~i', $url)) {
                    throw new InvalidArgumentException('Enter the public HTTPS address of Visit Prep.');
                }
                Config::save(['app_url' => $url]);
                $result = null;
                $errors = [];
                foreach (Setup::candidates($text('server')) as $candidate) {
                    try {
                        $result = Registration::register($candidate);
                        break;
                    } catch (RuntimeException $exception) {
                        $errors[] = $exception->getMessage();
                    }
                }
                if ($result === null) {
                    throw new RuntimeException(implode(' ', $errors));
                }
                $notice = 'Registered with ' . $result['issuer'] . ' as client ' . $result['client']['client_id'] . '. Enable it in OpenEMR under Admin > System > API Clients.';
                break;
            case 'settings':
                $url = rtrim(trim($text('app_url')), '/');
                if (filter_var($url, FILTER_VALIDATE_URL) === false || !preg_match('~^https://~i', $url)) {
                    throw new InvalidArgumentException('Enter the public HTTPS address of Visit Prep.');
                }
                Config::save(['app_url' => $url]);
                $notice = 'Saved. Register again if you changed the address.';
                break;
            case 'check':
                $issuer = Config::normalizeIssuer($text('issuer'));
                $client = Config::clientFor($issuer);
                if ($client === null) {
                    throw new InvalidArgumentException('That OpenEMR client is not registered here.');
                }
                $result = SetupActions::checkClient($client);
                if ($result['token'] !== null) {
                    $client['registration_access_token'] = $result['token'];
                }
                $client['checked'] = ['state' => $result['state'], 'detail' => $result['detail'], 'at' => gmdate('c')];
                Config::saveClient($issuer, $client);
                $notice = $result['detail'];
                break;
            case 'questionnaire':
                $result = SetupActions::questionnaire($text('issuer'), $text('token'));
                $notice = $result['detail'];
                break;
            case 'signout':
                unset($_SESSION['admin']);
                break;
        }
    } catch (InvalidArgumentException | RuntimeException $exception) {
        $notice = $exception->getMessage();
    }
}

View::header('Visit Prep administration', true);
if ($notice !== null) {
    echo '<p class="alert ' . (str_starts_with($notice, 'Registered') || str_starts_with($notice, 'Saved.') || str_starts_with($notice, 'OpenEMR reports') || str_starts_with($notice, 'The Visit Prep Questionnaire') ? 'alert-success' : 'alert-warning') . '" role="status">' . h($notice) . '</p>';
}
if (!Setup::isAdmin()) {
    echo '<div class="row justify-content-center"><div class="col-lg-9">'
        . '<header class="text-center mb-4"><span class="badge text-bg-primary mb-2">Administration</span>'
        . '<h1 class="display-6 fw-semibold">Visit Prep</h1><p class="lead text-secondary">Sign in to manage your OpenEMR connection.</p></header>'
        . '<section class="card shadow-sm border-0"><div class="card-body p-4"><h2 class="h4 mb-3">Administrator sign in</h2>'
        . '<form method="post" class="vstack gap-3">'
        . '<input type="hidden" name="csrf" value="' . h($_SESSION['csrf']) . '"><input type="hidden" name="action" value="signin">'
        . '<div><label class="form-label" for="admin-password">Administrator password</label><input class="form-control" id="admin-password" type="password" name="password" required autocomplete="current-password"></div>'
        . '<button class="btn btn-primary" type="submit">Sign in</button></form></div></section></div></div>';
} else {
    echo '<header class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-4">'
        . '<div><span class="badge text-bg-primary mb-2">Administration</span><h1 class="h2 mb-1">Visit Prep</h1>'
        . '<p class="text-secondary mb-0">Manage the app connection and Questionnaire.</p></div>'
        . '<form method="post"><input type="hidden" name="csrf" value="' . h($_SESSION['csrf']) . '"><button class="btn btn-outline-secondary" name="action" value="signout">Sign out</button></form></header>'
        . '<section class="card shadow-sm mb-4"><div class="card-body p-4"><h2 class="h4 mb-3">Connect OpenEMR</h2>'
        . '<form method="post" class="vstack gap-3"><input type="hidden" name="csrf" value="' . h($_SESSION['csrf']) . '">'
        . '<input type="hidden" name="action" value="register">'
        . '<div><label class="form-label" for="app-url">Visit Prep public HTTPS address</label><input class="form-control" id="app-url" type="url" name="app_url" value="' . h(Config::string('app_url')) . '" required></div>'
        . '<div><label class="form-label" for="ehr-url">OpenEMR address</label><input class="form-control" id="ehr-url" type="url" name="server" placeholder="https://openemr.test:9443/apis/default/fhir" required>'
        . '<div class="form-text">Enter the FHIR base URL reachable by this app.</div></div>'
        . '<button class="btn btn-primary align-self-start" type="submit">Save address and register</button></form>'
        . '<div class="alert alert-info mt-4 mb-0">After registration, enable Visit Prep in OpenEMR under <strong>Admin &gt; System &gt; API Clients</strong>. Check only reads the registration; it does not enable the client.</div></div></section>';
    foreach (Config::clients() as $issuer => $client) {
        $checked = is_array($client['checked'] ?? null) ? $client['checked'] : null;
        $state = $checked['state'] ?? 'not checked';
        $label = ['not_enabled' => 'not enabled', 'enabled' => 'enabled', 'unreachable' => 'could not check', 'unknown' => 'not checked'][$state] ?? $state;
        $badgeClass = $state === 'enabled' ? 'text-bg-success' : ($state === 'not_enabled' ? 'text-bg-warning' : 'text-bg-secondary');
        echo '<section class="card shadow-sm mb-4"><div class="card-body p-4"><div class="d-flex flex-wrap justify-content-between align-items-start gap-2">'
            . '<div><h2 class="h5 mb-1">' . h($issuer) . '</h2><p class="text-secondary mb-0">Client <code>' . h((string)$client['client_id']) . '</code></p></div>'
            . '<span class="badge ' . $badgeClass . '">' . h($label) . '</span></div>'
            . ($checked !== null ? '<p class="mt-3 mb-0">' . h((string)$checked['detail']) . '</p>' : '')
            . '<form method="post" class="mt-3"><input type="hidden" name="csrf" value="' . h($_SESSION['csrf']) . '">'
            . '<input type="hidden" name="issuer" value="' . h($issuer) . '"><button class="btn btn-outline-primary" name="action" value="check">Check client status</button></form></div></section>';
    }
    echo '<section class="card shadow-sm mb-4"><div class="card-body p-4"><h2 class="h4">Questionnaire</h2>'
        . '<p class="text-secondary">Provide a staff access token with <code>user/Questionnaire.write</code>. It is used for this request only and is not saved.</p>'
        . '<form method="post" class="vstack gap-3"><input type="hidden" name="csrf" value="' . h($_SESSION['csrf']) . '">'
        . '<input type="hidden" name="action" value="questionnaire">'
        . '<div><label class="form-label" for="questionnaire-issuer">OpenEMR FHIR address</label><input class="form-control" id="questionnaire-issuer" type="url" name="issuer" required></div>'
        . '<div><label class="form-label" for="staff-token">Staff access token</label><input class="form-control" id="staff-token" type="password" name="token" autocomplete="off" required></div>'
        . '<button class="btn btn-primary align-self-start" type="submit">Check or add Questionnaire</button></form></div></section>';
}
if (isset($_GET['welcome'])) {
    echo '<p class="notice ok">Administrator password set. Connect your OpenEMR below.</p>';
}
View::footer();
