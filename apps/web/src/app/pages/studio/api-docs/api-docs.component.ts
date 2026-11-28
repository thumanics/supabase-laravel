import { ChangeDetectionStrategy, Component, OnInit, computed, inject, signal } from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MatSnackBar } from '@angular/material/snack-bar';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { PageToolbarComponent } from 'src/app/shared/page-toolbar/page-toolbar.component';
import { ApiDocExample, buildExamples } from './api-docs.examples';
import { ApiDocResource, ApiDocsMeta, ApiDocsService } from './api-docs.service';

/**
 * Studio › API docs: the tables and SQL functions of the Data API
 * (`/rest/v1`), the columns of the chosen one (type, nullable, default,
 * description) and ready-to-copy examples (supabase-js and curl) written
 * with the URL of this installation. Read only.
 */
@Component({
  selector: 'vex-studio-api-docs',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [MatButtonModule, PageToolbarComponent, TranslateModule],
  template: `
    <div class="sp-page">
      <vex-page-toolbar [title]="'studio_api_docs.title' | translate">
        <button mat-stroked-button type="button" data-testid="api-docs-refresh" [disabled]="loading()" (click)="load()">
          {{ 'studio_ops.common.refresh' | translate }}
        </button>
      </vex-page-toolbar>

      @if (error()) {
        <p role="alert" class="sp-alert" data-testid="api-docs-error">{{ 'studio_api_docs.errors.load' | translate }}</p>
      }

      @if (meta(); as info) {
        <div class="sp-tabpanel sp-stack">
          <p class="sp-note" data-testid="api-docs-lead">{{ 'studio_api_docs.lead' | translate }}</p>

          <div class="sp-kpis" data-testid="api-docs-summary">
            <div class="sp-kpi">
              <span class="sp-kpi__label">{{ 'studio_api_docs.summary.url' | translate }}</span>
              <span class="sp-kpi__value sp-mono text-sm break-all" data-testid="api-docs-url">{{ info.rest_url }}</span>
            </div>
            <div class="sp-kpi">
              <span class="sp-kpi__label">{{ 'studio_api_docs.summary.resources' | translate }}</span>
              <span class="sp-kpi__value" data-testid="api-docs-count">{{ resources().length }}</span>
            </div>
            <div class="sp-kpi">
              <span class="sp-kpi__label">{{ 'studio_api_docs.summary.openapi' | translate }}</span>
              <span class="sp-kpi__value" data-testid="api-docs-openapi">{{ (info.openapi_enabled ? 'studio_api_docs.summary.enabled' : 'studio_api_docs.summary.disabled') | translate }}</span>
            </div>
          </div>

          @if (resources().length === 0) {
            <p class="sp-muted" data-testid="api-docs-empty">{{ 'studio_api_docs.empty' | translate }}</p>
          } @else {
            <section class="sp-card sp-card--flush" data-testid="api-docs-resources">
              <div class="sp-card__head">
                <h3 class="m-0 text-base font-medium">{{ 'studio_api_docs.resources' | translate }}</h3>
              </div>
              <div class="sp-card__body flex flex-wrap gap-2">
                @for (resource of resources(); track resource.kind + ':' + resource.name) {
                  <button
                    mat-stroked-button
                    type="button"
                    [attr.data-testid]="'api-docs-resource-' + resource.kind + '-' + resource.name"
                    [attr.aria-pressed]="isSelected(resource)"
                    (click)="select(resource)"
                  >
                    {{ resource.kind === 'rpc' ? 'rpc/' : '' }}{{ resource.name }}
                  </button>
                }
              </div>
            </section>

            @if (selected(); as resource) {
              <section class="sp-card sp-card--flush" data-testid="api-docs-detail">
                <div class="sp-card__head">
                  <h3 class="m-0 text-base font-medium">
                    {{ resource.name }}
                    <span class="sp-pill">{{ 'studio_api_docs.kind.' + resource.kind | translate }}</span>
                  </h3>
                </div>
                @if (resource.kind === 'rpc') {
                  <p class="sp-muted m-0 p-4" data-testid="api-docs-rpc-help">
                    {{ 'studio_api_docs.rpc_help' | translate: { returns: resource.returns, volatility: resource.volatility } }}
                  </p>
                }
                <div class="sp-scroll">
                  <table class="sp-table sp-table--flush" [attr.aria-label]="resource.name">
                    <thead>
                      <tr>
                        <th>{{ 'studio_api_docs.columns.name' | translate }}</th>
                        <th>{{ 'studio_api_docs.columns.type' | translate }}</th>
                        <th>{{ 'studio_api_docs.columns.nullable' | translate }}</th>
                        <th>{{ 'studio_api_docs.columns.default' | translate }}</th>
                        <th>{{ 'studio_api_docs.columns.description' | translate }}</th>
                      </tr>
                    </thead>
                    <tbody>
                      @if (resource.kind === 'table') {
                        @for (column of resource.columns; track column.name) {
                          <tr [attr.data-testid]="'api-docs-column-' + column.name">
                            <td class="sp-mono">{{ column.name }}</td>
                            <td class="sp-mono">{{ column.type }}</td>
                            <td>{{ (column.nullable ? 'studio_api_docs.yes' : 'studio_api_docs.no') | translate }}</td>
                            <td class="sp-mono">{{ column.default ?? '—' }}</td>
                            <td>{{ column.description ?? '—' }}</td>
                          </tr>
                        }
                      } @else {
                        @for (argument of resource.arguments; track argument.name) {
                          <tr [attr.data-testid]="'api-docs-argument-' + argument.name">
                            <td class="sp-mono">{{ argument.name }}</td>
                            <td class="sp-mono">{{ argument.type ?? '—' }}</td>
                            <td>{{ (argument.required ? 'studio_api_docs.no' : 'studio_api_docs.yes') | translate }}</td>
                            <td>—</td>
                            <td>{{ (argument.required ? 'studio_api_docs.required' : 'studio_api_docs.optional') | translate }}</td>
                          </tr>
                        }
                      }
                    </tbody>
                  </table>
                </div>
              </section>

              <section class="sp-card" data-testid="api-docs-examples">
                <div class="sp-card__head">
                  <h3 class="m-0 text-base font-medium">{{ 'studio_api_docs.examples.title' | translate }}</h3>
                </div>
                <div class="sp-card__body">
                  <p class="sp-muted mt-0">{{ 'studio_api_docs.examples.help' | translate }}</p>
                  @for (example of examples(); track example.id) {
                    <div class="sp-muted sp-small mt-3">{{ 'studio_api_docs.examples.' + example.id | translate }}</div>
                    <pre class="sp-mono m-0 p-3 border rounded whitespace-pre-wrap break-all" [attr.data-testid]="'api-docs-example-' + example.id">{{ example.code }}</pre>
                    <button mat-button type="button" [attr.data-testid]="'api-docs-copy-' + example.id" (click)="copy(example)">
                      {{ 'studio_api_docs.examples.copy' | translate }}
                    </button>
                  }
                </div>
              </section>
            }
          }
        </div>
      }
    </div>
  `
})
export class ApiDocsComponent implements OnInit {
  private readonly api = inject(ApiDocsService);
  private readonly snackbar = inject(MatSnackBar);
  private readonly translate = inject(TranslateService);

