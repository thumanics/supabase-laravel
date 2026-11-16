import { Injectable, inject } from '@angular/core';
import { Router } from '@angular/router';
import { firstValueFrom } from 'rxjs';
import { getAndClearRedirectUrl, isReturnUrlAllowed } from 'src/app/guards/auth.guard';
import { Menu } from 'src/app/interfaces/Menu';
import { GenericApiService } from 'src/app/services/generic-api.service';

/**
 * Where a session that just opened goes, whatever opened it (password,
 * passkey, text message, single sign-on): the page saved when the previous
 * session expired if the menus of the account give access to it, else the
 * home page. The guards of `/index` then send an account whose second
 * factor is still due to its code page.
 */
@Injectable({ providedIn: 'root' })
export class PostLoginRedirect {
  private readonly router = inject(Router);
  private readonly genericApi = inject(GenericApiService);

  /** Resolves to false when the navigation was refused (a guard said no). */
  async go(): Promise<boolean> {
    const saved = getAndClearRedirectUrl();
    if (!saved) {
      return this.router.navigateByUrl('/index');
    }
    let target = '/index';
    try {
      const response = await firstValueFrom(this.genericApi.getAlls<Menu>('user-menus'));
      const menus = (response?.data as Menu[] | undefined) ?? [];
      if (isReturnUrlAllowed(saved, menus)) {
        target = saved;
      }
    } catch {
      // Menus refused (second factor due) or unreachable: the home page decides.
    }
    return this.router.navigateByUrl(target);
  }
}
