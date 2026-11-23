import { translationNotFoundMessage } from 'src/app/config/translation-config';
import {
  AfterViewInit,
  Component,
  computed,
  DestroyRef,
  inject,
  OnDestroy,
  OnInit,
  signal,
  ChangeDetectionStrategy,
  input,
  viewChild
} from '@angular/core';
import { PageHeaderComponent } from '../components/shared/page-header/page-header.component';
import {
  FormControl,
  FormGroup,
  ReactiveFormsModule,
  UntypedFormControl
} from '@angular/forms';
import { Subject, takeUntil } from 'rxjs';
import { Log } from 'src/app/models/logs.model';
import { MatTableDataSource } from '@angular/material/table';
import {
  PaginationStandard,
  ResponseGlobalServer
} from 'src/app/interfaces/Response-globalServer';
import {
  MatPaginator,
  MatPaginatorIntl,
  PageEvent
} from '@angular/material/paginator';
import { MatSort } from '@angular/material/sort';
import { DashboardService } from '../dashboard/dashboard-analytics/dashboard.service';
import { MatSnackBar } from '@angular/material/snack-bar';
import { TableColumn } from '@vex/interfaces/table-column.interface';
import { WidgetTableComponent } from '../components/widgets/widget-table/widget-table.component';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatInputModule } from '@angular/material/input';
import { MatDatepickerModule } from '@angular/material/datepicker';
import { MatNativeDateModule } from '@angular/material/core';
import { formatDate } from '@angular/common';
import { MatIconModule } from '@angular/material/icon';
import { CustomPaginatorIntl } from 'src/app/services/CustomPaginatorIntl';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { SharedModule } from 'src/app/shared/shared.module';
import { fadeInUp400ms } from '@vex/animations/fade-in-up.animation';
import { stagger40ms } from '@vex/animations/stagger.animation';

@Component({
  selector: 'vex-activity-logs',
  imports: [
    PageHeaderComponent,
    WidgetTableComponent,
    MatFormFieldModule,
    MatInputModule,
    ReactiveFormsModule,
    MatDatepickerModule,
    MatNativeDateModule,
    MatIconModule,
    SharedModule,
    TranslateModule
  ],
  templateUrl: './activity-logs.component.html',
  styleUrl: './activity-logs.component.scss',
  changeDetection: ChangeDetectionStrategy.Eager,
  providers: [{ provide: MatPaginatorIntl, useClass: CustomPaginatorIntl }]
})
export class ActivityLogsComponent implements OnInit, AfterViewInit, OnDestroy {
  private dashboardService = inject(DashboardService);
  private snackbar = inject(MatSnackBar);
  private translate = inject(TranslateService);

  logs: Log[] = [];
  dataSource: MatTableDataSource<Log> = new MatTableDataSource<Log>();
  searchCtrl = new UntypedFormControl();
  defaulPage: number = 1;

  pagination = {
    current_page: PaginationStandard.current_page,
    per_page: PaginationStandard.pageSize,
    total: PaginationStandard.total
  };

  readonly paginator = viewChild(MatPaginator);
  readonly sort = viewChild(MatSort);
  layoutCtrl = new UntypedFormControl('fullwidth');
  private readonly destroyRef = inject(DestroyRef);
  private destroy$ = new Subject<void>();

  rangeGroup = new FormGroup({
    start: new FormControl(),
    end: new FormControl()
  });

  isLoading = signal(false);
  tableData = signal<Log[]>([]);

  readonly columns = input<TableColumn<Log>[]>([
    {
      label: 'log.description',
      property: 'description',
      type: 'text',
      icon: 'description',
      visible: true
    },
    {
      label: 'log.event',
      property: 'event',
      type: 'text',
      icon: 'event_note',
      visible: true
    },
    {
      label: 'log.causer',
      property: 'causer_type',
      type: 'text',
      icon: 'person_outline',
      visible: true
    },
    {
      label: 'log.created_at',
      property: 'created_at',
      type: 'text',
      icon: 'calendar_today',
      visible: true
    }
  ]);

  visibleColumns = computed(() =>
    this.columns()
      .filter((column) => column.visible)
      .map((column) => column.property)
  );

  ngOnInit() {
    this.fetchData(this.defaulPage);
    this.search();
    // The event/description labels are computed: recompute them on a language switch.
    this.translate.onLangChange
      .pipe(takeUntil(this.destroy$))
      .subscribe(() =>
        this.tableData.set(this.logs.map((log) => this.toDisplayRow(log)))
      );
  }
  ngOnDestroy() {
    this.destroy$.next();
    this.destroy$.complete();
  }

  onPageChange(event: PageEvent) {
    this.pagination.current_page = event.pageIndex + 1;
    this.pagination.per_page = event.pageSize;
    this.fetchData(this.pagination.current_page);
  }

