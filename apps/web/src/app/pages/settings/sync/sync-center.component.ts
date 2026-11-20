import { DatePipe, NgTemplateOutlet } from '@angular/common';
import { ChangeDetectionStrategy, Component, computed, inject, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MatDialog } from '@angular/material/dialog';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatInputModule } from '@angular/material/input';
import { MatRadioModule } from '@angular/material/radio';
import { TranslateModule } from '@ngx-translate/core';
import { firstValueFrom } from 'rxjs';
import { ConnectivityService } from 'src/app/core/offline/connectivity.service';
import { AccountStateService } from 'src/app/core/offline/account-state.service';
import { IdPoolService } from 'src/app/core/offline/id-pool.service';
import { OutboxService } from 'src/app/core/offline/outbox.service';
import {
  Choice,
  OUTBOX_COLUMN_TYPES,
  OUTBOX_STALE_DAYS,
  OutboxEntry,
  OutboxKind,
  columnLabel,
  groupOf,
  kindOf,
  parseTyped,
  rowLabel,
  sameValue
} from 'src/app/core/offline/outbox-model';
import { OfflineFilesService } from 'src/app/core/offline/offline-files.service';
import { PushService } from 'src/app/core/offline/push.service';
import { formatBytes } from 'src/app/core/offline/storage-quota';
import { ChatQueueEntry } from 'src/app/core/offline/chat-offline-model';
import { ChatOfflineService } from 'src/app/core/offline/chat-offline.service';
import { UploadQueueService } from 'src/app/core/offline/upload-queue.service';
import { QueuedUpload } from 'src/app/core/offline/upload-model';
import { reasonKey } from 'src/app/core/offline/rejection-messages';
import {
  ConfirmDialogComponent,
  ConfirmDialogData
} from 'src/app/pages/ui/confirm-dialog-component/confirm-dialog-component.component';

/** What the person picked for one column, before it is sent: nothing is written until they apply. */
interface Draft {
  mode: 'mine' | 'server' | 'custom' | null;
  text: string;
}

/**
 * The synchronisation centre (step 5): everything the outbox holds, grouped by
 * what it needs: waiting, merged with conflicts left, conflicts, refused, and
 * what was sent recently. Each conflicting column is shown with the value the
 * edit started from, the user's and the server's, and is resolved on its own.
 *
 * Everything shown from the server (values, messages) is interpolated, never
 * bound as HTML.
 */
