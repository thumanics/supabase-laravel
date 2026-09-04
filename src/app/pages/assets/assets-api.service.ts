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
  ListEnvelope,
  MetricImport,
  MetricSeries,
  Portfolio,
  PortfolioOverview,
  SingleEnvelope
} from './assets.models';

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

  getPortfolio(idOrSlug: string | number): Observable<SingleEnvelope<Portfolio>> {
    return this.http.get<SingleEnvelope<Portfolio>>(
      `${this.apiUrl}/portfolios/${idOrSlug}`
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

          if (rows.length === 0 || page >= lastPage || page >= MAX_PORTFOLIO_PAGES) {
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
      .post<SingleEnvelope<MetricImport> | MetricImport>(
        `${this.apiUrl}/assets/${assetId}/metrics/import`,
        payload
      )
      .pipe(map((res) => this.unwrapImport(res)));
  }

  /** Orion show on the import row — the cheapest way to follow one import. */
  getMetricImport(id: string | number): Observable<MetricImport | null> {
    return this.http
      .get<SingleEnvelope<MetricImport> | MetricImport>(
        `${this.apiUrl}/metric-imports/${id}`
      )
      .pipe(map((res) => this.unwrapImport(res)));
  }

  /**
   * Orion index on the import rows, filtered by asset. Used as a fallback when
   * the show route is not exposed. Both the Orion array notation and the
   * `filter[…]` shorthand are sent so either backend flavour answers.
   */
  listMetricImports(assetId: string | number): Observable<MetricImport[]> {
    const params = new HttpParams()
      .set('filters[0][field]', 'asset_id')
      .set('filters[0][operator]', '=')
      .set('filters[0][value]', assetId.toString())
      .set('filter[asset_id]', assetId.toString())
      .set('limit', '20')
      .set('per_page', '20');

    return this.http
      .get<ListEnvelope<MetricImport>>(`${this.apiUrl}/metric-imports`, {
        params
      })
      .pipe(map((res) => res?.data ?? []));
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
      per_page: Number(meta.per_page ?? (res.data as T[] | undefined)?.length ?? 15),
      total: Number(meta.total ?? (res.data as T[] | undefined)?.length ?? 0)
    }
  };
}
