import { ChangeDetectionStrategy, Component, OnInit, inject, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MatDialog } from '@angular/material/dialog';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatInputModule } from '@angular/material/input';
import { MatSnackBar } from '@angular/material/snack-bar';
import { Router, RouterLink } from '@angular/router';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { firstValueFrom } from 'rxjs';
import { ConfirmDialogComponent, ConfirmDialogData } from 'src/app/pages/ui/confirm-dialog-component/confirm-dialog-component.component';
import { PageToolbarComponent } from 'src/app/shared/page-toolbar/page-toolbar.component';
import { ConsoleError, ConsoleProject, ConsoleService } from './console.service';

/** Pill colour of a project status. */
export function statusPill(status: string): string {
  switch (status) {
    case 'active':
      return 'sp-pill--ok';
    case 'suspended':
    case 'provisioning':
      return 'sp-pill--warn';
    case 'failed':
    case 'deleting':
    case 'deleted':
      return 'sp-pill--danger';
    default:
      return 'sp-pill--info';
  }
}

/**
 * Console › Projects: every project of the installation with its status,
 * its domains and the limits it goes over; create, suspend, resume, delete.
 */
@Component({
  selector: 'vex-console-projects',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [FormsModule, MatButtonModule, MatFormFieldModule, MatInputModule, PageToolbarComponent, RouterLink, TranslateModule],
  templateUrl: './console-projects.component.html'
})
export class ConsoleProjectsComponent implements OnInit {
  private readonly api = inject(ConsoleService);
  private readonly dialog = inject(MatDialog);
  private readonly snackbar = inject(MatSnackBar);
  private readonly translate = inject(TranslateService);
  private readonly router = inject(Router);

  readonly session = this.api.session;
  readonly projects = signal<ConsoleProject[] | null>(null);
  readonly error = signal<ConsoleError | null>(null);
  readonly busy = signal(false);
  readonly creating = signal(false);
  readonly pill = statusPill;

  name = '';
  host = '';

  ngOnInit(): void {
    void this.load();
  }

  async load(): Promise<void> {
    const { data, error } = await this.api.projects();
    this.error.set(error);
    if (data) {
      this.projects.set(data);
    }
  }

  async create(): Promise<void> {
    this.busy.set(true);
    const { error } = await this.api.createProject(this.name.trim(), this.host.trim().toLowerCase());
    this.busy.set(false);
    if (error) {
      this.fail(error);
      return;
    }
    this.name = '';
    this.host = '';
    this.creating.set(false);
    this.notify('platform_console.projects.created');
    await this.load();
  }

  async suspend(project: ConsoleProject): Promise<void> {
    if (!(await this.confirm('platform_console.projects.confirm_suspend', project))) {
      return;
    }
    await this.act(this.api.suspend(project.ref, this.translate.instant('platform_console.projects.suspend_reason')), 'platform_console.projects.suspended');
  }

  async resume(project: ConsoleProject): Promise<void> {
    await this.act(this.api.resume(project.ref), 'platform_console.projects.resumed');
  }

  async remove(project: ConsoleProject): Promise<void> {
    if (!(await this.confirm('platform_console.projects.confirm_delete', project))) {
      return;
    }
    await this.act(this.api.remove(project.ref), 'platform_console.projects.deleted');
  }

  async logout(): Promise<void> {
    await this.api.logout();
    await this.router.navigate(['/console/login']);
  }

  private async act(call: Promise<{ error: ConsoleError | null }>, done: string): Promise<void> {
    this.busy.set(true);
    const { error } = await call;
    this.busy.set(false);
    if (error) {
      this.fail(error);
      return;
    }
    this.notify(done);
    await this.load();
  }

  private async confirm(key: string, project: ConsoleProject): Promise<boolean> {
    const answer = await firstValueFrom(
      this.dialog
        .open<ConfirmDialogComponent, ConfirmDialogData, boolean>(ConfirmDialogComponent, {
          data: { message: this.translate.instant(key, { name: project.name }) }
        })
        .afterClosed()
    );
    return answer === true;
  }

  private notify(key: string): void {
    this.snackbar.open(this.translate.instant(key), undefined, { duration: 4000 });
  }

  private fail(error: ConsoleError): void {
    this.snackbar.open(`${this.translate.instant('platform_console.errors.generic')} ${error.message}`, undefined, { duration: 6000 });
  }
}
