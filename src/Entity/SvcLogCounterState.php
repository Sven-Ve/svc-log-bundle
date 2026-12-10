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

use Doctrine\ORM\Mapping as ORM;

/**
 * Single row: the highest svc_log id already added to the counters (high-water mark).
 * The row is locked while the counters are updated, so parallel calls never count twice.
 */
#[ORM\Entity]
class SvcLogCounterState
{
    final public const ID = 1;

    #[ORM\Id]
    #[ORM\Column()]
    private int $id = self::ID;

    #[ORM\Column()]
    private int $lastLogId = 0;

    public function getId(): int
    {
        return $this->id;
    }

    public function getLastLogId(): int
    {
        return $this->lastLogId;
    }

    public function setLastLogId(int $lastLogId): self
    {
        $this->lastLogId = $lastLogId;

        return $this;
    }
}
