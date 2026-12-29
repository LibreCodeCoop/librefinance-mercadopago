<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceMercadoPago\Provider;

use Closure;
use DomainException;
use OCA\LibreFinance\Domain\Banking\Connector\BankConnector;
use OCA\LibreFinance\Domain\Banking\Connector\ConnectionBinding;
use OCA\LibreFinance\Domain\Banking\Connector\FailureCodes;
use OCA\LibreFinance\Domain\Banking\Connector\Http\CurlTransport;
use OCA\LibreFinance\Domain\Banking\Providers\BankConnectionContext;
use OCA\LibreFinanceMercadoPago\Client\MercadoPagoClient;
use OCA\LibreFinanceMercadoPago\Client\MercadoPagoCredentials;
use Throwable;

/**
 * The Mercado Pago connector: the only place that knows how the parts are put
 * together. Received Pix, balance and payments are left out on purpose, see
 * docs/CAPABILITIES.md; the core kit makes them fail closed.
 */
final class MercadoPagoProvider {
    public const APP_ID = 'librefinance_mercadopago';
    public const ID = 'mercadopago';
    public const NAME = 'Mercado Pago';
    public const PROXY_ENV = 'LIBREFINANCE_MERCADOPAGO_PROXY';
    public const TIMEZONE = 'America/Sao_Paulo';

    /** @var array<string,MercadoPagoClient> clients of this process, so the account check runs once */
    private static array $clients = [];

    private function __construct() {
    }

    /**
     * @param Closure(BankConnectionContext):MercadoPagoClient $resolver
     * @param ?Closure():int $clock
     */
    public static function connector(Closure $resolver, ?Closure $clock = null): BankConnector {
        return new BankConnector(self::APP_ID, self::ID, self::NAME,
            statements: new MercadoPagoStatements($resolver, $clock),
            charges: new MercadoPagoCharges($resolver, $clock),
            timeZone: self::TIMEZONE);
    }

    /** @return Closure(BankConnectionContext):MercadoPagoClient */
    public static function resolver(?string $secretsRoot = null): Closure {
        $transport = Closure::fromCallable(new CurlTransport(self::PROXY_ENV));
        return static function (BankConnectionContext $context) use ($transport, $secretsRoot): MercadoPagoClient {
            $credentials = MercadoPagoCredentials::forContext($context, $secretsRoot);
            // A rotated token gives a new fingerprint, hence a new client.
            $key = implode('|', [$context->credentialReference, (string)$context->providerAccountRef, $credentials->fingerprint()]);
            return self::$clients[$key] ??= new MercadoPagoClient($context, $credentials, $transport);
        };
    }

    /**
     * Client of the connection, after checking that its token belongs to the
     * Mercado Pago user the operator bound to the connection.
     *
     * @param Closure(BankConnectionContext):MercadoPagoClient $resolver
     */
    public static function client(BankConnectionContext $context, string $capability, Closure $resolver): MercadoPagoClient {
        $client = ConnectionBinding::client($context, self::ID, $capability, $resolver, MercadoPagoClient::class,
            static fn (MercadoPagoClient $c): BankConnectionContext => $c->boundContext());
        try {
            $account = $client->accountId();
        } catch (Throwable $e) {
            // "Not found" here says nothing about the charge or statement being asked for.
            $code = FailureCodes::read($capability, $e);
            throw new DomainException($code === $capability . '_not_found' ? $capability . '_provider_unavailable' : $code);
        }
        if ($account !== $context->providerAccountRef) {
            throw new DomainException($capability . '_binding_mismatch');
        }
        return $client;
    }
}
