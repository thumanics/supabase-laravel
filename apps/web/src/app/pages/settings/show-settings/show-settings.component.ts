import { NgComponentOutlet, NgTemplateOutlet } from '@angular/common';
import {
  ChangeDetectionStrategy,
  Component,
  DestroyRef,
  OnInit,
  computed,
  inject,
  signal
} from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { FormGroup, ReactiveFormsModule } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MatSnackBar } from '@angular/material/snack-bar';
import { PageTabsComponent, PageTab } from 'src/app/shared/page-tabs/page-tabs.component';
import { ActivatedRoute } from '@angular/router';
import { FormlyFieldConfig, FormlyFormOptions, FormlyModule } from '@ngx-formly/core';
import { FormlyMaterialModule } from '@ngx-formly/material';
import { FormlyMatDatepickerModule } from '@ngx-formly/material/datepicker';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { Observable, catchError, finalize, forkJoin, map, merge, of, tap } from 'rxjs';
import { Permissions } from 'src/app/interfaces/Permissions';
import { Roles } from 'src/app/interfaces/Roles';
import { Setting, SettingModel, getSettingFormlyFields } from 'src/app/interfaces/setting';
import { settingModelCard } from 'src/app/interfaces/ShowCardInformation';
import { getUserFormlyFields } from 'src/app/models/user.model';
import { AuthService } from 'src/app/services/auth-service';
import { FormUtilsService } from 'src/app/services/FormUtilsService';
import { LanguageService } from 'src/app/services/language.service';
import { SettingsService } from 'src/app/services/settings.service';
import { tabQuery } from 'src/app/shared/tab-query/tab-query';
import { Authority } from 'src/static-data/authority.constants';
import { UsersService } from '../../users/users.service';
import { WebsocketService } from 'src/app/services/websocket.service';
import { SettingsCard, SettingsCardsService, SettingsSection } from '../services/settings-cards.service';
import { toSettingFields } from '../setting-row/setting-row.wrapper';
import { MaintenanceCardComponent } from '../maintenance/maintenance-card.component';
import { PageToolbarComponent } from '../../../shared/page-toolbar/page-toolbar.component';

/** A Formly model of this page: the profile or the application settings. */
type SettingsModel = Record<string, unknown>;

interface CardSection {
  id: SettingsSection;
  cards: SettingsCard[];
}

/** Profile fields the settings page never sent: they have their own row or screen. */
const PROFILE_FIELDS_LEFT_OUT = ['is_blocked', 'otp_enabled'];

const SECTION_ORDER: SettingsSection[] = ['preferences', 'security', 'administration'];

/**
 * Settings of the account and, for an administrator, of the application:
 * one page, titled sections, one row per setting (label and help on the
 * left, control on the right) and a single Save in the header.
 *
 * - Profile: `PUT /api/users/{slug}` (UsersService.updateUser);
 * - Application (admin only): `POST /api/settings` (SettingsService);
 * - the settings that are an action of their own (language, password, OTP
 *   by e-mail, authenticator app, backup, modules) keep their component
 *   and their own calls, listed by SettingsCardsService.
 *
 * Save sends each changed form to its endpoint; the count next to it is the
 * number of changed fields of both forms.
 */
@Component({
  selector: 'vex-show-settings',
  templateUrl: './show-settings.component.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    PageToolbarComponent,
    NgComponentOutlet,
    NgTemplateOutlet,
    ReactiveFormsModule,
    MatButtonModule,
    PageTabsComponent,
    FormlyModule,
    FormlyMaterialModule,
    FormlyMatDatepickerModule,
    TranslateModule,
    MaintenanceCardComponent
  ]
})
export class ShowSettingsComponent implements OnInit {
  private readonly settingsService = inject(SettingsService);
  private readonly authService = inject(AuthService);
  private readonly userService = inject(UsersService);
  private readonly snackbar = inject(MatSnackBar);
  private readonly translate = inject(TranslateService);
  private readonly formUtils = inject(FormUtilsService);
  private readonly activatedRoute = inject(ActivatedRoute);
  private readonly languageService = inject(LanguageService);
  private readonly settingsCards = inject(SettingsCardsService);
  private readonly destroyRef = inject(DestroyRef);
  private readonly websocket = inject(WebsocketService);

