import { ChangeDetectionStrategy, Component, OnInit, inject, signal } from '@angular/core';
import { FormControl, FormGroup, ReactiveFormsModule, Validators } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatIconModule } from '@angular/material/icon';
import { MatInputModule } from '@angular/material/input';
import { MatSlideToggleModule } from '@angular/material/slide-toggle';
import { MatTooltipModule } from '@angular/material/tooltip';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { PageToolbarComponent } from '../../../shared/page-toolbar/page-toolbar.component';
import { failureText } from '../database-objects/database-objects.http';
import { PgRole, RoleInput, RolesService } from './roles.service';

/**
 * Studio › Database › Roles (`/index/studio/roles`, administrators): the
 * roles of the cluster. Reading is always possible; creating, altering
 * and dropping a role need the API to allow it (STUDIO_ROLE_WRITES), which
 * the screen learns from `meta.writable`. A role the API protects
 * (`protected_reason`) has no action. The API validates and runs the
 * statement; nothing is decided here.
 */
@Component({
  selector: 'vex-studio-roles',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    PageToolbarComponent,
    ReactiveFormsModule,
    MatButtonModule,
    MatFormFieldModule,
    MatIconModule,
    MatInputModule,
    MatSlideToggleModule,
    MatTooltipModule,
    TranslateModule
  ],
  templateUrl: './roles.component.html'
})
export class RolesComponent implements OnInit {
  private readonly api = inject(RolesService);
  private readonly translate = inject(TranslateService);

  protected readonly roles = signal<PgRole[]>([]);
  protected readonly writable = signal(false);
  protected readonly loading = signal(false);
  protected readonly saving = signal(false);
  protected readonly failure = signal<string | null>(null);
  protected readonly showSystem = signal(false);
  protected readonly adding = signal(false);
  /** The role the form changes (null: the form creates one). */
  protected readonly editing = signal<string | null>(null);
  /** The role whose drop waits for its confirmation. */
  protected readonly confirming = signal<string | null>(null);

  protected readonly form = new FormGroup({
    name: new FormControl('', { nonNullable: true, validators: [Validators.required, Validators.pattern(/^[a-z_][a-z0-9_]{0,62}$/)] }),
    login: new FormControl(false, { nonNullable: true }),
    createdb: new FormControl(false, { nonNullable: true }),
    createrole: new FormControl(false, { nonNullable: true }),
    connection_limit: new FormControl(-1, { nonNullable: true, validators: [Validators.min(-1), Validators.max(100000)] }),
    valid_until: new FormControl('', { nonNullable: true }),
    password: new FormControl('', { nonNullable: true, validators: [Validators.minLength(8), Validators.maxLength(128)] })
  });

  ngOnInit(): void {
    void this.load();
  }

  protected async load(): Promise<void> {
    this.loading.set(true);
    const { data, error } = await this.api.list(this.showSystem());
    this.loading.set(false);
    this.failure.set(error ? failureText(error, (key) => this.translate.instant(key)) : null);
    if (data) {
      this.roles.set(data.data);
      this.writable.set(data.meta.writable);
    }
  }

  protected toggleSystem(show: boolean): void {
    this.showSystem.set(show);
    void this.load();
  }

  protected startAdd(): void {
    this.editing.set(null);
    this.form.reset({ name: '', login: false, createdb: false, createrole: false, connection_limit: -1, valid_until: '', password: '' });
    this.form.controls.name.enable();
    this.adding.set(!this.adding());
  }

  protected startEdit(role: PgRole): void {
    this.editing.set(role.name);
    this.form.reset({
      name: role.name,
      login: role.login,
      createdb: role.createdb,
      createrole: role.createrole,
      connection_limit: role.connection_limit,
      valid_until: role.valid_until ?? '',
      password: ''
    });
    this.form.controls.name.disable();
    this.adding.set(true);
  }

  protected cancel(): void {
    this.adding.set(false);
    this.editing.set(null);
  }

  protected async save(): Promise<void> {
    if (this.form.invalid || this.saving()) {
      return;
    }
    const value = this.form.getRawValue();
    const input: RoleInput = {
      login: value.login,
      createdb: value.createdb,
      createrole: value.createrole,
      connection_limit: value.connection_limit,
      valid_until: value.valid_until.trim() === '' ? null : new Date(value.valid_until).toISOString()
    };
    if (value.password !== '') {
      input.password = value.password;
    }
    const editing = this.editing();
    this.saving.set(true);
    const { error } = await (editing === null ? this.api.create({ ...input, name: value.name }) : this.api.update(editing, input));
    this.saving.set(false);
    this.failure.set(error ? failureText(error, (key) => this.translate.instant(key)) : null);
    if (!error) {
      this.cancel();
    }
    await this.reload();
  }

  protected async drop(role: PgRole): Promise<void> {
    if (this.confirming() !== role.name) {
      this.confirming.set(role.name);
      return;
    }
    this.confirming.set(null);
    this.saving.set(true);
    const { error } = await this.api.drop(role.name);
    this.saving.set(false);
    this.failure.set(error ? failureText(error, (key) => this.translate.instant(key)) : null);
    await this.reload();
  }

  /** Reloads without losing the message of a refused change. */
  private async reload(): Promise<void> {
    const message = this.failure();
    await this.load();
    if (message !== null) {
      this.failure.set(message);
    }
  }
}