  readonly resources = signal<ApiDocResource[]>([]);
  readonly meta = signal<ApiDocsMeta | null>(null);
  readonly loading = signal(false);
  readonly error = signal(false);
  private readonly choice = signal<string | null>(null);

  /** The chosen resource (`kind:name`), else the first one. */
  readonly selected = computed(() => {
    const list = this.resources();
    return list.find((resource) => this.keyOf(resource) === this.choice()) ?? list[0] ?? null;
  });

  readonly examples = computed<ApiDocExample[]>(() => {
    const resource = this.selected();
    const info = this.meta();
    return resource && info ? buildExamples(resource, info.rest_url) : [];
  });

  ngOnInit(): void {
    void this.load();
  }

  async load(): Promise<void> {
    this.loading.set(true);
    const { data, error } = await this.api.overview();
    this.loading.set(false);
    this.error.set(error !== null);
    if (data) {
      this.resources.set(data.resources);
      this.meta.set(data.meta);
    }
  }

  select(resource: ApiDocResource): void {
    this.choice.set(this.keyOf(resource));
  }

  isSelected(resource: ApiDocResource): boolean {
    const current = this.selected();
    return current !== null && this.keyOf(current) === this.keyOf(resource);
  }

  async copy(example: ApiDocExample): Promise<void> {
    try {
      await navigator.clipboard.writeText(example.code);
      this.snackbar.open(this.translate.instant('studio_api_docs.examples.copied'), undefined, { duration: 3000 });
    } catch {
      this.snackbar.open(this.translate.instant('studio_api_docs.examples.copy_failed'), undefined, { duration: 4000 });
    }
  }

  private keyOf(resource: ApiDocResource): string {
    return `${resource.kind}:${resource.name}`;
  }
}
