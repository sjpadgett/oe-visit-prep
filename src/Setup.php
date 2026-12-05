<?php

/**
 * First-run setup and administrator authentication.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\VisitPrep;

use InvalidArgumentException;
use RuntimeException;

final class Setup
{
    private const MIN_PASSWORD = 12;

    public static function isAdmin(): bool
    {
        return is_int($_SESSION['admin'] ?? null) && time() - $_SESSION['admin'] < 7200;
    }

    public static function key(): string
    {
        $file = Config::stateDir() . '/setup-key.txt';
        if (!is_file($file)) {
            $dir = Config::stateDir();
            if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
                throw new RuntimeException("Cannot create {$dir}");
            }
            if (file_put_contents($file, strtoupper(bin2hex(random_bytes(6))) . "\n", LOCK_EX) === false) {
                throw new RuntimeException("Cannot write {$file}");
            }
            chmod($file, 0600);
        }
        return trim((string)file_get_contents($file));
    }

    public static function claim(string $key, string $password, string $confirm): void
    {
        if (!hash_equals(self::key(), strtoupper(trim($key)))) {
            throw new InvalidArgumentException('That setup key is not right. Read var/setup-key.txt from the persistent app state.');
        }
        self::checkPassword($password, $confirm);
        Config::save(['admin_hash' => password_hash($password, PASSWORD_DEFAULT)]);
        @unlink(Config::stateDir() . '/setup-key.txt');
        session_regenerate_id(true);
        $_SESSION['admin'] = time();
    }

    public static function signIn(string $password): bool
    {
        $failures = (int)($_SESSION['admin_failures'] ?? 0);
        if ($failures >= 3) {
            sleep(min(5, $failures - 2));
        }
        $hash = Config::all()['admin_hash'] ?? '';
        if (is_string($hash) && password_verify($password, $hash)) {
            session_regenerate_id(true);
            $_SESSION['admin'] = time();
            unset($_SESSION['admin_failures']);
            return true;
        }
        $_SESSION['admin_failures'] = $failures + 1;
        return false;
    }

    public static function checkPassword(string $password, string $confirm): void
    {
        if (strlen($password) < self::MIN_PASSWORD) {
            throw new InvalidArgumentException('Use a password of at least ' . self::MIN_PASSWORD . ' characters.');
        }
        if (!hash_equals($password, $confirm)) {
            throw new InvalidArgumentException('The two passwords are not the same.');
        }
    }

    /** @return list<string> */
    public static function candidates(string $address): array
    {
        $address = Config::normalizeIssuer($address);
        if ($address !== '' && !preg_match('~^https?://~i', $address)) {
            $address = 'https://' . $address;
        }
        if (filter_var($address, FILTER_VALIDATE_URL) === false) {
            throw new InvalidArgumentException('Enter an OpenEMR address, for example https://ehr.example.org.');
        }
        return preg_match('~/fhir$~i', $address) ? [$address] : [$address . '/apis/default/fhir', $address];
    }
}
