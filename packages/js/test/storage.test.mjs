import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import { createClient } from '../dist/esm/index.js';
import { json, mockFetch } from './helpers.mjs';

const URL = 'https://api.test';
const make = (handler) => {
  const fetch = mockFetch(handler);
  return { storage: createClient(URL, { fetch, auth: { persistSession: false } }).storage, fetch };
};

/** A TUS 1.0.0 server in memory: creation, HEAD, PATCH with offset check, DELETE. */
function tusServer({ failPatchAt = null } = {}) {
  const uploads = new Map();
  const log = [];
  const handler = async (req) => {
    const path = new globalThis.URL(req.url).pathname;
    log.push(`${req.method} ${path}`);
    if (req.method === 'POST' && path === '/storage/v1/upload/resumable') {
      const id = `up${uploads.size + 1}`;
      uploads.set(id, { length: Number(req.headers['upload-length']), chunks: [], metadata: req.headers['upload-metadata'], headers: req.headers });
      return new Response(null, { status: 201, headers: { Location: `/storage/v1/upload/resumable/${id}` } });
    }
    const id = path.split('/').pop();
    const upload = uploads.get(id);
    if (!upload) return json({ message: 'gone', error: 'not_found' }, { status: 404 });
    const received = upload.chunks.reduce((sum, chunk) => sum + chunk.byteLength, 0);
    if (req.method === 'HEAD') return new Response(null, { status: 200, headers: { 'Upload-Offset': String(received) } });
    if (req.method === 'DELETE') {
      uploads.delete(id);
      return new Response(null, { status: 204 });
    }
    if (req.method === 'PATCH') {
      if (Number(req.headers['upload-offset']) !== received) return json({ message: 'offset mismatch' }, { status: 409 });
      if (failPatchAt !== null && received === failPatchAt && !upload.failed) {
        upload.failed = true;
        return json({ message: 'boom', error: 'internal' }, { status: 500 });
      }
      const bytes = new Uint8Array(await req.body.arrayBuffer());
      upload.chunks.push(bytes);
      return new Response(null, { status: 204, headers: { 'Upload-Offset': String(received + bytes.byteLength) } });
    }
    return new Response(null, { status: 405 });
  };
  return { handler, uploads, log };
}

const bytes = (n) => Uint8Array.from({ length: n }, (_, i) => i % 251);
const joined = (upload) => Buffer.concat(upload.chunks.map((chunk) => Buffer.from(chunk)));

