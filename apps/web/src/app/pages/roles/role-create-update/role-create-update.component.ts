import {
  Component,
  OnInit,
  inject,
  ChangeDetectionStrategy
} from '@angular/core';
import { FormGroup, ReactiveFormsModule, FormsModule } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MatButtonToggleModule } from '@angular/material/button-toggle';
import { MatCheckboxModule } from '@angular/material/checkbox';
import {
  MAT_DIALOG_DATA,
  MatDialogModule,
  MatDialogRef
} from '@angular/material/dialog';
import { MatIconModule } from '@angular/material/icon';
import { MatInputModule } from '@angular/material/input';
import { MatMenuModule } from '@angular/material/menu';
import { MatPaginatorModule } from '@angular/material/paginator';
import { MatSnackBarModule } from '@angular/material/snack-bar';
import { MatSortModule } from '@angular/material/sort';
import { MatTableModule } from '@angular/material/table';
import { MatTooltipModule } from '@angular/material/tooltip';
import { FormlyFieldConfig, FormlyModule } from '@ngx-formly/core';
import { FormlyMaterialModule } from '@ngx-formly/material';
import { rolesFormlyFields } from 'src/app/interfaces/Roles';
import { Role, RoleCreateUpdateModel } from 'src/app/models/role.model';
import { TranslateModule } from '@ngx-translate/core';

/** The data RolesComponent opens the dialog with. */
export interface RoleDialogData {
  mode: 'create' | 'update';
  role?: Role;
}

@Component({
  selector: 'vex-role-create-update',
  imports: [
    TranslateModule,
    MatButtonToggleModule,
    ReactiveFormsModule,
    MatButtonModule,
    MatTooltipModule,
    MatIconModule,
    MatMenuModule,
    MatTableModule,
    MatSortModule,
    MatCheckboxModule,
    MatPaginatorModule,
    FormsModule,
    MatDialogModule,
    MatInputModule,
    MatSnackBarModule,
    FormlyModule,
    FormlyMaterialModule
  ],
  templateUrl: './role-create-update.component.html',
  changeDetection: ChangeDetectionStrategy.Eager,
  styleUrl: './role-create-update.component.scss'
})
export class RoleCreateUpdateComponent implements OnInit {
  /**
   * What RolesComponent passes: `{ mode: 'create' }` or
   * `{ mode: 'update', role }`. The dialog answers `{ model }`, which the
   * page creates or updates (it used to read a bare role, so it took a
   * creation for an update and the page, finding no `model`, saved nothing).
   */
  private readonly data = inject<RoleDialogData | null>(MAT_DIALOG_DATA, { optional: true });
  private dialogRef =
    inject<MatDialogRef<RoleCreateUpdateComponent>>(MatDialogRef);

  defaults: Role | null = null;

  form = new FormGroup({});
  model: RoleCreateUpdateModel = {
    name: '',
    display_name: '',
    guard_name: 'api'
  };

  mode: 'create' | 'update' = 'create';

  fields: FormlyFieldConfig[] = rolesFormlyFields;

  ngOnInit() {
    this.defaults = this.data?.mode === 'update' && this.data.role ? this.data.role : null;

    if (this.defaults) {
      this.mode = 'update';
      this.model = {
        id: this.defaults.id,
        name: this.defaults.name,
        display_name: this.defaults.display_name ?? '',
        guard_name: this.defaults.guard_name || 'api'
      };
    } else {
      this.mode = 'create';
    }
  }

  submit() {
    if (this.form.invalid) {
      return;
    }

    if (this.mode === 'create') {
      this.createRole();
    } else if (this.mode === 'update') {
      this.updateRole();
    }
  }

  createRole() {
    const model: RoleCreateUpdateModel = {
      name: this.model.name,
      display_name: this.model.display_name,
      guard_name: this.model.guard_name || 'api'
    };
    this.dialogRef.close({ model });
  }

  updateRole() {
    if (!this.defaults) {
      return;
    }
    const model: RoleCreateUpdateModel = {
      id: this.defaults.id,
      name: this.model.name,
      display_name: this.model.display_name,
      guard_name: this.model.guard_name || 'api'
    };

    this.dialogRef.close({ model });
  }

  isCreateMode() {
    return this.mode === 'create';
  }

  isUpdateMode() {
    return this.mode === 'update';
  }
}
