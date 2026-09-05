import { HttpClient, HttpParams } from '@angular/common/http';
import { Injectable } from '@angular/core';
import { Observable, catchError, map, of, switchMap } from 'rxjs';
import { environment } from 'src/environments/environment';
import { ResponseGenericApi } from 'src/app/interfaces/responseGenericApi';
import { ResourceService } from 'src/app/shared/generic-resource-list/generic-method-interface';
import { GenericApiService } from 'src/app/services/generic-api.service';
import { Utils } from 'src/app/classes/Utils';
import { Granularity, MetricName } from './assets.constants';
import {
  Asset,
  AssetAlert,
  ListEnvelope,
  MetricImport,
  MetricSeries,
  Portfolio,
  PortfolioOverview,
  PortfolioPerformance,
  PortfolioReport,
  PortfolioReportWriteModel,
  SingleEnvelope
} from './assets.models';

/** Orion refuses a page larger than `config('app.max_pagination')`. */
export const ORION_PAGE_SIZE = 20;

export interface OrionFilter {
  field: string;
  operator: string;
  value: string | number | boolean | null;
}

export interface OrionSort {
  field: string;
  direction: 'asc' | 'desc';
}

/** Body of `POST /api/{resource}/search`. */
export interface OrionSearchBody {
  filters?: OrionFilter[];
  sort?: OrionSort[];
  search?: { value: string };
}

/** Query of the consolidated performance view. Same shape as SeriesQuery. */
export interface PerformanceQuery {
  metric: MetricName | string;
  granularity: Granularity | string;
  from?: string | null;
  to?: string | null;
}

export interface SeriesQuery {
  metric: MetricName | string;
  granularity: Granularity | string;
  from?: string | null;
  to?: string | null;
}

/**
 * Non-Orion endpoints of the assets domain (overview, metric series, CSV
 * import). Orion CRUD keeps going through `GenericApiService`.
 */
/**
 * Orion refuses a page larger than `config('app.max_pagination')` (20) with a
 * 400, so reference lists are walked in pages of that size.
 */
const PORTFOLIO_PAGE_SIZE = 20;

/** Hard stop: 500 portfolios is far past anything realistic. */
const MAX_PORTFOLIO_PAGES = 25;

@Injectable({ providedIn: 'root' })
export class AssetsApiService {
  private readonly apiUrl = environment.apiUrl;

  constructor(private readonly http: HttpClient) {}

  // ---------------------------------------------------------------- lot 1 --

  getPortfolioOverview(
    slug: string
  ): Observable<SingleEnvelope<PortfolioOverview>> {
    return this.http.get<SingleEnvelope<PortfolioOverview>>(
      `${this.apiUrl}/portfolios/${encodeURIComponent(slug)}/overview`
    );
  }

  /**
   * One portfolio, addressed by SLUG — which is what every Angular route
   * carries.
   *
   * It deliberately does not hit `GET /api/portfolios/{id}`: that is the Orion
   * resource, and Orion resolves it by primary key only, so a slug there
   * answers 404. `…/overview` is the route built to take a slug, and it already
   * returns the portfolio, so the screen gets its name and currency in the same
   * round trip instead of a second one.
   */
  getPortfolio(slug: string): Observable<SingleEnvelope<Portfolio>> {
    return this.getPortfolioOverview(slug).pipe(
      map((res) => ({
        message: res?.message,
        data: res?.data?.portfolio as Portfolio
      }))
    );
  }

  /** The same portfolio by primary key, for the Orion-addressed screens. */
  getPortfolioById(id: string | number): Observable<SingleEnvelope<Portfolio>> {
    return this.http.get<SingleEnvelope<Portfolio>>(
      `${this.apiUrl}/portfolios/${id}`
    );
  }

  getAsset(id: string | number): Observable<SingleEnvelope<Asset>> {
    return this.http.get<SingleEnvelope<Asset>>(`${this.apiUrl}/assets/${id}`);
  }

  /**
   * Flat portfolio list used by the filter bar and the asset form.
   *
   * Asking for one big page is refused: Orion caps a page at
   * `config('app.max_pagination')` (20 by default) and answers 400. So the list
   * is walked page by page, bounded by MAX_PORTFOLIO_PAGES so a runaway
   * response can never spin here.
   */
  listPortfolios(): Observable<Portfolio[]> {
    return this.fetchPortfolioPage(1, []);
  }

