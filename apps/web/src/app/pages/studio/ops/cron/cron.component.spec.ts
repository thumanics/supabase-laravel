import { importProvidersFrom } from '@angular/core';
import { ComponentFixture, TestBed, fakeAsync, tick } from '@angular/core/testing';
import { MAT_DIALOG_DATA, MatDialog, MatDialogRef } from '@angular/material/dialog';
import { MatSnackBar } from '@angular/material/snack-bar';
import { provideNoopAnimations } from '@angular/platform-browser/animations';
import { TranslateModule } from '@ngx-translate/core';
import { of } from 'rxjs';
import { OpsError } from '../ops-http';
import {
  CronJobDialogComponent,
  CronJobDialogData,
  cronExpressionValidator,
  parseArguments
} from './cron-job-dialog.component';
import { CronComponent } from './cron.component';
import { CronJob, CronService } from './cron.service';
import { providePageToolbarTesting } from '../../../../shared/page-toolbar/page-toolbar.testing';

const job = (overrides: Partial<CronJob> = {}): CronJob => ({
  id: 1,
  name: 'prune-runs',
  description: 'Daily prune',
  schedule: '0 3 * * *',
  timezone: 'UTC',
  type: 'command',
  target: 'cron:prune',
  arguments: { '--days': 7 },
  active: true,
  last_run_at: null,
  last_status: null,
  last_output: null,
  next_run_at: '2026-11-11T03:00:00+00:00',
  created_by: 1,
  created_at: null,
  updated_at: null,
  ...overrides
});

describe('CronComponent', () => {
  let fixture: ComponentFixture<CronComponent>;
  let component: CronComponent;
  let cron: jasmine.SpyObj<CronService>;
  let dialog: jasmine.SpyObj<MatDialog>;
  let snackbar: jasmine.SpyObj<MatSnackBar>;

  const closing = (result: unknown) => ({ afterClosed: () => of(result) }) as never;

  beforeEach(async () => {
    cron = jasmine.createSpyObj<CronService>('CronService', ['list', 'allowList', 'update', 'runNow', 'remove']);
    dialog = jasmine.createSpyObj<MatDialog>('MatDialog', ['open']);
    snackbar = jasmine.createSpyObj<MatSnackBar>('MatSnackBar', ['open']);

    cron.list.and.resolveTo({ data: { items: [job()], total: 1, page: 1, perPage: 25 }, error: null });
    cron.allowList.and.resolveTo({ data: { commands: ['cron:prune'], jobs: [] }, error: null });

    await TestBed.configureTestingModule({
      imports: [CronComponent],
      providers: [
        ...providePageToolbarTesting(),
        importProvidersFrom(TranslateModule.forRoot()),
        provideNoopAnimations(),
        { provide: CronService, useValue: cron },
        { provide: MatSnackBar, useValue: snackbar }
      ]
    })
      .overrideProvider(MatDialog, { useValue: dialog })
      .compileComponents();

    fixture = TestBed.createComponent(CronComponent);
    component = fixture.componentInstance;
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();
  });

  it('lists the jobs and the allow list', () => {
    const text: string = fixture.nativeElement.textContent;

    expect(fixture.nativeElement.querySelectorAll('tr[mat-row]').length).toBe(1);
    expect(text).toContain('prune-runs');
    expect(text).toContain('0 3 * * *');
    expect(component.allowList().commands).toEqual(['cron:prune']);
  });

  it('opens the editor with the allow list and reloads after a save', async () => {
    dialog.open.and.returnValue(closing(job({ id: 2 })));
    cron.list.calls.reset();

    await component.openEditor();

    const config = dialog.open.calls.mostRecent().args[1];
    expect(dialog.open.calls.mostRecent().args[0]).toBe(CronJobDialogComponent);
    expect(config?.data).toEqual({ job: undefined, allowList: { commands: ['cron:prune'], jobs: [] } });
    expect(cron.list).toHaveBeenCalledTimes(1);
    expect(snackbar.open.calls.mostRecent().args[0]).toBe('studio_ops.cron.created');
  });

  it('does not reload when the editor is cancelled', async () => {
    dialog.open.and.returnValue(closing(undefined));
    cron.list.calls.reset();

    await component.openEditor(job());

    expect(cron.list).not.toHaveBeenCalled();
  });

  it('enables or disables a job in place and snaps back on failure', async () => {
    cron.update.and.resolveTo({ data: job({ active: false }), error: null });
    await component.toggle(job(), false);
    expect(cron.update).toHaveBeenCalledOnceWith(1, { active: false });
    expect(component.rows()[0].active).toBeFalse();

    cron.update.and.resolveTo({ data: null, error: new OpsError('Nope.', 500, 'http_error') });
    await component.toggle(job({ active: true }), false);
    expect(component.rows()[0].active).toBeTrue();
    expect(snackbar.open.calls.mostRecent().args[0]).toContain('Nope.');
  });

  it('queues a manual run', async () => {
    cron.runNow.and.resolveTo({ data: job(), error: null });

    await component.runNow(job());

    expect(cron.runNow).toHaveBeenCalledOnceWith(1);
    expect(snackbar.open.calls.mostRecent().args[0]).toBe('studio_ops.cron.queued');
    expect(component.busy()).toBeNull();
  });

  it('deletes only after the confirmation', async () => {
    dialog.open.and.returnValue(closing(false));
    await component.remove(job());
    expect(cron.remove).not.toHaveBeenCalled();

    dialog.open.and.returnValue(closing(true));
    cron.remove.and.resolveTo({ data: true, error: null });
    await component.remove(job());
    expect(cron.remove).toHaveBeenCalledOnceWith(1);
    expect(snackbar.open.calls.mostRecent().args[0]).toBe('studio_ops.cron.deleted');
  });
});

