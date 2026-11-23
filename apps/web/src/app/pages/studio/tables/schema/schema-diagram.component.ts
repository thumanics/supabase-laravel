import { ChangeDetectionStrategy, Component, computed, inject, output, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MatDialog } from '@angular/material/dialog';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatIconModule } from '@angular/material/icon';
import { MatInputModule } from '@angular/material/input';
import { MatMenuModule } from '@angular/material/menu';
import { MatSnackBar } from '@angular/material/snack-bar';
import { MatTooltipModule } from '@angular/material/tooltip';
import { Router, RouterLink } from '@angular/router';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { firstValueFrom } from 'rxjs';
import { ConfirmDialogComponent } from 'src/app/pages/ui/confirm-dialog-component/confirm-dialog-component.component';
import { OpsResult } from '../../ops/ops-http';
import {
  SchemaEditDialogComponent,
  SchemaEditDialogData,
  SchemaEditMode
} from './schema-edit-dialog.component';
import {
  CARD_WIDTH,
  Point,
  Positions,
  SchemaColumn,
  SchemaRelation,
  SchemaSnapshot,
  SchemaTable,
  cardHeight,
  layout,
  loadPositions,
  relationLabel,
  relationPath,
  relationsOf,
  savePositions
} from './schema.model';
import { SchemaChange, StudioSchemaService } from './studio-schema.service';

interface DrawnRelation {
  relation: SchemaRelation;
  path: string;
}

/** What the pointer is moving: a card, or the whole canvas. */
interface Drag {
  table: string | null;
  pointerX: number;
  pointerY: number;
  origin: Point;
  moved: boolean;
}

const MIN_ZOOM = 0.3;
const MAX_ZOOM = 2;
const POLICIES_URL = '/index/studio/policies';

/**
 * Studio › Tables › Schema: the tables of the `public` schema as cards
 * (columns, types, keys, nullability), their foreign keys as curves, drawn
 * with plain HTML and SVG. A card is dragged by its header and its place is
 * kept in this browser; the canvas is panned by its background and zoomed
 * with the wheel or the buttons; the search dims what does not match.
 *
 * When the installation allows it (`meta.writable`), tables, columns and
 * foreign keys are created and removed from here; the tables of the
 * platform stay read-only. Every rule is the API's: the page only shows its
 * refusals.
 */
@Component({
  selector: 'vex-studio-schema-diagram',
  imports: [
    FormsModule,
    MatButtonModule,
    MatFormFieldModule,
    MatIconModule,
    MatInputModule,
    MatMenuModule,
    MatTooltipModule,
    RouterLink,
    TranslateModule
  ],
  templateUrl: './schema-diagram.component.html',
  styleUrl: './schema-diagram.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush
})
export class SchemaDiagramComponent {
  private readonly service = inject(StudioSchemaService);
  private readonly dialog = inject(MatDialog);
  private readonly snackBar = inject(MatSnackBar);
  private readonly translate = inject(TranslateService);
  private readonly router = inject(Router);

  /** A table, a column or a foreign key changed: the catalogue of the grid is stale. */
  readonly changed = output<void>();

  readonly cardWidth = CARD_WIDTH;
  readonly policiesUrl = POLICIES_URL;

  readonly snapshot = signal<SchemaSnapshot | null>(null);
  readonly loading = signal(true);
  readonly error = signal<string | null>(null);

  readonly search = signal('');
  readonly zoom = signal(1);
  readonly pan = signal<Point>({ x: 24, y: 24 });
  /** Places the user chose, by table name. */
  private readonly saved = signal<Positions>(loadPositions());
  readonly selected = signal<SchemaRelation | null>(null);

