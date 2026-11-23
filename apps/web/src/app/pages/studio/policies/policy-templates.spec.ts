import { buildPolicyDraft, guessColumn, quoteIdentifier, OWNER_COLUMN_CANDIDATES, TemplateTable } from './policy-templates';

describe('policy templates', () => {
  const notes: TemplateTable = { table: 'notes', columns: ['id', 'user_id', 'team_id', 'body'] };
  const members: TemplateTable = { table: 'team_members', columns: ['id', 'team_id', 'user_id'] };
  const all = [notes, members];
  const team = { teamColumn: 'team_id', membershipTable: 'team_members', membershipTeamColumn: 'team_id', membershipUserColumn: 'user_id' };

  it('public read: select for anon and authenticated, using true', () => {
    expect(buildPolicyDraft('public_read', notes)).toEqual({ name: 'notes_public_read', command: 'select', roles: ['anon', 'authenticated'], using: 'true', check: '' });
  });

  it('signed-in read: select for authenticated', () => {
    expect(buildPolicyDraft('signed_in_read', notes)).toEqual({ name: 'notes_signed_in_read', command: 'select', roles: ['authenticated'], using: 'true', check: '' });
  });

  it('own rows: quoted owner column = auth.uid(), select by default', () => {
    expect(buildPolicyDraft('own_rows', notes, { owner: 'user_id' })).toEqual({
      name: 'notes_own_select',
      command: 'select',
      roles: ['authenticated'],
      using: '"user_id" = auth.uid()',
      check: ''
    });
  });

  it('own rows: update carries the check, an unknown command falls back to select', () => {
    expect(buildPolicyDraft('own_rows', notes, { owner: 'user_id', command: 'update' }).check).toBe('"user_id" = auth.uid()');
    expect(buildPolicyDraft('own_rows', notes, { owner: 'user_id', command: 'delete' }).check).toBe('');
    expect(buildPolicyDraft('own_rows', notes, { owner: 'user_id', command: 'drop table' }).command).toBe('select');
  });

  it('own insert: with check only', () => {
    expect(buildPolicyDraft('own_insert', notes, { owner: 'user_id' })).toEqual({
      name: 'notes_own_insert',
      command: 'insert',
      roles: ['authenticated'],
      using: '',
      check: '"user_id" = auth.uid()'
    });
  });

  it('team member: exists on the membership table, every identifier quoted', () => {
    const draft = buildPolicyDraft('team_member', notes, team, all);

    expect(draft.command).toBe('all');
    expect(draft.using).toBe('exists (select 1 from "public"."team_members" m where m."team_id" = "notes"."team_id" and m."user_id" = auth.uid())');
    expect(draft.check).toBe(draft.using);
  });

  it('admins only: the has_role check of the RLS package', () => {
    expect(buildPolicyDraft('admins_only', notes)).toEqual(jasmine.objectContaining({ command: 'all', using: "auth.has_role('admin')", check: "auth.has_role('admin')" }));
  });

  it('refuses a column that is not in the table', () => {
    expect(() => buildPolicyDraft('own_rows', notes, { owner: 'nope" or true --' })).toThrowError(/Unknown owner column/);
    expect(() => buildPolicyDraft('team_member', notes, { ...team, membershipTeamColumn: 'x' }, all)).toThrowError(/membership team/);
    expect(() => buildPolicyDraft('team_member', notes, { ...team, membershipTable: 'ghost' }, all)).toThrowError(/membership table/);
  });

  it('quotes identifiers and doubles an embedded quote; guesses the owner column', () => {
    expect(quoteIdentifier('a"b')).toBe('"a""b"');
    expect(guessColumn(['id', 'created_by'], OWNER_COLUMN_CANDIDATES)).toBe('created_by');
    expect(guessColumn(['id'], OWNER_COLUMN_CANDIDATES)).toBe('');
  });
});
