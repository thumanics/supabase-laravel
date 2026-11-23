import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { importProvidersFrom } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { MatIconTestingModule } from '@angular/material/icon/testing';
import { provideNoopAnimations } from '@angular/platform-browser/animations';
import { TranslateModule } from '@ngx-translate/core';
import { OPS_API_URL } from '../ops/ops-http';
import { SqlEditorComponent } from './sql-editor.component';
import { providePageToolbarTesting } from '../../../shared/page-toolbar/page-toolbar.testing';

describe('SqlEditorComponent', () => {
  let fixture: ComponentFixture<SqlEditorComponent>;
  let http: HttpTestingController;
  const byTestId = <T extends HTMLElement>(id: string): T | null => fixture.nativeElement.querySelector(`[data-testid="${id}"]`);
  const settle = async (): Promise<void> => {
    await fixture.whenStable();
    fixture.detectChanges();
  };

  beforeEach(async () => {
    localStorage.removeItem('studio_sql_last_query');
    await TestBed.configureTestingModule({
      imports: [SqlEditorComponent, MatIconTestingModule],
      providers: [
        ...providePageToolbarTesting(),
        importProvidersFrom(TranslateModule.forRoot()),
        provideNoopAnimations(),
        provideHttpClient(),
        provideHttpClientTesting(),
        { provide: OPS_API_URL, useValue: '/api' }
      ]
    }).compileComponents();
    fixture = TestBed.createComponent(SqlEditorComponent);
    http = TestBed.inject(HttpTestingController);
    fixture.detectChanges();
  });

  afterEach(() => http.verify());

  it('sends the statement read only and shows the rows', async () => {
    byTestId<HTMLButtonElement>('sql-run')?.click();
    const request = http.expectOne('/api/studio/sql');
    expect(request.request.body).toEqual({ query: 'select now();', write: false });
    request.flush({
      data: { columns: ['id', 'note'], rows: [[1, null]], row_count: 1, truncated: false, affected: null, read_only: true, duration_ms: 4 }
    });
    await settle();

    const cells = Array.from(byTestId('sql-result')?.querySelectorAll('td') ?? []).map((cell) => cell.textContent?.trim());
    expect(cells).toEqual(['1', 'NULL']);
    expect(byTestId('sql-error')).toBeNull();
  });

  it('puts a proposal of the assistant in the editor without running it', async () => {
    const write = byTestId<HTMLElement>('sql-write')?.querySelector('button');
    write?.click();
    await settle();

    const component = fixture.componentInstance as unknown as { adopt(proposal: { text: string }): void };
    component.adopt({ text: 'delete from users' });
    await settle();

    expect(byTestId('ai-assistant-open')).not.toBeNull();
    expect(byTestId<HTMLTextAreaElement>('sql-query')?.value).toBe('delete from users');
    // Back to read only, and nothing was sent: the administrator reviews and runs.
    expect(byTestId('sql-mode')?.textContent).toContain('studio_sql.mode_read');
    http.expectNone('/api/studio/sql');
  });

  it('shows the message of the database when the statement fails', async () => {
    byTestId<HTMLButtonElement>('sql-run')?.click();
    http.expectOne('/api/studio/sql').flush({ message: 'relation "nope" does not exist' }, { status: 422, statusText: 'Unprocessable' });
    await settle();

    expect(byTestId('sql-error')?.textContent).toContain('relation "nope" does not exist');
    expect(byTestId('sql-result')).toBeNull();
  });
});
