#!/usr/bin/env python3
"""
dataset_publications_v9_4.py

Recherche les PUBLICATIONS (hors preprints) liées à un jeu de données DOI.

V9 — consolidation production : sortie épurée + debug + JSON normalisé
=================================

1. DataCite
   - relatedIdentifiers déclarés dans le dataset
   - recherche inverse : autres DOI pointant vers le dataset
   - citations/références exposées dans relationships

2. Crossref
   - toutes les relations dont l'objet est le DOI du dataset
     (relation.object:<DOI>)
   - Data Citations API

3. OpenAlex
   - graphe de citations
   - découverte HYBRIDE :
       a) OQL full text
       b) recherche OpenAlex classique (rappel)
   - fusion/dédoublonnage des candidats
   - vérification LITTÉRALE du DOI par chaîne de preuve :
       a) TEI XML GROBID
       b) PDF OA d'une location OpenAlex
       c) PDF archivé par OpenAlex
       d) landing pages OA (HTML)
   - extraction du contexte depuis GROBID ou le PDF
   - classification contextuelle :
       supplementary_material
       data_availability
       data_repository
       data_used
       data_generated
       methods
       citation_reference
       other

4. Preprints utilisés uniquement comme PONT DE DÉCOUVERTE
   - ils peuvent être interrogés et vérifiés en interne
   - ils ne sont JAMAIS retournés comme publications finales
   - lorsqu'un preprint contient exactement le DOI du dataset, le script
     recherche sa version publiée via :
       a) relations Crossref
       b) relatedIdentifiers DataCite
       c) rapprochement OpenAlex par titre/auteurs/année

5. Exclusion des preprints dans la SORTIE
   - type OpenAlex "preprint"
   - type Crossref "posted-content"
   - types/indices DataCite assimilables à un preprint
   - quelques dépôts explicitement reconnaissables

6. Sortie V9
   - mode normal : uniquement les publications confirmées
   - --debug : statistiques techniques + candidats rejetés
   - --json : JSON fonctionnel normalisé pour intégration applicative
   - --json --debug : ajoute les diagnostics techniques au JSON

IMPORTANT
---------
Une correspondance OQL seule n'est JAMAIS une preuve suffisante.

La V8 vérifie successivement le GROBID XML puis, si nécessaire, le PDF
réel (location OA puis archive OpenAlex) et enfin les landing pages OA.

L'extraction PDF est exécutée dans un SOUS-PROCESSUS PyMuPDF avec un timeout
dur. Un PDF endommagé ou pathologique ne peut donc plus bloquer le script :
il est ignoré et la recherche continue avec la source/candidat suivant.

Les preprints peuvent servir de source de preuve, mais ils ne sont jamais
retournés. Si un preprint vérifié contient le DOI du dataset, sa version
publiée est recherchée puis, si elle est résolue de manière suffisamment
fiable, seule cette version publiée est ajoutée.

Si OQL trouve un candidat publié mais qu'aucun GROBID XML n'est disponible,
le candidat est placé dans "unverified_candidates" et non dans les
publications confirmées.

Variables d'environnement :
    export OPENALEX_API_KEY="..."
    export CROSSREF_MAILTO="prenom.nom@example.org"

Installation :
    python3 -m pip install requests pymupdf

V9.4 — correspondance DOI stricte
---------------------------------
- évite qu'un DOI court soit reconnu comme préfixe d'un DOI plus long ;
- exemple : ORDAR-1 ne correspond plus à ORDAR-10, ORDAR-11, ORDAR-100 ;
- correction appliquée à GROBID, HTML et PDF.

V9.3 — robustesse réseau
------------------------
- les réponses HTTP Retry-After ne provoquent plus de longues pauses cachées ;
- les appels API JSON ont au maximum quelques retries rapides ;
- les téléchargements GROBID/PDF/HTML utilisent une session SANS retry ;
- timeout connexion/lecture court pour le contenu ;
- limite de taille et de durée pour les PDF.

Usage :
    python3 dataset_publications_v9_4.py "10.24396/ORDAR-89"

    python3 dataset_publications_v9_4.py "10.24396/ORDAR-89" --json

Options utiles :
    --openalex-broad-fallback
        Si OQL ne trouve rien, utilise la recherche OpenAlex classique comme
        générateur de candidats, mais exige toujours une vérification GROBID.

    --max-openalex-candidates 3
        Limite le nombre de candidats dont le contenu GROBID/PDF est vérifié.

    --skip-datacite
    --skip-crossref
    --skip-openalex
"""

from __future__ import annotations

import argparse
import difflib
import html
import json
import os
import re
import sys
import subprocess
import tempfile
import time
import xml.etree.ElementTree as ET
from dataclasses import dataclass
from typing import Any, Dict, Iterable, List, Optional, Tuple
from urllib.parse import quote

import requests
from requests.adapters import HTTPAdapter
from urllib3.util.retry import Retry


# ============================================================================
# CONFIGURATION
# ============================================================================

OPENALEX_API = "https://api.openalex.org"
OPENALEX_CONTENT = "https://content.openalex.org"
CROSSREF_API = "https://api.crossref.org"
DATACITE_API = "https://api.datacite.org"

OPENALEX_API_KEY = os.getenv("OPENALEX_API_KEY")
CROSSREF_MAILTO = os.getenv("CROSSREF_MAILTO")

TIMEOUT = 45
USER_AGENT = "ORDaR-dataset-publications/0.9.4"

# Timeouts API JSON : (connexion, lecture)
API_HTTP_TIMEOUT = (5, 20)

# Les contenus (PDF/GROBID/HTML) doivent échouer rapidement plutôt
# que bloquer l'exécution entière.
CONTENT_HTTP_TIMEOUT = (5, 12)
CONTENT_TOTAL_SECONDS = 30
MAX_PDF_BYTES = 100 * 1024 * 1024  # 100 MiB

PDF_EXTRACTION_TIMEOUT = 12
MAX_LOCATION_PDFS = 2

# Types de publications acceptés.
# Le preprint est volontairement ABSENT.
PUBLICATION_TYPES = {
    "article",
    "journal-article",
    "review",
    "data-paper",
    "software-paper",
    "conference-paper",
    "proceedings-article",
    "book-chapter",
    "book",
    "report",
    "dissertation",
    "thesis",
    "journalarticle",
    "conferencepaper",
    "bookchapter",
    "datapaper",
    "text",
}

# Types explicitement assimilés à des preprints / versions non publiées.
PREPRINT_TYPES = {
    "preprint",
    "posted-content",
    "posted_content",
    "posted content",
    "working-paper",
    "working paper",
}

# Indices complémentaires si la source typologique est pauvre.
PREPRINT_SOURCE_MARKERS = (
    "arxiv",
    "biorxiv",
    "medrxiv",
    "chemrxiv",
    "eartharxiv",
    "research square",
    "ssrn",
)

# Préfixes/expressions DOI qui permettent d'écarter des preprints évidents.
# On reste volontairement conservateur.
PREPRINT_DOI_PATTERNS = (
    re.compile(r"^10\.48550/arxiv\.", re.I),
    re.compile(r"^10\.21203/rs\.", re.I),
    re.compile(r"^10\.31223/", re.I),  # EarthArXiv dans notre cas d'usage
)

DOI_PATTERN = re.compile(
    r"10\.\d{4,9}/[-._;()/:A-Z0-9]+",
    re.IGNORECASE,
)


# ============================================================================
# HTTP
# ============================================================================

def build_api_session() -> requests.Session:
    """
    Session pour les API JSON.

    Important :
    - Retry-After n'est PAS respecté automatiquement ;
    - 429 n'est PAS retrié silencieusement ;
    - seuls quelques 5xx transitoires sont retentés avec backoff court.
    """
    session = requests.Session()

    retry = Retry(
        total=2,
        connect=2,
        read=2,
        status=2,
        backoff_factor=0.4,
        status_forcelist=(500, 502, 503, 504),
        allowed_methods=frozenset({"GET"}),
        respect_retry_after_header=False,
    )

    adapter = HTTPAdapter(max_retries=retry)

    session.mount("https://", adapter)
    session.mount("http://", adapter)

    return session


def build_content_session() -> requests.Session:
    """
    Session pour GROBID/PDF/landing pages.

    Aucun retry automatique : un serveur rate-limité ou défaillant
    est ignoré immédiatement et le script passe à la source suivante.
    """
    session = requests.Session()

    adapter = HTTPAdapter(max_retries=0)

    session.mount("https://", adapter)
    session.mount("http://", adapter)

    return session


SESSION = build_api_session()
CONTENT_SESSION = build_content_session()


def get_headers() -> Dict[str, str]:
    ua = USER_AGENT
    if CROSSREF_MAILTO:
        ua += f" (mailto:{CROSSREF_MAILTO})"

    return {
        "User-Agent": ua,
        "Accept": "application/json",
    }


def request_json(
    url: str,
    params: Optional[Dict[str, Any]] = None,
    allow_404: bool = False,
) -> Optional[Dict[str, Any]]:
    response = SESSION.get(
        url,
        params=params,
        headers=get_headers(),
        timeout=API_HTTP_TIMEOUT,
    )

    if allow_404 and response.status_code == 404:
        return None

    # Ne jamais dormir automatiquement sur Retry-After.
    # Le 429 remonte immédiatement comme HTTPError.
    response.raise_for_status()
    return response.json()


# ============================================================================
# OUTILS DOI / TEXTE
# ============================================================================

def normalize_doi(value: str) -> str:
    if not value:
        return ""

    value = value.strip()

    prefixes = (
        "https://doi.org/",
        "http://doi.org/",
        "https://dx.doi.org/",
        "http://dx.doi.org/",
        "doi:",
    )

    lower = value.lower()

    for prefix in prefixes:
        if lower.startswith(prefix):
            value = value[len(prefix):]
            break

    value = value.strip().strip(" \t\r\n<>[]{}\"'")
    value = value.rstrip(".,;")

    return value.lower()


def doi_url(doi: str) -> str:
    return f"https://doi.org/{normalize_doi(doi)}"


def extract_doi(value: Any) -> Optional[str]:
    if value is None:
        return None

    if isinstance(value, str):
        match = DOI_PATTERN.search(value)
        return normalize_doi(match.group(0)) if match else None

    if isinstance(value, dict):
        for key in (
            "doi",
            "DOI",
            "id",
            "identifier",
            "subject-id",
            "object-id",
            "url",
            "URL",
        ):
            if key in value:
                found = extract_doi(value[key])
                if found:
                    return found

        for item in value.values():
            found = extract_doi(item)
            if found:
                return found

    if isinstance(value, list):
        for item in value:
            found = extract_doi(item)
            if found:
                return found

    return None


def build_exact_doi_regex(doi: str) -> re.Pattern:
    """
    Regex très stricte sur le DOI, mais tolérante aux retours ligne /
    espaces injectés dans le XML.

    Exemple :
       10.24396/ORDAR-89
       10.24396/
       ORDAR-89
       https://doi.org/10.24396/ORDAR-89
    """
    doi = normalize_doi(doi)

    chars = []
    for char in doi:
        chars.append(re.escape(char))
        chars.append(r"\s*")

    doi_expression = "".join(chars)

    prefix = (
        r"(?:https?://(?:dx\.)?doi\.org/\s*|doi:\s*)?"
    )

    # Borne de fin stricte :
    # empêche par exemple 10.24396/ORDAR-1 de correspondre à
    # 10.24396/ORDAR-10, ORDAR-11, ORDAR-1A, etc.
    #
    # La ponctuation de fin de phrase reste autorisée :
    #   ORDAR-1.
    #   ORDAR-1,
    #   (ORDAR-1)
    boundary = r"(?![A-Za-z0-9_/-]|\.[A-Za-z0-9])"

    return re.compile(
        prefix + doi_expression + boundary,
        re.IGNORECASE,
    )


def compact_whitespace(text: str) -> str:
    return re.sub(r"\s+", " ", text or "").strip()


def make_context_snippet(
    text: str,
    match_start: int,
    match_end: int,
    radius: int = 140,
) -> str:
    start = max(0, match_start - radius)
    end = min(len(text), match_end + radius)

    snippet = compact_whitespace(text[start:end])

    if start > 0:
        snippet = "… " + snippet

    if end < len(text):
        snippet += " …"

    return snippet


