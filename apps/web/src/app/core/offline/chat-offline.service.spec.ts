import { provideHttpClient, withXhr } from '@angular/common/http';
import { provideHttpClientTesting } from '@angular/common/http/testing';
import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { TranslateService } from '@ngx-translate/core';
import { ChatApiService } from '../../pages/chat/chat-api.service';
import { ChatMessage } from '../../pages/chat/chat.models';
import { channel, message, messageId } from '../../pages/chat/chat.testing';
import { OpsError } from '../../pages/studio/ops/ops-http';
import { AuthClient } from '../auth-client';
import {
  CHAT_OFFLINE_CONFIG,
  CHAT_OFFLINE_DEFAULTS,
  ChatDraft,
  ChatOfflineConfig,
  ChatQueueEntry,
  newMessageId,
  overlayMessages
} from './chat-offline-model';
import { ChatOfflineService } from './chat-offline.service';
import { OfflineCache } from './offline-cache.service';
import { OFFLINE_DB_NAME, OfflineStore } from './offline-store';
import { QueuedUpload } from './upload-model';

const ok = <T>(data: T) => Promise.resolve({ data, error: null });
const refused = (status: number, message = 'refused') => Promise.resolve({ data: null, error: new OpsError(message, status, 'http_error') });

const draft = (body: string | null, extra: Partial<ChatDraft> = {}): ChatDraft => ({
  body,
  parent_id: null,
  reply_to_id: null,
  reply_to: null,
  attachments: [],
  mentions: [],
  author: { id: 1, first_name: 'Alice', last_name: 'A' },
  userId: 1,
  ...extra
});

