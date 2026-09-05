<?php

/*
|--------------------------------------------------------------------------
| Infrastructure assets domain
|--------------------------------------------------------------------------
|
| SMART tracks the physical assets an infrastructure fund finances (storage
| plants, datacenters, generation sites) and the measurements their operators
| report. Everything an enum would freeze is declared here instead, so adding a
| technology or a metric is a config change, not a migration.
|
*/

return [

    /*
    | Kind of asset. `capacity_unit` is the unit the capacity of that kind is
    | naturally expressed in, and is only a default: the asset carries its own.
    */
    'types' => [
        'battery_storage' => ['capacity_unit' => 'MWh'],
        'solar' => ['capacity_unit' => 'MWc'],
        'wind' => ['capacity_unit' => 'MW'],
        'hydro' => ['capacity_unit' => 'MW'],
        'thermal' => ['capacity_unit' => 'MW'],
        'datacenter' => ['capacity_unit' => 'MW'],
        'grid' => ['capacity_unit' => 'MVA'],
        'other' => ['capacity_unit' => 'unit'],
    ],

    /*
    | Lifecycle of an asset. Only `operational` and `maintenance` assets are
    | expected to report measurements; the others are reported on but not
    | measured, which the dashboards use to avoid false "missing data" alerts.
    */
    'statuses' => [
        'planned',
        'construction',
        'commissioning',
        'operational',
        'maintenance',
        'decommissioned',
    ],

    'measuring_statuses' => ['operational', 'maintenance'],

    /*
    | What an operator reports. `aggregation` says how a series is rolled up
    | over a period: energy and money add up, a rate is averaged.
    */
    'metrics' => [
        'production' => ['unit' => 'MWh', 'aggregation' => 'sum'],
        'consumption' => ['unit' => 'MWh', 'aggregation' => 'sum'],
        'availability' => ['unit' => '%', 'aggregation' => 'avg', 'min' => 0, 'max' => 100],
        'revenue' => ['unit' => 'currency', 'aggregation' => 'sum'],
        'opex' => ['unit' => 'currency', 'aggregation' => 'sum'],
        'downtime' => ['unit' => 'h', 'aggregation' => 'sum'],
    ],

    /*
    | Where a measurement came from. Provenance is never inferred: every row
    | carries it, because the whole point of the platform is that a fund can
    | tell an operator's declaration from a metered feed.
    */
    'sources' => ['manual', 'csv_import', 'api'],

    'currencies' => ['XOF', 'EUR', 'USD'],

    /*
    | How far ahead of today a measurement may be dated.
    |
    | A measurement records something that already happened, so a date in the
    | future is a typo — and a costly one: a single row mistyped `2030` instead
    | of `2026` makes an asset look like it just reported, which suppresses its
    | `missing_data` alert for years. The tolerance exists only because an
    | operator's clock may sit a timezone ahead of the server's, not to admit
    | forecasts: a forecast is an expectation, and expectations live on the
    | asset, not in this table.
    */
    'max_future_days' => (int) env('ASSET_METRIC_MAX_FUTURE_DAYS', 1),

    /*
    | Performance and alerting (lot 3).
    |
    | An alert exists to make somebody act. So it is raised on a rolling window
    | rather than on a single bad day, it carries the figures that justify it,
    | and it is keyed so a re-evaluation updates the open alert instead of
    | raising a second one — an alert stream nobody trusts is worse than none.
    */
    'alerts' => [
        // Metrics that carry an expected value and can therefore underperform.
        'metrics' => ['production', 'revenue'],

        // Achievement rate (%) below which an asset is flagged.
        'thresholds' => [
            'warning' => (float) env('ASSET_ALERT_WARNING', 95),
            'critical' => (float) env('ASSET_ALERT_CRITICAL', 80),
        ],

        // Rolling window the evaluation looks at.
        'window_days' => (int) env('ASSET_ALERT_WINDOW_DAYS', 30),

        // A measuring asset silent for this long raises a `missing_data` alert:
        // no news from an operator is not good news.
        'missing_data_days' => (int) env('ASSET_ALERT_MISSING_DATA_DAYS', 7),

        // A window holding fewer days than this is not judged: too little data
        // to accuse an operator of underperforming.
        'min_days_covered' => (int) env('ASSET_ALERT_MIN_DAYS', 7),

        'types' => ['underperformance', 'missing_data'],
        'severities' => ['warning', 'critical'],
        'statuses' => ['open', 'acknowledged', 'resolved'],
    ],

    /*
    | Investor reporting (lot 4).
    */
    'reports' => [
        // Private disk holding the generated files. Never a public one.
        'disk' => env('ASSET_REPORT_DISK', 'local'),
        'directory' => 'portfolio-reports',
        'queue' => env('ASSET_REPORT_QUEUE', 'default'),
        'statuses' => ['pending', 'processing', 'completed', 'failed'],
        'periods' => ['month', 'quarter', 'year', 'custom'],
        // Metrics summarised in the report, in the order they appear.
        'metrics' => ['production', 'revenue', 'availability'],
        'paper' => env('ASSET_REPORT_PAPER', 'a4'),
    ],

    /*
    | CSV ingestion (lot 2).
    */
    'import' => [
        'max_rows' => (int) env('ASSET_IMPORT_MAX_ROWS', 20000),
        'max_bytes' => (int) env('ASSET_IMPORT_MAX_BYTES', 5 * 1024 * 1024),
        'queue' => env('ASSET_IMPORT_QUEUE', 'default'),
        // Columns the importer understands. `measured_on` and `value` are
        // mandatory; the rest may be carried by the file or by the request.
        'columns' => ['measured_on', 'metric', 'value', 'unit', 'reference'],
        'date_formats' => ['Y-m-d', 'd/m/Y', 'd-m-Y', 'Y/m/d'],
        // Rejected rows kept on the import row for the operator to fix.
        'max_reported_errors' => 200,
    ],

];
