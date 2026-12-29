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
use OCA\LibreFinance\Domain\Banking\Connector\StatementSourceInterface;
use OCA\LibreFinance\Domain\Banking\Providers\BankConnectionContext;
use OCA\LibreFinanceMercadoPago\Client\MercadoPagoClient;
use Throwable;

/**
 * Statement lines from the Releases report. Mercado Pago generates a report in
 * the background, so the first read of a period asks for it and fails with
 * sync_provider_unavailable; the core tries again later and finds it ready.
 * The state lives at Mercado Pago (its list of reports), not here.
 *
 * Only finished Brasília days are asked for: today's report would be partial.
 */
final class MercadoPagoStatements implements StatementSourceInterface {
    public const MAX_DAYS = 31;

    /**
     * @param Closure(BankConnectionContext):MercadoPagoClient $resolver
     * @param ?Closure():int $clock
     */
    public function __construct(private readonly Closure $resolver, private readonly ?Closure $clock = null) {
    }

    public function fetch(BankConnectionContext $context, DateTimeImmutable $from, DateTimeImmutable $through): iterable {
        try {
            $client = MercadoPagoProvider::client($context, 'sync', $this->resolver);
            $days = self::days($from, $through, $this->now());
            return $days === [] ? [] : ReleaseReport::entries($this->report($client, $days), $days);
        } catch (Throwable $e) {
            $code = FailureCodes::read('sync', $e);
            throw new DomainException($code === 'sync_not_found' ? 'sync_provider_unavailable' : $code);
        }
    }

    /** @param non-empty-list<string> $days consecutive days */
    private function report(MercadoPagoClient $client, array $days): string {
        $zone = new DateTimeZone(MercadoPagoProvider::TIMEZONE);
        $begin = new DateTimeImmutable($days[0] . ' 00:00:00', $zone);
        $end = new DateTimeImmutable($days[count($days) - 1] . ' 23:59:59', $zone);
        foreach ($client->reports($begin, $end) as $report) {
            // A report generated before the period ended (from the panel, say) is not complete.
            if (!self::samePeriod($report, $begin, $end) || self::time($report['date_created'] ?? null) <= $end->getTimestamp()
                || !is_string($report['file_name'] ?? null)) {
                continue;
            }
            $csv = $client->reportFile($report['file_name']);
            if (ReleaseReport::hasColumns($csv)) {
                return $csv;
            }
            if (ReleaseReport::configuration($client->reportConfig()) !== null) {
                // The account's report configuration lacks columns: see occ librefinance-mercadopago:report.
                throw new DomainException('sync_review_required');
            }
            // Generated before the configuration was fixed: a new one is needed.
            break;
        }
        foreach ($client->reportTasks() as $task) {
            if (self::samePeriod($task, $begin, $end) && in_array($task['status'] ?? null, ['pending', 'processing'], true)) {
                throw new DomainException('sync_provider_unavailable');
            }
        }
        $client->reportRequest($begin, $end);
        throw new DomainException('sync_provider_unavailable');
    }

    /**
     * Brasília days of the core window [from, through) that are over. A window
     * the core considers closed (it ends by now) must be over in Brasília too:
     * UTC midnight is 21:00 there, and skipping that day would lose its lines.
     *
     * @return list<string>
     */
    public static function days(DateTimeImmutable $from, DateTimeImmutable $through, int $now): array {
        $utc = new DateTimeZone('UTC');
        $day = $from->setTimezone($utc);
        $end = $through->setTimezone($utc);
        if ($day->format('H:i:s') !== '00:00:00' || $end->format('H:i:s') !== '00:00:00' || $day >= $end
            || (int)$day->diff($end)->format('%a') > self::MAX_DAYS) {
            throw new DomainException('sync_window_incomplete');
        }
        $today = (new DateTimeImmutable('@' . $now))->setTimezone(new DateTimeZone(MercadoPagoProvider::TIMEZONE))->format('Y-m-d');
        $days = [];
        for (; $day < $end; $day = $day->modify('+1 day')) {
            if ($day->format('Y-m-d') < $today) {
                $days[] = $day->format('Y-m-d');
            } elseif ($end->getTimestamp() <= $now) {
                throw new DomainException('sync_provider_unavailable');
            }
        }
        return $days;
    }

    private static function samePeriod(array $report, DateTimeImmutable $begin, DateTimeImmutable $end): bool {
        return self::time($report['begin_date'] ?? null) === $begin->getTimestamp()
            && self::time($report['end_date'] ?? null) === $end->getTimestamp();
    }

    private static function time(mixed $value): int {
        $time = is_string($value) ? strtotime($value) : false;
        return $time === false ? 0 : $time;
    }

    private function now(): int {
        return $this->clock !== null ? (int)($this->clock)() : time();
    }
}