@Component({
  selector: 'vex-sync-center',
  changeDetection: ChangeDetectionStrategy.OnPush,
  styles: `
    :host {
      display: flex;
      flex-direction: column;
      gap: 24px;
    }
  `,
  imports: [DatePipe, NgTemplateOutlet, FormsModule, MatButtonModule, MatFormFieldModule, MatInputModule, MatRadioModule, TranslateModule],
  template: `
    <section class="sp-card sp-card--flush" data-testid="outbox-section" aria-labelledby="sync-center-title">
      <header class="sp-card__head">
        <h2 class="sp-section__title" id="sync-center-title">{{ 'offline.sync.cards.pending' | translate }}</h2>
      </header>
      <div class="sp-card__body">
      <p class="m-0 text-secondary text-sm">{{ 'outbox.intro' | translate }}</p>
      @if (account.notice(); as notice) {
        @if (notice.reason === 'table_forbidden') {
          <p class="m-0 sp-pill sp-pill--danger" data-testid="account-notice">
            {{ 'offline.account.table_forbidden' | translate: { table: notice.table } }}
          </p>
        }
      }
      @if (push.paused() === 'session') {
        <p class="m-0 sp-pill sp-pill--danger" data-testid="outbox-paused">{{ 'outbox.paused.session' | translate }}</p>
      } @else if (push.paused() === 'account') {
        <p class="m-0 sp-pill sp-pill--danger" data-testid="outbox-paused">{{ 'outbox.paused.account' | translate }}</p>
      }

      <ul class="m-0 flex list-none flex-wrap gap-2 p-0 text-sm" [attr.aria-label]="'outbox.counts.label' | translate" data-testid="center-counts">
        <li class="sp-pill" [class.sp-pill--warn]="counts().pending > 0" data-testid="count-pending">
          {{ 'outbox.counts.pending' | translate: { count: counts().pending } }}
        </li>
        <li class="sp-pill" [class.sp-pill--warn]="counts().sending > 0" data-testid="count-sending">
          {{ 'outbox.counts.sending' | translate: { count: counts().sending } }}
        </li>
        <li class="sp-pill" [class.sp-pill--danger]="counts().merged > 0" data-testid="count-merged">
          {{ 'outbox.counts.merged' | translate: { count: counts().merged } }}
        </li>
        <li class="sp-pill" [class.sp-pill--danger]="counts().conflicts > 0" data-testid="count-conflicts">
          {{ 'outbox.counts.conflicts' | translate: { count: counts().conflicts } }}
        </li>
        <li class="sp-pill" [class.sp-pill--danger]="counts().rejected > 0" data-testid="count-rejected">
          {{ 'outbox.counts.rejected' | translate: { count: counts().rejected } }}
        </li>
        <li class="sp-pill" data-testid="count-done">{{ 'outbox.counts.done' | translate: { count: counts().done } }}</li>
      </ul>

      @if (outbox.entries().length === 0) {
        <p class="m-0 text-secondary text-sm" data-testid="outbox-empty">{{ 'outbox.empty' | translate }}</p>
      }

      @if (pool.tables().length > 0) {
        <div class="flex flex-wrap items-center gap-3 text-sm" data-testid="pool-section">
          <span class="text-secondary">{{ 'outbox.pool.title' | translate }}</span>
          @for (table of pool.tables(); track table) {
            <span class="sp-pill" [class.sp-pill--warn]="(pool.levels()[table] ?? 0) === 0" [attr.data-testid]="'pool-' + table">
              {{ 'outbox.pool.level' | translate: { table: table, count: pool.levels()[table] ?? 0 } }}
            </span>
          }
        </div>
      }

      @for (group of pendingGroups(); track group.kind) {
        <h3 class="m-0 text-sm">{{ 'outbox.pending.' + group.kind | translate: { count: group.entries.length } }}</h3>
        <div class="overflow-x-auto">
          <table class="sp-table" [attr.data-testid]="'outbox-pending-table-' + group.kind">
            <tbody>
              @for (entry of group.entries; track entry.id) {
                <tr [attr.data-testid]="'outbox-pending-' + entry.id">
                  <td>{{ entry.table }} #{{ entry.key }}</td>
                  <td>
                    @if (group.kind === 'delete') {
                      <div>
                        {{ 'outbox.kind.delete' | translate }}
                        @if (label(entry); as name) {
                          <span data-testid="pending-label"> · {{ name }}</span>
                        }
                      </div>
                    } @else if (group.kind === 'insert') {
                      @for (column of columns(entry); track column) {
                        <div>{{ columnName(entry, column) }}: {{ show(entry.changes[column]) }}</div>
                      }
                    } @else {
                      @for (column of columns(entry); track column) {
                        <div>{{ columnName(entry, column) }}: {{ show(entry.base[column]) }} → {{ show(entry.changes[column]) }}</div>
                      }
                    }
                  </td>
                  <td>{{ entry.createdAt | date: 'medium' }}</td>
                  <td>
                    <span class="sp-pill sp-pill--warn">{{ 'outbox.state.' + entry.state | translate }}</span>
                    @if (entry.lastError; as failure) {
                      <span class="text-secondary ml-2" data-testid="pending-failure">{{ 'outbox.last_error' | translate: { message: failure.message } }}</span>
                      <button
                        mat-stroked-button
                        type="button"
                        class="ml-2"
                        data-testid="pending-retry"
                        [disabled]="push.running() || !connectivity.online()"
                        (click)="push.sendNow()"
                      >
                        {{ 'outbox.retry' | translate }}
                      </button>
                    }
                  </td>
                  <td>
                    @if (entry.state === 'pending') {
                      <button mat-stroked-button type="button" data-testid="pending-abandon" (click)="abandon(entry)">
                        {{ 'outbox.abandon' | translate }}
                      </button>
                    }
                  </td>
                </tr>
              }
            </tbody>
          </table>
        </div>
      }

      @if (outbox.stale().length > 0) {
        <h3 class="m-0 text-sm" data-testid="stale-title">{{ 'outbox.stale.title' | translate: { count: outbox.stale().length } }}</h3>
        <p class="m-0 text-secondary text-sm">{{ 'outbox.stale.intro' | translate: { days: staleDays } }}</p>
        <div class="overflow-x-auto">
          <table class="sp-table" data-testid="outbox-stale-table">
            <tbody>
              @for (entry of outbox.stale(); track entry.id) {
                <tr [attr.data-testid]="'outbox-stale-' + entry.id">
                  <td>{{ entry.table }} #{{ entry.key }}</td>
                  <td>
                    <span class="sp-pill">{{ 'outbox.kind.' + kind(entry) | translate }}</span>
                    @if (kind(entry) === 'delete') {
                      @if (label(entry); as name) {
                        <span class="ml-1">{{ name }}</span>
                      }
                    } @else {
                      @for (column of columns(entry); track column) {
                        <div>{{ columnName(entry, column) }}: {{ show(entry.changes[column]) }}</div>
                      }
                    }
                  </td>
                  <td>{{ entry.createdAt | date: 'medium' }}</td>
                  <td>
                    <button
                      mat-flat-button
                      color="primary"
                      type="button"
                      data-testid="stale-send"
                      [disabled]="!connectivity.online()"
                      (click)="sendStale(entry)"
                    >
                      {{ 'outbox.stale.send' | translate }}
                    </button>
                    <button mat-stroked-button type="button" class="ml-2" data-testid="stale-abandon" (click)="abandon(entry)">
                      {{ 'outbox.abandon' | translate }}
                    </button>
                  </td>
                </tr>
              }
            </tbody>
          </table>
        </div>
      }

      </div>
    </section>

    @if (outbox.merged().length > 0 || outbox.wholeConflicts().length > 0) {
    <section class="sp-card sp-card--flush" data-testid="conflicts-section">
      <header class="sp-card__head">
        <h2 class="sp-section__title">{{ 'offline.sync.cards.conflicts' | translate }}</h2>
      </header>
      <div class="sp-card__body">
      @if (outbox.merged().length > 0) {
        <h3 class="m-0 text-sm" data-testid="merged-title">{{ 'outbox.merged.title' | translate: { count: outbox.merged().length } }}</h3>
        <p class="m-0 text-secondary text-sm">{{ 'outbox.merged.intro' | translate }}</p>
        @for (entry of outbox.merged(); track entry.id) {
          <ng-container *ngTemplateOutlet="resolver; context: { $implicit: entry, testid: 'outbox-merged-' }"></ng-container>
        }
      }

      @if (outbox.wholeConflicts().length > 0) {
        <h3 class="m-0 text-sm" data-testid="conflicts-title">{{ 'outbox.conflicts.title' | translate: { count: outbox.wholeConflicts().length } }}</h3>
        <p class="m-0 text-secondary text-sm">{{ 'outbox.conflicts.intro' | translate }}</p>
        @for (entry of outbox.wholeConflicts(); track entry.id) {
          <ng-container *ngTemplateOutlet="resolver; context: { $implicit: entry, testid: 'outbox-conflict-' }"></ng-container>
        }
      }

      </div>
    </section>
    }

    @if (outbox.rejected().length > 0) {
    <section class="sp-card sp-card--flush" data-testid="rejected-section">
      <header class="sp-card__head">
        <h2 class="sp-section__title">{{ 'outbox.rejected.title' | translate: { count: outbox.rejected().length } }}</h2>
      </header>
      <div class="sp-card__body">
          <div class="overflow-x-auto">
          <table class="sp-table" data-testid="outbox-rejected-table">
            <tbody>
              @for (entry of outbox.rejected(); track entry.id) {
                <tr [attr.data-testid]="'outbox-rejected-' + entry.id">
                  <td>{{ entry.table }} #{{ entry.key }}</td>
                  <td>
                    @if (kind(entry) === 'delete') {
                      @if (label(entry); as name) {
                        <div data-testid="rejected-label">{{ name }}</div>
                      }
                    } @else {
                      @for (column of columns(entry); track column) {
                        <div>{{ columnName(entry, column) }}: {{ show(entry.changes[column]) }}</div>
                      }
                    }
                  </td>
                  <td>
                    <span class="sp-pill">{{ 'outbox.kind.' + kind(entry) | translate }}</span>
                    <span data-testid="rejected-reason">
                      @if (reason(entry); as key) {
                        {{ key | translate: { message: entry.lastError?.message } }}
                      } @else {
                        {{ entry.lastError?.message }}
                      }
                    </span>
                  </td>
                  <td>
                    @if (retryable(entry)) {
                      <button mat-stroked-button type="button" data-testid="rejected-retry" (click)="retry(entry)">
                        {{ 'outbox.retry' | translate }}
                      </button>
                    }
                    <button mat-stroked-button type="button" data-testid="rejected-dismiss" (click)="abandon(entry)">
                      {{ 'outbox.abandon' | translate }}
                    </button>
                  </td>
                </tr>
              }
            </tbody>
          </table>
        </div>
      </div>
    </section>
    }

    <section class="sp-card sp-card--flush" data-testid="files-section">
      <header class="sp-card__head">
        <h2 class="sp-section__title">{{ 'offline.sync.cards.files' | translate }}</h2>
      </header>
      <div class="sp-card__body">
      <h3 class="m-0 text-sm" data-testid="uploads-title">{{ 'files.uploads.title' | translate: { count: uploads.uploads().length } }}</h3>
      @if (uploads.uploads().length === 0) {
        <p class="m-0 text-secondary text-sm" data-testid="uploads-empty">{{ 'files.uploads.empty' | translate }}</p>
      } @else {
        <div class="overflow-x-auto">
          <table class="sp-table" data-testid="uploads-table">
            <tbody>
              @for (upload of uploads.uploads(); track upload.id) {
                <tr [attr.data-testid]="'upload-' + upload.id">
                  <td>{{ upload.name }}</td>
                  <td>{{ format(upload.size) }}</td>
                  <td>
                    @if (upload.state !== 'failed') {
                      <progress max="100" [value]="percent(upload)" data-testid="upload-progress" [attr.aria-label]="upload.name"></progress>
                      {{ percent(upload) }} %
                    }
                  </td>
                  <td>
                    <span class="sp-pill" [class.sp-pill--warn]="upload.state !== 'failed'" [class.sp-pill--danger]="upload.state === 'failed'" data-testid="upload-state">
                      {{ 'files.uploads.state.' + upload.state | translate }}
                    </span>
                    @if (upload.lastError; as failure) {
                      <span class="text-secondary ml-2" data-testid="upload-error">{{ failure.message }}</span>
                    }
                  </td>
                  <td>
                    @if (upload.state === 'pending') {
                      <button mat-stroked-button type="button" data-testid="upload-retry" [disabled]="push.running() || !connectivity.online()" (click)="push.sendNow()">
                        {{ 'outbox.retry' | translate }}
                      </button>
                    }
                    @if (upload.state === 'failed') {
                      <button mat-stroked-button type="button" data-testid="upload-dismiss" (click)="uploads.dismiss(upload.id)">
                        {{ 'files.uploads.dismiss' | translate }}
                      </button>
                    } @else {
                      <button mat-stroked-button type="button" class="ml-2" data-testid="upload-cancel" (click)="cancelUpload(upload.id)">
                        {{ 'files.uploads.cancel' | translate }}
                      </button>
                    }
                  </td>
                </tr>
              }
            </tbody>
          </table>
        </div>
      }


      <h3 class="m-0 text-sm" data-testid="kept-title">{{ 'files.kept.title' | translate: { count: kept.files().length, size: format(kept.bytes()) } }}</h3>
      @if (kept.files().length === 0) {
        <p class="m-0 text-secondary text-sm" data-testid="kept-empty">{{ 'files.kept.empty' | translate }}</p>
      } @else {
        <div class="overflow-x-auto">
          <table class="sp-table" data-testid="kept-table">
            <tbody>
              @for (file of kept.files(); track file.bucket + '/' + file.path) {
                <tr data-testid="kept-item">
                  <td>{{ file.name }}</td>
                  <td>{{ format(file.size) }}</td>
                  <td>
                    <button mat-stroked-button type="button" data-testid="kept-remove" (click)="kept.remove(file.bucket, file.path)">
                      {{ 'files.kept.remove' | translate }}
                    </button>
                  </td>
                </tr>
              }
            </tbody>
          </table>
        </div>
      }

      </div>
    </section>

    <section class="sp-card sp-card--flush" data-testid="chat-section">
      <header class="sp-card__head">
        <h2 class="sp-section__title" data-testid="chat-title">{{ 'chat.offline.center.title' | translate: { count: chatEntries().length } }}</h2>
      </header>
      <div class="sp-card__body">
      @if (chatEntries().length === 0) {
        <p class="m-0 text-secondary text-sm" data-testid="chat-empty">{{ 'chat.offline.center.empty' | translate }}</p>
      } @else {
        <div class="overflow-x-auto">
          <table class="sp-table" data-testid="chat-table">
            <tbody>
              @for (entry of chatEntries(); track entry.id) {
                <tr [attr.data-testid]="'chat-' + entry.id">
                  <td data-testid="chat-channel">{{ entry.channelName ?? '—' }}</td>
                  <td>{{ 'chat.offline.center.kind.' + entry.kind | translate }}</td>
                  <td class="truncate" data-testid="chat-text">{{ chatText(entry) }}</td>
                  <td>
                    <span class="sp-pill" [class.sp-pill--warn]="entry.state !== 'failed'" [class.sp-pill--danger]="entry.state === 'failed'" data-testid="chat-state">
                      {{ 'chat.offline.center.state.' + entry.state | translate }}
                    </span>
                    @if (entry.lastError; as failure) {
                      <span class="text-secondary ml-2" data-testid="chat-error">{{ failure.message }}</span>
                    }
                  </td>
                  <td>
                    @if (entry.state === 'failed') {
                      <button mat-stroked-button type="button" data-testid="chat-retry" [disabled]="!connectivity.online()" (click)="chat.retry(entry.id)">
                        {{ 'outbox.retry' | translate }}
                      </button>
                      <button mat-stroked-button type="button" class="ml-2" data-testid="chat-discard" (click)="chat.discard(entry.id)">
                        {{ 'chat.offline.discard' | translate }}
                      </button>
                    }
                  </td>
                </tr>
              }
            </tbody>
          </table>
        </div>
      }

      </div>
    </section>

    <section class="sp-card sp-card--flush" data-testid="history-section">
      <header class="sp-card__head">
        <h2 class="sp-section__title" data-testid="history-title">{{ 'outbox.history.title' | translate: { count: outbox.history().length } }}</h2>
      </header>
      <div class="sp-card__body">
      @if (outbox.history().length === 0) {
        <p class="m-0 text-secondary text-sm" data-testid="history-empty">{{ 'outbox.history.empty' | translate }}</p>
      } @else {
        <div class="overflow-x-auto">
          <table class="sp-table" data-testid="history-table">
            <tbody>
              @for (item of outbox.history(); track item.seq) {
                <tr data-testid="history-item">
                  <td>{{ item.table }} #{{ item.key }}</td>
                  <td>
                    <span class="sp-pill">{{ 'outbox.kind.' + item.kind | translate }}</span>
                    @if (item.merged) {
                      <span class="sp-pill sp-pill--warn ml-1">{{ 'outbox.history.merged' | translate }}</span>
                    }
                  </td>
                  <td>
                    @for (pair of pairs(item.values); track pair[0]) {
                      <div>{{ pair[0] }}: {{ show(pair[1]) }}</div>
                    }
                  </td>
                  <td>{{ item.at | date: 'medium' }}</td>
                </tr>
              }
            </tbody>
          </table>
        </div>
      }
      </div>
    </section>


    <ng-template #resolver let-entry let-testid="testid">
      <div class="flex flex-col gap-2 border p-3" [attr.data-testid]="testid + entry.id">
        <strong>{{ entry.table }} #{{ entry.key }}</strong>
        @if (entry.merged?.length) {
          <p class="m-0 text-sm" data-testid="merged-applied">
            {{ 'outbox.merged.applied' | translate: { columns: mergedNames(entry) } }}
          </p>
        }
        @if (entry.server === null) {
          <p class="m-0 text-secondary text-sm" data-testid="conflict-inaccessible">{{ 'outbox.conflicts.inaccessible' | translate }}</p>
          <div class="flex flex-wrap gap-2">
            <button mat-stroked-button type="button" data-testid="conflict-drop" (click)="abandon(entry)">
              {{ 'outbox.abandon' | translate }}
            </button>
          </div>
        } @else if (kind(entry) === 'delete') {
          <p class="m-0 text-secondary text-sm">{{ 'outbox.conflicts.delete_intro' | translate }}</p>
          <div class="overflow-x-auto">
            <table class="sp-table">
              <thead>
                <tr>
                  <th>{{ 'outbox.conflicts.column' | translate }}</th>
                  <th>{{ 'outbox.conflicts.mine' | translate }}</th>
                  <th>{{ 'outbox.conflicts.theirs' | translate }}</th>
                </tr>
              </thead>
              <tbody>
                @for (column of columns(entry); track column) {
                  <tr>
                    <td>{{ columnName(entry, column) }}</td>
                    <td data-testid="conflict-mine">{{ show(entry.base[column]) }}</td>
                    <td data-testid="conflict-theirs">{{ show(entry.server?.[column]) }}</td>
                  </tr>
                }
              </tbody>
            </table>
          </div>
          <div class="flex flex-wrap gap-2">
            <button mat-flat-button color="primary" type="button" data-testid="conflict-keep" (click)="outbox.keepMine(entry.id)">
              {{ 'outbox.conflicts.delete_anyway' | translate }}
            </button>
            <button mat-stroked-button type="button" data-testid="conflict-take" (click)="outbox.takeTheirs(entry.id)">
              {{ 'outbox.conflicts.keep_server_row' | translate }}
            </button>
            <button mat-stroked-button type="button" data-testid="conflict-abandon" (click)="abandon(entry)">
              {{ 'outbox.abandon' | translate }}
            </button>
          </div>
        } @else {
          @for (column of columns(entry); track column) {
            <fieldset class="m-0 flex flex-col gap-2 border p-3" [attr.data-testid]="'column-' + column">
              <legend class="px-1 text-sm font-medium">{{ columnName(entry, column) }}</legend>
              <dl class="m-0 grid gap-x-4 gap-y-1 text-sm" style="grid-template-columns: max-content 1fr">
                <dt class="text-secondary">{{ 'outbox.resolve.base' | translate }}</dt>
                <dd class="m-0" data-testid="conflict-base">{{ show(entry.base[column]) }}</dd>
                <dt class="text-secondary">{{ 'outbox.conflicts.mine' | translate }}</dt>
                <dd class="m-0" data-testid="conflict-mine">{{ show(entry.changes[column]) }}</dd>
                <dt class="text-secondary">{{ 'outbox.conflicts.theirs' | translate }}</dt>
                <dd class="m-0" data-testid="conflict-theirs">
                  @if (hasServerValue(entry, column)) {
                    {{ show(entry.server?.[column]) }}
                  } @else {
                    <em>{{ 'outbox.resolve.hidden' | translate }}</em>
                  }
                </dd>
              </dl>
              @if (grouped(entry, column); as together) {
                <p class="m-0 text-secondary text-sm" data-testid="group-note">{{ 'outbox.resolve.group' | translate: { columns: together } }}</p>
              }
              <mat-radio-group
                class="flex flex-wrap gap-x-4"
                [attr.aria-label]="'outbox.resolve.choose' | translate: { column: column }"
                [ngModel]="draft(entry, column).mode"
                (ngModelChange)="pick(entry, column, $event)"
              >
                <mat-radio-button value="mine" data-testid="choose-mine" [disabled]="!hasServerValue(entry, column)">{{ 'outbox.resolve.mine' | translate }}</mat-radio-button>
                <mat-radio-button value="server" data-testid="choose-server">{{ 'outbox.resolve.server' | translate }}</mat-radio-button>
                @if (typable(entry, column)) {
                  <mat-radio-button value="custom" data-testid="choose-custom">{{ 'outbox.resolve.custom' | translate }}</mat-radio-button>
                }
              </mat-radio-group>
              @if (draft(entry, column).mode === 'custom') {
                <mat-form-field class="w-full max-w-md" subscriptSizing="dynamic">
                  <mat-label>{{ 'outbox.resolve.typed' | translate }}</mat-label>
                  <input
                    matInput
                    data-testid="custom-input"
                    [type]="numeric(entry, column) ? 'number' : 'text'"
                    [ngModel]="draft(entry, column).text"
                    (ngModelChange)="type(entry, column, $event)"
                  />
                  @if (!typedValid(entry, column)) {
                    <mat-error>{{ 'outbox.resolve.invalid' | translate }}</mat-error>
                  }
                </mat-form-field>
              }
            </fieldset>
          }
          <div class="flex flex-wrap gap-2">
            <button
              mat-flat-button
              color="primary"
              type="button"
              data-testid="resolve-apply"
              [disabled]="!ready(entry)"
              (click)="apply(entry)"
            >
              {{ 'outbox.resolve.apply' | translate }}
            </button>
            <button mat-stroked-button type="button" data-testid="conflict-keep" (click)="outbox.keepMine(entry.id)">
              {{ 'outbox.resolve.keep_all' | translate }}
            </button>
            <button mat-stroked-button type="button" data-testid="conflict-take" (click)="outbox.takeTheirs(entry.id)">
              {{ 'outbox.resolve.take_all' | translate }}
            </button>
            <button mat-stroked-button type="button" data-testid="conflict-abandon" (click)="abandon(entry)">
              {{ 'outbox.abandon' | translate }}
            </button>
          </div>
        }
      </div>
    </ng-template>
  `
})
export class SyncCenterComponent {
  protected readonly outbox = inject(OutboxService);
  protected readonly push = inject(PushService);
  protected readonly pool = inject(IdPoolService);
  protected readonly connectivity = inject(ConnectivityService);
  protected readonly account = inject(AccountStateService);
  protected readonly staleDays = OUTBOX_STALE_DAYS;
  protected readonly uploads = inject(UploadQueueService);
  protected readonly kept = inject(OfflineFilesService);
  protected readonly chat = inject(ChatOfflineService);
  /** What was written, edited or deleted in the chat and is not on the server yet (the read markers are not listed). */
  protected readonly chatEntries = computed(() => this.chat.entries().filter((entry) => entry.kind !== 'read'));
  private readonly dialog = inject(MatDialog);

