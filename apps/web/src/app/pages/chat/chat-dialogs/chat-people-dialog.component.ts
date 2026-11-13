import { ChangeDetectionStrategy, Component, DestroyRef, inject, signal } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { FormControl, ReactiveFormsModule } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MatCheckboxModule } from '@angular/material/checkbox';
import { MAT_DIALOG_DATA, MatDialogModule, MatDialogRef } from '@angular/material/dialog';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatIconModule } from '@angular/material/icon';
import { MatInputModule } from '@angular/material/input';
import { TranslateModule } from '@ngx-translate/core';
import { debounceTime, distinctUntilChanged, startWith, switchMap } from 'rxjs';
import { ChatApiService } from '../chat-api.service';
import { ChatProfile, initials, profileName } from '../chat.models';

export interface ChatPeopleDialogData {
  /** Already translated. */
  title: string;
  confirmLabel: string;
  /** One account (a direct conversation) or several (an invitation). */
  multiple: boolean;
  /** Accounts not to offer (already members). */
  exclude?: number[];
}

/**
 * People picker: searches the accounts by name (GET /api/chat/users, names
 * only) and closes with the chosen ones.
 */
@Component({
  selector: 'vex-chat-people-dialog',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [ReactiveFormsModule, MatButtonModule, MatCheckboxModule, MatDialogModule, MatFormFieldModule, MatIconModule, MatInputModule, TranslateModule],
  template: `
    <h2 mat-dialog-title>{{ data.title }}</h2>
    <mat-dialog-content>
      <mat-form-field appearance="outline" subscriptSizing="dynamic" class="mt-2 w-full">
        <mat-label>{{ 'chat.people.search' | translate }}</mat-label>
        <mat-icon matIconPrefix class="icon-sm" svgIcon="mat:search"></mat-icon>
        <input matInput cdkFocusInitial autocomplete="off" [formControl]="term" data-testid="people-search" />
      </mat-form-field>

      <ul class="chat-people mt-3" data-testid="people-list">
        @for (person of people(); track person.id) {
          <li>
            @if (data.multiple) {
              <mat-checkbox [checked]="selected().has(person.id)" (change)="toggle(person)">
                {{ name(person) }}
              </mat-checkbox>
            } @else {
              <button type="button" class="sp-aside__item" (click)="dialogRef.close([person])">
                <span class="flex items-center gap-2">
                  <span class="chat-avatar chat-avatar--sm" aria-hidden="true">{{ avatar(person) }}</span>
                  {{ name(person) }}
                </span>
              </button>
            }
          </li>
        } @empty {
          <li class="sp-muted py-4 text-center">{{ (loading() ? 'global.loading' : 'chat.people.empty') | translate }}</li>
        }
      </ul>
    </mat-dialog-content>
    <mat-dialog-actions align="end">
      <button mat-button type="button" (click)="dialogRef.close()">{{ 'global.cancel' | translate }}</button>
      @if (data.multiple) {
        <button mat-flat-button color="primary" type="button" [disabled]="selected().size === 0" (click)="confirm()" data-testid="people-confirm">
          {{ data.confirmLabel }}
        </button>
      }
    </mat-dialog-actions>
  `
})
export class ChatPeopleDialogComponent {
  protected readonly data = inject<ChatPeopleDialogData>(MAT_DIALOG_DATA);
  protected readonly dialogRef = inject<MatDialogRef<ChatPeopleDialogComponent, ChatProfile[]>>(MatDialogRef);
  private readonly api = inject(ChatApiService);

  protected readonly term = new FormControl('', { nonNullable: true });
  protected readonly people = signal<ChatProfile[]>([]);
  protected readonly loading = signal(true);
  protected readonly selected = signal<ReadonlyMap<number, ChatProfile>>(new Map());

  constructor() {
    const excluded = new Set(this.data.exclude ?? []);

    this.term.valueChanges
      .pipe(
        startWith(''),
        debounceTime(250),
        distinctUntilChanged(),
        switchMap((term) => {
          this.loading.set(true);
          return this.api.users(term.trim());
        }),
        takeUntilDestroyed(inject(DestroyRef))
      )
      .subscribe(({ data }) => {
        this.loading.set(false);
        this.people.set((data ?? []).filter((person) => !excluded.has(person.id)));
      });
  }

  protected name(person: ChatProfile): string {
    return profileName(person);
  }

  protected avatar(person: ChatProfile): string {
    return initials(profileName(person));
  }

  protected toggle(person: ChatProfile): void {
    const next = new Map(this.selected());
    if (!next.delete(person.id)) {
      next.set(person.id, person);
    }
    this.selected.set(next);
  }

  protected confirm(): void {
    this.dialogRef.close([...this.selected().values()]);
  }
}
