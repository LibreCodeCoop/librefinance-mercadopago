<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceMercadoPago\Tests\Unit\Support;

use Closure;
use OCA\LibreFinance\Domain\Banking\Connector\Http\HttpRequest;
use OCA\LibreFinance\Domain\Banking\Connector\Http\HttpResponse;
use OCA\LibreFinance\Domain\Banking\Providers\BankConnectionContext;
use OCA\LibreFinanceMercadoPago\Client\MercadoPagoClient;
use OCA\LibreFinanceMercadoPago\Client\MercadoPagoCredentials;
use RuntimeException;

/** Scripted Mercado Pago: answers by method and URL, records every request. All data is synthetic. */
final class FakeMercadoPago {
    public const ACCOUNT = '123456';

    /** @var list<HttpRequest> requests other than the account check */
    public array $calls = [];
    /** @var list<array{string,string,mixed}> */
    private array $routes = [];

    public function __construct(private HttpResponse $owner = new HttpResponse(200, '{"id":123456}')) {
    }

    /** @param HttpResponse|array|Closure $answer an array is a JSON 200 */
    public function on(string $method, string $pattern, HttpResponse|array|Closure $answer): self {
        $this->routes[] = [$method, $pattern, $answer];
        return $this;
    }

    public function __invoke(HttpRequest $request): HttpResponse {
        if (str_ends_with($request->url, '/users/me')) {
            return $this->owner;
        }
        $this->calls[] = $request;
        foreach ($this->routes as [$method, $pattern, $answer]) {
            if ($method !== $request->method || !preg_match($pattern, $request->url)) {
                continue;
            }
            $answer = $answer instanceof Closure ? $answer($request) : $answer;
            return is_array($answer) ? new HttpResponse(200, json_encode($answer, JSON_THROW_ON_ERROR)) : $answer;
        }
        throw new RuntimeException('unexpected request ' . $request->method . ' ' . $request->url);
    }

    /** @return list<string> */
    public function log(): array {
        return array_map(static fn (HttpRequest $r): string => $r->method . ' ' . parse_url($r->url, PHP_URL_PATH), $this->calls);
    }

    public static function context(string $account = self::ACCOUNT): BankConnectionContext {
        return new BankConnectionContext(1, 2, 'mercadopago', 'BRL', 'mercadopago/space-1/account-2', $account);
    }

    /** @param array<string,string> $files */
    public static function secrets(array $files = ['access-token' => 'APP_USR-synthetic'], int $mode = 0600): string {
        $root = sys_get_temp_dir() . '/mercadopago-test-' . bin2hex(random_bytes(6));
        $dir = $root . '/mercadopago/space-1/account-2';
        mkdir($dir, 0700, true);
        foreach ($files as $name => $value) {
            file_put_contents($dir . '/' . $name, $value . "\n");
            chmod($dir . '/' . $name, $mode);
        }
        return $root;
    }

    /** @return Closure(BankConnectionContext):MercadoPagoClient */
    public function resolver(): Closure {
        $root = self::secrets();
        return fn (BankConnectionContext $c): MercadoPagoClient => new MercadoPagoClient($c,
            MercadoPagoCredentials::forContext($c, $root), Closure::fromCallable($this));
    }

    public static function header(HttpRequest $request, string $name): ?string {
        foreach ($request->headers as $line) {
            [$key, $value] = explode(': ', $line, 2);
            if (strcasecmp($key, $name) === 0) {
                return $value;
            }
        }
        return null;
    }
}
