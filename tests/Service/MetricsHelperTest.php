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

namespace Svc\LogBundle\Tests\Service;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Svc\LogBundle\Entity\SvcLog;
use Svc\LogBundle\Entity\SvcLogCounter;
use Svc\LogBundle\Entity\SvcLogCounterState;
use Svc\LogBundle\Enum\LogLevel;
use Svc\LogBundle\Repository\SvcLogRepository;
use Svc\LogBundle\Service\LogAppConstants;
use Svc\LogBundle\Service\MetricGauge;
use Svc\LogBundle\Service\MetricsDefinitionInterface;
use Svc\LogBundle\Service\MetricsHelper;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

class MetricsHelperTest extends KernelTestCase
{
    private const TYPE_REDIRECT = 1;
    private const TYPE_LOGIN = 10;
    private const TYPE_UNDEFINED = 99;

    private EntityManagerInterface $em;

    private MetricsHelper $metricsHelper;

    protected function setUp(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $this->assertInstanceOf(EntityManagerInterface::class, $em);
        $this->em = $em;

        $schemaTool = new SchemaTool($this->em);
        $classes = [
            $this->em->getClassMetadata(SvcLog::class),
            $this->em->getClassMetadata(SvcLogCounter::class),
            $this->em->getClassMetadata(SvcLogCounterState::class),
        ];
        $schemaTool->dropSchema($classes);
        $schemaTool->createSchema($classes);

        $definition = new class () implements MetricsDefinitionInterface {
            public function getEventTypes(): array
            {
                return [1 => 'redirect', 10 => 'login'];
            }

            public function getGauges(): array
            {
                return [
                    new MetricGauge('redirects', 'Redirects by state.')
                        ->add(3, ['active' => 'true'])
                        ->add(1, ['active' => 'false']),
                ];
            }
        };

        $this->metricsHelper = new MetricsHelper(
            $this->em,
            $this->getSvcLogRepository(),
            $definition,
            'test',
        );
    }

    public function testEmptyLogRendersAllSeriesWithZero(): void
    {
        $output = $this->metricsHelper->getMetrics();

        $this->assertStringContainsString("# TYPE test_log_events_total counter\n", $output);
        $this->assertStringContainsString("test_log_events_total{type=\"redirect\",bot=\"false\"} 0\n", $output);
        $this->assertStringContainsString("test_log_events_total{type=\"redirect\",bot=\"true\"} 0\n", $output);
        $this->assertStringContainsString("test_log_events_total{type=\"login\",bot=\"false\"} 0\n", $output);
        $this->assertStringContainsString("test_log_events_total{type=\"kernel_exception\",bot=\"false\"} 0\n", $output);
        $this->assertStringContainsString("# TYPE test_log_entries_total counter\n", $output);
        foreach (LogLevel::cases() as $level) {
            $this->assertStringContainsString('test_log_entries_total{level="' . $level->label() . "\"} 0\n", $output);
        }
        $this->assertStringContainsString("# HELP test_redirects Redirects by state.\n# TYPE test_redirects gauge\n", $output);
        $this->assertStringContainsString("test_redirects{active=\"true\"} 3\ntest_redirects{active=\"false\"} 1\n", $output);
    }

    public function testCountsByTypeBotAndLevel(): void
    {
        $this->addLog(self::TYPE_REDIRECT, LogLevel::DATA, false, 3);
        $this->addLog(self::TYPE_REDIRECT, LogLevel::DATA, true, 2);
        $this->addLog(self::TYPE_LOGIN, LogLevel::WARN, false, 1);
        $this->addLog(self::TYPE_UNDEFINED, LogLevel::ERROR, false, 4);
        $this->addLog(LogAppConstants::LOG_TYPE_KERNEL_EXCEPTION, LogLevel::ERROR, true, 1);

        $output = $this->metricsHelper->getMetrics();

        $this->assertStringContainsString("test_log_events_total{type=\"redirect\",bot=\"false\"} 3\n", $output);
        $this->assertStringContainsString("test_log_events_total{type=\"redirect\",bot=\"true\"} 2\n", $output);
        $this->assertStringContainsString("test_log_events_total{type=\"login\",bot=\"false\"} 1\n", $output);
        $this->assertStringContainsString("test_log_events_total{type=\"kernel_exception\",bot=\"true\"} 1\n", $output);
        // undefined source types are not exported as event, but counted per level
        $this->assertStringNotContainsString('type="99"', $output);
        $this->assertStringContainsString("test_log_entries_total{level=\"data\"} 5\n", $output);
        $this->assertStringContainsString("test_log_entries_total{level=\"warning\"} 1\n", $output);
        $this->assertStringContainsString("test_log_entries_total{level=\"error\"} 5\n", $output);
    }

