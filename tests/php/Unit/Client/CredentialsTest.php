<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceMercadoPago\Tests\Unit\Client;

use OCA\LibreFinanceMercadoPago\Client\MercadoPagoCredentials;
use OCA\LibreFinanceMercadoPago\Tests\Unit\Support\FakeMercadoPago;
use PHPUnit\Framework\TestCase;

final class CredentialsTest extends TestCase {
    public function testReadsOwnerOnlyFilesAndSeesARotation(): void {
        $root = FakeMercadoPago::secrets(['access-token' => 'first']);
        $before = MercadoPagoCredentials::forContext(FakeMercadoPago::context(), $root);
        $this->assertSame('first', $before->value('access-token'));
        $this->assertFalse($before->has('webhook-secret'));
        file_put_contents($root . '/mercadopago/space-1/account-2/access-token', 'second');
        $after = MercadoPagoCredentials::forContext(FakeMercadoPago::context(), $root);
        $this->assertNotSame($before->fingerprint(), $after->fingerprint());
        $this->assertStringNotContainsString('second', $after->fingerprint());
    }

    public function testRefusesAWorldReadableToken(): void {
        $root = FakeMercadoPago::secrets(['access-token' => 'x'], 0644);
        $this->assertFalse(MercadoPagoCredentials::forContext(FakeMercadoPago::context(), $root)->has('access-token'));
    }

    public function testAMissingDirectoryIsUnavailable(): void {
        $this->expectExceptionMessage('mercadopago_credentials_unavailable');
        MercadoPagoCredentials::forContext(FakeMercadoPago::context(), '/nonexistent');
    }
}
