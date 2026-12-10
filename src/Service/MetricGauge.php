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
 * A gauge for the metrics endpoint. The name is prefixed with the configured metrics prefix.
 */
final class MetricGauge
{
    /**
     * @var list<array{labels: array<string, string>, value: int|float}>
     */
    private array $samples = [];

    public function __construct(
        public readonly string $name,
        public readonly string $help,
    ) {
    }

    /**
     * @param array<string, string> $labels
     */
    public function add(int|float $value, array $labels = []): self
    {
        $this->samples[] = ['labels' => $labels, 'value' => $value];

        return $this;
    }

    /**
     * @return list<array{labels: array<string, string>, value: int|float}>
     */
    public function getSamples(): array
    {
        return $this->samples;
    }
}
