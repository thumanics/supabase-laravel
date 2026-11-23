import { ChangeDetectionStrategy, Component, inject } from '@angular/core';
import {
  LOADING_BAR_CONFIG,
  LoadingBarConfig,
  LoadingBarModule,
  LoadingBarService
} from '@ngx-loading-bar/core';
import { combineLatest, delayWhen, interval, map, Observable, of } from 'rxjs';
import { AsyncPipe } from '@angular/common';
import { MatProgressBarModule } from '@angular/material/progress-bar';
import { LoadingBarRouterModule } from '@ngx-loading-bar/router';
import { HTTP_LOADING_REF } from 'src/app/core/loading/request-loading.interceptor';

/**
 * The single loading bar of the application, on the edge of the header: it
 * follows the navigations (`router`) and the requests the screens wait for
 * (`http`, requestLoadingInterceptor), whichever is further from done.
 */
@Component({
  selector: 'vex-progress-bar',
  templateUrl: './vex-progress-bar.component.html',
  styleUrls: ['./vex-progress-bar.component.scss'],
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    MatProgressBarModule,
    LoadingBarModule,
    LoadingBarRouterModule,
    AsyncPipe
  ],
  providers: [
    {
      provide: LOADING_BAR_CONFIG,
      useValue: {
        latencyThreshold: 80
      } as LoadingBarConfig
    }
  ]
})
export class VexProgressBarComponent {
  loader = inject(LoadingBarService);

  value$: Observable<number> = combineLatest([
    this.loader.useRef('router').value$,
    this.loader.useRef(HTTP_LOADING_REF).value$
  ]).pipe(
    // A finished source (0 or 100) gives way to the one still running.
    map(([router, http]) => {
      const running = [router, http].filter((value) => value > 0 && value < 100);
      return running.length > 0 ? Math.min(...running) : Math.max(router, http) >= 100 ? 100 : 0;
    }),
    delayWhen((value) => (value === 0 ? interval(200) : of(undefined)))
  );
}
