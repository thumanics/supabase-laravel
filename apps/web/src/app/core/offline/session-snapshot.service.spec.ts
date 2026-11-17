import { TestBed } from '@angular/core/testing';
import { AuthSession } from '../auth-client/auth-client.types';
import { OFFLINE_MAX_AGE_MS } from './offline-cache.constants';
import { OFFLINE_DB_NAME, OfflineStore } from './offline-store';
import { SessionSnapshotService, pruneUser } from './session-snapshot.service';

const T0 = 1_760_000_000_000;

const session = (extra: Record<string, unknown> = {}): AuthSession => ({
  user: {
    id: 7,
    first_name: 'Ada',
    last_name: 'Lovelace',
    email: 'ada@example.com',
    photo: 'avatars/ada.png',
    roles: [{ id: 1, name: 'admin', display_name: 'Admin', guard_name: 'web', secret: 'x' }] as never,
    permissions: [{ id: 3, name: 'read', pivot: { a: 1 } }],
    preferred_language: { code: 'fr', name: 'Français', nested: { a: 1 } },
    api_token: 'SHOULD-NOT-BE-KEPT',
    password: 'nope',
    recent_unread_list: [{ id: 'n1' }],
    ...extra
  },
  aal: 'aal1',
  nextLevel: 'aal1',
  mfaPending: false,
  otpId: null,
  checkedAt: T0
});

describe('SessionSnapshotService', () => {
  let snapshots: SessionSnapshotService;
  let store: OfflineStore;
  let now: number;

  beforeEach(() => {
    now = T0;
    TestBed.configureTestingModule({
      providers: [{ provide: OFFLINE_DB_NAME, useValue: `snapshot-spec-${Math.random().toString(36).slice(2)}` }]
    });
    snapshots = TestBed.inject(SessionSnapshotService);
    spyOn(snapshots as unknown as { now(): number }, 'now').and.callFake(() => now);
    store = TestBed.inject(OfflineStore);
  });

  afterEach(async () => {
    await snapshots.idle();
    await store.destroy();
  });

  it('keeps the minimum of a session, with a numeric user id, and restores it', async () => {
    await snapshots.save(session());
    const restored = await snapshots.load();

    expect(restored).not.toBeNull();
    expect(restored?.user.id).toBe(7);
    expect(restored?.user.first_name).toBe('Ada');
    expect(restored?.user['photo']).toBe('avatars/ada.png');
    expect(restored?.user.roles?.map((role) => role.name)).toEqual(['admin']);
    expect(restored?.mfaPending).toBeFalse();
    expect(restored?.checkedAt).toBe(T0);
  });

  it('never stores a token, a password or anything outside the allow-listed fields', async () => {
    await snapshots.save(session());
    const raw = (await store.getMeta('session')) ?? '';

    expect(raw).not.toContain('SHOULD-NOT-BE-KEPT');
    expect(raw).not.toContain('nope');
    expect(raw).not.toContain('api_token');
    expect(raw).not.toContain('recent_unread_list');
    expect(raw).not.toContain('pivot');
    expect(raw).not.toContain('secret');
    expect(raw).not.toContain('nested');
    expect(pruneUser(session().user)['preferred_language']).toEqual({ code: 'fr', name: 'Français' });
  });

  it('does not keep a session whose second factor is pending, a blocked account or a user without id', async () => {
    await snapshots.save({ ...session(), mfaPending: true });
    expect(await snapshots.load()).toBeNull();
    await snapshots.save(session({ is_blocked: true }));
    expect(await snapshots.load()).toBeNull();
    await snapshots.save(session({ id: undefined }));
    expect(await snapshots.load()).toBeNull();
  });

  it('restores a snapshot younger than 7 days and drops one that is older', async () => {
    await snapshots.save(session());

    now = T0 + OFFLINE_MAX_AGE_MS - 1000;
    expect(await snapshots.load()).not.toBeNull();

    now = T0 + OFFLINE_MAX_AGE_MS + 1000;
    expect(await snapshots.load()).toBeNull();
    // Expired: deleted, not just ignored.
    expect(await store.getMeta('session')).toBeUndefined();
  });

  it('ignores a snapshot that is unreadable or of another shape', async () => {
    await store.setMeta('session', '{not json');
    expect(await snapshots.load()).toBeNull();
    await store.setMeta('session', JSON.stringify({ version: 99, userId: '7', savedAt: T0, user: { id: 7 } }));
    expect(await snapshots.load()).toBeNull();
    await store.setMeta('session', JSON.stringify({ version: 1, userId: '8', savedAt: T0, user: { id: 7 } }));
    expect(await snapshots.load()).toBeNull();
  });

  it('clear deletes the snapshot and drops a save that was still waiting', async () => {
    void snapshots.save(session());
    await snapshots.clear();
    await snapshots.idle();
    expect(await snapshots.load()).toBeNull();
  });
});
