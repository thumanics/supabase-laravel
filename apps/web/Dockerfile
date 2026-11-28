# Stage 1: Build the Angular application
FROM node:22-alpine AS builder

# Set working directory
WORKDIR /app

# Install build dependencies
RUN apk add --no-cache python3 make g++

# Copy package files first for better caching
COPY package*.json ./

# Install dependencies with clean install for reproducible builds
RUN npm ci --legacy-peer-deps --silent

# Copy source files (use .dockerignore to exclude unnecessary files)
COPY . .

# Build the Angular application for production with increased memory
ENV NODE_OPTIONS="--max-old-space-size=8192"
RUN npm run build

# Clean npm cache and remove unnecessary files to reduce image size
RUN npm cache clean --force && \
    rm -rf /root/.npm /tmp/* /app/node_modules

# Stage 2: Serve with nginx
FROM nginx:alpine

# Install wget for healthcheck
RUN apk add --no-cache wget

# Remove default nginx config
RUN rm -f /etc/nginx/conf.d/default.conf

# Nginx configuration template: the CSP connect-src placeholder is rendered at
# every container start by 40-app-runtime-env.sh, which also writes env.js
# (API URL, Soketi) from the APP_* environment variables.
COPY nginx/nginx.conf /etc/nginx/app/default.conf.template
# The security headers (CSP included), rendered by the same script and
# included by every location that declares a header of its own.
COPY nginx/security-headers.conf /etc/nginx/app/security-headers.conf.template
COPY --chmod=755 nginx/40-app-runtime-env.sh /docker-entrypoint.d/40-app-runtime-env.sh

# Copy built application from builder stage
COPY --from=builder /app/dist/vex /usr/share/nginx/html

# Set proper permissions, then render the default configuration once so the
# build fails here, not at deploy time, if the template is broken.
RUN chown -R nginx:nginx /usr/share/nginx/html && \
    chmod -R 755 /usr/share/nginx/html && \
    sed -i 's/\r$//' /docker-entrypoint.d/40-app-runtime-env.sh && \
    /docker-entrypoint.d/40-app-runtime-env.sh && \
    nginx -t

# Expose port 80
EXPOSE 80

# Add healthcheck
HEALTHCHECK --interval=30s --timeout=3s --start-period=5s --retries=3 \
  CMD wget --no-verbose --tries=1 --spider http://localhost/health || exit 1

# Start nginx (run as root to bind to port 80, nginx workers will run as nginx user)
CMD ["nginx", "-g", "daemon off;"]