import { BreakpointObserver } from '@angular/cdk/layout';
import { importProvidersFrom } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { MatDialog } from '@angular/material/dialog';
import { MatIconTestingModule } from '@angular/material/icon/testing';
import { provideNoopAnimations } from '@angular/platform-browser/animations';
import { Router, provideRouter } from '@angular/router';
import { TranslateModule } from '@ngx-translate/core';
import { of } from 'rxjs';
import { RealtimeClient } from '../../core/realtime-client';
import { ChatApiService } from './chat-api.service';
import { ChatFilesService } from './chat-files.service';
import { ChatStore } from './chat-store.service';
import { ChatComponent } from './chat.component';
import { FakeRealtimeClient, channel, messageId } from './chat.testing';

describe('ChatComponent', () => {
  let fixture: ComponentFixture<ChatComponent>;
  let root: HTMLElement;
  let api: jasmine.SpyObj<ChatApiService>;
  let dialog: jasmine.SpyObj<MatDialog>;
  let realtime: FakeRealtimeClient;
  let router: Router;

  const ok = <T>(data: T) => ({ data, error: null });
  const closing = (result: unknown) => ({ afterClosed: () => of(result) }) as never;
  const items = (): HTMLElement[] => Array.from(root.querySelectorAll<HTMLElement>('.chat-item'));
  const click = (testId: string): void => {
    (root.querySelector(`[data-testid="${testId}"]`) as HTMLElement).click();
    fixture.detectChanges();
  };
  const settle = async (): Promise<void> => {
    await fixture.whenStable();
    fixture.detectChanges();
  };

  const channels = [
    channel({
      id: 'c1',
      name: 'general',
      unread_count: 3,
      last_message: { id: messageId(2), user_id: 2, body: 'see you', has_attachments: false, deleted: false, created_at: null }
    }),
    channel({
      id: 'd1',
      type: 'direct',
      name: null,
      peer: { id: 7, first_name: 'Dora', last_name: 'Lee' },
      last_message: { id: messageId(1), user_id: 1, body: null, has_attachments: true, deleted: false, created_at: null }
    }),
    channel({ id: 'c2', type: 'private', name: 'board', topic: 'Quarterly review' })
  ];

  beforeEach(async () => {
    api = jasmine.createSpyObj<ChatApiService>('ChatApiService', ['channels', 'openDirect']);
    dialog = jasmine.createSpyObj<MatDialog>('MatDialog', ['open']);
    realtime = new FakeRealtimeClient();
    api.channels.and.resolveTo(ok(channels));

    await TestBed.configureTestingModule({
      imports: [ChatComponent, MatIconTestingModule],
      providers: [
        importProvidersFrom(TranslateModule.forRoot()),
        provideNoopAnimations(),
        provideRouter([]),
        ChatStore,
        { provide: ChatApiService, useValue: api },
        { provide: ChatFilesService, useValue: {} },
        { provide: RealtimeClient, useValue: realtime },
        { provide: BreakpointObserver, useValue: { observe: () => of({ matches: false, breakpoints: {} }), isMatched: () => false } }
      ]
    })
      .overrideProvider(MatDialog, { useValue: dialog })
      .compileComponents();

    router = TestBed.inject(Router);
    spyOn(router, 'navigate').and.resolveTo(true);
    fixture = TestBed.createComponent(ChatComponent);
    root = fixture.nativeElement as HTMLElement;
    fixture.detectChanges();
    await settle();
  });

  afterEach(() => TestBed.inject(ChatStore).ngOnDestroy());

  it('lists the conversations with their name, last message and unread count', () => {
    const rows = items();

    expect(rows.length).toBe(3);
    expect(rows[0].textContent).toContain('general');
    expect(rows[0].textContent).toContain('see you');
    expect(rows[0].querySelector('[data-testid="unread-badge"]')?.textContent?.trim()).toBe('3');
    // A direct conversation is named after the other account; my own last message is prefixed.
    expect(rows[1].textContent).toContain('Dora Lee');
    expect(rows[1].textContent).toContain('chat.list.you chat.list.attachment');
    // No message yet: the topic.
    expect(rows[2].textContent).toContain('Quarterly review');
    expect(rows[2].querySelector('[data-testid="unread-badge"]')).toBeNull();
    expect(rows[0].getAttribute('href')).toContain('/c1');
    expect(root.querySelector('[data-testid="total-unread"]')).not.toBeNull();
  });

  it('filters by kind and by name', () => {
    click('filter-direct');
    expect(items().map((row) => row.getAttribute('data-channel-id'))).toEqual(['d1']);

    click('filter-channels');
    expect(items().map((row) => row.getAttribute('data-channel-id'))).toEqual(['c1', 'c2']);

    const search = root.querySelector('[data-testid="channel-search"]') as HTMLInputElement;
    search.value = 'BOA';
    search.dispatchEvent(new Event('input'));
    fixture.detectChanges();
    expect(items().map((row) => row.getAttribute('data-channel-id'))).toEqual(['c2']);

    search.value = 'nothing';
    search.dispatchEvent(new Event('input'));
    fixture.detectChanges();
    expect(root.querySelector('[data-testid="no-channel"]')).not.toBeNull();
  });

  it('keeps the unread conversations with the "unread" filter', () => {
    click('filter-unread');

    expect(items().map((row) => row.getAttribute('data-channel-id'))).toEqual(['c1']);
  });

  it('lists the conversations as labelled links, with the drawer beside the conversation on a wide screen', () => {
    expect(items()[0].tagName).toBe('A');
    expect(items()[0].getAttribute('aria-label')).toBe('general');
    const drawer = root.querySelector('mat-drawer') as HTMLElement;
    expect(drawer.classList).toContain('mat-drawer-side');
    expect(drawer.classList).toContain('mat-drawer-opened');
  });

  it('shows who is online in the list', () => {
    expect(root.querySelector('[data-channel-id="d1"] .chat-dot--on')).toBeNull();

    realtime.channel('chat-lobby').emit('presence:sync', { '7': [{ id: 7 }] });
    fixture.detectChanges();

    expect(root.querySelector('[data-channel-id="d1"] .chat-dot--on')).not.toBeNull();
  });

  it('opens a direct conversation with the picked account', async () => {
    dialog.open.and.returnValue(closing([{ id: 9, first_name: 'Eve', last_name: 'Stone' }]));
    api.openDirect.and.resolveTo(ok(channel({ id: 'd9', type: 'direct', name: null, peer: { id: 9, first_name: 'Eve', last_name: 'Stone' } })));

    await (fixture.componentInstance as unknown as { newDirect(): Promise<void> }).newDirect();
    fixture.detectChanges();

    expect(api.openDirect).toHaveBeenCalledWith(9);
    expect(items()[0].textContent).toContain('Eve Stone');
    expect(router.navigate).toHaveBeenCalledWith(['d9'], jasmine.anything());
  });

  it('adds a created channel to the list and opens it', async () => {
    dialog.open.and.returnValue(closing(channel({ id: 'c5', name: 'launch', role: 'owner' })));

    await (fixture.componentInstance as unknown as { newChannel(): Promise<void> }).newChannel();
    fixture.detectChanges();

    expect(items()[0].textContent).toContain('launch');
    expect(router.navigate).toHaveBeenCalledWith(['c5'], jasmine.anything());
  });

  it('shows the side panel only when one is open', () => {
    expect(root.querySelector('vex-chat-panel')).toBeNull();

    TestBed.inject(ChatStore).togglePanel('search');
    fixture.detectChanges();

    expect(root.querySelector('vex-chat-panel')).not.toBeNull();
    expect(root.querySelector('[data-testid="panel-title"]')?.textContent?.trim()).toBe('chat.search.title');
  });
});

