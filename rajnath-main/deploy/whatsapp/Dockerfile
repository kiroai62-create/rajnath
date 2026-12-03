# WhatsApp Web sidecar (Admin › WhatsApp automation, QR-code mode). Internal only: no ports are published.
FROM node:22-alpine
WORKDIR /app
RUN apk add --no-cache git
# Add a package-lock.json next to package.json to pin exact versions; then `npm ci` is used.
COPY deploy/whatsapp/package*.json ./
RUN if [ -f package-lock.json ]; then npm ci --omit=dev; else npm install --omit=dev; fi && npm cache clean --force
COPY deploy/whatsapp/server.js ./
RUN mkdir -p /data/auth && chown -R node:node /data
USER node
ENV NODE_ENV=production PORT=3000 AUTH_DIR=/data/auth
VOLUME ["/data"]
CMD ["node", "server.js"]
