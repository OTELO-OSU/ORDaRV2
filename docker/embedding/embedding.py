import hashlib
import hmac
import logging
import os
import time
import uuid

from fastapi import Depends, FastAPI, Header, HTTPException, Request
from fastapi.responses import JSONResponse
from pydantic import BaseModel, Field
from typing import Annotated
from sentence_transformers import SentenceTransformer
from elasticsearch import Elasticsearch, helpers
from slowapi import Limiter, _rate_limit_exceeded_handler
from slowapi.errors import RateLimitExceeded
from slowapi.util import get_remote_address
import uvicorn
import numpy as np

from log_filters import request_id_var

# Application logger. Make sure the "embedding" logger is declared in the logging config.
logger = logging.getLogger("embedding.app")
request_logger = logging.getLogger("embedding.request")

# --- Configuration -----------------------------------------------------
ES_URL = os.environ.get("ELASTICSEARCH_URL", "http://elasticsearch:9200")
INDEX_NAME = "chatbot_docs"
EMBEDDING_DIMS = 384  # matches this model's output size

# Shared secret used to verify short-lived, scope-bound tokens issued by the backend.
# No default: the service refuses to start without it.
HMAC_SECRET = os.environ["EMBEDDING_HMAC_SECRET"]
# Tokens are "<scope>:<expiry_epoch>:<hex_hmac>"; reject tokens issued with a validity
# window longer than this, so a leaked token can't be replayed indefinitely.
MAX_TOKEN_TTL_SECONDS = int(os.environ.get("EMBEDDING_TOKEN_MAX_TTL", "300"))

MAX_BODY_BYTES = int(os.environ.get("EMBEDDING_MAX_BODY_BYTES", str(1_000_000)))  # 1 MB

MODEL_NAME = "paraphrase-multilingual-MiniLM-L12-v2"

logger.info(
    "config loaded: es_url=%s index=%s dims=%d max_body_bytes=%d token_max_ttl=%ds",
    ES_URL, INDEX_NAME, EMBEDDING_DIMS, MAX_BODY_BYTES, MAX_TOKEN_TTL_SECONDS,
)

# Dedicated, least-privilege Elasticsearch identity: only allowed on the chatbot_docs index.
es = Elasticsearch(
    ES_URL,
    basic_auth=(os.environ["ES_USER"], os.environ["ES_PASSWORD"]),
)

_t0 = time.perf_counter()
model = SentenceTransformer(
    MODEL_NAME,
    revision=os.environ["EMBEDDING_MODEL_REVISION"],
    cache_folder=os.environ.get("SENTENCE_TRANSFORMERS_HOME", "/model-cache"),
)
logger.info(
    "model loaded: name=%s revision=%s duration_ms=%.0f",
    MODEL_NAME, os.environ["EMBEDDING_MODEL_REVISION"], (time.perf_counter() - _t0) * 1000,
)

limiter = Limiter(key_func=get_remote_address)
app = FastAPI()
app.state.limiter = limiter
app.add_exception_handler(RateLimitExceeded, _rate_limit_exceeded_handler)


@app.middleware("http")
async def limit_body_size(request: Request, call_next):
    content_length = request.headers.get("content-length")
    if content_length is not None and int(content_length) > MAX_BODY_BYTES:
        logger.warning(
            "payload rejected: path=%s content_length=%s max=%d",
            request.url.path, content_length, MAX_BODY_BYTES,
        )
        return JSONResponse(status_code=413, content={"error": "Payload too large"})
    return await call_next(request)


# Defined AFTER limit_body_size on purpose: the last middleware added is the outermost one,
# so this one also sees (and logs) the 413 responses and the 429 rate-limit responses.
@app.middleware("http")
async def log_requests(request: Request, call_next):
    rid = request.headers.get("x-request-id") or uuid.uuid4().hex[:8]
    request_id_var.set(rid)
    start = time.perf_counter()
    client = request.client.host if request.client else "?"

    try:
        response = await call_next(request)
    except Exception:
        request_logger.exception(
            "unhandled error: %s %s client=%s duration_ms=%.1f",
            request.method, request.url.path, client, (time.perf_counter() - start) * 1000,
        )
        raise

    duration_ms = (time.perf_counter() - start) * 1000
    response.headers["x-request-id"] = rid

    if request.url.path == "/health" and response.status_code == 200:
        return response  # keep health checks out of the logs, like the uvicorn access filter

    level = (
        logging.ERROR if response.status_code >= 500
        else logging.WARNING if response.status_code >= 400
        else logging.INFO
    )
    request_logger.log(
        level,
        "%s %s -> %d in %.1fms client=%s content_length=%s",
        request.method, request.url.path, response.status_code, duration_ms,
        client, request.headers.get("content-length", "?"),
    )
    return response


