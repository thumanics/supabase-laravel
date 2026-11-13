import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { OPS_API_URL } from '../studio/ops/ops-http';
import { ChatApiService } from './chat-api.service';
import { channel, member, message } from './chat.testing';

describe('ChatApiService', () => {
  const base = 'http://api.test/api/chat';
  let service: ChatApiService;
  let http: HttpTestingController;

  beforeEach(() => {
    TestBed.configureTestingModule({
      providers: [provideHttpClient(), provideHttpClientTesting(), { provide: OPS_API_URL, useValue: 'http://api.test/api' }]
    });
    service = TestBed.inject(ChatApiService);
    http = TestBed.inject(HttpTestingController);
  });

  afterEach(() => http.verify());

  it('lists the conversations and the directory of public channels', async () => {
    const mine = service.channels();
    http.expectOne(`${base}/channels`).flush({ data: [channel()] });
    expect((await mine).data).toEqual([channel()]);

    const directory = service.directory('gen');
    const request = http.expectOne((candidate) => candidate.url === `${base}/channels/directory`);
    expect(request.request.params.get('q')).toBe('gen');
    request.flush({ data: [] });
    expect((await directory).data).toEqual([]);
  });

  it('creates a channel, opens a direct conversation and reports a validation error', async () => {
    const created = service.createChannel({ name: 'general', type: 'private', topic: null });
    const post = http.expectOne(`${base}/channels`);
    expect(post.request.method).toBe('POST');
    expect(post.request.body).toEqual({ name: 'general', type: 'private', topic: null });
    post.flush({ data: channel({ type: 'private' }) }, { status: 201, statusText: 'Created' });
    expect((await created).data?.type).toBe('private');

    const direct = service.openDirect(7);
    const open = http.expectOne(`${base}/direct`);
    expect(open.request.body).toEqual({ user_id: 7 });
    open.flush({ data: channel({ type: 'direct', name: null }) });
    expect((await direct).data?.type).toBe('direct');

    const refused = service.createChannel({ name: 'general', type: 'public' });
    http
      .expectOne(`${base}/channels`)
      .flush({ message: 'Taken', errors: { name: ['This channel name is already taken.'] } }, { status: 422, statusText: 'Unprocessable' });
    const { data, error } = await refused;
    expect(data).toBeNull();
    expect(error?.details?.['name']).toEqual(['This channel name is already taken.']);
  });

  it('pages the history with a cursor and reads a thread', async () => {
    const page = service.messages('c1', { before: 'm9', limit: 20 });
    const request = http.expectOne((candidate) => candidate.url === `${base}/channels/c1/messages`);
    expect(request.request.params.get('before')).toBe('m9');
    expect(request.request.params.get('limit')).toBe('20');
    expect(request.request.params.has('after')).toBeFalse();
    request.flush({ data: [message()], meta: { has_more: true } });
    expect(await page).toEqual({ data: { items: [message()], hasMore: true }, error: null });

    const thread = service.messages('c1', { thread: 'm1' });
    const replies = http.expectOne((candidate) => candidate.url === `${base}/channels/c1/messages`);
    expect(replies.request.params.get('thread')).toBe('m1');
    replies.flush({ data: [] });
    expect((await thread).data).toEqual({ items: [], hasMore: false });
  });

  it('sends, edits, deletes and marks read', async () => {
    const sent = service.send('c1', { body: 'hi', mentions: [2], attachments: [{ bucket: 'chat-attachments', path: 'c1/a.txt', name: 'a.txt' }] });
    const post = http.expectOne(`${base}/channels/c1/messages`);
    expect(post.request.body).toEqual({ body: 'hi', mentions: [2], attachments: [{ bucket: 'chat-attachments', path: 'c1/a.txt', name: 'a.txt' }] });
    post.flush({ data: message({ body: 'hi' }) });
    expect((await sent).data?.body).toBe('hi');

    const edited = service.edit('m1', 'changed');
    const patch = http.expectOne(`${base}/messages/m1`);
    expect(patch.request.method).toBe('PATCH');
    expect(patch.request.body).toEqual({ body: 'changed' });
    patch.flush({ data: message({ body: 'changed' }) });
    await edited;

    const removed = service.remove('m1');
    const del = http.expectOne(`${base}/messages/m1`);
    expect(del.request.method).toBe('DELETE');
    del.flush({ data: message({ body: null, deleted_at: '2026-11-13T11:00:00+00:00' }) });
    expect((await removed).data?.deleted_at).not.toBeNull();

    const read = service.markRead('c1');
    const marker = http.expectOne(`${base}/channels/c1/read`);
    expect(marker.request.body).toEqual({});
    marker.flush({ data: { channel_id: 'c1', last_read_message_id: 'm1' } });
    expect((await read).data?.last_read_message_id).toBe('m1');
  });

  it('reacts, pins, unpins and searches', async () => {
    const reacted = service.react('m1', '👍');
    const reaction = http.expectOne(`${base}/messages/m1/reactions`);
    expect(reaction.request.body).toEqual({ emoji: '👍' });
    reaction.flush({ data: message({ reactions: { '👍': [1] } }) });
    expect((await reacted).data?.reactions).toEqual({ '👍': [1] });

    const pinned = service.pin('m1', true);
    http.expectOne({ method: 'POST', url: `${base}/messages/m1/pin` }).flush({ data: message({ pinned_at: '2026-11-13T11:00:00+00:00' }) });
    expect((await pinned).data?.pinned_at).not.toBeNull();

    const unpinned = service.pin('m2', false);
    http.expectOne({ method: 'DELETE', url: `${base}/messages/m2/pin` }).flush({ data: message() });
    expect((await unpinned).error).toBeNull();

    const found = service.search('budget', 'c1');
    const search = http.expectOne((candidate) => candidate.url === `${base}/search`);
    expect(search.request.params.get('q')).toBe('budget');
    expect(search.request.params.get('channel')).toBe('c1');
    search.flush({ data: [message()] });
    expect((await found).data?.length).toBe(1);
  });

  it('manages the members of a channel', async () => {
    const added = service.addMembers('c1', [3, 4]);
    const post = http.expectOne(`${base}/channels/c1/members`);
    expect(post.request.body).toEqual({ user_ids: [3, 4] });
    post.flush({ data: [member()] });
    expect((await added).data).toEqual([member()]);

    const role = service.setRole('c1', 3, 'moderator');
    const patch = http.expectOne(`${base}/channels/c1/members/3`);
    expect(patch.request.body).toEqual({ role: 'moderator' });
    patch.flush({ data: member({ user_id: 3, role: 'moderator' }) });
    expect((await role).data?.role).toBe('moderator');

    const left = service.leave('c1');
    http.expectOne(`${base}/channels/c1/leave`).flush({ message: 'Hand the channel over.' }, { status: 409, statusText: 'Conflict' });
    expect((await left).error?.status).toBe(409);
  });
});
