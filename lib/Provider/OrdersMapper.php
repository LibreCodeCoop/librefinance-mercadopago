<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceMercadoPago\Provider;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use InvalidArgumentException;
use OCA\LibreFinance\Domain\Banking\Connector\Money;
use OCA\LibreFinance\Domain\Banking\Providers\ChargeRequest;
use OCA\LibreFinance\Domain\Banking\Providers\ProviderCharge;
use RuntimeException;

/**
 * Pure rules for the Orders API: one online order with one Pix or boleto
 * payment. The order carries our charge id as external_reference.
 */
final class OrdersMapper {
    /** Limits of transactions.payments.expiration_time for Pix. */
    public const PIX_MIN_SECONDS = 1800;
    public const MAX_DAYS = 30;
    private const DAY = 86400;

    private function __construct() {
    }

    /** @throws DomainException charge_payer_invalid, charge_rejected (a due date Mercado Pago does not accept) */
    public static function orderBody(ChargeRequest $request, int $now): array {
        $pix = $request->method === ChargeRequest::PIX;
        $amount = Money::decimal($request->amountCents);
        $body = [
            'type' => 'online',
            'processing_mode' => 'automatic',
            'external_reference' => $request->chargeId,
            'total_amount' => $amount,
            'payer' => self::payer($request),
            'transactions' => ['payments' => [[
                'amount' => $amount,
                'payment_method' => $pix ? ['id' => 'pix', 'type' => 'bank_transfer'] : ['id' => 'boleto', 'type' => 'ticket'],
                'expiration_time' => $pix ? self::pixExpiration($request, $now) : self::boletoExpiration($request, $now),
            ]]],
        ];
        $description = self::text($request->description, 140);
        if ($description !== '') {
            $body['description'] = $description;
        }
        return $body;
    }

    /**
     * One order to the core charge object.
     *
     * @throws RuntimeException bank_api_response_invalid: not this charge, or a state that needs a person
     */
    public static function chargeFrom(array $order, ChargeRequest $request): ProviderCharge {
        $payments = $order['transactions']['payments'] ?? null;
        $payment = is_array($payments) ? ($payments[0] ?? null) : null;
        $id = $order['id'] ?? null;
        if (($order['external_reference'] ?? null) !== $request->chargeId || !is_string($id) || !is_array($payment)
            || count($payments) !== 1) {
            throw self::invalid();
        }
        $amount = Money::centsFromNumber($order['total_amount'] ?? null);
        $method = is_array($payment['payment_method'] ?? null) ? $payment['payment_method'] : [];
        $expected = $request->method === ChargeRequest::PIX ? 'pix' : 'boleto';
        if ($amount !== $request->amountCents || ($method['id'] ?? null) !== $expected
            || (isset($order['currency']) && $order['currency'] !== 'BRL')) {
            throw self::invalid();
        }
        $status = self::status($order['status'] ?? null, $order['status_detail'] ?? null, $payment['status'] ?? null);
        $paid = $paidAt = $paymentRef = null;
        if ($status === ProviderCharge::PAID) {
            $paid = Money::centsFromNumber($payment['paid_amount'] ?? $order['total_paid_amount'] ?? null);
            // The order has no payment date: its last update is the approval, until a refund touches it.
            $paidAt = self::instant($order['last_updated_date'] ?? null);
            $paymentRef = self::endToEndId($method['e2e_id'] ?? null);
        }
        $line = self::digits($method['digitable_line'] ?? null, 47);
        try {
            return new ProviderCharge($status, $amount, $id, self::printable($method['qr_code'] ?? null, 512), $line,
                $line === null ? null : self::barcodeFromLine($line), $paid, $paidAt, $paymentRef);
        } catch (InvalidArgumentException) {
            throw self::invalid();
        }
    }

    private static function status(mixed $order, mixed $detail, mixed $payment): string {
        if ($detail === 'expired' || $payment === 'expired') {
            return ProviderCharge::EXPIRED;
        }
        return match ($order) {
            'created', 'processing', 'action_required', 'in_review' => ProviderCharge::OPEN,
            'processed' => ProviderCharge::PAID,
            // Refunded in full before we saw it paid: there is no money to settle the invoice with.
            'canceled', 'failed', 'refunded' => ProviderCharge::CANCELLED,
            // charged_back and anything new: never guessed.
            default => throw self::invalid(),
        };
    }

