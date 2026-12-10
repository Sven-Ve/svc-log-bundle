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

namespace Svc\LogBundle\Controller;

use Svc\LogBundle\Service\MetricsHelper;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;

/**
 * Prometheus metrics endpoint, protected by a bearer token.
 * Not part of the bundle routes: the application maps the path itself (e.g. /metrics).
 */
#[AsController]
final class MetricsController
{
    private const HEADERS = ['Cache-Control' => 'no-store'];

    public function __construct(
        private readonly MetricsHelper $metricsHelper,
        private readonly ?string $token = null,
    ) {
    }

    public function __invoke(Request $request): Response
    {
        // no token configured: endpoint disabled (plain response, no exception logging)
        if ($this->token === null || $this->token === '') {
            return new Response('', Response::HTTP_NOT_FOUND, self::HEADERS);
        }

        if (!hash_equals('Bearer ' . $this->token, (string) $request->headers->get('Authorization'))) {
            return new Response('', Response::HTTP_UNAUTHORIZED, self::HEADERS + ['WWW-Authenticate' => 'Bearer']);
        }

        return new Response(
            $this->metricsHelper->getMetrics(),
            Response::HTTP_OK,
            self::HEADERS + ['Content-Type' => 'text/plain; version=0.0.4; charset=utf-8'],
        );
    }
}