  /** A photo was sent with the last save: the server stores it in a job. */
  private photoPending = false;

  readonly isAdmin = this.hasRole(Authority.ADMIN);

  readonly profileForm = new FormGroup({});
  readonly appForm = new FormGroup({});
  readonly profileOptions: FormlyFormOptions = {};
  readonly appOptions: FormlyFormOptions = {};
  profileModel: SettingsModel = {};
  appModel: SettingsModel = {};

  readonly profileFields = signal<FormlyFieldConfig[]>([]);
  readonly appFields = signal<FormlyFieldConfig[]>([]);
  readonly cardSections = signal<CardSection[]>([]);
  readonly photoUrl = signal<string | null>(null);
  readonly saving = signal(false);

  /** Roles and permissions an account may be given (users resolver). */
  private roles: Roles[] = [];
  private permissions: Permissions[] = [];

  /** Bumped on every form event: the forms are not signals. */
  private readonly formTick = signal(0);

  /** Changed fields of both forms, shown next to the single Save. */
  readonly pending = computed(() => {
    this.formTick();
    return this.changedIn(this.profileForm) + this.changedIn(this.appForm);
  });

  /** A changed form holds a refused value: nothing is sent. */
  readonly invalid = computed(() => {
    this.formTick();
    return (
      (this.profileForm.dirty && this.profileForm.invalid) ||
      (this.appForm.dirty && this.appForm.invalid)
    );
  });

  /** Profile and application forms hold unsaved changes: a dot on their tab. */
  readonly profileDirty = computed(() => {
    this.formTick();
    return this.profileForm.dirty;
  });
  readonly appDirty = computed(() => {
    this.formTick();
    return this.appForm.dirty;
  });

  /** Tabs shown, in order; the active one lives in the URL (`?tab=`). */
  readonly tabIds = computed(() => [
    ...(this.isAdmin ? ['maintenance'] : []),
    'profile',
    ...(this.hasCards('preferences') ? ['preferences'] : []),
    ...(this.hasCards('security') ? ['security'] : []),
    ...(this.isAdmin ? ['administration'] : [])
  ]);
  readonly tabs = tabQuery(() => this.tabIds());
  /** The links of the tab bar, with the dot of the two forms. */
  readonly pageTabs = computed<PageTab[]>(() =>
    this.tabIds().map((key) => ({
      key,
      label: key === 'profile' || key === 'maintenance' ? `settings_page.tabs.${key}` : `settings_page.sections.${key}`,
      dot: (key === 'profile' && this.profileDirty()) || (key === 'administration' && this.appDirty())
    }))
  );

  constructor() {
    merge(this.profileForm.events, this.appForm.events)
      .pipe(takeUntilDestroyed())
      .subscribe(() => this.formTick.update((tick) => tick + 1));
  }

  ngOnInit(): void {
    this.activatedRoute.data.pipe(takeUntilDestroyed(this.destroyRef)).subscribe((data) => {
      const users = data['usersData'] as { roles?: Roles[]; permissions?: Permissions[] } | undefined;
      this.roles = users?.roles ?? [];
      this.permissions = users?.permissions ?? [];
      this.buildFields();
    });

    this.profileModel = this.editableProfile({ ...this.authService.user });
    this.appModel = { ...(this.settingsService.setting ?? settingModelCard) };
    this.buildFields();
    this.buildCards();

    // /index/settings/show#security (user menu of the toolbar): the page
    // scrolls to that section once it is rendered.
    this.activatedRoute.fragment.pipe(takeUntilDestroyed(this.destroyRef)).subscribe((fragment) => {
      if (!fragment) {
        return;
      }
      // /index/settings/show#security opens the tab of that name.
      this.tabs.selectId(fragment);
      const timer = setTimeout(
        () => document.getElementById(`settings-${fragment}-title`)?.scrollIntoView({ behavior: 'smooth', block: 'start' }),
        300
      );
      this.destroyRef.onDestroy(() => clearTimeout(timer));
    });

    // The photo is stored by a job after the save answered: once it ends,
    // the account is read again so the new photo shows without a reload.
    this.websocket.jobFinished$.pipe(takeUntilDestroyed(this.destroyRef)).subscribe(() => {
      if (this.photoPending) {
        this.photoPending = false;
        this.refreshPhoto();
      }
    });

    // Labels are translated when the fields are built.
    this.translate.onLangChange.pipe(takeUntilDestroyed(this.destroyRef)).subscribe(() => {
      this.buildFields();
      this.buildCards();
    });
  }

