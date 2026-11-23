import { DatePipe } from '@angular/common';
import {
  ChangeDetectionStrategy,
  Component,
  computed,
  effect,
  inject,
  input,
  output,
  signal,
  untracked
} from '@angular/core';
import { FormsModule } from '@angular/forms';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatInputModule } from '@angular/material/input';
import { MatSelectModule } from '@angular/material/select';
import { MatButtonModule } from '@angular/material/button';
import { MatDialog } from '@angular/material/dialog';
import { MatIconModule } from '@angular/material/icon';
import { MatProgressBarModule } from '@angular/material/progress-bar';
import { MatSnackBar } from '@angular/material/snack-bar';
import { MatTooltipModule } from '@angular/material/tooltip';
import { ActivatedRoute } from '@angular/router';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { firstValueFrom } from 'rxjs';
import { AdminDeviceSession, AuthError } from 'src/app/core/auth-client';
import {
  ConfirmDialogComponent,
  ConfirmDialogData
} from 'src/app/pages/ui/confirm-dialog-component/confirm-dialog-component.component';
import { AccessTokensSettingsComponent } from 'src/app/pages/settings/access-tokens/access-tokens-settings.component';
import { ImpersonationDialogComponent, ImpersonationDialogData } from '../../impersonation/impersonation-dialog.component';
import { ImpersonationHistoryComponent } from '../../impersonation/impersonation-history.component';
import {
  BAN_PRESETS,
  BanUnit,
  StudioUser,
  StudioUsersService,
  activeBanEnd,
  customBanDuration,
  deviceLabel
} from '../studio-users.service';

type BanChoice = (typeof BAN_PRESETS)[number] | 'custom';

/**
 * Administration of ONE account, shown in the right panel of the users
 * list (`slug` input; /index/studio/users/:slug opens the list with it): device sessions (list, revoke one, revoke all), MFA
 * reset and temporary ban. Every write is confirmed first and lands in the
 * activity log on the server (App\Listeners\RecordUserAdministration).
 */
@Component({
  selector: 'vex-studio-user',
  imports: [
    DatePipe,
    FormsModule,
    ImpersonationHistoryComponent,
    AccessTokensSettingsComponent,
    MatButtonModule,
    MatFormFieldModule,
    MatIconModule,
    MatInputModule,
    MatSelectModule,
    MatProgressBarModule,
    MatTooltipModule,
    TranslateModule
  ],
  changeDetection: ChangeDetectionStrategy.OnPush,
  templateUrl: './studio-user.component.html'
})
export class StudioUserComponent {
  private readonly users = inject(StudioUsersService);
  private readonly route = inject(ActivatedRoute);
  private readonly dialog = inject(MatDialog);
  private readonly snackbar = inject(MatSnackBar);
  private readonly translate = inject(TranslateService);

  /** Account to administer; without it, the `slug` of the route. */
  readonly slug = input<string | null>(null);
  /** The panel asks its host to close it. */
  readonly closed = output<void>();

  readonly presets = BAN_PRESETS;
  readonly units: BanUnit[] = ['m', 'h', 'd'];

  readonly user = signal<StudioUser | null>(null);
  readonly loading = signal(true);
  readonly notFound = signal(false);
  readonly sessions = signal<AdminDeviceSession[]>([]);
  readonly sessionsLoading = signal(false);
  readonly busy = signal(false);

  readonly banChoice = signal<BanChoice>('24h');
  readonly customAmount = signal<number | null>(2);
  readonly customUnit = signal<BanUnit>('d');

  /** "Voir en tant que" (the API refuses an administrator or a blocked account, with its message). */
  openImpersonation(): void {
    const account = this.user();
    if (!account) {
      return;
    }
    this.dialog.open<ImpersonationDialogComponent, ImpersonationDialogData>(ImpersonationDialogComponent, {
      width: '520px',
      maxWidth: '95vw',
      data: { id: account.id, name: this.name(), email: account.email }
    });
  }

  readonly name = computed(() => {
    const user = this.user();
    return [user?.first_name, user?.last_name].filter(Boolean).join(' ') || user?.email || '';
  });
  /** Up to two initials, shown in the avatar of the profile head. */
  readonly initials = computed(() =>
    this.name()
      .split(/[\s@.]+/)
      .filter(Boolean)
      .slice(0, 2)
      .map((part) => part.charAt(0).toUpperCase())
      .join('')
  );
  readonly bannedUntil = computed(() => activeBanEnd(this.user()));
  /** The Supabase `ban_duration` string the form currently describes. */
  readonly banDuration = computed(() => {
    const choice = this.banChoice();
    return choice === 'custom' ? customBanDuration(this.customAmount(), this.customUnit()) : choice;
  });