describe('resumable upload (TUS)', () => {
  it('creates the upload with metadata and sends the file in chunks with the right offsets', async () => {
    const server = tusServer();
    const { storage, fetch } = make(server.handler);
    const progress = [];
    const urls = [];
    const data = bytes(2500);
    const { data: result, error } = await storage.from('docs').uploadResumable('a/b c.bin', new Blob([data]), {
      chunkSize: 1000,
      contentType: 'application/octet-stream',
      upsert: true,
      onProgress: (sent, total) => progress.push([sent, total]),
      onUploadUrl: (url) => urls.push(url)
    });

    assert.equal(error, null);
    assert.equal(result.path, 'a/b c.bin');
    assert.equal(result.uploadUrl, `${URL}/storage/v1/upload/resumable/up1`);
    assert.deepEqual(urls, [result.uploadUrl]);
    assert.deepEqual(progress, [[1000, 2500], [2000, 2500], [2500, 2500]]);
    assert.deepEqual(server.log, ['POST /storage/v1/upload/resumable', 'PATCH /storage/v1/upload/resumable/up1', 'PATCH /storage/v1/upload/resumable/up1', 'PATCH /storage/v1/upload/resumable/up1']);

    const create = fetch.calls[0];
    assert.equal(create.headers['tus-resumable'], '1.0.0');
    assert.equal(create.headers['upload-length'], '2500');
    assert.equal(create.headers['x-upsert'], 'true');
    const metadata = Object.fromEntries(create.headers['upload-metadata'].split(',').map((pair) => pair.split(' ')).map(([k, v]) => [k, Buffer.from(v, 'base64').toString()]));
    assert.deepEqual(metadata, { bucketName: 'docs', objectName: 'a/b c.bin', contentType: 'application/octet-stream', cacheControl: '3600' });
    assert.deepEqual(fetch.calls.slice(1).map((c) => c.headers['upload-offset']), ['0', '1000', '2000']);
    assert.equal(fetch.calls[1].headers['content-type'], 'application/offset+octet-stream');
    assert.deepEqual(joined(server.uploads.get('up1')), Buffer.from(data));
  });

  it('sends an empty file as a single creation with no chunk', async () => {
    const server = tusServer();
    const { storage } = make(server.handler);
    const { error } = await storage.from('docs').uploadResumable('empty', new Blob([]));
    assert.equal(error, null);
    assert.deepEqual(server.log, ['POST /storage/v1/upload/resumable']);
  });

  it('resumes from the offset the server reports (HEAD) instead of starting over', async () => {
    const server = tusServer({ failPatchAt: 2000 });
    const { storage } = make(server.handler);
    const data = bytes(3000);
    let uploadUrl;
    const first = await storage.from('docs').uploadResumable('big', new Blob([data]), { chunkSize: 1000, onUploadUrl: (url) => (uploadUrl = url) });
    assert.equal(first.error.status, 500);
    assert.equal(first.error.code, 'internal');
    assert.equal(server.uploads.get('up1').chunks.length, 2);

    const progress = [];
    server.log.length = 0;
    const second = await storage.from('docs').uploadResumable('big', new Blob([data]), { chunkSize: 1000, uploadUrl, onProgress: (sent) => progress.push(sent) });
    assert.equal(second.error, null);
    assert.deepEqual(server.log, ['HEAD /storage/v1/upload/resumable/up1', 'PATCH /storage/v1/upload/resumable/up1']);
    assert.deepEqual(progress, [2000, 3000]);
    assert.deepEqual(joined(server.uploads.get('up1')), Buffer.from(data));
  });

  it('starts a new upload when the old one is gone (404/410)', async () => {
    const server = tusServer();
    const { storage } = make(server.handler);
    const { data, error } = await storage.from('docs').uploadResumable('f', new Blob([bytes(10)]), { uploadUrl: `${URL}/storage/v1/upload/resumable/expired` });
    assert.equal(error, null);
    assert.equal(data.uploadUrl, `${URL}/storage/v1/upload/resumable/up1`);
    assert.equal(server.log[0], 'HEAD /storage/v1/upload/resumable/expired');
    assert.equal(server.log[1], 'POST /storage/v1/upload/resumable');
  });

  it('on abort, stops sending and terminates the upload on the server (DELETE)', async () => {
    const server = tusServer();
    const controller = new AbortController();
    const base = server.handler;
    // The server notices the abort after the first chunk.
    const { storage } = make(async (req) => {
      const response = await base(req);
      if (req.method === 'PATCH') controller.abort();
      return response;
    });
    const { error } = await storage.from('docs').uploadResumable('f', new Blob([bytes(3000)]), { chunkSize: 1000, signal: controller.signal });
    assert.equal(error.code, 'aborted');
    assert.equal(server.log.filter((line) => line.startsWith('PATCH')).length, 1); // no chunk after the abort
    assert.ok(server.log.includes('DELETE /storage/v1/upload/resumable/up1'));
    assert.equal(server.uploads.has('up1'), false);
  });

  it('refuses a server that does not advance the offset', async () => {
    const { storage } = make((req) => {
      if (req.method === 'POST') return new Response(null, { status: 201, headers: { Location: '/u/1' } });
      return new Response(null, { status: 204, headers: { 'Upload-Offset': '0' } });
    });
    const { error } = await storage.from('docs').uploadResumable('f', new Blob([bytes(10)]));
    assert.equal(error.code, 'invalid_response');
  });
});