  /** Whether a section of own-component cards has anything to show. */
  hasCards(section: SettingsSection): boolean {
    return this.cardSections().some((entry) => entry.id === section);
  }

  save(): void {
    if (this.pending() === 0 || this.invalid() || this.saving()) {
      return;
    }

    const requests: Observable<string | undefined>[] = [];
    if (this.profileForm.dirty) {
      requests.push(this.saveProfile());
    }
    if (this.appForm.dirty) {
      requests.push(this.saveApplication());
    }

    this.saving.set(true);
    forkJoin(requests)
      .pipe(finalize(() => this.saving.set(false)))
      .subscribe((messages) => {
        this.formTick.update((tick) => tick + 1);
        this.notify(messages.filter((message) => !!message).join(' '));
      });
  }

  private saveProfile(): Observable<string | undefined> {
    const profile = this.profileModel;
    if (profile['country_name']) {
      profile['available_countries'] = profile['country_name'];
    }

    const sent = this.profileFormData(profile);
    this.photoPending = sent.has('photo');

    return this.userService.updateUser(String(profile['slug'] ?? ''), sent).pipe(
      tap((response) => {
        if (response?.data) {
          this.profileModel = this.editableProfile(this.accountAfterUpdate(profile, response.data));
          this.profileOptions.resetModel?.(this.profileModel);
        }
      }),
      map((response) => response?.message ?? this.translate.instant('settings_page.saved')),
      catchError(() => of(this.translate.instant('settings_page.save_error') as string))
    );
  }

  /** The photo URL the API now answers for the account (header, toolbar). */
  private refreshPhoto(): void {
    const slug = String(this.profileModel['slug'] ?? '');
    if (slug === '') {
      return;
    }
    this.userService.getUser(slug).subscribe({
      next: (response) => {
        const photo = (response?.data as { photo?: unknown } | undefined)?.photo;
        if (typeof photo !== 'string' || photo === '') {
          return;
        }
        this.photoUrl.set(photo);
        this.profileModel = { ...this.profileModel, photo };
        const account = this.authService.user;
        if (account) {
          this.authService.user = { ...account, photo };
        }
      },
      error: () => undefined
    });
  }

  private saveApplication(): Observable<string | undefined> {
    return this.settingsService.updateSetting(this.appModel as unknown as SettingModel).pipe(
      tap((response) => {
        if (response?.data) {
          this.settingsService.setting = response.data as Setting;
          this.appModel = { ...(response.data as Setting) };
          this.appOptions.resetModel?.(this.appModel);
        }
      }),
      map((response) => response?.message ?? this.translate.instant('settings_page.saved')),
      catchError(() => of(this.translate.instant('settings_page.save_error') as string))
    );
  }

  /**
   * The account once the API stored the profile: what was typed, completed
   * by the user the API answered with (its photo URL, for instance). The
   * signed-in user kept by AuthService follows, as the toolbar reads it.
   */
  private accountAfterUpdate(edited: SettingsModel, answer: unknown): SettingsModel {
    const account = this.authService.user;
    const stored =
      account && answer !== null && typeof answer === 'object' && (answer as SettingsModel)['slug'] === account.slug
        ? (answer as SettingsModel)
        : {};
    const profile: SettingsModel = { ...edited, ...stored };

    if (typeof profile['photo'] !== 'string') {
      profile['photo'] = account?.photo ?? null;
    }
    if (account && Object.keys(stored).length > 0) {
      this.authService.user = { ...account, ...stored } as typeof account;
    }

    return profile;
  }

