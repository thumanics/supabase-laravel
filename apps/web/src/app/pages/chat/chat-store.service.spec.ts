import { TestBed, fakeAsync, flushMicrotasks, tick } from '@angular/core/testing';
import { ChatQueueEntry } from '../../core/offline/chat-offline-model';
import { ChatOfflineService } from '../../core/offline/chat-offline.service';
import { OpsError } from '../studio/ops/ops-http';
import { RealtimeClient } from '../../core/realtime-client';
import { ChatApiService } from './chat-api.service';
import { ChatStore, TYPING_THROTTLE_MS, TYPING_TTL_MS } from './chat-store.service';
import { ChatMessage } from './chat.models';
import { FakeRealtimeClient, channel, fakeChatOffline, member, message, messageId } from './chat.testing';

describe('ChatStore', () => {
  let store: ChatStore;
  let api: jasmine.SpyObj<ChatApiService>;
  let realtime: FakeRealtimeClient;
  let offline: ReturnType<typeof fakeChatOffline>;

  const ok = <T>(data: T) => ({ data, error: null });
  /** A change of chat_messages as the outbox broadcasts it (no author). */
  const change = (type: 'INSERT' | 'UPDATE', row: ChatMessage) => {
    const { author: _author, ...record } = row;
    return { type, schema: 'public', table: 'chat_messages', commit_timestamp: '', record, old_record: null };
  };
  const emitMessage = (type: 'INSERT' | 'UPDATE', row: ChatMessage) =>
    realtime.channel('chat-changes').emit('postgres_changes:chat_messages', change(type, row));

  beforeEach(() => {
    api = jasmine.createSpyObj<ChatApiService>('ChatApiService', [
      'channels', 'channel', 'messages', 'members', 'markRead', 'send', 'edit', 'remove', 'react', 'pin', 'pins'
    ]);
    realtime = new FakeRealtimeClient();
    offline = fakeChatOffline();

    api.channels.and.resolveTo(ok([channel({ id: 'c1' }), channel({ id: 'c2', name: 'random' })]));
    api.messages.and.resolveTo(ok({ items: [message({ id: messageId(1) })], hasMore: false }));
    api.members.and.resolveTo(ok([member({ user_id: 1, first_name: 'Alice', last_name: 'A' }), member()]));
    api.pins.and.resolveTo(ok([]));
    api.markRead.and.resolveTo(ok({ channel_id: 'c1', last_read_message_id: null }));

    TestBed.configureTestingModule({
      providers: [ChatStore, { provide: ChatApiService, useValue: api }, { provide: RealtimeClient, useValue: realtime }, { provide: ChatOfflineService, useValue: offline }]
    });
    store = TestBed.inject(ChatStore);
  });

  afterEach(() => {
    window.dispatchEvent(new Event('online'));
    store.ngOnDestroy();
  });

  it('loads the conversations and subscribes once to the changes and the lobby', async () => {
    await store.start();
    await store.start();

    expect(store.channels().map((item) => item.id)).toEqual(['c1', 'c2']);
    expect(api.channels).toHaveBeenCalledTimes(2);
    expect(realtime.channel('chat-changes').streams.has('postgres_changes:chat_messages')).toBeTrue();
    expect(realtime.channel('chat-changes').streams.has('postgres_changes:chat_members')).toBeTrue();
    expect(realtime.channel('chat-lobby').streams.has('presence:sync')).toBeTrue();
  });

  it('opens a channel: latest messages, members, read marker and typing room', async () => {
    api.channels.and.resolveTo(ok([channel({ id: 'c1', unread_count: 4 })]));
    await store.start();
    await store.open('c1');

    expect(api.messages).toHaveBeenCalledWith('c1', { limit: 50 });
    expect(store.messages().map((item) => item.id)).toEqual([messageId(1)]);
    expect(store.members().length).toBe(2);
    expect(api.markRead).toHaveBeenCalledWith('c1');
    expect(store.active()?.unread_count).toBe(0);
    expect(realtime.channel('chat-c1').streams.has('broadcast:typing')).toBeTrue();
    expect(store.totalUnread()).toBe(0);
  });

  it('appends a broadcast message once, with the name of its author', async () => {
    await store.start();
    await store.open('c1');
    api.markRead.calls.reset();

    const incoming = message({ id: messageId(2), body: 'from the stream', author: null });
    emitMessage('INSERT', incoming);
    emitMessage('INSERT', incoming);

    expect(store.messages().map((item) => item.id)).toEqual([messageId(1), messageId(2)]);
    // The broadcast row carries no author: the name comes from the members.
    expect(store.messages()[1].author?.first_name).toBe('Bob');
    expect(store.active()?.last_message?.body).toBe('from the stream');
    expect(store.active()?.unread_count).toBe(0);
    // Read as it arrives, once.
    expect(api.markRead).toHaveBeenCalledOnceWith('c1');
  });

  it('counts a message of another channel as unread and moves that channel up', async () => {
    await store.start();
    await store.open('c1');

    emitMessage('INSERT', message({ id: messageId(5), channel_id: 'c2', body: 'elsewhere' }));
    emitMessage('INSERT', message({ id: messageId(6), channel_id: 'c2', user_id: 1, body: 'my own, from another tab' }));

    expect(store.channels()[0].id).toBe('c2');
    expect(store.channels()[0].unread_count).toBe(1);
    expect(store.channels()[0].last_message?.body).toBe('my own, from another tab');
    expect(store.messages().length).toBe(1);
    expect(store.totalUnread()).toBe(1);
  });

  it('applies an edit, a deletion and a reaction received as updates', async () => {
    await store.start();
    await store.open('c1');

    emitMessage('UPDATE', message({ id: messageId(1), body: 'edited', edited_at: '2026-11-13T10:05:00+00:00', reactions: { '👍': [2] } }));
    expect(store.messages()[0].body).toBe('edited');
    expect(store.messages()[0].reactions).toEqual({ '👍': [2] });

    emitMessage('UPDATE', message({ id: messageId(1), body: null, deleted_at: '2026-11-13T10:06:00+00:00' }));
    expect(store.messages()[0].deleted_at).not.toBeNull();
    expect(store.active()?.last_message?.deleted).toBeTrue();

    // An update of a message that is not loaded is not added to the list.
    emitMessage('UPDATE', message({ id: messageId(0), body: 'old page' }));
    expect(store.messages().length).toBe(1);
    expect(store.active()?.unread_count).toBe(0);
  });

  it('sends a message and merges the copy the stream delivers afterwards', async () => {
    await store.start();
    await store.open('c1');
    const mine = message({ id: messageId(3), user_id: 1, author: { id: 1, first_name: 'Alice', last_name: 'A' }, body: 'mine' });
    api.send.and.resolveTo(ok(mine));

    expect(await store.send({ body: 'mine' })).toBeNull();
    emitMessage('INSERT', mine);

    // The client id is chosen here, so that a send repeated after a lost answer is the same message.
    expect(api.send).toHaveBeenCalledWith('c1', { body: 'mine', client_id: jasmine.stringMatching(/^[0-9a-f-]{36}$/) });
    expect(store.messages().map((item) => item.id)).toEqual([messageId(1), messageId(3)]);
  });

  it('loads older pages before the oldest message', async () => {
    api.messages.and.resolveTo(ok({ items: [message({ id: messageId(10) })], hasMore: true }));
    await store.start();
    await store.open('c1');

    api.messages.and.resolveTo(ok({ items: [message({ id: messageId(8) }), message({ id: messageId(9) })], hasMore: false }));
    await store.loadOlder();

    expect(api.messages).toHaveBeenCalledWith('c1', { before: messageId(10), limit: 50 });
    expect(store.messages().map((item) => item.id)).toEqual([messageId(8), messageId(9), messageId(10)]);
    expect(store.hasMore()).toBeFalse();
  });

  it('keeps a thread up to date with its replies and its reply count', async () => {
    await store.start();
    await store.open('c1');
    const root = store.messages()[0];
    api.messages.and.resolveTo(ok({ items: [message({ id: messageId(2), parent_id: root.id, body: 'first reply' })], hasMore: false }));

    await store.openThread(root);
    expect(store.panel()).toBe('thread');
    expect(api.messages).toHaveBeenCalledWith('c1', { thread: root.id, limit: 100 });

    emitMessage('INSERT', message({ id: messageId(3), parent_id: root.id, body: 'second reply' }));
    emitMessage('UPDATE', { ...root, reply_count: 2 });

    expect(store.replies().map((item) => item.body)).toEqual(['first reply', 'second reply']);
    expect(store.threadRoot()?.reply_count).toBe(2);
    // A reply is not a top-level message.
    expect(store.messages().length).toBe(1);

    store.closePanel();
    expect(store.threadRoot()).toBeNull();
    expect(store.panel()).toBeNull();
  });

  it('shows who is typing until the signal expires or the message arrives', fakeAsync(() => {
    void store.start();
    flushMicrotasks();
    void store.open('c1');
    flushMicrotasks();
    const room = realtime.channel('chat-c1');

    room.emit('broadcast:typing', { event: 'typing', payload: {}, from: 2 });
    room.emit('broadcast:typing', { event: 'typing', payload: {}, from: 1 });
    expect(store.typingNames()).toEqual(['Bob Martin']);

    tick(TYPING_TTL_MS + 1000);
    expect(store.typingNames()).toEqual([]);

    room.emit('broadcast:typing', { event: 'typing', payload: {}, from: 2 });
    emitMessage('INSERT', message({ id: messageId(2), user_id: 2 }));
    expect(store.typingNames()).toEqual([]);

    store.ngOnDestroy();
  }));

  it('sends its own typing signal at most once per throttle window', async () => {
    await store.start();
    await store.open('c1');
    const room = realtime.channel('chat-c1');

    store.notifyTyping(10_000);
    store.notifyTyping(10_000 + TYPING_THROTTLE_MS - 1);
    store.notifyTyping(10_000 + TYPING_THROTTLE_MS);

    expect(room.sent).toEqual([
      { type: 'broadcast', event: 'typing', payload: {} },
      { type: 'broadcast', event: 'typing', payload: {} }
    ]);
  });

  it('tracks who is online from the lobby', async () => {
    await store.start();

    realtime.channel('chat-lobby').emit('presence:sync', { '2': [{ id: 2 }], '9': [{ id: 9 }] });

    expect([...store.online()]).toEqual([2, 9]);
  });

  it('reloads the conversations when a membership changes for this account', fakeAsync(() => {
    void store.start();
    flushMicrotasks();
    void store.open('c1');
    flushMicrotasks();
    api.channels.calls.reset();
    api.members.calls.reset();
    const members = realtime.channel('chat-changes');

    // Somebody else joined the open channel: one more member, list refreshed.
    members.emit('postgres_changes:chat_members', { type: 'INSERT', record: { id: 9, channel_id: 'c1', user_id: 5, role: 'member' } });
    expect(store.active()?.member_count).toBe(3);
    expect(api.members).toHaveBeenCalledTimes(1);
    expect(api.channels).not.toHaveBeenCalled();

    // This account was removed from the open channel (a DELETE only carries the id).
    api.channels.and.resolveTo(ok([channel({ id: 'c2' })]));
    members.emit('postgres_changes:chat_members', { type: 'DELETE', record: null, old_record: { id: 3 } });
    tick(300);
    flushMicrotasks();

    expect(api.channels).toHaveBeenCalledTimes(1);
    expect(store.channels().map((item) => item.id)).toEqual(['c2']);
    expect(store.activeId()).toBeNull();

    store.ngOnDestroy();
  }));

  it('opens a public channel that is not joined without loading its messages', async () => {
    api.channel.and.resolveTo(ok(channel({ id: 'c9', is_member: false, role: null })));
    await store.start();
    api.messages.calls.reset();

    await store.open('c9');

    expect(api.channel).toHaveBeenCalledWith('c9');
    expect(store.active()?.is_member).toBeFalse();
    expect(api.messages).not.toHaveBeenCalled();
  });

  describe('offline', () => {
    const networkDown = () => ({ data: null, error: new OpsError('down', 0, 'network_error') });
    const refusal = () => ({ data: null, error: new OpsError('Too long', 422, 'validation_failed') });
    const pendingEntry = (id: string, body: string): ChatQueueEntry => ({
      id,
      userId: '1',
      kind: 'send',
      channelId: 'c1',
      channelName: 'general',
      messageId: id,
      draft: { body, parent_id: null, reply_to_id: null, reply_to: null, attachments: [], mentions: [], author: null, userId: 1 },
      state: 'pending',
      attempts: 0,
      createdAt: Date.parse('2026-11-19T10:00:00Z'),
      lastError: null
    });

    it('shows the copy kept on the device when the server cannot be reached, and says older messages need the network', async () => {
      api.channels.and.resolveTo(networkDown());
      api.messages.and.resolveTo(networkDown());
      api.pins.and.resolveTo(networkDown());
      offline.localChannels = () => Promise.resolve([channel({ id: 'c1', name: 'kept' })]);
      offline.localMessages = () => Promise.resolve([message({ id: messageId(1), body: 'kept one' }), message({ id: messageId(2), body: 'kept two' })]);

      await store.start();
      await store.open('c1');

      expect(store.error()).toBeNull();
      expect(store.channels().map((item) => item.name)).toEqual(['kept']);
      expect(store.messages().map((item) => item.body)).toEqual(['kept one', 'kept two']);
      expect(store.olderNeedsNetwork()).toBeTrue();
    });

    it('does not hide a real error when nothing is kept', async () => {
      api.channels.and.resolveTo(networkDown());

      await store.start();

      expect(store.error()).not.toBeNull();
    });

    it('queues a message written offline under the id it will keep, and shows it as pending', async () => {
      await store.start();
      await store.open('c1');
      window.dispatchEvent(new Event('offline'));
      const queued: ChatQueueEntry[] = [];
      spyOn(offline, 'queueSend').and.callFake((args: { id: string; draft: { body: string | null } }) => {
        queued.push(pendingEntry(args.id, args.draft.body ?? ''));
        offline.entries.set([...queued]);
        return Promise.resolve({ id: args.id });
      });

      expect(await store.send({ body: 'written offline' })).toBeNull();

      expect(api.send).not.toHaveBeenCalled();
      const shown = store.messages().find((item) => item.body === 'written offline');
      expect(shown?.local?.state).toBe('pending');
      expect(shown?.id).toBe(queued[0].id);
    });

    it('queues it under the SAME client id when the network failed while it was going', async () => {
      await store.start();
      await store.open('c1');
      api.send.and.resolveTo(networkDown());
      const queueSend = spyOn(offline, 'queueSend').and.resolveTo({ id: 'queued' });

      expect(await store.send({ body: 'lost' })).toBeNull();

      const sent = api.send.calls.mostRecent().args[1].client_id;
      expect((queueSend.calls.mostRecent().args[0] as { id: string }).id).toBe(sent as string);
    });

    it('hands back an answer of the server that refuses the message, and queues nothing', async () => {
      await store.start();
      await store.open('c1');
      api.send.and.resolveTo(refusal());
      const queueSend = spyOn(offline, 'queueSend');

      const error = await store.send({ body: 'x' });

      expect(error?.status).toBe(422);
      expect(queueSend).not.toHaveBeenCalled();
    });

    it('edits and deletes a message that was never sent in the queue, not on the server', async () => {
      await store.start();
      await store.open('c1');
      offline.entries.set([pendingEntry(messageId(40), 'draft')]);
      const pending = store.messages().find((item) => item.id === messageId(40))!;
      const queueEdit = spyOn(offline, 'queueEdit').and.resolveTo('merged' as never);
      const queueDelete = spyOn(offline, 'queueDelete').and.resolveTo('dropped' as never);

      await store.edit(pending, 'better');
      await store.remove(pending);

      expect(api.edit).not.toHaveBeenCalled();
      expect(api.remove).not.toHaveBeenCalled();
      expect(queueEdit).toHaveBeenCalledWith(jasmine.objectContaining({ messageId: messageId(40), body: 'better' }) as never);
      expect(queueDelete).toHaveBeenCalledWith(jasmine.objectContaining({ messageId: messageId(40) }) as never);
    });

    it('queues the edit of a sent message when the network is down', async () => {
      await store.start();
      await store.open('c1');
      window.dispatchEvent(new Event('offline'));
      const queueEdit = spyOn(offline, 'queueEdit').and.resolveTo('queued');

      expect(await store.edit(store.messages()[0], 'changed')).toBeNull();

      expect(api.edit).not.toHaveBeenCalled();
      expect(queueEdit).toHaveBeenCalledWith(jasmine.objectContaining({ body: 'changed' }) as never);
    });

    it('queues the read marker instead of sending it, and zeroes the counter', async () => {
      api.channels.and.resolveTo(ok([channel({ id: 'c1', unread_count: 3 })]));
      await store.start();
      window.dispatchEvent(new Event('offline'));
      const queueRead = spyOn(offline, 'queueRead').and.resolveTo();
      api.markRead.calls.reset();
      api.messages.and.resolveTo({ data: null, error: new OpsError('down', 0, 'network_error') });
      offline.localMessages = () => Promise.resolve([message({ id: messageId(1) })]);

      await store.open('c1');

      expect(api.markRead).not.toHaveBeenCalled();
      expect(queueRead).toHaveBeenCalledWith({ channelId: 'c1', channelName: 'general', messageId: messageId(1) });
      expect(store.active()?.unread_count).toBe(0);
    });

    it('says what a reaction needs instead of failing with a network error', async () => {
      await store.start();
      await store.open('c1');
      window.dispatchEvent(new Event('offline'));

      const error = await store.react(store.messages()[0], 'x');

      expect(error?.code).toBe('offline');
      expect(api.react).not.toHaveBeenCalled();
    });

    it('takes in what a catch-up put in the copy: the new message, the edit, and a channel left is closed', async () => {
      await store.start();
      await store.open('c1');
      offline.localChannels = () => Promise.resolve([channel({ id: 'c1' })]);
      offline.localMessages = () => Promise.resolve([message({ id: messageId(1), body: 'edited elsewhere' }), message({ id: messageId(2), body: 'arrived while away' })]);

      offline.version.set(1);
      TestBed.tick();
      await new Promise((resolve) => setTimeout(resolve));

      expect(store.messages().map((item) => item.body)).toEqual(['edited elsewhere', 'arrived while away']);

      // The account was removed from c1 meanwhile: the sweep left only c2.
      offline.localChannels = () => Promise.resolve([channel({ id: 'c2' })]);
      offline.version.set(2);
      TestBed.tick();
      await new Promise((resolve) => setTimeout(resolve));

      expect(store.channels().map((item) => item.id)).toEqual(['c2']);
      expect(store.activeId()).toBeNull();
    });

    it('merges a message the realtime stream also brings, without a duplicate of the one that was waiting', async () => {
      await store.start();
      await store.open('c1');
      offline.entries.set([pendingEntry(messageId(40), 'waiting')]);
      expect(store.messages().length).toBe(2);

      // The server accepted it: it arrives by realtime and from the answer, the queue empties.
      emitMessage('INSERT', message({ id: messageId(40), user_id: 1, body: 'waiting' }));
      offline.entries.set([]);

      expect(store.messages().filter((item) => item.id === messageId(40)).length).toBe(1);
      expect(store.messages().find((item) => item.id === messageId(40))?.local).toBeUndefined();
    });

    it('shows the echo of an own pending message once: the realtime copy has another id but the same client id', async () => {
      await store.start();
      await store.open('c1');
      offline.entries.set([pendingEntry(messageId(40), 'waiting')]);
      expect(store.messages().map((item) => item.id)).toEqual([messageId(1), messageId(40)]);

      emitMessage('INSERT', message({ id: messageId(77), client_id: messageId(40), user_id: 1, body: 'waiting' }));

      expect(store.messages().map((item) => item.id)).toEqual([messageId(1), messageId(77)]);
      expect(store.messages()[1].local).toBeUndefined();

      // The queue empties afterwards (the entry settles): still one message, in the same place.
      offline.entries.set([]);
      expect(store.messages().map((item) => item.id)).toEqual([messageId(1), messageId(77)]);
    });

    it('swaps the pending message for the server one when the queue applies it, keeping it last', async () => {
      await store.start();
      await store.open('c1');
      offline.entries.set([pendingEntry(messageId(40), 'waiting')]);

      offline.applied.next(message({ id: messageId(80), client_id: messageId(40), user_id: 1, body: 'waiting' }));
      offline.entries.set([]);

      expect(store.messages().map((item) => item.id)).toEqual([messageId(1), messageId(80)]);
      expect(store.messages()[1].client_id).toBe(messageId(40));
    });

    it('does not keep two copies of a message known under its client id and then under its own id', async () => {
      api.messages.and.resolveTo(ok({ items: [message({ id: messageId(40), client_id: messageId(40), user_id: 1 })], hasMore: false }));
      await store.start();
      await store.open('c1');

      emitMessage('UPDATE', message({ id: messageId(90), client_id: messageId(40), user_id: 1, body: 'server copy' }));

      expect(store.messages().map((item) => item.id)).toEqual([messageId(90)]);
    });

    it('never replaces a message with another member\'s one that carries its id as client id', async () => {
      api.messages.and.resolveTo(ok({ items: [message({ id: messageId(40), user_id: 1, body: 'original' })], hasMore: false }));
      await store.start();
      await store.open('c1');

      emitMessage('INSERT', message({ id: messageId(91), client_id: messageId(40), user_id: 3, body: 'spoof' }));

      expect(store.messages().map((item) => [item.id, item.body])).toEqual([[messageId(40), 'original'], [messageId(91), 'spoof']]);
    });
  });
});