  /** The start of the text of a queued message, as plain text (it is interpolated, never bound as HTML). */
  protected chatText(entry: ChatQueueEntry): string {
    const body = entry.draft?.body ?? '';
    const text = body.length > 80 ? `${body.slice(0, 80)}…` : body;
    const files = entry.draft?.attachments.length ?? 0;
    return files > 0 ? `${text} (+${files})`.trim() : text;
  }

  protected format(bytes: number): string {
    return formatBytes(bytes);
  }

  protected percent(upload: QueuedUpload): number {
    return upload.size === 0 ? 0 : Math.min(100, Math.round((this.uploads.sentOf(upload) / upload.size) * 100));
  }

  /** Abandons a file that was not sent (asks first: the changes that name it are refused). */
  protected async cancelUpload(id: string): Promise<void> {
    const confirmed = await firstValueFrom(
      this.dialog
        .open<ConfirmDialogComponent, ConfirmDialogData, boolean>(ConfirmDialogComponent, {
          data: { message: this.outbox.message('files.uploads.cancel_confirm') }
        })
        .afterClosed()
    );
    if (confirmed === true) {
      await this.uploads.cancel(id);
    }
  }

  /** The choices being made, by entry then column. Lost with the screen: nothing is sent until "apply". */
  private readonly drafts = signal<Record<string, Record<string, Draft>>>({});

