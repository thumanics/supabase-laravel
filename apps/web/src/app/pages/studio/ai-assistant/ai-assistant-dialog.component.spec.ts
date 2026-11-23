import { Clipboard } from '@angular/cdk/clipboard';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { importProvidersFrom } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { MAT_DIALOG_DATA, MatDialog, MatDialogRef } from '@angular/material/dialog';
import { MatIconTestingModule } from '@angular/material/icon/testing';
import { provideNoopAnimations } from '@angular/platform-browser/animations';
import { TranslateModule } from '@ngx-translate/core';
import { of } from 'rxjs';
import { FeatureFlagsService } from 'src/app/core/features/feature-flags.service';
import { OPS_API_URL } from '../ops/ops-http';
import { AiAssistantButtonComponent } from './ai-assistant-button.component';
import { AiAssistantDialogComponent, AiAssistantDialogData } from './ai-assistant-dialog.component';
import { AiProposal } from './ai-assistant.service';

const proposal = (overrides: Partial<AiProposal> = {}): AiProposal => ({
  action: 'sql',
  table: null,
  text: 'select id from users limit 10',
  read_only: true,
  warnings: [],
  draft: null,
  model: 'test-model',
  quota: { limit: 50, remaining: 49 },
  ...overrides
});

describe('AiAssistantDialogComponent', () => {
  let fixture: ComponentFixture<AiAssistantDialogComponent>;
  let http: HttpTestingController;
  let closed: jasmine.Spy;
  let copied: jasmine.Spy;
  const byTestId = <T extends HTMLElement>(id: string): T | null => fixture.nativeElement.querySelector(`[data-testid="${id}"]`);
  const settle = async (): Promise<void> => {
    await fixture.whenStable();
    fixture.detectChanges();
  };

  const mount = async (data: AiAssistantDialogData): Promise<void> => {
    closed = jasmine.createSpy('close');
    copied = jasmine.createSpy('copy').and.returnValue(true);
    await TestBed.configureTestingModule({
      imports: [AiAssistantDialogComponent, MatIconTestingModule],
      providers: [
        importProvidersFrom(TranslateModule.forRoot()),
        provideNoopAnimations(),
        provideHttpClient(),
        provideHttpClientTesting(),
        { provide: OPS_API_URL, useValue: '/api' },
        { provide: FeatureFlagsService, useValue: { isEnabled: () => true } },
        { provide: MAT_DIALOG_DATA, useValue: data },
        { provide: MatDialogRef, useValue: { close: closed } },
        { provide: Clipboard, useValue: { copy: copied } }
      ]
    }).compileComponents();
    fixture = TestBed.createComponent(AiAssistantDialogComponent);
    http = TestBed.inject(HttpTestingController);
    fixture.detectChanges();
  };

  const ask = async (text: string): Promise<void> => {
    const input = byTestId<HTMLTextAreaElement>('ai-prompt');
    if (input) {
      input.value = text;
      input.dispatchEvent(new Event('input'));
    }
    fixture.detectChanges();
    byTestId<HTMLButtonElement>('ai-generate')?.click();
  };

  afterEach(() => http.verify());

  it('sends the sentence and shows the proposal as text with the AI notice', async () => {
    await mount({ action: 'sql' });
    expect(byTestId('ai-privacy')).not.toBeNull();
    expect(byTestId<HTMLButtonElement>('ai-generate')?.disabled).toBeTrue();
    expect(byTestId('ai-use')).toBeNull();

    await ask('The ten first users');
    const request = http.expectOne('/api/studio/ai/generate');
    expect(request.request.body).toEqual({ action: 'sql', prompt: 'The ten first users' });
    request.flush({ data: proposal({ text: 'select \'<img src=x onerror=alert(1)>\' as note' }) });
    await settle();

    const output = byTestId('ai-output');
    // The answer of a model is untrusted: it is text, never markup.
    expect(output?.textContent).toBe('select \'<img src=x onerror=alert(1)>\' as note');
    expect(output?.querySelector('img')).toBeNull();
    expect(byTestId('ai-disclaimer')?.textContent).toContain('studio_ai.disclaimer');
    expect(byTestId('ai-quota')).not.toBeNull();
    expect(byTestId('ai-error')).toBeNull();
    expect(closed).not.toHaveBeenCalled();
  });

  it('copies the proposal and hands it to the screen only when asked', async () => {
    await mount({ action: 'sql' });
    await ask('The ten first users');
    const answer = proposal({ read_only: false, warnings: ['not_read_only'] });
    http.expectOne('/api/studio/ai/generate').flush({ data: answer });
    await settle();

    expect(byTestId('ai-warning-not_read_only')?.textContent).toContain('studio_ai.warnings.not_read_only');

    byTestId<HTMLButtonElement>('ai-copy')?.click();
    expect(copied).toHaveBeenCalledWith(answer.text);
    expect(closed).not.toHaveBeenCalled();

    expect(byTestId('ai-use')?.textContent).toContain('studio_ai.open.sql');
    byTestId<HTMLButtonElement>('ai-use')?.click();
    expect(closed).toHaveBeenCalledWith(answer);
  });

  it('sends the table of a policy', async () => {
    await mount({ action: 'policy', table: 'notes' });
    await ask('Everyone reads their own notes');
    const request = http.expectOne('/api/studio/ai/generate');
    expect(request.request.body).toEqual({ action: 'policy', prompt: 'Everyone reads their own notes', table: 'notes' });
    request.flush({ data: proposal({ action: 'policy', table: 'notes', read_only: null, text: 'create policy "notes_own" on "notes"' }) });
    await settle();

    expect(byTestId('ai-use')?.textContent).toContain('studio_ai.open.policy');
  });

  it('shows the refusal of the API and no proposal', async () => {
    await mount({ action: 'module' });
    await ask('A list of things');
    http.expectOne('/api/studio/ai/generate').flush(
      { message: 'The module the assistant proposed is not valid.', code: 'ai_invalid_module', errors: { 'fields.0.type': ['Not supported.'] } },
      { status: 422, statusText: 'Unprocessable' }
    );
    await settle();

    expect(byTestId('ai-error')?.textContent).toContain('The module the assistant proposed is not valid.');
    expect(byTestId('ai-error-detail')?.textContent).toContain('fields.0.type: Not supported.');
    expect(byTestId('ai-output')).toBeNull();
    expect(byTestId('ai-use')).toBeNull();
  });
});

