import {
  Component,
  OnInit,
  OnDestroy,
  ChangeDetectionStrategy,
  ChangeDetectorRef,
  Input
} from '@angular/core';
import { CommonModule } from '@angular/common';
import { ReactiveFormsModule } from '@angular/forms';
import { FieldType, FieldTypeConfig, FormlyModule } from '@ngx-formly/core';
import { MatSelectModule } from '@angular/material/select';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatIconModule } from '@angular/material/icon';
import { MatInputModule } from '@angular/material/input';
import { MatButtonModule } from '@angular/material/button';
import { MatProgressSpinnerModule } from '@angular/material/progress-spinner';
import { TranslateModule } from '@ngx-translate/core';
import { Subject } from 'rxjs';
import { takeUntil } from 'rxjs/operators';

import { UsersService } from '../../../pages/users/users.service';
import { Representative } from '../../../pages/users/representatives.resolver';

export interface RepresentativesSelectFieldConfig extends FieldTypeConfig {
  props: {
    label?: string;
    placeholder?: string;
    searchPlaceholder?: string;
    closeButtonLabel?: string;
    noResultsLabel?: string;
    description?: string;
    required?: boolean;
    multiple?: boolean;
    options?: any[];
    valueProp?: string;
    labelProp?: string;
    icon?: string;
    preloadedRepresentatives?: Representative[];
  };
}

@Component({
  selector: 'vex-representatives-select',
  standalone: true,
  imports: [
    CommonModule,
    ReactiveFormsModule,
    MatSelectModule,
    MatFormFieldModule,
    MatIconModule,
    MatInputModule,
    MatButtonModule,
    MatProgressSpinnerModule,
    TranslateModule,
    FormlyModule
  ],
  templateUrl: './representatives-select.component.html',
  styleUrls: ['./representatives-select.component.scss'],
  changeDetection: ChangeDetectionStrategy.OnPush
})
export class RepresentativesSelectComponent
  extends FieldType<RepresentativesSelectFieldConfig>
  implements OnInit, OnDestroy
{
  representatives: Representative[] = [];
  filteredRepresentatives: Representative[] = [];
  searchTerm = '';
  loading = false;

  private destroy$ = new Subject<void>();

  constructor(
    private usersService: UsersService,
    private cdr: ChangeDetectorRef
  ) {
    super();
  }

  ngOnInit(): void {
    // Check if representatives are preloaded via props
    if (this.props.preloadedRepresentatives && this.props.preloadedRepresentatives.length > 0) {
      // Filter out the representative with email representant@representant.org
      this.representatives = this.props.preloadedRepresentatives.filter(
        (rep: any) => !rep.name?.includes('representant@representant.org')
      );
      this.updateFilteredRepresentatives();
      this.cdr.markForCheck();
    } else {
      // Fallback: Load representatives from service if not preloaded
      this.loadRepresentatives();
    }
  }

  ngOnDestroy(): void {
    this.destroy$.next();
    this.destroy$.complete();
  }

  /**
   * Load representatives from service
   */
  private loadRepresentatives(): void {
    this.loading = true;
    this.usersService
      .getRepresentants()
      .pipe(takeUntil(this.destroy$))
      .subscribe({
        next: (res: any) => {
          const data = res.data || [];
          // Filter out the representative with email representant@representant.org
          this.representatives = data
            .filter((user: any) => user.email !== 'representant@representant.org')
            .map((user: any) => ({
              id: user.id,
              name: `${user.first_name || ''} ${user.last_name || ''} (${user.email || ''})`.trim()
            }));
          this.updateFilteredRepresentatives();
          this.loading = false;
          this.cdr.markForCheck();
        },
        error: (error: any) => {
          console.error('Error loading representatives:', error);
          this.loading = false;
          this.cdr.markForCheck();
        }
      });
  }

  /**
   * Update filtered representatives based on search term
   * Limit to 5 results when not searching, but always keep selected ones
   */
  private updateFilteredRepresentatives(): void {
    const selectedIds = this.formControl?.value || [];

    if (!this.searchTerm) {
      // Show only first 5 but ALSO include any that are currently selected
      const initial = this.representatives.slice(0, 5);
      const selected = this.representatives.filter((r) =>
        selectedIds.includes(r.id)
      );

      // Merge and remove duplicates using a Set of IDs
      const combined = [...initial, ...selected];
      const uniqueIds = new Set();
      this.filteredRepresentatives = combined.filter((r) => {
        if (uniqueIds.has(r.id)) return false;
        uniqueIds.add(r.id);
        return true;
      });
    } else {
      // Show all matching results when searching
      this.filteredRepresentatives = this.representatives.filter((r) =>
        r.name.toLowerCase().includes(this.searchTerm.toLowerCase())
      );
    }
  }

  /**
   * Filter representatives based on search input
   */
  onSearchInput(event: Event): void {
    const input = event.target as HTMLInputElement;
    this.searchTerm = input.value.trim();
    this.updateFilteredRepresentatives();
    this.cdr.markForCheck();
  }

  /**
   * Close the select panel
   */
  closeSelect(selectRef: any): void {
    selectRef.close();
  }

  /**
   * Get representative names from selected IDs for display in trigger
   */
  getRepresentativeNames(): string {
    const selectedIds = this.formControl.value || [];
    if (!selectedIds || selectedIds.length === 0) {
      return '-';
    }

    const names = selectedIds
      .map((id: number) => {
        const rep = this.representatives.find((r) => r.id === id);
        return rep?.name || '';
      })
      .filter((name: string) => name !== '');

    return names.join(', ');
  }

  /**
   * Get field icon
   */
  get fieldIcon(): string {
    return this.props.icon || 'gavel';
  }

  /**
   * Check if field has error
   */
  get showError(): boolean {
    return (
      this.formControl?.invalid &&
      (this.formControl.dirty || this.formControl.touched)
    );
  }

  /**
   * Check if field is required
   */
  get isRequired(): boolean {
    return this.props.required === true;
  }
}
