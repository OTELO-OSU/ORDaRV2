#!/bin/sh
cat > /var/www/frontend/dist/config.js <<EOF
window.__CONFIG__ = {
  API_URL: "${API_URL}",
  ORCID_DOMAIN: "${ORCID_DOMAIN}",
  ORCID_CLIENT_ID: "${VITE_ORCID_CLIENT_ID}"
};
EOF