  readonly tables = computed(() => this.snapshot()?.tables ?? []);
  readonly writable = computed(() => this.snapshot()?.meta.writable === true);
  readonly positions = computed(() => layout(this.tables(), this.saved()));
  readonly relations = computed<DrawnRelation[]>(() => {
    const tables = this.tables();
    const positions = this.positions();
    return (this.snapshot()?.relations ?? []).flatMap((relation) => {
      const path = relationPath(relation, tables, positions);
      return path === null ? [] : [{ relation, path }];
    });
  });
  /** Names of the tables the search keeps; null: no search. */
  readonly matches = computed<Set<string> | null>(() => {
    const needle = this.search().trim().toLowerCase();
    if (needle === '') {
      return null;
    }
    return new Set(
      this.tables()
        .filter(
          (table) =>
            table.name.toLowerCase().includes(needle) ||
            table.columns.some((column) => column.name.toLowerCase().includes(needle))
        )
        .map((table) => table.name)
    );
  });
  readonly transform = computed(() => `translate(${this.pan().x}px, ${this.pan().y}px) scale(${this.zoom()})`);

  private drag: Drag | null = null;

  constructor() {
    void this.reload();
  }

  async reload(): Promise<void> {
    this.loading.set(true);
    const { data, error } = await this.service.load();
    this.loading.set(false);
    if (error || !data) {
      this.error.set(error?.status === 403 ? 'studio_schema.errors.admin_only' : 'studio_schema.errors.load');
      return;
    }
    this.error.set(null);
    this.snapshot.set(data);
    this.selected.set(null);
  }

  position(table: SchemaTable): Point {
    return this.positions()[table.name] ?? { x: 0, y: 0 };
  }

  height(table: SchemaTable): number {
    return cardHeight(table);
  }

  dimmed(table: SchemaTable): boolean {
    const matches = this.matches();
    return matches !== null && !matches.has(table.name);
  }

  label(relation: SchemaRelation): string {
    return relationLabel(relation);
  }

  isForeignKey(table: SchemaTable, column: SchemaColumn): boolean {
    return (this.snapshot()?.relations ?? []).some(
      (relation) => relation.table === table.name && relation.columns.includes(column.name)
    );
  }

  // ---- Pointer: drag a card, pan the canvas -------------------------------------------

  startDrag(event: PointerEvent, table: SchemaTable | null): void {
    if (event.button !== 0) {
      return;
    }
    event.stopPropagation();
    this.drag = {
      table: table?.name ?? null,
      pointerX: event.clientX,
      pointerY: event.clientY,
      origin: table ? this.position(table) : this.pan(),
      moved: false
    };
  }

  moveDrag(event: PointerEvent): void {
    const drag = this.drag;
    if (!drag) {
      return;
    }
    const dx = event.clientX - drag.pointerX;
    const dy = event.clientY - drag.pointerY;
    drag.moved = drag.moved || Math.abs(dx) + Math.abs(dy) > 2;
    if (drag.table === null) {
      this.pan.set({ x: drag.origin.x + dx, y: drag.origin.y + dy });
      return;
    }
    const zoom = this.zoom();
    const name = drag.table;
    this.saved.update((saved) => ({
      ...saved,
      [name]: { x: Math.round(drag.origin.x + dx / zoom), y: Math.round(drag.origin.y + dy / zoom) }
    }));
  }

  endDrag(): void {
    const drag = this.drag;
    this.drag = null;
    if (drag?.table && drag.moved) {
      savePositions(this.saved());
    }
  }

  onWheel(event: WheelEvent): void {
    event.preventDefault();
    this.zoomBy(event.deltaY < 0 ? 1.1 : 1 / 1.1);
  }

  zoomBy(factor: number): void {
    this.zoom.update((zoom) => Math.min(MAX_ZOOM, Math.max(MIN_ZOOM, Math.round(zoom * factor * 100) / 100)));
  }

  resetView(): void {
    this.zoom.set(1);
    this.pan.set({ x: 24, y: 24 });
  }

  /** Forgets the places chosen by hand: back to the grid. */
  resetLayout(): void {
    this.saved.set({});
    savePositions({});
    this.resetView();
  }

  /** Enter in the search box: brings the first match to the top left corner. */
  focusFirstMatch(): void {
    const first = this.tables().find((table) => this.matches()?.has(table.name));
    if (first) {
      const at = this.position(first);
      this.pan.set({ x: 24 - at.x * this.zoom(), y: 24 - at.y * this.zoom() });
    }
  }