def xml_local_name(tag: str) -> str:
    return tag.rsplit("}", 1)[-1] if "}" in tag else tag


# ============================================================================
# FILTRAGE DES PREPRINTS
# ============================================================================

def looks_like_preprint(metadata: Dict[str, Any]) -> bool:
    values = [
        metadata.get("type"),
        metadata.get("subtype"),
        metadata.get("journal"),
        metadata.get("publisher"),
        metadata.get("url"),
        metadata.get("source_name"),
    ]

    text = " ".join(
        str(v) for v in values if v is not None
    ).lower()

    type_value = str(metadata.get("type") or "").lower()
    subtype_value = str(metadata.get("subtype") or "").lower()

    if type_value in PREPRINT_TYPES:
        return True

    if subtype_value in PREPRINT_TYPES:
        return True

    if "preprint" in type_value or "preprint" in subtype_value:
        return True

    if any(marker in text for marker in PREPRINT_SOURCE_MARKERS):
        return True

    doi = normalize_doi(metadata.get("doi") or "")

    if doi:
        for pattern in PREPRINT_DOI_PATTERNS:
            if pattern.search(doi):
                return True

    return False


def is_publication_type(value: Optional[str]) -> bool:
    if not value:
        return True

    normalized = (
        str(value)
        .lower()
        .replace("_", "-")
        .strip()
    )

    if normalized in PREPRINT_TYPES:
        return False

    return normalized in PUBLICATION_TYPES


# ============================================================================
# MÉTADONNÉES CROSSREF / DATACITE
# ============================================================================

def first_text(value: Any) -> Optional[str]:
    if value is None:
        return None

    if isinstance(value, str):
        return value or None

    if isinstance(value, list):
        for item in value:
            if isinstance(item, str) and item:
                return item

            if isinstance(item, dict):
                for key in ("title", "name"):
                    if item.get(key):
                        return item[key]

    return None


def year_from_crossref(work: Dict[str, Any]) -> Optional[int]:
    for field in (
        "published-print",
        "published-online",
        "published",
        "issued",
        "created",
    ):
        date_parts = (
            (work.get(field) or {})
            .get("date-parts")
            or []
        )

        if date_parts and date_parts[0]:
            try:
                return int(date_parts[0][0])
            except (TypeError, ValueError):
                pass

    created = work.get("created") or {}
    dt = created.get("date-time")

    if isinstance(dt, str) and len(dt) >= 4:
        try:
            return int(dt[:4])
        except ValueError:
            pass

    return None


def crossref_authors(work: Dict[str, Any]) -> List[str]:
    result = []

    for author in work.get("author") or []:
        name = (
            f"{author.get('given', '')} "
            f"{author.get('family', '')}"
        ).strip()

        if name:
            result.append(name)

    return result


def datacite_authors(attributes: Dict[str, Any]) -> List[str]:
    result = []

    for creator in attributes.get("creators") or []:
        name = creator.get("name")

        if not name:
            name = (
                f"{creator.get('givenName', '')} "
                f"{creator.get('familyName', '')}"
            ).strip()

        if name:
            result.append(name)

    return result


def crossref_metadata(doi: str) -> Optional[Dict[str, Any]]:
    params: Dict[str, Any] = {}

    if CROSSREF_MAILTO:
        params["mailto"] = CROSSREF_MAILTO

    return request_json(
        f"{CROSSREF_API}/works/{quote(normalize_doi(doi), safe='')}",
        params=params,
        allow_404=True,
    )


def datacite_metadata(doi: str) -> Optional[Dict[str, Any]]:
    return request_json(
        f"{DATACITE_API}/dois/{quote(normalize_doi(doi), safe='')}",
        allow_404=True,
    )


def publication_from_crossref(
    work: Dict[str, Any],
) -> Dict[str, Any]:
    doi = normalize_doi(work.get("DOI") or "")

    return {
        "doi": doi or None,
        "title": first_text(work.get("title")),
        "year": year_from_crossref(work),
        "type": work.get("type"),
        "subtype": work.get("subtype"),
        "authors": crossref_authors(work),
        "journal": first_text(work.get("container-title")),
        "publisher": work.get("publisher"),
        "url": work.get("URL") or (
            doi_url(doi) if doi else None
        ),
        "metadata_source": "Crossref",
    }


def publication_from_datacite(
    record: Dict[str, Any],
) -> Dict[str, Any]:
    attributes = record.get("attributes") or {}
    types = attributes.get("types") or {}

    title = None
    titles = attributes.get("titles") or []

    if titles:
        title = titles[0].get("title")

    return {
        "doi": normalize_doi(
            attributes.get("doi")
            or record.get("id")
            or ""
        ) or None,
        "title": title,
        "year": attributes.get("publicationYear"),
        "type": (
            types.get("resourceTypeGeneral")
            or types.get("resourceType")
        ),
        "subtype": types.get("resourceType"),
        "authors": datacite_authors(attributes),
        "journal": None,
        "publisher": attributes.get("publisher"),
        "url": attributes.get("url"),
        "metadata_source": "DataCite",
    }


def resolve_publication_metadata(
    doi: str,
) -> Dict[str, Any]:
    doi = normalize_doi(doi)

    try:
        crossref = crossref_metadata(doi)

        if crossref and crossref.get("message"):
            return publication_from_crossref(
                crossref["message"]
            )

    except requests.RequestException:
        pass

    try:
        datacite = datacite_metadata(doi)

        if datacite and datacite.get("data"):
            return publication_from_datacite(
                datacite["data"]
            )

    except requests.RequestException:
        pass

    return {
        "doi": doi,
        "title": None,
        "year": None,
        "type": None,
        "subtype": None,
        "authors": [],
        "journal": None,
        "publisher": None,
        "url": doi_url(doi),
        "metadata_source": None,
    }


# ============================================================================
# AGRÉGATION
# ============================================================================

def evidence(
    source: str,
    method: str,
    relation: str,
    direction: str,
    confidence: str,
    detail: Optional[str] = None,
) -> Dict[str, Any]:
    result = {
        "source": source,
        "method": method,
        "relation": relation,
        "direction": direction,
        "confidence": confidence,
    }

    if detail:
        result["detail"] = detail

    return result


class ResultCollector:
    def __init__(self, dataset_doi: str):
        self.dataset_doi = normalize_doi(dataset_doi)
        self.items: Dict[str, Dict[str, Any]] = {}
        self.metadata_cache: Dict[str, Dict[str, Any]] = {}

    def resolve(self, doi: str) -> Dict[str, Any]:
        doi = normalize_doi(doi)

        if doi not in self.metadata_cache:
            self.metadata_cache[doi] = (
                resolve_publication_metadata(doi)
            )

        return dict(self.metadata_cache[doi])

    def add(
        self,
        publication_doi: Optional[str],
        ev: Dict[str, Any],
        metadata: Optional[Dict[str, Any]] = None,
        source_id: Optional[str] = None,
        contexts: Optional[List[Dict[str, Any]]] = None,
    ) -> bool:
        doi = normalize_doi(publication_doi or "")

        if doi and doi == self.dataset_doi:
            return False

        if metadata is None:
            metadata = (
                self.resolve(doi)
                if doi
                else {
                    "doi": None,
                    "title": None,
                    "year": None,
                    "type": None,
                    "subtype": None,
                    "authors": [],
                    "journal": None,
                    "publisher": None,
                    "url": None,
                    "metadata_source": None,
                }
            )

        # EXCLUSION PREPRINT
        if looks_like_preprint(metadata):
            return False

        work_type = metadata.get("type")

        if work_type and not is_publication_type(work_type):
            normalized = (
                str(work_type)
                .lower()
                .replace("_", "-")
            )

            # Objets clairement non-publications.
            if normalized in {
                "dataset",
                "software",
                "physicalobject",
                "physical-object",
                "image",
                "sound",
                "audiovisual",
                "instrument",
                "service",
                "supplementary-materials",
                "supplementary-material",
                "paratext",
            }:
                return False

        key = doi or source_id

        if not key:
            return False

        if key not in self.items:
            self.items[key] = {
                **metadata,
                "doi": doi or metadata.get("doi"),
                "evidence": [],
                "contexts": [],
            }

        item = self.items[key]

        # Si OpenAlex fournit une byline brute, elle est préférable aux
        # noms normalisés Crossref/OpenAlex pour l'affichage demandé.
        if (
            metadata.get("authors_are_raw_byline")
            and metadata.get("authors")
        ):
            item["authors"] = list(metadata["authors"])
            item["authors_are_raw_byline"] = True

        for field in (
            "title",
            "year",
            "type",
            "subtype",
            "authors",
            "journal",
            "publisher",
            "url",
            "metadata_source",
        ):
            if not item.get(field) and metadata.get(field):
                item[field] = metadata[field]

        if ev not in item["evidence"]:
            item["evidence"].append(ev)

        for context in contexts or []:
            if context not in item["contexts"]:
                item["contexts"].append(context)

        return True

    def as_list(self) -> List[Dict[str, Any]]:
        values = list(self.items.values())

        confidence_rank = {
            "explicit": 0,
            "verified_fulltext": 1,
            "citation_graph": 2,
        }

        def sort_key(item: Dict[str, Any]):
            best = min(
                (
                    confidence_rank.get(
                        e.get("confidence"),
                        9,
                    )
                    for e in item.get("evidence") or []
                ),
                default=9,
            )

            return (
                best,
                -(item.get("year") or 0),
                (item.get("title") or "").lower(),
            )

        values.sort(key=sort_key)
        return values


# ============================================================================
# DATACITE
# ============================================================================

def search_datacite(
    dataset_doi: str,
    collector: ResultCollector,
) -> Dict[str, int]:
    dataset_doi = normalize_doi(dataset_doi)

    stats = {
        "direct_related_identifiers": 0,
        "reverse_related_identifiers": 0,
        "event_citations": 0,
        "event_references": 0,
    }

    dataset_record = datacite_metadata(dataset_doi)

    if dataset_record and dataset_record.get("data"):
        data = dataset_record["data"]
        attrs = data.get("attributes") or {}

        # Dataset -> ressource liée
        for rel in attrs.get("relatedIdentifiers") or []:
            if (
                str(
                    rel.get("relatedIdentifierType", "")
                ).lower()
                != "doi"
            ):
                continue

            target_doi = normalize_doi(
                rel.get("relatedIdentifier") or ""
            )

            if (
                not target_doi
                or target_doi == dataset_doi
            ):
                continue

            relation = (
                rel.get("relationType")
                or "RelatedIdentifier"
            )

            added = collector.add(
                target_doi,
                evidence(
                    source="DataCite",
                    method="dataset.relatedIdentifiers",
                    relation=relation,
                    direction="dataset -> related work",
                    confidence="explicit",
                    detail=rel.get(
                        "relationTypeInformation"
                    ),
                ),
            )

            if added:
                stats[
                    "direct_related_identifiers"
                ] += 1

        # Event Data exposé dans relationships
        relationships = data.get("relationships") or {}

        for relationship_name, stat_name in (
            ("citations", "event_citations"),
            ("references", "event_references"),
        ):
            rel_data = (
                (
                    relationships
                    .get(relationship_name)
                    or {}
                )
                .get("data")
                or []
            )

            for rel in rel_data:
                target_doi = normalize_doi(
                    rel.get("id") or ""
                )

                if (
                    not target_doi
                    or target_doi == dataset_doi
                ):
                    continue

                added = collector.add(
                    target_doi,
                    evidence(
                        source="DataCite",
                        method=(
                            f"relationships."
                            f"{relationship_name}"
                        ),
                        relation=(
                            relationship_name[:-1]
                        ),
                        direction=(
                            "publication -> dataset"
                            if relationship_name
                            == "citations"
                            else "dataset -> related work"
                        ),
                        confidence="explicit",
                        detail="DataCite Event Data",
                    ),
                )

                if added:
                    stats[stat_name] += 1

    # Recherche inverse :
    # autres DOI dont relatedIdentifier == DOI dataset
    page = 1
    page_size = 100

    while True:
        params = {
            "query": (
                "relatedIdentifiers."
                "relatedIdentifier:"
                f'"{dataset_doi}"'
            ),
            "page[size]": page_size,
            "page[number]": page,
            "detail": "true",
        }

        response = request_json(
            f"{DATACITE_API}/dois",
            params=params,
        ) or {}

        records = response.get("data") or []

        for record in records:
            attrs = record.get("attributes") or {}

            publication_doi = normalize_doi(
                attrs.get("doi")
                or record.get("id")
                or ""
            )

            if (
                not publication_doi
                or publication_doi == dataset_doi
            ):
                continue

            for rel in (
                attrs.get("relatedIdentifiers")
                or []
            ):
                if (
                    str(
                        rel.get(
                            "relatedIdentifierType",
                            "",
                        )
                    ).lower()
                    != "doi"
                ):
                    continue

                related_doi = normalize_doi(
                    rel.get("relatedIdentifier")
                    or ""
                )

                if related_doi != dataset_doi:
                    continue

                metadata = publication_from_datacite(
                    record
                )

                added = collector.add(
                    publication_doi,
                    evidence(
                        source="DataCite",
                        method=(
                            "reverse "
                            "relatedIdentifiers query"
                        ),
                        relation=(
                            rel.get("relationType")
                            or "RelatedIdentifier"
                        ),
                        direction=(
                            "publication/related work "
                            "-> dataset"
                        ),
                        confidence="explicit",
                        detail=rel.get(
                            "relationTypeInformation"
                        ),
                    ),
                    metadata=metadata,
                )

                if added:
                    stats[
                        "reverse_related_identifiers"
                    ] += 1

        if len(records) < page_size:
            break

        page += 1

    return stats


