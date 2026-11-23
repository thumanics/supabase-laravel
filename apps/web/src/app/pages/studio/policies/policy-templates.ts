/**
 * Studio › Row policies: starting points for a new policy ("Modèles").
 *
 * A template only produces the content of the editor (name, command, roles,
 * USING, WITH CHECK). Nothing is sent from here: the administrator reviews the
 * draft and saves it through the usual endpoint, which validates it again.
 * Identifiers are always double-quoted and every column a template uses must
 * be one of the columns of the table (or of the membership table) it is
 * built for.
 */
export type PolicyTemplateId = 'public_read' | 'own_rows' | 'own_insert' | 'team_member' | 'signed_in_read' | 'admins_only';

export interface PolicyDraft {
  name: string;
  command: string;
  roles: string[];
  using: string;
  check: string;
}

export interface TemplateTable {
  table: string;
  columns: string[];
}

export interface TemplateOptions {
  /** Owner column (own_rows, own_insert). */
  owner?: string;
  /** select (default), update, delete or all: only for own_rows. */
  command?: string;
  /** team_member: column of the policy table that points at the team. */
  teamColumn?: string;
  /** team_member: the membership table and its two columns. */
  membershipTable?: string;
  membershipTeamColumn?: string;
  membershipUserColumn?: string;
}

export interface PolicyTemplate {
  id: PolicyTemplateId;
  labelKey: string;
  /** Which pickers the dialog shows. */
  needs: ('owner' | 'command' | 'membership')[];
}

export const POLICY_TEMPLATES: PolicyTemplate[] = [
  { id: 'public_read', labelKey: 'studio_policies.tpl_public_read', needs: [] },
  { id: 'own_rows', labelKey: 'studio_policies.tpl_own_rows', needs: ['owner', 'command'] },
  { id: 'own_insert', labelKey: 'studio_policies.tpl_own_insert', needs: ['owner'] },
  { id: 'team_member', labelKey: 'studio_policies.tpl_team_member', needs: ['membership'] },
  { id: 'signed_in_read', labelKey: 'studio_policies.tpl_signed_in_read', needs: [] },
  { id: 'admins_only', labelKey: 'studio_policies.tpl_admins_only', needs: [] }
];

export const OWNER_COLUMN_CANDIDATES = ['user_id', 'created_by', 'owner_id'];
export const TEAM_COLUMN_CANDIDATES = ['team_id', 'organization_id', 'organisation_id', 'org_id'];
export const OWNER_COMMANDS = ['select', 'update', 'delete', 'all'];

/** The identifier, double-quoted (a quote inside it is doubled). */
export function quoteIdentifier(name: string): string {
  return `"${name.replace(/"/g, '""')}"`;
}

/** The first candidate that is a column, else the first column that looks like an owner, else ''. */
export function guessColumn(columns: string[], candidates: string[]): string {
  return candidates.find((candidate) => columns.includes(candidate)) ?? '';
}

function requireColumn(columns: string[], column: string | undefined, label: string): string {
  if (!column || !columns.includes(column)) {
    throw new Error(`Unknown ${label} column: ${column ?? ''}`);
  }
  return column;
}

function draftName(table: string, suffix: string): string {
  return `${table}_${suffix}`.slice(0, 63);
}

/**
 * The draft of a template for a table. `tables` holds every table (the
 * membership table is looked up there). Throws when a column or the
 * membership table is not known: the dialog only offers known ones.
 */
export function buildPolicyDraft(id: PolicyTemplateId, table: TemplateTable, options: TemplateOptions = {}, tables: TemplateTable[] = []): PolicyDraft {
  switch (id) {
    case 'public_read':
      return { name: draftName(table.table, 'public_read'), command: 'select', roles: ['anon', 'authenticated'], using: 'true', check: '' };

    case 'signed_in_read':
      return { name: draftName(table.table, 'signed_in_read'), command: 'select', roles: ['authenticated'], using: 'true', check: '' };

    case 'own_rows': {
      const owner = quoteIdentifier(requireColumn(table.columns, options.owner, 'owner'));
      const command = OWNER_COMMANDS.includes(options.command ?? '') ? (options.command as string) : 'select';
      const expression = `${owner} = auth.uid()`;
      return {
        name: draftName(table.table, `own_${command}`),
        command,
        roles: ['authenticated'],
        using: expression,
        check: command === 'update' || command === 'all' ? expression : ''
      };
    }

    case 'own_insert': {
      const owner = quoteIdentifier(requireColumn(table.columns, options.owner, 'owner'));
      return { name: draftName(table.table, 'own_insert'), command: 'insert', roles: ['authenticated'], using: '', check: `${owner} = auth.uid()` };
    }

    case 'team_member': {
      const teamColumn = requireColumn(table.columns, options.teamColumn, 'team');
      const membership = tables.find((entry) => entry.table === options.membershipTable);
      if (!membership) {
        throw new Error(`Unknown membership table: ${options.membershipTable ?? ''}`);
      }
      const memberTeam = requireColumn(membership.columns, options.membershipTeamColumn, 'membership team');
      const memberUser = requireColumn(membership.columns, options.membershipUserColumn, 'membership user');
      const using =
        `exists (select 1 from ${quoteIdentifier('public')}.${quoteIdentifier(membership.table)} m ` +
        `where m.${quoteIdentifier(memberTeam)} = ${quoteIdentifier(table.table)}.${quoteIdentifier(teamColumn)} ` +
        `and m.${quoteIdentifier(memberUser)} = auth.uid())`;
      return { name: draftName(table.table, 'team_member'), command: 'all', roles: ['authenticated'], using, check: using };
    }

    case 'admins_only':
      return { name: draftName(table.table, 'admins_only'), command: 'all', roles: ['authenticated'], using: "auth.has_role('admin')", check: "auth.has_role('admin')" };
  }
}
