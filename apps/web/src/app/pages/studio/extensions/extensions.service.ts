import { Injectable, inject } from '@angular/core';
import { OpsResult } from '../ops/ops-http';
import { DatabaseObjectsHttp, ObjectsBody, StatementResult } from '../database-objects/database-objects.http';

export interface PgExtension {
  name: string;
  default_version: string | null;
  installed_version: string | null;
  installed: boolean;
  schema: string | null;
  relocatable: boolean | null;
  comment: string | null;
  /** Required by the database: it cannot be disabled. */
  protected: boolean;
}

export interface ExtensionsMeta {
  schemas: string[];
  default_schema: string;
}

export type ExtensionsBody = ObjectsBody<PgExtension, ExtensionsMeta>;

/** `/api/studio/extensions` (administrators): what the server offers and what this database has. */
@Injectable({ providedIn: 'root' })
export class ExtensionsService {
  private readonly api = inject(DatabaseObjectsHttp);

  list(): Promise<OpsResult<ExtensionsBody>> {
    return this.api.list<PgExtension, ExtensionsMeta>('extensions');
  }

  enable(name: string, schema: string): Promise<OpsResult<StatementResult>> {
    return this.api.post('extensions', { name, schema });
  }

  disable(name: string): Promise<OpsResult<StatementResult>> {
    return this.api.delete(`extensions/${encodeURIComponent(name)}`);
  }
}