# --- Request/response schemas (strict validation, bounded sizes) -------
class EmbedRequest(BaseModel):
    model_config = {"extra": "forbid"}
    text: str = Field(..., min_length=1, max_length=8000)


class Chunk(BaseModel):
    model_config = {"extra": "forbid"}
    text: str = Field(..., min_length=1, max_length=5000)
    source: str | None = Field(None, max_length=200)


class IngestRequest(BaseModel):
    model_config = {"extra": "forbid"}
    chunks: Annotated[list[Chunk], Field(min_length=1, max_length=500)]


class SearchRequest(BaseModel):
    model_config = {"extra": "forbid"}
    query: str = Field(..., min_length=1, max_length=1000)
    top_k: int = Field(3, ge=1, le=20)


# --- Inter-service authentication ---------------------------------------
# Tokens are short-lived and scope-bound: "search" is used for /embed and /search
# (read-only, high-frequency operations), while "admin" is required for /ingest
# (destructive, low-frequency operation). This keeps ingestion administration
# separate from ordinary search/embedding traffic.
#
# Never log the token itself or the expected signature: only the reason for the rejection.
def _reject(status_code: int, detail: str, log_msg: str, *args) -> None:
    logger.warning("auth rejected: " + log_msg, *args)
    raise HTTPException(status_code=status_code, detail=detail)


def _check_token(token: str, required_scope: str) -> None:
    parts = token.split(":")
    if len(parts) != 3:
        _reject(401, "Malformed token", "malformed token (expected 3 parts, got %d)", len(parts))

    scope, expiry_raw, signature = parts
    if scope != required_scope:
        _reject(
            403, "Token scope not allowed for this operation",
            "scope mismatch (required=%s, presented=%s)", required_scope, scope[:32],
        )

    try:
        expiry = int(expiry_raw)
    except ValueError:
        _reject(401, "Malformed token", "malformed token (non-integer expiry)")

    now = int(time.time())
    if expiry < now:
        _reject(401, "Token expired", "token expired %ds ago (scope=%s)", now - expiry, scope)
    if expiry - now > MAX_TOKEN_TTL_SECONDS:
        _reject(
            401, "Token validity window too long",
            "validity window too long (%ds > max %ds, scope=%s)",
            expiry - now, MAX_TOKEN_TTL_SECONDS, scope,
        )

    expected = hmac.new(
        HMAC_SECRET.encode(), f"{scope}:{expiry}".encode(), hashlib.sha256
    ).hexdigest()
    if not hmac.compare_digest(expected, signature):
        _reject(401, "Invalid token", "invalid signature (scope=%s)", scope)

    logger.debug("auth ok: scope=%s ttl_left=%ds", scope, expiry - now)


def _require_scope(required_scope: str):
    async def _dependency(authorization: str = Header(None)):
        if not authorization or not authorization.startswith("Bearer "):
            _reject(401, "Missing bearer token", "missing or non-bearer Authorization header (required=%s)", required_scope)
        _check_token(authorization.removeprefix("Bearer "), required_scope)

    return _dependency


require_search_scope = _require_scope("search")
require_admin_scope = _require_scope("admin")


def _normalize(vec: np.ndarray) -> np.ndarray:
    norm = np.linalg.norm(vec)
    if norm == 0:
        logger.warning("zero-norm embedding vector, returned unnormalized")
        return vec
    return vec / norm


def _ensure_index():
    if es.indices.exists(index=INDEX_NAME):
        logger.debug("index already exists: %s", INDEX_NAME)
        return
    logger.info("creating index: %s (dims=%d, similarity=cosine)", INDEX_NAME, EMBEDDING_DIMS)
    es.indices.create(
        index=INDEX_NAME,
        mappings={
            "properties": {
                "text": {"type": "text"},
                "source": {"type": "keyword"},
                "embedding": {
                    "type": "dense_vector",
                    "dims": EMBEDDING_DIMS,
                    "index": True,
                    "similarity": "cosine",
                },
            }
        },
    )
    logger.info("index created: %s", INDEX_NAME)


@app.on_event("startup")
async def startup():
    logger.info("startup: checking Elasticsearch index")
    try:
        _ensure_index()
    except Exception:
        logger.exception("startup failed: could not ensure index %s", INDEX_NAME)
        raise
    logger.info("startup complete")


@app.on_event("shutdown")
async def shutdown():
    logger.info("shutdown")


