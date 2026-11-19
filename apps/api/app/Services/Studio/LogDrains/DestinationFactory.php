<?php

declare(strict_types=1);

namespace App\Services\Studio\LogDrains;

use App\Models\LogDrain;
use App\Services\Studio\LogDrains\Destinations\HttpJsonDestination;
use App\Services\Studio\LogDrains\Destinations\LokiDestination;
use App\Services\Studio\LogDrains\Destinations\S3Destination;
use App\Services\Studio\LogDrains\Destinations\SentryDestination;
use InvalidArgumentException;

final class DestinationFactory
{
    public function __construct(private readonly DestinationGuard $guard, private readonly LogDrainDisks $disks) {}

    public function make(LogDrain $drain): Destination
    {
        return match ($drain->type) {
            'http' => new HttpJsonDestination($drain, $this->guard),
            'loki' => new LokiDestination($drain, $this->guard),
            'sentry' => new SentryDestination($drain, $this->guard),
            's3' => new S3Destination($drain, $this->guard, $this->disks),
            default => throw new InvalidArgumentException("Unknown drain type {$drain->type}."),
        };
    }
}
