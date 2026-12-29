<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceMercadoPago\Listener;

use OCA\LibreFinance\Domain\Banking\Connector\BankConnector;
use OCA\LibreFinance\Domain\Banking\Providers\BankTimeZoneInterface;
use OCA\LibreFinance\Domain\Banking\Providers\RegisterBankProvidersEvent;
use OCA\LibreFinanceMercadoPago\Provider\MercadoPagoProvider;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use Psr\Log\LoggerInterface;

/** @template-implements IEventListener<RegisterBankProvidersEvent> */
final class BankProviderRegistrationListener implements IEventListener {
    public function __construct(private LoggerInterface $logger) {
    }

    public function handle(Event $event): void {
        if (!$event instanceof RegisterBankProvidersEvent) {
            return;
        }
        if (!class_exists(BankConnector::class) || !is_subclass_of(BankConnector::class, BankTimeZoneInterface::class)) {
            // An older core gets no provider rather than a broken event for every bank.
            $this->logger->error('Mercado Pago connector needs a LibreFinance core with the bank connector kit (0.18.74 or later)',
                ['app' => MercadoPagoProvider::APP_ID]);
            return;
        }
        $event->register(MercadoPagoProvider::connector(MercadoPagoProvider::resolver()));
    }
}
