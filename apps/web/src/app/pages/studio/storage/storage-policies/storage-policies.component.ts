import {
  ChangeDetectionStrategy,
  Component,
  DestroyRef,
  OnInit,
  computed,
  inject,
  signal
} from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { FormControl } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MatIconModule } from '@angular/material/icon';
import { MatProgressBarModule } from '@angular/material/progress-bar';
import { MatTableModule } from '@angular/material/table';
import { ActivatedRoute, RouterLink } from '@angular/router';
import { TranslateModule } from '@ngx-translate/core';
import { VexPageLayoutContentDirective } from '@vex/components/vex-page-layout/vex-page-layout-content.directive';
import { PageHeaderComponent } from 'src/app/pages/components/shared/page-header/page-header.component';
import { StoragePolicy, StorageTableRlsState } from 'src/app/core/storage-client';
import { StorageExplorerService } from '../storage-explorer.service';

/**
 * Studio › Storage › policies: read-only list of the RLS policies of the
 * storage tables (`GET /storage/v1/admin/policies`, administrators only),
 * as the "Policies" tab of the Supabase Storage explorer
 * (https://supabase.com/docs/guides/storage/security/access-control).
 * `?bucket=avatars` keeps the policies whose expressions name that bucket
 * and the generic ones, which govern every bucket.
 */
