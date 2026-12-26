<?php

declare(strict_types=1);

namespace App\Web;

/**
 * Schutz gegen Anfragen von fremden Seiten. Das Merkmal liegt in einem eigenen
 * Cookie und muss in jedem Formular mitgeschickt werden; ein fremdes Skript
 * kann das Cookie nicht auslesen und den Wert daher nicht mitsenden.
 */
final class Csrf
{
    private const COOKIE = 'foyer_csrf';
    private const FIELD  = '_token';

    public function token(): string
    {
        $existing = $_COOKIE[self::COOKIE] ?? '';

        if ($existing !== '' && strlen($existing) === 64) {
            return $existing;
        }

        $token = bin2hex(random_bytes(32));

        setcookie(self::COOKIE, $token, [
            'expires'  => time() + 30 * 24 * 3600,
            'path'     => '/',
            'httponly' => false,
            'samesite' => 'Lax',
            'secure'   => Anfrage::istGesichert(),
        ]);

        $_COOKIE[self::COOKIE] = $token;

        return $token;
    }

    public function check(): bool
    {
        $expected = $_COOKIE[self::COOKIE] ?? '';
        $given    = (string) ($_POST[self::FIELD] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');

        return $expected !== '' && hash_equals($expected, $given);
    }
}
