<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceMercadoPago\Tests\Unit\Provider;

use DateTimeImmutable;
use OCA\LibreFinanceMercadoPago\Provider\MercadoPagoProvider;
use OCA\LibreFinanceMercadoPago\Tests\Unit\Support\FakeMercadoPago;
use PHPUnit\Framework\TestCase;

final class ConnectorTest extends TestCase {
    public function testOffersOnlyStatementsAndCharges(): void {
        $connector = MercadoPagoProvider::connector((new FakeMercadoPago())->resolver());
        $this->assertSame(['statements', 'charges'], $connector->capabilities());
        $this->assertSame(['librefinance_mercadopago', 'mercadopago', 'America/Sao_Paulo'],
            [$connector->appId(), $connector->id(), $connector->bankTimeZone()]);
        $this->assertSame([], $connector->outboundCapabilities(FakeMercadoPago::context()));
        $this->expectExceptionMessage('pix_provider_unavailable');
        $connector->receivedPix(FakeMercadoPago::context(), new DateTimeImmutable('-1 day'), new DateTimeImmutable());
    }

    public function testMissingCredentialsFailClosed(): void {
        $connector = MercadoPagoProvider::connector(MercadoPagoProvider::resolver('/nonexistent'));
        $this->expectExceptionMessage('charge_provider_unavailable');
        $connector->chargeMethods(FakeMercadoPago::context());
    }
}
