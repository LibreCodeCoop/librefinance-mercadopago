<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceMercadoPago\Tests\Unit\Provider;

use DateTimeImmutable;
use DomainException;
use OCA\LibreFinance\Domain\Banking\BankSyncBatchPlanner;
use OCA\LibreFinance\Domain\Banking\Connector\Http\HttpResponse;
use OCA\LibreFinance\Domain\Banking\Providers\BankStatementEntry;
use OCA\LibreFinanceMercadoPago\Provider\MercadoPagoStatements;
use OCA\LibreFinanceMercadoPago\Provider\ReleaseReport;
use OCA\LibreFinanceMercadoPago\Tests\Unit\Support\FakeMercadoPago;
use PHPUnit\Framework\TestCase;

final class StatementsTest extends TestCase {
    private const HEADER = 'DATE,SOURCE_ID,EXTERNAL_REFERENCE,RECORD_TYPE,DESCRIPTION,NET_CREDIT_AMOUNT,NET_DEBIT_AMOUNT,GROSS_AMOUNT,'
        . 'MP_FEE_AMOUNT,FINANCING_FEE_AMOUNT,SHIPPING_FEE_AMOUNT,TAXES_AMOUNT,COUPON_AMOUNT,PAYMENT_METHOD';
    private const PAYMENT = '2026-12-02T15:11:12.000-04:00,111,LF01,release,payment,225.96,0.00,269.00,-43.04,0.00,0.00,0.00,0.00,pix';
    private const FILE = 'librefinance-2026-12-03-040000.csv';

    private static function csv(string ...$rows): string {
        return implode("\n", [self::HEADER, ...$rows]) . "\n";
    }

    /** @return list<BankStatementEntry> */
    private static function entries(string ...$rows): array {
        return ReleaseReport::entries(self::csv(...$rows), ['2026-12-02']);
    }

    /** @return list<BankStatementEntry> */
    private static function fetch(FakeMercadoPago $mp, string $from = '2026-12-02', string $through = '2026-12-03',
        string $now = '2026-12-03T15:00:00Z'): array {
        $statements = new MercadoPagoStatements($mp->resolver(), static fn (): int => (int)strtotime($now));
        return [...$statements->fetch(FakeMercadoPago::context(), new DateTimeImmutable($from . 'T00:00:00Z'),
            new DateTimeImmutable($through . 'T00:00:00Z'))];
    }

    private static function report(array $more = []): array {
        return ['results' => [$more + ['begin_date' => '2026-12-02T03:00:00Z', 'end_date' => '2026-12-03T02:59:59Z',
            'date_created' => '2026-12-03T04:00:00.000-04:00', 'file_name' => self::FILE, 'status' => 'enabled']]];
    }

