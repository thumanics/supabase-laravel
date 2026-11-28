import { clearRedirectUrl, getAndClearRedirectUrl, isSafeRedirectUrl, saveReturnUrl } from './auth.guard';

describe('return URL of the sign-in', () => {
  beforeEach(() => {
    sessionStorage.removeItem('returnUrl');
    localStorage.removeItem('returnUrl');
  });

  afterEach(() => {
    sessionStorage.removeItem('returnUrl');
    localStorage.removeItem('returnUrl');
  });

  it('accepts an internal path, a colon in its query or fragment included', () => {
    expect(isSafeRedirectUrl('/index/users')).toBe(true);
    expect(isSafeRedirectUrl('/oauth/consent?client_id=1&scope=studio:read')).toBe(true);
    expect(isSafeRedirectUrl('/index/log?from=2026-11-20T10:30:00')).toBe(true);
    expect(isSafeRedirectUrl('/index/m/orders?redirect=https://client.test/cb')).toBe(true);
    expect(isSafeRedirectUrl('/index/chat#t=10:30')).toBe(true);
  });

  it('refuses anything that is not a path of the application', () => {
    expect(isSafeRedirectUrl(null)).toBe(false);
    expect(isSafeRedirectUrl('')).toBe(false);
    expect(isSafeRedirectUrl('index/users')).toBe(false);
    expect(isSafeRedirectUrl('https://evil.test/')).toBe(false);
    expect(isSafeRedirectUrl('javascript:alert(1)')).toBe(false);
    expect(isSafeRedirectUrl('//evil.test/index')).toBe(false);
    expect(isSafeRedirectUrl('/\\evil.test')).toBe(false);
    expect(isSafeRedirectUrl('/index\\..\\evil')).toBe(false);
    // A scheme in the path part is still refused.
    expect(isSafeRedirectUrl('/javascript:alert(1)')).toBe(false);
    expect(isSafeRedirectUrl('/index/x:y?ok=1')).toBe(false);
  });

  it('keeps the URL in the session storage of the tab, never in localStorage', () => {
    saveReturnUrl('/oauth/consent?client_id=1&scope=studio:read');

    expect(sessionStorage.getItem('returnUrl')).toBe('/oauth/consent?client_id=1&scope=studio:read');
    expect(localStorage.getItem('returnUrl')).toBeNull();
  });

  it('does not save the sign-in pages nor an unsafe address', () => {
    saveReturnUrl('/login');
    saveReturnUrl('/login?x=1');
    saveReturnUrl('/index');
    saveReturnUrl('//evil.test/index');
    saveReturnUrl('/index/a:b');

    expect(sessionStorage.getItem('returnUrl')).toBeNull();
  });

  it('gives the URL once, and drops the copy an earlier version left in localStorage', () => {
    localStorage.setItem('returnUrl', '/index/from-an-old-version');
    saveReturnUrl('/index/users?tab=a:b');

    expect(getAndClearRedirectUrl()).toBe('/index/users?tab=a:b');
    expect(getAndClearRedirectUrl()).toBeNull();
    expect(localStorage.getItem('returnUrl')).toBeNull();
  });

  it('never follows the copy of localStorage (it may be another person\'s)', () => {
    localStorage.setItem('returnUrl', '/index/from-an-old-version');

    expect(getAndClearRedirectUrl()).toBeNull();
    expect(localStorage.getItem('returnUrl')).toBeNull();
  });

  it('refuses a stored value that was tampered with', () => {
    sessionStorage.setItem('returnUrl', 'https://evil.test/');

    expect(getAndClearRedirectUrl()).toBeNull();
    expect(sessionStorage.getItem('returnUrl')).toBeNull();
  });

  it('forgets the URL on demand, in both storages', () => {
    saveReturnUrl('/index/users');
    localStorage.setItem('returnUrl', '/index/old');

    clearRedirectUrl();

    expect(sessionStorage.getItem('returnUrl')).toBeNull();
    expect(localStorage.getItem('returnUrl')).toBeNull();
  });
});
