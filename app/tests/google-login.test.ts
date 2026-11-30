import { describe, expect, it } from 'vitest';
import { prepareRedirect, readCallback, storageKey } from './flow';

function storage(): Storage {
  const values = new Map<string, string>();
  return {
    get length() { return values.size; },
    clear: () => values.clear(),
    getItem: key => values.get(key) ?? null,
    setItem: (key, value) => { values.set(key, value); },
    removeItem: key => { values.delete(key); },
    key: index => [...values.keys()][index] ?? null
  };
}
const origin = 'https://app.example.test';
const state = 's'.repeat(43);
const proof = 'p'.repeat(43);
const now = 1000;
const authorization = new URL('https://accounts.google.com/o/oauth2/v2/auth');
authorization.search = new URLSearchParams({ state, redirect_uri: origin + '/google-login/callback',
  response_type: 'code', code_challenge_method: 'S256' }).toString();
const callback = new URL(origin + '/google-login/callback?code=fixture&state=' + state);

describe('Google browser-bound authorization', () => {
  it('stores only proof, mode, state and expiry, consumes once', () => {
    const store = storage();
    prepareRedirect(authorization.href, proof, 'login', origin, store, now);
    expect(JSON.parse(store.getItem(storageKey)!)).toEqual({ mode: 'login', state, proof, expiresAt: now + 300000 });
    expect(readCallback(callback, store, now)).toEqual({ mode: 'login', code: 'fixture', state, proof });
    expect(readCallback(callback, store, now)).toBeNull();
  });
  it.each(['https://evil.test/o/oauth2/v2/auth', 'https://accounts.google.com.evil.test/o/oauth2/v2/auth'])('rejects non-Google redirect %s', raw => {
    expect(() => prepareRedirect(raw + authorization.search, proof, 'login', origin, storage(), now)).toThrow();
  });
  it.each([origin + '/google-login/callback?error=access_denied&state=' + state,
    callback.href + '&state=' + state, callback.href + '&code=second',
    callback.href.replace(state, 'x'.repeat(43)), callback.href + '#fragment'])('rejects invalid response and consumes proof: %s', raw => {
    const store = storage();
    prepareRedirect(authorization.href, proof, 'link', origin, store, now);
    expect(readCallback(new URL(raw), store, now)).toBeNull();
    expect(store.getItem(storageKey)).toBeNull();
  });
  it('rejects expired attempt and keeps link separate from login', () => {
    const store = storage();
    prepareRedirect(authorization.href, proof, 'link', origin, store, now);
    expect(readCallback(callback, store, now + 300000)).toBeNull();
    prepareRedirect(authorization.href, proof, 'link', origin, store, now);
    expect(readCallback(callback, store, now)?.mode).toBe('link');
  });
});
