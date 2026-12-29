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
use OCA\LibreFinance\Domain\Banking\Providers\BankStatementEntry;
use RuntimeException;

/**
 * Pure rules for the Releases report ("Liberações"): every movement of the
 * available balance, as CSV. The report gives the net amount and, apart, the
 * gross amount and the fees. When they add up, a movement becomes two statement
 * lines (gross and fee), so the gross line matches the paid invoice and the fee
 * can be classified; otherwise the net amount is the only line.
 */
final class ReleaseReport {
    /** Columns the import needs; the report configuration must include them all. */
    public const COLUMNS = ['DATE', 'SOURCE_ID', 'EXTERNAL_REFERENCE', 'RECORD_TYPE', 'DESCRIPTION', 'NET_CREDIT_AMOUNT',
        'NET_DEBIT_AMOUNT', 'GROSS_AMOUNT', 'MP_FEE_AMOUNT', 'FINANCING_FEE_AMOUNT', 'SHIPPING_FEE_AMOUNT', 'TAXES_AMOUNT',
        'COUPON_AMOUNT', 'PAYMENT_METHOD'];
    private const FEES = ['MP_FEE_AMOUNT', 'FINANCING_FEE_AMOUNT', 'SHIPPING_FEE_AMOUNT', 'TAXES_AMOUNT', 'COUPON_AMOUNT'];
    /** Rows that state a balance, not a movement. */
    private const BALANCE_ROWS = ['initial_available_balance', 'available_balance', 'total', 'subtotal'];
    private const LABELS = [
        'payment' => 'Pagamento', 'refund' => 'Devolução', 'chargeback' => 'Contestação', 'dispute' => 'Disputa',
        'mediation' => 'Mediação', 'mediation_cancel' => 'Mediação cancelada', 'payout' => 'Saque ou transferência',
        'withdrawal' => 'Saque ou transferência', 'fee-release_in_advance' => 'Tarifa de antecipação',
        'asset_management_gain' => 'Rendimento', 'asset_management_loss' => 'Rendimento negativo',
        'credit_payment' => 'Parcela de empréstimo', 'shipping' => 'Envio', 'shipping_cancel' => 'Envio cancelado',
        'reserve_for_payment' => 'Reserva para pagamento', 'reserve_for_refund' => 'Reserva para devolução',
        'judgment_bacen' => 'Ordem judicial',
    ];

    private function __construct() {
    }

    /**
     * Statement lines of a report; $days are the Brasília days it was asked for.
     *
     * @param list<string> $days
     * @return list<BankStatementEntry>
     * @throws DomainException sync_review_required: a column is missing, or a row this version does not know
     * @throws RuntimeException bank_api_response_invalid
     */
    public static function entries(string $csv, array $days): array {
        $rows = [];
        foreach (self::rows($csv) as $row) {
            if (in_array($row['RECORD_TYPE'], self::BALANCE_ROWS, true)) {
                continue;
            }
            if ($row['RECORD_TYPE'] !== 'release' || preg_match('/^[\x21-\x7E]{1,50}$/D', $row['DESCRIPTION']) !== 1) {
                throw new DomainException('sync_review_required');
            }
            $at = self::instant($row['DATE']);
            $day = $at->setTimezone(new DateTimeZone(MercadoPagoProvider::TIMEZONE))->format('Y-m-d');
            if (!in_array($day, $days, true)) {
                throw new DomainException('sync_result_out_of_window');
            }
            $net = self::cents($row['NET_CREDIT_AMOUNT']) - self::cents($row['NET_DEBIT_AMOUNT']);
            $rows[] = ['row' => $row, 'day' => $day, 'net' => $net,
                // Without the amount: a corrected amount keeps its identity and shows up as changed evidence.
                'key' => json_encode([$row['SOURCE_ID'], $row['DESCRIPTION'], $at->getTimestamp()], JSON_THROW_ON_ERROR)];
        }
        // Movements that share the key are told apart by order, so the order cannot depend on the file.
        usort($rows, static fn (array $a, array $b): int => [$a['key'], $a['net']] <=> [$b['key'], $b['net']]);
        $entries = [];
        $seen = [];
        foreach ($rows as ['row' => $row, 'day' => $day, 'net' => $net, 'key' => $key]) {
            $seen[$key] = ($seen[$key] ?? 0) + 1;
            $source = preg_match('/^[A-Za-z0-9]{1,64}$/D', $row['SOURCE_ID']) === 1 ? $row['SOURCE_ID'] : '0';
            $id = 'mercadopago:' . $source . ':' . substr(hash('sha256', $key . '#' . $seen[$key]), 0, 16);
            $text = self::description($row);
            $fee = array_sum(array_map(static fn (string $c): int => self::cents($row[$c]), self::FEES));
            $gross = self::cents($row['GROSS_AMOUNT']);
            if ($fee !== 0 && $gross !== 0 && $gross + $fee === $net) {
                $entries[] = new BankStatementEntry($id, $day, $gross, $text);
                $entries[] = new BankStatementEntry($id . ':fee', $day, $fee, mb_substr('Tarifas ' . $text, 0, 255));
            } elseif ($net !== 0) {
                $entries[] = new BankStatementEntry($id, $day, $net, $text);
            }
        }
        return $entries;
    }

