import { ChangeDetectionStrategy, Component, OnInit, computed, inject, signal } from '@angular/core';
import { FormControl, ReactiveFormsModule, Validators } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatIconModule } from '@angular/material/icon';
import { MatInputModule } from '@angular/material/input';
import { MatSelectModule } from '@angular/material/select';
import { MatSlideToggleModule } from '@angular/material/slide-toggle';
import { MatTooltipModule } from '@angular/material/tooltip';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { PageToolbarComponent } from '../../../shared/page-toolbar/page-toolbar.component';
import { failureText } from '../database-objects/database-objects.http';
import {
  EDGE_FUNCTION_TEMPLATE,
  EdgeFunction,
  EdgeFunctionAnswer,
  EdgeFunctionSource,
  EdgeFunctionsMeta,
  FunctionsEdgeService
} from './functions-edge.service';

/** Same rule as the API (EdgeFunction::SLUG_PATTERN): `main` is refused there too. */
const SLUG = /^[A-Za-z0-9][A-Za-z0-9_-]{0,62}$/;
/** A relative path of plain names (EdgeFunctionStore::safePath). */
const PATH = /^([A-Za-z0-9_][A-Za-z0-9_.-]{0,99}\/)*[A-Za-z0-9_][A-Za-z0-9_.-]{0,99}$/;

/**
 * Studio › Edge Functions (`/index/studio/functions-edge`, administrators):
 * the TypeScript functions served under /functions/v1/<name> by the edge
 * runtime. Not Studio › Functions, the SQL functions of the database.
 *
 * The editor holds the files of one function (index.ts and any other), a
 * deployment sends them all; verify_jwt and the status change without a
 * deployment; the test call sends a request through the API and shows the
 * answer. The API validates everything (names, paths, sizes) and asks for a
 * recent authentication on each write; nothing is decided here.
 */
@Component({
  selector: 'vex-studio-functions-edge',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    PageToolbarComponent,
    ReactiveFormsModule,
    MatButtonModule,
    MatFormFieldModule,
    MatIconModule,
    MatInputModule,
    MatSelectModule,
    MatSlideToggleModule,
    MatTooltipModule,
    TranslateModule
  ],
  templateUrl: './functions-edge.component.html'
})
export class FunctionsEdgeComponent implements OnInit {
  private readonly api = inject(FunctionsEdgeService);
  private readonly translate = inject(TranslateService);

  protected readonly functions = signal<EdgeFunction[]>([]);
  protected readonly meta = signal<EdgeFunctionsMeta | null>(null);
  protected readonly loading = signal(false);
  protected readonly saving = signal(false);
  protected readonly failure = signal<string | null>(null);
  protected readonly notice = signal<string | null>(null);
  protected readonly confirming = signal<string | null>(null);

  /** The function in the editor: null for a new one; the editor is closed when `editing` is false. */
  protected readonly editing = signal(false);
  protected readonly current = signal<EdgeFunction | null>(null);
  protected readonly files = signal<EdgeFunctionSource[]>([]);
  protected readonly selectedPath = signal('index.ts');

  protected readonly slug = new FormControl('', { nonNullable: true, validators: [Validators.required, Validators.pattern(SLUG)] });
  protected readonly name = new FormControl('', { nonNullable: true, validators: [Validators.maxLength(120)] });
  protected readonly verifyJwt = new FormControl(true, { nonNullable: true });
  protected readonly code = new FormControl('', { nonNullable: true });
  protected readonly newPath = new FormControl('', { nonNullable: true, validators: [Validators.pattern(PATH)] });

  protected readonly invokeMethod = new FormControl('POST', { nonNullable: true });
  protected readonly invokePath = new FormControl('', { nonNullable: true });
  protected readonly invokeBody = new FormControl('{\n  "name": "Functions"\n}', { nonNullable: true });
  protected readonly invoking = signal(false);
  protected readonly answer = signal<EdgeFunctionAnswer | null>(null);
  protected readonly methods = ['POST', 'GET', 'PUT', 'PATCH', 'DELETE'];

  protected readonly enabled = computed(() => this.meta()?.enabled ?? false);

  ngOnInit(): void {
    void this.load();
  }

  protected async load(): Promise<void> {
    this.loading.set(true);
    const { data, error } = await this.api.list();
    this.loading.set(false);
    this.failure.set(error ? this.text(error) : null);
    if (data) {
      this.functions.set(data.data);
      this.meta.set(data.meta);
    }
  }

  protected startNew(): void {
    this.current.set(null);
    this.slug.enable();
    this.slug.setValue('');
    this.name.setValue('');
    this.verifyJwt.setValue(true);
    this.files.set([{ path: 'index.ts', content: EDGE_FUNCTION_TEMPLATE }]);
    this.display('index.ts');
    this.answer.set(null);
    this.notice.set(null);
    this.editing.set(true);
  }

