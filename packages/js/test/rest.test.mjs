import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import { createClient, serializeParams, filterExpression, parseContentRange } from '../dist/esm/index.js';
import { json, mockFetch } from './helpers.mjs';

const client = (handler = () => []) => {
  const fetch = mockFetch(handler);
  return { db: createClient('https://api.test', { fetch, auth: { persistSession: false } }), fetch };
};
const query = (builder) => decodeURIComponent(builder.toRequest().query);

describe('query string building', () => {
  const { db } = client();
  const t = () => db.from('users');

  it('encodes every filter operator', () => {
    assert.equal(query(t().select().eq('a', 1)), 'select=*&a=eq.1');
    assert.equal(query(t().select().neq('a', 'x')), 'select=*&a=neq.x');
    assert.equal(query(t().select().gt('a', 1)), 'select=*&a=gt.1');
    assert.equal(query(t().select().gte('a', 1)), 'select=*&a=gte.1');
    assert.equal(query(t().select().lt('a', 1)), 'select=*&a=lt.1');
    assert.equal(query(t().select().lte('a', 1)), 'select=*&a=lte.1');
    assert.equal(query(t().select().like('a', 'x%')), 'select=*&a=like.x%');
    assert.equal(query(t().select().ilike('a', '%x%')), 'select=*&a=ilike.%x%');
    assert.equal(query(t().select().is('a', null)), 'select=*&a=is.null');
    assert.equal(query(t().select().is('a', true)), 'select=*&a=is.true');
    assert.equal(query(t().select().in('a', [1, 2, 3])), 'select=*&a=in.(1,2,3)');
  });

  it('quotes reserved characters inside in() lists', () => {
    assert.equal(query(t().select().in('a', ['x,y', 'say "hi"', 'plain'])), 'select=*&a=in.("x,y","say \\"hi\\"",plain)');
  });

  it('negates with not()', () => {
    assert.equal(query(t().select().not('a', 'in', ['x', 'y'])), 'select=*&a=not.in.(x,y)');
    assert.equal(query(t().select().not('a', 'is', null)), 'select=*&a=not.is.null');
  });

  it('keeps repeated keys and their order', () => {
    assert.equal(query(t().select().gte('age', 18).lte('age', 65)), 'select=*&age=gte.18&age=lte.65');
  });

  it('builds logic trees and match()', () => {
    assert.equal(query(t().select().or('status.eq.active, age.gt.18')), 'select=*&or=(status.eq.active,age.gt.18)');
    assert.equal(query(t().select().and('a.eq.1,b.eq.2')), 'select=*&and=(a.eq.1,b.eq.2)');
    assert.equal(query(t().select().match({ a: 1, b: 'x' })), 'select=*&a=eq.1&b=eq.x');
  });

  it('serialises dates in ISO form', () => {
    assert.equal(filterExpression('gt', new Date('2026-01-02T03:04:05.000Z')), 'gt.2026-01-02T03:04:05.000Z');
  });

  it('orders by several columns, with nulls placement', () => {
    assert.equal(query(t().select().order('a').order('b', { ascending: false, nullsFirst: true })), 'select=*&order=a.asc,b.desc.nullsfirst');
    assert.equal(query(t().select().order('a', { nullsFirst: false })), 'select=*&order=a.asc.nullslast');
  });

  it('limits and ranges (range is inclusive)', () => {
    assert.equal(query(t().select().limit(5)), 'select=*&limit=5');
    assert.equal(query(t().select().range(10, 19)), 'select=*&offset=10&limit=10');
  });

  it('removes whitespace from select outside quotes and keeps embeds', () => {
    assert.equal(query(t().select('id, name , roles ( name, perms(*) )')), 'select=id,name,roles(name,perms(*))');
    assert.equal(query(t().select('"my col", x')), 'select="my col",x');
  });

  it('asks for counts and heads', () => {
    const request = t().select('*', { count: 'exact', head: true }).toRequest();
    assert.equal(request.method, 'HEAD');
    assert.equal(request.headers.Prefer, 'count=exact');
  });

  it('builds writes: Prefer, on_conflict, representation', () => {
    const upsert = t().upsert({ id: 1 }, { onConflict: 'id, email' }).toRequest();
    assert.equal(upsert.method, 'POST');
    assert.equal(upsert.headers.Prefer, 'resolution=merge-duplicates');
    assert.equal(decodeURIComponent(upsert.query), 'on_conflict=id,email');
    assert.equal(t().upsert({ id: 1 }, { ignoreDuplicates: true }).toRequest().headers.Prefer, 'resolution=ignore-duplicates');

    const update = t().update({ name: 'x' }).eq('id', 1).select('id').toRequest();
    assert.equal(update.method, 'PATCH');
    assert.equal(update.headers.Prefer, 'return=representation');
    assert.equal(decodeURIComponent(update.query), 'id=eq.1&select=id');
    assert.deepEqual(update.body, { name: 'x' });

    assert.equal(t().delete().eq('id', 1).toRequest().method, 'DELETE');
    assert.equal(t().insert([{ a: 1 }, { a: 2 }]).toRequest().body.length, 2);
  });

  it('asks the singular media type for single()', () => {
    assert.equal(t().select().single().toRequest().headers.Accept, 'application/vnd.pgrst.object+json');
  });

  it('serializeParams percent-encodes values', () => {
    assert.equal(serializeParams([['a', 'x y&z']]), 'a=x%20y%26z');
  });

  it('parses Content-Range', () => {
    assert.equal(parseContentRange('0-9/42'), 42);
    assert.equal(parseContentRange('*/0'), 0);
    assert.equal(parseContentRange('0-9/*'), null);
    assert.equal(parseContentRange(null), null);
  });
});

