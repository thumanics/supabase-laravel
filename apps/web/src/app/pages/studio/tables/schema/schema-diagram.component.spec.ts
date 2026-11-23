import { provideHttpClient, withXhr } from '@angular/common/http';
import { provideHttpClientTesting } from '@angular/common/http/testing';
import { importProvidersFrom } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { MatDialog } from '@angular/material/dialog';
import { provideNoopAnimations } from '@angular/platform-browser/animations';
import { provideRouter } from '@angular/router';
import { TranslateModule } from '@ngx-translate/core';
import { of } from 'rxjs';
import { IconsService } from 'src/app/core/icons/icons.service';
import { OpsError } from '../../ops/ops-http';
import { SchemaDiagramComponent } from './schema-diagram.component';
import { schemaSnapshot } from './schema.fixtures';
import { CARD_WIDTH, POSITIONS_KEY, layout } from './schema.model';
import { StudioSchemaService } from './studio-schema.service';

describe('SchemaDiagramComponent', () => {
  let service: jasmine.SpyObj<StudioSchemaService>;
  let dialog: jasmine.SpyObj<MatDialog>;
  let fixture: ComponentFixture<SchemaDiagramComponent>;
  let component: SchemaDiagramComponent;

  const host = (): HTMLElement => fixture.nativeElement as HTMLElement;
  const card = (table: string): HTMLElement => host().querySelector(`[data-table="${table}"]`) as HTMLElement;

  function pointer(type: string, x: number, y: number): PointerEvent {
    return new PointerEvent(type, { clientX: x, clientY: y, button: 0, bubbles: true });
  }

  async function create(): Promise<void> {
    fixture = TestBed.createComponent(SchemaDiagramComponent);
    component = fixture.componentInstance;
    await new Promise((resolve) => setTimeout(resolve));
    fixture.detectChanges();
  }

  beforeEach(async () => {
    localStorage.removeItem(POSITIONS_KEY);
    service = jasmine.createSpyObj<StudioSchemaService>('StudioSchemaService', ['load', 'dropColumn', 'dropRelation']);
    service.load.and.resolveTo({ data: schemaSnapshot(), error: null });
    dialog = jasmine.createSpyObj<MatDialog>('MatDialog', ['open']);

    await TestBed.configureTestingModule({
      imports: [SchemaDiagramComponent],
      providers: [
        provideRouter([]),
        provideNoopAnimations(),
        provideHttpClient(withXhr()),
        provideHttpClientTesting(),
        importProvidersFrom(TranslateModule.forRoot()),
        { provide: StudioSchemaService, useValue: service },
        { provide: MatDialog, useValue: dialog }
      ]
    }).compileComponents();
    TestBed.inject(IconsService);
  });

  afterEach(() => localStorage.removeItem(POSITIONS_KEY));

  it('shows one card per table with its columns, types and nullability', async () => {
    await create();

    expect(host().querySelectorAll('.schema-card').length).toBe(3);
    const rows = [...card('notes').querySelectorAll('.schema-column')].map((row) =>
      [row.querySelector('.schema-column__name')?.textContent?.trim(), row.querySelector('.schema-column__type')?.textContent?.trim()].join(' ')
    );
    expect(rows).toEqual(['id bigint', 'author_id bigint', 'owner_id bigint?', 'body text?']);
    expect(card('users').classList).toContain('is-protected');
  });

  it('draws one curve per foreign key, between the cards it joins', async () => {
    await create();

    const links = [...host().querySelectorAll('path.schema-link')];
    expect(links.length).toBe(2);
    expect(component.relations().map((drawn) => drawn.relation.name)).toEqual(['notes_author_id_fkey', 'notes_owner_id_fkey']);

    // notes stands on the right of authors on the default grid: the curve leaves notes by its left edge.
    const positions = layout(schemaSnapshot().tables);
    expect(links[0].getAttribute('d')).toContain(`M ${positions['notes'].x} `);
    expect(links[0].getAttribute('d')).toContain(` ${positions['authors'].x + CARD_WIDTH} `);
  });

  it('selects a relation on click and only lets an editable table lose it', async () => {
    await create();

    (host().querySelector('[data-relation="notes_author_id_fkey"]') as SVGPathElement).dispatchEvent(new MouseEvent('click'));
    fixture.detectChanges();

    expect(host().querySelector('.schema-selected')?.textContent).toContain('notes.author_id → authors.id');
    expect(host().querySelector('.schema-drop-relation')).not.toBeNull();
    expect(host().querySelector('path.schema-link.is-selected')).not.toBeNull();
  });

  it('moves a card with the pointer, redraws its relations and remembers its place', async () => {
    await create();
    const before = component.position(schemaSnapshot().tables[1]);
    const pathBefore = component.relations()[0].path;

    card('notes').querySelector('.schema-card__header')?.dispatchEvent(pointer('pointerdown', 100, 100));
    const canvas = host().querySelector('.schema-canvas') as HTMLElement;
    canvas.dispatchEvent(pointer('pointermove', 160, 130));
    canvas.dispatchEvent(pointer('pointerup', 160, 130));
    fixture.detectChanges();

    const moved = { x: before.x + 60, y: before.y + 30 };
    expect(card('notes').style.left).toBe(`${moved.x}px`);
    expect(card('notes').style.top).toBe(`${moved.y}px`);
    expect(component.relations()[0].path).not.toBe(pathBefore);
    expect(JSON.parse(localStorage.getItem(POSITIONS_KEY) ?? '{}')).toEqual({ notes: moved });

    // A new visit starts from what was kept.
    fixture.destroy();
    await create();
    expect(card('notes').style.left).toBe(`${moved.x}px`);

    component.resetLayout();
    fixture.detectChanges();
    expect(card('notes').style.left).toBe(`${before.x}px`);
    expect(localStorage.getItem(POSITIONS_KEY)).toBe('{}');
  });

  it('pans the canvas by its background and zooms within bounds', async () => {
    await create();
    const canvas = host().querySelector('.schema-canvas') as HTMLElement;

    canvas.dispatchEvent(pointer('pointerdown', 10, 10));
    canvas.dispatchEvent(pointer('pointermove', 60, 40));
    canvas.dispatchEvent(pointer('pointerup', 60, 40));
    expect(component.pan()).toEqual({ x: 74, y: 54 });
    expect(localStorage.getItem(POSITIONS_KEY)).toBeNull();

    for (let step = 0; step < 30; step++) {
      component.zoomBy(1.2);
    }
    expect(component.zoom()).toBe(2);
    for (let step = 0; step < 60; step++) {
      component.zoomBy(1 / 1.2);
    }
    expect(component.zoom()).toBe(0.3);
  });

  it('dims the tables the search does not match', async () => {
    await create();

    component.search.set('AUTHOR');
    fixture.detectChanges();

    // `authors` by its name, `notes` by its column author_id.
    expect(card('authors').classList).not.toContain('is-dimmed');
    expect(card('notes').classList).not.toContain('is-dimmed');
    expect(card('users').classList).toContain('is-dimmed');
  });

  it('offers the changes on the editable tables only', async () => {
    await create();

    expect(host().querySelector('.schema-create-table')).not.toBeNull();
    expect(card('notes').querySelector('.schema-card__menu')).not.toBeNull();
    expect(card('notes').querySelectorAll('.schema-column__menu').length).toBe(4);
    expect(card('users').querySelector('.schema-card__menu')).toBeNull();
    expect(card('users').querySelector('.schema-column__menu')).toBeNull();
    expect(host().querySelector('.schema-read-only')).toBeNull();
  });

  it('is read-only when the installation switched the writes off', async () => {
    service.load.and.resolveTo({ data: schemaSnapshot(false), error: null });
    await create();

    expect(host().querySelector('.schema-read-only')).not.toBeNull();
    expect(host().querySelector('.schema-create-table')).toBeNull();
    expect(host().querySelector('.schema-card__menu')).toBeNull();
    expect(host().querySelector('.schema-column__menu')).toBeNull();

    component.selected.set(component.relations()[0].relation);
    fixture.detectChanges();
    expect(host().querySelector('.schema-drop-relation')).toBeNull();
  });

  it('drops a column with its foreign keys only after the confirmation that names them', async () => {
    dialog.open.and.returnValue({ afterClosed: () => of(true) } as never);
    service.dropColumn.and.resolveTo({ data: { statements: [] }, error: null });
    await create();
    const changed = jasmine.createSpy('changed');
    component.changed.subscribe(changed);
    const [, notes] = schemaSnapshot().tables;

    await component.dropColumn(notes, notes.columns[1]);

    expect(dialog.open).toHaveBeenCalledTimes(1);
    expect(service.dropColumn).toHaveBeenCalledOnceWith('notes', 'author_id', true);
    expect(service.load).toHaveBeenCalledTimes(2);
    expect(changed).toHaveBeenCalledTimes(1);

    // A column no relation uses: no cascade asked. A refused confirmation: nothing sent.
    await component.dropColumn(notes, notes.columns[3]);
    expect(service.dropColumn.calls.mostRecent().args).toEqual(['notes', 'body', false]);

    dialog.open.and.returnValue({ afterClosed: () => of(false) } as never);
    await component.dropColumn(notes, notes.columns[3]);
    expect(service.dropColumn).toHaveBeenCalledTimes(2);
  });

  it('says so when the schema cannot be read', async () => {
    service.load.and.resolveTo({ data: null, error: new OpsError('Forbidden', 403, 'forbidden') });
    await create();

    expect(host().querySelector('.schema-error')?.textContent).toContain('studio_schema.errors.admin_only');
    expect(host().querySelector('.schema-canvas')).toBeNull();
  });
});