# ============================================================================
# CROSSREF
# ============================================================================

def relation_points_to_dataset(
    rel: Dict[str, Any],
    dataset_doi: str,
) -> bool:
    identifier = (
        rel.get("id")
        or rel.get("identifier")
    )

    return (
        normalize_doi(str(identifier or ""))
        == normalize_doi(dataset_doi)
    )


def search_crossref_relations(
    dataset_doi: str,
    collector: ResultCollector,
) -> int:
    dataset_doi = normalize_doi(dataset_doi)
    count = 0
    cursor = "*"

    while cursor:
        params: Dict[str, Any] = {
            "filter": (
                f"relation.object:{dataset_doi}"
            ),
            "rows": 100,
            "cursor": cursor,
        }

        if CROSSREF_MAILTO:
            params["mailto"] = CROSSREF_MAILTO

        response = request_json(
            f"{CROSSREF_API}/works",
            params=params,
        ) or {}

        message = response.get("message") or {}
        works = message.get("items") or []

        for work in works:
            publication_doi = normalize_doi(
                work.get("DOI") or ""
            )

            if not publication_doi:
                continue

            metadata = publication_from_crossref(
                work
            )

            if looks_like_preprint(metadata):
                continue

            relation_map = work.get("relation") or {}
            matched = False

            for (
                relation_type,
                related_items,
            ) in relation_map.items():
                if not isinstance(
                    related_items,
                    list,
                ):
                    continue

                for rel in related_items:
                    if not isinstance(rel, dict):
                        continue

                    if not relation_points_to_dataset(
                        rel,
                        dataset_doi,
                    ):
                        continue

                    matched = True

                    added = collector.add(
                        publication_doi,
                        evidence(
                            source="Crossref",
                            method=(
                                "REST relation.object"
                            ),
                            relation=relation_type,
                            direction=(
                                "publication -> dataset"
                            ),
                            confidence="explicit",
                            detail=(
                                "asserted-by="
                                + str(
                                    rel.get(
                                        "asserted-by"
                                    )
                                )
                                if rel.get(
                                    "asserted-by"
                                )
                                else None
                            ),
                        ),
                        metadata=metadata,
                    )

                    if added:
                        count += 1

            # Le filtre relation.object indique une relation,
            # mais la représentation exacte peut évoluer.
            if not matched:
                added = collector.add(
                    publication_doi,
                    evidence(
                        source="Crossref",
                        method="REST relation.object",
                        relation="related-to",
                        direction=(
                            "publication -> dataset"
                        ),
                        confidence="explicit",
                    ),
                    metadata=metadata,
                )

                if added:
                    count += 1

        next_cursor = message.get("next-cursor")

        if not next_cursor or not works:
            break

        cursor = next_cursor

    return count


def crossref_datacitation_items(
    data: Dict[str, Any],
) -> List[Dict[str, Any]]:
    message = data.get("message", data)

    if isinstance(message, list):
        return [
            item
            for item in message
            if isinstance(item, dict)
        ]

    if not isinstance(message, dict):
        return []

    for key in (
        "items",
        "events",
        "data",
    ):
        items = message.get(key)

        if isinstance(items, list):
            return [
                item
                for item in items
                if isinstance(item, dict)
            ]

    return []


def candidate_subject_doi(
    item: Dict[str, Any],
) -> Optional[str]:
    for key in (
        "subject",
        "subject-id",
        "subj",
        "subj-id",
        "source",
        "source-id",
    ):
        if key in item:
            doi = extract_doi(item[key])

            if doi:
                return doi

    return None


def search_crossref_datacitations(
    dataset_doi: str,
    collector: ResultCollector,
) -> int:
    dataset_doi = normalize_doi(dataset_doi)

    params: Dict[str, Any] = {
        "object-id": dataset_doi,
    }

    if CROSSREF_MAILTO:
        params["mailto"] = CROSSREF_MAILTO

    data = request_json(
        f"{CROSSREF_API}/beta/datacitations/",
        params=params,
    ) or {}

    count = 0

    for item in crossref_datacitation_items(
        data
    ):
        publication_doi = candidate_subject_doi(
            item
        )

        if not publication_doi:
            continue

        publication_doi = normalize_doi(
            publication_doi
        )

        if publication_doi == dataset_doi:
            continue

        metadata = (
            collector.resolve(publication_doi)
        )

        if looks_like_preprint(metadata):
            continue

        relation = (
            item.get("relation-type")
            or item.get("relationType")
            or item.get("type")
            or "data-citation"
        )

        added = collector.add(
            publication_doi,
            evidence(
                source="Crossref",
                method="Data Citations API",
                relation=str(relation),
                direction=(
                    "publication -> dataset"
                ),
                confidence="explicit",
                detail=(
                    "Crossref reference/relation "
                    "metadata"
                ),
            ),
            metadata=metadata,
        )

        if added:
            count += 1

    return count


# ============================================================================
# OPENALEX — MÉTADONNÉES
# ============================================================================

def require_openalex_key() -> None:
    if not OPENALEX_API_KEY:
        raise RuntimeError(
            "OPENALEX_API_KEY n'est pas définie."
        )


def openalex_params(
    extra: Optional[Dict[str, Any]] = None,
) -> Dict[str, Any]:
    require_openalex_key()

    result: Dict[str, Any] = {
        "api_key": OPENALEX_API_KEY,
    }

    if extra:
        result.update(extra)

    return result


def openalex_publication(
    work: Dict[str, Any],
) -> Dict[str, Any]:
    authors = []
    authors_are_raw_byline = True

    # OpenAlex conserve l'ordre de la byline dans "authorships".
    # raw_author_name correspond au nom tel qu'il apparaît dans
    # l'enregistrement source de la publication, avant désambiguïsation.
    for authorship in work.get(
        "authorships"
    ) or []:
        author = authorship.get("author") or {}

        name = (
            authorship.get("raw_author_name")
            or author.get("display_name")
        )

        if not authorship.get("raw_author_name"):
            authors_are_raw_byline = False

        if name:
            authors.append(name)

    primary_location = (
        work.get("primary_location")
        or {}
    )

    source = (
        primary_location.get("source")
        or {}
    )

    doi = normalize_doi(
        work.get("doi") or ""
    )

    return {
        "doi": doi or None,
        "title": (
            work.get("title")
            or work.get("display_name")
        ),
        "year": work.get(
            "publication_year"
        ),
        "type": work.get("type"),
        "subtype": None,
        "authors": authors,
        "authors_are_raw_byline": authors_are_raw_byline,
        "journal": source.get(
            "display_name"
        ),
        "source_name": source.get(
            "display_name"
        ),
        "publisher": None,
        "url": (
            work.get("id")
            or (
                doi_url(doi)
                if doi
                else None
            )
        ),
        "metadata_source": "OpenAlex",
        "openalex_id": work.get("id"),
        "has_content": (
            work.get("has_content")
            or {}
        ),
        "content_urls": (
            work.get("content_urls")
            or {}
        ),
        "locations": (
            work.get("locations")
            or []
        ),
        "best_oa_location": (
            work.get("best_oa_location")
            or {}
        ),
    }


def find_openalex_dataset(
    dataset_doi: str,
) -> Optional[Dict[str, Any]]:
    params = openalex_params({
        "filter": (
            f"doi:{doi_url(dataset_doi)}"
        ),
        "include_xpac": "true",
        "per_page": 10,
    })

    data = request_json(
        f"{OPENALEX_API}/works",
        params=params,
    ) or {}

    results = data.get("results") or []

    for work in results:
        if work.get("type") == "dataset":
            return work

    return results[0] if results else None


# ============================================================================
# OPENALEX — GRAPHE DE CITATIONS
# ============================================================================

def search_openalex_citations(
    dataset_doi: str,
    collector: ResultCollector,
) -> int:
    dataset = find_openalex_dataset(
        dataset_doi
    )

    if not dataset:
        return 0

    openalex_id = (
        dataset.get("id")
        or ""
    ).rsplit("/", 1)[-1]

    if not openalex_id:
        return 0

    count = 0
    cursor = "*"

    while cursor:
        params = openalex_params({
            "filter": f"cites:{openalex_id}",
            "per_page": 100,
            "cursor": cursor,
        })

        data = request_json(
            f"{OPENALEX_API}/works",
            params=params,
        ) or {}

        works = data.get("results") or []

        for work in works:
            metadata = openalex_publication(
                work
            )

            # PAS DE PREPRINTS
            if (
                not looks_like_preprint(metadata)
                and not is_publication_type(
                    metadata.get("type")
                )
            ):
                continue

            added = collector.add(
                metadata.get("doi"),
                evidence(
                    source="OpenAlex",
                    method="citation graph",
                    relation="cites",
                    direction=(
                        "publication -> dataset"
                    ),
                    confidence="citation_graph",
                ),
                metadata=metadata,
                source_id=work.get("id"),
            )

            if added:
                count += 1

        next_cursor = (
            data.get("meta")
            or {}
        ).get("next_cursor")

        if not next_cursor or not works:
            break

        cursor = next_cursor

    return count


# ============================================================================
# OPENALEX — OQL
# ============================================================================

def oql_escape_exact(value: str) -> str:
    return (
        value
        .replace("\\", "\\\\")
        .replace('"', '\\"')
    )


def search_openalex_oql_candidates(
    dataset_doi: str,
    max_candidates: int,
) -> Tuple[List[Dict[str, Any]], Dict[str, Any]]:
    """
    Recherche OQL dans le full text.

    Les guillemets demandent une recherche exacte côté OQL.

    V6 : les preprints ne sont PAS exclus à ce stade, car ils peuvent
    contenir la mention du DOI qui manque dans la version éditeur.
    Ils serviront uniquement de pont vers la version publiée et ne seront
    jamais retournés dans les résultats finaux.
    """
    doi = normalize_doi(dataset_doi)
    escaped = oql_escape_exact(doi)

    oql = (
        "works where "
        f'full text has ("{escaped}") '
        "and retracted is (false)"
    )

    cursor = "*"
    candidates: List[Dict[str, Any]] = []
    seen_ids = set()

    stats = {
        "query": oql,
        "reported_count": 0,
        "returned_candidates": 0,
        "api_cost_usd": 0.0,
    }

    while cursor and len(candidates) < max_candidates:
        per_page = min(
            100,
            max_candidates - len(candidates),
        )

        params = openalex_params({
            "oql": oql,
            "per_page": per_page,
            "cursor": cursor,
        })

        data = request_json(
            OPENALEX_API + "/",
            params=params,
        ) or {}

        meta = data.get("meta") or {}

        if not stats["reported_count"]:
            stats["reported_count"] = (
                meta.get("count")
                or 0
            )

        try:
            stats["api_cost_usd"] += float(
                meta.get("cost_usd") or 0
            )
        except (TypeError, ValueError):
            pass

        works = data.get("results") or []

        for work in works:
            work_id = work.get("id")

            if work_id in seen_ids:
                continue

            metadata = openalex_publication(
                work
            )

            # V6 : un preprint est autorisé comme CANDIDAT INTERNE.
            # Il ne sera jamais affiché en sortie ; s'il contient le DOI,
            # il servira uniquement de pont vers la version publiée.
            if (
                not looks_like_preprint(metadata)
                and not is_publication_type(
                    metadata.get("type")
                )
            ):
                continue

            if work_id:
                seen_ids.add(work_id)

            candidates.append(work)

            if len(candidates) >= max_candidates:
                break

        next_cursor = meta.get(
            "next_cursor"
        )

        if not next_cursor or not works:
            break

        cursor = next_cursor

    stats["returned_candidates"] = len(
        candidates
    )

    return candidates, stats


