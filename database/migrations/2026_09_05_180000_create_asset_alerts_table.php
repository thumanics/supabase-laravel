<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The alerts an asset raises when it drifts from what was promised.
     *
     * `portfolio_id` is denormalised on purpose: a portfolio dashboard counts
     * and filters alerts without joining `assets`, and the column is kept in
     * sync by the evaluator, which is the only writer of this table.
     *
     * ------------------------------------------------------------------------
     * Why there is NO unique index here
     * ------------------------------------------------------------------------
     * The invariant the domain needs is "at most ONE LIVE alert per (asset,
     * type, metric)", where live means `open` or `acknowledged`. A plain
     * UNIQUE (asset_id, type, metric, status) does not express it — it would
     * allow two `open` rows to become one `open` and one `resolved`, and would
     * forbid keeping the history of several `resolved` rows for the same
     * couple, which is exactly what a fund wants to read back.
     *
     * The correct expression is a PARTIAL unique index limited to the live
     * statuses. PostgreSQL and SQLite support one, MySQL does not, and this
     * application runs on MySQL in production and SQLite in the test suite —
     * so relying on it would give two different schemas and a constraint that
     * silently disappears where it matters most.
     *
     * The invariant is therefore enforced in ONE place, in application code:
     * AssetAlertEvaluator::liveAlert() looks the row up with
     * `whereIn('status', ['open', 'acknowledged'])` and updates it instead of
     * inserting, inside a transaction. The index below exists to make that
     * lookup a key read rather than a scan; `metric` is nullable (a
     * `missing_data` alert is not about one metric), which is a second reason a
     * unique index would misbehave, since NULLs do not compare equal.
     */
    public function up(): void
    {
        Schema::create('asset_alerts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('asset_id')->constrained('assets')->cascadeOnDelete();
            $table->foreignId('portfolio_id')->constrained('portfolios')->cascadeOnDelete();

            // Validated against config/assets.php at the request layer and by
            // the evaluator, never frozen in an enum column.
            $table->string('type');
            $table->string('metric')->nullable();
            $table->string('severity');
            $table->string('status')->default('open');

            $table->decimal('achievement_rate', 8, 2)->nullable();
            $table->decimal('realised', 20, 4)->nullable();
            $table->decimal('expected', 20, 4)->nullable();

            $table->date('window_start');
            $table->date('window_end');
            $table->unsignedInteger('days_covered')->default(0);
            $table->date('last_measured_on')->nullable();

            $table->json('details')->nullable();

            $table->timestamp('raised_at')->nullable();
            $table->timestamp('last_evaluated_at')->nullable();
            $table->timestamp('acknowledged_at')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->foreignId('acknowledged_by')->nullable()->constrained('users')->nullOnDelete();

            $table->timestamps();

            $table->index('asset_id');
            $table->index('portfolio_id');
            $table->index('status');
            // Serves the evaluator's "is there a live alert for this couple?"
            // lookup, and the dashboards' per-portfolio filtering.
            $table->index(['asset_id', 'type', 'metric', 'status'], 'asset_alerts_live_lookup');
            $table->index(['portfolio_id', 'status', 'severity'], 'asset_alerts_portfolio_status');
            $table->index('raised_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('asset_alerts');
    }
};
