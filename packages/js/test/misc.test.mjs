import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import { describe, it } from 'node:test';
import { createClient } from '../dist/esm/index.js';
import { json, mockFetch } from './helpers.mjs';

const URL = 'https://api.test';
const make = (handler, options = {}) => {
  const fetch = mockFetch(handler);
  return { client: createClient(URL, { fetch, auth: { persistSession: false }, ...options }), fetch };
};

describe('graphql', () => {
  it('posts query, variables and operation name', async () => {
    const { client, fetch } = make(() => ({ data: { notes: [{ id: 1 }] } }));
    const { data, error, errors } = await client.graphql('query Q($n: Int) { notes(first: $n) { id } }', { n: 5 }, { operationName: 'Q' });
    assert.deepEqual(data, { notes: [{ id: 1 }] });
    assert.equal(error, null);
    assert.equal(errors, null);
    assert.equal(fetch.calls[0].url, `${URL}/graphql/v1`);
    assert.deepEqual(fetch.calls[0].json, { query: 'query Q($n: Int) { notes(first: $n) { id } }', variables: { n: 5 }, operationName: 'Q' });
  });

  it('keeps GraphQL errors next to partial data, and maps HTTP failures', async () => {
    const partial = make(() => ({ data: { a: 1, b: null }, errors: [{ message: 'b failed', path: ['b'] }] }));
    const result = await partial.client.graphql('{ a b }');
    assert.equal(result.error, null);
    assert.equal(result.errors[0].message, 'b failed');

    const empty = make(() => ({ data: null, errors: [{ message: 'syntax' }] }));
    assert.equal((await empty.client.graphql('{')).error.code, 'graphql_error');

    const down = make(() => json({ message: 'Unauthenticated.' }, { status: 401 }));
    const failed = await down.client.graphql('{ a }');
    assert.equal(failed.data, null);
    assert.equal(failed.error.status, 401);
  });
});

describe('payments', () => {
  const payment = { id: 'p1', status: 'pending', amount: 1000, currency: 'XAF' };

  it('creates with an Idempotency-Key (given or generated) and reports replays', async () => {
    const { client, fetch } = make((req) => json({ data: payment }, { status: 201, headers: { 'Idempotent-Replayed': req.headers['idempotency-key'] === 'key-12345' ? 'true' : 'false' } }));
    const input = { provider: 'mtn_momo', amount: 1000, currency: 'XAF', phone: '+237600000000' };

    const replay = await client.payments.create(input, { idempotencyKey: 'key-12345' });
    assert.equal(replay.data.replayed, true);
    assert.equal(fetch.calls[0].url, `${URL}/api/payments`);
    assert.equal(fetch.calls[0].headers['idempotency-key'], 'key-12345');
    assert.deepEqual(fetch.calls[0].json, input);

    const fresh = await client.payments.create(input);
    assert.equal(fresh.data.replayed, false);
    assert.match(fetch.calls[1].headers['idempotency-key'], /^[A-Za-z0-9._:-]{8,128}$/);
    assert.equal(fresh.data.idempotencyKey, fetch.calls[1].headers['idempotency-key']);
  });

  it('maps an idempotency conflict', async () => {
    const { client } = make(() => json({ message: 'Key reused', code: 'idempotency_conflict' }, { status: 409 }));
    const { error } = await client.payments.create({ provider: 'x', amount: 1, currency: 'XAF' }, { idempotencyKey: 'abcdefgh' });
    assert.equal(error.name, 'PaymentError');
    assert.equal(error.code, 'idempotency_conflict');
  });

  it('gets and refreshes', async () => {
    const { client, fetch } = make(() => ({ data: payment }));
    assert.equal((await client.payments.get('p1')).data.id, 'p1');
    assert.equal((await client.payments.refresh('p1')).data.status, 'pending');
    assert.deepEqual(fetch.calls.map((c) => `${c.method} ${c.url.replace(URL, '')}`), ['GET /api/payments/p1', 'POST /api/payments/p1/refresh']);
  });
});

describe('sync and client wiring', () => {
  it('pulls and pushes', async () => {
    const { client, fetch } = make(() => ({ cursor: 'c2', tables: {} }));
    await client.sync.pull(['a', 'b'], { cursor: 'c1', limit: 50 });
    assert.equal(fetch.calls[0].url, `${URL}/sync/v1/pull?tables=a%2Cb&cursor=c1&limit=50`);
    await client.sync.push([{ id: 'm1', kind: 'update', table: 'a', key: 1, changes: { x: 1 } }], { id: 1 });
    assert.deepEqual(fetch.calls[1].json, { mutations: [{ id: 'm1', kind: 'update', table: 'a', key: 1, changes: { x: 1 } }], user: { id: 1 } });
  });

  it('sends the apikey and custom headers; accepts the key as a string', async () => {
    const fetch = mockFetch(() => []);
    const client = createClient(`${URL}/`, 'anon-key', { fetch, headers: { 'X-Tenant': 't1' }, auth: { persistSession: false } });
    await client.from('t').select();
    assert.equal(fetch.calls[0].url, `${URL}/rest/v1/t?select=*`);
    assert.equal(fetch.calls[0].headers.apikey, 'anon-key');
    assert.equal(fetch.calls[0].headers['x-tenant'], 't1');
  });

  it('lets the paths be changed', async () => {
    const { client, fetch } = make(() => [], { paths: { rest: '/data' } });
    await client.from('t').select();
    assert.equal(fetch.calls[0].url, `${URL}/data/t?select=*`);
  });

  it('works through require() (CommonJS build)', async () => {
    const require = createRequire(import.meta.url);
    const cjs = require('../dist/cjs/index.js');
    const fetch = mockFetch(() => [{ id: 1 }]);
    const client = cjs.createClient(URL, { fetch, auth: { persistSession: false } });
    assert.deepEqual((await client.from('t').select()).data, [{ id: 1 }]);
    assert.equal(typeof cjs.RealtimeClient, 'function');
  });
});
