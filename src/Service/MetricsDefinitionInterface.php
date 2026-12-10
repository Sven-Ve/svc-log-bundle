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

/**
 * Application specific part of the metrics endpoint.
 * The implementing class must be a service (it is injected, not instantiated by the bundle).
 */
interface MetricsDefinitionInterface
{
    /**
     * Source types exported as label "type" of <prefix>_log_events_total.
     * The label must stay stable: renaming it creates a new time series in Prometheus.
     *
     * @return array<int, string> sourceType => label (snake_case)
     */
    public function getEventTypes(): array;

    /**
     * Additional gauges (current state, may go up and down).
     *
     * @return list<MetricGauge>
     */
    public function getGauges(): array;
}
