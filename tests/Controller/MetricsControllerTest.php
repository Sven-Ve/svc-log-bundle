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

namespace Svc\LogBundle\Tests\Controller;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Svc\LogBundle\Controller\MetricsController;
use Svc\LogBundle\Entity\SvcLog;
use Svc\LogBundle\Entity\SvcLogCounter;
use Svc\LogBundle\Entity\SvcLogCounterState;
use Svc\LogBundle\Service\MetricsHelper;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;

class MetricsControllerTest extends WebTestCase
{
    public function testMetricsWithValidToken(): void
    {
        $client = static::createClient();
        $this->createSchema();

        $client->request('GET', '/metrics', server: ['HTTP_AUTHORIZATION' => 'Bearer test-token']);

        $this->assertResponseIsSuccessful();
        $this->assertResponseHeaderSame('Content-Type', 'text/plain; version=0.0.4; charset=utf-8');
        $this->assertStringContainsString('no-store', (string) $client->getResponse()->headers->get('Cache-Control'));
        $this->assertStringContainsString('# TYPE test_log_events_total counter', (string) $client->getResponse()->getContent());
    }

    public function testMetricsWithoutToken(): void
    {
        $client = static::createClient();

        $client->request('GET', '/metrics');

        $this->assertResponseStatusCodeSame(401);
        $this->assertResponseHeaderSame('WWW-Authenticate', 'Bearer');
    }

    public function testMetricsWithWrongToken(): void
    {
        $client = static::createClient();

        $client->request('GET', '/metrics', server: ['HTTP_AUTHORIZATION' => 'Bearer wrong-token']);

        $this->assertResponseStatusCodeSame(401);
    }

    public function testMetricsDisabledWithoutConfiguredToken(): void
    {
        $controller = new MetricsController($this->createStub(MetricsHelper::class), '');

        $response = $controller(new Request(server: ['HTTP_AUTHORIZATION' => 'Bearer ']));

        $this->assertSame(404, $response->getStatusCode());
    }

    private function createSchema(): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $this->assertInstanceOf(EntityManagerInterface::class, $em);
        $classes = [
            $em->getClassMetadata(SvcLog::class),
            $em->getClassMetadata(SvcLogCounter::class),
            $em->getClassMetadata(SvcLogCounterState::class),
        ];
        $schemaTool = new SchemaTool($em);
        $schemaTool->dropSchema($classes);
        $schemaTool->createSchema($classes);
    }
}