    /** @throws DomainException charge_payer_invalid */
    private static function payer(ChargeRequest $request): array {
        $payer = $request->payer;
        $email = filter_var((string)$payer->email, FILTER_VALIDATE_EMAIL);
        $names = explode(' ', self::text($payer->name, 200), 2);
        if ($email === false || $names[0] === '') {
            throw new DomainException('charge_payer_invalid');
        }
        $out = ['email' => $email, 'first_name' => $names[0]];
        if (isset($names[1])) {
            $out['last_name'] = $names[1];
        }
        if ($payer->taxId !== null) {
            $out['identification'] = ['type' => strlen($payer->taxId) === 14 ? 'CNPJ' : 'CPF', 'number' => $payer->taxId];
        }
        if ($request->method === ChargeRequest::PIX) {
            return $out;
        }
        $address = [
            'street_name' => self::text($payer->addressLine, 255),
            // The core keeps the number inside the address line; "N/A" is Mercado Pago's value for that.
            'street_number' => 'N/A',
            'zip_code' => (string)preg_replace('/[^0-9]/', '', (string)$payer->postalCode),
            'neighborhood' => self::text($payer->district, 255),
            'state' => strtoupper(trim((string)$payer->region)),
            'city' => self::text($payer->city, 255),
        ];
        if ($payer->taxId === null || in_array('', $address, true) || !preg_match('/^[0-9]{8}$/D', $address['zip_code'])
            || !preg_match('/^[A-Z]{2}$/D', $address['state'])) {
            throw new DomainException('charge_payer_invalid');
        }
        return $out + ['address' => $address];
    }

    /** Pix stays payable until the end of the due date (Brasília) or for the requested time, never past 30 days. */
    private static function pixExpiration(ChargeRequest $request, int $now): string {
        $seconds = $request->expiresInSeconds;
        if ($request->dueOn !== null) {
            $seconds = (new DateTimeImmutable($request->dueOn . ' 23:59:59', self::zone()))->getTimestamp() - $now;
        }
        if ($seconds > self::MAX_DAYS * self::DAY) {
            throw new DomainException('charge_rejected');
        }
        $seconds = max(self::PIX_MIN_SECONDS, $seconds);
        return sprintf('P%dDT%dH%dM%dS', intdiv($seconds, self::DAY), intdiv($seconds % self::DAY, 3600),
            intdiv($seconds % 3600, 60), $seconds % 60);
    }

    /** A boleto is due a whole number of days after today, from 1 to 30. */
    private static function boletoExpiration(ChargeRequest $request, int $now): string {
        $today = new DateTimeImmutable((new DateTimeImmutable('@' . $now))->setTimezone(self::zone())->format('Y-m-d'));
        $days = (int)$today->diff(new DateTimeImmutable((string)$request->dueOn))->format('%r%a');
        if ($days < 1 || $days > self::MAX_DAYS) {
            throw new DomainException('charge_rejected');
        }
        return 'P' . $days . 'D';
    }

    /** 47-digit typeable line ("linha digitável") to its 44-digit barcode (FEBRABAN layout). */
    public static function barcodeFromLine(string $line): string {
        return substr($line, 0, 4) . $line[32] . substr($line, 33, 14) . substr($line, 4, 5) . substr($line, 10, 10)
            . substr($line, 21, 10);
    }

    /** Pix end-to-end id; Mercado Pago writes it with a "PIX" prefix. */
    private static function endToEndId(mixed $value): ?string {
        return is_string($value) && preg_match('/^(?:PIX)?([ED][A-Za-z0-9]{1,63})$/D', $value, $m) ? $m[1] : null;
    }

    private static function instant(mixed $value): int {
        if (!is_string($value) || !preg_match('/^(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2})(?:\.\d+)?(Z|[+-]\d{2}:\d{2})$/D', $value, $m)) {
            throw self::invalid();
        }
        $at = DateTimeImmutable::createFromFormat('Y-m-d\TH:i:sP', $m[1] . $m[2]);
        return $at === false ? throw self::invalid() : $at->getTimestamp();
    }

    private static function digits(mixed $value, int $length): ?string {
        $digits = is_string($value) ? preg_replace('/[^0-9]/', '', $value) : null;
        return is_string($digits) && strlen($digits) === $length ? $digits : null;
    }

    private static function printable(mixed $value, int $max): ?string {
        return is_string($value) && strlen($value) <= $max && preg_match('/^[\x20-\x7E]+$/D', $value) ? $value : null;
    }

    private static function text(?string $value, int $max): string {
        return mb_substr(trim((string)preg_replace('/\s+/u', ' ', (string)$value)), 0, $max);
    }

    private static function zone(): DateTimeZone {
        return new DateTimeZone(MercadoPagoProvider::TIMEZONE);
    }

    private static function invalid(): RuntimeException {
        return new RuntimeException('bank_api_response_invalid');
    }
}