  protected readonly counts = computed(() => ({
    pending: this.outbox.entries().filter((entry) => entry.state === 'pending').length,
    sending: this.outbox.entries().filter((entry) => entry.state === 'sending').length,
    merged: this.outbox.merged().length,
    conflicts: this.outbox.wholeConflicts().length,
    rejected: this.outbox.rejected().length,
    done: this.outbox.history().length
  }));

  /** The waiting changes, edits, creations and deletions apart. */
  protected readonly pendingGroups = computed<{ kind: OutboxKind; entries: OutboxEntry[] }[]>(() =>
    [
      { kind: 'update' as const, entries: this.outbox.pendingEdits() },
      { kind: 'insert' as const, entries: this.outbox.pendingCreations() },
      { kind: 'delete' as const, entries: this.outbox.pendingDeletions() }
    ].filter((group) => group.entries.length > 0)
  );

  protected kind(entry: OutboxEntry): OutboxKind {
    return kindOf(entry);
  }

  /** The name a person knows a column by (the field key of a record of a module). */
  protected columnName(entry: OutboxEntry, column: string): string {
    return columnLabel(entry.table, column);
  }

  protected mergedNames(entry: OutboxEntry): string {
    return (entry.merged ?? []).map((column) => columnLabel(entry.table, column)).join(', ');
  }

