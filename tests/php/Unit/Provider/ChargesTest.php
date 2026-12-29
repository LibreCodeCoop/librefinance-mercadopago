<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceMercadoPago\Tests\Unit\Provider;

use DomainException;
use OCA\LibreFinance\Domain\Banking\Connector\Http\HttpRequest;
use OCA\LibreFinance\Domain\Banking\Connector\Http\HttpResponse;
use OCA\LibreFinance\Domain\Banking\Providers\ChargePayer;
use OCA\LibreFinance\Domain\Banking\Providers\ChargeRequest;
use OCA\LibreFinance\Domain\Banking\Providers\ProviderCharge;
use OCA\LibreFinanceMercadoPago\Provider\MercadoPagoCharges;
use OCA\LibreFinanceMercadoPago\Tests\Unit\Support\FakeMercadoPago;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ChargesTest extends TestCase {
    /** 2026-12-03 12:00 in Brasília. */
    private const NOW = 1796310000;
    private const ID = 'LF01JFTESTCHARGE0000000001';
    private const ORDER = 'ORD01HRYFWNYRE1MR1E60MW3X0T2P';
    /** Typeable line from the public boleto example. */
    private const LINE = '23793380296060054351030006333303799140000020000';

    private static function request(string $method = ChargeRequest::PIX, ?string $dueOn = null, ?ChargePayer $payer = null,
        int $expires = 604800, string $issuedOn = '2026-12-03'): ChargeRequest {
        $payer ??= new ChargePayer('Cliente de Teste', '10642432074', 'cliente@example.org', 'Rua Exemplo, 123', 'Centro',
            'Cidade', 'RJ', '20000-000');
        return new ChargeRequest($method, self::ID, 'FAT12', 5000, $dueOn, $expires, 'Fatura 12', $payer, $issuedOn);
    }

    private static function charges(FakeMercadoPago $mp): MercadoPagoCharges {
        return new MercadoPagoCharges($mp->resolver(), static fn (): int => self::NOW);
    }

    private static function order(string $status = 'action_required', string $detail = 'waiting_transfer', array $method = [],
        array $payment = [], array $order = []): array {
        return $order + ['id' => self::ORDER, 'external_reference' => self::ID, 'status' => $status, 'status_detail' => $detail,
            'total_amount' => '50.00', 'last_updated_date' => '2026-12-03T15:30:00.880469Z',
            'transactions' => ['payments' => [$payment + ['id' => 'PAY1', 'amount' => '50.00', 'status' => $status,
                'payment_method' => $method + ['id' => 'pix', 'type' => 'bank_transfer', 'qr_code' => '00020126PIX']]]]];
    }

    private function assertCode(string $code, callable $call): void {
        try {
            $call();
        } catch (DomainException $e) {
            $this->assertSame($code, $e->getMessage());
            return;
        }
        $this->fail('expected ' . $code);
    }

    public function testPixOrderCarriesOurIdAndGivesTheCode(): void {
        $mp = (new FakeMercadoPago())->on('POST', '#/v1/orders$#', new HttpResponse(201, json_encode(self::order())));
        $charge = self::charges($mp)->createCharge(FakeMercadoPago::context(), self::request());
        $this->assertSame([ProviderCharge::OPEN, 5000, self::ORDER, '00020126PIX'],
            [$charge->status, $charge->amountCents, $charge->providerRef, $charge->pixCopyPaste]);
        $body = json_decode((string)$mp->calls[0]->body, true);
        $this->assertSame(self::ID, $body['external_reference']);
        $this->assertSame(self::ID, FakeMercadoPago::header($mp->calls[0], 'X-Idempotency-Key'));
        $this->assertSame('50.00', $body['total_amount']);
        $this->assertSame('P7DT0H0M0S', $body['transactions']['payments'][0]['expiration_time']);
        $this->assertSame(['type' => 'CPF', 'number' => '10642432074'], $body['payer']['identification']);
    }

    public function testBoletoOrderGivesLineAndBarcode(): void {
        $mp = (new FakeMercadoPago())->on('POST', '#/v1/orders$#', self::order('action_required', 'waiting_payment',
            ['id' => 'boleto', 'type' => 'ticket', 'digitable_line' => self::LINE]));
        $charge = self::charges($mp)->createCharge(FakeMercadoPago::context(), self::request(ChargeRequest::BOLETO, '2026-12-20'));
        $this->assertSame(self::LINE, $charge->boletoLine);
        $this->assertSame(44, strlen((string)$charge->barcode));
        $body = json_decode((string)$mp->calls[0]->body, true);
        $this->assertSame('P17D', $body['transactions']['payments'][0]['expiration_time']);
        $this->assertSame('20000000', $body['payer']['address']['zip_code']);
        $this->assertSame('Cliente', $body['payer']['first_name']);
        $this->assertSame('de Teste', $body['payer']['last_name']);
    }

    public function testPixIsPayableUntilTheEndOfTheDueDate(): void {
        $mp = (new FakeMercadoPago())->on('POST', '#/v1/orders$#', self::order());
        self::charges($mp)->createCharge(FakeMercadoPago::context(), self::request(dueOn: '2026-12-05'));
        $this->assertSame('P2DT11H59M59S',
            json_decode((string)$mp->calls[0]->body, true)['transactions']['payments'][0]['expiration_time']);
    }

    /** @return iterable<string,array{string,ChargeRequest}> */
    public static function refusedBeforeSending(): iterable {
        yield 'Pix past 30 days' => ['charge_rejected', self::request(dueOn: '2027-01-10')];
        yield 'boleto due today' => ['charge_rejected', self::request(ChargeRequest::BOLETO, '2026-12-03')];
        yield 'boleto past 30 days' => ['charge_rejected', self::request(ChargeRequest::BOLETO, '2027-01-03')];
        yield 'no e-mail' => ['charge_payer_invalid', self::request(payer: new ChargePayer('Cliente', null))];
        yield 'boleto without address' => ['charge_payer_invalid', self::request(ChargeRequest::BOLETO, '2026-12-20',
            new ChargePayer('Cliente', '10642432074', 'cliente@example.org'))];
    }

    #[DataProvider('refusedBeforeSending')]
    public function testRefusesWhatMercadoPagoWouldNotAccept(string $code, ChargeRequest $request): void {
        $mp = new FakeMercadoPago();
        $this->assertCode($code, fn () => self::charges($mp)->createCharge(FakeMercadoPago::context(), $request));
        $this->assertSame([], $mp->calls);
    }

    /** @return iterable<string,array{HttpResponse,string}> */
    public static function creationFailures(): iterable {
        yield 'no answer' => [new HttpResponse(0), 'charge_unconfirmed'];
        yield 'server error' => [new HttpResponse(500), 'charge_unconfirmed'];
        yield 'key already used' => [new HttpResponse(409), 'charge_unconfirmed'];
        yield 'unreadable answer' => [new HttpResponse(201, 'not json'), 'charge_unconfirmed'];
        yield 'bad request' => [new HttpResponse(400), 'charge_rejected'];
        yield 'bad token' => [new HttpResponse(401), 'charge_access_rejected'];
        yield 'throttled' => [new HttpResponse(429), 'charge_rate_limited'];
        yield 'refused by risk' => [new HttpResponse(201, json_encode(self::order('failed', 'high_risk'))), 'charge_rejected'];
    }

    #[DataProvider('creationFailures')]
    public function testCreationFailures(HttpResponse $answer, string $code): void {
        $mp = (new FakeMercadoPago())->on('POST', '#/v1/orders$#', $answer);
        $this->assertCode($code, fn () => self::charges($mp)->createCharge(FakeMercadoPago::context(), self::request()));
    }

    public function testALostAnswerIsFoundByOurId(): void {
        $mp = (new FakeMercadoPago())
            ->on('GET', '#/v1/orders\?.*external_reference=' . self::ID . '#', ['data' => [
                ['id' => 'ORDCANCELED', 'external_reference' => self::ID, 'status' => 'canceled'],
                ['id' => self::ORDER, 'external_reference' => self::ID, 'status' => 'processed'],
                ['id' => 'ORDOTHER', 'external_reference' => 'other', 'status' => 'processed']]])
            ->on('GET', '#/v1/orders/' . self::ORDER . '$#', self::order('processed', 'accredited',
                ['e2e_id' => 'PIXE18236120202509281610s04cf5a1234'], ['paid_amount' => '50.00']));
        $charge = self::charges($mp)->charge(FakeMercadoPago::context(), self::request(), null);
        $this->assertSame(ProviderCharge::PAID, $charge->status);
        $this->assertSame([5000, 1796311800, 'E18236120202509281610s04cf5a1234'],
            [$charge->paidCents, $charge->paidAt, $charge->paymentRef]);
    }

    public function testSearchCoversOldChargesInWindowsOfAtMost30Days(): void {
        $mp = (new FakeMercadoPago())->on('GET', '#/v1/orders\?#', ['data' => []]);
        $this->assertNull(self::charges($mp)->charge(FakeMercadoPago::context(), self::request(issuedOn: '2026-10-01'), null));
        $this->assertCount(3, $mp->calls);
        $end = null;
        foreach ($mp->calls as $call) {
            parse_str((string)parse_url($call->url, PHP_URL_QUERY), $q);
            $this->assertLessThanOrEqual(30 * 86400, strtotime($q['end_date']) - strtotime($q['begin_date']));
            $this->assertSame($end ?? $q['begin_date'], $q['begin_date']);
            $end = $q['end_date'];
        }
        $this->assertSame(self::NOW, strtotime((string)$end));
    }

    public function testAChargeTooOldToSearchIsNeverReportedAsMissing(): void {
        $mp = (new FakeMercadoPago())->on('GET', '#/v1/orders\?#', ['data' => []]);
        $this->assertCode('charge_provider_unavailable',
            fn () => self::charges($mp)->charge(FakeMercadoPago::context(), self::request(issuedOn: '2024-01-01'), null));
    }

    /** @return iterable<array{string,string,string}> */
    public static function states(): iterable {
        yield ['created', 'created', ProviderCharge::OPEN];
        yield ['processing', 'in_process', ProviderCharge::OPEN];
        yield ['canceled', 'canceled', ProviderCharge::CANCELLED];
        yield ['canceled', 'expired', ProviderCharge::EXPIRED];
        yield ['failed', 'expired', ProviderCharge::EXPIRED];
        yield ['refunded', 'refunded', ProviderCharge::CANCELLED];
    }

    #[DataProvider('states')]
    public function testOrderStates(string $status, string $detail, string $expected): void {
        $mp = (new FakeMercadoPago())->on('GET', '#/v1/orders/#', self::order($status, $detail));
        $this->assertSame($expected, self::charges($mp)->charge(FakeMercadoPago::context(), self::request(), self::ORDER)->status);
    }

    /** @return iterable<string,array{array}> */
    public static function untrustedOrders(): iterable {
        yield 'chargeback' => [self::order('charged_back', 'in_process')];
        yield 'unknown state' => [self::order('something_new', 'x')];
        yield 'another charge' => [self::order(order: ['external_reference' => 'LFOTHER'])];
        yield 'another amount' => [self::order('processed', 'accredited', payment: ['paid_amount' => '1.00'], order: ['total_amount' => '1.00'])];
        yield 'another currency' => [self::order(order: ['currency' => 'ARS'])];
        yield 'another method' => [self::order(method: ['id' => 'visa'])];
        yield 'paid without amount' => [self::order('processed', 'accredited')];
    }

    #[DataProvider('untrustedOrders')]
    public function testNeverGuessesAnOrder(array $order): void {
        $mp = (new FakeMercadoPago())->on('GET', '#/v1/orders/#', $order);
        $this->assertCode('charge_provider_unavailable',
            fn () => self::charges($mp)->charge(FakeMercadoPago::context(), self::request(), self::ORDER));
    }

    public function testCancelReadsFirstAndCancelsOnlyAnOpenOrder(): void {
        $mp = (new FakeMercadoPago())->on('GET', '#/v1/orders/#', self::order())
            ->on('POST', '#/v1/orders/' . self::ORDER . '/cancel$#', self::order('canceled', 'canceled'));
        $this->assertSame(ProviderCharge::CANCELLED,
            self::charges($mp)->cancelCharge(FakeMercadoPago::context(), self::request(), self::ORDER)->status);
        $paid = (new FakeMercadoPago())->on('GET', '#/v1/orders/#', self::order('processed', 'accredited', payment: ['paid_amount' => '50.00']));
        $this->assertSame(ProviderCharge::PAID,
            self::charges($paid)->cancelCharge(FakeMercadoPago::context(), self::request(), self::ORDER)->status);
        $this->assertCount(1, $paid->calls);
    }

    public function testATokenOfAnotherAccountIsRefusedBeforeAnythingIsSent(): void {
        $mp = new FakeMercadoPago();
        $this->assertCode('charge_binding_mismatch',
            fn () => self::charges($mp)->createCharge(FakeMercadoPago::context('999'), self::request()));
        $this->assertSame([], $mp->calls);
    }

    public function testAFailedAccountCheckMeansNothingWasSentAndNothingIsMissing(): void {
        $down = new FakeMercadoPago(new HttpResponse(0));
        $this->assertCode('charge_not_sent', fn () => self::charges($down)->createCharge(FakeMercadoPago::context(), self::request()));
        $expired = new FakeMercadoPago(new HttpResponse(401));
        $this->assertCode('charge_access_rejected', fn () => self::charges($expired)->createCharge(FakeMercadoPago::context(), self::request()));
        $gone = new FakeMercadoPago(new HttpResponse(404));
        $this->assertCode('charge_provider_unavailable', fn () => self::charges($gone)->charge(FakeMercadoPago::context(), self::request(), self::ORDER));
    }

    public function testBothMethodsAreOffered(): void {
        $this->assertSame(['pix', 'boleto'], self::charges(new FakeMercadoPago())->chargeMethods(FakeMercadoPago::context()));
    }
}