@app.get("/health")
async def health():
    return {"status": "ok"}


@app.post("/embed")
@limiter.limit("700/minute")
async def embed(request: Request, body: EmbedRequest, _=Depends(require_search_scope)):
    start = time.perf_counter()
    embedding = _normalize(model.encode(body.text))
    logger.info(
        "embed: text_chars=%d dim=%d duration_ms=%.1f",
        len(body.text), embedding.shape[0], (time.perf_counter() - start) * 1000,
    )
    logger.info("query=%r", body.text)
    return {"embedding": embedding.tolist()}


@app.post("/ingest")
@limiter.limit("100/minute")
async def ingest(request: Request, body: IngestRequest, _=Depends(require_admin_scope)):
    """
    Body: {"chunks": [{"text": "...", "source": "faq.md#password"}, ...]}
    Replaces the index contents (simplest for a small, occasionally-updated doc set).
    Administration-only: requires an "admin"-scoped token, distinct from search traffic.
    """
    start = time.perf_counter()
    n_chunks = len(body.chunks)
    total_chars = sum(len(c.text) for c in body.chunks)
    sources = {c.source for c in body.chunks if c.source}
    logger.info(
        "ingest started: chunks=%d total_chars=%d distinct_sources=%d",
        n_chunks, total_chars, len(sources),
    )

    try:
        _ensure_index()
        # Wipe and rebuild — fine at this scale, avoids stale/duplicate chunks
        t = time.perf_counter()
        del_resp = es.delete_by_query(index=INDEX_NAME, query={"match_all": {}}, conflicts="proceed")
        logger.info(
            "ingest: old documents deleted=%s version_conflicts=%s duration_ms=%.0f",
            del_resp.get("deleted"), del_resp.get("version_conflicts"), (time.perf_counter() - t) * 1000,
        )

        texts = [c.text for c in body.chunks]
        t = time.perf_counter()
        embeddings = model.encode(texts)
        logger.info(
            "ingest: embeddings computed chunks=%d duration_ms=%.0f",
            n_chunks, (time.perf_counter() - t) * 1000,
        )

        actions = [
            {
                "_index": INDEX_NAME,
                "_source": {
                    "text": c.text,
                    "source": c.source,
                    "embedding": _normalize(embeddings[i]).tolist(),
                },
            }
            for i, c in enumerate(body.chunks)
        ]
        t = time.perf_counter()
        success, errors = helpers.bulk(es, actions)
        logger.info(
            "ingest: bulk indexed success=%s errors=%s duration_ms=%.0f",
            success, errors if errors else 0, (time.perf_counter() - t) * 1000,
        )
        es.indices.refresh(index=INDEX_NAME)
    except Exception:
        logger.exception(
            "ingest failed after %.0fms: chunks=%d (the index may be partially empty)",
            (time.perf_counter() - start) * 1000, n_chunks,
        )
        raise

    logger.info("ingest complete: chunks=%d duration_ms=%.0f", n_chunks, (time.perf_counter() - start) * 1000)
    return {"status": "ok", "count": n_chunks}


@app.post("/search")
@limiter.limit("1000/minute")
async def search(request: Request, body: SearchRequest, _=Depends(require_search_scope)):
    start = time.perf_counter()
    q_emb = _normalize(model.encode(body.query)).tolist()
    embed_ms = (time.perf_counter() - start) * 1000

    try:
        resp = es.search(
            index=INDEX_NAME,
            knn={
                "field": "embedding",
                "query_vector": q_emb,
                "k": body.top_k,
                "num_candidates": max(body.top_k * 10, 50),
            },
            size=body.top_k,
        )
    except Exception:
        logger.exception(
            "search failed: query_chars=%d top_k=%d", len(body.query), body.top_k
        )
        raise

    hits = resp["hits"]["hits"]
    results = [
        {"text": hit["_source"]["text"], "source": hit["_source"].get("source"), "score": hit["_score"]}
        for hit in hits
    ]

    top_score = results[0]["score"] if results else None
    logger.info(
        "search: query_chars=%d top_k=%d hits=%d top_score=%s sources=%s embed_ms=%.1f es_took_ms=%s total_ms=%.1f",
        len(body.query), body.top_k, len(results),
        f"{top_score:.3f}" if top_score is not None else "n/a",
        [r["source"] for r in results],
        embed_ms, resp.get("took"), (time.perf_counter() - start) * 1000,
    )
    if not results:
        logger.warning("search returned no results: query_chars=%d (is the index empty?)", len(body.query))

    return {"results": results}


if __name__ == "__main__":
    uvicorn.run(app, host="0.0.0.0", port=8001)