  /** The columns an entry is about; for a delete in conflict, the ones that differ on the server. */
  protected columns(entry: OutboxEntry): string[] {
    if (kindOf(entry) === 'delete') {
      const server = entry.server ?? {};
      const base = entry.base ?? {};
      return Object.keys(base).filter((column) => !sameValue(base[column], server[column]));
    }
    return Object.keys(entry.changes ?? {});
  }

  /** What to call the row: a name-like column of what the device knows of it, not a dump of every column. */
  protected label(entry: OutboxEntry): string | null {
    return rowLabel(entry);
  }

  /** "Send anyway": the person accepts to send a change older than the ledger retention. */
  protected async sendStale(entry: OutboxEntry): Promise<void> {
    if (await this.outbox.sendStale(entry.id)) {
      void this.push.sendNow();
    }
  }

  protected pairs(values: Record<string, unknown>): [string, unknown][] {
    return Object.entries(values);
  }

  protected show(value: unknown): string {
    if (value === null || value === undefined) {
      return '∅';
    }
    return typeof value === 'object' ? JSON.stringify(value) : String(value);
  }

  /** The translation key of the plain-language reason of a refusal, null to show the server's message. */
  protected reason(entry: OutboxEntry): string | null {
    return reasonKey(entry.lastError?.code);
  }

