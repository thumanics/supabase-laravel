import { accountState } from './users.component';

describe('accountState', () => {
  const future = new Date(Date.now() + 3_600_000).toISOString();
  const past = new Date(Date.now() - 3_600_000).toISOString();

  it('is active without any restriction', () => {
    expect(accountState({ is_blocked: false, banned_until: null, invitation_status: 'accepted' })).toBe('active');
    expect(accountState(undefined)).toBe('active');
  });

  it('is invited until the invitation is accepted', () => {
    expect(accountState({ invitation_status: 'invited' })).toBe('invited');
  });

  it('is banned only while the ban runs', () => {
    expect(accountState({ banned_until: future, invitation_status: 'invited' })).toBe('banned');
    expect(accountState({ banned_until: past })).toBe('active');
  });

  it('shows a blocked account as blocked whatever else is set', () => {
    expect(accountState({ is_blocked: true, banned_until: future })).toBe('blocked');
  });
});
