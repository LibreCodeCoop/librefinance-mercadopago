<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

// The connector inside a real Nextcloud with a real LibreFinance: registration, charge, webhook, settlement,
// report command and statement import. Run it in a disposable instance, as the web server user, with the core's
// test users (see its TestHarness) and both environment variables of the README also set for the web server:
//   php custom_apps/librefinance_mercadopago/tests/integration/connector.php
// Mercado Pago is a script in this process. LIBREFINANCE_MERCADOPAGO_PROXY must point to a closed port, so
// that not even the web server process can reach the real one.

require_once dirname(__DIR__, 4) . '/lib/base.php';
require_once __DIR__ . '/../../../librefinance/tests/integration/TestHarness.php';
require_once __DIR__ . '/../php/Unit/Support/FakeMercadoPago.php';

use LibreFinance\Tests\Integration\TestHarness;
use OCA\LibreFinance\Domain\Banking\BankCalendar;
use OCA\LibreFinance\Domain\Banking\BankConnectionService;
use OCA\LibreFinance\Domain\Banking\BankSynchronizationService;
use OCA\LibreFinance\Domain\Banking\ChargeService;
use OCA\LibreFinance\Domain\Banking\Connector\Http\HttpRequest;
use OCA\LibreFinance\Domain\Banking\Connector\Http\HttpResponse;
use OCA\LibreFinanceMercadoPago\Client\MercadoPagoClient;
use OCA\LibreFinanceMercadoPago\Client\MercadoPagoCredentials;
use OCA\LibreFinanceMercadoPago\Provider\MercadoPagoProvider;
use OCA\LibreFinanceMercadoPago\Provider\ReleaseReport;
use OCA\LibreFinanceMercadoPago\Tests\Unit\Support\FakeMercadoPago;

$secrets = (string)getenv(MercadoPagoCredentials::SECRETS_ENV);
if ($secrets === '' || !str_starts_with((string)getenv(MercadoPagoProvider::PROXY_ENV), 'http://127.0.0.1:')) {
    fwrite(STDERR, "Set the secrets directory and a closed local proxy first\n");
    exit(1);
}

