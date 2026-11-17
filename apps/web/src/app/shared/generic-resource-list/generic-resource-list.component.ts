import {
  Component,
  Input,
  OnInit,
  inject,
  DestroyRef,
  signal,
  effect,
  untracked,
  TemplateRef,
  OnChanges,
  ChangeDetectorRef,
  SimpleChanges,
  ChangeDetectionStrategy,
  input,
  output
} from '@angular/core';
import { UntypedFormControl, ReactiveFormsModule } from '@angular/forms';
import { SelectionModel } from '@angular/cdk/collections';
import { MatPaginatorIntl, PageEvent } from '@angular/material/paginator';
import { MatSnackBar } from '@angular/material/snack-bar';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import {
  Subject,
  switchMap,
  catchError,
  of,
  startWith,
  debounceTime,
  filter,
  map,
  pairwise
} from 'rxjs';
import { FormlyFieldConfig } from '@ngx-formly/core';

import { CustomPaginatorIntl } from 'src/app/services/CustomPaginatorIntl';
// Importez vos composants et interfaces partagés
import { DynamicDataTableComponent } from 'src/app/shared/dynamic-data-table/dynamic-data-table.component';
import {
  PaginationConfig,
  ActionEvent,
  RowAction
} from 'src/app/shared/dynamic-data-table/Dynamic-Table-Interface';
import { PaginationStandard } from 'src/app/interfaces/Response-globalServer';
import { PageHeaderComponent } from 'src/app/pages/components/shared/page-header/page-header.component';
import { ResourceService } from './generic-method-interface';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { MatInputModule } from '@angular/material/input';
import { FormlyMatInputModule } from '@ngx-formly/material/input';
import { MatIconModule } from '@angular/material/icon';
import { TableColumn } from '@vex/interfaces/table-column.interface';
import { MatTooltipModule } from '@angular/material/tooltip';
import { MatSelectModule } from '@angular/material/select';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatButtonModule } from '@angular/material/button';
import { FormsModule } from '@angular/forms';
import { ConnectivityService } from 'src/app/core/offline/connectivity.service';
import { isOfflineFailure } from 'src/app/core/offline/offline-errors';
import { WebsocketService } from 'src/app/services/websocket.service';
import { SearchBarComponent } from 'src/app/pages/components/shared/search-bar/search-bar.component';
import { BreadcrumbItem } from '@vex/components/vex-breadcrumbs/vex-breadcrumbs.component';

@Component({
  selector: 'vex-generic-resource-list',
  imports: [
    ReactiveFormsModule,
    PageHeaderComponent,
    DynamicDataTableComponent,
    TranslateModule,
    MatInputModule,
    MatIconModule,
    MatTooltipModule,
    FormlyMatInputModule,
    SearchBarComponent,
    MatSelectModule,
    MatFormFieldModule,
    FormsModule,
    MatButtonModule
  ],
  templateUrl: './generic-resource-list.component.html', // Le template unifié
  styleUrls: ['./generic-resource-list.component.scss'],
  changeDetection: ChangeDetectionStrategy.Eager,
  providers: [{ provide: MatPaginatorIntl, useClass: CustomPaginatorIntl }]
})
export class GenericResourceListComponent<T> implements OnInit, OnChanges {
  private snackbar = inject(MatSnackBar);
  private translate = inject(TranslateService);
  private websocketService = inject(WebsocketService);
  private cdr = inject(ChangeDetectorRef);

  // --- INPUTS : Ce qui configure notre composant ---
  readonly type = input.required<string>();
  readonly formlyFields = input<FormlyFieldConfig[]>([]);
  readonly dataService = input.required<ResourceService<T>>();
  readonly columns = input<TableColumn<T>[]>();
  readonly activeJobsCount = input<number>(0);
  @Input() disableCreateButton: boolean = false;
  readonly disableSelection = input<boolean>(false);
  readonly disableEdit = input<boolean>(false);
  readonly disableDelete = input<boolean>(false);
  /** Passed to the table: read-only columns after those of the form fields. */
  readonly extraColumns = input<TableColumn<T>[]>([]);
  /** Passed to the table: extra entries of the row menu. */
  readonly extraRowActions = input<RowAction[]>([]);
  /** Override the default page size (env default = 5). */
  readonly defaultPageSize = input<number>();
  /** Rendered under a page that brings its own header: no title strip here. */
  readonly embedded = input(false);
  @Input() customTitle?: string; // Titre personnalisé optionnel
  @Input() externalFilters: {
    [key: string]: string | number | boolean | null;
  } = {};
  @Input() filterOptions?: {
    // Options pour la barre de filtre
    items: any[];
    labelKey: string;
    valueKey: string;
    placeholder: string;
    filterKey: string; // La clé utilisée dans externalFilters
  };
  @Input() createButtonTranslationKey: string = '';
  noDataMessage: string = '';
  selectedFilterValue: any = null;

  // --- OUTPUT : Pour remonter les actions au parent ---
  readonly action = output<ActionEvent<T>>();

