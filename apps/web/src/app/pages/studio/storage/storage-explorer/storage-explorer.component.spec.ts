import { importProvidersFrom } from '@angular/core';
import { ComponentFixture, TestBed, fakeAsync, tick } from '@angular/core/testing';
import { MatDialog } from '@angular/material/dialog';
import { ActivatedRoute, Router, convertToParamMap, provideRouter } from '@angular/router';
import { MatIconTestingModule } from '@angular/material/icon/testing';
import { TranslateModule } from '@ngx-translate/core';
import { BehaviorSubject, of } from 'rxjs';
import { Bucket, StorageError } from 'src/app/core/storage-client';
import { ExplorerEntry, StorageExplorerService } from '../storage-explorer.service';
import { StorageExplorerComponent } from './storage-explorer.component';
import { providePageToolbarTesting } from '../../../../shared/page-toolbar/page-toolbar.testing';

describe('StorageExplorerComponent', () => {
  let fixture: ComponentFixture<StorageExplorerComponent>;
  let component: StorageExplorerComponent;
  let explorer: StorageExplorerService;
  let list: jasmine.Spy;
  let dialog: jasmine.SpyObj<MatDialog>;
  const query = new BehaviorSubject(convertToParamMap({}));

  const entry = (name: string, isFolder = false, prefix = ''): ExplorerEntry => ({
    name,
    path: prefix === '' ? name : `${prefix}/${name}`,
    isFolder,
    size: isFolder ? null : 3,
    mimeType: isFolder ? null : 'text/plain',
    updatedAt: null,
    createdAt: null,
    owner: isFolder ? null : '7',
    isImage: false
  });

  beforeEach(async () => {
    query.next(convertToParamMap({}));
    dialog = jasmine.createSpyObj<MatDialog>('MatDialog', ['open']);

    await TestBed.configureTestingModule({
      imports: [StorageExplorerComponent, MatIconTestingModule],
      providers: [
        ...providePageToolbarTesting(),
        importProvidersFrom(TranslateModule.forRoot()),
        provideRouter([]),
        {
          provide: ActivatedRoute,
          useValue: {
            paramMap: of(convertToParamMap({ bucket: 'docs' })),
            queryParamMap: query.asObservable()
          }
        }
      ]
    })
      .overrideProvider(MatDialog, { useValue: dialog })
      .compileComponents();

    explorer = TestBed.inject(StorageExplorerService);
    list = spyOn(explorer, 'list').and.resolveTo({
      data: [entry('reports', true), entry('readme.txt')],
      error: null
    });

    spyOn(explorer, 'listBuckets').and.resolveTo({
      data: [
        { id: 'docs', public: false },
        { id: 'avatars', public: true }
      ] as Bucket[],
      error: null
    });

    fixture = TestBed.createComponent(StorageExplorerComponent);
    component = fixture.componentInstance;
    fixture.detectChanges();
    await fixture.whenStable();
  });

  it('lists the root of the bucket of the route', () => {
    expect(component.bucket()).toBe('docs');
    expect(component.prefix()).toBe('');
    expect(list).toHaveBeenCalledWith(
      'docs',
      '',
      jasmine.objectContaining({ offset: 0, sortBy: { column: 'name', order: 'asc' } })
    );
    expect(component.entries().map((row) => row.name)).toEqual(['reports', 'readme.txt']);
    expect(component.crumbs()).toEqual([{ label: '', prefix: '' }]);
  });

  it('follows the prefix of the URL and rebuilds the breadcrumb', async () => {
    query.next(convertToParamMap({ prefix: '/reports/2026/' }));
    await fixture.whenStable();

    expect(component.prefix()).toBe('reports/2026');
    expect(list.calls.mostRecent().args.slice(0, 2)).toEqual(['docs', 'reports/2026']);
    expect(component.crumbs().map((crumb) => crumb.prefix)).toEqual(['', 'reports', 'reports/2026']);
  });

  it('opens a folder by writing its prefix in the query string', () => {
    const navigate = spyOn(TestBed.inject(Router), 'navigate').and.resolveTo(true);

    component.open(entry('reports', true));
    expect(navigate.calls.mostRecent().args[1]?.queryParams).toEqual({ prefix: 'reports' });

    void component.goTo('');
    expect(navigate.calls.mostRecent().args[1]?.queryParams).toEqual({ prefix: null });
  });

  it('sorts on the server and falls back to the name for unknown columns', async () => {
    component.onSort({ active: 'updated_at', direction: 'desc' });
    await fixture.whenStable();
    expect(list.calls.mostRecent().args[2].sortBy).toEqual({ column: 'updated_at', order: 'desc' });

    component.onSort({ active: 'size', direction: 'asc' });
    await fixture.whenStable();
    expect(list.calls.mostRecent().args[2].sortBy).toEqual({ column: 'name', order: 'asc' });
  });

  it('searches by prefix after the debounce', fakeAsync(() => {
    component.searchCtrl.setValue('rea');
    tick(300);

    expect(list.calls.mostRecent().args[2].search).toBe('rea');
  }));

  it('selects rows and clears the selection on reload', async () => {
    const [folder, file] = component.entries();

    component.toggle(file);
    expect(component.selected()).toEqual([file]);
    expect(component.allSelected()).toBeFalse();

    component.toggleAll();
    expect(component.selected()).toEqual([folder, file]);

    await component.reload();
    expect(component.selected()).toEqual([]);
  });

  it('uploads into the current prefix and reports failures per file', async () => {
    query.next(convertToParamMap({ prefix: 'reports' }));
    await fixture.whenStable();

    const upload = spyOn(explorer, 'upload').and.returnValues(
      Promise.resolve({ data: { path: 'reports/a.txt' }, error: null }),
      Promise.resolve({
        data: null,
        error: new StorageError('The resource already exists', 409, 'Duplicate')
      })
    );

    await component.uploadFiles([new File(['a'], 'a.txt'), new File(['b'], 'b.txt')]);

    expect(upload.calls.allArgs().map((args) => args.slice(0, 2))).toEqual([
      ['docs', 'reports/a.txt'],
      ['docs', 'reports/b.txt']
    ]);
    expect(component.uploads().map((item) => [item.name, item.done, item.error !== ''])).toEqual([
      ['a.txt', true, false],
      ['b.txt', true, true]
    ]);

    component.clearUploads();
    expect(component.uploads()).toEqual([]);
  });

  it('keeps reporting on the right file after finished uploads were cleared', async () => {
    let finishSecond: (result: { data: { path: string }; error: null }) => void = () => undefined;
    spyOn(explorer, 'upload').and.returnValues(
      Promise.resolve({ data: { path: 'a.txt' }, error: null }),
      new Promise((resolve) => (finishSecond = resolve))
    );

    const running = component.uploadFiles([new File(['a'], 'a.txt'), new File(['b'], 'b.txt')]);
    await new Promise((resolve) => setTimeout(resolve));
    expect(component.uploads().map((item) => item.done)).toEqual([true, false]);

    component.clearUploads();
    expect(component.uploads().map((item) => item.name)).toEqual(['b.txt']);

    finishSecond({ data: { path: 'b.txt' }, error: null });
    await running;

    expect(component.uploads().map((item) => [item.name, item.done])).toEqual([['b.txt', true]]);
  });

  it('deletes the selection only after confirmation', async () => {
    const remove = spyOn(explorer, 'remove').and.resolveTo({ data: { deleted: 1 }, error: null });
    const file = component.entries()[1];

    dialog.open.and.returnValue({ afterClosed: () => of(false) } as never);
    await component.remove([file]);
    expect(remove).not.toHaveBeenCalled();

    dialog.open.and.returnValue({ afterClosed: () => of(true) } as never);
    await component.remove([file]);
    expect(remove).toHaveBeenCalledOnceWith('docs', [file]);
  });

  it('renames a file inside its folder and a folder object by object', async () => {
    const move = spyOn(explorer, 'move').and.resolveTo({ data: { message: 'ok' }, error: null });
    const moveFolder = spyOn(explorer, 'moveFolder').and.resolveTo({ data: { moved: 2 }, error: null });

    dialog.open.and.returnValue({ afterClosed: () => of('notes.txt') } as never);
    await component.rename(component.entries()[1]);
    expect(move).toHaveBeenCalledOnceWith('docs', 'readme.txt', 'notes.txt');

    dialog.open.and.returnValue({ afterClosed: () => of('archive') } as never);
    await component.rename(component.entries()[0]);
    expect(moveFolder).toHaveBeenCalledOnceWith('docs', 'reports', 'archive');
  });

  it('lists the buckets in the left column, the open one marked', () => {
    fixture.detectChanges();
    const items = Array.from(
      (fixture.nativeElement as HTMLElement).querySelectorAll<HTMLElement>('.storage-bucket')
    );

    expect(items.map((item) => item.querySelector('span')?.textContent?.trim())).toEqual(['docs', 'avatars']);
    expect(items[0].classList).toContain('is-active');
    expect(items[1].classList).not.toContain('is-active');
  });

  it('shows a clicked file in the detail panel and closes it on reload', async () => {
    const host = fixture.nativeElement as HTMLElement;
    fixture.detectChanges();
    expect(host.querySelector('.storage-detail')).toBeNull();

    component.show(entry('readme.txt'));
    fixture.detectChanges();

    expect(component.detail()?.path).toBe('readme.txt');
    expect(host.querySelector('.storage-detail .sp-panel__title')?.textContent).toContain('readme.txt');
    expect(host.querySelector('.storage-detail')?.textContent).toContain('text/plain');

    const download = spyOn(component, 'download').and.resolveTo();
    host.querySelector<HTMLButtonElement>('.storage-download')?.click();
    expect(download).toHaveBeenCalledOnceWith(jasmine.objectContaining({ path: 'readme.txt' }));

    await component.reload();
    expect(component.detail()).toBeNull();
  });

  it('opens a folder instead of the detail panel', () => {
    const navigate = spyOn(TestBed.inject(Router), 'navigate').and.resolveTo(true);

    component.show(entry('reports', true));

    expect(component.detail()).toBeNull();
    expect(navigate.calls.mostRecent().args[1]?.queryParams).toEqual({ prefix: 'reports' });
  });

  it('copies the signed link of a file', async () => {
    spyOn(explorer, 'downloadUrl').and.resolveTo({ data: 'https://signed.test/readme', error: null });
    const write = spyOn(navigator.clipboard, 'writeText').and.resolveTo();

    await component.copyLink(entry('readme.txt'));

    expect(write).toHaveBeenCalledOnceWith('https://signed.test/readme');
  });

  it('proposes a copy name next to the source', () => {
    expect(component.copyName('a/photo.png')).toBe('a/photo-copy.png');
    expect(component.copyName('LICENSE')).toBe('LICENSE-copy');
  });

  it('filters the folder: recent files first, shared ones only in a public bucket', () => {
    const day = 24 * 60 * 60 * 1000;
    const entry = (name: string, isFolder: boolean, ageInDays: number) => ({
      name,
      path: name,
      isFolder,
      size: isFolder ? null : 10,
      mimeType: isFolder ? null : 'text/plain',
      updatedAt: new Date(Date.now() - ageInDays * day).toISOString(),
      createdAt: null,
      owner: null,
      isImage: false
    });
    component.entries.set([entry('old.txt', false, 30), entry('folder', true, 1), entry('yesterday.txt', false, 1), entry('today.txt', false, 0)]);
    component.bucket.set('docs');

    expect(component.shown().length).toBe(4);

    component.filter.set('recent');
    expect(component.shown().map((item) => item.name)).toEqual(['today.txt', 'yesterday.txt']);

    component.filter.set('shared');
    component.buckets.set([{ id: 'docs', public: false } as never]);
    expect(component.shown()).toEqual([]);
    component.buckets.set([{ id: 'docs', public: true } as never]);
    expect(component.shown().map((item) => item.name)).toEqual(['old.txt', 'yesterday.txt', 'today.txt']);
  });
});
