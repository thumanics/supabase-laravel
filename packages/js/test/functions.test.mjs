import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import { createClient, FunctionsFetchError, FunctionsHttpError, FunctionsRelayError } from '../dist/esm/index.js';
import { json, mockFetch } from './helpers.mjs';

const URL = 'https://api.test';
const make = (handler, options = {}) => {
  const fetch = mockFetch(handler);
  return { client: createClient(URL, { fetch, auth: { persistSession: false }, ...options }), fetch };
};

describe('functions.invoke', () => {
  it('posts an object as JSON to /functions/v1/<name> with the key of the project', async () => {
    const { client, fetch } = make(() => json({ message: 'Hello Ada' }), { apiKey: 'sl_pk_test' });

    const { data, error, response } = await client.functions.invoke('hello', { body: { name: 'Ada' } });

    assert.equal(error, null);
    assert.deepEqual(data, { message: 'Hello Ada' });
    assert.equal(response.status, 200);
    assert.equal(fetch.calls[0].url, `${URL}/functions/v1/hello`);
    assert.equal(fetch.calls[0].method, 'POST');
    assert.equal(fetch.calls[0].headers['content-type'], 'application/json');
    assert.equal(fetch.calls[0].headers['apikey'], 'sl_pk_test');
    assert.deepEqual(fetch.calls[0].json, { name: 'Ada' });
  });

  it('sends text as text/plain, binary as octet-stream, and keeps a Content-Type that is given', async () => {
    const { client, fetch } = make(() => new Response('ok', { headers: { 'Content-Type': 'text/plain' } }));

    assert.equal((await client.functions.invoke('a', { body: 'raw' })).data, 'ok');
    await client.functions.invoke('a', { body: new Uint8Array([1, 2]) });
    await client.functions.invoke('a', { body: '<x/>', headers: { 'Content-Type': 'application/xml' } });
    await client.functions.invoke('a', { method: 'GET', body: { ignored: true }, path: '/sub/path?x=1' });

    assert.equal(fetch.calls[0].headers['content-type'], 'text/plain');
    assert.equal(fetch.calls[0].body, 'raw');
    assert.equal(fetch.calls[1].headers['content-type'], 'application/octet-stream');
    assert.equal(fetch.calls[2].headers['content-type'], 'application/xml');
    assert.equal(fetch.calls[3].method, 'GET');
    assert.equal(fetch.calls[3].body, undefined);
    assert.equal(fetch.calls[3].url, `${URL}/functions/v1/a/sub/path?x=1`);
  });

  it('reads a blob for octet-stream and gives the Response of an event stream', async () => {
    const binary = make(() => new Response(new Uint8Array([7, 8]), { headers: { 'Content-Type': 'application/octet-stream' } }));
    const { data } = await binary.client.functions.invoke('file');
    assert.ok(data instanceof Blob);
    assert.equal(data.size, 2);

    const stream = make(() => new Response('data: 1\n\n', { headers: { 'Content-Type': 'text/event-stream' } }));
    const result = await stream.client.functions.invoke('events');
    assert.ok(result.data instanceof Response);
  });

  it('turns a non-2xx answer of the function into a FunctionsHttpError with the Response', async () => {
    const { client } = make(() => json({ error: 'bad input' }, { status: 400 }));

    const { data, error } = await client.functions.invoke('hello', { body: {} });

    assert.equal(data, null);
    assert.ok(error instanceof FunctionsHttpError);
    assert.equal(error.status, 400);
    assert.deepEqual(await error.context.json(), { error: 'bad input' });
  });

  it('tells a refusal of the relay apart (x-relay-error)', async () => {
    const { client } = make(() => json({ code: 'unauthorized', message: 'Sign in.' }, { status: 401, headers: { 'x-relay-error': 'true' } }));

    const { error } = await client.functions.invoke('secure');

    assert.ok(error instanceof FunctionsRelayError);
    assert.equal(error.code, 'unauthorized');
    assert.equal(error.message, 'Sign in.');
    assert.equal(error.status, 401);
  });

  it('reports a network failure, a bad name, and lets setAuth choose the token', async () => {
    const down = make(() => new TypeError('fetch failed'));
    const failed = await down.client.functions.invoke('hello');
    assert.ok(failed.error instanceof FunctionsFetchError);
    assert.equal(failed.error.code, 'network_error');

    const { client, fetch } = make(() => json({}));
    assert.equal((await client.functions.invoke('../etc')).error.code, 'invalid_function_name');
    assert.equal(fetch.calls.length, 0);

    client.functions.setAuth('user-token');
    await client.functions.invoke('hello', { headers: { 'X-Trace': '1' } });
    assert.equal(fetch.calls[0].headers['authorization'], 'Bearer user-token');
    assert.equal(fetch.calls[0].headers['x-trace'], '1');
  });
});