  // --- Propriétés internes (logique copiée depuis Roles/Permissions) ---
  layoutCtrl = new UntypedFormControl('fullwidth');
  searchCtrl = new UntypedFormControl();
  searchTerm: string = '';
  selection = new SelectionModel<T>(true, []);

  data: T[] = [];
  isLoading = signal(false);
  /** The last read failed because the server is unreachable (shown instead of the table). */
  readonly unavailable = signal(false);
  private readonly connectivity = inject(ConnectivityService);
  private wasUnreachable = false;
  /**
   * The server answers again after having been unreachable: the list reads
   * its data again (what it showed was the local copy, or "not available"),
   * with no manual refresh.
   */
  private readonly recovery = effect(() => {
    const online = this.connectivity.online();
    untracked(() => {
      if (!online) {
        this.wasUnreachable = true;
      } else if (this.wasUnreachable) {
        this.wasUnreachable = false;
        this.refresh();
      }
    });
  });
  isInitialLoad = true; // Pour suivre le premier chargement
  title: string = '';

  pagination: PaginationConfig = {
    current_page: PaginationStandard.current_page,
    per_page: PaginationStandard.pageSize,
    total: PaginationStandard.total
  };

  private readonly destroyRef = inject(DestroyRef);
  private refreshData$ = new Subject<void>();
  private searchTerm$ = new Subject<string>();

  ngOnInit() {
    const defaultPageSize = this.defaultPageSize();
    if (defaultPageSize && defaultPageSize > 0) {
      this.pagination.per_page = defaultPageSize;
    }

    this.translate.onLangChange
      .pipe(takeUntilDestroyed(this.destroyRef))
      .subscribe(() => {
        this.setNoDataMessage();
      });
    this.setNoDataMessage();
    const type = this.type();
    if (type === 'roles' || type === 'permissions' || type === 'user-jobs') {
      this.disableCreateButton = true;
    }

    if (!this.createButtonTranslationKey) {
      const baseType = type.split('/')[0];
      const singularType = baseType.endsWith('s')
        ? baseType.slice(0, -1)
        : baseType;
      this.createButtonTranslationKey = `${singularType}.${singularType}_create`;
    }

    this.fetchData();
    this.updateJobsFinished();
  }

  ngOnChanges(changes: SimpleChanges): void {
    if (changes['externalFilters'] && !changes['externalFilters'].firstChange) {
      if (this.searchTerm) {
        this.searchTerm$.next(this.searchTerm);
      } else {
        this.refreshData$.next();
      }
    }
    // Force change detection when filterOptions changes
    if (changes['filterOptions']) {
      this.cdr.detectChanges();
    }
  }

  updateJobsFinished() {
    this.websocketService.activeJobs$
      .pipe(
        takeUntilDestroyed(this.destroyRef),
        map((jobs) => jobs.length > 0), // Transforme en booléen : y a-t-il des jobs actifs ?
        pairwise(), // Compare la valeur actuelle avec la précédente [précédent, actuel]
        // On ne continue que si on passe de "il y avait des jobs" (true) à "il n'y en a plus" (true)
        filter(([wasProcessing, isNowIdle]) => wasProcessing && !isNowIdle)
      )
      .subscribe(() => {
        this.refresh();
      });
  }

  onPageChange(event: PageEvent) {
    this.isLoading.set(true);
    this.pagination.current_page = event.pageIndex + 1;
    this.pagination.per_page = event.pageSize;
    // Re-run through searchTerm$ — NOT refreshData$. When a filter or search
    // term is active, fetchData() runs the search() branch which ignores
    // refreshData$, so paging on a filtered tab (e.g. ?filter=synced) never
    // reloaded. searchTerm$ re-evaluates whichever branch is active using the
    // page/per_page just set above. (Same reasoning as refresh().)
    this.searchTerm$.next(this.searchTerm ?? '');
  }

  triggerCreateAction(): void {
    this.handleAction({ action: 'create' });
  }

  triggerDeletAction(): void {
    if (this.selection.selected.length > 0) {
      this.handleAction({ action: 'deleteAll', rows: this.selection.selected });
      this.selection.clear();
    }
  }

  setNoDataMessage() {
    const translatedType = this.translate.instant(
      'global.types.' + this.type()
    );
    this.noDataMessage = this.translate.instant('global.no_data', {
      type: translatedType
    });
  }

  handleAction(event: ActionEvent<T>) {
    this.action.emit(event);
  }
  shouldShowSearchBar(): boolean {
    // Cacher la barre de recherche pendant le premier chargement si pas de données
    // Afficher si : données existent OU filtres actifs OU ce n'est plus le premier chargement
    if (this.isInitialLoad && this.data.length === 0) {
      return false;
    }
    return this.data.length > 0 || this.hasActiveFilters();
  }

  hasActiveFilters(): boolean {
    return (
      this.searchTerm !== '' ||
      (this.selectedFilterValue !== null &&
        this.selectedFilterValue !== undefined)
    );
  }