  /** A profile as the form edits it: the birthday as a date. */
  private editableProfile(profile: SettingsModel): SettingsModel {
    const birthday = profile['birthday'];
    if (typeof birthday === 'string' && birthday !== '') {
      profile['birthday'] = this.languageService.parseDate(birthday) ?? birthday;
    }

    const photo = profile['photo'];
    this.photoUrl.set(typeof photo === 'string' && photo !== '' ? photo : null);

    return profile;
  }

  private buildFields(): void {
    const profile = toSettingFields(getUserFormlyFields(this.translate)).filter(
      (field) => !PROFILE_FIELDS_LEFT_OUT.includes(String(field.key))
    );
    // Every role and permission as options of the two selects.
    this.formUtils.configureSelectFields(profile, { roles: this.roles, permissions: this.permissions });
    this.profileFields.set(profile);

    // `POST /settings` is admin-only on the API: no application section otherwise.
    this.appFields.set(
      this.isAdmin ? toSettingFields(getSettingFormlyFields(this.translate)) : []
    );
  }

  private buildCards(): void {
    const cards = this.settingsCards.getCardsForCurrentUser();
    this.cardSections.set(
      SECTION_ORDER.map((id) => ({ id, cards: cards.filter((card) => card.section === id) })).filter(
        (section) => section.cards.length > 0
      )
    );
  }

  private profileFormData(user: SettingsModel): FormData {
    const formData = new FormData();
    const text = (key: string): string => {
      const value = user[key];
      return typeof value === 'string' || typeof value === 'number' ? String(value) : '';
    };

    formData.append('first_name', text('first_name'));
    formData.append('last_name', text('last_name'));
    formData.append('email', text('email'));
    formData.append('phone', text('phone'));

    // A country select hands over one country or a list of one.
    const countries = user['available_countries'];
    const country = (Array.isArray(countries) ? countries[0] : countries) as { id?: number | string } | null | undefined;
    formData.append('country_id', country?.id != null ? String(country.id) : '');

    const birthday = this.dateForApi(user['birthday']);
    if (birthday) {
      formData.append('birthday', birthday);
    }

    const photo = Array.isArray(user['photo']) ? user['photo'][0] : user['photo'];
    if (photo instanceof File) {
      formData.append('photo', photo);
    }

    if (Array.isArray(user['roles'])) {
      (user['roles'] as Roles[]).forEach((role, index) => formData.append(`roles[${index}]`, role.name));
    }
    if (Array.isArray(user['permissions'])) {
      (user['permissions'] as Permissions[]).forEach((permission, index) =>
        formData.append(`permissions[${index}]`, permission.name)
      );
    }

    return formData;
  }

  /** `YYYY-MM-DD`, what the API validates. */
  private dateForApi(date: unknown): string | null {
    if (!date) {
      return null;
    }
    if (typeof date === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(date)) {
      return date;
    }

    const parsed = new Date(date as string | Date);
    return isNaN(parsed.getTime()) ? null : parsed.toISOString().split('T')[0];
  }

  private changedIn(form: FormGroup): number {
    const changed = Object.values(form.controls).filter((control) => control.dirty).length;
    return changed === 0 && form.dirty ? 1 : changed;
  }

  private hasRole(name: string): boolean {
    return (this.authService.user?.roles ?? []).some((role) => role.name === name);
  }

  private notify(message: string): void {
    if (message) {
      this.snackbar.open(message, this.translate.instant('global.close'), {
        duration: 9000,
        verticalPosition: 'top',
        horizontalPosition: 'center'
      });
    }
  }
}
