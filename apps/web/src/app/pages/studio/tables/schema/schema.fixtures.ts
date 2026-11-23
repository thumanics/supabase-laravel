import { SchemaColumn, SchemaSnapshot, SchemaTable } from './schema.model';

/** Test fixture: a column of the schema with sensible defaults. */
export function schemaColumn(name: string, type: string, overrides: Partial<SchemaColumn> = {}): SchemaColumn {
  return {
    name,
    type,
    nullable: true,
    default: null,
    identity: false,
    primary_key: false,
    unique: false,
    ...overrides
  };
}

export function schemaTable(name: string, columns: SchemaColumn[], overrides: Partial<SchemaTable> = {}): SchemaTable {
  return { name, rls: true, policies: 1, protected: false, columns, ...overrides };
}

/**
 * Test fixture: `notes.author_id → authors.id` and `notes.owner_id → users.id`,
 * `users` being a table of the platform.
 */
export function schemaSnapshot(writable = true): SchemaSnapshot {
  return {
    tables: [
      schemaTable('authors', [
        schemaColumn('id', 'bigint', { primary_key: true, nullable: false, identity: true }),
        schemaColumn('code', 'uuid', { unique: true }),
        schemaColumn('label', 'text')
      ]),
      schemaTable('notes', [
        schemaColumn('id', 'bigint', { primary_key: true, nullable: false, identity: true }),
        schemaColumn('author_id', 'bigint', { nullable: false }),
        schemaColumn('owner_id', 'bigint'),
        schemaColumn('body', 'text')
      ]),
      schemaTable(
        'users',
        [schemaColumn('id', 'bigint', { primary_key: true, nullable: false }), schemaColumn('email', 'character varying(255)')],
        { protected: true }
      )
    ],
    relations: [
      {
        name: 'notes_author_id_fkey',
        table: 'notes',
        columns: ['author_id'],
        foreign_table: 'authors',
        foreign_columns: ['id'],
        on_delete: 'cascade'
      },
      {
        name: 'notes_owner_id_fkey',
        table: 'notes',
        columns: ['owner_id'],
        foreign_table: 'users',
        foreign_columns: ['id'],
        on_delete: 'set_null'
      }
    ],
    meta: {
      writable,
      types: ['text', 'varchar', 'integer', 'bigint', 'boolean', 'date', 'timestamptz', 'uuid', 'jsonb'],
      primary_keys: ['bigint', 'uuid'],
      default_expressions: {
        now: ['timestamp', 'timestamptz', 'date', 'time'],
        current_date: ['date'],
        gen_random_uuid: ['uuid']
      },
      on_delete: ['restrict', 'cascade', 'set_null']
    }
  };
}
