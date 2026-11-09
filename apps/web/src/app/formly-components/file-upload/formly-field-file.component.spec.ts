import { Component, ChangeDetectionStrategy } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { FormGroup, ReactiveFormsModule } from '@angular/forms';
import { NoopAnimationsModule } from '@angular/platform-browser/animations';
import { FormlyFieldConfig, FormlyModule } from '@ngx-formly/core';
import { TranslateModule } from '@ngx-translate/core';
import { FilePond } from 'filepond';
import { StorageClient } from 'src/app/core/storage-client';
import {
  FormlyFieldFileComponent,
  StorageObjectRef
} from './formly-field-file.component';

interface Deferred<T> {
  promise: Promise<T>;
  resolve: (value: T) => void;
}

function deferred<T>(): Deferred<T> {
  let resolve!: (value: T) => void;
  const promise = new Promise<T>((done) => (resolve = done));

  return { promise, resolve };
}

const ref = (path: string, bucket = 'docs'): StorageObjectRef => ({
  bucket,
  path,
  name: path,
  size: 3,
  type: 'text/plain'
});

@Component({
  imports: [ReactiveFormsModule, FormlyModule],
  changeDetection: ChangeDetectionStrategy.Eager,
  template: `<form [formGroup]="form">
    <formly-form [form]="form" [fields]="fields" [model]="model"></formly-form>
  </form>`
})
class HostComponent {
  form: FormGroup = new FormGroup({});
  model: Record<string, unknown> = {};
  fields: FormlyFieldConfig[] = [];
}

/**
 * Storage mode of the Formly `file` field, with a real FilePond and a fake
 * StorageClient. FilePond runs its queued actions (uploads...) once its view
 * rests, hence the polling.
 */
describe('FormlyFieldFileComponent (storage mode)', () => {
  let fixture: ComponentFixture<HostComponent>;
  let host: HostComponent;
  let uploads: Map<string, Deferred<{ data: unknown; error: null }>>;
  let signals: AbortSignal[];

  const api = {
    upload: (path: string, _file: Blob, options: { signal?: AbortSignal }) => {
      const pending = deferred<{ data: unknown; error: null }>();
      uploads.set(path.replace(/^.*?-(?=[^-]*$)/, ''), pending);
      if (options.signal) {
        signals.push(options.signal);
      }
      return pending.promise;
    },
    uploadResumable: () => Promise.resolve({ data: null, error: null }),
    remove: () => Promise.resolve({ data: [], error: null }),
    download: () =>
      Promise.resolve({
        data: new Blob(['abc'], { type: 'text/plain' }),
        error: null
      })
  };

  async function waitFor(
    condition: () => boolean,
    timeout = 5000
  ): Promise<void> {
    const start = Date.now();
    while (!condition()) {
      if (Date.now() - start > timeout) {
        throw new Error('condition not met in time');
      }
      await new Promise((resolve) => setTimeout(resolve, 25));
      fixture.detectChanges();
    }
  }

  const field = (): FormlyFieldFileComponent =>
    fixture.debugElement.query(
      (el) => el.componentInstance instanceof FormlyFieldFileComponent
    ).componentInstance as FormlyFieldFileComponent;

  const pond = (): FilePond => field().pondComponent()?.['pond'] as FilePond;

  const value = (): unknown => host.form.get('files')?.value;
  const sources = (): unknown[] =>
    pond()
      .getFiles()
      .map((item) => item.source);
  const names = (): string[] =>
    ((value() as StorageObjectRef[] | null) ?? []).map((item) => item.name);

  async function create(initial: unknown): Promise<void> {
    host.model = { files: initial };
    host.fields = [
      {
        key: 'files',
        type: 'file',
        props: {
          multiple: true,
          accept: ['text/plain'],
          storage: { bucket: 'docs' }
        }
      }
    ];
    fixture.detectChanges();
    await waitFor(() => !!pond());
  }

  beforeEach(() => {
    uploads = new Map();
    signals = [];

    TestBed.configureTestingModule({
      imports: [
        HostComponent,
        NoopAnimationsModule,
        TranslateModule.forRoot(),
        FormlyModule.forRoot({
          types: [{ name: 'file', component: FormlyFieldFileComponent }]
        })
      ],
      providers: [{ provide: StorageClient, useValue: { from: () => api } }]
    });

    fixture = TestBed.createComponent(HostComponent);
    host = fixture.componentInstance;
  });

  it('shows the references of the initial value', async () => {
    await create([ref('a.txt'), ref('b.txt')]);

    await waitFor(() => sources().length === 2);
    expect(sources()).toEqual(['a.txt', 'b.txt']);
  });

  it('shows a value set after the field was created', async () => {
    await create(null);
    expect(sources()).toEqual([]);

    host.form.get('files')?.setValue([ref('a.txt'), ref('b.txt')]);
    await waitFor(() => sources().length === 2);
    expect(sources()).toEqual(['a.txt', 'b.txt']);

    host.form.get('files')?.setValue([ref('b.txt')]);
    await waitFor(() => sources().length === 1);
    expect(sources()).toEqual(['b.txt']);
    expect(value()).toEqual([ref('b.txt')]);
  });

  it('keeps the references to another bucket when its own references change', async () => {
    const other = ref('elsewhere.png', 'avatars');
    await create([other, ref('a.txt'), ref('b.txt')]);
    await waitFor(() => sources().length === 2);

    pond().removeFile(pond().getFiles()[0].id);
    await waitFor(() => (value() as unknown[]).length === 2);

    expect(value()).toEqual([other, ref('b.txt')]);
  });

  it('orders the references like the pond, not like the end of the uploads', async () => {
    await create([]);

    void pond().addFile(new File(['one'], 'first.txt', { type: 'text/plain' }));
    void pond().addFile(
      new File(['two'], 'second.txt', { type: 'text/plain' })
    );
    await waitFor(() => uploads.size === 2);
    const shown = pond()
      .getFiles()
      .map((item) => item.filename);

    // The file shown last finishes first.
    uploads.get(shown[1])?.resolve({ data: {}, error: null });
    await waitFor(() => names().length === 1);
    uploads.get(shown[0])?.resolve({ data: {}, error: null });
    await waitFor(() => names().length === 2);

    expect(names()).toEqual(shown);

    // Drag and drop in the pond (moveFile + the `reorderfiles` event a drag fires): the value follows.
    pond().moveFile(pond().getFiles()[1], 0);
    field().onReorderFiles();
    expect(names()).toEqual([shown[1], shown[0]]);
  });

  it('aborts the request when the upload is cancelled', async () => {
    await create([]);

    const item = await pond().addFile(
      new File(['one'], 'first.txt', { type: 'text/plain' })
    );
    await waitFor(() => signals.length === 1);

    // The cancel button of FilePond while the file is uploading.
    item.abortProcessing();
    await waitFor(() => signals[0].aborted);

    expect(value()).toEqual([]);
  });
});
