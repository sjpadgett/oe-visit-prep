<?php

/**
 * Configuration and registered clients in the persistent state directory.
 *
 * The client list is also the issuer allowlist: the app only launches against a FHIR server it
 * is registered with, so a forged ?iss= never receives a code or a token.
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

final class Config
{
    /** @var array<string, mixed>|null */
    private static ?array $config = null;

    /** @return array<string, mixed> */
    public static function all(): array
    {
        if (self::$config === null) {
            $override = getenv('VISITPREP_CONFIG');
            $file = is_string($override) && $override !== '' ? $override : dirname(__DIR__) . '/config.php';
            $loaded = is_file($file) ? require $file : [];
            if (!is_array($loaded)) {
                throw new RuntimeException('config.php must return an array.');
            }
            $saved = self::readState();
            $appUrl = getenv('VISITPREP_APP_URL');
            $defaults = [
                'app_url' => self::detectedAppUrl(),
                'verify_tls' => true,
                'clients_file' => self::stateDir() . '/clients.json',
                'contact' => 'admin@example.org',
            ];
            if (is_string($appUrl) && $appUrl !== '') {
                $defaults['app_url'] = $appUrl;
            }
            self::$config = array_merge($defaults, $loaded, $saved);
            if (!is_string(self::$config['app_url']) || self::$config['app_url'] === '') {
                self::$config['app_url'] = self::detectedAppUrl();
            }
            self::$config['app_name'] ??= 'Visit Prep';
            self::$config['app_url'] = rtrim((string)self::$config['app_url'], '/');
        }

        return self::$config;
    }

    public static function string(string $key): string
    {
        $value = self::all()[$key] ?? '';
        return is_string($value) ? $value : '';
    }

    public static function verifyTls(): bool
    {
        return (bool)(self::all()['verify_tls'] ?? true);
    }

    public static function stateDir(): string
    {
        $override = getenv('VISITPREP_VAR');
        return is_string($override) && $override !== '' ? rtrim($override, '/\\') : dirname(__DIR__) . '/var';
    }

    /** @return array<string, mixed> */
    private static function readState(): array
    {
        $file = self::stateDir() . '/config.json';
        $state = is_file($file) ? json_decode((string)file_get_contents($file), true) : [];
        return is_array($state) ? $state : [];
    }

    /** @param array<string, mixed> $changes */
    public static function save(array $changes): void
    {
        $state = array_merge(self::readState(), $changes);
        $dir = self::stateDir();
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException("Cannot create {$dir}");
        }
        $file = $dir . '/config.json';
        $tmp = $file . '.' . bin2hex(random_bytes(4));
        if (file_put_contents($tmp, json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n", LOCK_EX) === false
            || !rename($tmp, $file)) {
            @unlink($tmp);
            throw new RuntimeException("Cannot write {$file}");
        }
        @chmod($file, 0600);
        self::$config = null;
    }

    public static function isSetUp(): bool
    {
        return is_string(self::readState()['admin_hash'] ?? null);
    }

    public static function detectedAppUrl(): string
    {
        $host = (string)($_SERVER['HTTP_X_FORWARDED_HOST'] ?? $_SERVER['HTTP_HOST'] ?? 'localhost');
        $scheme = strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''));
        if ($scheme === '') {
            $scheme = (($_SERVER['HTTPS'] ?? '') !== '' && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        }
        return $scheme . '://' . explode(',', $host)[0];
    }

    public static function launchUri(): string
    {
        return self::string('app_url') . '/launch.php';
    }

    public static function redirectUri(): string
    {
        return self::string('app_url') . '/callback.php';
    }

    public static function normalizeIssuer(string $issuer): string
    {
        return rtrim(trim($issuer), '/');
    }

    /** @return array<string, array<string, mixed>> issuer => client */
    public static function clients(): array
    {
        $file = self::string('clients_file');
        $decoded = is_file($file) ? json_decode((string)file_get_contents($file), true) : null;
        $clients = [];
        foreach (is_array($decoded) ? $decoded : [] as $issuer => $client) {
            if (is_string($issuer) && is_array($client) && is_string($client['client_id'] ?? null)) {
                $clients[self::normalizeIssuer($issuer)] = $client;
            }
        }
        return $clients;
    }

    /** @return array<string, mixed>|null */
    public static function clientFor(string $issuer): ?array
    {
        return self::clients()[self::normalizeIssuer($issuer)] ?? null;
    }

    /** @param array<string, mixed> $client */
    public static function saveClient(string $issuer, array $client): void
    {
        $file = self::string('clients_file');
        $dir = dirname($file);
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException("Cannot create {$dir}");
        }
        $clients = self::clients();
        $clients[self::normalizeIssuer($issuer)] = $client;
        if (file_put_contents($file, json_encode($clients, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n", LOCK_EX) === false) {
            throw new RuntimeException("Cannot write {$file}");
        }
        @chmod($file, 0600);
    }
}
