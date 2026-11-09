import { NgIf } from '@angular/common';
import { Component, inject } from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import {
  MAT_DIALOG_DATA,
  MatDialogModule,
  MatDialogRef
} from '@angular/material/dialog';
import { MatDividerModule } from '@angular/material/divider';
import { MatIconModule } from '@angular/material/icon';
import { Permission } from 'src/app/models/permission.model';
import { Role, RoleCreateUpdateModel } from 'src/app/models/role.model';

@Component({
    selector: 'vex-delete-element',
    templateUrl: './delete-element.component.html',
    styleUrl: './delete-element.component.scss',
    imports: [
        MatDialogModule,
        NgIf,
        MatButtonModule,
        MatIconModule,
        MatDividerModule
    ]
})
export class DeleteElementComponent {
  defaults = inject<Permission | Permission[]>(MAT_DIALOG_DATA);
  private dialogRef = inject<MatDialogRef<DeleteElementComponent>>(MatDialogRef);


  send() {
    this.dialogRef.close(this.defaults);
  }

  isSinglePermission(): boolean {
    return !Array.isArray(this.defaults);
  }

  getSinglePermissionName(): string {
    if (this.isSinglePermission()) {
      const role = this.defaults as Role;
      return `${role.name}`;
    }
    const roles = this.defaults as Role[];
    return roles.length + '';
  }
}
