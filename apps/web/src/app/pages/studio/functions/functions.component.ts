import { ChangeDetectionStrategy, Component, OnInit, computed, inject, signal } from '@angular/core';
import { FormControl, ReactiveFormsModule, Validators } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatIconModule } from '@angular/material/icon';
import { MatInputModule } from '@angular/material/input';
import { MatTooltipModule } from '@angular/material/tooltip';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { PageToolbarComponent } from '../../../shared/page-toolbar/page-toolbar.component';
import { BranchSwitcherComponent } from '../branches/branch-switcher.component';
import { failureText } from '../database-objects/database-objects.http';
import { FUNCTION_TEMPLATE, FunctionsService, PgFunction } from './functions.service';

/**
 * Studio › Database › Functions (`/index/studio/functions`, administrators):
 * the functions and procedures of the schemas that are not the platform's,
 * with their definition. Creating (the text of one CREATE FUNCTION or
 * PROCEDURE statement) and dropping need the API to allow it
 * (STUDIO_FUNCTION_WRITES), which the screen learns from `meta.writable`.
 * The API validates and runs the statement; nothing is decided here.
 */
@Component({
  selector: 'vex-studio-functions',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    BranchSwitcherComponent,
    PageToolbarComponent,
    ReactiveFormsModule,
    MatButtonModule,
    MatFormFieldModule,
    MatIconModule,
    MatInputModule,
    MatTooltipModule,
    TranslateModule
  ],
  templateUrl: './functions.component.html'
})
export class FunctionsComponent implements OnInit {
  private readonly api = inject(FunctionsService);
  private readonly translate = inject(TranslateService);

  protected readonly functions = signal<PgFunction[]>([]);
  protected readonly writable = signal(false);
  protected readonly loading = signal(false);
  protected readonly saving = signal(false);
  protected readonly failure = signal<string | null>(null);
  protected readonly adding = signal(false);
  /** The function whose definition is shown. */
  protected readonly selected = signal<PgFunction | null>(null);
  protected readonly confirming = signal<number | null>(null);
  protected readonly search = new FormControl('', { nonNullable: true });
  protected readonly query = new FormControl(FUNCTION_TEMPLATE, { nonNullable: true, validators: [Validators.required, Validators.maxLength(20000)] });
  private readonly term = signal('');

  protected readonly shown = computed(() => {
    const needle = this.term().trim().toLowerCase();
    return this.functions().filter((entry) => needle === '' || `${entry.schema}.${entry.name}`.toLowerCase().includes(needle));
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
      this.functions.set(data.data);
      this.writable.set(data.meta.writable);
      const current = this.selected();
      if (current !== null && !data.data.some((entry) => entry.id === current.id)) {
        this.selected.set(null);
      }
    }
  }

  protected startAdd(): void {
    this.query.setValue(FUNCTION_TEMPLATE);
    this.adding.set(!this.adding());
  }

  protected async show(entry: PgFunction): Promise<void> {
    const { data, error } = await this.api.definition(entry.id);
    this.failure.set(error ? failureText(error, (key) => this.translate.instant(key)) : null);
    if (data) {
      this.selected.set(data);
    }
  }

  protected async create(): Promise<void> {
    if (this.query.invalid || this.saving()) {
      return;
    }
    this.saving.set(true);
    const { error } = await this.api.create(this.query.value);
    this.saving.set(false);
    const message = error ? failureText(error, (key) => this.translate.instant(key)) : null;
    if (!error) {
      this.adding.set(false);
    }
    await this.load();
    this.failure.set(message);
  }

  protected async drop(entry: PgFunction): Promise<void> {
    if (this.confirming() !== entry.id) {
      this.confirming.set(entry.id);
      return;
    }
    this.confirming.set(null);
    this.saving.set(true);
    const { error } = await this.api.drop(entry.id);
    this.saving.set(false);
    const message = error ? failureText(error, (key) => this.translate.instant(key)) : null;
    await this.load();
    this.failure.set(message);
  }
}