    public function testEntriesAreCountedOnlyOnce(): void
    {
        $this->addLog(self::TYPE_REDIRECT, LogLevel::DATA, false, 2);
        $this->metricsHelper->updateCounters();
        $this->metricsHelper->updateCounters();

        $this->addLog(self::TYPE_REDIRECT, LogLevel::DATA, false, 1);
        $output = $this->metricsHelper->getMetrics();

        $this->assertStringContainsString("test_log_events_total{type=\"redirect\",bot=\"false\"} 3\n", $output);
    }

    public function testPurgedEntriesDoNotDecreaseCounters(): void
    {
        $this->addLog(self::TYPE_REDIRECT, LogLevel::DATA, false, 4);
        $this->metricsHelper->updateCounters();

        $this->em->createQuery('DELETE FROM ' . SvcLog::class . ' s')->execute();
        $this->addLog(self::TYPE_REDIRECT, LogLevel::DATA, false, 1);

        $output = $this->metricsHelper->getMetrics();

        $this->assertStringContainsString("test_log_events_total{type=\"redirect\",bot=\"false\"} 5\n", $output);
    }

    public function testRestoredLogTableContinuesFromCurrentEnd(): void
    {
        $this->addLog(self::TYPE_REDIRECT, LogLevel::DATA, false, 2);
        $this->metricsHelper->updateCounters();

        // simulate a restore: high-water mark is above the highest id in the log table
        $state = $this->em->find(SvcLogCounterState::class, SvcLogCounterState::ID);
        $this->assertNotNull($state);
        $state->setLastLogId(1000);
        $this->em->flush();

        $this->metricsHelper->updateCounters();
        $this->assertSame(2, $state->getLastLogId());

        $this->addLog(self::TYPE_REDIRECT, LogLevel::DATA, false, 1);
        $output = $this->metricsHelper->getMetrics();

        $this->assertStringContainsString("test_log_events_total{type=\"redirect\",bot=\"false\"} 3\n", $output);
    }

    public function testRecentEntriesAreCountedLater(): void
    {
        $this->addLog(self::TYPE_REDIRECT, LogLevel::DATA, false, 1, new \DateTime());

        $output = $this->metricsHelper->getMetrics();
        $this->assertStringContainsString("test_log_events_total{type=\"redirect\",bot=\"false\"} 0\n", $output);

        $this->em->createQuery('UPDATE ' . SvcLog::class . ' s SET s.logDate = :date')
            ->setParameter('date', new \DateTime('-1 minute'))
            ->execute();

        $output = $this->metricsHelper->getMetrics();
        $this->assertStringContainsString("test_log_events_total{type=\"redirect\",bot=\"false\"} 1\n", $output);
    }

    public function testLabelValuesAndHelpAreEscaped(): void
    {
        $definition = new class () implements MetricsDefinitionInterface {
            public function getEventTypes(): array
            {
                return [];
            }

            public function getGauges(): array
            {
                return [new MetricGauge('info', "Back\\slash\nnewline")->add(1, ['version' => "a\"b\\c\nd"])];
            }
        };
        $helper = new MetricsHelper($this->em, $this->getSvcLogRepository(), $definition, 'test');

        $output = $helper->render();

        $this->assertStringContainsString("# HELP test_info Back\\\\slash\\nnewline\n", $output);
        $this->assertStringContainsString("test_info{version=\"a\\\"b\\\\c\\nd\"} 1\n", $output);
    }

    public function testWithoutDefinitionOnlyInternalTypes(): void
    {
        $helper = new MetricsHelper($this->em, $this->getSvcLogRepository());

        $output = $helper->getMetrics();

        $this->assertStringContainsString("app_log_events_total{type=\"app_error\",bot=\"false\"} 0\n", $output);
        $this->assertStringNotContainsString('type="redirect"', $output);
        $this->assertStringNotContainsString('# TYPE app_redirects', $output);
    }

    private function getSvcLogRepository(): SvcLogRepository
    {
        $repository = self::getContainer()->get(SvcLogRepository::class);
        $this->assertInstanceOf(SvcLogRepository::class, $repository);

        return $repository;
    }

    private function addLog(int $sourceType, LogLevel $level, bool $bot, int $count, ?\DateTime $logDate = null): void
    {
        for ($i = 0; $i < $count; ++$i) {
            $log = new SvcLog();
            $log->setSourceType($sourceType)
                ->setSourceID(1)
                ->setLogLevel($level)
                ->setBot($bot)
                ->setLogDate($logDate ?? new \DateTime('-1 minute'));
            $this->em->persist($log);
        }
        $this->em->flush();
    }
}
