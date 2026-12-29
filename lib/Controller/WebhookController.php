<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceMercadoPago\Controller;

use OCA\LibreFinance\Domain\Banking\BankConnectionService;
use OCA\LibreFinance\Domain\Banking\ChargeService;
use OCA\LibreFinanceMercadoPago\AppInfo\Application;
use OCA\LibreFinanceMercadoPago\Client\MercadoPagoCredentials;
use OCA\LibreFinanceMercadoPago\Provider\MercadoPagoProvider;
use OCA\LibreFinanceMercadoPago\Webhook\WebhookSignature;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\AppFramework\Http\Attribute\BruteForceProtection;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/**
 * Webhook of one connection, set by the operator in the Mercado Pago panel. A
 * valid signature is what authorizes a call; the body is never read. A call is
 * only a hint to ask Mercado Pago for the open charges again.
 */
final class WebhookController extends Controller {
    public const DEBOUNCE_SECONDS = 5;

    public function __construct(IRequest $request,
        private BankConnectionService $connections,
        private ChargeService $charges,
        private IAppConfig $config,
        private ITimeFactory $time,
        private LoggerInterface $logger) {
        parent::__construct(Application::APP_ID, $request);
    }

    #[PublicPage]
    #[NoCSRFRequired]
    #[BruteForceProtection(action: 'librefinance_mercadopago_webhook')]
    #[AnonRateLimit(limit: 60, period: 60)]
    #[FrontpageRoute(verb: 'POST', url: '/webhook/{space}/{connection}', requirements: ['space' => '\d+', 'connection' => '\d+'])]
    public function receive(int $space, int $connection): JSONResponse {
        if (!$this->signed($space, $connection)) {
            // The same answer for an unknown connection, a missing secret and a bad signature.
            $response = new JSONResponse([], Http::STATUS_UNAUTHORIZED);
            $response->throttle();
            return $response;
        }
        return new JSONResponse(['status' => $this->hint($space, $connection)]);
    }

    private function signed(int $space, int $connection): bool {
        try {
            $context = $this->connections->requireScheduledExecutionContext($space, $connection);
            return $context->providerId === MercadoPagoProvider::ID && WebhookSignature::valid(
                $this->request->getHeader('X-Signature'), $this->request->getHeader('X-Request-Id'),
                // PHP turns the "data.id" of the query string into "data_id".
                (string)$this->request->getParam('data_id', ''),
                MercadoPagoCredentials::forContext($context)->value('webhook-secret'));
        } catch (\Throwable) {
            return false;
        }
    }

    private function hint(int $space, int $connection): string {
        $key = 'hint_' . $connection;
        $now = $this->time->getTime();
        if ($now - $this->config->getValueInt(Application::APP_ID, $key, 0, lazy: true) < self::DEBOUNCE_SECONDS) {
            return 'debounced';
        }
        $this->config->setValueInt(Application::APP_ID, $key, $now, lazy: true);
        try {
            $this->charges->refreshConnection($space, $connection);
            return 'refreshed';
        } catch (\Throwable $e) {
            // Acknowledged anyway: the scheduled charge job reads the same charges again.
            $code = $e instanceof \DomainException && preg_match('/\A[a-z][a-z0-9_]{1,80}\z/D', $e->getMessage()) === 1
                ? $e->getMessage() : 'charge_refresh_failed';
            $this->logger->warning('Mercado Pago charge refresh failed', ['app' => Application::APP_ID,
                'connection' => $connection, 'code' => $code]);
            return 'deferred';
        }
    }
}
