<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceMercadoPago\Provider;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use OCA\LibreFinance\Domain\Banking\Connector\FailureCodes;
use OCA\LibreFinance\Domain\Banking\Providers\BankConnectionContext;
use OCA\LibreFinance\Domain\Banking\Providers\ChargeProviderInterface;
use OCA\LibreFinance\Domain\Banking\Providers\ChargeRequest;
use OCA\LibreFinance\Domain\Banking\Providers\ProviderCharge;
use OCA\LibreFinanceMercadoPago\Client\MercadoPagoClient;
use Throwable;

/**
 * Pix and boleto charges through the Orders API. Our charge id is both the
 * order's external reference and the idempotency key, so a lost answer is
 * found by searching and a repeated creation never makes a second order.
 */
final class MercadoPagoCharges implements ChargeProviderInterface {
    /** The order search takes at most 30 days at a time. */
    private const SEARCH_DAYS = 29;
    private const SEARCH_WINDOWS = 13;

    /**
     * @param Closure(BankConnectionContext):MercadoPagoClient $resolver
     * @param ?Closure():int $clock
     */
    public function __construct(private readonly Closure $resolver, private readonly ?Closure $clock = null) {
    }

    public function chargeMethods(BankConnectionContext $context): array {
        try {
            // Both methods come with the same token; whether the account has a Pix key is only known when charging.
            return $this->client($context)->credentials()->has('access-token') ? ChargeRequest::METHODS : [];
        } catch (Throwable $e) {
            throw new DomainException(FailureCodes::read('charge', $e));
        }
    }

    public function createCharge(BankConnectionContext $context, ChargeRequest $request): ProviderCharge {
        try {
            $client = $this->client($context);
        } catch (Throwable $e) {
            // Only the account check ran: no order was sent.
            $code = FailureCodes::read('charge', $e);
            throw new DomainException($code === 'charge_provider_unavailable' ? 'charge_not_sent' : $code);
        }
        $body = OrdersMapper::orderBody($request, $this->now());
        try {
            $order = $client->orderCreate($body, $request->chargeId);
        } catch (Throwable $e) {
            throw new DomainException(FailureCodes::write('charge', $e, 'charge_unconfirmed', 'charge_not_sent'));
        }
        if (($order['status'] ?? null) === 'failed' && ($order['external_reference'] ?? null) === $request->chargeId) {
            // Refused by risk analysis or by the account: nothing payable exists.
            throw new DomainException('charge_rejected');
        }
        try {
            return OrdersMapper::chargeFrom($order, $request);
        } catch (Throwable) {
            // Sent but not understood: the core asks again later through charge().
            throw new DomainException('charge_unconfirmed');
        }
    }

    public function charge(BankConnectionContext $context, ChargeRequest $request, ?string $providerRef): ?ProviderCharge {
        try {
            $client = $this->client($context);
            $providerRef ??= $this->find($client, $request);
            return $providerRef === null ? null : OrdersMapper::chargeFrom($client->order($providerRef), $request);
        } catch (Throwable $e) {
            $code = FailureCodes::read('charge', $e);
            if ($code === 'charge_not_found') {
                return null;
            }
            throw new DomainException($code);
        }
    }

    public function cancelCharge(BankConnectionContext $context, ChargeRequest $request, ?string $providerRef): ProviderCharge {
        $current = $this->charge($context, $request, $providerRef) ?? throw new DomainException('charge_not_found');
        if ($current->status !== ProviderCharge::OPEN) {
            // Paid, expired or cancelled meanwhile: that is the answer.
            return $current;
        }
        try {
            return OrdersMapper::chargeFrom($this->client($context)->orderCancel((string)$current->providerRef,
                'cancel-' . $request->chargeId), $request);
        } catch (Throwable $e) {
            throw new DomainException(FailureCodes::cancel('charge', $e, 'charge_unconfirmed'));
        }
    }

    /** Order id for our charge id, searching from the day the charge was issued; null when there is none. */
    private function find(MercadoPagoClient $client, ChargeRequest $request): ?string {
        $now = new DateTimeImmutable('@' . $this->now());
        $from = (new DateTimeImmutable($request->issuedOn, new DateTimeZone('UTC')))->modify('-1 day');
        $found = null;
        for ($i = 0; $from < $now; $i++) {
            if ($i === self::SEARCH_WINDOWS) {
                // Absence cannot be proven: never let the core send it again.
                throw new DomainException('charge_provider_unavailable');
            }
            $to = min($now, $from->modify('+' . self::SEARCH_DAYS . ' days'));
            foreach ($client->ordersByReference($request->chargeId, $from, $to) as $order) {
                if (($order['external_reference'] ?? null) !== $request->chargeId || !is_string($order['id'] ?? null)) {
                    continue;
                }
                // A paid order wins over any other with the same reference.
                if ($found === null || ($order['status'] ?? null) === 'processed') {
                    $found = $order['id'];
                }
            }
            $from = $to;
        }
        return $found;
    }

    private function client(BankConnectionContext $context): MercadoPagoClient {
        return MercadoPagoProvider::client($context, 'charge', $this->resolver);
    }

    private function now(): int {
        return $this->clock !== null ? (int)($this->clock)() : time();
    }
}
