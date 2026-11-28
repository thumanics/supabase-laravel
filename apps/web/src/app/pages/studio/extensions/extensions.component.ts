import { ChangeDetectionStrategy, Component, OnInit, computed, inject, signal } from '@angular/core';
import { FormControl, ReactiveFormsModule } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatInputModule } from '@angular/material/input';
import { MatSelectModule } from '@angular/material/select';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { PageToolbarComponent } from '../../../shared/page-toolbar/page-toolbar.component';
import { BranchSwitcherComponent } from '../branches/branch-switcher.component';
import { failureText } from '../database-objects/database-objects.http';
import { ExtensionsService, PgExtension } from './extensions.service';

/**
 * Studio › Database › Extensions (`/index/studio/extensions`,
 * administrators): the extensions the server offers, with the installed
 * version and schema. Enabling (into a schema picked from the API's list)
 * and disabling need the API to allow it (STUDIO_EXTENSION_WRITES), which
 * the screen learns from `meta.writable`. Follows the selected branch.
 */
@Component({
  selector: 'vex-studio-extensions',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    BranchSwitcherComponent,
    PageToolbarComponent,
    ReactiveFormsModule,
    MatButtonModule,
    MatFormFieldModule,
    MatInputModule,
    MatSelectModule,
    TranslateModule
  ],
  templateUrl: './extensions.component.html'
})
export class ExtensionsComponent implements OnInit {
  private readonly api = inject(ExtensionsService);
  private readonly translate = inject(TranslateService);

  protected readonly extensions = signal<PgExtension[]>([]);
  protected readonly writable = signal(false);
  protected readonly schemas = signal<string[]>([]);
  protected readonly loading = signal(false);
  protected readonly saving = signal(false);
  protected readonly failure = signal<string | null>(null);
  protected readonly installedOnly = signal(false);
  /** The extension whose disabling waits for its confirmation. */
  protected readonly confirming = signal<string | null>(null);
  protected readonly search = new FormControl('', { nonNullable: true });
  protected readonly schema = new FormControl('public', { nonNullable: true });
  private readonly term = signal('');

  protected readonly shown = computed(() => {
    const needle = this.term().trim().toLowerCase();
    return this.extensions().filter(
      (entry) => (!this.installedOnly() || entry.installed) && (needle === '' || entry.name.toLowerCase().includes(needle))
    );
  });

  constructor() {
    this.search.valueChanges.subscribe((value) => this.term.set(value));
  }

  ngOnInit(): void {
    void this.load();
  }

  protected async load(): Promise<void> {
    this.loading.set(true);
    const { data, error } = await this.api.list();
    this.loading.set(false);
    this.failure.set(error ? failureText(error, (key) => this.translate.instant(key)) : null);
    if (data) {
      this.extensions.set(data.data);
      this.writable.set(data.meta.writable);
      this.schemas.set(data.meta.schemas);
      if (!data.meta.schemas.includes(this.schema.value)) {
        this.schema.setValue(data.meta.default_schema);
      }
    }
  }

  protected async enable(extension: PgExtension): Promise<void> {
    await this.write(this.api.enable(extension.name, this.schema.value));
  }

  protected async disable(extension: PgExtension): Promise<void> {
    if (this.confirming() !== extension.name) {
      this.confirming.set(extension.name);
      return;
    }
    this.confirming.set(null);
    await this.write(this.api.disable(extension.name));
  }

  private async write(request: ReturnType<ExtensionsService['enable']>): Promise<void> {
    this.saving.set(true);
    const { error } = await request;
    this.saving.set(false);
    const message = error ? failureText(error, (key) => this.translate.instant(key)) : null;
    await this.load();
    this.failure.set(message);
  }
}