    /** Whether the CSV header has every column the import needs. */
    public static function hasColumns(string $csv): bool {
        return array_diff(self::COLUMNS, self::header($csv)[0]) === [];
    }

    /**
     * Report configuration with our columns added, or null when nothing is
     * missing. Everything else the account owner chose is kept.
     */
    public static function configuration(?array $current): ?array {
        $config = $current ?? ['file_name_prefix' => 'librefinance', 'display_timezone' => 'GMT-03',
            'frequency' => ['hour' => 0, 'type' => 'daily', 'value' => 1], 'compensate_detail' => true];
        $columns = is_array($config['columns'] ?? null) ? array_values($config['columns']) : [];
        $missing = array_diff(self::COLUMNS, array_column($columns, 'key'));
        // Translated headers cannot be told apart from missing columns.
        $translated = ($config['report_translation'] ?? null) !== null;
        if ($current !== null && $missing === [] && !$translated) {
            return null;
        }
        foreach ($missing as $key) {
            $columns[] = ['key' => $key];
        }
        $config['columns'] = $columns;
        unset($config['report_translation'], $config['scheduled']);
        return $config;
    }

    /** @return array{list<string>,string} header cells and separator */
    private static function header(string $csv): array {
        $line = strtok(str_starts_with($csv, "\xEF\xBB\xBF") ? substr($csv, 3) : $csv, "\r\n");
        $line = $line === false ? '' : $line;
        $separator = substr_count($line, ';') > substr_count($line, ',') ? ';' : ',';
        return [array_map('trim', array_map('strval', str_getcsv($line, $separator, '"', ''))), $separator];
    }

    /** @return iterable<array<string,string>> */
    private static function rows(string $csv): iterable {
        [$header, $separator] = self::header($csv);
        if (array_diff(self::COLUMNS, $header) !== []) {
            throw new DomainException('sync_review_required');
        }
        $stream = fopen('php://temp', 'r+');
        if ($stream === false) {
            throw new RuntimeException('bank_api_response_invalid');
        }
        try {
            fwrite($stream, $csv);
            rewind($stream);
            fgetcsv($stream, null, $separator, '"', '');
            while (($cells = fgetcsv($stream, null, $separator, '"', '')) !== false) {
                if ($cells === [null]) {
                    continue;
                }
                if (count($cells) !== count($header)) {
                    throw new RuntimeException('bank_api_response_invalid');
                }
                yield array_map(static fn (?string $v): string => trim((string)$v), array_combine($header, $cells));
            }
        } finally {
            fclose($stream);
        }
    }

    private static function description(array $row): string {
        $text = 'Mercado Pago: ' . (self::LABELS[$row['DESCRIPTION']] ?? $row['DESCRIPTION']);
        if (preg_match('/^[\x21-\x7E]{1,30}$/D', $row['PAYMENT_METHOD']) === 1) {
            $text .= ' (' . $row['PAYMENT_METHOD'] . ')';
        }
        foreach (['EXTERNAL_REFERENCE', 'SOURCE_ID'] as $column) {
            if (preg_match('/^[\x20-\x7E]{1,64}$/D', $row[$column]) === 1) {
                $text .= ' ' . $row[$column];
            }
        }
        return $text;
    }

    /** Signed cents of a decimal cell; an empty cell is zero. */
    private static function cents(string $value): int {
        if ($value === '') {
            return 0;
        }
        if (preg_match('/^(-?)([0-9]{1,13})(?:\.([0-9]{1,2}))?$/D', $value, $m) !== 1) {
            throw new RuntimeException('bank_api_response_invalid');
        }
        $cents = (int)$m[2] * 100 + (int)str_pad($m[3] ?? '', 2, '0');
        return $m[1] === '-' ? -$cents : $cents;
    }

    private static function instant(string $value): DateTimeImmutable {
        // The offset is part of the value ("2018-04-17T15:07:53.000-04:00"), whatever zone the report shows.
        if (preg_match('/^(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2})(?:\.\d+)?(Z|[+-]\d{2}:?\d{2})$/D', $value, $m) !== 1) {
            throw new RuntimeException('bank_api_response_invalid');
        }
        $at = DateTimeImmutable::createFromFormat('Y-m-d\TH:i:sP', $m[1] . $m[2]);
        return $at === false ? throw new RuntimeException('bank_api_response_invalid') : $at;
    }
}
