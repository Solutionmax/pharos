<?php

namespace App\Services;

/** Result of a single probe. */
final class ProbeResult
{
    public function __construct(
        public readonly bool $ok,
        public readonly ?int $latencyMs = null,
        public readonly ?string $message = null,
        public readonly ?\DateTimeInterface $tlsExpiresAt = null,
        public readonly bool $degraded = false,
        /** Nothing was measured, so it says nothing about the service: neither up nor down. */
        public readonly bool $inconclusive = false,
        /** The code of the last answer of an HTTP check. */
        public readonly ?int $httpStatus = null,
    ) {}
}
