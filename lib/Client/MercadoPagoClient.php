<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceMercadoPago\Client;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use InvalidArgumentException;
use OCA\LibreFinance\Domain\Banking\Connector\Http\HttpFailure;
use OCA\LibreFinance\Domain\Banking\Connector\Http\HttpRequest;
use OCA\LibreFinance\Domain\Banking\Connector\Http\HttpResponse;
use OCA\LibreFinance\Domain\Banking\Providers\BankConnectionContext;
use RuntimeException;

/**
 * HTTP calls of one Mercado Pago connection. This class only speaks HTTP and
 * returns decoded answers; mapping to LibreFinance values lives in the providers.
 *
 * Errors: HttpFailure (status answered), RuntimeException('bank_api_response_invalid')
 * for answers that do not parse, DomainException('mercadopago_credentials_unavailable').
 */
class MercadoPagoClient {
    public const HOST = 'api.mercadopago.com';
    private const ORDER_ID = '/^[A-Za-z0-9_-]{1,64}$/D';
    private const FILE_NAME = '/^[A-Za-z0-9][A-Za-z0-9._-]{0,190}$/D';
    private const REPORT = '/v1/account/release_report';

    private ?string $accountId = null;

    /** @param Closure(HttpRequest):HttpResponse $transport */
    public function __construct(
        private readonly BankConnectionContext $context,
        private readonly MercadoPagoCredentials $credentials,
        private readonly Closure $transport,
    ) {
    }

    public function boundContext(): BankConnectionContext {
        return $this->context;
    }

    public function credentials(): MercadoPagoCredentials {
        return $this->credentials;
    }

    /** Mercado Pago user id that owns the token; read once per client (a rotated token gives a new client). */
    public function accountId(): string {
        if ($this->accountId === null) {
            $id = $this->call('GET', '/users/me')->json()['id'] ?? null;
            if (!is_int($id) && !(is_string($id) && ctype_digit($id))) {
                throw new RuntimeException('bank_api_response_invalid');
            }
            $this->accountId = (string)$id;
        }
        return $this->accountId;
    }

    // ---- Orders API ----------------------------------------------------------

    public function orderCreate(array $body, string $idempotencyKey): array {
        return $this->call('POST', '/v1/orders', $body, $idempotencyKey)->json();
    }

    public function order(string $orderId): array {
        return $this->call('GET', '/v1/orders/' . self::path($orderId, self::ORDER_ID))->json();
    }

    public function orderCancel(string $orderId, string $idempotencyKey): array {
        return $this->call('POST', '/v1/orders/' . self::path($orderId, self::ORDER_ID) . '/cancel', null, $idempotencyKey)->json();
    }

    /**
     * Orders created in [$from, $to] (at most 30 days) with our external reference.
     *
     * @return list<array>
     */
    public function ordersByReference(string $reference, DateTimeImmutable $from, DateTimeImmutable $to): array {
        return self::items($this->call('GET', '/v1/orders?' . http_build_query([
            'begin_date' => self::utc($from), 'end_date' => self::utc($to), 'external_reference' => $reference,
            'page' => 1, 'page_size' => 100,
        ]))->json()['data'] ?? []);
    }

    // ---- Releases report -----------------------------------------------------

    /** Finished CSV reports of exactly this period, newest first. @return list<array> */
    public function reports(DateTimeImmutable $begin, DateTimeImmutable $end): array {
        return self::items($this->call('GET', self::REPORT . '/search?' . http_build_query([
            'begin_date' => self::utc($begin), 'end_date' => self::utc($end), 'format' => 'CSV', 'limit' => 30,
        ]))->json()['results'] ?? []);
    }

    /** Report tasks of the account, including those still being generated. @return list<array> */
    public function reportTasks(): array {
        return self::items($this->call('GET', self::REPORT . '/list')->json());
    }

    public function reportRequest(DateTimeImmutable $begin, DateTimeImmutable $end): void {
        $this->call('POST', self::REPORT, ['begin_date' => self::utc($begin), 'end_date' => self::utc($end)])->json();
    }

    public function reportFile(string $fileName): string {
        $response = $this->call('GET', self::REPORT . '/' . self::path($fileName, self::FILE_NAME));
        if (!$response->ok()) {
            throw new HttpFailure($response->status, $response->header('retry-after'));
        }
        return (string)$response->body;
    }

    /** Report configuration of the account, or null when there is none yet. */
    public function reportConfig(): ?array {
        try {
            $config = $this->call('GET', self::REPORT . '/config')->json();
        } catch (HttpFailure $e) {
            if ($e->status === 404) {
                return null;
            }
            throw $e;
        }
        return $config === [] ? null : $config;
    }

    public function saveReportConfig(array $config, bool $exists): void {
        $this->call($exists ? 'PUT' : 'POST', self::REPORT . '/config', $config)->json();
    }

    // ---- plumbing ------------------------------------------------------------

    private function call(string $method, string $path, ?array $body = null, ?string $idempotencyKey = null): HttpResponse {
        $headers = ['Authorization: Bearer ' . $this->credentials->value('access-token'), 'Accept: application/json'];
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
        }
        if ($idempotencyKey !== null) {
            $headers[] = 'X-Idempotency-Key: ' . $idempotencyKey;
        }
        $response = ($this->transport)(new HttpRequest($method, 'https://' . self::HOST . $path, $headers,
            $body === null ? null : HttpRequest::json($body), null, [self::HOST]));
        return $response instanceof HttpResponse ? $response : throw new RuntimeException('bank_api_response_invalid');
    }

    /** @return list<array> */
    private static function items(mixed $list): array {
        if (!is_array($list) || !array_is_list($list)) {
            throw new RuntimeException('bank_api_response_invalid');
        }
        return array_values(array_filter($list, 'is_array'));
    }

    private static function path(string $value, string $pattern): string {
        return preg_match($pattern, $value) === 1 ? rawurlencode($value) : throw new InvalidArgumentException('invalid_bank_http_request');
    }

    public static function utc(DateTimeImmutable $at): string {
        return $at->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }
}
