import { importProvidersFrom } from '@angular/core';
import { ComponentFixture, TestBed, fakeAsync, tick } from '@angular/core/testing';
import { MAT_DIALOG_DATA, MatDialogRef } from '@angular/material/dialog';
import { provideNoopAnimations } from '@angular/platform-browser/animations';
import { TranslateModule } from '@ngx-translate/core';
import { of } from 'rxjs';
import { RestResponse } from 'src/app/core/data-client/rest-types';
import { column, countriesTable } from '../studio-tables.fixtures';
import { ExposedTable, ForeignKeyTarget, GridRow } from '../studio-tables.model';
import { StudioTablesService } from '../studio-tables.service';
import {
  RowEditorDialogComponent,
  RowEditorDialogData
} from './row-editor-dialog.component';

function written(rows: GridRow[]): RestResponse<GridRow[]> {
  return { data: rows, error: null, count: null, status: 200 };
}

describe('RowEditorDialogComponent', () => {
  let service: jasmine.SpyObj<StudioTablesService>;
  let dialogRef: jasmine.SpyObj<MatDialogRef<RowEditorDialogComponent, boolean>>;
  let fixture: ComponentFixture<RowEditorDialogComponent>;
  let component: RowEditorDialogComponent;

  const row: GridRow = {
    id: 7,
    country_name: 'France',
    country_code: 'FR',
    calling_code: 33,
    is_active: true,
    meta: { eu: true },
    notes: null,
    created_at: '2026-01-01T00:00:00Z'
  };

  async function open(data: RowEditorDialogData): Promise<void> {
    await TestBed.configureTestingModule({
      imports: [RowEditorDialogComponent],
      providers: [
        provideNoopAnimations(),
        importProvidersFrom(TranslateModule.forRoot()),
        { provide: MAT_DIALOG_DATA, useValue: data },
        { provide: MatDialogRef, useValue: dialogRef },
        { provide: StudioTablesService, useValue: service }
      ]
    }).compileComponents();
    fixture = TestBed.createComponent(RowEditorDialogComponent);
    component = fixture.componentInstance;
    fixture.detectChanges();
  }

  function type(name: string, value: string): void {
    const control = component.form.controls[name];
    control.setValue(value);
    control.markAsDirty();
  }

  beforeEach(() => {
    service = jasmine.createSpyObj<StudioTablesService>('StudioTablesService', [
      'insert',
      'update',
      'foreignKeys',
      'lookup'
    ]);
    service.foreignKeys.and.returnValue(of({}));
    service.lookup.and.returnValue(of([]));
    dialogRef = jasmine.createSpyObj<
      MatDialogRef<RowEditorDialogComponent, boolean>
    >('MatDialogRef', ['close']);
  });

  it('offers one input per column the Data API lets the caller write', async () => {
    await open({ table: countriesTable(), row: null });

    // `id` only serves upserts, `created_at` is not writable.
    expect(component.fields.map((field) => field.column.name)).toEqual([
      'country_name',
      'country_code',
      'calling_code',
      'is_active',
      'meta',
      'notes'
    ]);
    expect(component.fields.map((field) => field.widget)).toEqual([
      'input',
      'input',
      'input',
      'bool',
      'textarea',
      'textarea'
    ]);
  });

  it('inserts only the fields the user filled, typed after their column', async () => {
    service.insert.and.returnValue(of(written([{ id: 8 }])));
    await open({ table: countriesTable(), row: null });

    type('country_code', 'CI');
    type('calling_code', '225');
    type('is_active', 'true');
    type('meta', '{"region":"west"}');
    component.save();

    expect(service.insert).toHaveBeenCalledOnceWith(countriesTable(), {
      country_code: 'CI',
      calling_code: 225,
      is_active: true,
      meta: { region: 'west' }
    });
    expect(dialogRef.close).toHaveBeenCalledOnceWith(true);
  });

  it('updates the touched fields of the row and sends null for an emptied nullable one', async () => {
    service.update.and.returnValue(of(written([row])));
    await open({ table: countriesTable(), row });

    expect(component.form.controls['meta'].value).toBe('{"eu":true}');
    type('calling_code', '');
    component.save();

    expect(service.update).toHaveBeenCalledOnceWith(countriesTable(), row, {
      calling_code: null
    });
    expect(dialogRef.close).toHaveBeenCalledOnceWith(true);
  });

  it('sends nothing while an input is malformed', async () => {
    await open({ table: countriesTable(), row: null });

    type('calling_code', '22x');
    type('meta', '{oops');
    type('is_active', '');
    component.save();

    expect(component.invalid()).toEqual({
      calling_code: 'number',
      meta: 'json',
      is_active: 'required'
    });
    expect(service.insert).not.toHaveBeenCalled();
    expect(dialogRef.close).not.toHaveBeenCalled();
  });

  it('refuses an empty insert and closes an untouched update without a request', async () => {
    await open({ table: countriesTable(), row: null });
    component.save();
    expect(component.error()?.key).toBe('studio_tables.editor.errors.empty');
    expect(service.insert).not.toHaveBeenCalled();

    TestBed.resetTestingModule();
    await open({ table: countriesTable(), row });
    component.save();
    expect(service.update).not.toHaveBeenCalled();
    expect(dialogRef.close).toHaveBeenCalledOnceWith(false);
  });

  it('stays open with a clear message when a row policy refuses the write', async () => {
    service.insert.and.returnValue(
      of({
        data: null,
        error: {
          code: '42501',
          message: 'new row violates row-level security policy',
          details: null,
          hint: null
        },
        count: null,
        status: 403
      })
    );
    await open({ table: countriesTable(), row: null });

    type('country_code', 'CI');
    component.save();
    fixture.detectChanges();

    expect(component.error()?.key).toBe('studio_tables.errors.policy_denied');
    expect(
      (fixture.nativeElement as HTMLElement).querySelector('.studio-editor-error')
        ?.textContent
    ).toContain('studio_tables.errors.policy_denied');
    expect(dialogRef.close).not.toHaveBeenCalled();
    expect(component.saving()).toBeFalse();
  });

  it('reports an update that a policy silently hid (no row written)', async () => {
    service.update.and.returnValue(of(written([])));
    await open({ table: countriesTable(), row });

    type('country_name', 'Francia');
    component.save();

    expect(component.error()?.key).toBe('studio_tables.errors.no_row_affected');
    expect(dialogRef.close).not.toHaveBeenCalled();
  });

  describe('foreign key selector', () => {
    const cities: ExposedTable = {
      name: 'cities',
      table: 'cities',
      public: false,
      primary_key: ['id'],
      columns: [
        column('id', 'int8', { primary_key: true, upsert_only: true }),
        column('label', 'varchar'),
        column('country_id', 'int8')
      ]
    };
    const target: ForeignKeyTarget = { resource: 'countries', key: 'id', display: 'country_name', keyFilterable: true };

    it('searches the rows of the target while typing and writes the key of the row picked', fakeAsync(() => {
      service.foreignKeys.and.returnValue(of({ country_id: target }));
      service.lookup.and.returnValue(
        of([
          { value: '7', label: 'France' },
          { value: '9', label: 'Finland' }
        ])
      );
      service.insert.and.returnValue(of(written([{ id: 1 }])));
      void open({ table: cities, row: null });
      tick();
      fixture.detectChanges();

      const host = fixture.nativeElement as HTMLElement;
      const input = host.querySelector('input.studio-fk-input') as HTMLInputElement;
      expect(input).not.toBeNull();
      expect(host.querySelectorAll('input.studio-fk-input').length).toBe(1);
      expect(host.querySelector('.studio-fk-hint')?.textContent).toContain('studio_tables.editor.foreign_key');

      input.value = 'f';
      input.dispatchEvent(new Event('input'));
      input.value = 'fr';
      input.dispatchEvent(new Event('input'));
      tick(250);
      fixture.detectChanges();

      // One request for what is typed once the typing paused.
      expect(service.lookup).toHaveBeenCalledOnceWith(target, 'fr');
      expect(component.foreignOptions()['country_id'].map((option) => option.label)).toEqual(['France', 'Finland']);

      // Picking a row writes its key, as a typed id would (an int8 travels as text).
      type('country_id', '7');
      type('label', 'Paris');
      component.save();

      expect(service.insert).toHaveBeenCalledOnceWith(cities, { label: 'Paris', country_id: '7' });
    }));

    it('keeps the plain input for a column that references nothing exposed', async () => {
      await open({ table: cities, row: null });

      expect((fixture.nativeElement as HTMLElement).querySelector('input.studio-fk-input')).toBeNull();
      expect(service.lookup).not.toHaveBeenCalled();
    });
  });
});
