import { importProvidersFrom } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { MatIconTestingModule } from '@angular/material/icon/testing';
import { provideNoopAnimations } from '@angular/platform-browser/animations';
import { TranslateModule } from '@ngx-translate/core';
import { ChatMessage } from '../chat.models';
import { message } from '../chat.testing';
import { ChatMessageComponent } from './chat-message.component';

describe('ChatMessageComponent', () => {
  let fixture: ComponentFixture<ChatMessageComponent>;

  const render = (value: ChatMessage, inputs: Record<string, unknown> = {}): HTMLElement => {
    fixture = TestBed.createComponent(ChatMessageComponent);
    fixture.componentRef.setInput('message', value);
    Object.entries(inputs).forEach(([name, input]) => fixture.componentRef.setInput(name, input));
    fixture.detectChanges();
    return fixture.nativeElement as HTMLElement;
  };
  const query = (root: HTMLElement, testId: string): HTMLElement | null => root.querySelector(`[data-testid="${testId}"]`);

  beforeEach(async () => {
    await TestBed.configureTestingModule({
      imports: [ChatMessageComponent, MatIconTestingModule],
      providers: [importProvidersFrom(TranslateModule.forRoot()), provideNoopAnimations()]
    }).compileComponents();
  });

  it('shows the author and renders the body as text, never as HTML', () => {
    const html = '<img src=x onerror="alert(1)"><b>bold</b>';
    const root = render(message({ body: html }));

    expect(query(root, 'message-author')?.textContent?.trim()).toBe('Bob Martin');
    expect(query(root, 'message-body')?.textContent).toBe(html);
    expect(root.querySelector('[data-testid="message-body"] img')).toBeNull();
    expect(root.querySelector('[data-testid="message-body"] b')).toBeNull();
  });

  it('replaces a deleted message with a notice and offers no action', () => {
    const root = render(message({ body: null, deleted_at: '2026-11-13T10:05:00+00:00' }), { viewerId: 2, staff: true });

    expect(query(root, 'message-deleted')).not.toBeNull();
    expect(query(root, 'message-body')).toBeNull();
    expect(query(root, 'message-more')).toBeNull();
    expect(query(root, 'message-reply')).toBeNull();
  });

  it('lists the reactions with their count and marks the viewer’s own', () => {
    const root = render(message({ reactions: { '👍': [1, 2], '🎉': [3], '😶': [] } }), { viewerId: 1 });
    const chips = Array.from(root.querySelectorAll<HTMLButtonElement>('.chat-reaction'));
    const emitted: string[] = [];
    fixture.componentInstance.react.subscribe((emoji) => emitted.push(emoji));

    expect(chips.map((chip) => chip.textContent?.replace(/\s+/g, ''))).toEqual(['👍2', '🎉1']);
    expect(chips[0].classList.contains('chat-reaction--mine')).toBeTrue();
    expect(chips[1].classList.contains('chat-reaction--mine')).toBeFalse();

    chips[1].click();
    expect(emitted).toEqual(['🎉']);
  });

  it('offers the actions the viewer may take', () => {
    // Somebody else's message, plain member: the menu (react, reply, copy).
    let root = render(message(), { viewerId: 1 });
    expect(query(root, 'message-more')).not.toBeNull();

    // The author edits and deletes; a moderator pins and deletes.
    root = render(message(), { viewerId: 2 });
    expect(query(root, 'message-more')).not.toBeNull();
    root = render(message(), { viewerId: 1, staff: true });
    expect(query(root, 'message-more')).not.toBeNull();

    // Read-only (pins, search results): nothing to click.
    root = render(message(), { viewerId: 2, readonly: true });
    expect(query(root, 'message-more')).toBeNull();
  });

  it('shows the attachments and the number of replies, and emits their clicks', () => {
    const attachment = { bucket: 'chat-attachments', path: 'c1/a.pdf', name: 'report.pdf', size: 2048, type: 'application/pdf' };
    const root = render(message({ body: null, attachments: [attachment], reply_count: 3 }));
    const downloads: unknown[] = [];
    let replies = 0;
    fixture.componentInstance.download.subscribe((value) => downloads.push(value));
    fixture.componentInstance.reply.subscribe(() => replies++);

    const file = query(root, 'message-attachment');
    expect(file?.textContent).toContain('report.pdf');
    expect(file?.textContent).toContain('2.0 KB');
    file?.click();
    query(root, 'message-replies')?.click();

    expect(downloads).toEqual([attachment]);
    expect(replies).toBe(1);
    expect(query(root, 'message-body')).toBeNull();
  });

  describe('groups of bubbles', () => {
    it('shows the author avatar and the time only on the last bubble of an incoming group', () => {
      const first = render(message(), { viewerId: 1, first: true, last: false });
      expect(query(first, 'message-author')).not.toBeNull();
      expect(query(first, 'message-avatar')).toBeNull();
      expect(first.querySelector('.chat-message__gutter')).not.toBeNull();
      expect(query(first, 'message-meta')).toBeNull();
      expect(first.classList).toContain('chat-message--first');
      expect(first.classList).not.toContain('chat-message--last');

      const last = render(message(), { viewerId: 1, first: false, last: true });
      expect(query(last, 'message-author')).toBeNull();
      expect(query(last, 'message-avatar')?.classList).toContain('chat-avatar--md');
      expect(query(last, 'message-meta')?.querySelector('time')).not.toBeNull();
      expect(last.classList).toContain('chat-message--last');
    });

    it('aligns own bubbles on the right, with the read ticks on the last one and no avatar', () => {
      const mid = render(message(), { viewerId: 2, first: true, last: false });
      expect(mid.classList).toContain('chat-message--mine');
      expect(query(mid, 'message-avatar')).toBeNull();
      expect(mid.querySelector('.chat-message__gutter')).toBeNull();
      expect(query(mid, 'message-author')).toBeNull();
      expect(query(mid, 'message-read')).toBeNull();

      const last = render(message(), { viewerId: 2, first: false, last: true });
      expect(query(last, 'message-read')).not.toBeNull();
      expect(last.classList).toContain('chat-message--last');
    });

    it('does not repeat the author in a direct conversation', () => {
      const root = render(message(), { viewerId: 1, direct: true });
      expect(query(root, 'message-author')).toBeNull();
    });

    it('shows the clock of a pending message even when it is not the last of its group', () => {
      const root = render(message({ local: { state: 'pending', entryId: 'e1' } } as Partial<ChatMessage>), { viewerId: 2, first: true, last: false });
      expect(query(root, 'message-pending-icon')).not.toBeNull();
    });

    it('enlarges a message made of emoji only', () => {
      const big = render(message({ body: '🎉🎉' }));
      expect(big.querySelector('.chat-bubble-wrap--emoji')).not.toBeNull();

      const text = render(message({ body: 'ok 🎉' }));
      expect(text.querySelector('.chat-bubble-wrap--emoji')).toBeNull();
    });

    it('lays the pictures out in a grid and the other files as chips', () => {
      const pic = (name: string) => ({ bucket: 'chat-attachments', path: 'c1/' + name, name, size: 10, type: 'image/png' });
      const doc = { bucket: 'chat-attachments', path: 'c1/a.pdf', name: 'a.pdf', size: 10, type: 'application/pdf' };
      const root = render(message({ body: null, attachments: [pic('a.png'), pic('b.png'), doc] }));

      expect(root.querySelectorAll('.chat-photos [data-testid="message-media"]').length).toBe(2);
      expect(root.querySelectorAll('[data-testid="message-attachment"]').length).toBe(1);
    });
  });
});
