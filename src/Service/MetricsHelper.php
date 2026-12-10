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

namespace Svc\LogBundle\Service;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Svc\LogBundle\Entity\SvcLogCounter;
use Svc\LogBundle\Entity\SvcLogCounterState;
use Svc\LogBundle\Enum\LogLevel;
use Svc\LogBundle\Repository\SvcLogRepository;

/**
 * Prometheus metrics: monotonic log counters (independent of purged log entries) plus application gauges.
 */
class MetricsHelper
{
    /**
     * entries younger than this are counted on the next call
     * (auto increment ids can be committed out of order).
     */
    final public const SAFETY_MARGIN_SECONDS = 5;

    /**
     * bundle internal source types, always exported.
     */
    private const INTERNAL_EVENT_TYPES = [
        LogAppConstants::LOG_TYPE_KERNEL_EXCEPTION => 'kernel_exception',
        LogAppConstants::LOG_TYPE_CRITICAL_KERNEL_EXCEPTION => 'critical_kernel_exception',
        LogAppConstants::LOG_TYPE_HACKING_ATTEMPT => 'hacking_attempt',
        LogAppConstants::LOG_TYPE_APP_ERROR => 'app_error',
    ];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly SvcLogRepository $svcLogRep,
        private readonly ?MetricsDefinitionInterface $definition = null,
        private readonly string $prefix = 'app',
    ) {
    }

    /**
     * update the counters and return all metrics in the Prometheus text format (version 0.0.4).
     */
    public function getMetrics(): string
    {
        $this->updateCounters();

        return $this->render();
    }

    /**
     * add all log entries since the last call to the counters (exactly once, also with parallel calls).
     */
    public function updateCounters(): void
    {
        $this->entityManager->wrapInTransaction(function (EntityManagerInterface $em): void {
            $state = $em->find(SvcLogCounterState::class, SvcLogCounterState::ID, LockMode::PESSIMISTIC_WRITE);
            if ($state === null) {
                $state = new SvcLogCounterState();
                $em->persist($state);
            }

            // log table restored or truncated: continue from the current end, counters keep their values
            $maxId = $this->svcLogRep->getMaxId();
            if ($maxId < $state->getLastLogId()) {
                $state->setLastLogId($maxId);
            }

            $before = new \DateTimeImmutable('-' . self::SAFETY_MARGIN_SECONDS . ' seconds');
            $toId = $this->svcLogRep->getMaxIdBefore($state->getLastLogId(), $before);
            if ($toId === null) {
                return;
            }

            $counters = [];
            foreach ($em->getRepository(SvcLogCounter::class)->findAll() as $counter) {
                $counters[self::counterKey($counter->getSourceType(), $counter->getLogLevel(), $counter->isBot())] = $counter;
            }

            foreach ($this->svcLogRep->countByIdRange($state->getLastLogId(), $toId) as $row) {
                $key = self::counterKey($row['sourceType'], $row['logLevel'], $row['bot']);
                if (!isset($counters[$key])) {
                    $counters[$key] = new SvcLogCounter($row['sourceType'], $row['logLevel'], $row['bot']);
                    $em->persist($counters[$key]);
                }
                $counters[$key]->add($row['logCount']);
            }

            $state->setLastLogId($toId);
        });
    }

    /**
     * render the current counters and gauges, all defined series are included (also with value 0).
     */
    public function render(): string
    {
        $eventTypes = ($this->definition?->getEventTypes() ?? []) + self::INTERNAL_EVENT_TYPES;

        $humanEvents = array_fill_keys($eventTypes, 0);
        $botEvents = $humanEvents;
        $levels = [];
        foreach (LogLevel::cases() as $level) {
            $levels[$level->label()] = 0;
        }

        foreach ($this->entityManager->getRepository(SvcLogCounter::class)->findAll() as $counter) {
            $levels[$counter->getLogLevel()->label()] += $counter->getLogCount();

            $label = $eventTypes[$counter->getSourceType()] ?? null;
            if ($label !== null) {
                if ($counter->isBot()) {
                    $botEvents[$label] += $counter->getLogCount();
                } else {
                    $humanEvents[$label] += $counter->getLogCount();
                }
            }
        }

        $eventsMetric = new MetricGauge('log_events_total', 'Log events by source type since the start of the counters.');
        foreach ($humanEvents as $label => $count) {
            $eventsMetric->add($count, ['type' => $label, 'bot' => 'false']);
            $eventsMetric->add($botEvents[$label], ['type' => $label, 'bot' => 'true']);
        }

        $levelsMetric = new MetricGauge('log_entries_total', 'Log entries by log level since the start of the counters.');
        foreach ($levels as $label => $count) {
            $levelsMetric->add($count, ['level' => $label]);
        }

        $output = $this->renderMetric($eventsMetric, 'counter') . $this->renderMetric($levelsMetric, 'counter');
        foreach ($this->definition?->getGauges() ?? [] as $gauge) {
            $output .= $this->renderMetric($gauge, 'gauge');
        }

        return $output;
    }

    private function renderMetric(MetricGauge $metric, string $type): string
    {
        $name = $this->prefix . '_' . $metric->name;

        $output = '# HELP ' . $name . ' ' . str_replace(['\\', "\n"], ['\\\\', '\n'], $metric->help) . "\n";
        $output .= '# TYPE ' . $name . ' ' . $type . "\n";

        foreach ($metric->getSamples() as $sample) {
            $labels = [];
            foreach ($sample['labels'] as $labelName => $labelValue) {
                $labels[] = $labelName . '="' . str_replace(['\\', '"', "\n"], ['\\\\', '\"', '\n'], $labelValue) . '"';
            }
            $output .= $name . ($labels ? '{' . implode(',', $labels) . '}' : '') . ' ' . $sample['value'] . "\n";
        }

        return $output;
    }

    private static function counterKey(int $sourceType, LogLevel $logLevel, bool $bot): string
    {
        return $sourceType . '|' . $logLevel->value . '|' . ($bot ? '1' : '0');
    }
}
