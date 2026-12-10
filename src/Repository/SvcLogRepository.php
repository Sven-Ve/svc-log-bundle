<?php

declare(strict_types=1);

/*
 * This file is part of the SvcLog bundle.
 *
 * (c) 2026 Sven Vetter <dev@sv-systems.com>.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Svc\LogBundle\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Doctrine\Persistence\ManagerRegistry;
use Svc\LogBundle\Entity\SvcLog;
use Svc\LogBundle\Enum\ComparisonOperator;
use Svc\LogBundle\Enum\LogLevel;
use Svc\LogBundle\Exception\DeleteAllLogsForbidden;

/**
 * @method SvcLog|null find($id, $lockMode = null, $lockVersion = null)
 * @method SvcLog|null findOneBy(array $criteria, array $orderBy = null)
 * @method SvcLog[]    findAll()
 * @method SvcLog[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class SvcLogRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, SvcLog::class);
    }

    public const PAGINATOR_PER_PAGE = 15;

    /**
     * get a part of the logs for pagination.
     */
    public function getLogPaginator(int $offset, int $sourceID, ?int $sourceType = 0, ?LogLevel $logLevel = null): Paginator
    {
        $query = $this->createQueryBuilder('s')
          ->orderBy('s.id', \SortDirection::Descending)
          ->setMaxResults(self::PAGINATOR_PER_PAGE)
          ->setFirstResult($offset)
          ->where('s.sourceID = :sourceID')
          ->andWhere('s.sourceType = :sourceType')
          ->setParameter('sourceID', $sourceID)
          ->setParameter('sourceType', $sourceType);

        if ($logLevel !== null) {
            $query
              ->andWhere('s.logLevel = :logLevel')
              ->setParameter('logLevel', $logLevel);
        }

        // $query->getQuery(); // Dead code - removed

        return new Paginator($query);
    }

    public function getLogPaginatorForViewer(int $offset, ?int $sourceID, ?int $sourceIDC, ?int $sourceType, ?int $sourceTypeC, ?LogLevel $logLevel, ?int $logLevelC, ?string $country): Paginator
    {
        $query = $this->createQueryBuilder('s')
          ->orderBy('s.id', \SortDirection::Descending)
          ->setMaxResults(self::PAGINATOR_PER_PAGE)
          ->setFirstResult($offset);

        if ($sourceID !== null) {
            $query
              ->andwhere('s.sourceID ' . $this->getComparisonOp($sourceIDC) . ' :sourceID')
              ->setParameter('sourceID', $sourceID);
        }

        if ($sourceType !== null) {
            $query
              ->andWhere('s.sourceType ' . $this->getComparisonOp($sourceTypeC) . ' :sourceType')
              ->setParameter('sourceType', $sourceType);
        }

        if ($logLevel !== null) {
            $query
              ->andWhere('s.logLevel  ' . $this->getComparisonOp($logLevelC) . '  :logLevel')
              ->setParameter('logLevel', $logLevel);
        }

        if ($country) {
            $query
              ->andWhere('s.country = :country')
              ->setParameter('country', $country);
        }

        // $query->getQuery(); // Dead code - removed

        return new Paginator($query);
    }

    /**
     * private function to convert to numeric comparison operator to the real operator
     *  1: "="
     *  2: ">"
     *  3: "<".
     */
    private function getComparisonOp(?int $numValue = null): string
    {
        if ($numValue === 2) {
            return '>';
        } elseif ($numValue === 3) {
            return '<';
        }

        return '=';

    }

    /**
     * aggregate log entries by country for a specific ID.
     *
     * @return array<mixed>
     */
    public function aggrLogsByCountry(int $sourceID, ?int $sourceType = 0, ?LogLevel $logLevel = null): array
    {
        $query = $this->createQueryBuilder('s')
          ->select('s.country, count(s) as cntCountry')
          ->groupBy('s.country')
          ->orderBy('cntCountry', \SortDirection::Descending)
          ->where('s.sourceID = :sourceID')
          ->andWhere('s.sourceType = :sourceType')
          ->setParameter('sourceID', $sourceID)
          ->setParameter('sourceType', $sourceType);

        if ($logLevel !== null) {
            $query
              ->andWhere('s.logLevel = :logLevel')
              ->setParameter('logLevel', $logLevel);
        }

        return $query->getQuery()
          ->getResult();
    }

    /**
     * aggregate log entries for the current day.
     *
     * @return array<mixed>
     */
    public function aggrLogsForCurrentDay(int $sourceType, ?LogLevel $logLevel = null): array
    {
        $query = $this->createQueryBuilder('s')
          ->select('s.sourceID, count(s) as cntDay')
          ->groupBy('s.sourceID')
          ->andWhere('s.sourceType = :sourceType')
          ->andWhere('s.logDate >= CURRENT_DATE()')
          ->setParameter('sourceType', $sourceType);

        if ($logLevel !== null) {
            $query
              ->andWhere('s.logLevel = :logLevel')
              ->setParameter('logLevel', $logLevel);
        }

        $results = $query->getQuery()
          ->getResult();

        $resultArray = [];
        foreach ($results as $result) {
            $resultArray[$result['sourceID']] = $result['cntDay'];
        }

        return $resultArray;
    }

    /**
     * purge old log data.
     */
    public function purgeOldData(\DateTime $keepDate, bool $dryRun): int
    {
        if ($dryRun) {
            $query = $this->createQueryBuilder('l')
              ->select('count(l) as cntRows')
              ->where('l.logDate < :keepDate')
              ->setParameter('keepDate', $keepDate)
              ->getQuery();

            $res = $query->getSingleResult();

            return $res['cntRows'];
        }

        $query = $this->createQueryBuilder('l')
          ->delete()
          ->where('l.logDate < :keepDate')
          ->setParameter('keepDate', $keepDate)
          ->getQuery();

        return $query->execute();
    }

    /**
     * @throws DeleteAllLogsForbidden
     */
    public function batchDelete(?int $sourceID = null, ?int $sourceType = null, ?int $userID = null, ?LogLevel $logLevel = null): int
    {
        if ($sourceID === null && $sourceType === null && $userID === null && $logLevel === null) {
            throw new DeleteAllLogsForbidden();
        }

        $query = $this->createQueryBuilder('l')
          ->delete();

        if ($sourceID !== null) {
            $query->andWhere('l.sourceID = :sourceID')
              ->setParameter('sourceID', $sourceID);
        }

        if ($sourceType !== null) {
            $query->andWhere('l.sourceType = :sourceType')
              ->setParameter('sourceType', $sourceType);
        }

        if ($userID !== null) {
            $query->andWhere('l.userID = :userID')
              ->setParameter('userID', $userID);
        }

        if ($logLevel !== null) {
            $query->andWhere('l.logLevel = :logLevel')
              ->setParameter('logLevel', $logLevel);
        }

        return $query->getQuery()
          ->execute();
    }

    /**
     * @return SvcLog[]
     */
    public function getDailyLogDataList(
        \DateTimeImmutable $startDate,
        \DateTimeImmutable $endDate,
        ?int $sourceID = null,
        ?int $sourceType = null,
        ?LogLevel $logLevel = null,
        ?ComparisonOperator $logLevelC = null,
    ): array {
        $query = $this->createQueryBuilder('s')
          ->orderBy('s.id', \SortDirection::Ascending);

        $query->add('where', $query->expr()->between('s.logDate', ':from', ':to'))
          ->setParameter('from', $startDate)
          ->setParameter('to', $endDate);

        if ($sourceID !== null) {
            $query
              ->andwhere('s.sourceID = :sourceID')
              ->setParameter('sourceID', $sourceID);
        }

        if ($sourceType !== null) {
            $query
              ->andWhere('s.sourceType = :sourceType')
              ->setParameter('sourceType', $sourceType);
        }

        if ($logLevel !== null) {
            $query
              ->andWhere('s.logLevel  ' . $logLevelC->value . '  :logLevel')
              ->setParameter('logLevel', $logLevel->value);
        }

        return $query->getQuery()->getResult();
    }

    /**
     * @return array<mixed>
     */
    public function getDailyAggrLogLevel(
        \DateTimeImmutable $startDate,
        \DateTimeImmutable $endDate,
        ?LogLevel $logLevel = null,
        ?ComparisonOperator $logLevelC = null,
    ): array {
        $query = $this->createQueryBuilder('s')
          ->select('count(s.id) AS logLevelCount, s.logLevel')
          ->addGroupBy('s.logLevel')
          ->orderBy('s.logLevel', \SortDirection::Ascending);

        $query->add('where', $query->expr()->between('s.logDate', ':from', ':to'))
        ->setParameter('from', $startDate)
        ->setParameter('to', $endDate);

        if ($logLevel !== null) {
            $query
              ->andWhere('s.logLevel  ' . $logLevelC->value . '  :logLevel')
              ->setParameter('logLevel', $logLevel->value);
        }

        return $query->getQuery()->getResult();
    }

    public function getDailyCountBySourceType(
        \DateTimeImmutable $startDate,
        \DateTimeImmutable $endDate,
        int $sourceType,
        bool $onlyHuman = false,
    ): int {
        $query = $this->createQueryBuilder('s')
          ->select('count(s.id) AS sourceTypeCount');

        $query->add('where', $query->expr()->between('s.logDate', ':from', ':to'))
          ->setParameter('from', $startDate)
          ->setParameter('to', $endDate)
        ->andWhere('s.sourceType = :sourceType')
          ->setParameter('sourceType', $sourceType);

        if ($onlyHuman) {
            $query->andWhere('s.bot = false');
        }

        return $query->getQuery()->getSingleResult()['sourceTypeCount'];
    }

    /**
     * highest id in the log table (0 if empty).
     */
    public function getMaxId(): int
    {
        return (int) $this->createQueryBuilder('s')
          ->select('MAX(s.id)')
          ->getQuery()
          ->getSingleScalarResult();
    }

    /**
     * highest id above $afterId of an entry logged before $before (null if none).
     */
    public function getMaxIdBefore(int $afterId, \DateTimeInterface $before): ?int
    {
        $maxId = $this->createQueryBuilder('s')
          ->select('MAX(s.id)')
          ->where('s.id > :afterId')
          ->andWhere('s.logDate < :before')
          ->setParameter('afterId', $afterId)
          ->setParameter('before', $before)
          ->getQuery()
          ->getSingleScalarResult();

        return $maxId === null ? null : (int) $maxId;
    }

    /**
     * count entries in the id range ]$afterId, $toId] by source type, log level and bot flag.
     *
     * @return list<array{sourceType: int, logLevel: LogLevel, bot: bool, logCount: int}>
     */
    public function countByIdRange(int $afterId, int $toId): array
    {
        $rows = $this->createQueryBuilder('s')
          ->select('s.sourceType, s.logLevel, s.bot, COUNT(s.id) AS logCount')
          ->where('s.id > :afterId')
          ->andWhere('s.id <= :toId')
          ->setParameter('afterId', $afterId)
          ->setParameter('toId', $toId)
          ->groupBy('s.sourceType, s.logLevel, s.bot')
          ->getQuery()
          ->getResult();

        $result = [];
        foreach ($rows as $row) {
            $result[] = [
                'sourceType' => (int) $row['sourceType'],
                'logLevel' => $row['logLevel'],
                'bot' => (bool) $row['bot'],
                'logCount' => (int) $row['logCount'],
            ];
        }

        return $result;
    }
}
