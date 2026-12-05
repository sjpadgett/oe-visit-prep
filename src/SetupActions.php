<?php

declare(strict_types=1);

namespace OpenEMR\VisitPrep;

use RuntimeException;

final class SetupActions
{
    /**
     * @param array<string, mixed> $client
     * @return array{state: string, detail: string, token: ?string}
     */
    public static function checkClient(array $client): array
    {
        if (!is_string($client['registration_client_uri'] ?? null) || !is_string($client['registration_access_token'] ?? null)) {
            return ['state' => 'unknown', 'detail' => 'OpenEMR did not return registration read-back credentials, so enabled status cannot be checked.', 'token' => null];
        }
        try {
            $response = (new Http(Config::verifyTls()))->request('GET', $client['registration_client_uri'], [
                'Authorization' => 'Bearer ' . $client['registration_access_token'],
                'Accept' => 'application/json',
            ]);
        } catch (\Throwable $exception) {
            return ['state' => 'unreachable', 'detail' => $exception->getMessage(), 'token' => null];
        }
        $read = json_decode($response['body'], true);
        if ($response['status'] === 200 && is_array($read) && ($read['client_id'] ?? null) === ($client['client_id'] ?? null)) {
            return ['state' => 'enabled', 'detail' => 'OpenEMR reports this client is registered and enabled.', 'token' => is_string($read['registration_access_token'] ?? null) ? $read['registration_access_token'] : null];
        }
        if ($response['status'] === 404) {
            return ['state' => 'not_enabled', 'detail' => 'OpenEMR did not offer this client (HTTP 404). Enable it in Admin > System > API Clients, then check again.', 'token' => null];
        }
        return ['state' => 'unreachable', 'detail' => "OpenEMR could not confirm this client (HTTP {$response['status']}). Check the registration credentials and server, then try again.", 'token' => null];
    }

    /** @return array{state: string, detail: string} */
    public static function questionnaire(string $issuer, string $token): array
    {
        $issuer = Config::normalizeIssuer($issuer);
        if ($token === '') {
            throw new \InvalidArgumentException('Enter a staff access token with user/Questionnaire.write.');
        }
        $fhir = new Fhir(new Http(Config::verifyTls()), $issuer, $token);
        $existing = $fhir->search('Questionnaire?_count=100');
        if ($existing === null) {
            throw new RuntimeException('Could not search Questionnaires. Check the FHIR address and that the staff token can read Questionnaires.');
        }
        foreach ($existing as $questionnaire) {
            if (Review::isVisitPrep($questionnaire)) {
                return ['state' => 'present', 'detail' => 'The Visit Prep Questionnaire is already present.'];
            }
        }
        $definition = json_decode((string)file_get_contents(dirname(__DIR__) . '/questionnaire/visit-prep.questionnaire.json'), true, 512, JSON_THROW_ON_ERROR);
        $created = $fhir->call('POST', 'Questionnaire', $definition);
        if ($created['status'] === 200 || $created['status'] === 201) {
            return ['state' => 'created', 'detail' => 'The Visit Prep Questionnaire was created.'];
        }
        $detail = Fhir::problem($created['json']);
        if ($created['status'] === 401 || $created['status'] === 403) {
            throw new RuntimeException("OpenEMR refused the request (HTTP {$created['status']}). Use a staff token with user/Questionnaire.write. " . $detail);
        }
        throw new RuntimeException("Questionnaire creation failed (HTTP {$created['status']}). " . $detail);
    }
}
