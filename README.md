# MEW API (Laravel 13)

API-only Laravel 13 backend converted from the previous Laravel 11 + Breeze/Volt/Livewire monolith. There is no web frontend in this project — it serves JSON under `/api/v1/*` and is consumed by a separate Vue SPA.

## Stack

- PHP ^8.3, Laravel 13.x, Laravel Sanctum 4.x (stateful SPA cookie auth)
- SQLite by default (`DB_CONNECTION=sqlite`)
- Attachments stored on the disk named by `ATTACHMENTS_DISK` (S3 in production per `.env.example`, `public` locally)
- Letter PDFs generated server-side with mPDF (`GET /api/v1/letters/{letter}/pdf?variant=original|normal`)

## Setup

```bash
composer install
cp .env.example .env        # then set APP_KEY via artisan below, plus the SPA vars
php artisan key:generate
touch database/database.sqlite
php artisan migrate:fresh --seed
php artisan serve           # http://localhost:8000
php artisan test
```

Seeded users (password: `password`): `hazem` (superAdmin), `mahmoud` (admin), `user` (user).

## Authentication (Vue SPA + Sanctum stateful mode)

Cookie-based, **not** bearer tokens in `localStorage`. The SPA and API must share a registrable domain in production (e.g. `app.example.com` + `api.example.com`).

```ini
# .env
FRONTEND_URLS=http://localhost:5173
SANCTUM_STATEFUL_DOMAINS=localhost:5173,127.0.0.1:5173
SESSION_DOMAIN=null
```

Frontend flow (axios):

```js
await axios.get('http://localhost:8000/sanctum/csrf-cookie', { withCredentials: true })
await axios.post('http://localhost:8000/api/v1/auth/login', { username, password }, { withCredentials: true })
const me = await axios.get('http://localhost:8000/api/v1/auth/me', { withCredentials: true })
```

Auth endpoints:

| Method | Endpoint | Notes |
|---|---|---|
| POST | `/api/v1/auth/login` | `{username, password, remember?}` — 422 on failure, inactive accounts rejected |
| POST | `/api/v1/auth/logout` | Authenticated |
| GET | `/api/v1/auth/me` | Authenticated |
| PUT | `/api/v1/auth/password` | Authenticated, `{current_password, password, password_confirmation}` |

There is **no public registration** and **no self-service password reset** (as in the previous app, superAdmins create users via `POST /api/v1/users`). Users change their own password while signed in via `PUT /api/v1/auth/password`.

## API v1 resources

All under `/api/v1`, authenticated via Sanctum stateful session, authorized by role policies (`superAdmin` bypasses via `before()` in most policies).

| Resource | Endpoints |
|---|---|
| `projects`, `tags`, `parties`, `users` | CRUD (except show) + `PUT /{id}/toggle-active`; list supports `?search=&per_page=` (default 10) |
| `correspondences` | Full CRUD; index filters: `search`, `project_ids[]`, `party_ids[]`, `tag_ids[]`, `types[]` (`incoming`/`outgoing`), `statuses[]` (`completed`/`pending`), `roots_only`, `orderBy=created_at\|updated_at`, `per_page` (default 30) |
| `correspondences/{correspondence}/steps` | CRUD (except show) + `PUT …/steps/{step}/toggle-completed`, `POST …/steps/reorder {id, newPosition}` |
| `correspondences/{correspondence}/attachments` | CRUD (except show); multipart upload + `description` |
| `letters` | CRUD (except show) + `POST /{letter}/duplicate` + `GET /{letter}/pdf?variant=original\|normal` (PDF stream). Regular `user`s only see/manage their own letters |
| `vacations`, `meetings` | CRUD (except show); index supports `?month=&year=` calendar range (previous/current/next month window) |
| `projects/{project}/infos` | CRUD (except show), ordered by `index` |
| `projects/{project}/actions` | CRUD (except show), ordered by `date`, creator tracked |
| `reports` | `GET ?search=` — project report picker data |
| `snippets` | CRUD (except show) |
| `follow-ups` | `GET` (index) + `GET /users` |

List responses use Laravel pagination wrapping inside `data` with the standard resource shape; writes return `201` with the resource, deletes return a small JSON message.

## Authorization roles

- `superAdmin` — everything (policy `before()`), including user management
- `admin` — contracts/tags/stakeholders/documents/meetings/vacations/letters management
- `manager` — read documents, meetings, vacations, letters (all)
- `user` — read documents in own contracts, own letters, create/update own actions

## Notes vs. the previous application

- Inline `$request->validate()` + `$request->all()` writes were replaced with FormRequests + `validated()` data (the old `$guarded = []` mass-assignment surface is now explicit `$fillable`).
- The `getData` endpoints collapsed into the paginated index endpoints above; `?filters[...]` query params are gone.
- Letter PDF endpoints now return a real PDF (mPDF) instead of an HTML print page. The old `PdfWrapper`/Browsershot code was unused and its dependency was never installed.
- Attachments default to S3 (`ATTACHMENTS_DISK=s3`); set it to `public` for local-only storage. `file_path` URLs are built accordingly.
- `users.email_verified_at` is a timestamp (the old schema had `date`).