  private fetchPortfolioPage(
    page: number,
    acc: Portfolio[]
  ): Observable<Portfolio[]> {
    const params = new HttpParams()
      .set('page', page.toString())
      .set('limit', PORTFOLIO_PAGE_SIZE.toString())
      .set('per_page', PORTFOLIO_PAGE_SIZE.toString());

    return this.http
      .get<ListEnvelope<Portfolio>>(`${this.apiUrl}/portfolios`, { params })
      .pipe(
        switchMap((res) => {
          const rows = res?.data ?? [];
          const all = [...acc, ...rows];
          const lastPage = Number(res?.meta?.last_page ?? page);

          if (
            rows.length === 0 ||
            page >= lastPage ||
            page >= MAX_PORTFOLIO_PAGES
          ) {
            return of(all);
          }

          return this.fetchPortfolioPage(page + 1, all);
        }),
        catchError(() => of<Portfolio[]>(acc))
      );
  }

  // ---------------------------------------------------------------- lot 2 --

  /**
   * `GET /api/assets/{id}/metrics/series`. Lot 2 may not be deployed yet, so
   * callers must handle the error branch (the panel degrades gracefully).
   */
  getSeries(
    assetId: string | number,
    query: SeriesQuery
  ): Observable<SingleEnvelope<MetricSeries>> {
    let params = new HttpParams()
      .set('metric', query.metric)
      .set('granularity', query.granularity);

    if (query.from) {
      params = params.set('from', query.from);
    }
    if (query.to) {
      params = params.set('to', query.to);
    }

    return this.http.get<SingleEnvelope<MetricSeries>>(
      `${this.apiUrl}/assets/${assetId}/metrics/series`,
      { params }
    );
  }

  /** `POST /api/assets/{id}/metrics/import` — multipart, answers 202. */
  importMetrics(
    assetId: string | number,
    payload: FormData
  ): Observable<MetricImport | null> {
    return this.http
      .post<
        SingleEnvelope<MetricImport> | MetricImport
      >(`${this.apiUrl}/assets/${assetId}/metrics/import`, payload)
      .pipe(map((res) => this.unwrapImport(res)));
  }

  /** Orion show on the import row — the cheapest way to follow one import. */
  getMetricImport(id: string | number): Observable<MetricImport | null> {
    return this.http
      .get<
        SingleEnvelope<MetricImport> | MetricImport
      >(`${this.apiUrl}/metric-imports/${id}`)
      .pipe(map((res) => this.unwrapImport(res)));
  }

  /**
   * Orion index on the import rows, filtered by asset. Used as a fallback when
   * the show route is not exposed. Both the Orion array notation and the
   * `filter[…]` shorthand are sent so either backend flavour answers.
   */
  listMetricImports(assetId: string | number): Observable<MetricImport[]> {
    return this.searchOrion<MetricImport>('metric-imports', {
      filters: [{ field: 'asset_id', operator: '=', value: Number(assetId) }],
      sort: [{ field: 'id', direction: 'desc' }]
    }).pipe(map((res) => res?.data ?? []));
  }

  // --------------------------------------------------------- Orion search --

  /**
   * Runs an Orion search: `POST /api/{resource}/search`.
   *
   * Orion applies `filters` and `sort` ONLY on this route. Passing them as
   * `filters[0][field]=…` on the plain `GET /api/{resource}` index is accepted
   * and silently ignored, so a filtered list built that way answers 200 with
   * the WHOLE table — a portfolio's report list would quietly show another
   * portfolio's reports, and an alert inbox would show alerts already resolved.
   * Verified against the running API before this was written.
   *
   * Pagination stays in the query string; the filters travel in the body.
   */
  searchOrion<T>(
    resource: string,
    body: OrionSearchBody,
    page = 1,
    perPage = ORION_PAGE_SIZE
  ): Observable<ListEnvelope<T>> {
    const params = new HttpParams()
      .set('page', `${page}`)
      .set('limit', `${Math.min(perPage, ORION_PAGE_SIZE)}`);

    return this.http.post<ListEnvelope<T>>(
      `${this.apiUrl}/${resource}/search`,
      body,
      { params }
    );
  }

  // ---------------------------------------------------------------- lot 3 --

  /**
   * `GET /api/portfolios/{slug}/performance` — the consolidated view: one
   * metric rolled up over the portfolio, per period and per asset, plus the
   * open-alert counts. Same builder as the per-asset series, so a figure here
   * and the same figure on an asset screen can never disagree.
   */
  getPortfolioPerformance(
    slug: string,
    query: PerformanceQuery
  ): Observable<SingleEnvelope<PortfolioPerformance>> {
    let params = new HttpParams()
      .set('metric', query.metric)
      .set('granularity', query.granularity);

    if (query.from) {
      params = params.set('from', query.from);
    }
    if (query.to) {
      params = params.set('to', query.to);
    }

    return this.http.get<SingleEnvelope<PortfolioPerformance>>(
      `${this.apiUrl}/portfolios/${encodeURIComponent(slug)}/performance`,
      { params }
    );
  }

