![Alt text](/front/src/assets/logo.png?raw=true)


Table Of Content:
=================
* [Presentation](#presentation)
* [Features](#features)
* [Usage](#usage)
* [Backend API reference](#backend-api-reference)
* [Docker installation](#docker-installation)
* [Backend console commands](#backend-console-commands)
* [Security](#security)
* [Organisation (code and database)](#organisation-code-and-database)
* [Starting in production](#starting-in-production)
* [Customizaton](#customizaton)

# Presentation
ORDaR is a data warehouse developed by and for OTELo, however it is fully customizable and can be deployed in your organization.

ORDaR can be customized for your organization. For a container-based deployment, see [Docker Installation](#docker-installation).
You can easily deploy an instance of this warehouse at home.

ORDaR offers a secure and sustainable environment (subject to your host’s service contract and the backup procedures implemented) for storing datasets and allows you to assign a DOI (Digital Object Identifier) for your publications or datapapers (subject to owning an account with Datacite, for France see [INIST](• inist.fr)).

		This warehouse aims to promote open access: value and share knowledge.

# Features

- Four user profiles :
	* Admin : can manage all users, including other admins. Can approve users, change roles, and delete accounts.
	* Scientific Officer : can manage users that are assigned to them (based on the fields of research). Can approve users, change roles, and delete accounts for their assigned users.
	* Reviewer : can review datasets but has no user management privileges.
	* User : regular users with no administrative privileges.

- Possibility to link your account with its Orcid id

- Dataset repositories according to different levels of access rights:

	* Open: full access (opendata)
	* Closed: Restricted to metadata access only
	* Embargo: restricted access to metadata only until the release date set by the producer of the dataset
	 
	 
- Assigning a Creative Common v4 license on published datasets.

- Assignment of a DOI (Digital Object Identifier) for your published datasets.

- Reporting datasets via social networks: mail and Linkedin

- Possibilitye of updating of your dataset (with version tracking)

- Accessibility of metadata in international standards, downloadable in 4 formats:

	- Datacite XML
	- BibteX
	- JSON
	- DublinCore
	 
- Previewing datasets (for PDF, PNG, TXT, JPEG, XLS formats)

- Cartographic visualization (in the case of geospatialized data)

- Tracking the number of views and dataset file downloads.

- Subscriptions workflow.

- Request access and ownership of dataset workflow.

- Multiple type of research for datasets: 
	- Semantic + terms search
	- Search by scientific field
	- Map search
- Search for author

- History management for quick search restart


# Usage

- Create and Manage Users

	- the application offers a registration procedure: "sign up"

	- This allows for registration with validation of the request by email token; an email for creation notification is sent to the application administrators.

	- Once your account is created, it must be activated by an administrator who has been previously notified. The administrators also need to assign a role. 
	- Once activated, you can log in and complete your profile (institution and orcid id are mandatory to have a profile considered "completed").
	- Once your profile is completed, you can upload datasets to the platform.

Note: you can change your profile via: "Profile" and why not link your orcid account if this was not done during your registration.

- Search a dataset:

	- The user can perform a keyword and semantic search or a geographical search, he can use logical operators such as AND and OR.

	- At the end of this search, the user can sort the data using facets:

		* Geographical Area
		* Sample kind
		* Authors
		* Affiliations
		* Keywords
		* Scientific fields
		* File types
		* Access right
		* Creation date
		* Sample Date

	- When selecting multiple facets, the search operator is AND.

- Dataset Status:

	- A dataset is a collection of metadata and data files. The metadata contains required and optional fields. A dataset has defined access right: it can be:

		* Open(free of consultation).
		* Closed(Only metadata is accessible).
		* Embargoed (only metadata is accessible, the files will be published and available on a date provided by the publisher).

	- The `ReleaseEmbargoedDatasetsCommand.php` command runs daily at 01:00 UTC and changes datasets to Open when their embargo date is today or has passed.
	- The `UpdateEntityRorIdsCommand.php` command runs on January 1 and June 1 at 00:05 UTC to query https://api.ror.org/v2/organizations and refresh the `entity.ror_id` values.

- Adding a new dataset:

	- Go to the tab: "add dataset"

	- The user fills out the form, he fills in the mandatory fields (marked with a red star), and verification is done on the client side and the server side.

	- A DOI number will be assigned to the dataset.

	- The information is then processed and inserted into a database.

	- The user will receive an email confirmation of their deposit with the DOI that has been assigned to the dataset.
The reviewers will also receive an email notification if they share the same scientific domain.
Users can also receive email notifications if they are subscribed to the scientific domain or one of the authors.

- Create a Draft:

	- The user can create a draft file if he does not wish to go to the end of his deposit. Once created, the file appears in the "my dataset" section inthe user profile; he can edit it and then publish or delete it at any time.
	- A draft is automatically created when the user starts to fill in the field of the form. The user can then choose to stop the editing and save the draft or submit the draft as a new dataset.

- Edit an existing dataset:

	- The user goes to the dataset page, clicks on edit, a form appears with the metadata and data file present in the database; the user can modify it. This will create a minor or major version (this will respectively update the database doi and create a new doi).

- Delete dataset:

	- While a draft can be deleted by the author directly, a dataset can be deleted only by an admin (the author of the dataset can ask for deletion on the dataset page). This removes the draft from the database but not the files present in the draft.
	- Deleting a dataset takes the dataset to a different table in the database and keeps the dataset file. The Doi is set to registered (not findable) in Datacite.

NOTES: Registration of DOIs requires an account at https://mds.datacite.org/ (for France, contact http://ww.inist.fr)

# Backend API reference

The API routes below are served by the Symfony backend. Use the frontend/API origin as the base URL (for example, `http://127.0.0.1:57003` in the local Docker setup) and append the route exactly as shown.

## Sending requests

- Send query parameters in the URL for `GET` routes, for example `GET /api/data/searchById?datasetId=42`.
- For JSON requests, send `Content-Type: application/json` and a JSON object in the request body. Do not send a JSON body with a `GET` request.
- Dataset creation and editing routes use `multipart/form-data`: send metadata as form fields, JSON-encode array/object metadata fields, and attach uploaded files as file fields. The backend accepts multiple uploaded files. Fields such as `authors`, `scientificDomains`, `keywords`, `samplePeriods`, `samplingPoints`, and `additionalFields` are decoded from JSON strings when provided.
- ZIP uploads are validated by extension and detected MIME type, but their contents are not inspected for embedded code or malware. Treat downloaded archives as untrusted and scan them separately when needed.
- Login uses HTTP Basic authentication (`Authorization: Basic <base64(email:password)>`) and may include a JSON `token` field. Successful login returns a JWT in the response body and sets the `refresh_token` cookie. Send that cookie to `POST /api/refresh` and `POST /api/logout`; use the returned JWT as `Authorization: Bearer <JWT>` on routes that require authentication.
- Routes marked `ROLE_VERIFIED`, `ROLE_ADMIN`, or `ROLE_REVIEWER` require the corresponding authenticated role. Dataset-specific actions may additionally require ownership or permission under the dataset access rules.
- `POST /api/message`, `POST /api/message/request`, and `POST /api/data/requestOpenAccess` require an ALTCHA solution in the JSON field `altcha`. First get a challenge from `GET /api/captcha/challenge`, then submit the widget's solved payload. The solution is single-use.
- Some routes also accept `OPTIONS` for browser CORS preflight, as indicated in the tables; normal clients send the operation's `GET`, `POST`, or `PATCH` request.

Example login and authenticated JSON request:

```bash
API=http://127.0.0.1:57003
TOKEN=$(printf '%s' 'user@example.org:your-password' | base64 -w 0)
curl -i -X POST "$API/api/login" \
	-H "Authorization: Basic $TOKEN" \
	-H 'Content-Type: application/json' \
	-d '{}'

curl -G "$API/api/data/searchById" \
	-H 'Authorization: Bearer YOUR_JWT' \
	--data-urlencode 'datasetId=42'
```

## Authentication and users

| Method | Route | Request |
| --- | --- | --- |
| `POST` | `/api/login` | Basic Authorization header (`email:password`); optional JSON `token`. |
| `POST` | `/api/refresh` | `refresh_token` cookie; no body. |
| `POST` | `/api/logout` | `refresh_token` cookie; no body. |
| `GET` | `/api/loginCAS` | CAS-provided headers `mail`, `givenname`, and `sn`; redirects to the frontend callback. |
| `POST` | `/api/signup` | JSON: `name`, `firstname`, `email`, `password`, `password_confirm`; optional `role`, `institution`, `research_field`, `orcid_sub`, `orcidFastSignupToken`, `fedeFastSignupToken`. |
| `PATCH` | `/api/user/validate` | JSON: `email`. Admin action. |
| `DELETE` | `/api/user` | JSON: `email`. Admin action. |
| `PATCH` | `/api/user/role` | JSON: `email`, `role`. Admin action. |
| `GET`, `PATCH` | `/api/mail/validate/{token}` | Email-validation token in the path; no body required. |
| `POST`, `OPTIONS` | `/api/orcid/login/{code}` | ORCID authorization `code` in the path. |
| `PATCH` | `/api/orcid/link/{code}` | ORCID authorization `code` in the path; authenticated account linking. |
| `PATCH` | `/api/orcid/unlink` | Authenticated request; no body. |
| `POST` | `/api/orcid/link` | JSON: `token` to finish the ORCID account replacement flow. |
| `POST` | `/api/check-email` | JSON: `email`, and the applicable `orcidFastSignupToken` or `fedeFastSignupToken`. |
| `POST` | `/api/reset-password` | JSON: `email` to request a password-reset message. |
| `PATCH` | `/api/reset-password` | JSON: `token`, `password`, `password_confirm`. |
| `GET` | `/api/validate-token` | Query: `token`, `datasetId`. |
| `PATCH` | `/api/updateUserInfo` | JSON profile fields: `name`, `firstname`, optional `institution`, `research_field`, and `orcid_sub`. Authenticated. |
| `GET` | `/api/userInfo` | Authenticated request; no body. |
| `POST` | `/api/sendValidationMail` | JSON: `email`. |
| `GET` | `/api/admin/users` | Query: `all`, `search`, `page`, `pageSize`, `sortField`, `sortAsc`. Admin/restricted-admin access. |
| `GET` | `/api/user/users` | Query: optional `q`, `limit`; requires `ROLE_VERIFIED`. |
| `POST` | `/api/subscription/subscribe/author` | JSON: `authorId`; the subscriber is the authenticated user. |
| `DELETE` | `/api/subscription/unsubscribe/author` | JSON: `authorId`; the subscriber is the authenticated user. |
| `POST` | `/api/subscription/subscribe/category` | JSON: `domain`; the subscriber is the authenticated user. |
| `DELETE` | `/api/subscription/unsubscribe/category` | JSON: `CategoryId`; the subscriber is the authenticated user. |
| `GET` | `/api/subscription/fetchSubscriptions` | Authenticated user's subscriptions; no query parameters or body. |
| `GET` | `/api/subscription/fetchSubscribers` | Authenticated user's subscribers; no query parameters or body. |
| `GET` | `/api/headerNotifications` | Query: `userId`. |
| `POST` | `/api/message` | JSON: `authorId`, `subject`, `message`, `userEmail` or `userId`, and solved ALTCHA `altcha`. |
| `POST` | `/api/message/request` | JSON: `authorId`, `datasetId`, `message`, `userEmail`, `type` (`access_request` or `authorship_request`), and solved ALTCHA `altcha`. |

## Search and lookup

| Method | Route | Request |
| --- | --- | --- |
| `GET` | `/` | No parameters; serves the application entry point. |
| `GET` | `/api/semantic-search` | Query: `q`, optional `facets[field]`, `firstDate`/`lastDate` (or `startDate`/`endDate`), `firstSampleDate`/`lastSampleDate` (or `startSampleDate`/`endSampleDate`), `page`, `pageSize`, `sortField`, `sortAsc`. |
| `GET` | `/api/category-search/{category}` | Category in path; optional `facets[field]`, date/sample-date ranges, `page`, `pageSize`, `sortField`, `sortAsc`. |
| `GET` | `/api/data/mapSearch` | Query: optional `q`, `geoText`, `minLat`, `maxLat`, `minLng`, `maxLng`, facet/date filters, and paging/sorting fields. |
| `GET` | `/api/autocompletion` | Query: `q`, optional `limit` (suggestions require at least 3 characters). |
| `GET` | `/api/autocompletion/users` | Query: `q`, optional `limit`. |
| `GET` | `/api/autocompletion/annotator-keywords` | Query: `title`, `subtitle`, `description`, optional `limit`. |
| `GET` | `/api/autocompletion/search-keywords` | Query: `keyword`, `datasetID`, optional `limit`. |
| `GET` | `/api/autocompletion/keyword-check` | Query: `keyword`, optional dataset `id`. |
| `GET` | `/api/data/search` | Authenticated user request; no caller-supplied user ID or body. |
| `GET` | `/api/data/searchById` | Query: `datasetId`, optional `metadataLoad`. Authenticated. |
| `GET` | `/api/data/searchDuplicate` | Query: `title` and/or `filename`. Authenticated. |
| `GET` | `/api/data/searchVersioning` | Query: `datasetId`. Authenticated. |
| `GET` | `/api/data/searchSimilarDocuments` | Query: `datasetId`. |
| `GET` | `/api/data/findRelatedToUser` | Authenticated request; optional `page`, `pageSize`, `sortField`, `sortAsc`. |
| `GET` | `/api/authors/searchByName` | Query: required `name`, optional `domain`, `institution`, `sortField`, `sortAsc`, `page`, `pageSize`. |
| `GET` | `/api/authors/getInfoFromId` | Query: `id` (author ID). |
| `GET` | `/api/entity/list` | Optional query: `employer` (`1` employers, `0` non-employers, omitted for all). |
| `GET` | `/api/entity/name` | Query: `id`. |
| `GET` | `/api/entity/categories` | No parameters. |
| `GET` | `/api/category/all` | No parameters. |
| `GET` | `/api/entity/all` | No parameters. |
| `GET` | `/api/entity/allCategories` | No parameters. |
| `GET` | `/api/category/linked` | No parameters. |
| `POST` | `/api/category/add` | JSON: `name`. |
| `POST` | `/api/category/edit` | JSON: `id`, `name`. |

## Datasets

| Method | Route | Request |
| --- | --- | --- |
| `GET` | `/api/data/show/{doi}` | Query: `draft` (required), optional `user`, `token`. DOI in path; encode `/` as `,` in the DOI path value. |
| `POST`, `OPTIONS` | `/api/addDataset` | `multipart/form-data`: metadata fields and one or more file fields. Requires `ROLE_VERIFIED`. |
| `POST`, `OPTIONS` | `/api/addDraft` | `multipart/form-data`: draft metadata and optional file fields. Requires `ROLE_VERIFIED`. |
| `POST`, `OPTIONS` | `/api/updateDataset` | `multipart/form-data`: existing dataset/version metadata and file fields. Requires `ROLE_VERIFIED`. |
| `POST`, `OPTIONS` | `/api/updateDraft/{submit}` | `multipart/form-data`: required `id`, draft metadata and file fields; path `submit` selects save-draft or publish behavior. Requires `ROLE_VERIFIED`. |
| `POST` | `/api/data/delete-request/{id}` | Dataset ID in path; JSON or form fields `email`, `message`. Requires `ROLE_VERIFIED`. |
| `POST` | `/api/data/delete/{id}` | Dataset ID in path; no body. Dataset delete permission required. |
| `POST` | `/api/data/delete-draft/{id}` | Draft ID in path; no body. Requires `ROLE_VERIFIED` and draft-delete permission. |
| `GET`, `OPTIONS` | `/api/data/download/` | Query: `fileName`, optional `user`, `dataset`, `download`. |
| `POST` | `/api/data/db-modify` | JSON: dataset `id`, `key` (`accessType` or `license`), `value`, optional `embargoDate`. Requires `ROLE_VERIFIED` and edit permission. |
| `GET` | `/api/data/getXML` | Query: dataset `id`. |
| `GET` | `/api/data/getDublinCore` | Query: dataset `id`. |
| `POST`, `OPTIONS` | `/api/data/review/{id}` | Dataset ID in path; JSON review decision `status`, `message`, `reviewer`. Reviewer permission required. |
| `GET`, `OPTIONS` | `/api/data/fetchreview` | Reviewer/admin is taken from the authenticated user; optional query: `page`, `pageSize`, `reviewed`. |
| `GET`, `OPTIONS` | `/api/data/details/{id}` | Dataset ID in path; reviewer/admin permission required. |
| `GET`, `OPTIONS` | `/api/data/stats/{id}` | Dataset database ID in path; no body. |
| `POST`, `OPTIONS` | `/api/stats/views` | JSON: `datasetId`, optional `user`. |
| `POST` | `/api/data/requestOpenAccess` | JSON: `datasetId`, optional `message`, solved ALTCHA `altcha`; anonymous requests also require valid `userEmail` and `userFullName`. |
| `POST` | `/api/data/grantAccess` | JSON: `datasetDoi`, `user` (user ID). Requires `ROLE_VERIFIED` and access-management permission. |
| `POST` | `/api/data/createAccessToken/{id}` | Dataset database ID in path; JSON: `tokenName`. Requires `ROLE_VERIFIED` and access-management permission. |
| `GET` | `/api/data/getUsersWithAccess` | Query: `datasetId`. Requires `ROLE_VERIFIED` and access-management permission. |
| `POST` | `/api/data/revokeAccess` | JSON: `datasetId`, `user` (user ID or access email). Requires `ROLE_VERIFIED` and access-management permission. |
| `POST` | `/api/data/addAuthor` | JSON: `datasetDoi`, `userId`. Requires `ROLE_VERIFIED` and access-management permission. |
| `POST` | `/api/data/addAuthorRequest` | JSON: `datasetId`, `userId`, `message`. Requires `ROLE_VERIFIED`. |
| `GET` | `/api/data/isAuthor` | Query: `datasetId` (DOI), `userId`. |
| `GET` | `/datasets/{doi}/sync-status` | DOI in path; no body. |

## Entity administration

These endpoints require `ROLE_ADMIN`.

| Method | Route | Request |
| --- | --- | --- |
| `POST` | `/api/ror/update/search` | No body; runs the ROR synchronization command. |
| `GET` | `/api/ror/update` | No parameters; returns pending ROR ID suggestions. |
| `POST` | `/api/ror/update/accept` | JSON: entity `name`. |
| `POST` | `/api/ror/update/delete` | JSON: entity `name`. |
| `POST` | `/api/entity/edit` | JSON: `id`, `name`, `enName`, `category`, `employer`; optional `rorId`, `acronym`. |
| `POST` | `/api/entity/add` | JSON: `name`, `enName`, `category`, `employer`; optional `rorId`, `acronym`. |

## Captcha and chatbot

| Method | Route | Request |
| --- | --- | --- |
| `GET` | `/api/captcha/challenge` | No body; returns an ALTCHA challenge to solve before protected message submissions. |
| `POST` | `/api/chatbot` | JSON: required `message` (up to 2,000 characters), optional `history` array of `{ "role": "user"|"assistant", "content": "..." }`. Anonymous requests are allowed; history is limited to 20 entries. |

# Docker Installation

There are two ways to install the project:

- **[Build your own images](#build-your-own-images):** recommended if you want to customize the project. Requires cloning the repository.
- **[Install from pre-built images](#install-from-pre-built-images):** recommended if you want to use the project as is.

## Build your own images

The repository provides three root Compose files:

| File | Use | Frontend address |
|---|---|---|
| `docker-compose.yml` | Local development | `http://127.0.0.1:57003` |
| `compose.pre-prod.yml` | Pre-production | `http://127.0.0.1:57003` |
| `compose.prod.yml` | Production | `http://127.0.0.1:57001` |

### 1. Get the project

Install Docker Engine and the Docker Compose plugin, then clone the repository. Run all commands from its root directory.

### 2. Configure

Create the root `.env` file:

```bash
cp .env.example .env
```

Set the database, Elasticsearch and embedding credentials, the application secrets and the integrations you use (JWT, ORCID, DataCite, OAI-PMH). Generate unique secrets, and do not use development credentials in production.

For local development, the Compose variables include:

```dotenv
POSTGRES_DB=YOUR_DB
POSTGRES_USER=YOUR_DB_USER
POSTGRES_PASSWORD=YOUR_DB_PASSWORD
ELASTIC_PASSWORD=YOUR_ELASTIC_PASSWORD
EMBEDDING_ES_PASSWORD=YOUR_EMBEDDING_ES_PASSWORD
EMBEDDING_HMAC_SECRET=GENERATE_A_LONG_RANDOM_SECRET
EMBEDDING_MODEL_REVISION=YOUR_PINNED_MODEL_REVISION
ELASTICSEARCH_BASE_URL=http://elasticsearch:9200
ES_USER=embedding_svc
API_URL=http://127.0.0.1:57003
JWT_PASSPHRASE=GENERATE_A_LONG_RANDOM_SECRET
```

Also configure `APP_SECRET`, `DATABASE_URL`, `ELASTICSEARCH_URL`, `EMBEDDING_URL`, `MAILER_DSN`, `FRONTEND_LINK` and `UPLOAD_DIR`.

Inside the Compose network, use service names as hostnames (`database`, `elasticsearch`, `embedding`, and `mailer` in development). `API_URL` is the frontend API origin and does not end in `/api`.

The nginx image build receives `API_URL` as `VITE_API_URL`, `ORCID_DOMAIN` as `VITE_ORCID_DOMAIN`, and `VITE_ORCID_CLIENT_ID` as `VITE_ORCID_CLIENT_ID`. Set all three to configure frontend ORCID login.

### 3. Start the development stack

```bash
docker compose up -d --build
docker compose exec php composer install
docker compose exec php php bin/console lexik:jwt:generate-keypair
```

The frontend is at `http://127.0.0.1:57003`, Mailpit at `http://127.0.0.1:8025` and Adminer at `http://127.0.0.1:8080`.

### Pre-production and production

Create the JWT keys, then start the stack. For production:

```bash
docker compose -f compose.prod.yml build
docker compose -f compose.prod.yml run --rm --no-deps --user root -v "$PWD/backend/config/jwt:/var/www/backend/config/jwt" --entrypoint php php bin/console lexik:jwt:generate-keypair --skip-if-exists
docker compose -f compose.prod.yml up -d
```

For pre-production, replace `compose.prod.yml` with `compose.pre-prod.yml`.

### Development overrides

`compose.override.yml` mounts the local backend code into the containers, so code changes apply without rebuilding the images. Docker Compose loads it automatically with `docker compose up`. It is **not** loaded when files are listed with `-f` or `COMPOSE_FILE`.

### Useful commands

```bash
docker compose config    # show the final configuration
docker compose logs -f   # follow the logs
docker compose stop      # stop the services
docker compose up -d     # start them again
```

For pre-production or production, add `-f <file>` after `docker compose`.

The OAI-PMH service is served by nginx at `/oai`.

## Install from pre-built images

Requires Docker with Docker Compose, curl and OpenSSL, on Linux, macOS or WSL.

### 1. Download the files

```bash
mkdir myapp && cd myapp
BASE=https://raw.githubusercontent.com/<OWNER>/<REPO>/<TAG>

for f in compose.prod.yml compose.release.yaml .env.example \
         docker/elasticsearch/log4j2.properties; do
  curl -fL --create-dirs -o "$f" "$BASE/$f"
done

mkdir -p backend/config/jwt uploads docker_data/{nginx_logs,backups,backend_logs,postgres,postgres_logs,elasticsearch,elasticsearch_logs,embedding_logs,oai_logs}
```

### 2. Configure

```bash
cp .env.example .env
printf '\nCOMPOSE_FILE=compose.prod.yml:compose.release.yaml\n' >> .env
printf 'VERSION=%s\n' "<VERSION>" >> .env
printf 'JWT_PASSPHRASE=%s\n' "$(openssl rand -hex 32)" >> .env
```

Open `.env` and set your passwords and secrets. `MAILER_DSN` must point to a real mail server.

### 3. Pull the images

```bash
docker compose pull
```

### 4. Create the JWT keys

```bash
docker compose run --rm --no-deps --entrypoint php php bin/console lexik:jwt:generate-keypair
```

The keys are saved in `backend/config/jwt/`. Keep them private.

### 5. Start

```bash
docker compose up -d --no-build
docker compose ps
```

The site listens on `http://127.0.0.1:57001`. Use a reverse proxy for outside access.

# Backend console commands

The backend is a Symfony application. Run its commands from the repository root through the PHP container:

```bash
docker compose exec php php bin/console list app
docker compose exec php php bin/console help app:refresh-dataset-publications
```

The first command lists the application's custom `app:*` commands; the second prints a command's full usage and option details. The general form is:

```bash
docker compose exec php php bin/console app:command-name [arguments] [options]
```

For a backend installed outside Docker, run the equivalent command from `backend/`:

```bash
php bin/console app:command-name [arguments] [options]
```

## Available `app:*` commands

| Command | What it does | Arguments and options |
| --- | --- | --- |
| `app:add-dataset` | Creates a published dataset from a JSON metadata file. The command passes user ID `1` as the creating user; dataset author metadata in the JSON is processed separately by the dataset service, which can link matching user accounts. | Required positional `json` path; optional positional `file` path and `filename` (original upload name). Supply both optional values to attach a file. |
| `app:add-draft` | Creates a draft from JSON metadata and optional file uploads. | Required positional `json` path; repeat `--file=/path/to/file` for uploads and optionally repeat `--filename=original-name` in the same order. If a filename is omitted, the path's basename is used. |
| `app:audit-keywords` | Checks dataset keywords against EarthPortal suggestions and appends close, non-exact matches to `keyword_audits.log` in the current directory. | No command-specific arguments or options. Queries are throttled to about five per second. |
| `app:check-duplicate-title` | Prints datasets, including drafts, that already use a given title as JSON. | Required positional `title` to search for. |
| `app:docs:ingest` | Chunks documentation, generates embeddings, and ingests it into the chatbot knowledge base. When given a directory, it searches for `.md` and `.txt` files; re-ingesting a source replaces its prior chunks. | Required positional `path` (one file or a directory); `--flush-all` deletes **all** existing documentation chunks before ingestion. |
| `app:link-authors-to-users` | Links dataset authors in `metadata.auteur` to existing users by email. | `--dry-run` reports the links without saving changes. Without it, the command writes the links to the database. |
| `app:list-categories` | Prints category IDs and names as JSON. | No command-specific arguments or options. |
| `app:list-entities` | Prints entity IDs and names as JSON. | No command-specific arguments or options. |
| `app:migrate-categories-to-ids` | Converts category names to IDs in dataset metadata and user research fields. | `--dry-run` previews the migration without saving. Without it, changes are written to the database. |
| `app:migrate-institutions-to-ids` | Converts institution names to entity IDs in users and dataset metadata, including versioned and deactivated datasets. | `--dry-run` previews the migration without writing changes. Without it, changes are committed in a database transaction. |
| `app:outbox:relay` | Continuously relays pending or retryable outbox messages to Symfony Messenger. | No command-specific arguments or options. This is a long-running process; run it only under a process manager when an outbox relay is required, and do not expect it to exit on its own. |
| `app:refresh-dataset-publications` | Finds publications citing datasets and synchronizes their DataCite `IsCitedBy` relations. | `--doi=DOI` processes one dataset and bypasses its normal recheck delay. `--dry-run` shows proposed changes without persisting them or updating DataCite. `--max-candidates=N` sets the maximum full-text candidates per dataset (default `8`). `--pdf-timeout=SECONDS` sets the PDF extraction timeout (default `8`). `--limit=N` caps datasets processed in this run; default `0` means no cap. `--min-budget-usd=AMOUNT` stops when the remaining OpenAlex daily budget is below the threshold (default `0.03`). |
| `app:release-due-embargoes` | Changes datasets whose embargo date is today or earlier to Open and sends embargo-lifted notifications. | No command-specific arguments or options. The Docker PHP app container runs it at startup and as a scheduled job. |
| `app:retry-datacite-registrations` | Queues datasets with failed DataCite registrations for the worker using their sync state, without requiring an outbox record. Explicitly marked update failures are excluded; older failures without an operation recorded are included. | `--doi=DOI` selects one failed registration. `--dry-run` prints the generated DataCite XML without queueing or sending it, or changing the database. A missing DOI match returns a non-zero exit code. |
| `app:seed-test-datacite` | **Test only.** Creates, in the test DataCite, a record in the old project's format (kernel-4, `LASTNAME Firstname` creators, abstract only, Issued date, deliberately wrong landing URL) for each dataset of the old-project dump `backend/scripts/datasets.json`, using `DATACITE_PREFIX` instead of the DOI prefix. The database is not read or modified. It refuses to run unless `DATACITE_URL` contains `test.datacite.org` and `DATACITE_PREFIX` is set. | `--file=PATH` uses another dump (default `scripts/datasets.json`). `--limit=N` seeds only the first N datasets. `--doi=DOI` seeds one dataset (original or test prefix). Re-seeding an existing record fails because DataCite rejects duplicates. |
| `app:update-dense-vector` | Regenerates metadata embeddings for all datasets. | No command-specific arguments or options. |
| `app:update-datacite` | Minor update (same DOI, no new version) of every non-draft dataset on DataCite. It reads the registered record, regenerates the metadata from the database (missing fields are skipped, not errors), keeps registered elements it does not generate (including version links) and resets the landing page URL to `FRONTEND_LINK/data/show/<DOI>`. Normal publication uses the saved `metadata.earthPortalKeywords` list: listed keywords get `subjectScheme="EarthPortal"` and `schemeURI="https://earthportal.eu/"`; other keywords remain plain subjects. No keyword `valueURI` is exported, and keyword language comes from the dataset language. This command instead rechecks every keyword against EarthPortal, including legacy datasets without the list; an exact preferred-label match is sufficient even if multiple concepts match. Refresh requires `EARTHPORTAL_API_KEY`; lookup errors fail the affected dataset instead of silently treating the keyword as unverified. The refresh does not update the database. A failure on one dataset is reported and the run continues; the exit code is non-zero if any failed. | `--doi=DOI` updates one dataset (the DOI stored in the database; with `--remap-prefix` the test DOI is accepted too). `--limit=N` processes only the first N. `--dry-run` prints the JSON that would be sent (XML decoded, merged with the registered record, which is only read) and sends nothing. `--remap-prefix` is for testing only: it targets the records created by `app:seed-test-datacite` by swapping the DOI prefix for `DATACITE_PREFIX` in memory. It is only accepted on the test DataCite, and without it the command refuses to run against the test DataCite. |
| `app:update-entity-ror-ids` | Queries the ROR API for organization IDs and prepares ROR ID suggestions for eligible entities; it reports changes or errors by email. | `--limit=N` restricts how many entities are processed. Omit it to process all eligible entities. The value must be a positive integer. |
| `app:datacite:retry-failed` | Re-queues DataCite jobs that syncState shows as failed (or queued but never run) and that nothing is retrying any more. | `--dry-run`  Only list what would be re-queued `--stale-after` Minutes without any attempt before a job counts as lost (retries run hourly, default 120) `limit` Re-queue at most N jobs |

The DataCite update dry-run previews the payload but does not submit it to DataCite or validate it against the DataCite schema. A successful preview does not guarantee that DataCite will accept the update.

### Retrying failed DataCite registrations

Run the command in the worker container. Omit `--doi` to select all eligible failed registrations, or pass the exact stored DOI to select one:

```bash
# Preview all failed registrations, then queue them
docker compose exec worker php bin/console app:retry-datacite-registrations --dry-run
docker compose exec worker php bin/console app:retry-datacite-registrations

# Preview and queue only one dataset
docker compose exec worker php bin/console app:retry-datacite-registrations --doi=10.1234/example --dry-run
docker compose exec worker php bin/console app:retry-datacite-registrations --doi=10.1234/example
```

The dry run prints the DataCite XML without queueing work, sending it to DataCite, or modifying the database. It does not validate the XML against the DataCite schema. The preview reflects current metadata; the worker generates XML again when it processes the message.

Restart existing workers after deploying this change so registration outcomes are tracked separately from subsequent DataCite updates. A failed state can also mean Messenger is still retrying automatically: wait for existing retries to finish before queueing manually, and do not rerun the command while queued work is outstanding. The command reports queueing, not successful registration; check the dataset's DataCite sync state and worker logs for the outcome. Legacy DataCite failures without an operation are treated as registration failures because their original operation cannot be determined from the sync state; review their error and preview them before queueing.

When a DataCite registration or update fails, its handler sends an email to the comma-separated addresses in `ADMIN_EMAIL` containing the DOI, operation, and error returned by DataCite (or the local error if no response was received). Configure `MAILER_DSN`; mail delivery failures are logged. Each failed automatic retry sends another email. A queued row with `delivered_at` set to `NULL` is waiting for a worker or its retry delay; successfully handled messages are removed. Check `docker compose ps worker` and `docker compose logs worker` if messages remain queued, and confirm `DATACITE_URL` points to the intended test or production API.

Examples:

```bash
# Preview author-to-user links before writing them
docker compose exec php php bin/console app:link-authors-to-users --dry-run

# Find datasets and drafts with an existing title
docker compose exec php php bin/console app:check-duplicate-title "Example dataset title"

# Ingest documentation; use --flush-all only when rebuilding the whole knowledge base
docker compose exec php php bin/console app:docs:ingest ./Docs

# Refresh a single dataset's publication relations without writing changes
docker compose exec php php bin/console app:refresh-dataset-publications \
  --doi=10.1234/example --dry-run

# Create a draft with two files
docker compose exec php php bin/console app:add-draft ./draft.json \
  --file=./data.csv --filename=data.csv \
  --file=./readme.txt --filename=readme.txt
```

Testing `app:update-datacite` without touching production DataCite (with the test DataCite configured in `.env`):

```bash
docker compose exec php php bin/console app:seed-test-datacite --limit=3
docker compose exec php php bin/console app:update-datacite --remap-prefix --limit=3
# then check https://api.test.datacite.org/dois/<DATACITE_PREFIX>/<suffix>
```

For the real update, configure the production `DATACITE_URL`, `DATACITE_PREFIX` and DataCite credentials, then run `app:update-datacite` (try `--doi=DOI` first). Never use `--remap-prefix` in production.

Commands without `--dry-run` can modify production data or call external services. Review the command's help output and back up production data before running migrations or bulk updates.

# Security

Production deployments should use a correctly configured TLS reverse proxy and apply the host's access-control and backup policies. Uploaded files may be restricted by dataset access settings; do not assume that all files are public or non-sensitive. Protect the uploads, database, and backup directories accordingly, and review the application's authorization and file-serving behavior before storing sensitive data.

# Organisation (code and database)

## Code and services

- `backend/` contains the main Symfony API, application logic, Doctrine entities, and database migrations.
- `front/` contains the web frontend.
- `oai_api/` contains the Symfony OAI-PMH harvesting API.
- `docker/` contains the service Dockerfiles and runtime configuration. See [`docker/README`](docker/README) for the service architecture, networks, and volumes.
- `docker-compose.yml`, `compose.pre-prod.yml`, and `compose.prod.yml` define the local, pre-production, and production stacks respectively. `.gitlab-ci.yml` contains the CI configuration.

The `uploads/` and `docker_data/` directories are runtime data, not application source. `uploads/` stores uploaded dataset files. `docker_data/` holds persistent PostgreSQL and Elasticsearch data, database backups, and backend logs. These paths are bind-mounted by Compose; preserve and back them up when maintaining an installation.

## Database and indexes

PostgreSQL is the source of truth for the application's relational data, including datasets, users, and their relationships. The Doctrine entities are in `backend/src/Entity/`, and schema changes are recorded in `backend/migrations/`.

Elasticsearch is a separate search and indexing service. Its indexes are derived from application data and also support OAI-PMH and chatbot document search; they are not a substitute for backing up PostgreSQL and uploaded files.

# Starting in production

## Before you start

- Run commands from the repository root and use `-f compose.prod.yml` for every production Compose command. Running `docker compose` without `-f` selects the local development stack.
- Configure the root `.env` with the production database, Elasticsearch, embedding, application, and integration settings described in [Docker Installation](#docker-installation). Set `APP_ENV=prod` and `APP_DEBUG=0`; use unique production secrets and credentials.
- Put the nginx service behind a TLS reverse proxy and configure `TRUSTED_PROXIES` for that proxy. The production Compose file binds nginx to `127.0.0.1:57003`, so it is not directly exposed on all host interfaces.
- Ensure the host paths for uploads, PostgreSQL, Elasticsearch, backups, and logs have suitable permissions and persistent storage. Back up production data before deploying changes.
- Also please make sure you have some log rotation configured as no log trim is done in this project.

## Build and start

Build the `php` image first because the worker and reindex job are built from it:

```bash
docker compose -f compose.prod.yml build php
```

Build the remaining services and start the production stack:

```bash
docker compose -f compose.prod.yml build
docker compose -f compose.prod.yml up -d
```

## After starting

- Apply database migrations explicitly when a release includes schema changes. The PHP container does not apply Doctrine migrations automatically at startup. Back up the database first:

  ```bash
  docker compose -f compose.prod.yml exec php php bin/console doctrine:migrations:migrate --no-interaction
  ```

- Check service status and review startup logs:

  ```bash
  docker compose -f compose.prod.yml ps
  docker compose -f compose.prod.yml logs --tail=100 php worker nginx
  ```

- Confirm the deployment is using the intended production database and persistent data, not development fixtures. If a database restore or Elasticsearch mapping change requires rebuilding indexes, see the `elastica-reindex` instructions in [`docker/README`](docker/README).

# Customizaton

To change the terms of use and the about page, you will need to modify the text directly in the view page. You will find them at:
- ['Terms.vue'](front/src/views/Terms.vue)
- ['About.vue'](front/src/views/About.vue)

To modify where the message from the contact page is sent: edit the AMIN_EMAIL in the .env

All front and back changes must be applied to rebuilding the nginx and php respectively.