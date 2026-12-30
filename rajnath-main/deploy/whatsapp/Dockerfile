# WhatsApp Web sidecar (Admin › WhatsApp automation, QR-code mode). Internal only: no ports are published.
FROM node:26.15-alpine
WORKDIR /app
# Exact versions from package-lock.json (integrity hashes checked by npm); install scripts are not run.
# Update: change the version in package.json, run `npm install --package-lock-only`, commit both files.
COPY deploy/whatsapp/package.json deploy/whatsapp/package-lock.json ./
RUN npm ci --omit=dev --ignore-scripts --no-audit --no-fund && npm cache clean --force
COPY deploy/whatsapp/server.js ./
RUN mkdir -p /data/auth && chown -R node:node /data
USER node
ENV NODE_ENV=production PORT=3000 AUTH_DIR=/data/auth
VOLUME ["/data"]
CMD ["node", "server.js"]
