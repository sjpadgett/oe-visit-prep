<?php

/**
 * Registers Visit Prep with an OpenEMR (OAuth2 dynamic client registration) and saves the client.
 *
 *   php bin/register.php --iss=https://ehr.example/apis/default/fhir
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/src/bootstrap.php';

use OpenEMR\VisitPrep\Config;
use OpenEMR\VisitPrep\Registration;

$options = getopt('', ['iss:', 'help']);
if (!is_string($options['iss'] ?? null) || isset($options['help'])) {
    fwrite(STDERR, "Usage: php bin/register.php --iss=<FHIR base URL>\n");
    exit(2);
}

try {
    $result = Registration::register($options['iss']);
} catch (Throwable $exception) {
    fwrite(STDERR, '✗ ' . $exception->getMessage() . "\n");
    exit(1);
}

fwrite(STDOUT, "✓ Registered with {$result['issuer']}: client {$result['client']['client_id']}\n"
    . '  scopes: ' . implode(' ', $result['scopes']) . "\n"
    . ($result['dropped'] !== [] ? '  not published by this server, left out: ' . implode(' ', $result['dropped']) . "\n" : '')
    . (in_array('patient/QuestionnaireResponse.cu', $result['scopes'], true) ? '' : "  Patients can't send yet: turn on Patient App FHIR Writes and QuestionnaireResponse in OpenEMR, then register again.\n")
    . '  launch URI:   ' . Config::launchUri() . "\n"
    . '  redirect URI: ' . Config::redirectUri() . "\n"
    . "Next: enable the client in OpenEMR (Admin > System > API Clients). The patient portal then lists it under Health Apps.\n");
