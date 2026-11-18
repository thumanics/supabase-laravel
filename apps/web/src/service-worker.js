/*
 * Application shell cache (offline step 1). Hand-written on purpose: no
 * @angular/service-worker dependency. Registered by `provideOfflineSupport()`
 * in production builds only, so `ng serve` never installs it.
 *
 * What it keeps: the page (`index.html`) and the static files of the build
 * (scripts, styles, fonts, images, translations, `env.js`), so that the
 * application opens without a network.
 *
 * What it NEVER touches (step 6, tested by service-worker.spec.ts): any call to the API (the Data API, /api, /auth,
 * /storage, /realtime, ...). Those carry the session cookie and personal
 * data; the only copy of data is the IndexedDB one of core/offline, tied to
 * the signed-in user and cleared on sign-out. The worker only handles
 * same-origin GET requests for static files and for navigations.
 */
const CACHE_PREFIX = 'app-shell-';
const CACHE = CACHE_PREFIX + 'v1';
const INDEX_URL = new URL('index.html', self.registration.scope).href;

/** Same-origin paths that are the backend, never the shell. */
const BACKEND_PATH = /^\/(api|rest|auth|storage|realtime|vector|sync|broadcasting|sanctum|graphql|up)(\/|$)/;
const STATIC_FILE = /\.(?:js|mjs|css|woff2?|ttf|otf|png|jpe?g|gif|svg|ico|webp|avif|webmanifest)$/i;
/** JSON is a static file only under /assets/ (the translations): any other .json could be an API answer. */
const STATIC_JSON = /^\/assets\/.+\.json$/i;
/** esbuild output: a content hash in the name, so the file never changes. */
const HASHED_FILE = /[-.][A-Z0-9]{8}\.(?:js|css|woff2?|ttf|png|jpe?g|svg|webp)$/;

self.addEventListener('install', (event) => {
  // Warm the cache with the page; the rest fills in as the app is used.
  event.waitUntil(
    caches
      .open(CACHE)
      .then((cache) => cache.add(INDEX_URL))
      .catch(() => undefined)
  );
});

self.addEventListener('activate', (event) => {
  event.waitUntil(
    caches
      .keys()
      .then((names) =>
        Promise.all(names.filter((name) => name.startsWith(CACHE_PREFIX) && name !== CACHE).map((name) => caches.delete(name)))
      )
      .then(() => self.clients.claim())
  );
});

self.addEventListener('fetch', (event) => {
  const request = event.request;
  if (request.method !== 'GET') {
    return;
  }
  const url = new URL(request.url);
  if (url.origin !== self.location.origin || BACKEND_PATH.test(url.pathname)) {
    return;
  }

  if (request.mode === 'navigate') {
    event.respondWith(networkFirst(request, INDEX_URL));
    return;
  }
  if (!STATIC_FILE.test(url.pathname) && !STATIC_JSON.test(url.pathname)) {
    return;
  }
  event.respondWith(HASHED_FILE.test(url.pathname) ? cacheFirst(request) : networkFirst(request, request));
});

async function store(key, response) {
  // An answer that says it is private or must not be stored (every API answer does: `no-store, private`) never enters the cache.
  const control = response && response.headers ? response.headers.get('Cache-Control') || '' : '';
  const type = response && response.headers ? response.headers.get('Content-Type') || '' : '';
  // The page is kept only if it IS a page (a login redirect or an error body is not), and nothing that was redirected.
  const notAPage = key === INDEX_URL && !/text\/html/i.test(type);
  if (response && response.ok && response.type === 'basic' && !response.redirected && !notAPage && !/no-store|private/i.test(control)) {
    const cache = await caches.open(CACHE);
    await cache.put(key, response.clone());
  }
  return response;
}

async function cacheFirst(request) {
  const cached = await caches.match(request);
  if (cached) {
    return cached;
  }
  return store(request, await fetch(request));
}

/** `key` is what the answer is stored under (the page is stored once for all routes). */
async function networkFirst(request, key) {
  try {
    return await store(key, await fetch(request));
  } catch (error) {
    const cached = await caches.match(key);
    if (cached) {
      return cached;
    }
    throw error;
  }
}