  /**
   * Takes an alert: somebody owns it now. It stays open — acknowledged is not
   * resolved, and the screen must keep saying so.
   */
  acknowledgeAlert(id: number | string): Observable<AssetAlert | null> {
    return this.http
      .post<
        SingleEnvelope<AssetAlert>
      >(`${this.apiUrl}/asset-alerts/${id}/acknowledge`, {})
      .pipe(map((res) => res?.data ?? null));
  }

  /** Closes an alert. The evaluator may re-raise it on the next run. */
  resolveAlert(id: number | string): Observable<AssetAlert | null> {
    return this.http
      .post<
        SingleEnvelope<AssetAlert>
      >(`${this.apiUrl}/asset-alerts/${id}/resolve`, {})
      .pipe(map((res) => res?.data ?? null));
  }

  // ---------------------------------------------------------------- lot 4 --

  /** `POST /api/portfolios/{slug}/reports` — queued, answers 202. */
  generateReport(
    slug: string,
    payload: PortfolioReportWriteModel
  ): Observable<PortfolioReport | null> {
    return this.http
      .post<
        SingleEnvelope<PortfolioReport>
      >(`${this.apiUrl}/portfolios/${encodeURIComponent(slug)}/reports`, payload)
      .pipe(map((res) => res?.data ?? null));
  }

  /** Orion show — the cheapest way to poll one report until it settles. */
  getReport(id: number | string): Observable<PortfolioReport | null> {
    return this.http
      .get<
        SingleEnvelope<PortfolioReport>
      >(`${this.apiUrl}/portfolio-reports/${id}`)
      .pipe(map((res) => res?.data ?? null));
  }

  listReports(portfolioId: number | string): Observable<PortfolioReport[]> {
    return this.searchOrion<PortfolioReport>('portfolio-reports', {
      filters: [
        { field: 'portfolio_id', operator: '=', value: Number(portfolioId) }
      ],
      sort: [{ field: 'created_at', direction: 'desc' }]
    }).pipe(map((res) => res?.data ?? []));
  }

  /**
   * The file sits on a PRIVATE disk behind an authorised route, so it cannot be
   * fetched with a plain anchor: the browser would send no session and get a
   * 401. It is pulled as a blob through the configured HttpClient instead, and
   * the caller hands it to the user.
   */
  downloadReport(id: number | string): Observable<Blob> {
    return this.http.get(`${this.apiUrl}/portfolio-reports/${id}/download`, {
      responseType: 'blob'
    });
  }

  private unwrapImport(
    res: SingleEnvelope<MetricImport> | MetricImport | null
  ): MetricImport | null {
    if (!res) {
      return null;
    }
    const envelope = res as SingleEnvelope<MetricImport>;
    if (envelope.data) {
      return envelope.data;
    }
    const row = res as MetricImport;
    return row.id !== undefined ? row : null;
  }
}

/**
 * The shared list reads `response.pagination`, the assets API answers
 * `response.meta`. This wrapper keeps `Utils.createDataService` as the single
 * source of the Orion dialect while normalising the envelope.
 */
export function createAssetsDataService<T>(
  type: string,
  genericApi: GenericApiService
): ResourceService<T> {
  const base = Utils.createDataService<T>(type, genericApi);

  const normalise = (
    source: Observable<ResponseGenericApi<T[]> | null>
  ): Observable<ResponseGenericApi<T[]> | null> =>
    source.pipe(map((res) => withPagination<T>(res)));

  return {
    getAll: (page = 1, perPage = 5, filters = {}) =>
      normalise(base.getAll(page, perPage, filters)),
    search: (term: string, filters = {}, page = 1, perPage = 15) =>
      normalise(base.search(term, filters, page, perPage))
  };
}

function withPagination<T>(
  res: ResponseGenericApi<T[]> | null
): ResponseGenericApi<T[]> | null {
  if (!res || res.pagination) {
    return res;
  }

  const meta = res.meta as
    | { current_page?: number; per_page?: number; total?: number }
    | undefined
    | null;

  if (!meta) {
    return res;
  }

  return {
    ...res,
    pagination: {
      current_page: Number(meta.current_page ?? 1),
      per_page: Number(
        meta.per_page ?? (res.data as T[] | undefined)?.length ?? 15
      ),
      total: Number(meta.total ?? (res.data as T[] | undefined)?.length ?? 0)
    }
  };
}
