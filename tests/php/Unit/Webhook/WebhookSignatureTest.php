<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceMercadoPago\Tests\Unit\Webhook;

use OCA\LibreFinanceMercadoPago\Webhook\WebhookSignature;
use PHPUnit\Framework\TestCase;

final class WebhookSignatureTest extends TestCase {
    private const SECRET = 'synthetic-secret';

    private static function sign(string $manifest): string {
        return 'ts=1742505638683,v1=' . hash_hmac('sha256', $manifest, self::SECRET);
    }

    public function testTheIdIsSignedInLowerCaseOrAsReceived(): void {
        $signature = self::sign('id:ord01m28p;request-id:req-1;ts:1742505638683;');
        $this->assertTrue(WebhookSignature::valid($signature, 'req-1', 'ORD01M28P', self::SECRET));
        $this->assertTrue(WebhookSignature::valid(self::sign('id:ORD01M28P;request-id:req-1;ts:1742505638683;'),
            'req-1', 'ORD01M28P', self::SECRET));
        $this->assertFalse(WebhookSignature::valid($signature, 'req-1', 'ORD01M28Q', self::SECRET));
        $this->assertFalse(WebhookSignature::valid($signature, 'req-2', 'ORD01M28P', self::SECRET));
        $this->assertFalse(WebhookSignature::valid($signature, 'req-1', 'ORD01M28P', 'other'));
    }

    public function testAbsentPartsAreLeftOutOfTheManifest(): void {
        $this->assertTrue(WebhookSignature::valid(self::sign('ts:1742505638683;'), '', '', self::SECRET));
    }

    public function testMalformedOrUnsignedIsRefused(): void {
        foreach (['', 'ts=1', 'v1=' . str_repeat('a', 64), 'ts=x,v1=' . str_repeat('a', 64), 'garbage'] as $header) {
            $this->assertFalse(WebhookSignature::valid($header, 'req-1', 'ORD', self::SECRET));
        }
        $this->assertFalse(WebhookSignature::valid('ts=1,v1=' . hash_hmac('sha256', 'ts:1;', ''), '', '', ''));
    }
}
