<?php

/**
 * Dynamic SMART client registration.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\VisitPrep;

use RuntimeException;

final class Registration
{
    /** @return array{issuer: string, client: array<string, mixed>, scopes: list<string>, dropped: list<string>} */
    public static function register(string $issuer): array
    {
        $issuer = Config::normalizeIssuer($issuer);
        $http = new Http(Config::verifyTls());
        $configuration = (new Smart($http))->discover($issuer);
        $offered = is_array($configuration['scopes_supported'] ?? null) ? $configuration['scopes_supported'] : null;
        $wanted = explode(' ', Smart::SCOPES);
        $scopes = $offered === null ? $wanted : array_values(array_filter($wanted, static fn(string $scope): bool => in_array($scope, $offered, true)));
        $dropped = array_values(array_diff($wanted, $scopes));
        foreach (Smart::REQUIRED as $required) {
            if (!in_array($required, $scopes, true)) {
                throw new RuntimeException("The server does not publish {$required}; Visit Prep needs it. Is the FHIR API on?");
            }
        }
        $endpoint = is_string($configuration['registration_endpoint'] ?? null) && $configuration['registration_endpoint'] !== ''
            ? $configuration['registration_endpoint']
            : (string)preg_replace('~/authorize/?$~', '/registration', (string)$configuration['authorization_endpoint']);
        $payload = [
            'application_type' => 'private',
            'client_name' => Config::string('app_name'),
            'contacts' => [Config::string('contact')],
            'redirect_uris' => [Config::redirectUri()],
            'initiate_login_uri' => Config::launchUri(),
            'launch_uris' => [Config::launchUri()],
            'grant_types' => ['authorization_code'],
            'response_types' => ['code'],
            'token_endpoint_auth_method' => 'client_secret_post',
            'scope' => implode(' ', $scopes),
        ];
        $response = $http->request('POST', $endpoint, [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
        ], json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $client = json_decode($response['body'], true);
        if ($response['status'] < 200 || $response['status'] >= 300 || !is_array($client) || !is_string($client['client_id'] ?? null)) {
            $reason = is_array($client) ? (string)($client['error_description'] ?? $client['error'] ?? '') : substr(strip_tags($response['body']), 0, 300);
            throw new RuntimeException("Registration at {$endpoint} failed (HTTP {$response['status']}): {$reason}");
        }
        $saved = array_filter([
            'client_id' => $client['client_id'],
            'client_secret' => $client['client_secret'] ?? null,
            'scope' => implode(' ', $scopes),
            'registration_client_uri' => $client['registration_client_uri'] ?? null,
            'registration_access_token' => $client['registration_access_token'] ?? null,
            'registered' => gmdate('c'),
        ], static fn($value) => $value !== null);
        Config::saveClient($issuer, $saved);
        return ['issuer' => $issuer, 'client' => $saved, 'scopes' => $scopes, 'dropped' => $dropped];
    }
}
