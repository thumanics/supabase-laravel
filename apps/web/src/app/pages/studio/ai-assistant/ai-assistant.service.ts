import { HttpClient } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { FeatureFlagsService } from 'src/app/core/features/feature-flags.service';
import { ModuleDefinitionInput } from 'src/app/core/modules/module.model';
import { OPS_API_URL, OpsResult, runOps } from '../ops/ops-http';

export type AiAction = 'sql' | 'policy' | 'module';

/** A row policy as the policy editor takes it. */
export interface AiPolicyDraft {
  table: string;
  name: string;
  command: string;
  roles: string[];
  permissive: boolean;
  using: string | null;
  check: string | null;
}

/** Answer of POST /api/studio/ai/generate: a proposal, never something that ran. */
export interface AiProposal {
  action: AiAction;
  table: string | null;
  /** The proposal as text: a statement, or the JSON of a module. Untrusted: show it as text only. */
  text: string;
  /** `sql` only: false when the statement can change the database. */
  read_only: boolean | null;
  warnings: string[];
  /** `policy`: the fields of the editor; `module`: the input of the composer. */
  draft: AiPolicyDraft | ModuleDefinitionInput | null;
  model: string;
  quota: { limit: number; remaining: number | null };
}

/** Name of the platform brick that carries the assistant (Studio › Modules de la plateforme). */
export const AI_ASSISTANT_FEATURE = 'ai_assistant';

/**
 * Studio › AI assistant: asks the API for a SQL query, a row policy or a
 * module definition written from a sentence. The API only sends schema
 * metadata to the provider, validates the answer and runs nothing; the
 * screens open the proposal in their own editor, which keeps its checks.
 */
@Injectable({ providedIn: 'root' })
export class AiAssistantService {
  private readonly http = inject(HttpClient);
  private readonly features = inject(FeatureFlagsService);
  private readonly url = `${inject(OPS_API_URL)}/studio/ai/generate`;

  /** Is the brick on for this administrator? */
  available(): boolean {
    return this.features.isEnabled(AI_ASSISTANT_FEATURE);
  }

  generate(action: AiAction, prompt: string, table: string | null = null): Promise<OpsResult<AiProposal>> {
    return runOps(this.http.post<{ data: AiProposal }>(this.url, { action, prompt, ...(table ? { table } : {}) }), (body) => body.data);
  }
}
