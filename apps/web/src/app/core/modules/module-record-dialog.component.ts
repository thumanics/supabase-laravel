import { CommonModule } from '@angular/common';
import { Component, Inject, OnInit } from '@angular/core';
import { FormGroup, ReactiveFormsModule } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import {
  MAT_DIALOG_DATA,
  MatDialogModule,
  MatDialogRef
} from '@angular/material/dialog';
import { MatDividerModule } from '@angular/material/divider';
import { MatIconModule } from '@angular/material/icon';
import { FormlyFieldConfig, FormlyModule } from '@ngx-formly/core';
import { FormlyMaterialModule } from '@ngx-formly/material';
import { TranslateModule } from '@ngx-translate/core';

import { toFormlyFields } from './module-field.mapper';
import { toFormModel } from './module-record.mapper';
import { ModuleDefinition } from './module.model';

export type ModuleRecordDialogMode = 'create' | 'update' | 'show';

export interface ModuleRecordDialogData {
  mode: ModuleRecordDialogMode;
  module: ModuleDefinition;
  /** Flattened row, for `update` and `show`. */
  row?: Record<string, unknown> | null;
}

/**
 * Create / edit / read-only dialog of a runtime module record.
 * Follows the same shape as the app's other `*-create-update` dialogs: it only
 * collects a model and closes with it, the caller performs the HTTP call.
 */
@Component({
    selector: 'vex-module-record-dialog',
    imports: [
        CommonModule,
        ReactiveFormsModule,
        MatButtonModule,
        MatIconModule,
        MatDialogModule,
        MatDividerModule,
        FormlyModule,
        FormlyMaterialModule,
        TranslateModule
    ],
    templateUrl: './module-record-dialog.component.html'
})
export class ModuleRecordDialogComponent implements OnInit {
  form = new FormGroup({});
  fields: FormlyFieldConfig[] = [];
  model: Record<string, unknown> = {};

  get mode(): ModuleRecordDialogMode {
    return this.data.mode;
  }

  get isReadOnly(): boolean {
    return this.data.mode === 'show';
  }

  get title(): string {
    return this.data.module.labelSingular || this.data.module.label;
  }

  constructor(
    @Inject(MAT_DIALOG_DATA) public data: ModuleRecordDialogData,
    private readonly dialogRef: MatDialogRef<ModuleRecordDialogComponent>
  ) {}

  ngOnInit(): void {
    const moduleFields = this.data.module.fields ?? [];
    this.model = toFormModel(this.data.row ?? null, moduleFields);
    this.fields = toFormlyFields(moduleFields).map((field) =>
      this.isReadOnly
        ? { ...field, props: { ...(field.props ?? {}), disabled: true } }
        : field
    );
  }

  submit(): void {
    if (this.isReadOnly || this.form.invalid) {
      return;
    }
    this.dialogRef.close({ model: { ...this.model } });
  }
}
