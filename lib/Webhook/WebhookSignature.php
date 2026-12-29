<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceMercadoPago\Webhook;

/**
 * Pure rule for the "x-signature" header: HMAC-SHA256 of
 * "id:<data.id>;request-id:<x-request-id>;ts:<ts>;" with the
 * application's secret. An absent id or request id is left out.
 *
 * The timestamp is not checked against the clock: Mercado Pago repeats a
 * notification for hours, and replaying one only makes us read the bank again.
 */
final class WebhookSignature {
    private function __construct() {
    }

    public static function valid(string $signature, string $requestId, string $dataId, string $secret): bool {
        $parts = [];
        foreach (explode(',', $signature) as $part) {
            $pair = explode('=', $part, 2);
            if (count($pair) === 2) {
                $parts[trim($pair[0])] = trim($pair[1]);
            }
        }
        if ($secret === '' || preg_match('/^[0-9]{1,20}$/D', $parts['ts'] ?? '') !== 1
            || preg_match('/^[0-9a-f]{64}$/D', $parts['v1'] ?? '') !== 1) {
            return false;
        }
        // The documentation says the id is signed in lower case; the official SDK signs it as received.
        foreach (array_unique([strtolower($dataId), $dataId]) as $id) {
            $manifest = ($id === '' ? '' : 'id:' . $id . ';')
                . ($requestId === '' ? '' : 'request-id:' . $requestId . ';') . 'ts:' . $parts['ts'] . ';';
            if (hash_equals(hash_hmac('sha256', $manifest, $secret), $parts['v1'])) {
                return true;
            }
        }
        return false;
    }
}