  protected retryable(entry: OutboxEntry): boolean {
    return this.outbox.retryable().some((candidate) => candidate.id === entry.id);
  }

  protected async retry(entry: OutboxEntry): Promise<void> {
    if (await this.outbox.retry(entry.id)) {
      void this.push.sendNow();
    }
  }

  /** "Abandon": asks first, then drops the change (a refused one is only a message). */
  protected async abandon(entry: OutboxEntry): Promise<void> {
    const confirmed = await firstValueFrom(
      this.dialog
        .open<ConfirmDialogComponent, ConfirmDialogData, boolean>(ConfirmDialogComponent, {
          data: { message: this.outbox.message('outbox.abandon_confirm') }
        })
        .afterClosed()
    );
    if (confirmed === true) {
      await this.outbox.discard(entry.id);
      this.forget(entry);
    }
  }

  // ---- per-column resolution

  protected hasServerValue(entry: OutboxEntry, column: string): boolean {
    return entry.server !== null && column in entry.server;
  }

  protected typable(entry: OutboxEntry, column: string): boolean {
    return OUTBOX_COLUMN_TYPES[entry.table]?.[column] !== undefined && groupOf(entry.table, column).length === 1 && this.hasServerValue(entry, column);
  }

  protected numeric(entry: OutboxEntry, column: string): boolean {
    return OUTBOX_COLUMN_TYPES[entry.table]?.[column] === 'number';
  }