def search_openalex_broad_candidates(
    dataset_doi: str,
    max_candidates: int,
) -> List[Dict[str, Any]]:
    """
    Fallback facultatif uniquement.
    Ces résultats ne sont JAMAIS considérés comme confirmés
    sans vérification littérale dans le GROBID XML.
    """
    cursor = "*"
    candidates: List[Dict[str, Any]] = []
    seen_ids = set()

    while cursor and len(candidates) < max_candidates:
        per_page = min(
            100,
            max_candidates - len(candidates),
        )

        params = openalex_params({
            "search": normalize_doi(
                dataset_doi
            ),
            "per_page": per_page,
            "cursor": cursor,
        })

        data = request_json(
            f"{OPENALEX_API}/works",
            params=params,
        ) or {}

        works = data.get("results") or []

        for work in works:
            work_id = work.get("id")

            if work_id in seen_ids:
                continue

            metadata = openalex_publication(
                work
            )

            if (
                not looks_like_preprint(metadata)
                and not is_publication_type(
                    metadata.get("type")
                )
            ):
                continue

            if work_id:
                seen_ids.add(work_id)

            candidates.append(work)

            if len(candidates) >= max_candidates:
                break

        next_cursor = (
            data.get("meta")
            or {}
        ).get("next_cursor")

        if not next_cursor or not works:
            break

        cursor = next_cursor

    return candidates



# ============================================================================
# RÉSOLUTION VERSION AUTEUR / PREPRINT -> VERSION PUBLIÉE
# ============================================================================

PUBLISHED_RELATION_KEYS_CROSSREF = {
    "is-preprint-of",
    "is-version-of",
    "is-identical-to",
    "is-replaced-by",
}

PUBLISHED_RELATION_TYPES_DATACITE = {
    "isversionof",
    "isidenticalto",
    "ispublishedin",
}


def normalize_title_for_match(title: Optional[str]) -> str:
    """
    Normalisation conservatrice pour comparer une version auteur
    et sa version publiée.
    """
    if not title:
        return ""

    title = html.unescape(title).lower()
    title = re.sub(r"<[^>]+>", " ", title)
    title = re.sub(r"[^\w]+", " ", title, flags=re.UNICODE)
    return compact_whitespace(title)


def authors_family_tokens(authors: Iterable[str]) -> set:
    """
    Produit un petit ensemble de tokens de noms pour comparer les auteurs.
    """
    result = set()

    for author in authors or []:
        cleaned = re.sub(
            r"[^\w\- ]+",
            " ",
            str(author).lower(),
            flags=re.UNICODE,
        )

        tokens = [
            token
            for token in cleaned.split()
            if len(token) >= 2
        ]

        if tokens:
            result.add(tokens[-1])

    return result


def published_dois_from_crossref_relation(
    preprint_doi: str,
) -> List[str]:
    """
    Cherche un DOI de version publiée dans les relations Crossref
    du DOI de preprint.
    """
    result: List[str] = []

    try:
        record = crossref_metadata(preprint_doi)
    except requests.RequestException:
        return result

    if not record or not record.get("message"):
        return result

    message = record["message"]
    relation_map = message.get("relation") or {}

    for relation_type, related_items in relation_map.items():
        relation_key = str(relation_type).lower()

        if relation_key not in PUBLISHED_RELATION_KEYS_CROSSREF:
            continue

        if not isinstance(related_items, list):
            continue

        for related in related_items:
            if not isinstance(related, dict):
                continue

            related_doi = normalize_doi(
                related.get("id")
                or related.get("identifier")
                or ""
            )

            if (
                related_doi
                and related_doi != normalize_doi(preprint_doi)
            ):
                result.append(related_doi)

    return list(dict.fromkeys(result))


def published_dois_from_datacite_relation(
    preprint_doi: str,
) -> List[str]:
    """
    Cherche un DOI de version publiée dans les relatedIdentifiers DataCite.
    """
    result: List[str] = []

    try:
        record = datacite_metadata(preprint_doi)
    except requests.RequestException:
        return result

    if not record or not record.get("data"):
        return result

    attrs = record["data"].get("attributes") or {}

    for related in attrs.get("relatedIdentifiers") or []:
        if (
            str(
                related.get("relatedIdentifierType", "")
            ).lower()
            != "doi"
        ):
            continue

        relation_type = (
            str(related.get("relationType") or "")
            .replace("_", "")
            .replace("-", "")
            .lower()
        )

        if relation_type not in PUBLISHED_RELATION_TYPES_DATACITE:
            continue

        related_doi = normalize_doi(
            related.get("relatedIdentifier") or ""
        )

        if (
            related_doi
            and related_doi != normalize_doi(preprint_doi)
        ):
            result.append(related_doi)

    return list(dict.fromkeys(result))


def search_openalex_published_by_title(
    preprint_metadata: Dict[str, Any],
    max_results: int = 25,
) -> List[Dict[str, Any]]:
    """
    Fallback robuste : cherche dans OpenAlex une publication non-preprint
    ayant le même titre (ou quasi identique), des auteurs compatibles et
    une année proche.

    Retourne une liste ordonnée de candidats avec un score interne.
    """
    title = preprint_metadata.get("title") or ""
    normalized_title = normalize_title_for_match(title)

    if not normalized_title:
        return []

    params = openalex_params({
        "search": title,
        "per_page": max_results,
    })

    data = request_json(
        f"{OPENALEX_API}/works",
        params=params,
    ) or {}

    preprint_year = preprint_metadata.get("year")
    preprint_authors = authors_family_tokens(
        preprint_metadata.get("authors") or []
    )

    candidates = []

    for work in data.get("results") or []:
        metadata = openalex_publication(work)

        if looks_like_preprint(metadata):
            continue

        if not is_publication_type(metadata.get("type")):
            continue

        doi = normalize_doi(metadata.get("doi") or "")

        if not doi:
            continue

        candidate_title = normalize_title_for_match(
            metadata.get("title")
        )

        if not candidate_title:
            continue

        title_ratio = difflib.SequenceMatcher(
            None,
            normalized_title,
            candidate_title,
        ).ratio()

        # On exige un titre très proche.
        if title_ratio < 0.93:
            continue

        candidate_year = metadata.get("year")
        year_score = 0.0

        if preprint_year and candidate_year:
            delta = candidate_year - preprint_year

            # Une version publiée est généralement la même année
            # ou peu après le preprint.
            if delta < -1 or delta > 4:
                continue

            year_score = max(
                0.0,
                1.0 - (abs(delta) * 0.15),
            )

        candidate_authors = authors_family_tokens(
            metadata.get("authors") or []
        )

        author_score = 0.0

        if preprint_authors and candidate_authors:
            overlap = (
                preprint_authors
                & candidate_authors
            )

            author_score = (
                len(overlap)
                / max(
                    1,
                    min(
                        len(preprint_authors),
                        len(candidate_authors),
                    ),
                )
            )

        # Le titre pèse très fortement.
        score = (
            0.78 * title_ratio
            + 0.14 * author_score
            + 0.08 * year_score
        )

        candidates.append({
            "doi": doi,
            "score": round(score, 6),
            "title_ratio": round(title_ratio, 6),
            "author_score": round(author_score, 6),
            "year_score": round(year_score, 6),
            "metadata": metadata,
        })

    candidates.sort(
        key=lambda item: item["score"],
        reverse=True,
    )

    return candidates


def resolve_published_version(
    preprint_metadata: Dict[str, Any],
) -> Optional[Dict[str, Any]]:
    """
    Résout un preprint/version auteur vers sa version publiée.

    Ordre de confiance :
      1. relation Crossref explicite
      2. relation DataCite explicite
      3. rapprochement OpenAlex titre/auteurs/année

    Le résultat final doit obligatoirement être une publication non-preprint.
    """
    preprint_doi = normalize_doi(
        preprint_metadata.get("doi") or ""
    )

    # --------------------------------------------------------------
    # 1. Crossref
    # --------------------------------------------------------------
    if preprint_doi:
        for candidate_doi in published_dois_from_crossref_relation(
            preprint_doi
        ):
            metadata = resolve_publication_metadata(candidate_doi)

            if (
                not looks_like_preprint(metadata)
                and is_publication_type(metadata.get("type"))
            ):
                return {
                    "doi": candidate_doi,
                    "metadata": metadata,
                    "resolution_method":
                        "Crossref preprint/version relation",
                    "resolution_confidence": "explicit",
                }

    # --------------------------------------------------------------
    # 2. DataCite
    # --------------------------------------------------------------
    if preprint_doi:
        for candidate_doi in published_dois_from_datacite_relation(
            preprint_doi
        ):
            metadata = resolve_publication_metadata(candidate_doi)

            if (
                not looks_like_preprint(metadata)
                and is_publication_type(metadata.get("type"))
            ):
                return {
                    "doi": candidate_doi,
                    "metadata": metadata,
                    "resolution_method":
                        "DataCite IsVersionOf/IsIdenticalTo relation",
                    "resolution_confidence": "explicit",
                }

    # --------------------------------------------------------------
    # 3. OpenAlex titre/auteurs/année
    # --------------------------------------------------------------
    matches = search_openalex_published_by_title(
        preprint_metadata
    )

    if matches:
        best = matches[0]

        # Seuil volontairement assez élevé.
        if best["score"] >= 0.88:
            return {
                "doi": best["doi"],
                "metadata": best["metadata"],
                "resolution_method":
                    "OpenAlex title/authors/year match",
                "resolution_confidence":
                    "high" if best["score"] >= 0.94 else "medium",
                "resolution_score": best["score"],
            }

    return None




# ============================================================================
# OPENALEX — FUSION DES CANDIDATS OQL + RECHERCHE LARGE
# ============================================================================

def merge_openalex_candidates(
    oql_candidates: List[Dict[str, Any]],
    broad_candidates: List[Dict[str, Any]],
    max_candidates: int,
) -> Tuple[List[Dict[str, Any]], Dict[str, int]]:
    """
    Fusionne les candidats des deux moteurs OpenAlex.

    Priorité de vérification :
      1. preprints / versions auteur (très utiles comme pont)
      2. candidats présents dans OQL ET search
      3. candidats OQL uniquement
      4. candidats search uniquement

    Aucun preprint n'est renvoyé dans le résultat final :
    il est seulement prioritaire au stade de la vérification.
    """
    records: Dict[str, Dict[str, Any]] = {}

    def key_for(work: Dict[str, Any]) -> Optional[str]:
        work_id = work.get("id")
        if work_id:
            return work_id

        doi = normalize_doi(work.get("doi") or "")
        if doi:
            return f"doi:{doi}"

        return None

    for source_name, works in (
        ("oql", oql_candidates),
        ("broad_search", broad_candidates),
    ):
        for work in works:
            key = key_for(work)
            if not key:
                continue

            if key not in records:
                records[key] = {
                    "work": work,
                    "sources": set(),
                }

            records[key]["sources"].add(source_name)

    ranked = []

    for item in records.values():
        work = item["work"]
        metadata = openalex_publication(work)
        is_preprint = looks_like_preprint(metadata)
        both_sources = len(item["sources"]) > 1

        if is_preprint:
            rank = 0
        elif both_sources:
            rank = 1
        elif "oql" in item["sources"]:
            rank = 2
        else:
            rank = 3

        ranked.append(
            (
                rank,
                -(metadata.get("year") or 0),
                metadata.get("title") or "",
                work,
            )
        )

    ranked.sort(key=lambda row: (row[0], row[1], row[2].lower()))

    merged = [
        row[3]
        for row in ranked[:max_candidates]
    ]

    stats = {
        "oql_candidates": len(oql_candidates),
        "broad_candidates": len(broad_candidates),
        "union_candidates": len(records),
        "selected_for_verification": len(merged),
        "selected_preprints": sum(
            1
            for work in merged
            if looks_like_preprint(
                openalex_publication(work)
            )
        ),
    }

    return merged, stats



