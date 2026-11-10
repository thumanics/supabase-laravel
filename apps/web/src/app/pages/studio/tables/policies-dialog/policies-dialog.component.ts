import {
  ChangeDetectionStrategy,
  Component,
  inject,
  signal
} from '@angular/core';
import { HttpErrorResponse } from '@angular/common/http';
import { MatButtonModule } from '@angular/material/button';
import { MAT_DIALOG_DATA, MatDialogModule } from '@angular/material/dialog';
import { MatProgressBarModule } from '@angular/material/progress-bar';
import { TranslateModule } from '@ngx-translate/core';
import { ExposedTable, TableSecurity } from '../studio-tables.model';
import { StudioTablesService } from '../studio-tables.service';

/**
 * Read-only view of a table's Row Level Security: enabled / forced and
 * every policy of pg_policies (command, roles, USING, WITH CHECK), like the
 * "Policies" panel of Supabase Studio
 * (https://supabase.com/docs/guides/database/postgres/row-level-security).
 */
@Component({
  selector: 'vex-studio-policies-dialog',
  imports: [MatDialogModule, MatButtonModule, MatProgressBarModule, TranslateModule],
  templateUrl: './policies-dialog.component.html',
  changeDetection: ChangeDetectionStrategy.OnPush
})
export class PoliciesDialogComponent {
  private readonly service = inject(StudioTablesService);
  readonly table = inject<ExposedTable>(MAT_DIALOG_DATA);

  readonly security = signal<TableSecurity | null>(null);
  readonly loading = signal(true);
  readonly failed = signal<string | null>(null);

  constructor() {
    this.service.policies(this.table.name).subscribe({
      next: (security) => {
        this.security.set(security);
        this.loading.set(false);
      },
      error: (error: HttpErrorResponse) => {
        this.failed.set(
          error.status === 403
            ? 'studio_tables.errors.admin_only'
            : 'studio_tables.errors.generic'
        );
        this.loading.set(false);
      }
    });
  }
}
