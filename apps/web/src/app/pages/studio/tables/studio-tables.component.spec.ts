import { provideHttpClient, withXhr } from '@angular/common/http';
import { provideHttpClientTesting } from '@angular/common/http/testing';
import { importProvidersFrom } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { provideNoopAnimations } from '@angular/platform-browser/animations';
import { provideRouter } from '@angular/router';
import { TranslateModule } from '@ngx-translate/core';
import { of, throwError } from 'rxjs';
import { IconsService } from 'src/app/core/icons/icons.service';
import { RestResponse } from 'src/app/core/data-client/rest-types';
import { permissionGuard } from 'src/app/guards/permission.guard';
import { Authority } from 'src/static-data/authority.constants';
import { StudioTablesComponent } from './studio-tables.component';
import { countriesTable } from './studio-tables.fixtures';
import { ExposedTable, GridQuery, GridRow } from './studio-tables.model';
import studioTablesRoutes from './studio-tables.routes';
import { StudioTablesService } from './studio-tables.service';

function page(rows: GridRow[], count: number): RestResponse<GridRow[]> {
  return { data: rows, error: null, count, status: 200 };
}

describe('StudioTablesComponent', () => {
  let service: jasmine.SpyObj<StudioTablesService>;
  let fixture: ComponentFixture<StudioTablesComponent>;
  let component: StudioTablesComponent;

  const keyless: ExposedTable = {
    ...countriesTable(),
    name: 'audit',
    table: 'audit',
    primary_key: []
  };

  function create(): void {
    fixture = TestBed.createComponent(StudioTablesComponent);
    component = fixture.componentInstance;
    fixture.detectChanges();
  }

  function text(selector: string): string {
    const element = (fixture.nativeElement as HTMLElement).querySelector(selector);
    return element?.textContent?.trim() ?? '';
  }

  function lastQuery(): GridQuery {
    return service.rows.calls.mostRecent().args[1];
  }

  beforeEach(async () => {
    service = jasmine.createSpyObj<StudioTablesService>('StudioTablesService', [
      'tables',
      'rows',
      'delete',
      'policies'
    ]);
    service.tables.and.returnValue(of([countriesTable(), keyless]));
    service.rows.and.returnValue(
      of(
        page(
          [
            { id: 1, country_name: 'Ivory Coast', is_active: true, meta: null },
            { id: 2, country_name: 'France', is_active: false, meta: { eu: true } }
          ],
          42
        )
      )
    );

    await TestBed.configureTestingModule({
      imports: [StudioTablesComponent],
      providers: [
        provideRouter([]),
        provideNoopAnimations(),
        provideHttpClient(withXhr()),
        provideHttpClientTesting(),
        importProvidersFrom(TranslateModule.forRoot()),
        { provide: StudioTablesService, useValue: service }
      ]
    }).compileComponents();

    // `mat:` svgIcon resolver, as at bootstrap (icon requests hit the test backend).
    TestBed.inject(IconsService);
  });

  it('is reserved to administrators by its route', () => {
    const route = studioTablesRoutes[0];

    expect(route.canActivate).toContain(permissionGuard);
    expect(route.data?.['permissions'].only).toEqual([Authority.ADMIN]);
  });

  it('loads the catalogue, selects the first table and shows its first page', () => {
    create();

    expect(component.table()?.name).toBe('countries');
    expect(service.rows).toHaveBeenCalledTimes(1);
    expect(lastQuery()).toEqual({
      page: 0,
      pageSize: 25,
      sort: null,
      filters: [],
      search: ''
    });
    expect(component.count()).toBe(42);

    const cells = (fixture.nativeElement as HTMLElement).querySelectorAll(
      'tr.mat-mdc-row'
    );
    expect(cells.length).toBe(2);
    expect(cells[0].textContent).toContain('Ivory Coast');
    // null is told apart from an empty text; JSON is printed as JSON.
    expect(cells[0].textContent).toContain('NULL');
    expect(cells[1].textContent).toContain('{"eu":true}');
  });

  it('tells a non-administrator why the catalogue is not shown', () => {
    service.tables.and.returnValue(throwError(() => ({ status: 403 })));
    create();

    expect(text('.studio-catalogue-error')).toBe('studio_tables.errors.admin_only');
    expect(service.rows).not.toHaveBeenCalled();
  });

  it('shows a clear message when a row policy refuses the read', () => {
    service.rows.and.returnValue(
      of({
        data: null,
        error: {
          code: '42501',
          message: 'permission denied for table countries',
          details: null,
          hint: null
        },
        count: null,
        status: 403
      })
    );
    create();

    expect(text('.studio-error')).toBe('studio_tables.errors.policy_denied');
    expect(component.rows()).toEqual([]);
  });

  it('reloads from the first page with the filters, the search and the sort', () => {
    create();
    component.onPage({ pageIndex: 3, pageSize: 10, length: 42 });
    expect(lastQuery().page).toBe(3);

    component.filterColumn = 'calling_code';
    component.filterOperator = 'is_null';
    component.filterValue = 'ignored';
    component.addFilter();
    expect(lastQuery()).toEqual(
      jasmine.objectContaining({
        page: 0,
        pageSize: 10,
        filters: [{ column: 'calling_code', operator: 'is_null', value: '' }]
      })
    );

    component.searchText = ' ivo ';
    component.applySearch();
    expect(lastQuery().search).toBe('ivo');

    component.onSort({ active: 'country_name', direction: 'desc' });
    expect(lastQuery().sort).toEqual({ column: 'country_name', direction: 'desc' });

    component.removeFilter(0);
    expect(lastQuery().filters).toEqual([]);
  });

  it('does not add a filter without a column or a value', () => {
    create();
    component.filterColumn = 'country_code';
    component.filterOperator = 'eq';
    component.filterValue = '';

    expect(component.canAddFilter()).toBeFalse();
    component.addFilter();
    expect(service.rows).toHaveBeenCalledTimes(1);
  });

  it('resets the grid state and hides the row actions on a table without a key', () => {
    create();
    component.searchText = 'x';
    component.applySearch();

    component.selectTable('audit');
    fixture.detectChanges();

    expect(service.rows.calls.mostRecent().args[0].name).toBe('audit');
    expect(lastQuery().search).toBe('');
    expect(component.editable()).toBeFalse();
    expect(component.displayedColumns()).not.toContain(component.actionsColumn);
    expect(
      (fixture.nativeElement as HTMLElement).querySelector('.studio-edit')
    ).toBeNull();
  });
});
