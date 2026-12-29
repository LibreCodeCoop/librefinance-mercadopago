<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceMercadoPago\Command;

use OCA\LibreFinance\Domain\Banking\BankConnectionService;
use OCA\LibreFinanceMercadoPago\Provider\MercadoPagoProvider;
use OCA\LibreFinanceMercadoPago\Provider\ReleaseReport;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * occ librefinance-mercadopago:report <space> <connection> [--configure]
 *
 * Says whether the Mercado Pago account's Releases report has the columns the
 * statement import needs; --configure adds the missing ones. The configuration
 * belongs to the whole account, so it is only changed when the operator asks.
 */
final class Report extends Command {
    public function __construct(private BankConnectionService $connections) {
        parent::__construct();
    }

    protected function configure(): void {
        $this->setName('librefinance-mercadopago:report')
            ->setDescription('Check or prepare the Mercado Pago Releases report used for statements')
            ->addArgument('space', InputArgument::REQUIRED, 'LibreFinance space id')
            ->addArgument('connection', InputArgument::REQUIRED, 'Bank connection id')
            ->addOption('configure', null, InputOption::VALUE_NONE, 'Add the missing columns to the account\'s report configuration');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        try {
            $context = $this->connections->requireExecutionContext((int)$input->getArgument('space'), (int)$input->getArgument('connection'));
            if ($context->providerId !== MercadoPagoProvider::ID) {
                throw new \DomainException('connection_not_mercadopago');
            }
            $client = MercadoPagoProvider::client($context, 'sync', MercadoPagoProvider::resolver());
            $current = $client->reportConfig();
            $wanted = ReleaseReport::configuration($current);
            if ($wanted !== null && $input->getOption('configure')) {
                $client->saveReportConfig($wanted, $current !== null);
                $wanted = null;
            }
        } catch (\DomainException|\RuntimeException $e) {
            // Closed codes only: HttpFailure and DomainException messages never carry bank text.
            $output->writeln('<error>' . $e->getMessage() . '</error>');
            return 1;
        }
        $output->writeln($wanted === null ? 'configured' : 'not_configured');
        return $wanted === null ? 0 : 2;
    }
}