describe('buckets and objects', () => {
  it('uploads a Blob as multipart with cache-control and upsert headers', async () => {
    const { storage, fetch } = make(() => ({ Id: 'obj-1', Key: 'docs/a/b.txt' }));
    const { data } = await storage.from('docs').upload('a/b.txt', new Blob(['hello'], { type: 'text/plain' }), { upsert: true, cacheControl: '60', metadata: { k: 'v' } });
    assert.deepEqual(data, { id: 'obj-1', path: 'a/b.txt', fullPath: 'docs/a/b.txt' });
    const call = fetch.calls[0];
    assert.equal(call.method, 'POST');
    assert.equal(call.url, `${URL}/storage/v1/object/docs/a/b.txt`);
    assert.ok(call.body instanceof FormData);
    assert.equal(call.headers['cache-control'], 'max-age=60');
    assert.equal(call.headers['x-upsert'], 'true');
    assert.equal(Buffer.from(call.headers['x-metadata'], 'base64').toString(), '{"k":"v"}');
  });

  it('uploads a string raw with its content type, and update() uses PUT', async () => {
    const { storage, fetch } = make(() => ({ Id: 'i', Key: 'k' }));
    await storage.from('docs').upload('t.txt', 'hi', { contentType: 'text/markdown' });
    assert.equal(fetch.calls[0].body, 'hi');
    assert.equal(fetch.calls[0].headers['content-type'], 'text/markdown');
    await storage.from('docs').update('t.txt', 'ho');
    assert.equal(fetch.calls[1].method, 'PUT');
    assert.equal(fetch.calls[1].headers['x-upsert'], 'true');
  });

  it('maps storage errors ({statusCode, error, message}) to typed errors', async () => {
    const { storage } = make(() => json({ statusCode: '404', error: 'not_found', message: 'Object not found' }, { status: 404 }));
    const { data, error } = await storage.from('docs').download('missing');
    assert.equal(data, null);
    assert.equal(error.name, 'StorageError');
    assert.equal(error.code, 'not_found');
    assert.equal(error.status, 404);
    assert.equal(error.message, 'Object not found');
    assert.equal((await storage.from('docs').exists('missing')).data, false);
  });

  it('lists, removes, moves and copies with the documented bodies', async () => {
    const { storage, fetch } = make(() => []);
    const docs = storage.from('docs');
    await docs.list('folder', { limit: 10, search: 'x' });
    assert.equal(fetch.calls[0].url, `${URL}/storage/v1/object/list/docs`);
    assert.deepEqual(fetch.calls[0].json, { limit: 10, offset: 0, sortBy: { column: 'name', order: 'asc' }, search: 'x', prefix: 'folder' });
    await docs.remove(['a', 'b']);
    assert.equal(fetch.calls[1].method, 'DELETE');
    assert.deepEqual(fetch.calls[1].json, { prefixes: ['a', 'b'] });
    await docs.move('a', 'b', { destinationBucket: 'other' });
    assert.deepEqual(fetch.calls[2].json, { bucketId: 'docs', sourceKey: 'a', destinationKey: 'b', destinationBucket: 'other' });
    await docs.copy('a', 'c');
    assert.equal(fetch.calls[3].url, `${URL}/storage/v1/object/copy`);
  });

  it('signs URLs and builds public URLs without a request', async () => {
    const { storage, fetch } = make((req) => (req.url.endsWith('/object/sign/docs') ? [{ error: null, path: 'a', signedURL: '/object/sign/docs/a?token=t' }, { error: 'nope', path: 'b', signedURL: null }] : { signedURL: '/object/sign/docs/a%20b.txt?token=t' }));
    const one = await storage.from('docs').createSignedUrl('a b.txt', 60, { download: 'name.txt' });
    assert.equal(one.data.signedUrl, `${URL}/storage/v1/object/sign/docs/a%20b.txt?token=t&download=name.txt`);
    assert.deepEqual(fetch.calls[0].json, { expiresIn: 60 });
    const many = await storage.from('docs').createSignedUrls(['a', 'b'], 60);
    assert.equal(many.data[0].signedUrl, `${URL}/storage/v1/object/sign/docs/a?token=t`);
    assert.equal(many.data[1].signedUrl, null);
    assert.equal(many.data[1].error, 'nope');

    const calls = fetch.calls.length;
    assert.equal(storage.from('pub').getPublicUrl('x/y z.png').data.publicUrl, `${URL}/storage/v1/object/public/pub/x/y%20z.png`);
    assert.equal(storage.from('pub').getPublicUrl('x.png', { transform: { width: 100 }, download: true }).data.publicUrl, `${URL}/storage/v1/render/image/public/pub/x.png?width=100&download=`);
    assert.equal(fetch.calls.length, calls);
  });

  it('creates signed upload URLs and uploads to them without the session', async () => {
    const { storage, fetch } = make((req) => (req.method === 'POST' ? { url: '/object/upload/sign/docs/a.txt?token=tk', token: 'tk' } : { Id: 'i', Key: 'docs/a.txt' }));
    const signed = await storage.from('docs').createSignedUploadUrl('a.txt', { upsert: true });
    assert.equal(signed.data.token, 'tk');
    assert.equal(fetch.calls[0].headers['x-upsert'], 'true');
    const up = await storage.from('docs').uploadToSignedUrl('a.txt', 'tk', 'data');
    assert.equal(up.data.id, 'i');
    assert.equal(fetch.calls[1].url, `${URL}/storage/v1/object/upload/sign/docs/a.txt?token=tk`);
    assert.equal(fetch.calls[1].headers.authorization, undefined);
  });

  it('manages buckets', async () => {
    const { storage, fetch } = make(() => ({ name: 'b', message: 'ok' }));
    await storage.createBucket('b', { public: true, fileSizeLimit: 1000, allowedMimeTypes: ['image/png'], allowMemberUploads: true });
    assert.deepEqual(fetch.calls[0].json, { id: 'b', name: 'b', public: true, file_size_limit: 1000, allow_member_uploads: true, allowed_mime_types: ['image/png'] });
    await storage.updateBucket('b', { public: false });
    await storage.emptyBucket('b');
    await storage.deleteBucket('b');
    await storage.listBuckets();
    assert.deepEqual(fetch.calls.slice(1).map((c) => `${c.method} ${c.url.replace(URL, '')}`), ['PUT /storage/v1/bucket/b', 'POST /storage/v1/bucket/b/empty', 'DELETE /storage/v1/bucket/b', 'GET /storage/v1/bucket']);
  });
});
