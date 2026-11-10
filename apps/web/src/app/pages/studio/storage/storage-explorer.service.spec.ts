import { TestBed } from '@angular/core/testing';
import { provideHttpClient, withXhr } from '@angular/common/http';
import {
  HttpTestingController,
  provideHttpClientTesting
} from '@angular/common/http/testing';
import { STORAGE_URL } from 'src/app/core/storage-client';
import {
  EMPTY_FOLDER_PLACEHOLDER,
  ExplorerEntry,
  StorageExplorerService
} from './storage-explorer.service';

describe('StorageExplorerService', () => {
  const base = 'http://api.test/storage/v1';
  let service: StorageExplorerService;
  let http: HttpTestingController;

  const file = (name: string, mimetype = 'text/plain', size = 3) => ({
    name,
    id: 'id-' + name,
    owner: '42',
    updated_at: '2026-01-01T00:00:00Z',
    created_at: '2026-01-01T00:00:00Z',
    last_accessed_at: null,
    metadata: {
      eTag: '"x"',
      size,
      mimetype,
      cacheControl: 'max-age=3600',
      lastModified: '2026-01-01T00:00:00Z',
      contentLength: size,
      httpStatusCode: 200
    }
  });
  const folder = (name: string) => ({
    name,
    id: null,
    owner: null,
    updated_at: null,
    created_at: null,
    last_accessed_at: null,
    metadata: null
  });

  beforeEach(() => {
    TestBed.configureTestingModule({
      providers: [
        provideHttpClient(withXhr()),
        provideHttpClientTesting(),
        { provide: STORAGE_URL, useValue: base }
      ]
    });
    service = TestBed.inject(StorageExplorerService);
    http = TestBed.inject(HttpTestingController);
  });

  const manyFiles = (count: number): ExplorerEntry[] =>
    Array.from({ length: count }, (_, index) => ({
      name: `f${index}.txt`,
      path: `f${index}.txt`,
      isFolder: false,
      size: 1,
      mimeType: 'text/plain',
      updatedAt: null,
      createdAt: null,
      owner: '1',
      isImage: false
    }));

  /** Lets the promise chain between two HTTP calls run. */
  const settle = (): Promise<void> => new Promise((resolve) => setTimeout(resolve));

  afterEach(() => http.verify());

  describe('paths', () => {
    it('normalises prefixes and joins segments', () => {
      expect(service.normalizePrefix('/a//b/')).toBe('a/b');
      expect(service.normalizePrefix(undefined)).toBe('');
      expect(service.joinPath('', 'x.txt')).toBe('x.txt');
      expect(service.joinPath('a/b', '/c.txt')).toBe('a/b/c.txt');
      expect(service.parentPrefix('a/b/c')).toBe('a/b');
      expect(service.parentPrefix('a')).toBe('');
      expect(service.baseName('a/b/c.txt')).toBe('c.txt');
    });

    it('keeps the spaces of a segment: they are part of the object name', () => {
      expect(service.normalizePrefix('a/ b.txt')).toBe('a/ b.txt');
      expect(service.joinPath('a ', ' b.txt ')).toBe('a / b.txt ');
    });

    it('builds breadcrumbs from the root to the current prefix', () => {
      expect(service.breadcrumbs('docs/2026/q1')).toEqual([
        { label: '', prefix: '' },
        { label: 'docs', prefix: 'docs' },
        { label: '2026', prefix: 'docs/2026' },
        { label: 'q1', prefix: 'docs/2026/q1' }
      ]);
      expect(service.breadcrumbs('')).toEqual([{ label: '', prefix: '' }]);
    });

    it('rejects names that would change the folder level', () => {
      expect(service.isValidSegment('report.pdf')).toBeTrue();
      expect(service.isValidSegment('a/b')).toBeFalse();
      expect(service.isValidSegment('..')).toBeFalse();
      expect(service.isValidSegment('   ')).toBeFalse();
    });
  });

  describe('list', () => {
    it('lists one prefix level, hides the placeholder and maps rows to entries', async () => {
      const result = service.list('docs', '/reports/', {
        search: ' q ',
        sortBy: { column: 'updated_at', order: 'desc' }
      });

      const req = http.expectOne(`${base}/object/list/docs`);
      expect(req.request.method).toBe('POST');
      expect(req.request.body).toEqual(
        jasmine.objectContaining({
          prefix: 'reports',
          limit: 200,
          offset: 0,
          search: 'q',
          sortBy: { column: 'updated_at', order: 'desc' }
        })
      );
      req.flush([
        folder('2026'),
        file(EMPTY_FOLDER_PLACEHOLDER),
        file('q1.png', 'image/png', 10)
      ]);

      const { data, error } = await result;
      expect(error).toBeNull();
      expect(data!.map((entry) => entry.path)).toEqual([
        'reports/2026',
        'reports/q1.png'
      ]);
      expect(data![0]).toEqual(
        jasmine.objectContaining({ isFolder: true, size: null, owner: null })
      );
      expect(data![1]).toEqual(
        jasmine.objectContaining({
          isFolder: false,
          size: 10,
          mimeType: 'image/png',
          owner: '42',
          isImage: true
        })
      );
    });

    it('walks sub-folders recursively', async () => {
      const result = service.listRecursive('docs', 'a');

      http.expectOne(`${base}/object/list/docs`).flush([folder('sub'), file('x.txt')]);
      await settle();
      const sub = http.expectOne(`${base}/object/list/docs`);
      expect(sub.request.body).toEqual(jasmine.objectContaining({ prefix: 'a/sub' }));
      sub.flush([file('y.txt')]);

      expect((await result).data).toEqual(['a/x.txt', 'a/sub/y.txt']);
    });
  });

  describe('signed urls', () => {
    it('builds a signed download URL with the attachment flag', async () => {
      const result = service.downloadUrl('docs', 'reports/q 1.pdf', 120);

      const req = http.expectOne(`${base}/object/sign/docs/reports/q%201.pdf`);
      expect(req.request.body).toEqual({ expiresIn: 120, transform: undefined });
      req.flush({ signedURL: '/object/sign/docs/reports/q%201.pdf?token=abc' });

      expect((await result).data).toBe(
        `${base}/object/sign/docs/reports/q%201.pdf?token=abc&download=`
      );
    });

    it('builds a signed image preview URL with the transformation', async () => {
      const result = service.previewUrl('docs', 'photo.png', {
        width: 400,
        resize: 'contain'
      });

      const req = http.expectOne(`${base}/object/sign/docs/photo.png`);
      expect(req.request.body).toEqual({
        expiresIn: 300,
        transform: { width: 400, resize: 'contain' }
      });
      req.flush({ signedURL: '/render/image/sign/docs/photo.png?token=t&width=400' });

      expect((await result).data).toBe(
        `${base}/render/image/sign/docs/photo.png?token=t&width=400`
      );
    });
  });

  describe('writes', () => {
    it('creates a folder through the placeholder object', async () => {
      const result = service.createFolder('docs', 'reports', 'new folder');

      const req = http.expectOne(
        `${base}/object/docs/reports/new%20folder/${EMPTY_FOLDER_PLACEHOLDER}`
      );
      expect(req.request.method).toBe('POST');
      req.flush({ Id: 'id', Key: 'docs/reports/new folder/.emptyFolderPlaceholder' });

      expect((await result).error).toBeNull();
    });

    it('deletes the objects of a folder and the selected files in one call', async () => {
      const entries: ExplorerEntry[] = [
        { name: 'old', path: 'old', isFolder: true, size: null, mimeType: null, updatedAt: null, createdAt: null, owner: null, isImage: false },
        { name: 'a.txt', path: 'a.txt', isFolder: false, size: 1, mimeType: 'text/plain', updatedAt: null, createdAt: null, owner: '1', isImage: false }
      ];
      const result = service.remove('docs', entries);

      http.expectOne(`${base}/object/list/docs`).flush([file('b.txt'), file(EMPTY_FOLDER_PLACEHOLDER)]);
      await settle();
      const del = http.expectOne(`${base}/object/docs`);
      expect(del.request.method).toBe('DELETE');
      expect(del.request.body).toEqual({
        prefixes: ['old/b.txt', `old/${EMPTY_FOLDER_PLACEHOLDER}`, 'a.txt']
      });
      del.flush([{}, {}, {}]);

      expect((await result).data).toEqual({ deleted: 3 });
    });

    it('deletes more than 1000 objects in batches of 1000', async () => {
      const result = service.remove('docs', manyFiles(1001));

      const first = http.expectOne(`${base}/object/docs`);
      expect(first.request.body.prefixes.length).toBe(1000);
      first.flush(Array.from({ length: 1000 }, () => ({})));
      await settle();
      const second = http.expectOne(`${base}/object/docs`);
      expect(second.request.body).toEqual({ prefixes: ['f1000.txt'] });
      second.flush([{}]);

      expect((await result).data).toEqual({ deleted: 1001 });
    });

    it('stops deleting at the first batch that fails', async () => {
      const result = service.remove('docs', manyFiles(1001));

      http.expectOne(`${base}/object/docs`).flush(
        { statusCode: '403', error: 'unauthorized', message: 'no' },
        { status: 403, statusText: 'Forbidden' }
      );

      const { data, error } = await result;
      expect(data).toBeNull();
      expect(error?.statusCode).toBe(403);
    });

    it('refuses to move a folder onto or into itself', async () => {
      for (const target of ['a', '/a/', 'a/b']) {
        const { data, error } = await service.moveFolder('docs', 'a', target);

        expect(data).toBeNull();
        expect(error?.error).toBe('invalid_destination');
      }
    });

    it('tells how many objects were moved when a folder move fails midway', async () => {
      const result = service.moveFolder('docs', 'a', 'b');

      http.expectOne(`${base}/object/list/docs`).flush([file('x.txt'), file('y.txt')]);
      await settle();
      http.expectOne(`${base}/object/move`).flush({ message: 'Successfully moved' });
      await settle();
      http.expectOne(`${base}/object/move`).flush(
        { statusCode: '409', error: 'Duplicate', message: 'The resource already exists' },
        { status: 409, statusText: 'Conflict' }
      );

      const { error } = await result;
      expect(error?.error).toBe('Duplicate');
      expect(error?.message).toContain('1/2');
    });

    it('moves a folder object by object under the new prefix', async () => {
      const result = service.moveFolder('docs', 'a', 'b/c');

      http.expectOne(`${base}/object/list/docs`).flush([file('x.txt')]);
      await settle();
      const move = http.expectOne(`${base}/object/move`);
      expect(move.request.body).toEqual({
        bucketId: 'docs',
        sourceKey: 'a/x.txt',
        destinationKey: 'b/c/x.txt',
        destinationBucket: undefined
      });
      move.flush({ message: 'Successfully moved' });

      expect((await result).data).toEqual({ moved: 1 });
    });
  });

  describe('policies', () => {
    it('reads the catalog and filters the policies naming a bucket', async () => {
      const result = service.listPolicies();

      const req = http.expectOne(`${base}/admin/policies`);
      expect(req.request.method).toBe('GET');
      req.flush({
        tables: [{ name: 'storage_objects', rls_enabled: true, rls_forced: false }],
        policies: [
          { table: 'storage_objects', name: 'avatars_own_folder', command: 'insert', permissive: false, roles: ['authenticated'], using: null, with_check: "(bucket_id <> 'avatars'::text)" },
          { table: 'storage_objects', name: 'generic', command: 'select', permissive: true, roles: ['anon'], using: 'true', with_check: null }
        ]
      });

      const { data } = await result;
      expect(service.policiesMentioning(data!.policies, 'avatars').map((p) => p.name)).toEqual(['avatars_own_folder']);
      expect(service.policiesMentioning(data!.policies, 'docs')).toEqual([]);
    });

    it('keeps the generic policies for any bucket: they govern it too', () => {
      const policy = (name: string, table: string, using: string | null, with_check: string | null = null) => ({
        table,
        name,
        command: 'select',
        permissive: true,
        roles: ['authenticated'],
        using,
        with_check
      });
      const policies = [
        policy('avatars_only', 'storage_objects', "(bucket_id = 'avatars'::text)"),
        policy('two_buckets', 'storage_objects', null, "(bucket_id = ANY (ARRAY['avatars'::text, 'docs'::text]))"),
        policy('public_read', 'storage_objects', '(EXISTS ( SELECT 1 FROM storage_buckets b WHERE ((b.id = storage_objects.bucket_id) AND b.public)))'),
        policy('own', 'storage_objects', '(owner_id = auth.uid())'),
        policy('one_bucket_row', 'storage_buckets', "(id = 'avatars'::text)"),
        policy('public_buckets', 'storage_buckets', 'public')
      ];
      const names = (list: { name: string }[]): string[] => list.map((p) => p.name);

      expect(names(policies.filter((p) => service.appliesToAllBuckets(p)))).toEqual(['public_read', 'own', 'public_buckets']);
      expect(names(service.policiesFor(policies, 'docs'))).toEqual(['two_buckets', 'public_read', 'own', 'public_buckets']);
      expect(names(service.policiesFor(policies, 'avatars'))).toEqual([
        'avatars_only',
        'two_buckets',
        'public_read',
        'own',
        'one_bucket_row',
        'public_buckets'
      ]);
    });
  });
});