foreach (['librefinance', 'librefinance_mercadopago'] as $id) {
    \OCP\Server::get(\OCP\App\IAppManager::class)->loadApp($id);
}
$t = new TestHarness();
$a = 'lfmaintestA';
$get = static fn (string $class): object => \OCP\Server::get($class);
$tag = bin2hex(random_bytes(4));
$space = (int)$t->check('create workspace', $a, 'POST', '/spaces',
    ['name' => 'Synthetic Mercado Pago ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201)['id'];
$root = '/spaces/' . $space;
$acc = array_column($t->check('read chart', $a, 'GET', $root . '/accounts', null, 200)['accounts'], 'id', 'code');
$bank = (int)$acc['1000'];

$connection = $t->checkModule('create connection', $a, 'librefinance_banking', 'POST', $root . '/connections',
    ['bankAccountId' => $bank, 'providerId' => 'mercadopago', 'currency' => 'BRL',
        'credentialReference' => 'mercadopago/space-' . $space . '/account-' . $bank, 'providerAccountRef' => FakeMercadoPago::ACCOUNT], 201);
$conn = (int)$connection['id'];

$dir = $secrets . '/mercadopago/space-' . $space . '/account-' . $bank;
mkdir($dir, 0700, true);
foreach (['access-token' => 'APP_USR-synthetic-' . $tag, 'webhook-secret' => 'secret-' . $tag] as $name => $value) {
    file_put_contents($dir . '/' . $name, $value);
    chmod($dir . '/' . $name, 0600);
}

// The scripted Mercado Pago: one order per external reference, one report per period.
$orders = [];
$reports = [];
$csv = '';
$mp = (new FakeMercadoPago())
    ->on('POST', '#/v1/orders$#', static function (HttpRequest $r) use (&$orders): HttpResponse {
        $body = json_decode((string)$r->body, true);
        $orders[$body['external_reference']] ??= ['id' => 'ORD' . strtoupper(bin2hex(random_bytes(6))), 'status' => 'action_required',
            'status_detail' => 'waiting_transfer', 'last_updated_date' => gmdate('Y-m-d\TH:i:s\Z'), 'external_reference' => $body['external_reference'],
            'total_amount' => $body['total_amount'], 'transactions' => ['payments' => [['status' => 'action_required',
                'payment_method' => ['id' => 'pix', 'qr_code' => '00020126SYNTHETIC']]]]];
        // The answer is lost: the core must find the order, not make another.
        return new HttpResponse(0);
    })
    ->on('GET', '#/v1/orders\?#', static function () use (&$orders): array { return ['data' => array_values($orders)]; })
    ->on('GET', '#/v1/orders/#', static function (HttpRequest $r) use (&$orders): array {
        return array_values(array_filter($orders, static fn (array $o): bool => str_ends_with($r->url, '/' . $o['id'])))[0];
    })
    ->on('GET', '#/release_report/search\?#', static function () use (&$reports): array { return ['results' => $reports]; })
    ->on('GET', '#/release_report/list$#', [])
    ->on('POST', '#/release_report$#', static function (HttpRequest $r) use (&$reports): HttpResponse {
        $reports[] = json_decode((string)$r->body, true) + ['date_created' => gmdate('c'), 'file_name' => 'report.csv'];
        return new HttpResponse(202, '{"status":"pending"}');
    })
    ->on('GET', '#/release_report/report\.csv$#', static function () use (&$csv): HttpResponse { return new HttpResponse(200, $csv); });

$connections = $get(BankConnectionService::class);
$context = $connections->requireExecutionContext($space, $conn);
$client = new MercadoPagoClient($context, MercadoPagoCredentials::forContext($context), Closure::fromCallable($mp));
$key = implode('|', [$context->credentialReference, (string)$context->providerAccountRef, $client->credentials()->fingerprint()]);
(new ReflectionProperty(MercadoPagoProvider::class, 'clients'))->setValue(null, [$key => $client]);

// ---- charge ----------------------------------------------------------------
$today = $get(BankCalendar::class)->today($space, 'mercadopago');
$contact = $t->check('create payer', $a, 'POST', $root . '/contacts',
    ['name' => 'Synthetic payer', 'kind' => 'customer', 'taxId' => '11144477735', 'email' => 'payer@example.org'], 201);
$invoice = (int)$t->checkModule('create invoice', $a, 'librefinance_invoicing', 'POST', $root . '/invoices',
    ['number' => 'MP-' . $tag, 'kind' => 'invoice', 'contactId' => (int)$contact['id'], 'issueOn' => $today, 'dueOn' => $today,
        'country' => 'BR', 'lines' => [['description' => 'Synthetic service', 'quantity' => 1, 'unitPriceMinor' => 26900, 'taxRuleId' => null]]], 201)['id'];
$t->checkModule('issue invoice', $a, 'librefinance_invoicing', 'POST', $root . '/invoices/' . $invoice . '/issue', [], 200);
$session = $get(\OCP\IUserSession::class);
$session->setUser($get(\OCP\IUserManager::class)->get($a));
$charges = $get(ChargeService::class);
$charge = $charges->create($space, $invoice, $conn, 'pix', null, (int)$acc['4000'], 'mp-key-' . $tag);
$t->record('a lost answer keeps the charge requested', $charge['status'] === 'requested' && $charge['failureCode'] === 'charge_unconfirmed', 'lost', $charge);
$charge = $charges->refresh($space, $charge['id']);
$t->record('the order is found by our id, with its Pix code', $charge['status'] === 'open' && $charge['pixCopyPaste'] === '00020126SYNTHETIC'
    && count($orders) === 1, 'found', $charge);
$order = &$orders[$charge['chargeId']];
$order = ['status' => 'processed', 'status_detail' => 'accredited'] + $order;
$order['transactions']['payments'][0]['paid_amount'] = '269.00';
$session->setUser(null);
$hint = $charges->refreshConnection($space, $conn);
$session->setUser($get(\OCP\IUserManager::class)->get($a));
$charge = $charges->forInvoice($space, $invoice)['charges'][0];
$t->record('a paid order settles the invoice once', $hint['settled'] === 1 && $charge['status'] === 'paid' && $charge['settlement'] === 'settled'
    && $charge['paidCents'] === 26900, 'paid', $charge);

// ---- statements ------------------------------------------------------------
$sync = $get(BankSynchronizationService::class);
// The core's closed window ends at UTC midnight; for three hours a day that is still today in Brasília.
$day = (new DateTimeImmutable('yesterday', new DateTimeZone('America/Sao_Paulo')))->format('Y-m-d');
$csv = implode(',', ReleaseReport::COLUMNS) . "\n"
    . $day . "T12:00:00.000-03:00,,,initial_available_balance,,0.00,0.00,0.00,0.00,0.00,0.00,0.00,0.00,\n"
    . $day . 'T12:00:00.000-03:00,111,' . $charge['chargeId'] . ",release,payment,225.96,0.00,269.00,-43.04,0.00,0.00,0.00,0.00,pix\n";
$codes = [];
$result = ['status' => 'none'];
for ($i = 0; $i < 3 && $result['status'] !== 'completed'; $i++) {
    try {
        $result = $sync->run($space, $conn, null, 5);
    } catch (DomainException $e) {
        $codes[] = $e->getMessage();
    }
}
if ((int)gmdate('G') < 3) {
    $t->record('between 21:00 and midnight in Brasília the sync waits for the day to end', $result['status'] === 'none'
        && array_unique($codes) === ['sync_provider_unavailable'] && $reports === [], implode(',', $codes));
} else {
    $t->record('the first read asks for the report and the second imports it', $codes === ['sync_provider_unavailable']
        && $result['status'] === 'completed' && $result['created'] === 2 && count($reports) === 1, implode(',', $codes), $result);
    $rows = $get(\OCP\IDBConnection::class)->executeQuery('SELECT t.* FROM *PREFIX*lfb_transactions t WHERE t.space_id = ? ORDER BY t.id',
        [$space])->fetchAll();
    $t->record('gross amount and fee are two pending lines', count($rows) === 2, 'rows', $rows);
}

// ---- webhook over HTTP -----------------------------------------------------
$url = str_replace('/apps/librefinance/api', '/apps/librefinance_mercadopago/webhook/', (string)getenv('LF_BASE_URL'));
$notify = static function (string $path, string $secret) use ($url): int {
    $signature = 'ts=1742505638683,v1=' . hash_hmac('sha256', 'id:ord01test;request-id:req-1;ts:1742505638683;', $secret);
    $ch = curl_init($url . $path . '?data.id=ORD01TEST&type=order');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_POSTFIELDS => '{"type":"order"}',
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Request-Id: req-1', 'X-Signature: ' . $signature]]);
    curl_exec($ch);
    return (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
};
$t->record('a signed notification is accepted', ($status = $notify($space . '/' . $conn, 'secret-' . $tag)) === 200, 'status ' . $status);
$t->record('a bad signature is refused', ($status = $notify($space . '/' . $conn, 'wrong')) === 401, 'status ' . $status);
$t->record('an unknown connection gives the same answer', ($status = $notify($space . '/999999999', 'secret-' . $tag)) === 401, 'status ' . $status);

$t->finish();