/** The chat on a device that goes offline: the queue, the order, the refusals, the files, the catch-up, the clearing. */
describe('ChatOfflineService', () => {
  let store: OfflineStore;
  let cache: OfflineCache;
  let service: ChatOfflineService;
  let api: jasmine.SpyObj<ChatApiService>;

  const setup = (config: ChatOfflineConfig = CHAT_OFFLINE_DEFAULTS) => {
    api = jasmine.createSpyObj<ChatApiService>('ChatApiService', ['channels', 'messages', 'send', 'edit', 'remove', 'markRead']);
    api.channels.and.returnValue(ok([channel({ id: 'c1' })]));
    api.messages.and.returnValue(ok({ items: [], hasMore: false, cursor: null }));
    api.send.and.callFake((channelId: string, input) => ok(message({ id: serverOf(input.client_id), client_id: input.client_id ?? null, channel_id: channelId, body: input.body ?? null, created_at: new Date().toISOString() })));
    api.edit.and.callFake((id: string, body: string) => ok(message({ id, body, edited_at: '2026-11-19T10:00:00Z' })));
    api.remove.and.callFake((id: string) => ok(message({ id, body: null, deleted_at: '2026-11-19T10:00:00Z' })));
    api.markRead.and.callFake((channelId: string, id?: string) => ok({ channel_id: channelId, last_read_message_id: id ?? null }));
    TestBed.configureTestingModule({
      providers: [
        provideHttpClient(withXhr()),
        provideHttpClientTesting(),
        { provide: AuthClient, useValue: { user: signal({ id: '2' }) } },
        { provide: TranslateService, useValue: { instant: (key: string) => key } },
        { provide: ChatApiService, useValue: api },
        { provide: CHAT_OFFLINE_CONFIG, useValue: config },
        { provide: OFFLINE_DB_NAME, useValue: `chat-spec-${Math.random().toString(36).slice(2)}` }
      ]
    });
    store = TestBed.inject(OfflineStore);
    cache = TestBed.inject(OfflineCache);
    service = TestBed.inject(ChatOfflineService);
  };

  const serverOf = (clientId: string | undefined): string => `server-${clientId ?? 'x'}`;
  const flush = () => service.flush(cache.captureOwner()!);
  const queue = (id: string, channelId = 'c1', body: string | null = 'hi', extra: Partial<ChatDraft> = {}) =>
    service.queueSend({ id, channelId, channelName: channelId === 'c1' ? 'general' : 'random', draft: draft(body, extra) });
  const entries = () => store.listChatQueue('2');
  const sentIds = () => api.send.calls.allArgs().map(([, input]) => input.client_id);

  afterEach(async () => {
    await cache.idle();
    window.dispatchEvent(new Event('online'));
    await store.destroy();
  });

  describe('writing without a network', () => {
    beforeEach(async () => {
      setup();
      await cache.bindUser('2');
    });

    it('keeps a message in the queue with the id chosen on the device, and shows it as pending', async () => {
      const id = service.newId();

      await queue(id);

      const [kept] = await entries();
      expect(kept.id).toBe(id);
      expect(kept.state).toBe('pending');
      expect(kept.userId).toBe('2');
      // The id is a UUID v7: the server keeps it and it sorts like the time it was written.
      expect(id).toMatch(/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/);

      const shown = overlayMessages([], service.entries(), 'c1', null);
      expect(shown.map((item) => item.id)).toEqual([id]);
      expect(shown[0].local?.state).toBe('pending');
      expect(shown[0].body).toBe('hi');
    });

    it('never makes two equal ids, nor an id that goes back, even in the same millisecond', () => {
      const ids = Array.from({ length: 50 }, () => newMessageId(1_000_000));

      expect(new Set(ids).size).toBe(50);
      expect([...ids].sort()).toEqual(ids);
    });

    it('does not queue twice the same message (a message sent again after a lost answer)', async () => {
      const id = service.newId();

      await queue(id);
      await queue(id);

      expect((await entries()).length).toBe(1);
    });

    it('sends in the order of writing, each with the id it was written under, and empties the queue', async () => {
      const [a, b, c] = [service.newId(), service.newId(), service.newId()];
      await queue(a, 'c1', 'one');
      await queue(b, 'c2', 'two');
      await queue(c, 'c1', 'three');

      const result = await flush();

      expect(sentIds()).toEqual([a, b, c]);
      expect(api.send.calls.argsFor(0)).toEqual(['c1', jasmine.objectContaining({ client_id: a, body: 'one' })]);
      expect(result).toEqual({ clear: true, handled: 3 });
      expect(await entries()).toEqual([]);
      // What the server answered is kept for reading offline.
      expect((await service.localMessages('c1')).map((item) => item.id).sort()).toEqual([serverOf(a), serverOf(c)].sort());
    });

    it('swaps the pending message for the one the server made: new id, same client id, nothing left in the queue', async () => {
      const a = service.newId();
      await queue(a, 'c1', 'one');
      const seen: ChatMessage[] = [];
      service.applied.subscribe((item) => seen.push(item));

      await flush();

      expect(seen.map((item) => [item.id, item.client_id])).toEqual([[serverOf(a), a]]);
      expect(await entries()).toEqual([]);
      const kept = await service.localMessages('c1');
      expect(kept.map((item) => item.id)).toEqual([serverOf(a)]);
      expect(overlayMessages(kept, service.entries(), 'c1', null).map((item) => item.id)).toEqual([serverOf(a)]);
    });

    it('points what was queued about a pending message at the server id once it is known', async () => {
      const a = service.newId();
      await queue(a, 'c1', 'root');
      const reply = service.newId();
      await queue(reply, 'c1', 'reply', { parent_id: a, reply_to_id: a });
      await store.addChatEntry({
        id: 'edit-1', userId: '2', kind: 'edit', channelId: 'c1', channelName: 'general', messageId: a,
        draft: draft('root, fixed'), state: 'pending', attempts: 0, createdAt: 3, lastError: null
      });
      await store.addChatEntry({
        id: 'delete-1', userId: '2', kind: 'delete', channelId: 'c1', channelName: 'general', messageId: a,
        draft: null, state: 'pending', attempts: 0, createdAt: 4, lastError: null
      });

      await flush();

      expect(api.send.calls.argsFor(1)).toEqual(['c1', jasmine.objectContaining({ client_id: reply, parent_id: serverOf(a), reply_to_id: serverOf(a) })]);
      expect(api.edit).toHaveBeenCalledOnceWith(serverOf(a), 'root, fixed');
      expect(api.remove).toHaveBeenCalledOnceWith(serverOf(a));
    });

    it('queues an edit made on a message still shown under its client id, once the server answered, under the server id', async () => {
      const a = service.newId();
      await queue(a, 'c1', 'one');
      await flush();

      await service.queueEdit({ channelId: 'c1', channelName: 'general', messageId: a, body: 'later', mentions: [] });
      await service.queueDelete({ channelId: 'c1', channelName: 'general', messageId: a });

      const waiting = await entries();
      expect(waiting.map((item) => [item.kind, item.messageId])).toEqual([['delete', serverOf(a)]]);
    });

    it('stops the entries of a channel behind one that must wait, and goes on with the other channels', async () => {
      const [a1, a2, b1] = [service.newId(), service.newId(), service.newId()];
      await queue(a1, 'c1');
      await queue(a2, 'c1');
      await queue(b1, 'c2');
      let busy = true;
      api.send.and.callFake((channelId: string, input) => (busy && input.client_id === a1 ? refused(429) : ok(message({ id: serverOf(input.client_id), client_id: input.client_id ?? null, channel_id: channelId }))));

      const first = await flush();

      expect(sentIds()).toEqual([a1, b1]);
      expect(first.clear).toBeFalse();
      expect((await entries()).map((entry) => entry.id)).toEqual([a1, a2]);

      busy = false;
      api.send.calls.reset();
      await flush();

      // The conversation order is kept: a1 before a2.
      expect(sentIds()).toEqual([a1, a2]);
      expect(await entries()).toEqual([]);
    });

    it('stops everything on a network failure and keeps the entry as it was', async () => {
      const [a, b] = [service.newId(), service.newId()];
      await queue(a, 'c1');
      await queue(b, 'c2');
      api.send.and.returnValue(refused(0, 'offline'));

      const result = await flush();

      expect(sentIds()).toEqual([a]);
      expect(result.clear).toBeFalse();
      const left = await entries();
      expect(left.map((entry) => entry.state)).toEqual(['pending', 'pending']);
    });

    it('sends the SAME id again after a lost answer: the server finds the message, nothing is posted twice', async () => {
      const id = service.newId();
      await queue(id);
      // First try: the request left, the answer was lost.
      api.send.and.returnValue(refused(0, 'offline'));
      await flush();
      // Second try: the server answers the message it already holds.
      api.send.and.callFake((channelId: string, input) => ok(message({ id: serverOf(input.client_id), client_id: input.client_id ?? null, channel_id: channelId })));

      await flush();

      expect(sentIds()).toEqual([id, id]);
      expect(await entries()).toEqual([]);
    });
  });

  describe('refusals', () => {
    beforeEach(async () => {
      setup();
      await cache.bindUser('2');
    });

    it('marks a message "not sent" when the server refuses it (removed from the channel), and never retries it by itself', async () => {
      const id = service.newId();
      await queue(id);
      api.send.and.returnValue(refused(403, 'Join this channel first.'));

      await flush();
      api.send.calls.reset();
      await flush();

      const [entry] = await entries();
      expect(entry.state).toBe('failed');
      expect(entry.lastError?.code).toBe('403');
      expect(api.send).not.toHaveBeenCalled();
      const shown = overlayMessages([], service.entries(), 'c1', null);
      expect(shown[0].local?.state).toBe('failed');
      expect(service.failed().length).toBe(1);
    });

    it('lets the person retry it, then sends it with the same id', async () => {
      const id = service.newId();
      await queue(id);
      api.send.and.returnValue(refused(404, 'Channel not found.'));
      await flush();
      api.send.and.callFake((channelId: string, input) => ok(message({ id: serverOf(input.client_id), client_id: input.client_id ?? null, channel_id: channelId })));

      expect(await service.retry(id)).toBeTrue();
      expect((await entries())[0].state).toBe('pending');
      await flush();

      expect(sentIds()).toEqual([id, id]);
      expect(await entries()).toEqual([]);
    });

    it('lets the person delete it: it is gone, nothing is sent', async () => {
      const id = service.newId();
      await queue(id);
      api.send.and.returnValue(refused(422, 'Too long.'));
      await flush();

      expect(await service.discard(id)).toBeTrue();

      expect(await entries()).toEqual([]);
      expect(overlayMessages([], service.entries(), 'c1', null)).toEqual([]);
    });

    it('leaves a pending entry alone when asked to discard it: only a refused one can be discarded', async () => {
      const id = service.newId();
      await queue(id);

      expect(await service.discard(id)).toBeTrue();
      // The entry is still there: only a refused one can be discarded.
      expect((await entries()).length).toBe(1);
    });

    it('gives up after the rate limit answered "busy" too many times', async () => {
      const id = service.newId();
      await queue(id);
      api.send.and.returnValue(refused(429, 'Too many attempts.'));

      for (let attempt = 0; attempt < CHAT_OFFLINE_DEFAULTS.maxAttempts; attempt++) {
        await flush();
      }

      const [entry] = await entries();
      expect(entry.state).toBe('failed');
      expect(entry.lastError?.code).toBe('429');
    });

    it('refuses the id of somebody else (409) as a failure that is never retried', async () => {
      const id = service.newId();
      await queue(id);
      api.send.and.returnValue(refused(409, 'This message identifier is already used.'));

      await flush();

      expect((await entries())[0].state).toBe('failed');
    });
  });

  describe('edits, deletions and read markers', () => {
    beforeEach(async () => {
      setup();
      await cache.bindUser('2');
    });

    it('puts the new text of a message that was never sent into that message', async () => {
      const id = service.newId();
      await queue(id, 'c1', 'first');

      expect(await service.queueEdit({ channelId: 'c1', channelName: 'general', messageId: id, body: 'second', mentions: [] })).toBe('merged');
      await flush();

      expect(api.edit).not.toHaveBeenCalled();
      expect(api.send).toHaveBeenCalledOnceWith('c1', jasmine.objectContaining({ client_id: id, body: 'second' }));
    });

    it('drops a message that was never sent when it is deleted', async () => {
      const id = service.newId();
      await queue(id);

      expect(await service.queueDelete({ channelId: 'c1', channelName: 'general', messageId: id })).toBe('dropped');
      await flush();

      expect(await entries()).toEqual([]);
      expect(api.send).not.toHaveBeenCalled();
      expect(api.remove).not.toHaveBeenCalled();
    });

    it('queues the edit of a message the server holds, once (the last text wins), and shows it', async () => {
      const held = message({ id: messageId(1), body: 'old' });
      await service.queueEdit({ channelId: 'c1', channelName: 'general', messageId: held.id, body: 'one', mentions: [] });
      await service.queueEdit({ channelId: 'c1', channelName: 'general', messageId: held.id, body: 'two', mentions: [] });

      expect((await entries()).length).toBe(1);
      const [shown] = overlayMessages([held], service.entries(), 'c1', null);
      expect(shown.body).toBe('two');
      expect(shown.local?.kind).toBe('edit');

      await flush();

      expect(api.edit).toHaveBeenCalledOnceWith(held.id, 'two');
      expect(await entries()).toEqual([]);
    });

    it('queues the deletion of a message the server holds, shows it deleted, and takes a "gone" as done', async () => {
      const held = message({ id: messageId(2) });
      await service.queueDelete({ channelId: 'c1', channelName: 'general', messageId: held.id });
      const [shown] = overlayMessages([held], service.entries(), 'c1', null);
      expect(shown.deleted_at).not.toBeNull();
      expect(shown.body).toBeNull();
      api.remove.and.returnValue(refused(404, 'Message not found.'));

      await flush();

      expect(await entries()).toEqual([]);
    });

    it('refuses an edit of a message that is no longer the person\'s as a failure with the reason', async () => {
      const held = message({ id: messageId(3) });
      await service.queueEdit({ channelId: 'c1', channelName: 'general', messageId: held.id, body: 'x', mentions: [] });
      api.edit.and.returnValue(refused(403, 'Only its author edits a message.'));

      await flush();

      const [entry] = await entries();
      expect(entry.state).toBe('failed');
      expect(entry.lastError?.message).toBe('Only its author edits a message.');
    });

    it('keeps ONE read marker per channel, the latest, sends it once and zeroes the counter at once', async () => {
      await cache.commit(cache.captureOwner(), () => store.replaceChatChannels('2', [channel({ id: 'c1', unread_count: 5 })], 1).then(() => undefined));

      await service.queueRead({ channelId: 'c1', channelName: 'general', messageId: messageId(5) });
      await service.queueRead({ channelId: 'c1', channelName: 'general', messageId: messageId(9) });
      await service.queueRead({ channelId: 'c1', channelName: 'general', messageId: messageId(7) });

      expect((await service.localChannels())[0].unread_count).toBe(0);
      expect((await entries()).length).toBe(1);

      await flush();

      expect(api.markRead).toHaveBeenCalledOnceWith('c1', messageId(9));
      expect(await entries()).toEqual([]);
    });
  });

  describe('attachments', () => {
    const upload = (state: QueuedUpload['state'], lastError: QueuedUpload['lastError'] = null): QueuedUpload => ({
      id: 'up-1',
      userId: '2',
      bucket: 'chat-attachments',
      path: 'c1/abc-photo.png',
      name: 'photo.png',
      size: 3,
      type: 'image/png',
      blob: new Blob(['abc']),
      createdAt: 1,
      state,
      sent: 0,
      uploadUrl: null,
      attempts: 0,
      lastError
    });
    const withFile = { attachments: [{ bucket: 'chat-attachments', path: 'c1/abc-photo.png', name: 'photo.png', size: 3, type: 'image/png' }] };

    beforeEach(async () => {
      setup();
      await cache.bindUser('2');
    });

    it('waits for the file in the upload queue, then sends the message naming it', async () => {
      await store.addUpload(upload('pending'));
      const id = service.newId();
      await queue(id, 'c1', null, withFile);

      const waiting = await flush();

      expect(api.send).not.toHaveBeenCalled();
      expect(waiting.clear).toBeFalse();
      expect((await entries())[0].state).toBe('pending');

      // The file went up: it leaves the upload queue.
      await store.finishUpload('2', 'up-1');
      await flush();

      expect(api.send).toHaveBeenCalledOnceWith('c1', jasmine.objectContaining({ client_id: id, attachments: [{ bucket: 'chat-attachments', path: 'c1/abc-photo.png', name: 'photo.png' }] }));
      expect(await entries()).toEqual([]);
    });

    it('does not send the display details of the file (size, type), only the reference', async () => {
      const id = service.newId();
      await queue(id, 'c1', null, withFile);

      await flush();

      const [, input] = api.send.calls.mostRecent().args;
      expect(Object.keys((input.attachments ?? [])[0]).sort()).toEqual(['bucket', 'name', 'path']);
    });

    it('marks the message "not sent" when its file was refused, and never sends it', async () => {
      await store.addUpload(upload('failed', { code: 'HTTP 413', message: 'too big', details: null }));
      const id = service.newId();
      await queue(id, 'c1', 'with a file', withFile);

      await flush();

      const [entry] = await entries();
      expect(entry.state).toBe('failed');
      expect(entry.lastError?.code).toBe('upload_failed');
      expect(api.send).not.toHaveBeenCalled();
    });

    it('holds the later messages of the channel behind the one that waits for its file', async () => {
      await store.addUpload(upload('pending'));
      const [first, second] = [service.newId(), service.newId()];
      await queue(first, 'c1', null, withFile);
      await queue(second, 'c1', 'after');

      await flush();

      expect(api.send).not.toHaveBeenCalled();
    });
  });

  describe('reading offline and catching up', () => {
    const t = (second: number) => `2026-11-19T10:00:${String(second).padStart(2, '0')}.000Z`;
    const at = (id: string, second: number, extra: Partial<ChatMessage> = {}) => message({ id, updated_at: t(second), created_at: new Date().toISOString(), ...extra });

    beforeEach(async () => {
      setup();
      await cache.bindUser('2');
      await service.remember();
    });

    it('does nothing until the chat was opened on this device', async () => {
      await store.clearCopy();

      await service.catchUp();

      expect(api.channels).not.toHaveBeenCalled();
    });

    it('reads a channel once from its latest messages, then only what changed since the last change seen', async () => {
      const [m1, m2, m3] = [messageId(1), messageId(2), messageId(3)];
      api.messages.and.callFake((_id, query) => {
        if (query?.changed_since === undefined) {
          return ok({ items: [at(m1, 1), at(m2, 2, { body: 'old' })], hasMore: false, cursor: { updated_at: t(2), id: m2 } });
        }
        return ok({ items: [at(m2, 5, { body: 'edited' }), at(m3, 6, { body: 'new' })], hasMore: false });
      });

      await service.catchUp();
      expect((await service.localMessages('c1')).map((item) => item.id)).toEqual([m1, m2]);

      await service.catchUp();

      expect(api.messages).toHaveBeenCalledWith('c1', { changed_since: t(2), changed_after: m2, limit: 100 });
      const kept = await service.localMessages('c1');
      // No duplicate, the edit replaced the old copy, the new message arrived.
      expect(kept.map((item) => item.id)).toEqual([m1, m2, m3]);
      expect(kept[1].body).toBe('edited');

      // The cursor moved to the last change: the next catch-up starts after it.
      api.messages.calls.reset();
      api.messages.and.returnValue(ok({ items: [], hasMore: false }));
      await service.catchUp();
      expect(api.messages).toHaveBeenCalledOnceWith('c1', { changed_since: t(6), changed_after: m3, limit: 100 });
    });

    it('reads the pages of a long catch-up until the server says there is no more', async () => {
      const ids = [messageId(1), messageId(2), messageId(3), messageId(4)];
      let page = 0;
      api.messages.and.callFake((_id, query) => {
        if (query?.changed_since === undefined) {
          return ok({ items: [at(ids[0], 1)], hasMore: false, cursor: { updated_at: t(1), id: ids[0] } });
        }
        page++;
        return page === 1 ? ok({ items: [at(ids[1], 2), at(ids[2], 3)], hasMore: true }) : ok({ items: [at(ids[3], 4)], hasMore: false });
      });

      await service.catchUp();
      await service.catchUp();

      expect((await service.localMessages('c1')).map((item) => item.id)).toEqual(ids);
    });

    it('raises a reply counter when a reply arrives, and keeps replies out of the top level', async () => {
      const [root, reply] = [messageId(1), messageId(2)];
      api.messages.and.callFake((_id, query) =>
        query?.changed_since === undefined
          ? ok({ items: [at(root, 1)], hasMore: false, cursor: { updated_at: t(1), id: root } })
          : ok({ items: [at(reply, 2, { parent_id: root })], hasMore: false })
      );

      await service.catchUp();
      await service.catchUp();

      const kept = await service.localMessages('c1');
      expect(kept.find((item) => item.id === root)?.reply_count).toBe(1);
      expect(kept.filter((item) => item.parent_id === null).map((item) => item.id)).toEqual([root]);
    });

    it('sweeps a channel the account left: it goes with all its messages', async () => {
      api.channels.and.returnValue(ok([channel({ id: 'c1' }), channel({ id: 'c2' })]));
      api.messages.and.callFake((id) => ok({ items: [at(id === 'c1' ? messageId(1) : messageId(2), 1, { channel_id: id })], hasMore: false, cursor: null }));
      await service.catchUp();
      expect((await service.localChannels()).map((item) => item.id).sort()).toEqual(['c1', 'c2']);

      // Removed from c2 while the device was away: the server no longer lists it.
      api.channels.and.returnValue(ok([channel({ id: 'c1' })]));
      await service.catchUp();

      expect((await service.localChannels()).map((item) => item.id)).toEqual(['c1']);
      expect(await service.localMessages('c2')).toEqual([]);
      expect((await service.localMessages('c1')).length).toBe(1);
    });

    it('sweeps a channel that answers 403 / 404 to the catch-up (left between the list and the read)', async () => {
      api.messages.and.callFake((_id, query) =>
        query?.changed_since === undefined ? ok({ items: [at(messageId(1), 1)], hasMore: false, cursor: { updated_at: t(1), id: messageId(1) } }) : refused(404)
      );
      await service.catchUp();

      await service.catchUp();

      expect(await service.localChannels()).toEqual([]);
      expect(await service.localMessages('c1')).toEqual([]);
    });

    it('does not keep the channels the account only could join (not a member)', async () => {
      api.channels.and.returnValue(ok([channel({ id: 'c1' }), channel({ id: 'public', is_member: false })]));

      await service.catchUp();

      expect((await service.localChannels()).map((item) => item.id)).toEqual(['c1']);
    });

    it('reads the channel again when too much changed while the device was away', async () => {
      const first = messageId(1);
      api.messages.and.callFake((_id, query) =>
        query?.changed_since === undefined
          ? ok({ items: [at(first, 1)], hasMore: false, cursor: { updated_at: t(1), id: first } })
          : ok({ items: [at(messageId(2), 2)], hasMore: true })
      );
      await service.catchUp();
      api.messages.calls.reset();

      await service.catchUp();

      // catchUpPages pages of changes, then a fresh reading of the channel.
      const asked = api.messages.calls.allArgs().map(([, query]) => query?.changed_since !== undefined);
      expect(asked.filter(Boolean).length).toBe(CHAT_OFFLINE_DEFAULTS.catchUpPages);
      expect(asked[asked.length - 1]).toBeFalse();
    });

    it('does not run when the server cannot be reached', async () => {
      window.dispatchEvent(new Event('offline'));

      await service.catchUp();

      expect(api.channels).not.toHaveBeenCalled();
    });

    it('tells the screen the copy changed', async () => {
      const before = service.version();

      await service.catchUp();

      expect(service.version()).toBeGreaterThan(before);
    });

    it('announces what the server accepted of the queue', async () => {
      const seen: string[] = [];
      service.applied.subscribe((item) => seen.push(item.id));
      const id = service.newId();
      await queue(id);

      await flush();

      expect(seen).toEqual([serverOf(id)]);
    });
  });

  describe('the window kept on the device', () => {
    beforeEach(async () => {
      setup({ ...CHAT_OFFLINE_DEFAULTS, maxMessagesPerChannel: 3 });
      await cache.bindUser('2');
    });

    it('keeps the newest messages of a channel up to the limit, with their replies, and no older', async () => {
      const recent = new Date().toISOString();
      const items = [1, 2, 3, 4, 5].map((n) => message({ id: messageId(n), created_at: recent }));
      const reply = message({ id: messageId(6), parent_id: messageId(5), created_at: recent });
      const orphan = message({ id: messageId(7), parent_id: messageId(1), created_at: recent });

      await service.saveMessages('c1', [...items, reply, orphan]);

      expect((await service.localMessages('c1')).map((item) => item.id)).toEqual([messageId(3), messageId(4), messageId(5), messageId(6)]);
    });

    it('forgets what is older than the age limit (30 days)', async () => {
      const old = new Date(Date.now() - 31 * 86_400_000).toISOString();
      const fresh = new Date().toISOString();

      await service.saveMessages('c1', [message({ id: messageId(1), created_at: old }), message({ id: messageId(2), created_at: fresh })]);

      expect((await service.localMessages('c1')).map((item) => item.id)).toEqual([messageId(2)]);
    });

    it('never stores the local state of a message that waits to be sent', async () => {
      const pending = { ...message({ id: messageId(1), created_at: new Date().toISOString() }), local: { entryId: 'e', state: 'pending' as const, kind: 'send' as const, code: null, error: null } };

      await service.saveMessages('c1', [pending]);

      expect((await service.localMessages('c1'))[0].local).toBeUndefined();
    });
  });

  describe('the chat is cleared like the other local stores', () => {
    beforeEach(async () => {
      setup();
      await cache.bindUser('2');
      await service.remember();
      await service.saveChannels([channel({ id: 'c1' })]);
      await service.saveMessages('c1', [message({ id: messageId(1), created_at: new Date().toISOString() })]);
      await queue(service.newId());
    });

    it('a sign-out empties the copy and keeps what was never sent, for its user', async () => {
      await cache.onSignedOut();

      expect(await store.listChatChannels('2')).toEqual([]);
      expect(await store.listChatMessages('2', 'c1')).toEqual([]);
      expect(await store.getMeta('sync:chat')).toBeUndefined();
      expect((await store.listChatQueue('2')).length).toBe(1);
    });

    it('a confirmed sign-out (the outbox is cleared) empties the queue too', async () => {
      await cache.onSignedOut();

      await store.clearOutbox('2');

      expect(await store.listChatQueue('2')).toEqual([]);
    });

    it('another account taking the device over finds none of it, copy or queue', async () => {
      await cache.bindUser('user-b');

      expect(await store.listChatChannels('2')).toEqual([]);
      expect(await store.listChatMessages('2', 'c1')).toEqual([]);
      expect(await store.listChatQueue('user-b')).toEqual([]);
      // The queue of the first account stays its own: the second one never sends it.
      expect(await store.listChatQueue('2')).not.toEqual([]);
    });

    it('is counted in the storage summary', async () => {
      const measure = await store.measure();

      expect(measure.chat).toBeGreaterThan(0);
      expect(measure.total).toBeGreaterThanOrEqual(measure.chat);
    });
  });
});

