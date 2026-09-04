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