  // ---- Changes ---------------------------------------------------------------------------

  async createTable(): Promise<void> {
    if (await this.edit('table')) {
      const ref = this.snackBar.open(
        this.translate.instant('studio_schema.messages.table_created'),
        this.translate.instant('studio_schema.actions.add_policy'),
        { duration: 10000 }
      );
      ref.onAction().subscribe(() => void this.router.navigateByUrl(POLICIES_URL));
    }
  }

  async addColumn(table: SchemaTable): Promise<void> {
    if (await this.edit('column', table)) {
      this.notify('studio_schema.messages.column_added');
    }
  }

  async renameColumn(table: SchemaTable, column: SchemaColumn): Promise<void> {
    if (await this.edit('rename', table, column.name)) {
      this.notify('studio_schema.messages.column_renamed');
    }
  }

  async addRelation(table: SchemaTable, column?: SchemaColumn): Promise<void> {
    if (await this.edit('relation', table, column?.name)) {
      this.notify('studio_schema.messages.relation_added');
    }
  }

  /**
   * Dropping a column loses its data: always confirmed. When foreign keys
   * use it, the confirmation names them and the request says so explicitly
   * (`cascade`): they are dropped with the column, nothing else is.
   */
  async dropColumn(table: SchemaTable, column: SchemaColumn): Promise<void> {
    const relations = relationsOf(this.snapshot()?.relations ?? [], table.name, column.name);
    const confirmed = await this.confirm(
      'studio_schema.confirm.drop_column_title',
      relations.length > 0 ? 'studio_schema.confirm.drop_column_relations' : 'studio_schema.confirm.drop_column',
      { table: table.name, column: column.name, relations: relations.map((relation) => relation.name).join(', ') }
    );
    if (confirmed) {
      await this.apply(this.service.dropColumn(table.name, column.name, relations.length > 0), 'studio_schema.messages.column_dropped');
    }
  }

  async dropRelation(relation: SchemaRelation): Promise<void> {
    const confirmed = await this.confirm('studio_schema.confirm.drop_relation_title', 'studio_schema.confirm.drop_relation', {
      relation: relationLabel(relation)
    });
    if (confirmed) {
      await this.apply(this.service.dropRelation(relation.table, relation.name), 'studio_schema.messages.relation_dropped');
    }
  }

  /** May the selected foreign key be removed? Its own table must be editable. */
  removable(relation: SchemaRelation): boolean {
    return this.writable() && this.tables().find((table) => table.name === relation.table)?.protected === false;
  }

  private async edit(mode: SchemaEditMode, table?: SchemaTable, column?: string): Promise<boolean> {
    const snapshot = this.snapshot();
    if (!snapshot) {
      return false;
    }
    const ref = this.dialog.open<SchemaEditDialogComponent, SchemaEditDialogData, boolean>(SchemaEditDialogComponent, {
      data: { mode, snapshot, table, column },
      width: mode === 'rename' ? '460px' : '760px',
      maxWidth: '95vw'
    });
    const saved = (await firstValueFrom(ref.afterClosed())) === true;
    if (saved) {
      await this.afterChange();
    }
    return saved;
  }

  private async apply(request: Promise<OpsResult<SchemaChange>>, message: string): Promise<void> {
    const { error } = await request;
    if (error) {
      this.snackBar.open(error.message, undefined, { duration: 8000 });
      return;
    }
    this.notify(message);
    await this.afterChange();
  }

  private async afterChange(): Promise<void> {
    await this.reload();
    this.changed.emit();
  }

  private async confirm(title: string, message: string, params: Record<string, string>): Promise<boolean> {
    const ref = this.dialog.open(ConfirmDialogComponent, {
      data: { title: this.translate.instant(title), message: this.translate.instant(message, params) }
    });
    return (await firstValueFrom(ref.afterClosed())) === true;
  }

  private notify(key: string): void {
    this.snackBar.open(this.translate.instant(key), undefined, { duration: 4000 });
  }
}
