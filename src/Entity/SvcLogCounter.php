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

namespace Svc\LogBundle\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Doctrine\ORM\Mapping\UniqueConstraint;
use Svc\LogBundle\Enum\LogLevel;

/**
 * Monotonic counter of log entries per source type, log level and bot flag.
 * Never decreases, independent of purged log entries (used for the metrics endpoint).
 */
#[ORM\Entity]
#[UniqueConstraint(fields: ['sourceType', 'logLevel', 'bot'])]
class SvcLogCounter
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column()]
    private ?int $id = null;

    #[ORM\Column(type: Types::BIGINT)]
    private int $logCount = 0;

    public function __construct(
        #[ORM\Column()]
        private int $sourceType,
        #[ORM\Column()]
        private LogLevel $logLevel,
        #[ORM\Column()]
        private bool $bot,
    ) {
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getSourceType(): int
    {
        return $this->sourceType;
    }

    public function getLogLevel(): LogLevel
    {
        return $this->logLevel;
    }

    public function isBot(): bool
    {
        return $this->bot;
    }

    public function getLogCount(): int
    {
        return (int) $this->logCount;
    }

    public function add(int $count): self
    {
        $this->logCount = $this->getLogCount() + $count;

        return $this;
    }
}
