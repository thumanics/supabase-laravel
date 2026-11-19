<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Traffic of the API, one row per minute, route and status class (Studio >
 * Reports): the request count, the sum of the durations and a latency
 * histogram of `lat_0` .. `lat_9` (upper bounds in config
 * studio.reports.latency_bounds_ms, the last column holds the slower ones).
 * The row of the epoch (bucket_start 1970-01-01) of a route holds its totals
 * since the beginning, for the monotonic counters of /api/metrics: it is
 * never purged. Additive: nothing else reads this table.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('studio_metric_buckets')) {
            return;
        }

        Schema::create('studio_metric_buckets', function (Blueprint $table): void {
            $table->timestampTz('bucket_start');
            $table->string('route', 191);
            $table->unsignedSmallInteger('status_class');
            $table->unsignedBigInteger('count')->default(0);
            $table->unsignedBigInteger('sum_ms')->default(0);
            for ($bucket = 0; $bucket < 10; $bucket++) {
                $table->unsignedBigInteger('lat_'.$bucket)->default(0);
            }

            $table->primary(['bucket_start', 'route', 'status_class']);
            $table->index(['route', 'bucket_start']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('studio_metric_buckets');
    }
};
