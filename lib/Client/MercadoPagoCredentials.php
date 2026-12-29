<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceMercadoPago\Client;

use DomainException;
use OCA\LibreFinance\Domain\Banking\Providers\BankConnectionContext;

/**
 * Credentials of one connection, provisioned by the operator as files in
 * <secrets dir>/mercadopago/space-<S>/account-<A>/ (owner-only, never in app settings):
 *
 *  access-token    Access Token of the Mercado Pago application (test or production)
 *  webhook-secret  "secret signature" of the application's webhook configuration (optional)
 *
 * Mercado Pago has no separate sandbox host: the token decides the environment.
 */
final class MercadoPagoCredentials {
    public const SECRETS_ENV = 'LIBREFINANCE_MERCADOPAGO_SECRETS_DIR';
    public const FILES = ['access-token', 'webhook-secret'];
    private const MAX = 8192;

    /** @param array<string,string> $values */
    private function __construct(private readonly string $dir, private readonly array $values) {
    }

    /** Reads the connection's directory; a missing or unsafe one is mercadopago_credentials_unavailable. */
    public static function forContext(BankConnectionContext $context, ?string $root = null): self {
        $root ??= (string)getenv(self::SECRETS_ENV);
        $dir = rtrim($root, '/') . '/mercadopago/space-' . $context->spaceId . '/account-' . $context->bankAccountId;
        if ($root === '' || $context->providerId !== 'mercadopago' || !is_dir($dir) || is_link($dir)) {
            throw new DomainException('mercadopago_credentials_unavailable');
        }
        $values = [];
        foreach (self::FILES as $name) {
            $value = self::read($dir . '/' . $name);
            if ($value !== null) {
                $values[$name] = $value;
            }
        }
        return new self($dir, $values);
    }

    /** Changes whenever a credential value changes; never reveals one. */
    public function fingerprint(): string {
        return hash('sha256', $this->dir . "\0" . json_encode($this->values));
    }

    public function has(string $name): bool {
        return isset($this->values[$name]);
    }

    public function value(string $name): string {
        return $this->values[$name] ?? throw new DomainException('mercadopago_credentials_unavailable');
    }

    /** One short secret file: owner-only, no symlink, single line. */
    private static function read(string $path): ?string {
        if (!is_file($path) || is_link($path)) {
            return null;
        }
        $perms = @fileperms($path);
        if ($perms === false || ($perms & 0o077) !== 0) {
            // Group- or world-readable secrets are refused, not silently used.
            return null;
        }
        $raw = @file_get_contents($path, false, null, 0, self::MAX + 1);
        if (!is_string($raw) || strlen($raw) > self::MAX) {
            return null;
        }
        $value = trim($raw);
        return $value === '' || preg_match('/[^\x21-\x7E]/', $value) ? null : $value;
    }
}
