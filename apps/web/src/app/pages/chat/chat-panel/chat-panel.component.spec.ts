import { importProvidersFrom } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { MatDialog } from '@angular/material/dialog';
import { MatIconTestingModule } from '@angular/material/icon/testing';
import { MatSnackBar } from '@angular/material/snack-bar';
import { provideNoopAnimations } from '@angular/platform-browser/animations';
import { TranslateModule } from '@ngx-translate/core';
import { of } from 'rxjs';
import { RealtimeClient } from '../../../core/realtime-client';
import { ChatApiService } from '../chat-api.service';
import { ChatFilesService } from '../chat-files.service';
import { ChatStore } from '../chat-store.service';
import { FakeRealtimeClient, channel, member, message, messageId } from '../chat.testing';
import { ChatPanelComponent } from './chat-panel.component';

describe('ChatPanelComponent', () => {
  let fixture: ComponentFixture<ChatPanelComponent>;
  let root: HTMLElement;
  let store: ChatStore;
  let api: jasmine.SpyObj<ChatApiService>;
  let dialog: jasmine.SpyObj<MatDialog>;
  let realtime: FakeRealtimeClient;

  const ok = <T>(data: T) => ({ data, error: null });
  const byTestId = (testId: string): HTMLElement | null => root.querySelector(`[data-testid="${testId}"]`);
  const settle = async (): Promise<void> => {
    fixture.detectChanges();
    // Clicks start chains of promises: let them run to their end.
    await new Promise((resolve) => setTimeout(resolve));
    await fixture.whenStable();
    fixture.detectChanges();
  };
  const mount = async (role: 'owner' | 'member'): Promise<void> => {
    api.channels.and.resolveTo(ok([channel({ id: 'c1', role })]));
    store = TestBed.inject(ChatStore);
    await store.start();
    await store.open('c1');
    fixture = TestBed.createComponent(ChatPanelComponent);
    root = fixture.nativeElement as HTMLElement;
    await settle();
  };

  beforeEach(async () => {
    api = jasmine.createSpyObj<ChatApiService>('ChatApiService', [
      'channels', 'messages', 'members', 'markRead', 'send', 'pins', 'search', 'addMembers', 'setRole', 'removeMember'
    ]);
    dialog = jasmine.createSpyObj<MatDialog>('MatDialog', ['open']);
    realtime = new FakeRealtimeClient();

    api.messages.and.resolveTo(ok({ items: [message({ id: messageId(1), body: 'root', reply_count: 1 })], hasMore: false }));
    api.members.and.resolveTo(ok([member({ user_id: 1, first_name: 'Alice', last_name: 'A', role: 'owner' }), member()]));
    api.pins.and.resolveTo(ok([]));
    api.markRead.and.resolveTo(ok({ channel_id: 'c1', last_read_message_id: null }));

    await TestBed.configureTestingModule({
      imports: [ChatPanelComponent, MatIconTestingModule],
      providers: [
        importProvidersFrom(TranslateModule.forRoot()),
        provideNoopAnimations(),
        ChatStore,
        { provide: ChatApiService, useValue: api },
        { provide: ChatFilesService, useValue: { upload: () => Promise.resolve({ attachments: [], error: null }) } },
        { provide: RealtimeClient, useValue: realtime },
        { provide: MatSnackBar, useValue: jasmine.createSpyObj<MatSnackBar>('MatSnackBar', ['open']) }
      ]
    })
      .overrideProvider(MatDialog, { useValue: dialog })
      .compileComponents();
  });

  afterEach(() => store.ngOnDestroy());

  it('shows a thread and sends a reply to its first message', async () => {
    await mount('member');
    const rootMessage = store.messages()[0];
    api.messages.and.resolveTo(ok({ items: [message({ id: messageId(2), parent_id: rootMessage.id, body: 'a reply' })], hasMore: false }));
    api.send.and.resolveTo(ok(message({ id: messageId(3), parent_id: rootMessage.id, user_id: 1, body: 'mine' })));

    await store.openThread(rootMessage);
    await settle();

    expect(byTestId('panel-title')?.textContent?.trim()).toBe('chat.thread.title');
    expect(Array.from(root.querySelectorAll('[data-testid="message-body"]')).map((body) => body.textContent)).toEqual(['root', 'a reply']);

    const input = byTestId('composer-input') as HTMLTextAreaElement;
    input.value = 'mine';
    input.dispatchEvent(new Event('input'));
    fixture.detectChanges();
    byTestId('composer-send')?.click();
    await settle();

    expect(api.send).toHaveBeenCalledWith('c1', { body: 'mine', attachments: [], mentions: [], parent_id: rootMessage.id, client_id: jasmine.any(String) as unknown as string });
    expect(root.querySelectorAll('vex-chat-message').length).toBe(3);

    byTestId('panel-close')?.click();
    expect(store.panel()).toBeNull();
  });

  it('lists the pinned messages of the channel', async () => {
    api.pins.and.resolveTo(ok([message({ id: messageId(1), body: 'keep this', pinned_at: '2026-11-13T10:00:00+00:00' })]));
    await mount('member');

    store.togglePanel('pins');
    await settle();

    expect(api.pins).toHaveBeenCalledWith('c1');
    expect(byTestId('pins')?.textContent).toContain('keep this');
    expect(byTestId('pins')?.querySelector('[data-testid="message-more"]')).toBeNull();
  });

  it('searches the messages of the open channel', async () => {
    api.search.and.resolveTo(ok([message({ body: 'the budget is ready' })]));
    await mount('member');
    store.togglePanel('search');
    await settle();

    const input = byTestId('search-input') as HTMLInputElement;
    input.value = ' b ';
    input.dispatchEvent(new Event('input'));
    byTestId('search-submit')?.click();
    expect(api.search).not.toHaveBeenCalled();

    input.value = ' budget ';
    input.dispatchEvent(new Event('input'));
    byTestId('search-submit')?.click();
    await settle();

    expect(api.search).toHaveBeenCalledWith('budget', 'c1');
    expect(byTestId('search-results')?.textContent).toContain('the budget is ready');
  });

  it('lets an owner invite, change a role and remove a member', async () => {
    await mount('owner');
    store.togglePanel('members');
    await settle();

    expect(byTestId('members')?.querySelectorAll('li').length).toBe(2);
    // The owner does not manage itself: one role menu, one remove button.
    expect(root.querySelectorAll('[data-testid="member-role"]').length).toBe(1);
    expect(root.querySelectorAll('[data-testid="member-remove"]').length).toBe(1);

    dialog.open.and.returnValue({ afterClosed: () => of([{ id: 5, first_name: 'Eve', last_name: 'S' }]) } as never);
    api.addMembers.and.resolveTo(ok([]));
    byTestId('invite')?.click();
    await settle();
    expect(dialog.open.calls.mostRecent().args[1]?.data).toEqual(jasmine.objectContaining({ multiple: true, exclude: [1, 2] }));
    expect(api.addMembers).toHaveBeenCalledWith('c1', [5]);

    api.removeMember.and.resolveTo(ok(null));
    byTestId('member-remove')?.click();
    await settle();
    expect(api.removeMember).toHaveBeenCalledWith('c1', 2);
  });

  it('shows a plain member the roles without any control', async () => {
    await mount('member');
    store.togglePanel('members');
    await settle();

    expect(byTestId('invite')).toBeNull();
    expect(byTestId('member-role')).toBeNull();
    expect(byTestId('member-remove')).toBeNull();
    expect(byTestId('members')?.textContent).toContain('chat.roles.owner');

    realtime.channel('chat-lobby').emit('presence:sync', { '2': [{ id: 2 }] });
    fixture.detectChanges();
    expect(byTestId('members')?.querySelectorAll('.chat-dot--on').length).toBe(1);
  });
});