    private static function config(): array {
        return ['columns' => array_map(static fn (string $c): array => ['key' => $c], ReleaseReport::COLUMNS)];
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

    public function testAPaymentBecomesItsGrossAmountAndItsFee(): void {
        [$gross, $fee] = self::entries(self::PAYMENT);
        $this->assertSame([26900, -4304], [$gross->amountMinor, $fee->amountMinor]);
        $this->assertSame($gross->externalId . ':fee', $fee->externalId);
        $this->assertSame('Mercado Pago: Pagamento (pix) LF01 111', $gross->description);
        $this->assertSame('2026-12-02', $gross->date);
    }

    public function testAmountsThatDoNotAddUpStayNet(): void {
        $entries = self::entries(str_replace('269.00', '300.00', self::PAYMENT));
        $this->assertSame([22596], array_column($entries, 'amountMinor'));
    }

    public function testDebitsUnknownDescriptionsAndBalanceRows(): void {
        $entries = self::entries(
            '2026-12-02T00:00:00.000-03:00,,,initial_available_balance,,1000.00,0.00,1000.00,0.00,0.00,0.00,0.00,0.00,',
            '2026-12-02T10:00:00.000-03:00,5,,release,payout,0.00,813363.45,-813360.45,-3.00,0.00,0.00,0.00,0.00,',
            '2026-12-02T11:00:00.000-03:00,6,,release,new_kind,1.5,0.00,1.50,,,,,,',
            '2026-12-02T12:00:00.000-03:00,7,,release,reserve_for_payment,0.00,0.00,0.00,0.00,0.00,0.00,0.00,0.00,',
            '2026-12-02T23:59:59.000-03:00,,,total,,1.50,813363.45,,,,,,,');
        $this->assertSame(-81336345 + 150, array_sum(array_column($entries, 'amountMinor')));
        $this->assertCount(3, $entries);
    }

    public function testTheDayIsTheOneInBrasilia(): void {
        // 23:30 at GMT-04 is already the next day in Brasília.
        $late = str_replace('2026-12-02T15:11:12.000-04:00', '2026-12-01T23:30:00.000-04:00', self::PAYMENT);
        $this->assertSame('2026-12-02', self::entries($late)[0]->date);
        $this->assertCode('sync_result_out_of_window',
            fn () => self::entries(str_replace('2026-12-02T15', '2026-12-02T23', self::PAYMENT)));
    }

    public function testIdentityIsStableUniqueAndIndependentOfTheAmount(): void {
        $other = str_replace(['225.96', '269.00'], ['56.96', '100.00'], self::PAYMENT);
        $ids = array_column(self::entries(self::PAYMENT, $other), 'externalId');
        $this->assertCount(4, array_unique($ids));
        $this->assertSame($ids, array_column(self::entries($other, self::PAYMENT), 'externalId'));
        // The core sees the same line with another amount, not a new line.
        $this->assertSame(self::entries(self::PAYMENT)[0]->externalId, self::entries($other)[0]->externalId);
        $this->assertNotEmpty(BankSyncBatchPlanner::plan(self::entries(self::PAYMENT, $other)));
    }

    public function testReadsAnotherSeparatorQuotesAndAByteOrderMark(): void {
        $csv = "\xEF\xBB\xBF" . str_replace(',', ';', self::HEADER) . ";METADATA\r\n"
            . str_replace(',', ';', self::PAYMENT) . ';"{""a"":""x;y' . "\n" . 'z""}"' . "\r\n";
        $this->assertCount(2, ReleaseReport::entries($csv, ['2026-12-02']));
    }

    public function testWhatItDoesNotKnowIsNotGuessed(): void {
        $this->assertCode('sync_review_required', fn () => self::entries(str_replace(',release,', ',new_type,', self::PAYMENT)));
        $this->assertCode('sync_review_required', fn () => ReleaseReport::entries("DATE,SOURCE_ID\n", ['2026-12-02']));
        foreach ([str_replace('225.96', '225,96', self::PAYMENT), str_replace('225.96', 'abc', self::PAYMENT),
            str_replace('2026-12-02T15:11:12.000-04:00', '02/12/2026', self::PAYMENT)] as $row) {
            try {
                self::entries($row);
                $this->fail('expected an invalid answer');
            } catch (\RuntimeException $e) {
                $this->assertSame('bank_api_response_invalid', $e->getMessage());
            }
        }
    }

    public function testTheFirstReadAsksForTheReportAndALaterOneImportsIt(): void {
        $mp = (new FakeMercadoPago())->on('GET', '#/search\?#', ['results' => []])->on('GET', '#/list$#', [])
            ->on('POST', '#/release_report$#', new HttpResponse(202, '{"status":"pending"}'));
        $this->assertCode('sync_provider_unavailable', fn () => self::fetch($mp));
        $this->assertSame(['begin_date' => '2026-12-02T03:00:00Z', 'end_date' => '2026-12-03T02:59:59Z'],
            json_decode((string)$mp->calls[2]->body, true));
        $ready = (new FakeMercadoPago())->on('GET', '#/search\?#', self::report())
            ->on('GET', '#/' . self::FILE . '$#', new HttpResponse(200, self::csv(self::PAYMENT)));
        $this->assertCount(2, self::fetch($ready));
    }

    public function testDoesNotAskTwiceWhileTheReportIsBeingGenerated(): void {
        $mp = (new FakeMercadoPago())->on('GET', '#/search\?#', ['results' => []])->on('GET', '#/list$#', [
            ['begin_date' => '2026-12-02T03:00:00Z', 'end_date' => '2026-12-03T02:59:59Z', 'status' => 'processing']]);
        $this->assertCode('sync_provider_unavailable', fn () => self::fetch($mp));
        $this->assertNotContains('POST /v1/account/release_report', $mp->log());
    }

    public function testAReportMadeBeforeTheDayEndedIsNotUsed(): void {
        $mp = (new FakeMercadoPago())->on('GET', '#/search\?#', self::report(['date_created' => '2026-12-02T18:00:00.000-04:00']))
            ->on('GET', '#/list$#', [])->on('POST', '#/release_report$#', new HttpResponse(202, '{}'));
        $this->assertCode('sync_provider_unavailable', fn () => self::fetch($mp));
        $this->assertContains('POST /v1/account/release_report', $mp->log());
    }

    public function testMissingColumnsNeedThePersonUntilTheConfigurationIsFixed(): void {
        $old = static fn (array $config): FakeMercadoPago => (new FakeMercadoPago())->on('GET', '#/search\?#', self::report())
            ->on('GET', '#/' . self::FILE . '$#', new HttpResponse(200, "DATE,SOURCE_ID\n"))->on('GET', '#/config$#', $config)
            ->on('GET', '#/list$#', [])->on('POST', '#/release_report$#', new HttpResponse(202, '{}'));
        $this->assertCode('sync_review_required', fn () => self::fetch($old(['columns' => [['key' => 'DATE']]])));
        $fixed = $old(self::config());
        $this->assertCode('sync_provider_unavailable', fn () => self::fetch($fixed));
        $this->assertContains('POST /v1/account/release_report', $fixed->log());
    }

    public function testFailuresAreClosedCodes(): void {
        foreach ([401 => 'sync_access_rejected', 429 => 'sync_rate_limited', 500 => 'sync_provider_unavailable',
            404 => 'sync_provider_unavailable', 0 => 'sync_provider_unavailable'] as $status => $code) {
            $this->assertCode($code, fn () => self::fetch((new FakeMercadoPago())->on('GET', '#/search\?#', new HttpResponse($status))));
        }
        $this->assertCode('sync_binding_mismatch', fn () => self::fetch(new FakeMercadoPago(new HttpResponse(200, '{"id":999}'))));
    }

    public function testAClosedWindowWaitsForTheDayToEndInBrasilia(): void {
        // 22:00 in Brasília on the 2nd is already the 3rd in UTC: the core thinks the 2nd is over.
        $mp = new FakeMercadoPago();
        $this->assertCode('sync_provider_unavailable', fn () => self::fetch($mp, now: '2026-12-03T01:00:00Z'));
        $this->assertSame([], $mp->calls);
        // The near-real-time window includes today, which is only left out.
        $days = MercadoPagoStatements::days(new DateTimeImmutable('2026-12-02T00:00:00Z'), new DateTimeImmutable('2026-12-04T00:00:00Z'),
            (int)strtotime('2026-12-03T15:00:00Z'));
        $this->assertSame(['2026-12-02'], $days);
    }

    public function testConfigurationKeepsWhatTheOwnerChose(): void {
        $this->assertNull(ReleaseReport::configuration(self::config()));
        $this->assertSame(ReleaseReport::COLUMNS, array_column(ReleaseReport::configuration(null)['columns'], 'key'));
        $merged = ReleaseReport::configuration(['file_name_prefix' => 'mine', 'separator' => ';', 'scheduled' => true,
            'report_translation' => 'pt', 'columns' => [['key' => 'BALANCE_AMOUNT'], ['key' => 'DATE']]]);
        $this->assertSame(['mine', ';'], [$merged['file_name_prefix'], $merged['separator']]);
        $this->assertSame(['BALANCE_AMOUNT', 'DATE', 'SOURCE_ID'], array_slice(array_column($merged['columns'], 'key'), 0, 3));
        $this->assertArrayNotHasKey('report_translation', $merged);
    }
}