describe('AiAssistantButtonComponent', () => {
  const mount = async (enabled: boolean, answer?: AiProposal): Promise<{ fixture: ComponentFixture<AiAssistantButtonComponent>; open: jasmine.Spy }> => {
    const open = jasmine.createSpy('open').and.returnValue({ afterClosed: () => of(answer) });
    await TestBed.configureTestingModule({
      imports: [AiAssistantButtonComponent, MatIconTestingModule],
      providers: [
        importProvidersFrom(TranslateModule.forRoot()),
        provideHttpClient(),
        provideHttpClientTesting(),
        { provide: OPS_API_URL, useValue: '/api' },
        { provide: FeatureFlagsService, useValue: { isEnabled: (key: string) => enabled && key === 'ai_assistant' } },
        { provide: MatDialog, useValue: { open } }
      ]
    }).compileComponents();
    const fixture = TestBed.createComponent(AiAssistantButtonComponent);
    fixture.componentRef.setInput('action', 'policy');
    fixture.componentRef.setInput('table', 'notes');
    fixture.detectChanges();
    return { fixture, open };
  };

  it('is hidden while the brick is off', async () => {
    const { fixture } = await mount(false);
    expect(fixture.nativeElement.querySelector('[data-testid="ai-assistant-open"]')).toBeNull();
  });

  it('opens the panel for its action and emits the chosen proposal', async () => {
    const answer = proposal({ action: 'policy', table: 'notes' });
    const { fixture, open } = await mount(true, answer);
    const emitted: AiProposal[] = [];
    fixture.componentInstance.proposal.subscribe((value) => emitted.push(value));

    fixture.nativeElement.querySelector('[data-testid="ai-assistant-open"]').click();

    expect(open.calls.mostRecent().args[1].data).toEqual({ action: 'policy', table: 'notes' });
    expect(emitted).toEqual([answer]);
  });
});
