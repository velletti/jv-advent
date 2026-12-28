<?php

declare(strict_types=1);

namespace Jvelletti\JvAdvent\Command;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;

final class UpdateAdventCommand extends Command
{
    private const USER_TABLE = 'tx_jvadvent_domain_model_user';
    private const QUESTION_TABLE = 'tx_jvadvent_domain_model_advent';
    private const WINNER_TABLE = 'tx_jvadvent_domain_model_winner';

    public function __construct(private readonly ConnectionPool $connectionPool)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setDescription('Recalculate advent winner points and answer counts.')
            ->addArgument('year', InputArgument::OPTIONAL, 'Advent year', '2026')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Display changes without saving them');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $yearValue = $input->getArgument('year');
        if (!is_string($yearValue) || !preg_match('/^[0-9]{1,4}$/', $yearValue) || (int)$yearValue === 0) {
            $io->error('The year must be a positive number with at most four digits.');
            return Command::INVALID;
        }

        $year = (int)$yearValue;
        $dryRun = (bool)$input->getOption('dry-run');
        if ($dryRun) {
            $io->note('Dry run: no changes will be saved.');
        }

        $queryBuilder = $this->connectionPool->getQueryBuilderForTable(self::USER_TABLE);
        $queryBuilder->getRestrictions()->removeAll();
        $answers = $queryBuilder
            ->select('u.feuser_uid', 'u.answer_uid', 'q.uid AS active_question_uid', 'q.correct', 'q.rangemin')
            ->from(self::USER_TABLE, 'u')
            ->leftJoin(
                'u',
                self::QUESTION_TABLE,
                'q',
                $queryBuilder->expr()->and(
                    $queryBuilder->expr()->eq('q.uid', $queryBuilder->quoteIdentifier('u.question_uid')),
                    $queryBuilder->expr()->eq('q.deleted', 0),
                    $queryBuilder->expr()->eq('q.hidden', 0)
                )
            )
            ->where(
                $queryBuilder->expr()->eq('u.deleted', 0),
                $queryBuilder->expr()->eq('u.advent_uid', $queryBuilder->createNamedParameter($year, Connection::PARAM_INT))
            )
            ->orderBy('u.feuser_uid')
            ->executeQuery();

        $totals = [];
        while ($answer = $answers->fetchAssociative()) {
            $feUserUid = (int)$answer['feuser_uid'];
            $totals[$feUserUid] ??= ['points' => 0, 'count' => 0];

            if ($answer['active_question_uid'] === null) {
                continue;
            }

            ++$totals[$feUserUid]['count'];
            if ((int)$answer['rangemin'] > 0) {
                // TODO: falls notwendig Frage 24 zu korrigieren, dies anpassen.
            } elseif (in_array((string)$answer['answer_uid'], array_map('trim', explode(',', (string)$answer['correct'])), true)) {
                ++$totals[$feUserUid]['points'];
            }
        }

        $winnerConnection = $this->connectionPool->getConnectionForTable(self::WINNER_TABLE);
        $rows = [];
        foreach ($totals as $feUserUid => $total) {
            $winnerQuery = $this->connectionPool->getQueryBuilderForTable(self::WINNER_TABLE);
            $winnerQuery->getRestrictions()->removeAll();
            $winners = $winnerQuery
                ->select('uid', 'email', 'points', 'count')
                ->from(self::WINNER_TABLE)
                ->where(
                    $winnerQuery->expr()->eq('deleted', 0),
                    $winnerQuery->expr()->eq('feuser_uid', $winnerQuery->createNamedParameter($feUserUid, Connection::PARAM_INT)),
                    $winnerQuery->expr()->eq('advent_uid', $winnerQuery->createNamedParameter($year, Connection::PARAM_INT))
                )
                ->orderBy('uid')
                ->executeQuery()
                ->fetchAllAssociative();

            if ($winners === []) {
                $io->warning(sprintf('No winner entry found for FE user %d in %d.', $feUserUid, $year));
                continue;
            }
            if (count($winners) > 1) {
                $io->warning(sprintf('Multiple winner entries found for FE user %d in %d; all will be updated.', $feUserUid, $year));
            }

            foreach ($winners as $winner) {
                $oldPoints = (int)$winner['points'];
                $oldCount = (int)$winner['count'];
                $rows[] = [
                    $feUserUid,
                    $winner['uid'],
                    $winner['email'],
                    sprintf('%d (%+d) => %d', $oldPoints, $total['points'] - $oldPoints, $total['points']),
                    sprintf('%d (%+d) => %d', $oldCount, $total['count'] - $oldCount, $total['count']),
                ];

                if (!$dryRun) {
                    $winnerConnection->update(
                        self::WINNER_TABLE,
                        ['points' => $total['points'], 'count' => $total['count']],
                        ['uid' => (int)$winner['uid'], 'deleted' => 0, 'advent_uid' => $year, 'feuser_uid' => $feUserUid]
                    );
                }
            }
        }

        $io->table(['FE user UID', 'Winner UID', 'Email', 'Points', 'Count'], $rows);

        return Command::SUCCESS;
    }
}