# ============================================================================
# GROBID / TEI XML
# ============================================================================

@dataclass
class TextBlock:
    section: Optional[str]
    block_type: str
    text: str


def immediate_head_text(
    element: ET.Element,
) -> Optional[str]:
    for child in list(element):
        if xml_local_name(child.tag) == "head":
            text = compact_whitespace(
                " ".join(child.itertext())
            )

            return text or None

    return None


def element_text_and_link_attributes(
    element: ET.Element,
) -> str:
    """
    Construit le contenu vérifiable d'un bloc TEI.

    GROBID peut conserver une URL/DOI uniquement dans un attribut XML,
    par exemple :
        <ref target="https://doi.org/10.xxxx/yyyy">Supplementary data</ref>

    On concatène donc le texte visible ET les attributs susceptibles
    de contenir une URI ou un identifiant.
    """
    parts = list(element.itertext())

    interesting_attributes = {
        "target",
        "href",
        "url",
        "uri",
        "corresp",
        "ref",
        "source",
        "sameAs",
    }

    for descendant in element.iter():
        for key, value in descendant.attrib.items():
            local_key = xml_local_name(key)

            if (
                local_key in interesting_attributes
                or "href" in local_key.lower()
                or "target" in local_key.lower()
            ):
                if value:
                    parts.append(value)

    return compact_whitespace(" ".join(parts))


def extract_tei_blocks(
    root: ET.Element,
) -> List[TextBlock]:
    """
    Extrait des blocs avec leur section la plus proche.
    Le contenu inclut texte visible + attributs URI pertinents.
    """
    blocks: List[TextBlock] = []

    leaf_tags = {
        "p",
        "item",
        "note",
        "figDesc",
        "caption",
        "bibl",
        "biblStruct",
    }

    def walk(
        element: ET.Element,
        section: Optional[str] = None,
    ) -> None:
        tag = xml_local_name(
            element.tag
        )

        current_section = section

        if tag == "div":
            head = immediate_head_text(
                element
            )

            if head:
                current_section = head

        elif tag == "listBibl":
            current_section = (
                current_section
                or "References"
            )

        elif tag == "back":
            current_section = (
                current_section
                or "Back matter"
            )

        if tag in leaf_tags:
            block_text = (
                element_text_and_link_attributes(
                    element
                )
            )

            if block_text:
                blocks.append(
                    TextBlock(
                        section=current_section,
                        block_type=tag,
                        text=block_text,
                    )
                )

            return

        for child in list(element):
            if xml_local_name(
                child.tag
            ) == "head":
                continue

            walk(
                child,
                current_section,
            )

    walk(root)
    return blocks


CLASSIFICATION_RULES = [
    (
        "supplementary_material",
        (
            r"\bsupplementary\b",
            r"\bsupplemental\b",
            r"\bsupplement\b",
            r"\bsupp\.\s*(?:table|fig|figure|data|material)",
            r"\bsupporting information\b",
            r"\bsupporting material\b",
            r"\bsupporting data\b",

            # Notations scientifiques usuelles de matériel supplémentaire :
            # Table S1, Fig. S2, Figure S3, Dataset S1, Data S1...
            r"\btable\s+s\d+[a-z]?\b",
            r"\bfig(?:ure)?\.?\s+s\d+[a-z]?\b",
            r"\bdataset\s+s\d+[a-z]?\b",
            r"\bdata\s+s\d+[a-z]?\b",
            r"\bappendix\s+s\d+[a-z]?\b",
            r"\btable\s+s\d+[a-z]?\s*[,;:]",
            r"\b(?:table|fig(?:ure)?|dataset)\s+s\d+[a-z]?\b",
        ),
    ),
    (
        "data_availability",
        (
            r"\bdata availability\b",
            r"\bavailability of data\b",
            r"\bdata and code availability\b",
            r"\bdata availability statement\b",
        ),
    ),
    (
        "data_repository",
        (
            r"\brepositor(?:y|ies)\b",
            r"\bdeposited\b",
            r"\barchived\b",
            r"\bdata (?:are|is) available\b",
            r"\bdataset (?:is|are) available\b",
            r"\bavailable (?:at|from|via)\b",
        ),
    ),
    (
        "data_used",
        (
            r"\bdata used\b",
            r"\bdataset used\b",
            r"\bused (?:the|these) data\b",
            r"\bused (?:the|this) dataset\b",
            r"\bdata obtained from\b",
            r"\bdata retrieved from\b",
        ),
    ),
    (
        "data_generated",
        (
            r"\bdata generated\b",
            r"\bgenerated data\b",
            r"\bdata produced\b",
            r"\bproduced data\b",
            r"\bdata collected\b",
            r"\bcollected data\b",
        ),
    ),
]


def classify_context(
    section: Optional[str],
    block_type: str,
    text: str,
) -> Tuple[str, str]:
    """
    Retourne (classification, niveau_confiance_contextuel).
    """
    joined = compact_whitespace(
        f"{section or ''} {text}"
    ).lower()

    if block_type in {
        "bibl",
        "biblStruct",
    }:
        return (
            "citation_reference",
            "high",
        )

    if section and re.search(
        r"\b(reference|references|bibliograph)",
        section,
        re.I,
    ):
        return (
            "citation_reference",
            "high",
        )

    for classification, patterns in (
        CLASSIFICATION_RULES
    ):
        for pattern in patterns:
            if re.search(
                pattern,
                joined,
                re.I,
            ):
                return (
                    classification,
                    "high",
                )

    if section and re.search(
        r"\bmethods?\b|materials? and methods",
        section,
        re.I,
    ):
        return (
            "methods",
            "medium",
        )

    return (
        "other",
        "low",
    )


def find_doi_contexts_in_tei(
    xml_text: str,
    dataset_doi: str,
) -> List[Dict[str, Any]]:
    pattern = build_exact_doi_regex(
        dataset_doi
    )

    try:
        root = ET.fromstring(xml_text)
        blocks = extract_tei_blocks(
            root
        )

    except ET.ParseError:
        # Fallback brut si le XML est imparfait.
        raw = html.unescape(
            re.sub(
                r"<[^>]+>",
                " ",
                xml_text,
            )
        )

        blocks = [
            TextBlock(
                section=None,
                block_type="raw_xml",
                text=compact_whitespace(raw),
            )
        ]

    contexts: List[Dict[str, Any]] = []

    for block in blocks:
        for match in pattern.finditer(
            block.text
        ):
            classification, confidence = (
                classify_context(
                    block.section,
                    block.block_type,
                    block.text,
                )
            )

            contexts.append({
                "classification": classification,
                "classification_confidence":
                    confidence,
                "section": block.section,
                "block_type": block.block_type,
                "snippet": make_context_snippet(
                    block.text,
                    match.start(),
                    match.end(),
                ),
            })

    # Si aucun bloc n'a donné de résultat, on vérifie le XML brut.
    # Cela couvre les DOI présents dans des attributs hors des leaf_tags.
    if not contexts:
        raw_pattern = build_exact_doi_regex(
            dataset_doi
        )

        raw_match = raw_pattern.search(
            html.unescape(xml_text)
        )

        if raw_match:
            raw_context = html.unescape(
                xml_text[
                    max(0, raw_match.start() - 300):
                    min(len(xml_text), raw_match.end() + 300)
                ]
            )

            raw_context = compact_whitespace(
                re.sub(
                    r"<[^>]+>",
                    " ",
                    raw_context,
                )
            )

            classification, confidence = classify_context(
                None,
                "raw_xml_attribute",
                raw_context,
            )

            contexts.append({
                "classification": classification,
                "classification_confidence":
                    confidence,
                "section": None,
                "block_type": "raw_xml_attribute",
                "snippet": raw_context,
            })

    # Dédoublonnage
    unique = []
    seen = set()

    for context in contexts:
        key = (
            context.get("classification"),
            context.get("section"),
            context.get("snippet"),
        )

        if key in seen:
            continue

        seen.add(key)
        unique.append(context)

    return unique


def download_grobid_xml(
    work: Dict[str, Any],
) -> Optional[str]:
    require_openalex_key()

    work_id = (
        work.get("id")
        or ""
    ).rsplit("/", 1)[-1]

    if not work_id:
        return None

    has_content = (
        work.get("has_content")
        or {}
    )

    content_urls = (
        work.get("content_urls")
        or {}
    )

    grobid_url = content_urls.get(
        "grobid_xml"
    )

    if not grobid_url:
        if not has_content.get(
            "grobid_xml"
        ):
            return None

        grobid_url = (
            f"{OPENALEX_CONTENT}/works/"
            f"{work_id}.grobid-xml"
        )

    try:
        response = CONTENT_SESSION.get(
            grobid_url,
            params={
                "api_key": OPENALEX_API_KEY,
            },
            headers={
                "User-Agent": USER_AGENT,
                "Accept": (
                    "application/xml,"
                    "text/xml;q=0.9,*/*;q=0.8"
                ),
            },
            timeout=CONTENT_HTTP_TIMEOUT,
            allow_redirects=True,
        )
    except requests.RequestException:
        return None

    if response.status_code in (
        401, 403, 404, 410, 429, 500, 502, 503, 504
    ):
        return None

    try:
        response.raise_for_status()
    except requests.RequestException:
        return None

    return response.text



def find_doi_contexts_in_plain_text(
    text: str,
    dataset_doi: str,
    *,
    source_kind: str,
    page_number: Optional[int] = None,
) -> List[Dict[str, Any]]:
    pattern = build_exact_doi_regex(dataset_doi)
    contexts: List[Dict[str, Any]] = []

    for match in pattern.finditer(text or ""):
        snippet = make_context_snippet(
            text,
            match.start(),
            match.end(),
            radius=420,
        )

        classification, confidence = classify_context(
            None,
            source_kind,
            snippet,
        )

        context = {
            "classification": classification,
            "classification_confidence": confidence,
            "section": None,
            "block_type": source_kind,
            "snippet": snippet,
        }

        if page_number is not None:
            context["page"] = page_number

        contexts.append(context)

    unique = []
    seen = set()

    for context in contexts:
        key = (
            context.get("classification"),
            context.get("page"),
            context.get("snippet"),
        )
        if key in seen:
            continue

        seen.add(key)
        unique.append(context)

    return unique


PDF_WORKER_CODE = r"""
import json
import re
import sys

try:
    import pymupdf
except ImportError:
    print(json.dumps({
        "ok": False,
        "error": "PYMUPDF_NOT_INSTALLED"
    }))
    sys.exit(3)


def normalize_doi(value):
    value = (value or "").strip().lower()

    for prefix in (
        "https://doi.org/",
        "http://doi.org/",
        "https://dx.doi.org/",
        "http://dx.doi.org/",
        "doi:",
    ):
        if value.startswith(prefix):
            value = value[len(prefix):]
            break

    return value.strip().rstrip(".,;")


def build_pattern(doi):
    chars = []

    for char in normalize_doi(doi):
        chars.append(re.escape(char))
        chars.append(r"\s*")

    boundary = r"(?![A-Za-z0-9_/-]|\.[A-Za-z0-9])"

    return re.compile(
        r"(?:https?://(?:dx\.)?doi\.org/\s*|doi:\s*)?"
        + "".join(chars)
        + boundary,
        re.IGNORECASE,
    )


def compact(text):
    return re.sub(r"\s+", " ", text or "").strip()


pdf_path = sys.argv[1]
dataset_doi = sys.argv[2]

pattern = build_pattern(dataset_doi)
results = []

try:
    doc = pymupdf.open(pdf_path)

    for page_index in range(doc.page_count):
        page = doc.load_page(page_index)

        # Texte visible.
        try:
            page_text = page.get_text("text") or ""
        except Exception:
            page_text = ""

        # Liens / annotations URI : un DOI peut ne pas être visible dans
        # le flux texte mais exister comme cible d'un hyperlien.
        link_values = []

        try:
            for link in page.get_links() or []:
                uri = link.get("uri")

                if uri:
                    link_values.append(str(uri))
        except Exception:
            pass

        searchable = page_text

        if link_values:
            searchable += "\n" + "\n".join(link_values)

        for match in pattern.finditer(searchable):
            radius = 500
            start = max(0, match.start() - radius)
            end = min(len(searchable), match.end() + radius)

            results.append({
                "page": page_index + 1,
                "snippet": compact(searchable[start:end]),
            })

    doc.close()

except Exception as exc:
    print(json.dumps({
        "ok": False,
        "error": "PDF_PARSE_ERROR",
        "detail": str(exc)[:500],
    }))
    sys.exit(4)

print(json.dumps({
    "ok": True,
    "matches": results,
}))
"""


