#!/bin/sh
set -e

retry() {
  for i in $(seq 1 15); do
    "$@" && return 0
    echo "ES not ready, retrying ($i/15)..."
    sleep 3
  done
  return 1
}

retry curl -sf -u "elastic:$ELASTIC_PASSWORD" -X PUT \
  http://elasticsearch:9200/_security/role/embedding_writer \
  -H 'Content-Type: application/json' \
  -d '{"indices":[{"names":["chatbot_docs"],"privileges":["create_index","view_index_metadata","read","write","delete"]}]}'

retry curl -sf -u "elastic:$ELASTIC_PASSWORD" -X PUT \
  http://elasticsearch:9200/_security/user/embedding_svc \
  -H 'Content-Type: application/json' \
  -d "{\"password\":\"$EMBEDDING_ES_PASSWORD\",\"roles\":[\"embedding_writer\"]}"