import { HttpClient } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { ReauthService } from 'src/app/auth/sign-in/reauth.service';
import { OPS_API_URL, OpsResult, runOps } from '../../ops/ops-http';
import {
  ColumnDraft,
  RelationDraft,
  SchemaMeta,
  SchemaRelation,
  SchemaSnapshot,
  SchemaTable,
  TableDraft
} from './schema.model';

interface SchemaBody {
  data: { tables: SchemaTable[]; relations: SchemaRelation[] };
  meta: SchemaMeta;
}

/** What a change answers: the statements that ran. */
export interface SchemaChange {
  statements: string[];
}

/**
 * Studio › Tables › Schema (`/api/studio/schema`). Reading is open to an
 * administrator; a change needs the switch of the installation and a recent
 * authentication: when the API asks for it, the password is asked once and
 * the change is sent again (`ReauthService`). The API builds the SQL: only
 * names, types and options of its own lists are sent.
 */
@Injectable({ providedIn: 'root' })
export class StudioSchemaService {
  private readonly http = inject(HttpClient);
  private readonly reauth = inject(ReauthService);
  private readonly url = `${inject(OPS_API_URL)}/studio/schema`;

  load(): Promise<OpsResult<SchemaSnapshot>> {
    return runOps(this.http.get<SchemaBody>(this.url, { withCredentials: true }), (body) => ({
      tables: body.data.tables,
      relations: body.data.relations,
      meta: body.meta
    }));
  }

  createTable(draft: TableDraft): Promise<OpsResult<SchemaChange>> {
    return this.change('POST', '/tables', draft);
  }

  addColumn(table: string, draft: ColumnDraft): Promise<OpsResult<SchemaChange>> {
    return this.change('POST', `/tables/${encodeURIComponent(table)}/columns`, draft);
  }

  renameColumn(table: string, column: string, name: string, cascade: boolean): Promise<OpsResult<SchemaChange>> {
    return this.change('PATCH', this.columnPath(table, column), { name, cascade });
  }

  dropColumn(table: string, column: string, cascade: boolean): Promise<OpsResult<SchemaChange>> {
    return this.change('DELETE', this.columnPath(table, column), { cascade });
  }

  addRelation(table: string, draft: RelationDraft): Promise<OpsResult<SchemaChange>> {
    return this.change('POST', `/tables/${encodeURIComponent(table)}/foreign-keys`, draft);
  }

  dropRelation(table: string, name: string): Promise<OpsResult<SchemaChange>> {
    return this.change('DELETE', `/tables/${encodeURIComponent(table)}/foreign-keys/${encodeURIComponent(name)}`, {});
  }

  private columnPath(table: string, column: string): string {
    return `/tables/${encodeURIComponent(table)}/columns/${encodeURIComponent(column)}`;
  }

  private change(method: 'POST' | 'PATCH' | 'DELETE', path: string, body: object): Promise<OpsResult<SchemaChange>> {
    return this.reauth.run(() =>
      runOps(
        this.http.request<{ data: SchemaChange }>(method, `${this.url}${path}`, { body, withCredentials: true }),
        (answer) => answer.data
      )
    );
  }
}