def extract_pdf_contexts(
    pdf_bytes: bytes,
    dataset_doi: str,
) -> Tuple[List[Dict[str, Any]], str]:
    """
    Vérifie le DOI dans un PDF avec PyMuPDF dans un sous-processus isolé.

    Retour :
        (contexts, status)

    status :
        matched
        no_match
        timeout
        parse_error

    Le sous-processus garantit qu'un PDF défectueux ne peut pas bloquer
    indéfiniment le processus principal.
    """
    global PDF_EXTRACTION_TIMEOUT

    temp_path = None

    try:
        with tempfile.NamedTemporaryFile(
            suffix=".pdf",
            delete=False,
        ) as tmp:
            tmp.write(pdf_bytes)
            temp_path = tmp.name

        try:
            completed = subprocess.run(
                [
                    sys.executable,
                    "-c",
                    PDF_WORKER_CODE,
                    temp_path,
                    normalize_doi(dataset_doi),
                ],
                capture_output=True,
                text=True,
                timeout=PDF_EXTRACTION_TIMEOUT,
                check=False,
            )

        except subprocess.TimeoutExpired:
            return [], "timeout"

        output = (completed.stdout or "").strip()

        if not output:
            return [], "parse_error"

        try:
            payload = json.loads(output.splitlines()[-1])
        except json.JSONDecodeError:
            return [], "parse_error"

        if not payload.get("ok"):
            if payload.get("error") == "PYMUPDF_NOT_INSTALLED":
                raise RuntimeError(
                    "Le module pymupdf est requis pour la vérification PDF. "
                    "Installe-le avec : python3 -m pip install pymupdf"
                )

            return [], "parse_error"

        raw_matches = payload.get("matches") or []

        if not raw_matches:
            return [], "no_match"

        contexts: List[Dict[str, Any]] = []

        for item in raw_matches:
            snippet = item.get("snippet") or ""

            classification, confidence = classify_context(
                None,
                "pdf_text",
                snippet,
            )

            contexts.append({
                "classification": classification,
                "classification_confidence": confidence,
                "section": None,
                "block_type": "pdf_text",
                "snippet": snippet,
                "page": item.get("page"),
            })

        # Dédoublonnage
        unique = []
        seen = set()

        for context in contexts:
            key = (
                context.get("classification"),
                context.get("page"),
                context.get("snippet"),
            )

            if key in seen:
                continue

            seen.add(key)
            unique.append(context)

        return unique, "matched"

    finally:
        if temp_path:
            try:
                os.unlink(temp_path)
            except OSError:
                pass


def collect_openalex_location_urls(
    work: Dict[str, Any],
) -> Tuple[List[str], List[str]]:
    pdf_candidates = []
    landing_candidates = []

    locations = list(work.get("locations") or [])

    best = work.get("best_oa_location") or {}
    if best:
        locations.insert(0, best)

    def location_rank(location: Dict[str, Any]) -> Tuple[int, int]:
        source = location.get("source") or {}
        source_type = str(source.get("type") or "").lower()
        version = str(location.get("version") or "").lower()

        host_rank = 0 if source_type == "repository" else 1

        version_rank = {
            "submittedversion": 0,
            "acceptedversion": 1,
            "publishedversion": 2,
        }.get(version, 3)

        return host_rank, version_rank

    locations.sort(key=location_rank)

    for location in locations:
        if not isinstance(location, dict):
            continue

        pdf_url = location.get("pdf_url")
        landing_url = location.get("landing_page_url")

        if pdf_url:
            pdf_candidates.append(pdf_url)

        if landing_url:
            landing_candidates.append(landing_url)

    def dedupe(values: List[str]) -> List[str]:
        result = []
        seen = set()

        for value in values:
            if not value or value in seen:
                continue

            seen.add(value)
            result.append(value)

        return result

    return dedupe(pdf_candidates), dedupe(landing_candidates)


def download_binary(
    url: str,
    *,
    params: Optional[Dict[str, Any]] = None,
) -> Optional[bytes]:
    """
    Téléchargement binaire robuste.

    - aucun retry automatique ;
    - timeout connexion/lecture court ;
    - aucune attente Retry-After ;
    - limite à MAX_PDF_BYTES ;
    - deadline globale approximative CONTENT_TOTAL_SECONDS.
    """
    started = time.monotonic()

    try:
        response = CONTENT_SESSION.get(
            url,
            params=params,
            headers={
                "User-Agent": USER_AGENT,
                "Accept": "application/pdf,*/*;q=0.8",
            },
            timeout=CONTENT_HTTP_TIMEOUT,
            allow_redirects=True,
            stream=True,
        )
    except requests.RequestException:
        return None

    try:
        if response.status_code in (
            401, 403, 404, 410, 429, 500, 502, 503, 504
        ):
            return None

        try:
            response.raise_for_status()
        except requests.RequestException:
            return None

        content_length = response.headers.get(
            "content-length"
        )

        if content_length:
            try:
                if int(content_length) > MAX_PDF_BYTES:
                    return None
            except (TypeError, ValueError):
                pass

        chunks: List[bytes] = []
        total = 0
        header_checked = False

        try:
            for chunk in response.iter_content(
                chunk_size=256 * 1024
            ):
                if not chunk:
                    continue

                if (
                    time.monotonic() - started
                    > CONTENT_TOTAL_SECONDS
                ):
                    return None

                chunks.append(chunk)
                total += len(chunk)

                if total > MAX_PDF_BYTES:
                    return None

                # Vérifie rapidement qu'on reçoit bien un PDF.
                if not header_checked and total >= 16:
                    head = b"".join(chunks)[:16].lstrip().lower()
                    header_checked = True

                    if not head.startswith(b"%pdf"):
                        return None

        except requests.RequestException:
            return None

        content = b"".join(chunks)

        if not content:
            return None

        head = content[:16].lstrip().lower()

        if not head.startswith(b"%pdf"):
            return None

        return content

    finally:
        response.close()


def verify_via_location_pdfs(
    work: Dict[str, Any],
    dataset_doi: str,
    max_urls: Optional[int] = None,
) -> Tuple[List[Dict[str, Any]], int, Dict[str, int]]:
    """
    Vérifie les PDF OA externes.

    Chaque extraction PDF possède son propre timeout dur.
    """
    if max_urls is None:
        max_urls = MAX_LOCATION_PDFS

    pdf_urls, _ = collect_openalex_location_urls(work)

    attempts = 0

    pdf_stats = {
        "timeouts": 0,
        "parse_errors": 0,
        "no_match": 0,
    }

    for url in pdf_urls[:max_urls]:
        attempts += 1

        pdf_bytes = download_binary(url)

        if not pdf_bytes:
            continue

        contexts, status = extract_pdf_contexts(
            pdf_bytes,
            dataset_doi,
        )

        if status == "timeout":
            pdf_stats["timeouts"] += 1
            continue

        if status == "parse_error":
            pdf_stats["parse_errors"] += 1
            continue

        if status == "no_match":
            pdf_stats["no_match"] += 1
            continue

        if contexts:
            for context in contexts:
                context["verification_source"] = "oa_location_pdf"
                context["verification_url"] = url

            return contexts, attempts, pdf_stats

    return [], attempts, pdf_stats


def download_openalex_pdf(
    work: Dict[str, Any],
) -> Optional[bytes]:
    require_openalex_key()

    work_id = (
        work.get("id")
        or ""
    ).rsplit("/", 1)[-1]

    if not work_id:
        return None

    has_content = work.get("has_content") or {}
    content_urls = work.get("content_urls") or {}

    pdf_url = content_urls.get("pdf")

    if not pdf_url:
        if not has_content.get("pdf"):
            return None

        pdf_url = (
            f"{OPENALEX_CONTENT}/works/"
            f"{work_id}.pdf"
        )

    return download_binary(
        pdf_url,
        params={
            "api_key": OPENALEX_API_KEY,
        },
    )


def html_visible_text_and_links(html_text: str) -> str:
    decoded = html.unescape(html_text or "")

    attributes = re.findall(
        r"(?:href|src|data-url|data-href|content)\\s*=\\s*[\\\"']([^\\\"']+)[\\\"']",
        decoded,
        flags=re.IGNORECASE,
    )

    visible = re.sub(
        r"<script\\b[^>]*>.*?</script>",
        " ",
        decoded,
        flags=re.IGNORECASE | re.DOTALL,
    )

    visible = re.sub(
        r"<style\\b[^>]*>.*?</style>",
        " ",
        visible,
        flags=re.IGNORECASE | re.DOTALL,
    )

    visible = re.sub(
        r"<[^>]+>",
        " ",
        visible,
    )

    return compact_whitespace(
        visible + " " + " ".join(attributes)
    )


def verify_via_landing_pages(
    work: Dict[str, Any],
    dataset_doi: str,
    max_urls: int = 4,
) -> Tuple[List[Dict[str, Any]], int]:
    _, landing_urls = collect_openalex_location_urls(work)
    attempts = 0

    for url in landing_urls[:max_urls]:
        attempts += 1

        try:
            response = CONTENT_SESSION.get(
                url,
                headers={
                    "User-Agent": USER_AGENT,
                    "Accept": "text/html,*/*;q=0.8",
                },
                timeout=CONTENT_HTTP_TIMEOUT,
                allow_redirects=True,
            )
        except requests.RequestException:
            continue

        if response.status_code != 200:
            continue

        content_type = (
            response.headers.get("content-type")
            or ""
        ).lower()

        if "html" not in content_type:
            continue

        searchable = html_visible_text_and_links(
            response.text
        )

        contexts = find_doi_contexts_in_plain_text(
            searchable,
            dataset_doi,
            source_kind="landing_page",
        )

        if contexts:
            for context in contexts:
                context["verification_source"] = "oa_landing_page"
                context["verification_url"] = response.url

            return contexts, attempts

    return [], attempts


def verify_openalex_work_content(
    work: Dict[str, Any],
    dataset_doi: str,
) -> Tuple[List[Dict[str, Any]], Dict[str, Any]]:
    """
    Chaîne de preuve V8 :

      1) GROBID XML
      2) PDF OA externe depuis les locations OpenAlex
      3) PDF archivé par OpenAlex
      4) landing pages OA

    Les PDF sont analysés dans un sous-processus PyMuPDF avec timeout.
    """
    diagnostics = {
        "method": None,

        "grobid_available": False,
        "grobid_match": False,

        "location_pdf_attempts": 0,
        "location_pdf_match": False,
        "location_pdf_timeouts": 0,
        "location_pdf_parse_errors": 0,

        "openalex_pdf_available": False,
        "openalex_pdf_match": False,
        "openalex_pdf_timeout": False,
        "openalex_pdf_parse_error": False,

        "landing_page_attempts": 0,
        "landing_page_match": False,
    }

    # ------------------------------------------------------------------
    # 1. GROBID
    # ------------------------------------------------------------------
    xml_text = download_grobid_xml(work)

    if xml_text is not None:
        diagnostics["grobid_available"] = True

        contexts = find_doi_contexts_in_tei(
            xml_text,
            dataset_doi,
        )

        if contexts:
            diagnostics["grobid_match"] = True
            diagnostics["method"] = "grobid_xml"

            for context in contexts:
                context["verification_source"] = "grobid_xml"

            return contexts, diagnostics

    # ------------------------------------------------------------------
    # 2. PDF OA externes
    # ------------------------------------------------------------------
    (
        contexts,
        attempts,
        pdf_stats,
    ) = verify_via_location_pdfs(
        work,
        dataset_doi,
    )

    diagnostics["location_pdf_attempts"] = attempts
    diagnostics["location_pdf_timeouts"] = pdf_stats["timeouts"]
    diagnostics["location_pdf_parse_errors"] = pdf_stats["parse_errors"]

    if contexts:
        diagnostics["location_pdf_match"] = True
        diagnostics["method"] = "oa_location_pdf"

        return contexts, diagnostics

    # ------------------------------------------------------------------
    # 3. PDF archive OpenAlex -> only if enough credit
    # ------------------------------------------------------------------
    # pdf_bytes = download_openalex_pdf(work)

    # if pdf_bytes is not None:
    #     diagnostics["openalex_pdf_available"] = True

    #     contexts, status = extract_pdf_contexts(
    #         pdf_bytes,
    #         dataset_doi,
    #     )

    #     if status == "timeout":
    #         diagnostics["openalex_pdf_timeout"] = True

    #     elif status == "parse_error":
    #         diagnostics["openalex_pdf_parse_error"] = True

    #     elif contexts:
    #         diagnostics["openalex_pdf_match"] = True
    #         diagnostics["method"] = "openalex_archived_pdf"

    #         for context in contexts:
    #             context["verification_source"] = "openalex_archived_pdf"

    #         return contexts, diagnostics

    # ------------------------------------------------------------------
    # 4. Landing pages
    # ------------------------------------------------------------------
    contexts, attempts = verify_via_landing_pages(
        work,
        dataset_doi,
    )

    diagnostics["landing_page_attempts"] = attempts

    if contexts:
        diagnostics["landing_page_match"] = True
        diagnostics["method"] = "oa_landing_page"

        return contexts, diagnostics

    return [], diagnostics


