export const environment = {
  production: true,
  apiUrl: "http://server.192.168.1.13.sslip.io/api",
  max_file_size: 1 * 1024 * 1024, // 1 Mo in bytes

  // Configuration Pusher
  pusher_app_key: 'RWlMWEpEMmFPYUxHdnh4YjZzRnRpRTlKdHJKMmY4aVJpVG42RUljT2NuaHhqaG95M21FRnN0ajdhdHBjOFgwVw==',
  pusher_host: 'soketi.192.168.1.13.sslip.io',
  pusher_port_dev: 80,
  pusher_port_prod: 443,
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
  ],
};