describe('executing requests and mapping { data, error }', () => {
  it('sends to /rest/v1 and maps data and count', async () => {
    const { db, fetch } = client(() => json([{ id: 1 }], { headers: { 'Content-Range': '0-0/42' } }));
    const { data, error, count, status } = await db.from('users').select('id', { count: 'exact' }).eq('x', 1);
    assert.deepEqual(data, [{ id: 1 }]);
    assert.equal(error, null);
    assert.equal(count, 42);
    assert.equal(status, 200);
    assert.equal(fetch.calls[0].url, 'https://api.test/rest/v1/users?select=id&x=eq.1');
    assert.equal(fetch.calls[0].headers.prefer, 'count=exact');
  });

  it('sends the JSON body of an insert and returns the representation', async () => {
    const { db, fetch } = client(() => json([{ id: 9, name: 'n' }], { status: 201 }));
    const { data } = await db.from('t').insert({ name: 'n' }).select();
    assert.deepEqual(data, [{ id: 9, name: 'n' }]);
    assert.deepEqual(fetch.calls[0].json, { name: 'n' });
    assert.equal(fetch.calls[0].headers['content-type'], 'application/json');
  });

  it('maps a PostgREST error body to a typed RestError, never throwing', async () => {
    const { db } = client(() => json({ code: '42501', message: 'denied', details: 'd', hint: 'h' }, { status: 403 }));
    const { data, error } = await db.from('t').select();
    assert.equal(data, null);
    assert.equal(error.name, 'RestError');
    assert.equal(error.code, '42501');
    assert.equal(error.message, 'denied');
    assert.equal(error.hint, 'h');
    assert.equal(error.details, 'd');
    assert.equal(error.status, 403);
  });

  it('uses PT<status> when the body has no code', async () => {
    const { db } = client(() => new Response('Bad gateway', { status: 502 }));
    const { error } = await db.from('t').select();
    assert.equal(error.code, 'PT502');
  });

  it('maps a network failure to network_error with status 0', async () => {
    const { db } = client(() => new TypeError('fetch failed'));
    const { error } = await db.from('t').select();
    assert.equal(error.code, 'network_error');
    assert.equal(error.status, 0);
  });

  it('single() and maybeSingle() check the row count', async () => {
    const two = client(() => [{ id: 1 }, { id: 2 }]);
    const failed = await two.db.from('t').select().single();
    assert.equal(failed.error.code, 'PGRST116');
    assert.equal(failed.data, null);

    const one = client(() => [{ id: 1 }]);
    assert.deepEqual((await one.db.from('t').select().single()).data, { id: 1 });

    const none = client(() => []);
    assert.equal((await none.db.from('t').select().maybeSingle()).data, null);
    assert.equal((await none.db.from('t').select().maybeSingle()).error, null);
    assert.equal((await none.db.from('t').select().single()).error.code, 'PGRST116');
  });

  it('throwOnError() rejects with the RestError', async () => {
    const { db } = client(() => json({ code: 'PGRST205', message: 'no table' }, { status: 404 }));
    await assert.rejects(Promise.resolve(db.from('t').select().throwOnError()), (error) => error.code === 'PGRST205');
  });

  it('handles an empty 204 answer', async () => {
    const { db } = client(() => new Response(null, { status: 204 }));
    const result = await db.from('t').delete().eq('id', 1);
    assert.equal(result.data, null);
    assert.equal(result.error, null);
    assert.equal(result.status, 204);
  });

  it('rpc posts the arguments to /rest/v1/rpc/{fn} and chains modifiers', async () => {
    const { db, fetch } = client(() => [{ id: 1, similarity: 0.9 }]);
    const { data } = await db.rpc('match_documents', { query_text: 'cake', match_count: 5 }).select('id,similarity').eq('topic', 'food');
    assert.equal(data[0].similarity, 0.9);
    assert.equal(fetch.calls[0].method, 'POST');
    assert.equal(fetch.calls[0].url, 'https://api.test/rest/v1/rpc/match_documents?select=id%2Csimilarity&topic=eq.food');
    assert.deepEqual(fetch.calls[0].json, { query_text: 'cake', match_count: 5 });
  });

  it('forwards the abort signal', async () => {
    const { db, fetch } = client(() => []);
    const controller = new AbortController();
    await db.from('t').select().abortSignal(controller.signal);
    assert.equal(fetch.calls[0].signal, controller.signal);
  });
});
