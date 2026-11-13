import { importProvidersFrom } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { MatIconTestingModule } from '@angular/material/icon/testing';
import { provideNoopAnimations } from '@angular/platform-browser/animations';
import { TranslateModule } from '@ngx-translate/core';
import { member, message } from '../chat.testing';
import { ChatComposerComponent, ChatComposerSubmit, MAX_FILE_SIZE } from './chat-composer.component';

describe('ChatComposerComponent', () => {
  let fixture: ComponentFixture<ChatComposerComponent>;
  let root: HTMLElement;
  let submitted: ChatComposerSubmit[];
  let typed: number;

  const textarea = (): HTMLTextAreaElement => root.querySelector('[data-testid="composer-input"]') as HTMLTextAreaElement;
  const sendButton = (): HTMLButtonElement => root.querySelector('[data-testid="composer-send"]') as HTMLButtonElement;
  const type = (value: string): void => {
    const element = textarea();
    element.value = value;
    element.setSelectionRange(value.length, value.length);
    element.dispatchEvent(new Event('input'));
    fixture.detectChanges();
  };
  const press = (key: string, init: KeyboardEventInit = {}): KeyboardEvent => {
    const event = new KeyboardEvent('keydown', { key, cancelable: true, ...init });
    textarea().dispatchEvent(event);
    fixture.detectChanges();
    return event;
  };
  const file = (name: string, size: number): File => {
    const blob = new File(['x'], name, { type: 'text/plain' });
    Object.defineProperty(blob, 'size', { value: size });
    return blob;
  };
  const pick = (files: File[]): void => {
    const input = root.querySelector('[data-testid="composer-file-input"]') as HTMLInputElement;
    Object.defineProperty(input, 'files', { value: files, configurable: true });
    input.dispatchEvent(new Event('change'));
    fixture.detectChanges();
  };

  beforeEach(async () => {
    await TestBed.configureTestingModule({
      imports: [ChatComposerComponent, MatIconTestingModule],
      providers: [importProvidersFrom(TranslateModule.forRoot()), provideNoopAnimations()]
    }).compileComponents();

    fixture = TestBed.createComponent(ChatComposerComponent);
    fixture.componentRef.setInput('viewerId', 1);
    fixture.componentRef.setInput('members', [
      member({ user_id: 1, first_name: 'Alice', last_name: 'A' }),
      member({ user_id: 2, first_name: 'Bob', last_name: 'Martin' }),
      member({ user_id: 3, first_name: 'Carl', last_name: 'Bobson' })
    ]);
    submitted = [];
    typed = 0;
    fixture.componentInstance.submitted.subscribe((event) => submitted.push(event));
    fixture.componentInstance.typing.subscribe(() => typed++);
    fixture.detectChanges();
    root = fixture.nativeElement as HTMLElement;
  });

  it('sends the trimmed text on Enter and keeps Shift+Enter for a new line', () => {
    expect(sendButton().disabled).toBeTrue();

    type('  hello\nworld  ');
    expect(typed).toBe(1);
    expect(press('Enter', { shiftKey: true }).defaultPrevented).toBeFalse();
    expect(submitted).toEqual([]);

    expect(press('Enter').defaultPrevented).toBeTrue();
    expect(submitted).toEqual([{ body: 'hello\nworld', files: [], mentions: [] }]);

    fixture.componentInstance.reset();
    fixture.detectChanges();
    expect(textarea().value).toBe('');
  });

  it('does not send an empty message nor while a message is being sent', () => {
    type('   ');
    press('Enter');
    expect(submitted).toEqual([]);

    type('hello');
    fixture.componentRef.setInput('busy', true);
    fixture.detectChanges();
    press('Enter');
    expect(submitted).toEqual([]);
    expect(sendButton().disabled).toBeTrue();
  });

  it('offers the members after an @ and turns the picked one into a mention', () => {
    type('hi @bo');
    const options = Array.from(root.querySelectorAll<HTMLButtonElement>('[data-testid="mention-suggestions"] button'));
    // The viewer is never offered; names are matched anywhere.
    expect(options.map((option) => option.textContent?.trim())).toEqual(['@Bob Martin', '@Carl Bobson']);

    // Enter picks the first suggestion instead of sending.
    press('Enter');
    expect(submitted).toEqual([]);
    expect(textarea().value).toBe('hi @Bob Martin ');
    expect(root.querySelector('[data-testid="mention-suggestions"]')).toBeNull();

    press('Enter');
    expect(submitted).toEqual([{ body: 'hi @Bob Martin', files: [], mentions: [2] }]);
  });

  it('drops a mention whose name was erased from the text', () => {
    type('@car');
    press('Enter');
    type('nobody in particular');
    press('Enter');

    expect(submitted).toEqual([{ body: 'nobody in particular', files: [], mentions: [] }]);
  });

  it('attaches files, refuses the ones that are too big and sends them without text', () => {
    pick([file('notes.txt', 100), file('huge.bin', MAX_FILE_SIZE + 1)]);

    expect(root.querySelector('[data-testid="composer-files"]')?.textContent).toContain('notes.txt');
    expect(root.querySelector('[data-testid="composer-files"]')?.textContent).not.toContain('huge.bin');
    expect(root.querySelector('[role="alert"]')).not.toBeNull();

    sendButton().click();
    expect(submitted.length).toBe(1);
    expect(submitted[0].body).toBe('');
    expect(submitted[0].files.map((item) => item.name)).toEqual(['notes.txt']);
  });

  it('edits a message: its text is loaded, files are not offered, Escape cancels', () => {
    let cancelled = 0;
    fixture.componentInstance.cancelEdit.subscribe(() => cancelled++);
    fixture.componentRef.setInput('editing', message({ body: 'original' }));
    fixture.detectChanges();

    expect(textarea().value).toBe('original');
    expect(root.querySelector('[data-testid="composer-editing"]')).not.toBeNull();
    expect(root.querySelector('[data-testid="composer-attach"]')).toBeNull();

    type('changed');
    expect(typed).toBe(0);
    press('Escape');
    expect(cancelled).toBe(1);
  });
});
