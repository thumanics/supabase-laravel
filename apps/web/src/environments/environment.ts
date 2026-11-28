/** A development override kept in the browser; null when storage is unavailable. */
function readLocal(key: string): string | null {
  try {
    return globalThis.localStorage?.getItem(key) || null;
  } catch {
    return null;
  }
}

export const environment = {
  production: false,
  // Another local API can be targeted from one browser only (a test instance on
  // another port): localStorage.setItem('api_url', 'http://localhost:8001/api').
  apiUrl: readLocal('api_url') ?? "http://localhost:8000/api",
  max_file_size: 1 * 1024 * 1024, // 1 Mo in bytes

  // Configuration Pusher
  pusher_app_key: 'SjFWbENQZURyWjhBMmxEeUhoY012cVc0ZFNuRGtSb01yZDdXOXNzckFReHdxQkhpMnVBZm15Q3R4Y2V3YmJ3Yg==',
  // Hôte seul : le port est donné par pusher_port_dev / pusher_port_prod.
  // 'pusher' (Soketi) or 'phoenix' (Supabase Realtime); the API must broadcast
  // on the same server (BROADCAST_CONNECTION).
  realtime_driver: 'phoenix',
  // 'off' opens no realtime connection at all (container variable APP_REALTIME, production build only).
  realtime: 'on',
  pusher_host: '192.168.1.13',
  pusher_port_dev: 6001,
  pusher_port_prod: 6001,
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