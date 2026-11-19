import { computed, signal } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { MatDialog } from '@angular/material/dialog';
import { provideRouter } from '@angular/router';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { of } from 'rxjs';
import { AccountStateService } from 'src/app/core/offline/account-state.service';
import { ChatQueueEntry } from 'src/app/core/offline/chat-offline-model';
import { ChatOfflineService } from 'src/app/core/offline/chat-offline.service';
import { ConnectivityService } from 'src/app/core/offline/connectivity.service';
import { IdPoolService } from 'src/app/core/offline/id-pool.service';
import { OutboxService } from 'src/app/core/offline/outbox.service';
import { HistoryItem, OUTBOX_GROUPS, OutboxEntry, isMerged } from 'src/app/core/offline/outbox-model';
import { isTransientRejection } from 'src/app/core/offline/rejection-messages';
import { PushService } from 'src/app/core/offline/push.service';
import { OfflineFilesService } from 'src/app/core/offline/offline-files.service';
import { UploadQueueService } from 'src/app/core/offline/upload-queue.service';
import { QueuedUpload } from 'src/app/core/offline/upload-model';
import { CachedFile } from 'src/app/core/offline/offline-store';
import { SyncCenterComponent } from './sync-center.component';
import { SyncSettingsEntryComponent } from './sync-settings-entry.component';

const entry = (extra: Partial<OutboxEntry>): OutboxEntry => ({
  seq: 1,
  id: 'e1',
  userId: 'u',
  table: 'categories',
  key: '7',
  changes: {},
  base: {},
  createdAt: Date.now(),
  attempts: 1,
  lastError: null,
  state: 'pending',
  server: null,
  ...extra
});

