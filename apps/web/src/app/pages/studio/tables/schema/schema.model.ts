/**
 * `GET /api/studio/schema`: the tables of the `public` schema as PostgreSQL
 * holds them (not only the ones the Data API exposes), with their foreign
 * keys. The tables that hold secrets are never sent.
 */
export interface SchemaColumn {
  name: string;
  /** `format_type`: `bigint`, `character varying(255)`, `timestamp with time zone`... */
  type: string;
  nullable: boolean;
  default: string | null;
  identity: boolean;
  primary_key: boolean;
  /** Carries a unique index of its own: a foreign key may point at it. */
  unique: boolean;
}

export interface SchemaTable {
  name: string;
  rls: boolean;
  policies: number;
  /** A table of the platform: shown, never changed from here. */
  protected: boolean;
  columns: SchemaColumn[];
}

export type OnDelete = 'restrict' | 'cascade' | 'set_null' | 'no_action' | 'set_default';

export interface SchemaRelation {
  name: string;
  table: string;
  columns: string[];
  foreign_table: string;
  foreign_columns: string[];
  on_delete: OnDelete;
}

export interface SchemaMeta {
  /** config studio.schema.allow_writes: off, the designer is read-only. */
  writable: boolean;
  types: string[];
  primary_keys: string[];
  /** Default expression => the types it suits. */
  default_expressions: Record<string, string[]>;
  on_delete: string[];
}

export interface SchemaSnapshot {
  tables: SchemaTable[];
  relations: SchemaRelation[];
  meta: SchemaMeta;
}

/** A column default as the API takes it; null: none. */
export type ColumnDefault = { kind: 'expression' | 'literal'; value: string } | null;

export interface ColumnDraft {
  name: string;
  type: string;
  nullable: boolean;
  default: ColumnDefault;
}

export interface TableDraft {
  name: string;
  primary_key: string;
  created_at: boolean;
  columns: ColumnDraft[];
}

export interface RelationDraft {
  column: string;
  foreign_table: string;
  foreign_column: string;
  on_delete: string;
}

export interface Point {
  x: number;
  y: number;
}

export type Positions = Record<string, Point>;

/** Same rule as the API (SchemaDesigner::IDENTIFIER). */
export const IDENTIFIER = /^[a-z_][a-z0-9_]{0,62}$/;

export const CARD_WIDTH = 240;
export const CARD_HEADER = 36;
export const CARD_ROW = 24;
const CARD_GAP_X = 90;
const CARD_GAP_Y = 40;
const CURVE = 60;

export const POSITIONS_KEY = 'studio.schema.positions.v1';

export function cardHeight(table: SchemaTable): number {
  return CARD_HEADER + table.columns.length * CARD_ROW + 2;
}

/**
 * Where each card stands: the place the user dragged it to when there is one,
 * otherwise a grid (as many columns as rows, each card under the previous
 * one of its column).
 */
export function layout(tables: readonly SchemaTable[], saved: Positions = {}): Positions {
  const perRow = Math.max(1, Math.ceil(Math.sqrt(tables.length)));
  const bottoms: number[] = new Array<number>(perRow).fill(0);
  const positions: Positions = {};

  tables.forEach((table, index) => {
    const column = index % perRow;
    const auto: Point = { x: column * (CARD_WIDTH + CARD_GAP_X), y: bottoms[column] };
    bottoms[column] += cardHeight(table) + CARD_GAP_Y;
    positions[table.name] = saved[table.name] ?? auto;
  });

  return positions;
}

/**
 * The curve of a foreign key, from the row of its column to the row of the
 * column it points at; null when one end is not drawn. It leaves and enters
 * by the sides that face each other, or loops on the right when the two
 * cards overlap horizontally (a table that references itself).
 */
export function relationPath(
  relation: SchemaRelation,
  tables: readonly SchemaTable[],
  positions: Positions
): string | null {
  const source = tables.find((table) => table.name === relation.table);
  const target = tables.find((table) => table.name === relation.foreign_table);
  const from = positions[relation.table];
  const to = positions[relation.foreign_table];
  if (!source || !target || !from || !to) {
    return null;
  }

  const y1 = from.y + rowCentre(source, relation.columns[0]);
  const y2 = to.y + rowCentre(target, relation.foreign_columns[0]);

  if (Math.abs(from.x - to.x) < CARD_WIDTH) {
    const x1 = from.x + CARD_WIDTH;
    const x2 = to.x + CARD_WIDTH;
    return `M ${x1} ${y1} C ${x1 + CURVE} ${y1}, ${x2 + CURVE} ${y2}, ${x2} ${y2}`;
  }

  const leftToRight = from.x < to.x;
  const x1 = leftToRight ? from.x + CARD_WIDTH : from.x;
  const x2 = leftToRight ? to.x : to.x + CARD_WIDTH;
  const bend = leftToRight ? CURVE : -CURVE;
  return `M ${x1} ${y1} C ${x1 + bend} ${y1}, ${x2 - bend} ${y2}, ${x2} ${y2}`;
}

function rowCentre(table: SchemaTable, column: string | undefined): number {
  const index = Math.max(0, table.columns.findIndex((candidate) => candidate.name === column));
  return CARD_HEADER + index * CARD_ROW + CARD_ROW / 2;
}

/** The positions kept in this browser; nothing when the storage is unavailable or holds something else. */
export function loadPositions(): Positions {
  try {
    const parsed: unknown = JSON.parse(localStorage.getItem(POSITIONS_KEY) ?? '{}');
    if (typeof parsed !== 'object' || parsed === null || Array.isArray(parsed)) {
      return {};
    }
    const positions: Positions = {};
    for (const [name, point] of Object.entries(parsed as Record<string, unknown>)) {
      const candidate = point as Partial<Point> | null;
      if (candidate && Number.isFinite(candidate.x) && Number.isFinite(candidate.y)) {
        positions[name] = { x: Number(candidate.x), y: Number(candidate.y) };
      }
    }
    return positions;
  } catch {
    return {};
  }
}

export function savePositions(positions: Positions): void {
  try {
    localStorage.setItem(POSITIONS_KEY, JSON.stringify(positions));
  } catch {
    // Private window, storage full or blocked: the layout is simply not kept.
  }
}

/** The family a type belongs to for a foreign key: the API joins `text` and `varchar`, nothing else. */
export function typeFamily(type: string): string {
  const base = type.replace(/\(.*\)/, '').trim().toLowerCase();
  return base === 'character varying' || base === 'character' || base === 'varchar' ? 'text' : base;
}

/** Can a column of `source` reference a column of `target`? (The API checks again.) */
export function compatibleTypes(source: string, target: string): boolean {
  return typeFamily(source) === typeFamily(target);
}

/** The foreign keys a column takes part in, on either side. */
export function relationsOf(
  relations: readonly SchemaRelation[],
  table: string,
  column: string
): SchemaRelation[] {
  return relations.filter(
    (relation) =>
      (relation.table === table && relation.columns.includes(column)) ||
      (relation.foreign_table === table && relation.foreign_columns.includes(column))
  );
}

/** `notes.author_id → authors.id` */
export function relationLabel(relation: SchemaRelation): string {
  return `${relation.table}.${relation.columns.join(', ')} → ${relation.foreign_table}.${relation.foreign_columns.join(', ')}`;
}
