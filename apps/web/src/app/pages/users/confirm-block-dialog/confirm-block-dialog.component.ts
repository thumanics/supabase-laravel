import { Component, inject, ChangeDetectionStrategy } from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import {
  MAT_DIALOG_DATA,
  MatDialogModule,
  MatDialogRef
} from '@angular/material/dialog';
import { MatDividerModule } from '@angular/material/divider';
import { MatIconModule } from '@angular/material/icon';
import { TranslateModule } from '@ngx-translate/core';

@Component({
  selector: 'vex-confirm-block-dialog',
  imports: [
    MatDialogModule,
    TranslateModule,
    MatDividerModule,
    MatIconModule,
    MatButtonModule
  ],
  templateUrl: './confirm-block-dialog.component.html',
  changeDetection: ChangeDetectionStrategy.Eager,
  styleUrls: ['./confirm-block-dialog.component.scss']
})
export class ConfirmBlockDialogComponent {
  dialogRef = inject<MatDialogRef<ConfirmBlockDialogComponent>>(MatDialogRef);
  data = inject<{
    isBlocked: boolean;
  }>(MAT_DIALOG_DATA);
}