  search() {
    this.searchCtrl.valueChanges
      .pipe(takeUntil(this.destroy$))
      .subscribe((search: string) => {
        this.fetchData(1, search);
      });

    this.rangeGroup.valueChanges
      .pipe(takeUntil(this.destroy$))
      .subscribe(() => {
        this.fetchData(1, this.searchCtrl.value);
      });
  }

  fetchData(page: number = 1, search: string = '') {
    const sortValue = this.sort();
    const sort = sortValue?.active;
    const order = sortValue?.direction;
    const start = this.rangeGroup.get('start')?.value;
    const end = this.rangeGroup.get('end')?.value;

    const dateDebut = start
      ? formatDate(start, 'yyyy-MM-dd 00:00:00', 'en-US')
      : undefined;

    const dateFin = end
      ? formatDate(end, 'yyyy-MM-dd 23:59:59', 'en-US')
      : undefined;

    this.dashboardService
      .getAllLogs(
        page,
        this.pagination.per_page,
        search,
        sort || 'created_at', // par défaut trié par 'created_at'
        order || 'desc', // ordre décroissant par défaut
        dateDebut,
        dateFin
      )
      .pipe(takeUntil(this.destroy$))
      .subscribe({
        next: (response: ResponseGlobalServer) => {
          this.updateDataSource(response);
          this.isLoading.set(false);
        },
        error: () => {
          this.snackbar.open(
            this.translate.instant('log.load_error'),
            this.translate.instant('global.close'),
            { duration: 3000 }
          );
          this.isLoading.set(false);
        }
      });
  }

  private updateDataSource(response: ResponseGlobalServer) {
    this.logs = (response.data as Log[]) || [];
    this.dataSource.data = this.logs;
    this.tableData.set(this.logs.map((log) => this.toDisplayRow(log)));
    if (response.pagination) {
      this.pagination = response.pagination;
    }
  }

  /**
   * spatie/activitylog stores codes ("created", "updated", "logged in", "login",
   * "POST"...): they are shown as translated labels (log.events / log.actions),
   * the model they apply to in parentheses. Sentences written by the app
   * ("L'administrateur ... a modifié le rôle ...") are kept; an unknown code is made
   * readable ("password_reset" -> "Password reset").
   */
  private toDisplayRow(
    log: Log & { subject_type?: string | null; impersonated_by?: number | null }
  ): Log {
    const description = this.actionLabel(log.description);
    const subject = this.subjectLabel(log.subject_type);
    const labelled =
      description !== log.description && subject
        ? `${description} (${subject})`
        : description;
    // Studio > Voir en tant que: the action was done by an administrator viewing as this account.
    const viaAdmin = log.impersonated_by
      ? ` — ${this.translate.instant('log.impersonated_by', { id: log.impersonated_by })}`
      : '';
    return {
      ...log,
      description: `${labelled}${viaAdmin}`,
      event: log.event ? this.codeLabel('log.events', log.event) : '—'
    };
  }

  private actionLabel(description: string | null | undefined): string {
    if (!description) {
      return '—';
    }
    return this.codeLabel('log.actions', description);
  }

  private subjectLabel(subjectType: string | null | undefined): string {
    if (!subjectType) {
      return '';
    }
    const model = subjectType.split('\\').pop() || subjectType;
    return this.codeLabel('log.subjects', model);
  }

  /** Translation of a code, or the code made readable; free text is returned unchanged. */
  private codeLabel(prefix: string, code: string): string {
    const isCode =
      /^[A-Za-z][A-Za-z_.\- ]{0,40}$/.test(code) && !/[.!?]$/.test(code);
    if (!isCode) {
      return code;
    }
    const key = `${prefix}.${code.trim().replace(/[\s.-]+/g, '_')}`;
    const translated = this.translate.instant(key);
    // A missing key comes back as the key or as `translation-not-found[key]`
    // (MissingTranslationHandlerImpl): both fall back to the readable code.
    if (typeof translated === 'string' && translated !== key && !translated.startsWith(`${translationNotFoundMessage}[`)) {
      return translated;
    }
    const readable = code.replace(/[_.-]+/g, ' ').trim();
    return readable.charAt(0).toUpperCase() + readable.slice(1);
  }

  ngAfterViewInit() {
    const paginator = this.paginator();
    if (paginator) this.dataSource.paginator = paginator;
    const sort = this.sort();
    if (sort) {
      this.dataSource.sort = sort;

      sort.sortChange.pipe(takeUntil(this.destroy$)).subscribe(() => {
        this.fetchData(1, this.searchCtrl.value); // Recharger au tri
      });
    }
  }
}