describe('CronJobDialogComponent', () => {
  let fixture: ComponentFixture<CronJobDialogComponent>;
  let component: CronJobDialogComponent;
  let cron: jasmine.SpyObj<CronService>;
  let dialogRef: jasmine.SpyObj<MatDialogRef<CronJobDialogComponent, CronJob>>;

  function create(data: CronJobDialogData): void {
    TestBed.configureTestingModule({
      imports: [CronJobDialogComponent],
      providers: [
        ...providePageToolbarTesting(),
        importProvidersFrom(TranslateModule.forRoot()),
        provideNoopAnimations(),
        { provide: CronService, useValue: cron },
        { provide: MatDialogRef, useValue: dialogRef },
        { provide: MAT_DIALOG_DATA, useValue: data }
      ]
    });
    fixture = TestBed.createComponent(CronJobDialogComponent);
    component = fixture.componentInstance;
    fixture.detectChanges();
  }

  beforeEach(() => {
    cron = jasmine.createSpyObj<CronService>('CronService', ['preview', 'create', 'update']);
    dialogRef = jasmine.createSpyObj<MatDialogRef<CronJobDialogComponent, CronJob>>('MatDialogRef', ['close']);
    cron.preview.and.resolveTo({
      data: { schedule: '0 3 * * *', timezone: 'UTC', next_runs: ['2026-11-11T03:00:00+00:00', '2026-11-12T03:00:00+00:00'] },
      error: null
    });
  });

  it('validates the shape of the expression and of the arguments on the client', () => {
    create({ allowList: { commands: ['cron:prune'], jobs: ['App\\Jobs\\Report'] } });

    component.form.controls.schedule.setValue('every day');
    expect(component.form.controls.schedule.hasError('cron')).toBeTrue();
    component.form.controls.schedule.setValue('*/5 * * * *');
    expect(component.form.controls.schedule.valid).toBeTrue();

    component.form.controls.arguments.setValue('[1, 2]');
    expect(component.form.controls.arguments.hasError('json')).toBeTrue();
    component.form.controls.arguments.setValue('{"--days": 7}');
    expect(component.form.controls.arguments.valid).toBeTrue();

    expect(cronExpressionValidator({ value: '' } as never)).toBeNull();
    expect(parseArguments('')).toBeNull();
    expect(parseArguments('nope')).toBeUndefined();
  });

  it('offers the targets of the allow list for the chosen type', () => {
    create({ allowList: { commands: ['cron:prune'], jobs: ['App\\Jobs\\Report'] } });

    expect(component.targets()).toEqual(['cron:prune']);
    component.form.controls.type.setValue('job');
    expect(component.targets()).toEqual(['App\\Jobs\\Report']);
  });

  it('asks the API for the next runs once the expression has the right shape', fakeAsync(() => {
    create({ allowList: { commands: ['cron:prune'], jobs: [] } });
    tick(300);
    expect(cron.preview).not.toHaveBeenCalled();

    component.form.controls.schedule.setValue('0 3 * *');
    tick(300);
    expect(cron.preview).not.toHaveBeenCalled();

    component.form.controls.schedule.setValue('0 3 * * *');
    component.form.controls.timezone.setValue('UTC');
    tick(300);
    fixture.detectChanges();

    expect(cron.preview).toHaveBeenCalledOnceWith('0 3 * * *', 'UTC');
    expect(component.nextRuns().length).toBe(2);
    expect(fixture.nativeElement.querySelectorAll('[data-testid="cron-preview"] li').length).toBe(2);
  }));

  it('shows why the API refuses an expression', fakeAsync(() => {
    cron.preview.and.resolveTo({
      data: null,
      error: new OpsError('Invalid.', 422, 'validation_failed', { schedule: ['The schedule is not a valid cron expression.'] })
    });
    create({ allowList: { commands: ['cron:prune'], jobs: [] } });

    component.form.controls.schedule.setValue('61 * * * *');
    tick(300);
    fixture.detectChanges();

    expect(component.previewError()).toBe('The schedule is not a valid cron expression.');
    expect(fixture.nativeElement.querySelector('[data-testid="cron-preview"]').textContent).toContain('not a valid cron expression');
  }));

  it('creates a job and closes with it', async () => {
    create({ allowList: { commands: ['cron:prune'], jobs: [] } });
    cron.create.and.resolveTo({ data: job(), error: null });

    component.form.setValue({
      name: 'prune-runs',
      description: '',
      schedule: ' 0 3 * * * ',
      timezone: '',
      type: 'command',
      target: 'cron:prune',
      arguments: '{"--days": 7}',
      active: true
    });
    await component.save();

    expect(cron.create).toHaveBeenCalledOnceWith({
      name: 'prune-runs',
      description: null,
      schedule: '0 3 * * *',
      timezone: null,
      type: 'command',
      target: 'cron:prune',
      arguments: { '--days': 7 },
      active: true
    });
    expect(dialogRef.close).toHaveBeenCalledOnceWith(job());
  });

  it('updates an existing job and keeps the dialog open on a validation failure', async () => {
    create({ job: job(), allowList: { commands: ['cron:prune'], jobs: [] } });
    cron.update.and.resolveTo({
      data: null,
      error: new OpsError('Invalid.', 422, 'validation_failed', { name: ['The name has already been taken.'] })
    });

    expect(component.form.controls.arguments.value).toContain('--days');
    await component.save();
    fixture.detectChanges();

    expect(cron.update).toHaveBeenCalledWith(1, jasmine.objectContaining({ name: 'prune-runs' }));
    expect(dialogRef.close).not.toHaveBeenCalled();
    expect(fixture.nativeElement.textContent).toContain('The name has already been taken.');
  });

  it('never calls the API with an invalid form', async () => {
    create({ allowList: { commands: [], jobs: [] } });

    await component.save();

    expect(cron.create).not.toHaveBeenCalled();
    expect(component.form.controls.name.touched).toBeTrue();
  });
});