@Component({
  selector: 'vex-storage-policies',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    RouterLink,
    MatButtonModule,
    MatIconModule,
    MatProgressBarModule,
    MatTableModule,
    TranslateModule,
    VexPageLayoutContentDirective,
    PageHeaderComponent
  ],
  template: `
    <vex-page-header
      [title]="'studio_storage.policies.title' | translate"
      [breadcrumbs]="[
        { label: 'menu.dashboards' | translate, link: '/index' },
        { label: 'studio_storage.title' | translate, link: root },
        'studio_storage.policies.title' | translate
      ]"
      [layoutControl]="layoutCtrl">
    </vex-page-header>

    <vex-page-layout-content
      [class.container]="layoutCtrl.value === 'boxed'"
      [class.px-6]="layoutCtrl.value === 'fullwidth'"
      class="-mt-6">
      <div class="card -mt-16 overflow-auto">
        <div class="bg-app-bar sticky left-0 flex min-h-16 flex-wrap items-center gap-2 border-b px-6 py-2">
          <h2 class="title m-0 flex-auto">
            {{ "studio_storage.policies.title" | translate }}
          </h2>
          @if (bucket(); as id) {
            <span class="rounded bg-primary-600/10 px-2 py-1 text-xs font-medium text-primary-600">
              {{ "studio_storage.policies.filtered" | translate: { bucket: id } }}
            </span>
            <a mat-button [routerLink]="[root, 'policies']">
              {{ "studio_storage.policies.show_all" | translate }}
            </a>
          }
        </div>

        @if (loading()) {
          <mat-progress-bar mode="indeterminate"></mat-progress-bar>
        }

        @if (error()) {
          <p class="m-6 rounded border border-red-300 bg-red-50 p-4 text-red-800">{{ error() }}</p>
        }

        <p class="text-secondary mx-6 mb-0 mt-4 text-sm">
          {{ "studio_storage.policies.intro" | translate }}
        </p>

        <div class="flex flex-wrap gap-3 px-6 py-4">
          @for (table of tables(); track table.name) {
            <div class="rounded border px-3 py-2 text-sm">
              <span class="font-mono font-medium">{{ table.name }}</span>
              <span
                class="ml-2 rounded px-2 py-0.5 text-xs font-medium"
                [class.bg-green-100]="table.rls_enabled"
                [class.text-green-800]="table.rls_enabled"
                [class.bg-red-100]="!table.rls_enabled"
                [class.text-red-800]="!table.rls_enabled">
                {{
                  (table.rls_enabled
                    ? "studio_storage.policies.rls_enabled"
                    : "studio_storage.policies.rls_disabled"
                  ) | translate
                }}
              </span>
              @if (table.rls_forced) {
                <span class="ml-1 rounded bg-gray-100 px-2 py-0.5 text-xs font-medium text-gray-700">
                  {{ "studio_storage.policies.rls_forced" | translate }}
                </span>
              }
            </div>
          }
        </div>

        <table mat-table class="w-full" [dataSource]="rows()">
          <ng-container matColumnDef="table">
            <th mat-header-cell *matHeaderCellDef>{{ "studio_storage.policies.columns.table" | translate }}</th>
            <td mat-cell *matCellDef="let policy" class="font-mono text-xs">{{ policy.table }}</td>
          </ng-container>
          <ng-container matColumnDef="name">
            <th mat-header-cell *matHeaderCellDef>{{ "studio_storage.policies.columns.name" | translate }}</th>
            <td mat-cell *matCellDef="let policy" class="font-mono text-xs">
              {{ policy.name }}
              @if (bucket() && isGeneric(policy)) {
                <span data-testid="all-buckets" class="ml-1 rounded bg-gray-100 px-1 text-gray-700">
                  {{ "studio_storage.policies.all_buckets" | translate }}
                </span>
              }
              @if (!policy.permissive) {
                <span class="ml-1 rounded bg-amber-100 px-1 text-amber-800">
                  {{ "studio_storage.policies.restrictive" | translate }}
                </span>
              }
            </td>
          </ng-container>
          <ng-container matColumnDef="command">
            <th mat-header-cell *matHeaderCellDef>{{ "studio_storage.policies.columns.command" | translate }}</th>
            <td mat-cell *matCellDef="let policy" class="text-xs font-medium uppercase">{{ policy.command }}</td>
          </ng-container>
          <ng-container matColumnDef="roles">
            <th mat-header-cell *matHeaderCellDef>{{ "studio_storage.policies.columns.roles" | translate }}</th>
            <td mat-cell *matCellDef="let policy" class="text-xs">{{ policy.roles.join(", ") }}</td>
          </ng-container>
          <ng-container matColumnDef="using">
            <th mat-header-cell *matHeaderCellDef>USING</th>
            <td mat-cell *matCellDef="let policy">
              <code class="block whitespace-pre-wrap break-words py-2 text-xs">{{ policy.using ?? "—" }}</code>
            </td>
          </ng-container>
          <ng-container matColumnDef="with_check">
            <th mat-header-cell *matHeaderCellDef>WITH CHECK</th>
            <td mat-cell *matCellDef="let policy">
              <code class="block whitespace-pre-wrap break-words py-2 text-xs">{{ policy.with_check ?? "—" }}</code>
            </td>
          </ng-container>

          <tr mat-header-row *matHeaderRowDef="columns"></tr>
          <tr mat-row *matRowDef="let row; columns: columns"></tr>
        </table>

        @if (!loading() && !error() && rows().length === 0) {
          <p class="text-secondary m-6 text-center">
            {{ "studio_storage.policies.empty" | translate }}
          </p>
        }
      </div>
    </vex-page-layout-content>
  `
})
export class StoragePoliciesComponent implements OnInit {
  private readonly explorer = inject(StorageExplorerService);
  private readonly route = inject(ActivatedRoute);
  private readonly destroyRef = inject(DestroyRef);

  readonly layoutCtrl = new FormControl('fullwidth');
  readonly root = '/index/studio/storage';
  readonly columns = ['table', 'name', 'command', 'roles', 'using', 'with_check'];

  readonly loading = signal(true);
  readonly error = signal('');
  readonly bucket = signal('');
  readonly tables = signal<StorageTableRlsState[]>([]);
  readonly policies = signal<StoragePolicy[]>([]);
  readonly rows = computed(() =>
    this.bucket() === ''
      ? this.policies()
      : this.explorer.policiesFor(this.policies(), this.bucket())
  );

  isGeneric(policy: StoragePolicy): boolean {
    return this.explorer.appliesToAllBuckets(policy);
  }

  ngOnInit(): void {
    this.route.queryParamMap
      .pipe(takeUntilDestroyed(this.destroyRef))
      .subscribe((query) => this.bucket.set(query.get('bucket') ?? ''));

    void this.load();
  }

  async load(): Promise<void> {
    this.loading.set(true);
    const { data, error } = await this.explorer.listPolicies();
    this.loading.set(false);

    if (error || !data) {
      this.error.set(this.explorer.describeError(error));
      return;
    }

    this.error.set('');
    this.tables.set(data.tables);
    this.policies.set(data.policies);
  }
}
