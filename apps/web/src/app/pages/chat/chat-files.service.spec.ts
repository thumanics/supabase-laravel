import { TestBed } from '@angular/core/testing';
import { UploadQueueService } from '../../core/offline/upload-queue.service';
import { StorageClient, StorageError } from '../../core/storage-client';
import { ChatFilesService, safeFileName } from './chat-files.service';

describe('ChatFilesService', () => {
  let service: ChatFilesService;
  let bucket: { upload: jasmine.Spy; download: jasmine.Spy };
  let storage: { from: jasmine.Spy };

  beforeEach(() => {
    bucket = {
      upload: jasmine.createSpy('upload').and.resolveTo({ data: { path: 'x' }, error: null }),
      download: jasmine.createSpy('download')
    };
    storage = { from: jasmine.createSpy('from').and.returnValue(bucket) };
    // The upload queue sends online exactly as the storage client does (and keeps the file when the network is down).
    const queue = {
      upload: async (_bucket: string, path: string, file: File) => ({ queued: false, error: (await bucket.upload(path, file, {})).error })
    };
    TestBed.configureTestingModule({ providers: [{ provide: StorageClient, useValue: storage }, { provide: UploadQueueService, useValue: queue }] });
    service = TestBed.inject(ChatFilesService);
  });

  it('keeps a safe file name', () => {
    expect(safeFileName('Compte rendu (final).pdf')).toBe('Compte_rendu_final_.pdf');
    expect(safeFileName('../../etc/passwd')).toBe('etc_passwd');
    expect(safeFileName('???')).toBe('file');
  });

  it('uploads each file to the folder of the channel in the chat bucket', async () => {
    const file = new File(['hello'], 'Mes notes.txt', { type: 'text/plain' });

    const result = await service.upload('channel-1', [file]);

    const [path, body] = bucket.upload.calls.mostRecent().args;
    expect(path).toMatch(/^channel-1\/[0-9a-f-]{36}-Mes_notes\.txt$/);
    expect(body).toBe(file);
    expect(result).toEqual({ attachments: [{ bucket: 'chat-attachments', path, name: 'Mes notes.txt', size: 5, type: 'text/plain' }], error: null });
  });

  it('stops at the first refused upload and reports it', async () => {
    bucket.upload.and.returnValues(
      Promise.resolve({ data: { path: 'a' }, error: null }),
      Promise.resolve({ data: null, error: new StorageError('The object exceeds the size limit.', 413, 'too_large') })
    );
    const files = ['a.txt', 'b.txt', 'c.txt'].map((name) => new File(['x'], name));

    const result = await service.upload('channel-1', files);

    expect(bucket.upload).toHaveBeenCalledTimes(2);
    expect(result.attachments.length).toBe(1);
    expect(result.error).toBe('The object exceeds the size limit.');
  });

  it('reports a download the storage refuses', async () => {
    bucket.download.and.resolveTo({ data: null, error: new StorageError('Object not found', 404, 'not_found') });

    const failure = await service.download({ bucket: 'chat-attachments', path: 'c/x.txt', name: 'x.txt', size: 1, type: 'text/plain' });

    expect(storage.from).toHaveBeenCalledWith('chat-attachments');
    expect(bucket.download).toHaveBeenCalledWith('c/x.txt');
    expect(failure).toBe('Object not found');
  });
});
