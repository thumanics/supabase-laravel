import { HttpErrorResponse } from '@angular/common/http';
import {
  Component,
  inject,
  OnInit,
  signal,
  ChangeDetectionStrategy
} from '@angular/core';
import { MatDialog } from '@angular/material/dialog';
import { MatProgressSpinnerModule } from '@angular/material/progress-spinner';
import {
  MatSlideToggleChange,
  MatSlideToggleModule
} from '@angular/material/slide-toggle';
import { MatSnackBar, MatSnackBarModule } from '@angular/material/snack-bar';
import { Router } from '@angular/router';
import { TranslateModule } from '@ngx-translate/core';
import { AuthService } from 'src/app/services/auth-service';
import { SharedModule } from 'src/app/shared/shared.module';
import { ConfirmDialogComponent } from '../confirm-dialog-component/confirm-dialog-component.component';

@Component({
  selector: 'vex-otp-status',
  imports: [
    MatSnackBarModule,
    MatSlideToggleModule,
    MatProgressSpinnerModule,
    SharedModule,
    TranslateModule
  ],
  templateUrl: './otp-status.component.html',
  changeDetection: ChangeDetectionStrategy.Eager,
  styleUrl: './otp-status.component.scss'
})
export class OtpStatusComponent implements OnInit {
  private authService = inject(AuthService);
  private snackbar = inject(MatSnackBar);
  private router = inject(Router);

  // Signals: the settings page is OnPush, a plain field changed in the
  // answer of the request left the card on "please wait" for ever.
  readonly status = signal<boolean | undefined>(false);
  readonly isLoading = signal(false);
  private dialog = inject(MatDialog);

  getResponseInfo() {
    // The account's own flag (always loaded by /authenticate); the guards'
    // last answer is only kept in memory and is missing after a reload.
    this.status.set(this.authService.user?.otp_enabled ?? this.authService.response?.otp_required);
  }
  ngOnInit() {
    this.getResponseInfo();
  }

  async onToggleChange(event: MatSlideToggleChange) {
    // Annule le changement immédiat du toggle
    event.source.checked = !event.checked;

    // Ouvre la boîte de dialogue
    const dialogRef = this.dialog.open(ConfirmDialogComponent, {
      width: '400px',
      data: {
        message: event.checked
          ? 'Voulez-vous activer la vérification en deux étapes ?'
          : 'Voulez-vous désactiver la vérification en deux étapes ?'
      }
    });

    // Attend la réponse
    const result = await dialogRef.afterClosed().toPromise();

    if (result) {
      this.processToggleChange(event.checked);
    }
  }

  private processToggleChange(newStatus: boolean) {
    this.isLoading.set(true);

    this.authService.UpdateOtp({ otp_enabled: newStatus }).subscribe({
      next: (response) => {
        this.status.set(newStatus);
        if (this.authService.user) {
          this.authService.user.otp_enabled = newStatus;
        }
        this.isLoading.set(false);
        this.showMessage(response.message);
      },
      error: (error: HttpErrorResponse) => {
        this.isLoading.set(false);
        this.showMessage(error.error?.message);
      }
    });
  }

  showMessage(params: string | undefined) {
    if (params) {
      this.snackbar.open(params, 'Fermer', { duration: 10000 });
    }
  }
}