  protected async open(entry: EdgeFunction): Promise<void> {
    const { data, error } = await this.api.show(entry.slug);
    this.failure.set(error ? this.text(error) : null);
    if (!data) {
      return;
    }
    this.current.set(data);
    this.slug.setValue(data.slug);
    this.slug.disable();
    this.name.setValue(data.name);
    this.verifyJwt.setValue(data.verify_jwt);
    this.files.set(data.sources.length > 0 ? data.sources.map((file) => ({ ...file })) : [{ path: data.entrypoint, content: '' }]);
    this.display(data.sources.some((file) => file.path === data.entrypoint) ? data.entrypoint : (this.files()[0]?.path ?? 'index.ts'));
    this.answer.set(null);
    this.notice.set(data.sources_missing ? this.translate.instant('studio_functions_edge.sources_missing') : null);
    this.editing.set(true);
  }

  protected close(): void {
    this.editing.set(false);
    this.current.set(null);
    this.answer.set(null);
  }

  /** Shows another file in the editor, keeping what was typed in the previous one. */
  protected select(path: string): void {
    this.keep();
    this.display(path);
  }

  protected addFile(): void {
    const path = this.newPath.value.trim();
    if (path === '' || this.newPath.invalid || this.files().some((file) => file.path.toLowerCase() === path.toLowerCase())) {
      return;
    }
    this.keep();
    this.files.update((files) => [...files, { path, content: '' }]);
    this.newPath.setValue('');
    this.select(path);
  }

  protected removeFile(path: string): void {
    if (path === this.entrypoint()) {
      return;
    }
    this.files.update((files) => files.filter((file) => file.path !== path));
    if (this.selectedPath() === path) {
      this.display(this.entrypoint());
    }
  }

  protected entrypoint(): string {
    return this.current()?.entrypoint ?? 'index.ts';
  }

  protected async deploy(): Promise<void> {
    this.keep();
    if (this.slug.invalid || this.saving()) {
      this.slug.markAsTouched();
      return;
    }
    this.saving.set(true);
    const { data, error } = await this.api.deploy({
      slug: this.slug.getRawValue(),
      name: this.name.value.trim() || null,
      verify_jwt: this.verifyJwt.value,
      entrypoint: this.entrypoint(),
      files: this.files()
    });
    this.saving.set(false);
    if (error) {
      this.failure.set(this.text(error));
      return;
    }
    this.failure.set(null);
    if (data) {
      this.current.set(data);
      this.slug.disable();
      this.notice.set(this.translate.instant('studio_functions_edge.deployed', { version: data.version }));
    }
    await this.load();
  }

  protected async toggleVerify(entry: EdgeFunction): Promise<void> {
    await this.change(entry, { verify_jwt: !entry.verify_jwt });
  }

  protected async toggleStatus(entry: EdgeFunction): Promise<void> {
    await this.change(entry, { status: entry.status === 'ACTIVE' ? 'INACTIVE' : 'ACTIVE' });
  }

  protected async remove(entry: EdgeFunction): Promise<void> {
    if (this.confirming() !== entry.slug) {
      this.confirming.set(entry.slug);
      return;
    }
    this.confirming.set(null);
    this.saving.set(true);
    const { error } = await this.api.remove(entry.slug);
    this.saving.set(false);
    const message = error ? this.text(error) : null;
    if (!error && this.current()?.slug === entry.slug) {
      this.close();
    }
    await this.load();
    this.failure.set(message);
  }

  protected async invoke(): Promise<void> {
    const slug = this.current()?.slug;
    if (!slug || this.invoking()) {
      return;
    }
    this.invoking.set(true);
    const method = this.invokeMethod.value;
    const body = method === 'GET' ? null : this.invokeBody.value;
    const { data, error } = await this.api.invoke(slug, {
      method,
      path: this.invokePath.value.trim(),
      headers: body !== null && body.trim().startsWith('{') ? { 'Content-Type': 'application/json' } : {},
      body
    });
    this.invoking.set(false);
    this.failure.set(error ? this.text(error) : null);
    this.answer.set(data);
  }

  protected pretty(answer: EdgeFunctionAnswer): string {
    if (!(answer.headers['content-type'] ?? '').includes('json')) {
      return answer.body;
    }
    try {
      return JSON.stringify(JSON.parse(answer.body), null, 2);
    } catch {
      return answer.body;
    }
  }

  private async change(entry: EdgeFunction, settings: { verify_jwt?: boolean; status?: 'ACTIVE' | 'INACTIVE' }): Promise<void> {
    this.saving.set(true);
    const { data, error } = await this.api.update(entry.slug, settings);
    this.saving.set(false);
    if (data && this.current()?.slug === data.slug) {
      this.current.set(data);
      this.verifyJwt.setValue(data.verify_jwt);
    }
    const message = error ? this.text(error) : null;
    await this.load();
    this.failure.set(message);
  }

  private display(path: string): void {
    this.selectedPath.set(path);
    this.code.setValue(this.files().find((file) => file.path === path)?.content ?? '');
  }

  /** Writes what the editor shows back into the file it belongs to. */
  private keep(): void {
    const path = this.selectedPath();
    const content = this.code.value;
    this.files.update((files) => files.map((file) => (file.path === path ? { ...file, content } : file)));
  }

  private text(error: Parameters<typeof failureText>[0]): string {
    return failureText(error, (key) => this.translate.instant(key));
  }
}
