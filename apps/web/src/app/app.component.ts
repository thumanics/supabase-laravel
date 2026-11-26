import {
  Component,
  OnDestroy,
  OnInit,
  inject,
  ChangeDetectionStrategy
} from '@angular/core';
import { Router, RouterOutlet } from '@angular/router';
import { MatSnackBar } from '@angular/material/snack-bar';
import { HttpErrorResponse } from '@angular/common/http';
import { BnNgIdleService } from 'bn-ng-idle';
import {
  catchError,
  distinctUntilChanged,
  filter,
  map,
  Observable,
  of,
  Subscription,
  take
} from 'rxjs';
import { IdleTimeoutService } from './core/offline/idle-timeout.service';
import { PLATFORM_CONSOLE } from './core/platform-console';
import {
  VexColorScheme,
  VexConfigName
} from '@vex/config/vex-config.interface';
import { VexConfigService } from '@vex/config/vex-config.service';
import { SettingsService } from './services/settings.service';
import { AuthService } from './services/auth-service';
import { JobProgressMonitorComponent } from './pages/components/shared/job-progress-monitor/job-progress-monitor.component';

@Component({
  selector: 'vex-root',
  templateUrl: './app.component.html',
  changeDetection: ChangeDetectionStrategy.Eager,
  imports: [RouterOutlet, JobProgressMonitorComponent]
})
export class AppComponent implements OnInit, OnDestroy {
  private readonly configService = inject(VexConfigService);
  private readonly settingsService = inject(SettingsService);
  private readonly bnIdle = inject(BnNgIdleService);
  private readonly authService = inject(AuthService);
  private readonly router = inject(Router);
  private readonly snackbar = inject(MatSnackBar);
  private readonly idleTimeout = inject(IdleTimeoutService);
  private readonly platformConsole = inject(PLATFORM_CONSOLE);

  private subscriptions: Subscription[] = [];
  private idleSub?: Subscription;
  // Durée courante du timer d'inactivité (en secondes) conservée pour pouvoir
  // ré-armer le timer au réveil de l'OS sans dépendre du userEmitter.
  private lastIdleSeconds = 0;
  private visibilityHandler?: () => void;

  constructor() {
    this.configureTheme();
  }

  ngOnInit(): void {
    // The console of the platform: no project behind this host, so no
    // settings to read (the theme keeps its defaults), no project session to
    // time out and no block status to follow.
    if (this.platformConsole) {
      return;
    }
    this.getSettings();
    this.manageSession();
    this.authService.initBlockStatusCheck();
  }

  ngOnDestroy(): void {
    this.subscriptions.forEach((sub) => sub.unsubscribe());
    if (this.idleSub) {
      this.idleSub.unsubscribe();
    }
    if (this.visibilityHandler) {
      document.removeEventListener('visibilitychange', this.visibilityHandler);
    }
  }

  private manageSession(): void {
    // session_user_second is misnamed: the backend stores it IN MINUTES (default
    // 10800 min = 7.5d normal, 25200 min = 17.5d with Remember Me). bn-ng-idle
    // expects SECONDS, so we multiply by 60.
    //
    // Without distinctUntilChanged each re-emission of the user value (re-login,
    // role switch, mega-menu refresh) would call startWatching again and leak
    // an orphan timer$ inside bn-ng-idle (each call replaces this.timer$ without
    // unsubscribing the previous one). Orphan timers are never reset by mouse/
    // keyboard activity (only the latest this.timer$ is reset in resetTimer),
    // so the FIRST timer would fire at exactly the session duration and log out
    // the user despite continuous activity. distinctUntilChanged + a stopTimer
    // call before each restart guarantees a single armed timer at any moment.
    const sessionSub = this.getUserSessionTimeout()
      .pipe(distinctUntilChanged())
      .subscribe((minutes) => {
        if (!minutes) {
          return;
        }
        this.armIdleTimer(minutes * 60);
      });

    this.subscriptions.push(sessionSub);

    // OS sleep resilience: pending setTimeout callbacks DO NOT advance while
    // Chromium's scheduler is frozen (laptop suspend, hibernate). On wake-up,
    // every overdue callback fires in a burst — for our multi-hour idle timer
    // that meant a logout on the first wake even though the user wasn't truly
    // idle. Listen to visibilitychange and re-arm the timer with the current
    // clock whenever the tab returns to visible; the stale callback is then
    // neutralised by armIdleTimer's stopTimer guard.
    this.visibilityHandler = () => {
      if (document.visibilityState === 'visible' && this.lastIdleSeconds > 0) {
        this.armIdleTimer(this.lastIdleSeconds);
      }
    };
    document.addEventListener('visibilitychange', this.visibilityHandler);
  }