  /** The other columns that must be settled with this one (a group), as text, or null. */
  protected grouped(entry: OutboxEntry, column: string): string | null {
    const members = groupOf(entry.table, column).filter((member) => member in entry.changes);
    return members.length > 1 ? members.join(', ') : null;
  }

  protected draft(entry: OutboxEntry, column: string): Draft {
    return this.drafts()[entry.id]?.[column] ?? { mode: null, text: '' };
  }

  protected pick(entry: OutboxEntry, column: string, mode: Draft['mode']): void {
    this.drafts.update((all) => {
      const mine = { ...(all[entry.id] ?? {}) };
      // A group moves as one: the same side for every member.
      for (const member of groupOf(entry.table, column).filter((name) => name in entry.changes)) {
        mine[member] = { mode, text: mine[member]?.text ?? '' };
      }
      return { ...all, [entry.id]: mine };
    });
  }

  protected type(entry: OutboxEntry, column: string, text: unknown): void {
    this.drafts.update((all) => ({
      ...all,
      [entry.id]: { ...(all[entry.id] ?? {}), [column]: { mode: 'custom', text: String(text ?? '') } }
    }));
  }

  protected typedValid(entry: OutboxEntry, column: string): boolean {
    return parseTyped(entry.table, column, this.draft(entry, column).text) !== null;
  }