def best_context_classification(
    contexts: List[Dict[str, Any]],
) -> str:
    priority = {
        "supplementary_material": 0,
        "data_availability": 1,
        "data_repository": 2,
        "data_used": 3,
        "data_generated": 4,
        "methods": 5,
        "citation_reference": 6,
        "other": 7,
    }

    if not contexts:
        return "mentions_dataset_doi"

    return min(
        contexts,
        key=lambda c: priority.get(
            c.get("classification"),
            99,
        ),
    ).get(
        "classification",
        "mentions_dataset_doi",
    )



def verify_openalex_candidates(
    dataset_doi: str,
    candidates: List[Dict[str, Any]],
    collector: ResultCollector,
) -> Tuple[Dict[str, int], List[Dict[str, Any]]]:
    stats = {
        "candidates": len(candidates),
        "preprint_candidates": 0,
        "published_candidates": 0,

        "verified_total": 0,
        "verified_by_grobid": 0,
        "verified_by_location_pdf": 0,
        "verified_by_openalex_pdf": 0,
        "verified_by_landing_page": 0,

        "grobid_available": 0,
        "grobid_no_match": 0,

        "location_pdf_attempts": 0,
        "location_pdf_timeouts": 0,
        "location_pdf_parse_errors": 0,

        "openalex_pdf_available": 0,
        "openalex_pdf_timeouts": 0,
        "openalex_pdf_parse_errors": 0,

        "landing_page_attempts": 0,

        "unverified_after_all_methods": 0,

        "preprint_exact_doi_verified": 0,
        "preprint_resolved_to_published": 0,
        "preprint_resolution_failed": 0,
    }

    unverified: List[Dict[str, Any]] = []

    for work in candidates:
        metadata = openalex_publication(work)
        is_preprint = looks_like_preprint(metadata)

        if is_preprint:
            stats["preprint_candidates"] += 1
        else:
            stats["published_candidates"] += 1

        contexts, diagnostics = verify_openalex_work_content(
            work,
            dataset_doi,
        )

        if diagnostics["grobid_available"]:
            stats["grobid_available"] += 1

            if not diagnostics["grobid_match"]:
                stats["grobid_no_match"] += 1

        stats["location_pdf_attempts"] += (
            diagnostics["location_pdf_attempts"]
        )

        stats["location_pdf_timeouts"] += (
            diagnostics["location_pdf_timeouts"]
        )

        stats["location_pdf_parse_errors"] += (
            diagnostics["location_pdf_parse_errors"]
        )

        if diagnostics["openalex_pdf_available"]:
            stats["openalex_pdf_available"] += 1

        if diagnostics["openalex_pdf_timeout"]:
            stats["openalex_pdf_timeouts"] += 1

        if diagnostics["openalex_pdf_parse_error"]:
            stats["openalex_pdf_parse_errors"] += 1

        stats["landing_page_attempts"] += (
            diagnostics["landing_page_attempts"]
        )

        if not contexts:
            stats["unverified_after_all_methods"] += 1

            if not is_preprint:
                unverified.append({
                    "doi": metadata.get("doi"),
                    "title": metadata.get("title"),
                    "year": metadata.get("year"),
                    "type": metadata.get("type"),
                    "journal": metadata.get("journal"),
                    "openalex_id": metadata.get("openalex_id"),
                    "reason": (
                        "Candidate OpenAlex non confirmé après "
                        "GROBID + PDF OA + PDF OpenAlex + landing page"
                    ),
                })

            continue

        stats["verified_total"] += 1

        method = diagnostics.get("method")

        if method == "grobid_xml":
            stats["verified_by_grobid"] += 1
        elif method == "oa_location_pdf":
            stats["verified_by_location_pdf"] += 1
        elif method == "openalex_archived_pdf":
            stats["verified_by_openalex_pdf"] += 1
        elif method == "oa_landing_page":
            stats["verified_by_landing_page"] += 1

        classification = best_context_classification(
            contexts
        )

        verification_detail = {
            "grobid_xml":
                "DOI littéralement présent dans le TEI XML",
            "oa_location_pdf":
                "DOI littéralement présent dans le PDF OA d'une location OpenAlex",
            "openalex_archived_pdf":
                "DOI littéralement présent dans le PDF archivé par OpenAlex",
            "oa_landing_page":
                "DOI littéralement présent dans une landing page OA",
        }.get(
            method,
            "DOI littéralement vérifié",
        )

        if not is_preprint:
            collector.add(
                metadata.get("doi"),
                evidence(
                    source="OpenAlex",
                    method=(
                        "hybrid discovery + "
                        f"{method or 'content'} exact verification"
                    ),
                    relation=classification,
                    direction="publication -> dataset DOI",
                    confidence="verified_fulltext",
                    detail=verification_detail,
                ),
                metadata=metadata,
                source_id=metadata.get("openalex_id"),
                contexts=contexts,
            )
            continue

        stats["preprint_exact_doi_verified"] += 1

        published = resolve_published_version(
            metadata
        )

        if not published:
            stats["preprint_resolution_failed"] += 1
            continue

        published_metadata = published["metadata"]

        if looks_like_preprint(published_metadata):
            stats["preprint_resolution_failed"] += 1
            continue

        stats["preprint_resolved_to_published"] += 1

        resolution_detail = (
            verification_detail
            + " dans une version auteur/preprint ; "
            + "version publiée résolue par "
            + published["resolution_method"]
        )

        if published.get("resolution_score") is not None:
            resolution_detail += (
                f" (score={published['resolution_score']})"
            )

        collector.add(
            published["doi"],
            evidence(
                source="OpenAlex",
                method=(
                    "verified author-version bridge "
                    "to published work"
                ),
                relation=classification,
                direction=(
                    "published article <- author version "
                    "containing dataset DOI"
                ),
                confidence="verified_via_manuscript",
                detail=resolution_detail,
            ),
            metadata=published_metadata,
            contexts=contexts,
        )

    return stats, unverified



# ============================================================================
# NORMALISATION DES RÉSULTATS / PRIORITÉ DES PREUVES
# ============================================================================

EVIDENCE_CONFIDENCE_PRIORITY = {
    "explicit": 0,
    "verified_fulltext": 1,
    "verified_via_manuscript": 2,
    "citation_graph": 3,
}

RELATION_PRIORITY = {
    "supplementary_material": 0,
    "data_availability": 1,
    "data_repository": 2,
    "data_used": 3,
    "data_generated": 4,
    "methods": 5,
    "citation_reference": 6,
    "cites": 7,
    "other": 8,
}


def evidence_sort_key(ev: Dict[str, Any]) -> Tuple[int, int, str]:
    return (
        EVIDENCE_CONFIDENCE_PRIORITY.get(
            ev.get("confidence"),
            99,
        ),
        RELATION_PRIORITY.get(
            ev.get("relation"),
            99,
        ),
        str(ev.get("source") or ""),
    )


def sorted_evidence(
    publication: Dict[str, Any],
) -> List[Dict[str, Any]]:
    return sorted(
        publication.get("evidence") or [],
        key=evidence_sort_key,
    )


def primary_evidence(
    publication: Dict[str, Any],
) -> Optional[Dict[str, Any]]:
    evidences = sorted_evidence(publication)
    return evidences[0] if evidences else None


def primary_relation(
    publication: Dict[str, Any],
) -> str:
    """
    La relation sémantique est choisie parmi TOUTES les preuves,
    indépendamment de la source, avec priorité aux relations les plus
    informatives (supplementary_material, data_availability, etc.).
    """
    relations = [
        ev.get("relation")
        for ev in publication.get("evidence") or []
        if ev.get("relation")
    ]

    if not relations:
        return "related"

    return min(
        relations,
        key=lambda relation: RELATION_PRIORITY.get(
            relation,
            99,
        ),
    )


def proof_label_from_evidence(
    ev: Optional[Dict[str, Any]],
) -> str:
    if not ev:
        return "Relation détectée"

    confidence = ev.get("confidence")

    if confidence == "explicit":
        return "Relation structurée explicite"

    if confidence == "verified_fulltext":
        return "DOI vérifié dans la publication"

    if confidence == "verified_via_manuscript":
        return "DOI vérifié via une version auteur puis relié à l’article publié"

    if confidence == "citation_graph":
        return "Relation issue du graphe de citations"

    return "Relation détectée"


def verification_source_from_publication(
    publication: Dict[str, Any],
) -> Optional[str]:
    """
    Retourne une provenance fonctionnelle courte.
    """
    ev = primary_evidence(publication)

    if not ev:
        return None

    source = ev.get("source")
    method = str(ev.get("method") or "")

    if source == "DataCite":
        return "DataCite"

    if source == "Crossref":
        return "Crossref"

    if source == "OpenAlex":
        if "openalex_archived_pdf" in method:
            return "OpenAlex/PDF archivé"
        if "oa_location_pdf" in method:
            return "OpenAlex/PDF OA"
        if "grobid" in method.lower():
            return "OpenAlex/GROBID"
        if "author-version bridge" in method:
            return "OpenAlex/version auteur"
        if "citation graph" in method:
            return "OpenAlex/graphe de citations"
        return "OpenAlex"

    return source


def best_context(
    publication: Dict[str, Any],
    relation: Optional[str] = None,
) -> Optional[Dict[str, Any]]:
    contexts = publication.get("contexts") or []

    if not contexts:
        return None

    relation = relation or primary_relation(publication)

    for context in contexts:
        if context.get("classification") == relation:
            return context

    return contexts[0]


def normalized_publication(
    publication: Dict[str, Any],
    include_debug: bool = False,
) -> Dict[str, Any]:
    relation = primary_relation(publication)
    ev = primary_evidence(publication)
    context = best_context(publication, relation)

    result: Dict[str, Any] = {
        "doi": publication.get("doi"),
        "title": publication.get("title"),
        "publicationYear": publication.get("year"),
        "resourceType": publication.get("type"),
        "journal": publication.get("journal"),
        "authors": publication.get("authors") or [],
        "relationship": {
            "type": relation,
            "proof": proof_label_from_evidence(ev),
            "source": verification_source_from_publication(
                publication
            ),
        },
    }

    if context:
        result["relationship"]["context"] = {
            "classification": context.get("classification"),
            "page": context.get("page"),
            "section": context.get("section"),
            "snippet": context.get("snippet"),
        }

    if include_debug:
        result["debug"] = {
            "metadataSource": publication.get("metadata_source"),
            "authorsFromRawByline": bool(
                publication.get("authors_are_raw_byline")
            ),
            "publisher": publication.get("publisher"),
            "url": publication.get("url"),
            "evidence": sorted_evidence(publication),
            "contexts": publication.get("contexts") or [],
        }

    return result


