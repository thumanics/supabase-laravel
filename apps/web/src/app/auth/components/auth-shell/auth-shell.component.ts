import { AsyncPipe } from '@angular/common';
import { ChangeDetectionStrategy, Component, inject, input } from '@angular/core';
import { TranslateModule } from '@ngx-translate/core';
import { fadeInUp400ms } from '@vex/animations/fade-in-up.animation';
import { AuthService } from 'src/app/services/auth-service';

/**
 * Frame of every guest page (forgot / reset password, one-time code, e-mail
 * verification, invitation…): the same card as the sign-in page, at the same
 * place — the site (logo, subtitle) and a sentence saying what the page is
 * for on the left, the content of the page on the right.
 */
@Component({
  selector: 'vex-auth-shell',
  imports: [AsyncPipe, TranslateModule],
  changeDetection: ChangeDetectionStrategy.OnPush,
  animations: [fadeInUp400ms],
  template: `
    <div class="w-full min-h-screen bg-pattern flex justify-center p-4 sm:items-center">
      <div @fadeInUp class="w-full max-w-4xl card shadow-2xl overflow-hidden">
        <div class="grid grid-cols-1 md:grid-cols-2 gap-0">
          <div class="order-2 md:order-1 bg-slate-100 flex flex-col justify-center p-6 md:p-8">
            <div class="pb-4 flex flex-col items-center justify-center">
              @if (authService.image$ | async; as logo) {
                <div class="rounded-full overflow-hidden w-28 h-28">
                  <img class="w-full h-full object-cover" [src]="logo" alt="" />
                </div>
              }
            </div>
            <div class="flex flex-col items-center">
              <p class="m-0 text-2xl sm:text-3xl font-bold text-slate-800 text-center">
                {{ authService.site_subtitle$ | async }}
              </p>
              <p class="mt-4 text-base text-slate-600 leading-normal text-center">
                @if (descriptionKey(); as key) {
                  {{ key | translate }}
                } @else {
                  {{ authService.site_description$ | async }}
                }
              </p>
            </div>
          </div>
          <div class="order-1 md:order-2 flex flex-col justify-center p-6 md:p-8 min-w-0">
            <ng-content />
          </div>
        </div>
      </div>
    </div>
  `
})
export class AuthShellComponent {
  protected readonly authService = inject(AuthService);

  /**
   * Translation key of the sentence shown under the site name: what this
   * page is for. Without it, the description of the site (settings).
   */
  readonly descriptionKey = input<string>();
}
