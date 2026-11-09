import { Component, ChangeDetectionStrategy } from '@angular/core';
import { RouterModule } from '@angular/router';
import { MatButtonModule } from '@angular/material/button';
import { MatIconModule } from '@angular/material/icon';
import { TranslateModule } from '@ngx-translate/core';

/**
 * Page « Accès refusé » : l'utilisateur est connecté mais n'a pas les droits
 * sur la page demandée. Un compte suspendu est envoyé vers /user-blocked.
 */
@Component({
  selector: 'vex-access-denied',
  imports: [MatButtonModule, MatIconModule, RouterModule, TranslateModule],
  styleUrl: './access-denied.component.scss',
  changeDetection: ChangeDetectionStrategy.Eager,
  templateUrl: './access-denied.component.html'
})
export class AccessDeniedComponent {}
