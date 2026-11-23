import { provideHttpClient, withXhr } from '@angular/common/http';
import { provideHttpClientTesting } from '@angular/common/http/testing';
import { importProvidersFrom } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { MAT_DIALOG_DATA, MatDialogRef } from '@angular/material/dialog';
import { provideNoopAnimations } from '@angular/platform-browser/animations';
import { TranslateModule } from '@ngx-translate/core';
import { IconsService } from 'src/app/core/icons/icons.service';
import { OpsError } from '../../ops/ops-http';
import { SchemaEditDialogComponent, SchemaEditDialogData } from './schema-edit-dialog.component';
import { schemaSnapshot } from './schema.fixtures';
import { StudioSchemaService } from './studio-schema.service';

describe('SchemaEditDialogComponent', () => {
  let service: jasmine.SpyObj<StudioSchemaService>;
  let dialogRef: jasmine.SpyObj<MatDialogRef<SchemaEditDialogComponent, boolean>>;
  let fixture: ComponentFixture<SchemaEditDialogComponent>;
  let component: SchemaEditDialogComponent;

  const snapshot = schemaSnapshot();
  const [authors, notes] = snapshot.tables;
  const done = { data: { statements: [] }, error: null };

  async function open(data: SchemaEditDialogData): Promise<void> {
    await TestBed.configureTestingModule({
      imports: [SchemaEditDialogComponent],
      providers: [
        provideNoopAnimations(),
        provideHttpClient(withXhr()),
        provideHttpClientTesting(),
        importProvidersFrom(TranslateModule.forRoot()),
        { provide: MAT_DIALOG_DATA, useValue: data },
        { provide: MatDialogRef, useValue: dialogRef },
        { provide: StudioSchemaService, useValue: service }
      ]
    }).compileComponents();
    // `mat:` svgIcon resolver, as at bootstrap (icon requests hit the test backend).
    TestBed.inject(IconsService);
    fixture = TestBed.createComponent(SchemaEditDialogComponent);
    component = fixture.componentInstance;
    fixture.detectChanges();
  }

  beforeEach(() => {
    service = jasmine.createSpyObj<StudioSchemaService>('StudioSchemaService', [
      'createTable',
      'addColumn',
      'renameColumn',
      'addRelation'
    ]);
    dialogRef = jasmine.createSpyObj<MatDialogRef<SchemaEditDialogComponent, boolean>>('MatDialogRef', ['close']);
  });

  describe('foreign key selector', () => {
    it('offers the tables, then only the columns a foreign key may point at', async () => {
      await open({ mode: 'relation', snapshot, table: notes, column: 'author_id' });

      expect(component.targetTables.map((table) => table.name)).toEqual(['authors', 'notes', 'users']);
      expect(component.targetColumns()).toEqual([]);
      expect(component.valid()).toBeFalse();

      component.selectTargetTable('authors');

      // `label` is neither the key nor unique; the primary key is preselected.
      expect(component.targetColumns().map((column) => column.name)).toEqual(['id', 'code']);
      expect(component.targetColumn()).toBe('id');
      expect(component.valid()).toBeTrue();
    });

    it('refuses types that do not match before anything is sent', async () => {
      await open({ mode: 'relation', snapshot, table: notes, column: 'author_id' });
      component.selectTargetTable('authors');
      component.targetColumn.set('code');
      fixture.detectChanges();

      expect(component.typeMismatch()).toBeTrue();
      expect(component.valid()).toBeFalse();
      expect((fixture.nativeElement as HTMLElement).querySelector('.schema-fk-mismatch')).not.toBeNull();
      expect((fixture.nativeElement as HTMLElement).querySelector<HTMLButtonElement>('.schema-dialog-save')?.disabled).toBeTrue();

      await component.save();
      expect(service.addRelation).not.toHaveBeenCalled();
    });

    it('refuses "set null" on a column that refuses null', async () => {
      await open({ mode: 'relation', snapshot, table: notes, column: 'author_id' });
      component.selectTargetTable('authors');
      component.onDelete.set('set_null');
      expect(component.valid()).toBeFalse();

      component.sourceColumn.set('owner_id');
      expect(component.valid()).toBeTrue();
    });

    it('sends the choice and closes once the API accepted it', async () => {
      service.addRelation.and.resolveTo(done);
      await open({ mode: 'relation', snapshot, table: notes, column: 'owner_id' });
      component.selectTargetTable('users');
      component.onDelete.set('set_null');

      await component.save();

      expect(service.addRelation).toHaveBeenCalledOnceWith('notes', {
        column: 'owner_id',
        foreign_table: 'users',
        foreign_column: 'id',
        on_delete: 'set_null'
      });
      expect(dialogRef.close).toHaveBeenCalledOnceWith(true);
    });

    it('stays open with the message of the API when it refuses', async () => {
      service.addRelation.and.resolveTo({ data: null, error: new OpsError('The types do not match', 422, 'http_error') });
      await open({ mode: 'relation', snapshot, table: notes, column: 'author_id' });
      component.selectTargetTable('authors');

      await component.save();
      fixture.detectChanges();

      expect((fixture.nativeElement as HTMLElement).querySelector('.schema-dialog-error')?.textContent).toContain('The types do not match');
      expect(dialogRef.close).not.toHaveBeenCalled();
    });
  });

  it('creates a table from names, listed types and listed defaults only', async () => {
    service.createTable.and.resolveTo(done);
    await open({ mode: 'table', snapshot });

    component.tableName.set('Books; drop');
    expect(component.valid()).toBeFalse();

    component.tableName.set('books');
    component.primaryKey.set('uuid');
    component.addColumn();
    component.patchColumn(0, { name: 'title', type: 'text', nullable: false, defaultKind: 'literal', defaultValue: 'Untitled' });
    component.addColumn();
    component.patchColumn(1, { name: 'released_on', type: 'date', defaultKind: 'current_date' });
    component.addColumn();
    component.patchColumn(2, { name: 'Bad Name' });
    expect(component.valid()).toBeFalse();
    component.removeColumn(2);

    // An expression does not follow its column to a type it does not suit.
    expect(component.expressionsFor('date')).toEqual(['now', 'current_date']);
    component.patchColumn(1, { type: 'timestamptz' });
    expect(component.columns()[1].defaultKind).toBe('none');
    component.patchColumn(1, { defaultKind: 'now' });

    await component.save();

    expect(service.createTable).toHaveBeenCalledOnceWith({
      name: 'books',
      primary_key: 'uuid',
      created_at: true,
      columns: [
        { name: 'title', type: 'text', nullable: false, default: { kind: 'literal', value: 'Untitled' } },
        { name: 'released_on', type: 'timestamptz', nullable: true, default: { kind: 'expression', value: 'now' } }
      ]
    });
    expect(dialogRef.close).toHaveBeenCalledOnceWith(true);
  });

  it('renames a column of a foreign key only with the explicit confirmation', async () => {
    service.renameColumn.and.resolveTo(done);
    await open({ mode: 'rename', snapshot, table: authors, column: 'id' });

    component.newName.set('author_id');
    expect(component.renameRelations.length).toBe(1);
    expect(component.valid()).toBeFalse();

    component.cascade.set(true);
    await component.save();

    expect(service.renameColumn).toHaveBeenCalledOnceWith('authors', 'id', 'author_id', true);
  });
});