describe('overlayMessages', () => {
  const entry = (overrides: Partial<ChatQueueEntry>): ChatQueueEntry => ({
    id: messageId(50),
    userId: '2',
    kind: 'send',
    channelId: 'c1',
    channelName: 'general',
    messageId: messageId(50),
    draft: draft('pending'),
    state: 'pending',
    attempts: 0,
    createdAt: Date.parse('2026-11-19T10:00:00Z'),
    lastError: null,
    ...overrides
  });

  it('puts a pending message after what the server holds, only in its own channel and thread', () => {
    const held = [message({ id: messageId(1) }), message({ id: messageId(90) })];

    // It sorts at the time the server will receive it: after everything known, whatever its client id says.
    expect(overlayMessages(held, [entry({})], 'c1', null).map((item) => item.id)).toEqual([messageId(1), messageId(90), messageId(50)]);
    expect(overlayMessages(held, [entry({})], 'c2', null).map((item) => item.id)).toEqual([messageId(1), messageId(90)]);
    expect(overlayMessages(held, [entry({ draft: draft('r', { parent_id: messageId(1) }) })], 'c1', null).length).toBe(2);
    expect(overlayMessages([], [entry({ draft: draft('r', { parent_id: messageId(1) }) })], 'c1', messageId(1)).length).toBe(1);
  });

  it('does not show a message twice once the server has it (realtime brought it before the queue emptied)', () => {
    const echoed = message({ id: messageId(70), client_id: messageId(50), body: 'pending' });

    const shown = overlayMessages([echoed], [entry({})], 'c1', null);

    expect(shown.map((item) => item.id)).toEqual([messageId(70)]);
    expect(shown[0].local).toBeUndefined();
  });

  it('keeps the waiting messages in the order they were written, behind the server ones', () => {
    const first = entry({ id: messageId(60), messageId: messageId(60), createdAt: 1000 });
    const second = entry({ id: messageId(55), messageId: messageId(55), createdAt: 2000 });

    const shown = overlayMessages([message({ id: messageId(1) })], [second, first], 'c1', null);

    expect(shown.map((item) => item.id)).toEqual([messageId(1), messageId(60), messageId(55)]);
    expect(shown[1].client_id).toBe(messageId(60));
  });

  it('applies an edit or a deletion queued under the client id to the message the server now holds', () => {
    const held = message({ id: messageId(70), client_id: messageId(50), body: 'sent' });
    const edit = entry({ id: 'e1', kind: 'edit', messageId: messageId(50), draft: draft('fixed') });

    expect(overlayMessages([held], [edit], 'c1', null)[0].body).toBe('fixed');
    expect(overlayMessages([held], [entry({ id: 'd1', kind: 'delete', messageId: messageId(50), draft: null })], 'c1', null)[0].deleted_at).not.toBeNull();
  });

  it('never takes another member\'s message for one of mine because it carries the same client id', () => {
    // Another member picked the client id of my waiting message: it neither hides it nor gets my edit.
    const spoof = message({ id: messageId(80), client_id: messageId(50), user_id: 3, body: 'spoof' });
    const edit = entry({ id: 'e1', kind: 'edit', messageId: messageId(50), draft: draft('fixed') });

    const shown = overlayMessages([spoof], [entry({}), edit], 'c1', null);

    expect(shown.find((item) => item.id === messageId(80))?.body).toBe('spoof');
    expect(shown.some((item) => item.id === messageId(50) && item.local !== undefined)).toBeTrue();
  });

  it('keeps the body as plain text (nothing in it is interpreted)', () => {
    const html = '<img src=x onerror=alert(1)>';

    const [shown] = overlayMessages([], [entry({ draft: draft(html) })], 'c1', null);

    expect(shown.body).toBe(html);
  });
});
