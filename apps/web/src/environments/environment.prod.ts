// Valeurs fournies au démarrage du conteneur par /env.js (généré par
// nginx/40-app-runtime-env.sh à partir des variables APP_*). Une même image
// sert ainsi la recette et la production ; les valeurs ci-dessous ne servent
// que si une variable n'est pas fournie.
const runtimeEnv: Record<string, string | undefined> =
  (globalThis as { __env?: Record<string, string | undefined> }).__env ?? {};

const runtimeNumber = (value: string | undefined, fallback: number): number =>
  value && !Number.isNaN(Number(value)) ? Number(value) : fallback;

export const environment = {
  production: true,
  apiUrl: runtimeEnv['apiUrl'] || "http://server.192.168.1.13.sslip.io/api",
  max_file_size: 1 * 1024 * 1024, // 1 Mo in bytes

  // Configuration Pusher
  pusher_app_key: runtimeEnv['pusherKey'] || 'RWlMWEpEMmFPYUxHdnh4YjZzRnRpRTlKdHJKMmY4aVJpVG42RUljT2NuaHhqaG95M21FRnN0ajdhdHBjOFgwVw==',
  // 'pusher' (Soketi) or 'phoenix' (Supabase Realtime); the API must broadcast
  // on the same server (BROADCAST_CONNECTION). Container variable
  // APP_REALTIME_DRIVER (validated by 40-app-runtime-env.sh); anything else
  // than 'phoenix', or no variable, is 'pusher'.
  realtime_driver: runtimeEnv['realtimeDriver'] === 'phoenix' ? 'phoenix' : 'pusher',
  // APP_REALTIME=off: the deployment has no realtime server, the front opens
  // no connection at all (neither Echo/Pusher nor Phoenix). Anything else: on.
  realtime: runtimeEnv['realtime'] === 'off' ? 'off' : 'on',
  pusher_host: runtimeEnv['pusherHost'] || 'soketi.192.168.1.13.sslip.io',
  // ws:// (page en http) et wss:// (page en https : pusher-js passe alors en TLS)
  pusher_port_dev: runtimeNumber(runtimeEnv['pusherPort'], 80),
  pusher_port_prod: runtimeNumber(runtimeEnv['pusherWssPort'], 443),
  pusher_schemeWS: "ws",
  pusher_schemeWSS: "wss",
  pusher_force_tls: false, // true when Soketi sits behind TLS (wss:// on 443)
  cluster: "mt1",

  // Pagination par défaut
  current_page: 1,
  pageSize: 5,
  total: 10,
  total_user_blocked: 10,

  // nombre maximaum de show more
  max_show_more: 10,

  // Extensions d'images (MIME types)
  extensions_image: [
    'image/png',        // PNG
    'image/jpeg',       // JPEG
    'image/jpg',        // JPG (note: 'image/jpg' n'est pas standard, 'image/jpeg' est préféré)
    'image/gif',        // GIF
    'image/webp',       // WebP
    'image/svg+xml',    // SVG
    'image/bmp',        // BMP
    'image/tiff',       // TIFF
    'image/x-icon',     // ICO
    'image/vnd.microsoft.icon' // ICO
  ],
  extensions_files: [
    'application/pdf',                          // PDF
    'application/msword',                       // DOC (Word ancien)
    'application/vnd.openxmlformats-officedocument.wordprocessingml.document', // DOCX (Word moderne)
    'application/vnd.ms-excel',                 // XLS (Excel ancien)
    'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', // XLSX (Excel moderne)
    'application/vnd.ms-powerpoint',            // PPT (PowerPoint ancien)
    'application/vnd.openxmlformats-officedocument.presentationml.presentation', // PPTX (PowerPoint moderne)
    'text/plain',                               // TXT
    'text/csv',                                 // CSV
    'application/zip',                          // ZIP
    'image/jpeg',                               // JPG / JPEG
    'image/png',                                // PNG
  ],
};