describe('ChatComponent on a phone', () => {
  let fixture: ComponentFixture<ChatComponent>;
  let root: HTMLElement;
  let store: ChatStore;

  beforeEach(async () => {
    const api = jasmine.createSpyObj<ChatApiService>('ChatApiService', ['channels', 'openDirect']);
    api.channels.and.resolveTo({ data: [channel({ id: 'c1', name: 'general' })], error: null });

    await TestBed.configureTestingModule({
      imports: [ChatComponent, MatIconTestingModule],
      providers: [
        importProvidersFrom(TranslateModule.forRoot()),
        provideNoopAnimations(),
        provideRouter([]),
        ChatStore,
        { provide: ChatApiService, useValue: api },
        { provide: ChatFilesService, useValue: {} },
        { provide: RealtimeClient, useValue: new FakeRealtimeClient() },
        { provide: BreakpointObserver, useValue: { observe: () => of({ matches: true, breakpoints: {} }), isMatched: () => true } }
      ]
    }).compileComponents();

    store = TestBed.inject(ChatStore);
    fixture = TestBed.createComponent(ChatComponent);
    root = fixture.nativeElement as HTMLElement;
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();
  });

  afterEach(() => store.ngOnDestroy());

  it('opens the list as a drawer over the page while no conversation is open', () => {
    const drawer = root.querySelector('mat-drawer') as HTMLElement;

    expect(drawer.classList).toContain('mat-drawer-over');
    expect(drawer.classList).toContain('mat-drawer-opened');
    expect(store.drawerOpen()).toBeTrue();
  });

  it('closes the drawer once a conversation is open and opens it again on demand', () => {
    store.activeId.set('c1');
    fixture.detectChanges();
    expect(store.drawerOpen()).toBeFalse();
    expect((root.querySelector('mat-drawer') as HTMLElement).classList).not.toContain('mat-drawer-opened');

    store.drawerOpen.set(true);
    fixture.detectChanges();
    expect((root.querySelector('mat-drawer') as HTMLElement).classList).toContain('mat-drawer-opened');
  });
});
