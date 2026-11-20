import { importProvidersFrom } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { MatDialog } from '@angular/material/dialog';
import { MatIconTestingModule } from '@angular/material/icon/testing';
import { MatSnackBar } from '@angular/material/snack-bar';
import { provideNoopAnimations } from '@angular/platform-browser/animations';
import { ActivatedRoute, Router, convertToParamMap, provideRouter } from '@angular/router';
import { TranslateModule } from '@ngx-translate/core';
import { BehaviorSubject, of } from 'rxjs';
import { RealtimeClient } from '../../../core/realtime-client';
import { OpsError } from '../../studio/ops/ops-http';
import { ChatApiService } from '../chat-api.service';
import { ChatFilesService } from '../chat-files.service';
import { ChatStore } from '../chat-store.service';
import { ChatChannel } from '../chat.models';
import { FakeRealtimeClient, channel, member, message, messageId } from '../chat.testing';
import { ChatConversationComponent } from './chat-conversation.component';

describe('ChatConversationComponent', () => {
  let fixture: ComponentFixture<ChatConversationComponent>;
  let root: HTMLElement;
  let api: jasmine.SpyObj<ChatApiService>;
  let files: jasmine.SpyObj<ChatFilesService>;
  let dialog: jasmine.SpyObj<MatDialog>;
  let snackbar: jasmine.SpyObj<MatSnackBar>;
  let realtime: FakeRealtimeClient;
  let params: BehaviorSubject<ReturnType<typeof convertToParamMap>>;

  const ok = <T>(data: T) => ({ data, error: null });
  const closing = (result: unknown) => ({ afterClosed: () => of(result) }) as never;
  const byTestId = (testId: string): HTMLElement | null => root.querySelector(`[data-testid="${testId}"]`);
  const settle = async (): Promise<void> => {
    await fixture.whenStable();
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();
  };
  const mount = async (channels: ChatChannel[]): Promise<void> => {
    api.channels.and.resolveTo(ok(channels));
    await TestBed.inject(ChatStore).start();
    fixture = TestBed.createComponent(ChatConversationComponent);
    root = fixture.nativeElement as HTMLElement;
    fixture.detectChanges();
    await settle();
  };
  const write = (text: string): void => {
    const input = byTestId('composer-input') as HTMLTextAreaElement;
    input.value = text;
    input.dispatchEvent(new Event('input'));
    fixture.detectChanges();
  };

  beforeEach(async () => {
    api = jasmine.createSpyObj<ChatApiService>('ChatApiService', [
      'channels', 'channel', 'messages', 'members', 'markRead', 'send', 'edit', 'remove', 'react', 'pin', 'pins', 'join', 'leave', 'deleteChannel'
    ]);
    files = jasmine.createSpyObj<ChatFilesService>('ChatFilesService', ['upload', 'download']);
    dialog = jasmine.createSpyObj<MatDialog>('MatDialog', ['open']);
    snackbar = jasmine.createSpyObj<MatSnackBar>('MatSnackBar', ['open']);
    realtime = new FakeRealtimeClient();
    params = new BehaviorSubject(convertToParamMap({ channelId: 'c1' }));

    api.messages.and.resolveTo(
      ok({
        items: [
          message({ id: messageId(1), body: 'hello <b>there</b>' }),
          message({ id: messageId(2), user_id: 1, author: { id: 1, first_name: 'Alice', last_name: 'A' }, body: 'hi Bob' })
        ],
        hasMore: false
      })
    );
    api.members.and.resolveTo(ok([member({ user_id: 1, first_name: 'Alice', last_name: 'A', role: 'owner' }), member()]));
    api.pins.and.resolveTo(ok([]));
    api.markRead.and.resolveTo(ok({ channel_id: 'c1', last_read_message_id: null }));
    files.upload.and.resolveTo({ attachments: [], error: null });

    await TestBed.configureTestingModule({
      imports: [ChatConversationComponent, MatIconTestingModule],
      providers: [
        importProvidersFrom(TranslateModule.forRoot()),
        provideNoopAnimations(),
        provideRouter([]),
        ChatStore,
        { provide: ActivatedRoute, useValue: { paramMap: params.asObservable() } },
        { provide: ChatApiService, useValue: api },
        { provide: ChatFilesService, useValue: files },
        { provide: RealtimeClient, useValue: realtime },
        { provide: MatSnackBar, useValue: snackbar }
      ]
    })
      .overrideProvider(MatDialog, { useValue: dialog })
      .compileComponents();

    spyOn(TestBed.inject(Router), 'navigate').and.resolveTo(true);
  });

  afterEach(() => TestBed.inject(ChatStore).ngOnDestroy());

  it('shows the header and the messages of the channel of the route', async () => {
    await mount([channel({ id: 'c1', name: 'general', topic: 'Daily talk', member_count: 2 })]);

    expect(byTestId('conversation-title')?.textContent?.trim()).toBe('general');
    expect(byTestId('conversation-subtitle')?.textContent).toContain('Daily talk');
    const bodies = Array.from(root.querySelectorAll('[data-testid="message-body"]'));
    expect(bodies.map((body) => body.textContent)).toEqual(['hello <b>there</b>', 'hi Bob']);
    expect(root.querySelector('[data-testid="message-body"] b')).toBeNull();
    expect(root.querySelectorAll('.chat-message--mine').length).toBe(1);
    expect(api.markRead).toHaveBeenCalledWith('c1');
  });

  it('groups the bubbles of one author: avatar on the last of an incoming group, first and last classes, day separators', async () => {
    api.messages.and.resolveTo(
      ok({
        items: [
          message({ id: messageId(1), body: 'one', created_at: '2026-11-13T10:00:00+00:00' }),
          message({ id: messageId(2), body: 'two', created_at: '2026-11-13T10:01:00+00:00' }),
          message({ id: messageId(3), user_id: 1, author: { id: 1, first_name: 'Alice', last_name: 'A' }, body: 'mine', created_at: '2026-11-13T10:02:00+00:00' }),
          message({ id: messageId(4), body: 'late', created_at: '2026-11-14T09:00:00+00:00' })
        ],
        hasMore: false
      })
    );
    await mount([channel({ id: 'c1' })]);
    const bubbles = Array.from(root.querySelectorAll<HTMLElement>('vex-chat-message'));

    expect(bubbles.map((bubble) => [bubble.classList.contains('chat-message--first'), bubble.classList.contains('chat-message--last')])).toEqual([
      [true, false],
      [false, true],
      [true, true],
      [true, true]
    ]);
    expect(bubbles.map((bubble) => bubble.querySelector('[data-testid="message-avatar"]') !== null)).toEqual([false, true, false, true]);
    expect(bubbles[2].classList).toContain('chat-message--mine');
    expect(root.querySelectorAll('[data-testid="day-separator"]').length).toBe(2);
  });

  it('opens the list of conversations from the header', async () => {
    await mount([channel({ id: 'c1' })]);
    const store = TestBed.inject(ChatStore);
    store.drawerOpen.set(false);

    byTestId('open-drawer')?.click();

    expect(store.drawerOpen()).toBeTrue();
  });

  it('sends what is typed and empties the box', async () => {
    await mount([channel({ id: 'c1' })]);
    api.send.and.resolveTo(ok(message({ id: messageId(3), user_id: 1, body: 'new one' })));

    write('new one');
    byTestId('composer-send')?.click();
    await settle();

    expect(files.upload).toHaveBeenCalledWith('c1', []);
    expect(api.send).toHaveBeenCalledWith('c1', { body: 'new one', attachments: [], mentions: [], client_id: jasmine.any(String) as unknown as string });
    expect((byTestId('composer-input') as HTMLTextAreaElement).value).toBe('');
    expect(root.querySelectorAll('vex-chat-message').length).toBe(3);
  });

  it('uploads the files first and keeps the text when the message is refused', async () => {
    await mount([channel({ id: 'c1' })]);
    files.upload.and.resolveTo({ attachments: [{ bucket: 'chat-attachments', path: 'c1/x-a.txt', name: 'a.txt' }], error: null });
    api.send.and.resolveTo({ data: null, error: new OpsError('Too Many Attempts.', 429, 'http_error') });

    write('with a file');
    byTestId('composer-send')?.click();
    await settle();

    expect(api.send).toHaveBeenCalledWith('c1', {
      body: 'with a file',
      attachments: [{ bucket: 'chat-attachments', path: 'c1/x-a.txt', name: 'a.txt' }],
      mentions: [],
      client_id: jasmine.any(String) as unknown as string
    });
    expect(snackbar.open).toHaveBeenCalled();
    expect((byTestId('composer-input') as HTMLTextAreaElement).value).toBe('with a file');
  });

  it('shows a message that arrives while the conversation is open, and who is typing', async () => {
    await mount([channel({ id: 'c1' })]);
    const { author: _author, ...record } = message({ id: messageId(9), body: 'live!' });

    realtime.channel('chat-c1').emit('broadcast:typing', { event: 'typing', payload: {}, from: 2 });
    fixture.detectChanges();
    expect(byTestId('typing')?.textContent).toContain('chat.typing.one');

    realtime.channel('chat-changes').emit('postgres_changes:chat_messages', { type: 'INSERT', table: 'chat_messages', record });
    fixture.detectChanges();

    expect(root.querySelectorAll('vex-chat-message').length).toBe(3);
    expect(root.textContent).toContain('live!');
    expect(byTestId('typing')).toBeNull();
  });

  it('shows the presence of the other account of a direct conversation', async () => {
    await mount([channel({ id: 'c1', type: 'direct', name: null, peer: { id: 2, first_name: 'Bob', last_name: 'Martin' } })]);

    expect(byTestId('conversation-title')?.textContent?.trim()).toBe('Bob Martin');
    expect(byTestId('conversation-subtitle')?.textContent).toContain('chat.presence.offline');
    expect(byTestId('channel-menu')).toBeNull();

    realtime.channel('chat-lobby').emit('presence:sync', { '2': [{ id: 2 }] });
    fixture.detectChanges();
    expect(byTestId('conversation-subtitle')?.textContent).toContain('chat.presence.online');
  });

  it('asks to join a public channel the account is not a member of', async () => {
    api.channel.and.resolveTo(ok(channel({ id: 'c1', is_member: false, role: null })));
    api.join.and.resolveTo(ok(member({ user_id: 1 })));
    await mount([]);

    expect(byTestId('join-prompt')).not.toBeNull();
    expect(byTestId('composer-input')).toBeNull();
    expect(api.messages).not.toHaveBeenCalled();

    api.channels.and.resolveTo(ok([channel({ id: 'c1' })]));
    byTestId('join-channel')?.click();
    await settle();

    expect(api.join).toHaveBeenCalledWith('c1');
    expect(byTestId('join-prompt')).toBeNull();
    expect(byTestId('composer-input')).not.toBeNull();
  });

  it('deletes a message only after confirmation', async () => {
    await mount([channel({ id: 'c1', role: 'owner' })]);
    const target = TestBed.inject(ChatStore).messages()[0];
    const remove = (fixture.componentInstance as unknown as { remove(value: unknown): Promise<void> }).remove.bind(fixture.componentInstance);

    dialog.open.and.returnValue(closing(false));
    await remove(target);
    expect(api.remove).not.toHaveBeenCalled();

    dialog.open.and.returnValue(closing(true));
    api.remove.and.resolveTo(ok({ ...target, body: null, deleted_at: '2026-11-13T10:10:00+00:00' }));
    await remove(target);
    fixture.detectChanges();

    expect(api.remove).toHaveBeenCalledWith(target.id);
    expect(byTestId('message-deleted')).not.toBeNull();
  });

  it('opens the channel of the new route and tells when it does not exist', async () => {
    await mount([channel({ id: 'c1' })]);
    api.channel.and.resolveTo({ data: null, error: new OpsError('Channel not found.', 404, 'http_error') });

    params.next(convertToParamMap({ channelId: 'gone' }));
    await settle();

    expect(api.channel).toHaveBeenCalledWith('gone');
    expect(byTestId('channel-missing')).not.toBeNull();
    expect(byTestId('messages')).toBeNull();
  });
});
