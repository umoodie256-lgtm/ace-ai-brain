FROM node:22-alpine
WORKDIR /app
COPY brain ./brain
COPY server ./server
ENV NODE_ENV=production BRAIN_DIR=/app/brain PORT=8787
USER node
EXPOSE 8787
CMD ["node", "server/src/index.js"]
