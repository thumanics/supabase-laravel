import { CommonModule } from '@angular/common';
import { Component, Inject, OnInit } from '@angular/core';
import { FormGroup, ReactiveFormsModule } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import {
  MAT_DIALOG_DATA,
  MatDialogModule,
  MatDialogRef
} from '@angular/material/dialog';
import { MatIconModule } from '@angular/material/icon';
import { MatInputModule } from '@angular/material/input';
import { FormlyFieldConfig, FormlyModule } from '@ngx-formly/core';
import { FormlyMaterialModule } from '@ngx-formly/material';
import { TranslateModule } from '@ngx-translate/core';
import { portfolioFormlyFields } from '../../assets.forms';
import { Portfolio, PortfolioWriteModel } from '../../assets.models';
import { nullIfBlank } from '../../assets.utils';

export interface PortfolioDialogData {
  mode: 'create' | 'update';
  portfolio?: Portfolio;
}

@Component({
  selector: 'vex-portfolio-create-update',
  standalone: true,
  imports: [
    CommonModule,
    ReactiveFormsModule,
    MatDialogModule,
    MatButtonModule,
    MatIconModule,
    MatInputModule,
    FormlyModule,
    FormlyMaterialModule,
    TranslateModule
  ],
  templateUrl: './portfolio-create-update.component.html'
})
export class PortfolioCreateUpdateComponent implements OnInit {
  form = new FormGroup({});
  fields: FormlyFieldConfig[] = portfolioFormlyFields();
  model: Record<string, unknown> = {};
  mode: 'create' | 'update' = 'create';

  constructor(
    @Inject(MAT_DIALOG_DATA) public readonly data: PortfolioDialogData,
    private readonly dialogRef: MatDialogRef<PortfolioCreateUpdateComponent>
  ) {}

  ngOnInit(): void {
    this.mode = this.data?.mode ?? 'create';
    const portfolio = this.data?.portfolio;

    this.model = {
      name: portfolio?.name ?? '',
      manager: portfolio?.manager ?? '',
      currency: portfolio?.currency ?? 'XOF',
      description: portfolio?.description ?? '',
      is_active: portfolio?.is_active ?? true
    };
  }

  get titleKey(): string {
    return this.mode === 'create'
      ? 'assets.portfolios.create_title'
      : 'assets.portfolios.edit_title';
  }

  submit(): void {
    if (this.form.invalid) {
      return;
    }

    const payload: PortfolioWriteModel = {
      name: `${this.model['name'] ?? ''}`.trim(),
      manager: nullIfBlank(this.model['manager']),
      currency: nullIfBlank(this.model['currency']),
      description: nullIfBlank(this.model['description']),
      is_active: this.model['is_active'] === true
    };

    this.dialogRef.close(payload);
  }
}