  /** Every column has a choice and every typed value is acceptable. */
  protected ready(entry: OutboxEntry): boolean {
    return Object.keys(entry.changes).every((column) => {
      const draft = this.draft(entry, column);
      return draft.mode !== null && (draft.mode !== 'custom' || this.typedValid(entry, column));
    });
  }

  /** The choices as the store takes them, null while something is not decided. */
  choices(entry: OutboxEntry): Record<string, Choice> | null {
    const choices: Record<string, Choice> = {};
    for (const column of Object.keys(entry.changes)) {
      const draft = this.draft(entry, column);
      if (draft.mode === 'mine' || draft.mode === 'server') {
        choices[column] = { mode: draft.mode };
      } else if (draft.mode === 'custom') {
        const value = parseTyped(entry.table, column, draft.text);
        if (value === null) {
          return null;
        }
        choices[column] = { mode: 'custom', value };
      } else {
        return null;
      }
    }
    return choices;
  }

  protected async apply(entry: OutboxEntry): Promise<void> {
    const choices = this.choices(entry);
    if (choices !== null && (await this.outbox.resolve(entry.id, choices))) {
      this.forget(entry);
    }
  }

  private forget(entry: OutboxEntry): void {
    this.drafts.update(({ [entry.id]: _dropped, ...rest }) => rest);
  }
}