def build_output_result(
    dataset_doi: str,
    publications: List[Dict[str, Any]],
    *,
    debug: bool,
    stats: Optional[Dict[str, Any]] = None,
    unverified_candidates: Optional[List[Dict[str, Any]]] = None,
) -> Dict[str, Any]:
    result: Dict[str, Any] = {
        "schemaVersion": "1.0",
        "dataset": {
            "doi": normalize_doi(dataset_doi),
        },
        "publicationCount": len(publications),
        "preprintsIncluded": False,
        "publications": [
            normalized_publication(
                publication,
                include_debug=debug,
            )
            for publication in publications
        ],
    }

    if debug:
        result["debug"] = {
            "stats": stats or {},
            "rejectedOpenAlexCandidates":
                unverified_candidates or [],
        }

    return result



# ============================================================================
# AFFICHAGE
# ============================================================================

def confidence_label(
    evidence_list: Iterable[
        Dict[str, Any]
    ],
) -> str:
    levels = {
        e.get("confidence")
        for e in evidence_list
    }

    if "explicit" in levels:
        return "RELATION EXPLICITE"

    # Priorité à la preuve directe dans la publication finale.
    if "verified_fulltext" in levels:
        return "DOI VÉRIFIÉ DANS LA PUBLICATION"

    if "verified_via_manuscript" in levels:
        return (
            "DOI VÉRIFIÉ VIA VERSION AUTEUR "
            "→ ARTICLE PUBLIÉ"
        )

    if "citation_graph" in levels:
        return "GRAPHE DE CITATION"

    return "AUTRE"


def print_stats(
    stats: Dict[str, Any],
) -> None:
    print()
    print("SOURCES INTERROGÉES")
    print("-------------------")

    for source, values in stats.items():
        print(f"{source}:")

        if isinstance(values, dict):
            for key, value in values.items():
                if key == "query":
                    print(
                        f"   {key}: {value}"
                    )
                else:
                    print(
                        f"   {key}={value}"
                    )
        else:
            print(f"   {values}")


def print_publications(
    publications: List[Dict[str, Any]],
    *,
    debug: bool = False,
) -> None:
    print()
    print(
        "PUBLICATIONS ASSOCIÉES : "
        f"{len(publications)}"
    )
    print()

    if not publications:
        print(
            "Aucune publication confirmée."
        )
        return

    for index, pub in enumerate(
        publications,
        1,
    ):
        print("-" * 92)

        print(
            f"{index}. "
            f"{pub.get('title') or '[Titre inconnu]'}"
        )

        print(
            f"   DOI       : "
            f"{pub.get('doi') or '-'}"
        )

        print(
            f"   Année     : "
            f"{pub.get('year') or '-'}"
        )

        if pub.get("journal"):
            print(
                f"   Revue     : "
                f"{pub['journal']}"
            )

        authors = pub.get("authors") or []

        if authors:
            print(
                "   Auteurs   : "
                + ", ".join(authors)
            )

        relation = primary_relation(pub)
        ev = primary_evidence(pub)

        print(
            f"   Relation  : {relation}"
        )

        print(
            f"   Preuve    : "
            f"{proof_label_from_evidence(ev)}"
        )

        provenance = (
            verification_source_from_publication(
                pub
            )
        )

        if provenance:
            print(
                f"   Source    : {provenance}"
            )

        context = best_context(
            pub,
            relation,
        )

        if context:
            page = context.get("page")
            page_text = (
                f" (page {page})"
                if page
                else ""
            )

            snippet = (
                context.get("snippet")
                or ""
            )

            # Sortie normale volontairement concise.
            if len(snippet) > 420:
                snippet = snippet[:417] + "..."

            print(
                f"   Contexte  :{page_text} "
                f"{snippet}"
            )

        if debug:
            print(
                f"   Type      : "
                f"{pub.get('type') or '-'}"
            )

            print(
                f"   Niveau    : "
                f"{confidence_label(pub.get('evidence') or [])}"
            )

            print(
                "   Toutes les preuves :"
            )

            for item in sorted_evidence(pub):
                detail = (
                    f" — {item['detail']}"
                    if item.get("detail")
                    else ""
                )

                print(
                    f"      • {item['source']} / "
                    f"{item['method']} : "
                    f"{item['relation']} "
                    f"[{item['confidence']}]"
                    f"{detail}"
                )

            contexts = pub.get(
                "contexts"
            ) or []

            if contexts:
                print(
                    "   Tous les contextes :"
                )

                for context_item in contexts:
                    page = context_item.get(
                        "page"
                    )

                    page_text = (
                        f" page={page}"
                        if page
                        else ""
                    )

                    print(
                        "      • "
                        f"{context_item.get('classification')}"
                        f"{page_text}"
                        f" | section="
                        f"{context_item.get('section') or '-'}"
                    )

                    print(
                        "        "
                        f"{context_item.get('snippet') or ''}"
                    )

    print("-" * 92)


def print_unverified(
    candidates: List[Dict[str, Any]],
) -> None:
    if not candidates:
        return

    print()
    print(
        "CANDIDATS OPENALEX NON CONFIRMÉS : "
        f"{len(candidates)}"
    )

    print(
        "Aucune occurrence exacte du DOI n'a été confirmée "
        "après les vérifications disponibles. "
        "Ils ne sont PAS comptés comme publications associées."
    )
    print()

    for index, candidate in enumerate(
        candidates,
        1,
    ):
        print(
            f"{index}. "
            f"{candidate.get('title') or '[Titre inconnu]'}"
        )

        print(
            f"   DOI    : "
            f"{candidate.get('doi') or '-'}"
        )

        if candidate.get("reason"):
            print(
                f"   Motif  : "
                f"{candidate['reason']}"
            )


# ============================================================================
# MAIN
# ============================================================================

def main() -> None:
    parser = argparse.ArgumentParser(
        description=(
            "Identifie les publications (hors preprints) "
            "liées à un dataset DOI via DataCite, "
            "Crossref et OpenAlex, avec vérification "
            "exacte du DOI dans le texte intégral."
        )
    )

    parser.add_argument(
        "doi",
        help="DOI du jeu de données",
    )

    parser.add_argument(
        "--json",
        action="store_true",
        help=(
            "Retour JSON normalisé. Les diagnostics techniques "
            "ne sont inclus qu'avec --debug."
        ),
    )

    parser.add_argument(
        "--debug",
        action="store_true",
        help=(
            "Affiche les statistiques techniques, toutes les preuves "
            "et les candidats OpenAlex rejetés."
        ),
    )

    parser.add_argument(
        "--max-openalex-candidates",
        type=int,
        default=3,
        help=(
            "Nombre maximal de candidats OpenAlex "
            "à vérifier dans GROBID (défaut : 25)"
        ),
    )

    parser.add_argument(
        "--pdf-timeout",
        type=int,
        default=12,
        help=(
            "Timeout maximal en secondes pour l'extraction "
            "d'un PDF individuel (défaut : 12)"
        ),
    )

    parser.add_argument(
        "--openalex-broad-fallback",
        action="store_true",
        help=(
            "Option conservée pour compatibilité. "
            "En V9, OQL et search= sont combinés par défaut."
        ),
    )

    parser.add_argument(
        "--skip-datacite",
        action="store_true",
    )

    parser.add_argument(
        "--skip-crossref",
        action="store_true",
    )

    parser.add_argument(
        "--skip-openalex",
        action="store_true",
    )

    args = parser.parse_args()

    dataset_doi = normalize_doi(
        args.doi
    )

    if not dataset_doi.startswith("10."):
        print(
            f"DOI invalide ou inattendu : "
            f"{dataset_doi}",
            file=sys.stderr,
        )
        sys.exit(2)

    if (
        args.max_openalex_candidates
        < 1
    ):
        parser.error(
            "--max-openalex-candidates "
            "doit être >= 1"
        )

    if args.pdf_timeout < 2:
        parser.error(
            "--pdf-timeout doit être >= 2"
        )

    global PDF_EXTRACTION_TIMEOUT
    PDF_EXTRACTION_TIMEOUT = args.pdf_timeout

    if (
        not args.skip_openalex
        and not OPENALEX_API_KEY
    ):
        print(
            "ATTENTION : OPENALEX_API_KEY "
            "non définie ; OpenAlex sera ignoré.",
            file=sys.stderr,
        )
        args.skip_openalex = True

    if (
        not args.skip_crossref
        and not CROSSREF_MAILTO
    ):
        print(
            "ATTENTION : CROSSREF_MAILTO "
            "non définie. Crossref fonctionnera "
            "mais mailto est recommandé.",
            file=sys.stderr,
        )

    collector = ResultCollector(
        dataset_doi
    )

    stats: Dict[str, Any] = {}
    unverified_candidates: List[
        Dict[str, Any]
    ] = []

    try:
        # --------------------------------------------------------------
        # DataCite
        # --------------------------------------------------------------
        if not args.skip_datacite:
            stats["DataCite"] = (
                search_datacite(
                    dataset_doi,
                    collector,
                )
            )

        # --------------------------------------------------------------
        # Crossref
        # --------------------------------------------------------------
        if not args.skip_crossref:
            stats["Crossref"] = {
                "all_relations":
                    search_crossref_relations(
                        dataset_doi,
                        collector,
                    ),
                "data_citations":
                    search_crossref_datacitations(
                        dataset_doi,
                        collector,
                    ),
            }

        # --------------------------------------------------------------
        # OpenAlex
        # --------------------------------------------------------------
        if not args.skip_openalex:
            openalex_stats: Dict[
                str,
                Any,
            ] = {}

            openalex_stats[
                "citation_graph"
            ] = search_openalex_citations(
                dataset_doi,
                collector,
            )

            oql_candidates, oql_stats = (
                search_openalex_oql_candidates(
                    dataset_doi,
                    args.max_openalex_candidates,
                )
            )

            openalex_stats["oql"] = oql_stats

            # V6 : recherche large TOUJOURS utilisée comme source
            # complémentaire de rappel. Les faux positifs ne posent pas
            # de problème car la vérification GROBID exacte reste obligatoire.
            broad_candidates = (
                search_openalex_broad_candidates(
                    dataset_doi,
                    args.max_openalex_candidates,
                )
            )

            candidates, discovery_stats = (
                merge_openalex_candidates(
                    oql_candidates,
                    broad_candidates,
                    args.max_openalex_candidates,
                )
            )

            openalex_stats[
                "hybrid_discovery"
            ] = discovery_stats

            verification_stats, unverified = (
                verify_openalex_candidates(
                    dataset_doi,
                    candidates,
                    collector,
                )
            )

            openalex_stats[
                "fulltext_verification"
            ] = verification_stats

            unverified_candidates.extend(
                unverified
            )

            stats["OpenAlex"] = (
                openalex_stats
            )

    except RuntimeError as exc:
        print(
            f"Erreur de configuration : "
            f"{exc}",
            file=sys.stderr,
        )
        sys.exit(1)

    except requests.HTTPError as exc:
        print(
            f"Erreur HTTP : {exc}",
            file=sys.stderr,
        )

        if exc.response is not None:
            print(
                f"URL : {exc.response.url}",
                file=sys.stderr,
            )
            print(
                f"Code HTTP : "
                f"{exc.response.status_code}",
                file=sys.stderr,
            )
            print(
                exc.response.text[:1500],
                file=sys.stderr,
            )

        sys.exit(1)

    except requests.RequestException as exc:
        print(
            f"Erreur réseau : {exc}",
            file=sys.stderr,
        )
        sys.exit(1)

    if args.debug:
        stats["NetworkPolicy"] = {
            "api_timeout": API_HTTP_TIMEOUT,
            "content_timeout": CONTENT_HTTP_TIMEOUT,
            "content_total_seconds": CONTENT_TOTAL_SECONDS,
            "max_pdf_bytes": MAX_PDF_BYTES,
            "retry_after_automatic_sleep": False,
            "content_retries": 0,
        }

    publications = collector.as_list()

    result = build_output_result(
        dataset_doi,
        publications,
        debug=args.debug,
        stats=stats,
        unverified_candidates=
            unverified_candidates,
    )

    if args.json:
        print(
            json.dumps(
                result,
                ensure_ascii=False,
                indent=2,
            )
        )
        return

    print()
    print("=" * 92)
    print(
        f"DATASET : {dataset_doi}"
    )
    print(
        "MODE    : publications uniquement "
        "(preprints jamais affichés ; utilisés comme pont si nécessaire)"
    )
    print("=" * 92)

    if args.debug:
        print_stats(stats)

    print_publications(
        publications,
        debug=args.debug,
    )

    if args.debug:
        print_unverified(
            unverified_candidates
        )


if __name__ == "__main__":
    main()
