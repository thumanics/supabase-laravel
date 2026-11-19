import { ChangeDetectionStrategy, Component, OnInit, computed, inject, signal } from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MatDialog } from '@angular/material/dialog';
import { MatIconModule } from '@angular/material/icon';
import { MatProgressBarModule } from '@angular/material/progress-bar';
import { MatSlideToggleChange, MatSlideToggleModule } from '@angular/material/slide-toggle';
import { MatSnackBar } from '@angular/material/snack-bar';
import { MatTabsModule } from '@angular/material/tabs';
import { RouterLink } from '@angular/router';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { firstValueFrom } from 'rxjs';
import { ReauthService } from 'src/app/auth/sign-in/reauth.service';
import { FeatureFlagsService } from 'src/app/core/features/feature-flags.service';
import { MenuRealtimeService } from 'src/app/services/menu-realtime.service';
import { ConfirmDialogComponent, ConfirmDialogData } from '../../ui/confirm-dialog-component/confirm-dialog-component.component';
import { OpsError } from '../ops/ops-http';
import { FeaturesService, PlatformFeature, PlatformFeaturesState } from './features.service';
import { MaintenanceCardComponent } from './maintenance-card.component';
import { RolePreviewComponent } from './role-preview.component';

/**
 * Studio › Modules de la plateforme: a card per brick of the platform
 * (GraphQL, realtime, storage, chat...) with its switch, its dependencies and
 * the link to its own screen. Turning one off asks for a confirmation that
 * says what disappears (the data is kept) and which dependent bricks go with
 * it; the sidebar, the links and the route guards follow at once. The SMS,
 * passkey and SSO sign-in are shown but set in Authentication; the core of
 * the platform is shown as always on. On top, the Maintenance card
 * (MaintenanceCardComponent); a second tab, "what each role sees"
 * (RolePreviewComponent), shows read-only what a role reaches.
 */
@Component({
  selector: 'vex-studio-features',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [MaintenanceCardComponent, MatButtonModule, MatIconModule, MatProgressBarModule, MatSlideToggleModule, MatTabsModule, RolePreviewComponent, RouterLink, TranslateModule],
  templateUrl: './features.component.html'
})
export class FeaturesComponent implements OnInit {
  private readonly api = inject(FeaturesService);
  private readonly reauth = inject(ReauthService);
  private readonly dialog = inject(MatDialog);
  private readonly snackbar = inject(MatSnackBar);
  private readonly translate = inject(TranslateService);
  private readonly flags = inject(FeatureFlagsService);
  private readonly menus = inject(MenuRealtimeService);

  readonly loading = signal(true);
  readonly loadError = signal<OpsError | null>(null);
  readonly features = signal<PlatformFeature[]>([]);
  /** The brick whose change is in flight. */
  readonly busy = signal<string | null>(null);

  readonly bricks = computed(() => this.features().filter((feature) => feature.kind === 'brick'));
  readonly auth = computed(() => this.features().filter((feature) => feature.kind === 'auth'));
  readonly core = computed(() => this.features().filter((feature) => feature.kind === 'core'));

  ngOnInit(): void {
    void this.load();
  }

  async load(): Promise<void> {
    this.loading.set(true);
    const { data, error } = await this.api.load();
    this.loading.set(false);
    this.loadError.set(error);
    if (data) {
      this.features.set(data.features);
    }
  }

  /** Name of a brick, from the i18n files. */
  nameOf(key: string): string {
    return this.translate.instant(`studio_features.bricks.${key}.name`);
  }

  /** The bricks that are on and need `feature`, directly or not. */
  enabledDependents(feature: PlatformFeature): PlatformFeature[] {
    return this.features().filter((other) => other.kind === 'brick' && other.enabled && feature.dependents.includes(other.key));
  }

  /** The bricks `feature` needs, directly or not, that are off. */
  disabledRequirements(feature: PlatformFeature): PlatformFeature[] {
    return this.features().filter((other) => feature.requires.includes(other.key) && !other.enabled);
  }

  async toggle(feature: PlatformFeature, change: MatSlideToggleChange): Promise<void> {
    const enable = change.checked;
    // The switch follows the state of the API, not the click.
    change.source.checked = feature.enabled;

    if (this.busy() !== null) {
      return;
    }

    const related = enable ? this.disabledRequirements(feature) : this.enabledDependents(feature);
    if (!enable && !(await this.confirmOff(feature, related))) {
      return;
    }

    this.busy.set(feature.key);
    const { data, error } = await this.reauth.run(() => this.api.set(feature.key, enable, related.length > 0));
    this.busy.set(null);

    if (error || !data) {
      this.fail(error);
      return;
    }

    this.adopt(data);
    this.snackbar.open(
      this.translate.instant(enable ? 'studio_features.switched_on' : 'studio_features.switched_off', { name: this.nameOf(feature.key) }),
      undefined,
      { duration: 4000 }
    );
  }

  private adopt(state: PlatformFeaturesState): void {
    this.features.set(state.features);
    this.flags.adopt(state.features.filter((feature) => feature.kind === 'brick' && feature.enabled).map((feature) => feature.key));
    // The sidebar drops (or gets back) the entries of the bricks that changed.
    this.menus.reloadMenus();
  }

  private async confirmOff(feature: PlatformFeature, dependents: PlatformFeature[]): Promise<boolean> {
    const name = this.nameOf(feature.key);
    const effect = this.translate.instant(`studio_features.bricks.${feature.key}.effect`);
    const also =
      dependents.length > 0
        ? ` ${this.translate.instant('studio_features.confirm_also', { names: dependents.map((other) => this.nameOf(other.key)).join(', ') })}`
        : '';

    return !!(await firstValueFrom(
      this.dialog
        .open<ConfirmDialogComponent, ConfirmDialogData, boolean>(ConfirmDialogComponent, {
          data: {
            title: this.translate.instant('studio_features.confirm_title', { name }),
            message: `${this.translate.instant('studio_features.confirm_off', { effect })}${also}`,
            confirmLabel: this.translate.instant('studio_features.turn_off')
          }
        })
        .afterClosed()
    ));
  }

  private fail(error: OpsError | null): void {
    const message =
      error?.code === 'reauthentication_required'
        ? this.translate.instant('studio_features.errors.reauthentication_required')
        : `${this.translate.instant('studio_ops.common.error')} ${error?.message ?? ''}`.trim();
    this.snackbar.open(message, undefined, { duration: 6000 });
  }
}