  private armIdleTimer(seconds: number): void {
    this.lastIdleSeconds = seconds;

    // Stop any previously-armed idle timer so we never leak a stale one when
    // the user value re-emits (re-login, role switch) or when the tab returns
    // from background.
    if (this.idleSub) {
      this.idleSub.unsubscribe();
      this.idleSub = undefined;
    }
    try {
      this.bnIdle.stopTimer();
    } catch {
      // First call: bn-ng-idle hasn't started yet, stopTimer would throw.
    }

    this.idleSub = this.bnIdle
      .startWatching(seconds)
      .subscribe((isTimedOut: boolean) => {
        if (isTimedOut) {
          this.handleIdleTimeout();
        }
      });
  }

  // When bn-ng-idle's expired$ fires we DO NOT log out blindly. The timer may
  // have fired on a false positive after OS sleep (late setTimeout callbacks
  // bursting on wake). Consult the backend, source of truth: as long as it
  // considers the session valid, re-arm and the user continues. Otherwise
  // perform the actual logout.
  private handleIdleTimeout(): void {
    // Fail closed: with the server unreachable the session is ended locally
    // (see IdleTimeoutService), never re-armed for ever.
    void this.idleTimeout.onIdleElapsed().then((outcome) => {
      if (outcome === 'continue') {
        this.armIdleTimer(this.lastIdleSeconds);
      } else if (outcome === 'locked') {
        this.lastIdleSeconds = 0;
      } else {
        this.logout();
      }
    });
  }

  private configureTheme(): void {
    this.configService.updateConfig({
      id: VexConfigName.ares,
      name: 'Ares',
      bodyClass: 'vex-layout-ares',
      imgSrc: '/vex-landing.visurel.com/assets/img/layouts/ares.png',
      direction: 'ltr',
      // The Vex configuration panel (gear at the bottom right, administrators
      // only): theme colour, dark mode, layout and radii, applied at once.
      showSettingTheme: {
        visible: true
      },
      style: {
        // The theme saved in the settings (Apple when none is).
        themeClassName: `vex-theme-${this.settingsService.setting?.site_theme ?? 'apple'}`,
        colorScheme: VexColorScheme.LIGHT,
        // Apple shapes by default; the panel can change them.
        borderRadius: { value: 18, unit: 'px' },
        button: {
          borderRadius: { value: 9999, unit: 'px' }
        }
      },
      layout: 'horizontal',
      boxed: false,
      sidenav: {
        title: this.settingsService.setting?.site_name,
        site_subtitle:
          this.settingsService.setting?.site_subtitle || 'site description',
        description:
          this.settingsService.setting?.site_description || 'site description',
        informations:
          this.settingsService.setting?.site_informations ||
          'site informations',
        accept_terms:
          this.settingsService.setting?.accept_terms || 'accept terms',
        imageUrl:
          this.settingsService.setting?.site_logo || 'assets/img/logo/logo.png',
        showCollapsePin: true,
        user: {
          visible: true
        },
        search: {
          visible: true
        },
        state: 'expanded'
      },
      toolbar: {
        fixed: true,
        user: {
          visible: true
        },
        search: {
          visible: true
        },
        panel: {
          visible: false
        }
      },
      footer: {
        visible: false,
        fixed: true
      }
    });
  }

  private getUserSessionTimeout(): Observable<number> {
    return this.authService
      .getuserItemsinfos()
      .pipe(map((user) => user?.session_user_second || 0));
  }

  private showMessage(message: string | undefined): void {
    if (message) {
      this.snackbar.open(message, 'Fermer', { duration: 10000 });
    }
  }

  private logout(): void {
    // Prevent the visibilitychange listener from re-arming a timer after a
    // forced/voluntary logout.
    this.lastIdleSeconds = 0;
    this.authService.logout().subscribe({
      next: (response) => {
        this.showMessage(response.message);
        this.router.navigate(['/login']);
        setTimeout(() => {
          window.location.reload();
        }, 1000);
      },
      error: (error: HttpErrorResponse) => {
        console.error('Erreur de déconnexion:', error.error.message);
        window.location.reload();
      }
    });
  }

  private getSettings(retryWhenUserKnown = true): void {
    this.settingsService
      .getSettings()
      .pipe(
        map((response) => {
          if (response) {
            this.settingsService.setting = response;
            this.configureTheme();
          }
          return response;
        }),
        catchError(() => {
          // At a cold start offline the session is restored a moment after
          // this call: the local copy of the settings is bound to the user,
          // so ask once more when the user is known (no toast, no loop).
          if (retryWhenUserKnown) {
            this.authService.user$
              .pipe(filter((user) => user !== null), take(1))
              .subscribe(() => this.getSettings(false));
          }
          return of(null);
        })
      )
      .subscribe();
  }
}