  readonly deviceLabel = deviceLabel;

  constructor() {
    // The panel stays mounted while the list selects another account.
    effect(() => {
      this.slug();
      void untracked(() => this.load());
    });
  }

  async load(): Promise<void> {
    this.loading.set(true);
    const slug = this.slug() ?? this.route.snapshot.paramMap.get('slug') ?? '';
    // The former account goes at once, so its actions cannot be used meanwhile.
    this.user.set(null);
    this.sessions.set([]);
    const { data } = await this.users.loadUser(slug);
    if (slug !== (this.slug() ?? slug)) {
      // Another account was selected meanwhile: its own load answers.
      return;
    }
    this.user.set(data);
    this.notFound.set(data === null);
    this.loading.set(false);
    if (data) {
      await this.loadSessions();
    }
  }

  async loadSessions(): Promise<void> {
    const user = this.user();
    if (!user) {
      return;
    }
    this.sessionsLoading.set(true);
    const { data, error } = await this.users.listSessions(user.id);
    if (this.user()?.id !== user.id) {
      // Another account was selected meanwhile: this answer is not its own.
      return;
    }
    this.sessionsLoading.set(false);
    if (error) {
      this.fail(error);
      return;
    }
    this.sessions.set(data ?? []);
  }

  async revoke(session: AdminDeviceSession): Promise<void> {
    const user = this.user();
    if (!user || !(await this.confirm('studio_users.sessions.confirm_revoke'))) {
      return;
    }
    await this.run(
      () => this.users.revokeSession(user.id, session.id),
      'studio_users.sessions.revoked',
      () => this.sessions.update((list) => list.filter((item) => item.id !== session.id))
    );
  }

  async revokeAll(): Promise<void> {
    const user = this.user();
    if (!user || !(await this.confirm('studio_users.sessions.confirm_revoke_all'))) {
      return;
    }
    await this.run(
      () => this.users.revokeAllSessions(user.id),
      'studio_users.sessions.revoked_all',
      () => this.sessions.set([])
    );
  }

  async resetMfa(): Promise<void> {
    const user = this.user();
    if (!user || !(await this.confirm('studio_users.mfa.confirm'))) {
      return;
    }
    await this.run(
      () => this.users.resetMfa(user.id),
      'studio_users.mfa.done',
      () => this.user.update((current) => (current ? { ...current, otp_enabled: false } : current))
    );
  }

  async ban(): Promise<void> {
    const user = this.user();
    const duration = this.banDuration();
    if (!user || !duration || !(await this.confirm('studio_users.ban.confirm'))) {
      return;
    }
    await this.run(
      () => this.users.ban(user.id, duration),
      'studio_users.ban.done',
      (state) => {
        this.user.update((current) => (current ? { ...current, banned_until: state.banned_until } : current));
        // A ban closes every device of the account.
        this.sessions.set([]);
      }
    );
  }

  async unban(): Promise<void> {
    const user = this.user();
    if (!user || !(await this.confirm('studio_users.ban.confirm_unban'))) {
      return;
    }
    await this.run(
      () => this.users.unban(user.id),
      'studio_users.ban.lifted',
      () => this.user.update((current) => (current ? { ...current, banned_until: null } : current))
    );
  }

  private async run<T>(
    action: () => Promise<{ data: T | null; error: AuthError | null }>,
    successKey: string,
    apply: (data: T) => void
  ): Promise<void> {
    this.busy.set(true);
    const { data, error } = await action();
    this.busy.set(false);
    if (error || data === null) {
      this.fail(error);
      return;
    }
    apply(data);
    this.notify(this.translate.instant(successKey));
  }

  private async confirm(messageKey: string): Promise<boolean> {
    const ref = this.dialog.open<ConfirmDialogComponent, ConfirmDialogData, boolean>(ConfirmDialogComponent, {
      data: { message: this.translate.instant(messageKey, { name: this.name() }) },
      width: '440px',
      maxWidth: '95vw'
    });
    return (await firstValueFrom(ref.afterClosed())) === true;
  }

  private fail(error: AuthError | null): void {
    const known = ['reauthentication_required', 'self_ban', 'not_found'];
    this.notify(
      error && known.includes(error.code)
        ? this.translate.instant(`studio_users.errors.${error.code}`)
        : error?.message || this.translate.instant('studio_users.errors.generic')
    );
  }

  private notify(message: string): void {
    this.snackbar.open(message, 'OK', { duration: 4000 });
  }
}
