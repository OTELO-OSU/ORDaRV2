# ---- front-end build (replaces the old "builder" service) ----
FROM node:26-alpine AS builder
WORKDIR /app
ARG VITE_API_URL
ARG ORCID_DOMAIN
ARG VITE_ORCID_CLIENT_ID
ENV VITE_API_URL=${VITE_API_URL}
ENV VITE_ORCID_DOMAIN=${ORCID_DOMAIN}
ENV VITE_ORCID_CLIENT_ID=${VITE_ORCID_CLIENT_ID}
COPY front/package*.json ./
RUN npm ci
COPY front/ ./
RUN npm run build

# ---- runtime ----
FROM nginxinc/nginx-unprivileged:1.31-alpine-slim

USER root
RUN rm -f /var/log/nginx/access.log /var/log/nginx/error.log
USER nginx

COPY --from=builder --chown=nginx:nginx /app/dist /var/www/frontend/dist
COPY --chown=nginx:nginx ./docker/nginx/conf.d/main.conf /etc/nginx/conf.d/default.conf