describe('SyncCenterComponent', () => {
  let fixture: ComponentFixture<SyncCenterComponent>;
  const entries = signal<OutboxEntry[]>([]);
  const history = signal<HistoryItem[]>([]);
  let outbox: Record<string, unknown>;
  let confirm: boolean;
  let sendNow: jasmine.Spy;
  const uploads = signal<QueuedUpload[]>([]);
  const kept = signal<CachedFile[]>([]);
  let cancelUpload: jasmine.Spy;
  let dismissUpload: jasmine.Spy;
  let removeKept: jasmine.Spy;
  const chatEntries = signal<ChatQueueEntry[]>([]);
  let chatRetry: jasmine.Spy;
  let chatDiscard: jasmine.Spy;

  const q = <T extends Element>(selector: string): T | null => (fixture.nativeElement as HTMLElement).querySelector<T>(selector);
  const all = (selector: string): HTMLElement[] => [...(fixture.nativeElement as HTMLElement).querySelectorAll<HTMLElement>(selector)];
  const text = (id: string): string => q(`[data-testid="${id}"]`)?.textContent?.replace(/\s+/g, ' ').trim() ?? '';
  const settle = async (): Promise<void> => {
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();
  };

  /** What a `categories` row of the pull looks like, as the base of an edit of two columns. */
  const mergedEntry = (extra: Partial<OutboxEntry> = {}): OutboxEntry =>
    entry({
      id: 'm1',
      state: 'conflict',
      changes: { name: 'Mine', icon: 'icon-mine' },
      base: { name: 'Name 7', icon: 'icon-base' },
      server: { name: 'Theirs', icon: 'icon-theirs' },
      merged: ['order'],
      ...extra
    });

  beforeEach(async () => {
    entries.set([]);
    history.set([]);
    confirm = true;
    sendNow = jasmine.createSpy('sendNow').and.resolveTo();
    uploads.set([]);
    kept.set([]);
    cancelUpload = jasmine.createSpy('cancel').and.resolveTo(true);
    dismissUpload = jasmine.createSpy('dismiss').and.resolveTo(true);
    removeKept = jasmine.createSpy('remove').and.resolveTo();
    chatEntries.set([]);
    chatRetry = jasmine.createSpy('retry').and.resolveTo(true);
    chatDiscard = jasmine.createSpy('discard').and.resolveTo(true);
    const by = (state: OutboxEntry['state']) => computed(() => entries().filter((candidate) => candidate.state === state));
    const conflicts = by('conflict');
    outbox = {
      entries,
      history,
      pending: computed(() => entries().filter((candidate) => candidate.state === 'pending' || candidate.state === 'sending')),
      pendingEdits: computed(() => entries().filter((candidate) => candidate.state === 'pending' && (candidate.kind ?? 'update') === 'update')),
      stale: computed(() => []),
      sendStale: jasmine.createSpy('sendStale').and.resolveTo(true),
      pendingCreations: computed(() => []),
      pendingDeletions: computed(() => []),
      conflicts,
      merged: computed(() => conflicts().filter((candidate) => isMerged(candidate))),
      wholeConflicts: computed(() => conflicts().filter((candidate) => !isMerged(candidate))),
      rejected: by('rejected'),
      retryable: computed(() => entries().filter((candidate) => isTransientRejection(candidate))),
      attention: computed(() => entries().filter((candidate) => candidate.state === 'conflict' || candidate.state === 'rejected').length),
      resolve: jasmine.createSpy('resolve').and.resolveTo(true),
      discard: jasmine.createSpy('discard').and.resolveTo(true),
      retry: jasmine.createSpy('retry').and.resolveTo(true),
      keepMine: jasmine.createSpy('keepMine').and.resolveTo(true),
      takeTheirs: jasmine.createSpy('takeTheirs').and.resolveTo(true),
      message: (key: string) => key
    };

    await TestBed.configureTestingModule({
      imports: [SyncCenterComponent, SyncSettingsEntryComponent, TranslateModule.forRoot()],
      providers: [
        provideRouter([]),
        { provide: OutboxService, useValue: outbox },
        { provide: AccountStateService, useValue: { notice: signal(null) } },
        { provide: UploadQueueService, useValue: { uploads, cancel: cancelUpload, dismiss: dismissUpload, sentOf: (upload: QueuedUpload) => upload.sent } },
        { provide: OfflineFilesService, useValue: { files: kept, bytes: computed(() => kept().reduce((sum, file) => sum + file.size, 0)), remove: removeKept } },
        { provide: ChatOfflineService, useValue: { entries: chatEntries, retry: chatRetry, discard: chatDiscard } },
        { provide: PushService, useValue: { running: signal(false), paused: signal(null), sendNow } },
        { provide: IdPoolService, useValue: { tables: signal([]), levels: signal({}) } },
        { provide: ConnectivityService, useValue: { online: signal(true) } },
        { provide: MatDialog, useValue: { open: () => ({ afterClosed: () => of(confirm) }) } }
      ]
    }).compileComponents();
    const translate = TestBed.inject(TranslateService);
    translate.setTranslation('en', {
      outbox: {
        counts: { pending: '{{count}} waiting', merged: '{{count}} merged', conflicts: '{{count}} conflicts', rejected: '{{count}} refused', done: '{{count}} done', sending: '{{count}} sending' },
        reason: { forbidden: 'You are not allowed to make this change.', validation: 'A value is refused: {{message}}', try_later: 'The server was busy.' },
        merged: { applied: 'Applied by the server: {{columns}}' },
        attention: '{{count}} to review',
        stale: { title: 'Too old ({{count}})' }
      }
    });
    translate.use('en');
    fixture = TestBed.createComponent(SyncCenterComponent);
    await settle();
  });

  afterEach(() => {
    (OUTBOX_GROUPS as Record<string, readonly (readonly string[])[]>)['categories'] = [];
  });

  it('counts what is pending, merged, in conflict, refused and done', async () => {
    entries.set([
      entry({ id: 'a', state: 'pending', changes: { name: 'x' }, base: { name: 'y' } }),
      mergedEntry(),
      entry({ id: 'c', state: 'conflict', changes: { name: 'x' }, base: { name: 'y' }, server: { name: 'z' } }),
      entry({ id: 'd', state: 'rejected', lastError: { code: '42501', message: 'denied', details: null } })
    ]);
    history.set([{ seq: 1, userId: 'u', id: 'h', at: 1, table: 'categories', key: '1', kind: 'update', values: { name: 'n' }, merged: false }]);
    await settle();

    expect(text('count-pending')).toBe('1 waiting');
    expect(text('count-merged')).toBe('1 merged');
    expect(text('count-conflicts')).toBe('1 conflicts');
    expect(text('count-rejected')).toBe('1 refused');
    expect(text('count-done')).toBe('1 done');
    expect(all('[data-testid="history-item"]').length).toBe(1);
  });

  it('shows, for each conflicting column, the starting value, mine and the server\'s, and what the server applied', async () => {
    entries.set([mergedEntry()]);
    await settle();

    expect(text('merged-applied')).toContain('order');
    const columns = all('[data-testid^="column-"]');
    expect(columns.map((element) => element.getAttribute('data-testid'))).toEqual(['column-name', 'column-icon']);
    const name = columns[0];
    expect(name.querySelector('[data-testid="conflict-base"]')?.textContent?.trim()).toBe('Name 7');
    expect(name.querySelector('[data-testid="conflict-mine"]')?.textContent?.trim()).toBe('Mine');
    expect(name.querySelector('[data-testid="conflict-theirs"]')?.textContent?.trim()).toBe('Theirs');
  });

  it('never renders what the server sent as HTML', async () => {
    const hostile = '<img src=x onerror="window.__hacked = 1"><b>bold</b>';
    entries.set([mergedEntry({ server: { name: hostile, icon: hostile }, lastError: null }), entry({ id: 'r', state: 'rejected', lastError: { code: 'WHATEVER', message: hostile, details: null } })]);
    await settle();

    expect(q('img')).toBeNull();
    expect(q('b')).toBeNull();
    expect(text('rejected-reason')).toContain('<img');
    expect((window as unknown as Record<string, unknown>)['__hacked']).toBeUndefined();
  });

  it('keeps "apply" disabled until every column has a choice, then resolves with them', async () => {
    entries.set([mergedEntry()]);
    await settle();
    const apply = () => q<HTMLButtonElement>('[data-testid="resolve-apply"]')!;
    expect(apply().disabled).toBeTrue();

    const [name, icon] = all('[data-testid^="column-"]');
    name.querySelector<HTMLElement>('[data-testid="choose-mine"] input')!.click();
    await settle();
    expect(apply().disabled).toBeTrue();
    icon.querySelector<HTMLElement>('[data-testid="choose-server"] input')!.click();
    await settle();
    expect(apply().disabled).toBeFalse();

    apply().click();
    await settle();

    expect(outbox['resolve']).toHaveBeenCalledOnceWith('m1', { name: { mode: 'mine' }, icon: { mode: 'server' } });
  });

  it('lets the user type a replacement, validated like the column, and sends it', async () => {
    entries.set([mergedEntry()]);
    await settle();
    const [name, icon] = all('[data-testid^="column-"]');
    name.querySelector<HTMLElement>('[data-testid="choose-server"] input')!.click();
    icon.querySelector<HTMLElement>('[data-testid="choose-custom"] input')!.click();
    await settle();
    const input = icon.querySelector<HTMLInputElement>('[data-testid="custom-input"]')!;

    input.value = '';
    input.dispatchEvent(new Event('input'));
    await settle();
    expect(q<HTMLButtonElement>('[data-testid="resolve-apply"]')!.disabled).toBeTrue();

    input.value = 'icon-typed';
    input.dispatchEvent(new Event('input'));
    await settle();
    q<HTMLButtonElement>('[data-testid="resolve-apply"]')!.click();
    await settle();

    expect(outbox['resolve']).toHaveBeenCalledOnceWith('m1', { name: { mode: 'server' }, icon: { mode: 'custom', value: 'icon-typed' } });
  });

  it('a column the server does not show can only be resolved with the server\'s', async () => {
    entries.set([mergedEntry({ server: { icon: 'icon-theirs' } })]);
    await settle();
    const name = all('[data-testid^="column-"]')[0];

    expect(name.querySelector('[data-testid="choose-mine"] input')!.hasAttribute('disabled')).toBeTrue();
    expect(name.querySelector('[data-testid="choose-custom"]')).toBeNull();
  });

  it('settles a group together and offers no typed value for it', async () => {
    (OUTBOX_GROUPS as Record<string, readonly (readonly string[])[]>)['categories'] = [['name', 'icon']];
    entries.set([mergedEntry()]);
    await settle();
    const [name, icon] = all('[data-testid^="column-"]');
    expect(name.querySelector('[data-testid="group-note"]')).not.toBeNull();
    expect(icon.querySelector('[data-testid="choose-custom"]')).toBeNull();

    name.querySelector<HTMLElement>('[data-testid="choose-mine"] input')!.click();
    await settle();
    q<HTMLButtonElement>('[data-testid="resolve-apply"]')!.click();
    await settle();

    expect(outbox['resolve']).toHaveBeenCalledOnceWith('m1', { name: { mode: 'mine' }, icon: { mode: 'mine' } });
  });

  it('"keep all" and "take all from the server" are shortcuts', async () => {
    entries.set([mergedEntry()]);
    await settle();

    q<HTMLButtonElement>('[data-testid="conflict-keep"]')!.click();
    q<HTMLButtonElement>('[data-testid="conflict-take"]')!.click();

    expect(outbox['keepMine']).toHaveBeenCalledOnceWith('m1');
    expect(outbox['takeTheirs']).toHaveBeenCalledOnceWith('m1');
  });

  it('an inaccessible row can only be abandoned', async () => {
    entries.set([mergedEntry({ server: null })]);
    await settle();

    expect(q('[data-testid="conflict-inaccessible"]')).not.toBeNull();
    expect(q('[data-testid="resolve-apply"]')).toBeNull();
    expect(q('[data-testid="conflict-drop"]')).not.toBeNull();
  });

  it('says why a change was refused in plain language, and falls back to the server message', async () => {
    entries.set([
      entry({ id: 'r1', state: 'rejected', lastError: { code: '42501', message: 'permission denied to update column x', details: null } }),
      entry({ id: 'r2', key: '8', state: 'rejected', lastError: { code: 'PT422', message: 'The name is too long', details: null } }),
      entry({ id: 'r3', key: '9', state: 'rejected', lastError: { code: 'NEW_CODE', message: 'Something the server said', details: null } })
    ]);
    await settle();

    const reasons = all('[data-testid="rejected-reason"]').map((element) => element.textContent?.replace(/\s+/g, ' ').trim());
    expect(reasons).toEqual(['You are not allowed to make this change.', 'A value is refused: The name is too long', 'Something the server said']);
  });

  it('offers "try again" for a transient refusal only, and re-sends', async () => {
    entries.set([
      entry({ id: 'busy', state: 'rejected', lastError: { code: 'SYNC090', message: 'busy', details: null } }),
      entry({ id: 'final', key: '8', state: 'rejected', lastError: { code: '42501', message: 'no', details: null } })
    ]);
    await settle();
    const retries = all('[data-testid="rejected-retry"]');
    expect(retries.length).toBe(1);

    retries[0].click();
    await settle();

    expect(outbox['retry']).toHaveBeenCalledOnceWith('busy');
    expect(sendNow).toHaveBeenCalled();
  });

  it('a pending change that failed on the network can be sent again at once', async () => {
    entries.set([entry({ id: 'p', changes: { name: 'x' }, base: { name: 'y' }, lastError: { code: 'HTTP 0', message: 'network', details: null } })]);
    await settle();

    q<HTMLButtonElement>('[data-testid="pending-retry"]')!.click();

    expect(sendNow).toHaveBeenCalled();
  });

  it('abandons only after a confirmation', async () => {
    entries.set([entry({ id: 'p', changes: { name: 'x' }, base: { name: 'y' } })]);
    await settle();

    confirm = false;
    q<HTMLButtonElement>('[data-testid="pending-abandon"]')!.click();
    await settle();
    expect(outbox['discard']).not.toHaveBeenCalled();

    confirm = true;
    q<HTMLButtonElement>('[data-testid="pending-abandon"]')!.click();
    await settle();
    expect(outbox['discard']).toHaveBeenCalledOnceWith('p');
  });

  it('puts a badge on the settings entry when something needs the person', async () => {
    const badge = TestBed.createComponent(SyncSettingsEntryComponent);
    badge.detectChanges();
    expect(badge.nativeElement.querySelector('[data-testid="entry-badge"]')).toBeNull();

    entries.set([mergedEntry()]);
    badge.detectChanges();
    await badge.whenStable();
    badge.detectChanges();

    expect(badge.nativeElement.querySelector('[data-testid="entry-badge"]')?.textContent?.trim()).toBe('1 to review');
  });

  describe('a refused or waiting deletion, and entries of an older format', () => {
    const category = { id: 57, slug: 'cat-57', name: 'Quarterly reports', icon: null, navigation_type: null, order: 3 };

    it('shows the name of the row and the reason of a refused deletion, not a dump of empty columns', async () => {
      entries.set([
        entry({
          id: 'd1',
          key: '57',
          kind: 'delete',
          state: 'rejected',
          changes: {},
          base: category,
          previous: category,
          lastError: { code: '42501', message: 'permission denied', details: null }
        })
      ]);
      await settle();

      const line = text('outbox-rejected-d1');
      expect(line).toContain('categories #57');
      expect(text('rejected-label')).toBe('Quarterly reports');
      expect(line).toContain('You are not allowed to make this change.');
      expect(line).not.toContain('∅');
      expect(line).not.toContain('slug');
      expect(line).not.toContain('navigation_type');
    });

    it('shows just the reason when nothing names the row', async () => {
      entries.set([
        entry({ id: 'd2', key: '58', kind: 'delete', state: 'rejected', base: { id: 58, order: 1 }, lastError: { code: '42501', message: 'no', details: null } })
      ]);
      await settle();

      expect(q('[data-testid="rejected-label"]')).toBeNull();
      expect(text('outbox-rejected-d2')).not.toContain('∅');
      expect(text('outbox-rejected-d2')).toContain('categories #58');
    });

    it('names the row of a deletion that is waiting', async () => {
      outbox['pendingDeletions'] = computed(() => entries().filter((candidate) => candidate.kind === 'delete'));
      entries.set([entry({ id: 'd3', key: '59', kind: 'delete', base: { id: 59, name: 'Old name' }, previous: { id: 59, name: 'Old name' } })]);
      fixture = TestBed.createComponent(SyncCenterComponent);
      await settle();

      expect(text('pending-label')).toContain('Old name');
    });

    it('renders an entry written before the format had kinds, bases and errors without breaking', async () => {
      const legacy = { id: 'old', userId: 'u', table: 'categories', key: '3', createdAt: 0, state: 'rejected' } as unknown as OutboxEntry;
      entries.set([legacy, { ...legacy, id: 'old2', kind: 'delete' } as OutboxEntry]);

      await settle();

      expect(text('outbox-rejected-old')).toContain('categories #3');
      expect(text('outbox-rejected-old2')).toContain('categories #3');
    });
  });

  it('lists the changes that are too old to be sent on their own, and lets the person send or drop them', async () => {
    const old = entry({ id: 's1', key: '4', changes: { name: 'x' }, base: { name: 'y' }, createdAt: Date.now() - 60 * 24 * 3600 * 1000 });
    (outbox['stale'] as unknown) = computed(() => entries().filter((candidate) => candidate.id === 's1'));
    entries.set([old]);
    fixture = TestBed.createComponent(SyncCenterComponent);
    await settle();

    expect(text('stale-title')).toBe('Too old (1)');
    all('[data-testid="stale-send"]')[0].click();
    await settle();
    expect(outbox['sendStale']).toHaveBeenCalledOnceWith('s1');
    expect(sendNow).toHaveBeenCalled();
    expect(all('[data-testid="stale-abandon"]').length).toBe(1);
  });

  describe('chat', () => {
    const chatEntry = (extra: Partial<ChatQueueEntry> = {}): ChatQueueEntry => ({
      seq: 1,
      id: 'cm1',
      userId: 'u',
      kind: 'send',
      channelId: 'c1',
      channelName: 'general',
      messageId: 'cm1',
      draft: { body: '<b>hello</b> team', parent_id: null, reply_to_id: null, reply_to: null, attachments: [], mentions: [], author: null, userId: 1 },
      state: 'pending',
      attempts: 0,
      createdAt: 1,
      lastError: null,
      ...extra
    });

    it('lists the messages waiting to be sent with the name of their channel, as plain text', async () => {
      chatEntries.set([chatEntry()]);
      await settle();

      expect(text('chat-cm1')).toContain('general');
      // The text is shown as written: nothing of it is interpreted as markup.
      expect(text('chat-text')).toBe('<b>hello</b> team');
      expect(q('[data-testid="chat-cm1"] b')).toBeNull();
      expect(q('[data-testid="chat-retry"]')).toBeNull();
    });

    it('does not list the read markers', async () => {
      chatEntries.set([chatEntry({ kind: 'read', draft: null })]);
      await settle();

      expect(q('[data-testid="chat-empty"]')).not.toBeNull();
    });

    it('shows a message that was not sent with its reason, and retries or deletes it', async () => {
      chatEntries.set([chatEntry({ state: 'failed', lastError: { code: '403', message: 'Join this channel first.', details: null } })]);
      await settle();

      expect(text('chat-error')).toBe('Join this channel first.');
      q<HTMLButtonElement>('[data-testid="chat-retry"]')?.click();
      q<HTMLButtonElement>('[data-testid="chat-discard"]')?.click();

      expect(chatRetry).toHaveBeenCalledOnceWith('cm1');
      expect(chatDiscard).toHaveBeenCalledOnceWith('cm1');
    });

    it('says so when nothing of the chat waits', () => {
      expect(q('[data-testid="chat-empty"]')).not.toBeNull();
    });
  });

  describe('files', () => {
    const upload = (extra: Partial<QueuedUpload> = {}): QueuedUpload => ({
      id: 'u1',
      userId: 'u',
      bucket: 'module-files',
      path: 'modules/x-photo.png',
      name: 'photo.png',
      size: 2048,
      type: 'image/png',
      blob: new Blob(['a']),
      createdAt: 1,
      state: 'pending',
      sent: 1024,
      uploadUrl: null,
      attempts: 0,
      lastError: null,
      ...extra
    });

    it('lists the files waiting to be sent with their size, progress and state', async () => {
      uploads.set([upload()]);
      await settle();

      expect(text('upload-u1')).toContain('photo.png');
      expect(text('upload-u1')).toContain('2.0 KB');
      expect(text('upload-u1')).toContain('50 %');
      expect(q<HTMLProgressElement>('[data-testid="upload-progress"]')?.value).toBe(50);
      expect(text('upload-state')).toBe('files.uploads.state.pending');
    });

    it('retries a waiting file by sending now, and cancels it after a confirmation', async () => {
      uploads.set([upload({ lastError: { code: 'network', message: 'offline', details: null } })]);
      await settle();
      expect(text('upload-error')).toBe('offline');

      q<HTMLButtonElement>('[data-testid="upload-retry"]')?.click();
      expect(sendNow).toHaveBeenCalled();

      q<HTMLButtonElement>('[data-testid="upload-cancel"]')?.click();
      await settle();
      expect(cancelUpload).toHaveBeenCalledOnceWith('u1');
    });

    it('does not cancel when the person says no', async () => {
      confirm = false;
      uploads.set([upload()]);
      await settle();

      q<HTMLButtonElement>('[data-testid="upload-cancel"]')?.click();
      await settle();

      expect(cancelUpload).not.toHaveBeenCalled();
    });

    it('shows a refused file with the server reason, and lets it be closed', async () => {
      uploads.set([upload({ state: 'failed', lastError: { code: 'HTTP 413', message: 'too big', details: null } })]);
      await settle();

      expect(text('upload-state')).toBe('files.uploads.state.failed');
      expect(text('upload-error')).toBe('too big');
      expect(q('[data-testid="upload-retry"]')).toBeNull();
      q<HTMLButtonElement>('[data-testid="upload-dismiss"]')?.click();
      expect(dismissUpload).toHaveBeenCalledOnceWith('u1');
    });

    it('lists the files available offline with their size and removes one', async () => {
      kept.set([{ bucket: 'module-files', path: 'modules/y.pdf', userId: 'u', version: 'v1', name: 'y.pdf', size: 3 * 1024 * 1024, type: 'application/pdf', blob: new Blob(['a']), savedAt: 1, usedAt: 1 }]);
      await settle();

      expect(all('[data-testid="kept-item"]').length).toBe(1);
      expect(text('kept-item')).toContain('3.0 MB');
      q<HTMLButtonElement>('[data-testid="kept-remove"]')?.click();
      expect(removeKept).toHaveBeenCalledOnceWith('module-files', 'modules/y.pdf');
    });

    it('says so when nothing waits and nothing is kept', () => {
      expect(q('[data-testid="uploads-empty"]')).not.toBeNull();
      expect(q('[data-testid="kept-empty"]')).not.toBeNull();
    });
  });
});
