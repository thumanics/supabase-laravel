import { Component, inject } from '@angular/core';
import { CommonModule } from '@angular/common';
import { MatButtonModule } from '@angular/material/button';
import { MatIconModule } from '@angular/material/icon';
import { Router, RouterModule } from '@angular/router';
import { TranslateModule } from '@ngx-translate/core';
import { AuthService } from 'src/app/services/auth-service';
import { LoadingSpinnerComponent } from 'src/app/auth/components/loading-spinner/loading-spinner.component';

/**
 * Page « Compte suspendu ». La session peut encore être ouverte (authGuard
 * redirige ici un compte bloqué) : le bouton ferme la session avant de revenir
 * à la connexion, sinon /login renverrait aussitôt vers l'application.
 */
@Component({
    selector: 'vex-user-blocked',
    imports: [
        CommonModule,
        MatButtonModule,
        MatIconModule,
        RouterModule,
        TranslateModule,
        LoadingSpinnerComponent
    ],
    templateUrl: './user-blocked.component.html',
    styleUrl: './user-blocked.component.scss'
})
export class UserBlockedComponent {
  private readonly authService = inject(AuthService);
  private readonly router = inject(Router);

  loading = false;

  logout(): void {
    this.loading = true;

    this.authService.logout(true).subscribe({
      next: () => this.router.navigate(['/login']),
      error: () => {
        // Session déjà fermée (401) : on revient simplement à la connexion.
        this.loading = false;
        this.router.navigate(['/login']);
      },
      complete: () => {
        this.loading = false;
      }
    });
  }
}