  resetFilters(): void {
    this.searchTerm = '';
    this.searchCtrl.setValue('');
    this.selectedFilterValue = null;
    if (this.filterOptions) {
      const { [this.filterOptions.filterKey]: removed, ...rest } =
        this.externalFilters;
      this.externalFilters = rest;
    }
    this.pagination.current_page = 1;
    // Émettre sur searchTerm$ pour déclencher le rafraîchissement via le flux principal
    this.searchTerm$.next('');
  }

  fetchData() {
    // Combiner les changements de terme de recherche et de filtres
    this.searchTerm$
      .pipe(
        startWith(''),
        debounceTime(300),
        switchMap((searchTerm) => {
          this.isLoading.set(true);
          this.searchTerm = searchTerm;
          const term = searchTerm?.trim();
          const hasFilters = Object.keys(this.externalFilters).length > 0;

          // Utiliser l'endpoint search si on a un terme de recherche OU des filtres actifs
          if (term || hasFilters) {
            const combinedFilters = { ...this.externalFilters };
            return this.dataService()
              .search(
                term || '',
                combinedFilters,
                this.pagination.current_page,
                this.pagination.per_page
              )
              .pipe(
                catchError((error: unknown) => this.failed(error, 'Erreur lors de la recherche.'))
              );
          } else {
            return this.refreshData$.pipe(
              startWith(null),
              // Utilise le service injecté via l'interface
              switchMap(() =>
                this.dataService()
                  .getAll(
                    this.pagination.current_page,
                    this.pagination.per_page,
                    this.externalFilters
                  )
                  .pipe(
                    catchError((error: unknown) =>
                      this.failed(error, 'Erreur lors du chargement des données.')
                    )
                  )
              )
            );
          }
        }),
        takeUntilDestroyed(this.destroyRef)
      )
      .subscribe((response) => {
        if (response) {
          this.unavailable.set(false);
          this.data = (response.data as T[]) || [];
          this.title =
            response.message ||
            this.type().charAt(0).toUpperCase() + this.type().slice(1);

          if (response.pagination) {
            this.pagination = response.pagination;
          } else {
            // Fallback pour la recherche qui ne pagine pas
            this.pagination.total = this.data.length;
            this.pagination.current_page = 1;
          }
        }
        // Marquer que le premier chargement est terminé
        this.isInitialLoad = false;
        this.isLoading.set(false);
        this.cdr.detectChanges();
      });
  }
  /**
   * A read failed. Server unreachable: the list shows "not available offline"
   * (no toast storm, never the empty state). Anything else: the usual toast.
   */
  private failed(error: unknown, message: string) {
    if (isOfflineFailure(error)) {
      this.unavailable.set(true);
      this.data = [];
      this.pagination = { ...this.pagination, total: 0 };
    } else {
      this.unavailable.set(false);
      this.snackbar.open(message, 'Fermer', { duration: 3000 });
    }
    return of(null);
  }

  onSearchChange(term: string): void {
    this.searchTerm$.next(term);
  }

  onFilterChange(value: any): void {
    this.selectedFilterValue = value;
    if (this.filterOptions) {
      // Mettre à jour les filtres externes
      if (value) {
        this.externalFilters = {
          ...this.externalFilters,
          [this.filterOptions.filterKey]: value
        };
      } else {
        // Supprimer le filtre si null
        const { [this.filterOptions.filterKey]: removed, ...rest } =
          this.externalFilters;
        this.externalFilters = rest;
      }
      // Réinitialiser à la première page
      this.pagination.current_page = 1;
      // Rafraîchir les données
      // On force toujours à passer par searchTerm$ pour déclencher le rechargement
      this.searchTerm$.next(this.searchTerm || '');
    }
  }

  public refresh() {
    this.isLoading.set(true);
    // Toujours repasser par searchTerm$ : c'est lui qui ré-évalue la branche
    // active de fetchData() (search() quand un terme OU des filtres sont
    // présents, getAll() sinon). Pousser sur refreshData$ ne fonctionne QUE
    // dans la branche getAll ; avec un filtre actif sans terme (ex.
    // ?filter=pending) la branche search() ignore refreshData$, le fetch ne
    // part jamais et isLoading reste bloqué à true (spinner infini).
    this.searchTerm$.next(this.searchTerm ?? '');
  }

  public clearSelection() {
    this.selection.clear();
  }

  public resetSearch() {
    this.searchCtrl.setValue('');
    this.searchTerm = '';
  }

  public getBreadcrumbs(): (string | BreadcrumbItem)[] {
    const dashboardLabel = this.translate.instant('menu.dashboards');
    const currentPageLabel = this.customTitle
      ? this.translate.instant(this.customTitle)
      : this.translate.instant('menu.' + this.type());

    return [
      // First breadcrumb: Dashboard with link
      {
        label: dashboardLabel,
        link: '/index'
      },
      // Second breadcrumb: Current page without link (just text)
      {
        label: currentPageLabel,
        link: null
      }
    ];
  }
}
