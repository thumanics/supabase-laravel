import { ChangeDetectionStrategy, Component, OnInit, computed, inject, signal } from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MatDialog } from '@angular/material/dialog';
import { MatIconModule } from '@angular/material/icon';
import { MatProgressBarModule } from '@angular/material/progress-bar';
import { MatButtonToggleChange, MatButtonToggleModule } from '@angular/material/button-toggle';
import { MatSnackBar } from '@angular/material/snack-bar';
import { RouterLink } from '@angular/router';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { firstValueFrom } from 'rxjs';
import { ReauthService } from 'src/app/auth/sign-in/reauth.service';
import { FeatureFlagsService } from 'src/app/core/features/feature-flags.service';
import { MenuRealtimeService } from 'src/app/services/menu-realtime.service';
import { ConfirmDialogComponent, ConfirmDialogData } from '../../ui/confirm-dialog-component/confirm-dialog-component.component';
import { PageTab, PageTabsComponent } from 'src/app/shared/page-tabs/page-tabs.component';
import { tabQuery } from 'src/app/shared/tab-query/tab-query';
import { OpsError } from '../ops/ops-http';
import { FEATURE_STATES, FeatureState, FeaturesService, PlatformFeature, PlatformFeaturesState } from './features.service';
import { RolePreviewComponent } from './role-preview.component';
import { PageToolbarComponent } from '../../../shared/page-toolbar/page-toolbar.component';

/**
 * Studio › Modules de la plateforme: a card per brick of the platform
 * (GraphQL, realtime, storage, chat...) with its audience (a three-way
 * control: everyone, administrators only, off), its dependencies and the link
 * to its own screen. Lowering the audience asks for a confirmation that says
 * what disappears (the data is kept) and which dependent bricks go with it;
 * the sidebar, the links and the route guards follow at once. The SMS,
 * passkey and SSO sign-in are shown but set in Authentication; the core of
 * the platform is shown as always on. A second tab, "what each role sees"
 * (RolePreviewComponent), shows read-only what a role reaches. The
 * maintenance moved to Settings › Maintenance.
 */
@Component({
  selector: 'vex-studio-features',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    PageToolbarComponent,MatButtonModule, MatButtonToggleModule, MatIconModule, MatProgressBarModule, PageTabsComponent, RolePreviewComponent, RouterLink, TranslateModule],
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
  /** Tabs of the page; the active one lives in the URL (`?tab=`). */
  readonly tabs = tabQuery(() => ['modules', 'roles']);
  protected readonly pageTabs: PageTab[] = [
    { key: 'modules', label: 'studio_features.tabs.modules' },
    { key: 'roles', label: 'studio_features.tabs.roles' }
  ];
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

  /** The bricks that need `feature` and are more open than `target` (they are lowered with it). */
  dependentsAbove(feature: PlatformFeature, target: FeatureState): PlatformFeature[] {
    return this.features().filter((other) => other.kind === 'brick' && feature.dependents.includes(other.key) && this.rank(other.state) > this.rank(target));
  }

  /** The bricks `feature` needs that are less open than `target` (they are opened with it). */
  requirementsBelow(feature: PlatformFeature, target: FeatureState): PlatformFeature[] {
    return this.features().filter((other) => feature.requires.includes(other.key) && this.rank(other.state) < this.rank(this.normalize(other, target)));
  }

  rank(state: FeatureState): number {
    return FEATURE_STATES.indexOf(state);
  }

  /** An admin screen holds `admins` where `all` is asked. */
  private normalize(feature: PlatformFeature, state: FeatureState): FeatureState {
    return state === 'all' && feature.admin_only ? 'admins' : state;
  }

  async setState(feature: PlatformFeature, change: MatButtonToggleChange): Promise<void> {
    const target = change.value as FeatureState;
    // The control follows the state of the API, not the click.
    change.source.buttonToggleGroup.value = feature.state;

    if (target === feature.state || this.busy() !== null) {
      return;
    }

    const lowering = this.rank(target) < this.rank(feature.state);
    const related = lowering ? this.dependentsAbove(feature, target) : this.requirementsBelow(feature, target);
    if (lowering && !(await this.confirmLower(feature, target, related))) {
      return;
    }

    this.busy.set(feature.key);
    const { data, error } = await this.reauth.run(() => this.api.set(feature.key, target, related.length > 0));
    this.busy.set(null);

    if (error || !data) {
      this.fail(error);
      return;
    }

    this.adopt(data);
    this.snackbar.open(this.translate.instant(`studio_features.switched_${target}`, { name: this.nameOf(feature.key) }), undefined, { duration: 4000 });
  }

  private adopt(state: PlatformFeaturesState): void {
    this.features.set(state.features);
    const bricks = state.features.filter((feature) => feature.kind === 'brick');
    this.flags.adopt(
      bricks.filter((feature) => feature.enabled).map((feature) => feature.key),
      Object.fromEntries(bricks.map((feature) => [feature.key, feature.state]))
    );
    // The sidebar drops (or gets back) the entries of the bricks that changed.
    this.menus.reloadMenus();
  }

  private async confirmLower(feature: PlatformFeature, target: FeatureState, dependents: PlatformFeature[]): Promise<boolean> {
    const name = this.nameOf(feature.key);
    const effect = this.translate.instant(`studio_features.bricks.${feature.key}.effect`);
    const also =
      dependents.length > 0
        ? ` ${this.translate.instant('studio_features.confirm_also', { names: dependents.map((other) => this.nameOf(other.key)).join(', ') })}`
        : '';
    const toAdmins = target === 'admins';

    return !!(await firstValueFrom(
      this.dialog
        .open<ConfirmDialogComponent, ConfirmDialogData, boolean>(ConfirmDialogComponent, {
          data: {
            title: this.translate.instant(toAdmins ? 'studio_features.confirm_admins_title' : 'studio_features.confirm_title', { name }),
            message: `${this.translate.instant(toAdmins ? 'studio_features.confirm_admins' : 'studio_features.confirm_off', { effect })}${also}`,
            confirmLabel: this.translate.instant(toAdmins ? 'studio_features.state.admins' : 'studio_features.turn_off')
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
