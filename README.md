# CourseCI

For the production homelab architecture, deployment files, and commands by machine,
see [the deployment runbook](deploy/README.md).

CourseCI is organized as a monorepo. The Laravel backend submitted for this midterm is in `backend/`. Docker configuration and API testing files are kept at the repository root.

## Repository structure

```text
backend/                Laravel backend application
docker/                 Backend entrypoint and PostgreSQL initialization
postman/                Exported Postman collection and environment
docker-compose.yaml     Backend and PostgreSQL services
```

## Implemented features

- Student registration with student-only accounts
- Session-based web authentication and API token authentication
- Role-based authorization for teachers and students
- Teacher course list, detail, create, update, and archive operations
- Teacher enrollment list, add, and remove operations
- Student access to enrolled courses
- Teacher assignment creation, editing, and archiving; assignment list and detail for enrolled students
- Student repository submissions with numbered attempt history, idempotent retries, and database-queued grading
- Teacher/student submission inspection with grading status, technical feedback, and referenced grades
- Teacher final-grade assignment and adjustment, manual journal items, and course gradebooks
- Student grades and semester progress with archived history and separate technical-check results
- Validation, pagination, PostgreSQL persistence, and seeded demonstration data

## Environment files

The working environment files are provided separately in `courseci-env-files.zip` with their repository-relative paths preserved:

```text
courseci-env-files.zip
├── .env
└── backend/
    └── .env
```

After cloning the repository, extract the archive into the repository root:

```bash
cd courseci
unzip /path/to/courseci-env-files.zip
```

The root `.env` configures Docker Compose; `backend/.env` configures PHP run directly on the host. Docker builds intentionally exclude real environment files. Containers initialize from `backend/.env.example` and use the Compose `environment` settings; use a private Compose override or deployment environment injection for container-specific secrets, frontend origins, and cookie settings.

## Run

Docker Desktop or Docker Engine with Docker Compose v2 is required.

```bash
docker compose up --build -d
docker compose exec backend php artisan db:seed --force
```

Populate the demonstration data only once on a new database.

| Resource | Address |
| --- | --- |
| API | `http://localhost:8000/api/v1` |
| API documentation | `http://localhost:8000/docs/api` |
| OpenAPI JSON | `http://localhost:8000/docs/api.json` |
| Health check | `http://localhost:8000/up` |

Demonstration teacher account:

```text
Email: teacher@example.com
Password: password
```

## Endpoint documentation

OpenAPI: `http://localhost:8000/docs/api.json`

For manual testing in Postman, import these two files:

- `postman/CourseCI.postman_collection.json`
- `postman/CourseCI.local.postman_environment.json`

Select **CourseCI Local (Docker)** as the active Postman environment, then open the **CourseCI API** collection and use **Run collection** to execute all requests in their existing order.

## Assignment API (Phase 6)

Use the same bearer token or SPA session as the course API:

- `GET /api/v1/courses/{course}/assignments` lists active assignments, newest first, with 15 items per page. Use `?status=archived` or `?status=all` to include archived records and `page` for pagination.
- `GET /api/v1/courses/{course}/assignments/{assignment}` returns assignment details, including archived records.
- `POST /api/v1/courses/{course}/assignments` creates an assignment and its journal grade item atomically (`201`). Requires `title` and `max_score`; accepts nullable `description`, `opens_at`, and `due_at`.
- `PATCH /api/v1/courses/{course}/assignments/{assignment}` updates the supplied fields (`200`). Omitted fields stay unchanged; nullable fields can be cleared with `null`.
- `DELETE /api/v1/courses/{course}/assignments/{assignment}` archives the assignment (`204`). Repeating the request preserves the original archive timestamp. Submissions, grades, and journal history are retained.

Reading requires the owning teacher or a currently enrolled student. Writing requires the owning teacher and an active course. Archived assignments remain readable but cannot be edited. Outsiders receive `403`, an assignment under the wrong course receives `404`, and invalid input receives `422` with field errors. Manual journal entries are excluded from assignment lists.

Titles are trimmed, required, and limited to 255 characters; descriptions are trimmed and limited to 10,000 characters. Maximum score ranges from `0.01` to `999999.99`, with at most two decimal places. When both dates are set, the deadline must be strictly later than the opening date, including on partial updates. Timestamp inputs can include timezone offsets and are normalized to UTC before persistence. `null` opening/deadline means no restriction at that end of the window.

After any submission exists, `opens_at` and `max_score` cannot change (`422`). Sending equivalent values is allowed. Title, description, and deadline remain editable. Future and overdue assignments remain visible. The `is_open` response flag is true from the opening instant through the deadline instant, provided neither the course nor the assignment is archived.

Responses contain `id`, `course_id`, `grade_item_id`, `title`, `description`, `max_score` (a decimal string), nullable `opens_at`, `due_at`, `archived_at`, `is_open`, `grading_requirements`, and timestamps in UTC. Lists also contain the standard pagination links and metadata. `grading_requirements` is read-only: Go with the fixed checks `go build ./...`, `go vet ./...`, and `go test ./...`, matching the Android demo. Supplying nonempty `grading_requirements` is rejected; teachers cannot configure execution commands. Actual grading execution belongs to Phase 8.

Run the assignment feature tests against the dedicated Compose test database:

```bash
docker compose exec -e APP_ENV=testing -e DB_DATABASE=courseci_test backend php artisan test --compact tests/Feature/Api/V1/AssignmentControllerTest.php
```

For manual acceptance testing, reimport the updated Postman collection and local environment, select **CourseCI Local (Docker)**, and run the collection in order. It includes assignment creation, teacher/student reads, score validation, updates, archive/history access, and access revocation after enrollment removal. The run creates its own course and student, archives its demo records, and revokes its tokens.

## Submission API (Phase 7)

All submission routes are scoped to a course and assignment. Use a bearer token or SPA session:

- `POST /api/v1/courses/{course}/assignments/{assignment}/submissions` accepts `{"repository_url":"https://github.com/owner/repository"}`. Requires an enrolled student and an open submission window. Returns `201` with status `queued`, attempt number, and an initial queued grading run.
- `GET /api/v1/courses/{course}/assignments/{assignment}/submissions` returns a paginated history, newest first. Teachers see all attempts in their own course; students see only their own. Optional `status` filters the collection and is preserved in pagination links.
- `GET /api/v1/courses/{course}/assignments/{assignment}/submissions/{submission}` returns the attempt, latest grading result, grading-run history, and its referenced grade (or `null`). Internal runner metadata and idempotency keys are omitted.

Send an `Idempotency-Key` header containing a UUID for each intended attempt. Retrying with the same key and normalized URL returns the original attempt (`200`) without inserting another job, even after the deadline. Reusing a key with a different URL returns `409`. A new UUID creates a new attempt, including when the repository URL stays the same. Keys are scoped to the student and assignment; retain the same key when retrying an uncertain network response. Missing/invalid keys return `422` under `errors.idempotency_key`; a body field does not replace the header.

Repository URLs must use HTTPS and an exact host of `github.com`, `gitlab.com`, or `bitbucket.org`, with two path segments: owner and repository. Surrounding whitespace, a trailing slash, and the `.git` suffix are normalized. Credentials, explicit ports, query strings, fragments, encoded characters, dot traversal, extra path segments (including GitLab subgroups), local addresses, and other protocols/hosts are rejected. URL validation does not fetch the repository: public visibility, existence, and clone safety are verified asynchronously by the Phase 8 runner.

New attempts are accepted from the opening instant through the deadline instant; null dates leave the corresponding bound open. Resubmissions retain all prior attempts. Archived courses/assignments and closed windows reject new submissions with `422`. Nonstudents and unenrolled students receive `403`. Removed students retain read access to their own submission history, matching the existing submission policy; they cannot submit again. Students cannot read another student's attempts, and unrelated teachers cannot access the course's submissions. Mismatched nested IDs return `404`.

Statuses are `queued`, `running`, `passed`, `failed`, `timed_out`, and `system_error`. `grading_result` exposes structured checks, bounded stdout/stderr, exit/error codes, and timing. `grade` is the teacher grade that references this attempt, assigned through the Phase 9 grading API. Creating or replaying a submission never assigns an automatic score.

The submission, initial grading run, and serialized job are written in one PostgreSQL transaction. The job uses the `database` queue connection and the `grading` queue. Keep `DB_QUEUE_CONNECTION` unset so the jobs table uses the application database; workers see the job only after commit. A dispatch failure rolls back the attempt and grading run. Assignment locking serializes attempt numbering and coordinates with assignment edits/archiving. Processing is idempotent for terminal submission statuses.

Docker Compose runs the API and database by default. Jobs remain queued until the isolated grading profile is started (Phase 8 below). The API process deliberately keeps `GRADING_ENABLED=false` and has no Docker socket. Running jobs in the API container reports `runner_unavailable`; use the trusted grading worker instead.

The collection includes retry deduplication, resubmissions, locked assignment fields, late/unsafe submissions, teacher/student history, and post-removal history access. Leave the worker stopped while running the collection so its initial queued-status assertions remain deterministic. For automated acceptance:

```bash
docker compose exec -e APP_ENV=testing -e DB_DATABASE=courseci_test backend php artisan test --compact
```

## Isolated Go grading (Phase 8)

Build and start the API, Go image, grading worker, and recovery scheduler:

```bash
docker compose --profile grading up --build -d
docker compose --profile grading logs -f grading-worker
```

The `runner-image` service prints the Go version and exits successfully; this builds the image before the worker starts. The worker and scheduler continue running. Ordinary `docker compose up --build -d` starts only the API and database. To run the Postman collection with deterministic queued-state assertions, stop the grading services first:

```bash
docker compose --profile grading stop grading-worker grading-scheduler
```

The runner uses Go **1.27.4**, with its base image pinned by digest in `docker/grading/Dockerfile`. It runs `go build ./...`, `go vet ./...`, then `go test ./...`, stopping at the first failed check. Repositories need a root `go.mod`, and dependencies must be standard-library or committed in `vendor/`. Network module downloads, toolchain downloads, CGO, custom pipelines, and submitted Dockerfiles are disabled. Technical outcomes never assign a teacher score.

Each run gets a random private tmpfs volume. Cloning occurs in a separate non-root container using a validated HTTPS host pinned to a globally routable IPv4 address (private, loopback, link-local, reserved, and carrier NAT addresses are rejected), TLS certificate checks, disabled redirects, disabled credential helpers, disabled hooks, and no submodule recursion. The `.git` directory is removed after recording the commit SHA. Student Go checks run in a second container with no network. Containers receive no application environment, credentials, host workspace, or Docker socket.

| Boundary | Enforced value |
| --- | --- |
| User / privileges | UID/GID 65532, all capabilities dropped, no new privileges, Docker default seccomp |
| CPU / RAM / processes | 1 CPU, 512 MiB, no additional swap, 128 PIDs |
| Filesystem | Read-only image root; private writable source volume; bounded `/tmp` and build cache |
| Source storage | 50 MiB after checkout; 128 MiB hard staging-volume cap including clone data |
| Scratch / cache | 256 MiB `/tmp` (executable for Go test binaries), 256 MiB cache; both remain subject to the 512 MiB container memory limit |
| Other limits | 256 open files, core dumps disabled, Docker disk logging disabled |
| Time | 30 seconds cloning, 120 seconds for the whole run, worker timeout 150 seconds, queue reservation 180 seconds |
| Feedback | At most 65,535 bytes each for stdout and stderr; valid UTF-8 and no Docker infrastructure diagnostics |

A successful run becomes `passed`; compile/vet/test failures become `failed` with `check_failed`. Execution timeout becomes `timed_out` / `execution_timeout`. Oversized source/output and memory exhaustion are student failures with their respective `source_size_limit`, `output_limit_exceeded`, and `memory_limit_exceeded` codes. Missing/private/unavailable repositories produce `system_error` / `repository_unavailable`. Transient DNS, clone-timeout, Docker, and worker failures can receive one retry after a 10-second delay; the first grading-run record remains in history. There are at most two runs per submission.

Run identity is included in each serialized job. Duplicate deliveries and late results from older workers cannot claim or overwrite a newer run. Normal completion, exceptions, and retries remove the containers and volume in `finally`; worker failure also attempts cleanup. Each container has a lifetime bound, so a killed worker cannot leave student code running indefinitely. The scheduler checks for abandoned running records after 180 seconds, closes them with `grading_abandoned`, and dispatches an eligible retry. It also sweeps expired resources carrying CourseCI runner labels. If Docker is unreachable, cleanup is retried by the next scheduled recovery after it becomes available.

Manual recovery and worker failure inspection:

```bash
docker compose --profile grading exec grading-worker php artisan grading:recover
docker compose --profile grading exec grading-worker php artisan queue:failed
```

Security review for this local MVP: the HTTP API and student containers have no Docker control access; only the trusted worker and scheduler mount the Docker socket. That socket grants daemon-level privileges, so those services and the application code running in them must be trusted. Use an isolated grading host/VM and complete a deployment-specific kernel, Docker, patching, network, and operational review before non-local use. The current container restrictions are not a claim of hardened public multitenant hosting.

Run the controlled Docker integration suite (pass, compile failure, test failure, timeout, excessive output, and API → database queue → real Go checks → API feedback). This uses the dedicated test database and does not require publishing fixture repositories:

```bash
docker compose --profile grading build runner-image grading-worker
docker compose --profile grading run --rm --no-deps -e APP_ENV=testing -e DB_DATABASE=courseci_test -e GRADING_INTEGRATION=1 grading-worker php artisan test --compact tests/Feature/Grading/DockerGradingIntegrationTest.php
```

Add `-e GRADING_NETWORK_INTEGRATION=1` to include the optional real HTTPS clone of the official Go examples repository, with a deliberately tiny source limit; no code from that repository is executed. Regular backend tests keep Docker execution disabled and skip this integration group. Docker Desktop/Engine must support Linux tmpfs volumes and the default seccomp profile. The Docker socket defaults to `/var/run/docker.sock`; set `COURSECI_DOCKER_SOCKET` in the root environment if your runtime uses a different socket path.

## Manual Phase 8 walkthrough

Import `postman/CourseCI.grading-scenario.postman_collection.json` and `postman/CourseCI.grading-scenario.local.postman_environment.json`. Select **CourseCI Phase 8 - Local Grading**, then run only the **01 - Full scenario** folder. The worker and scheduler must be running:

```bash
docker compose --profile grading up --build -d
```

The scenario defaults to the public `https://github.com/google/uuid` repository and expects `passed`. You can set `repository_url` to your own public Go module. It must have a root `go.mod` and standard-library or vendored dependencies. For deliberately broken repositories, set `expected_status` to `failed`, `timed_out`, or `system_error` as appropriate.

The 30 prepared requests log in the seeded teacher, register a unique student, obtain both bearer tokens, create a course, enroll the student, create an assignment, submit the repository, wait for real grading, retry the original request, resubmit as attempt two, and test access control, unsafe URLs, locked fields, and deadlines. IDs and tokens are saved automatically in the selected environment. Polling repeats every two seconds in Collection Runner, with a six-minute cap. When sending requests individually, repeat the polling GET manually until the status is terminal.

The main route sequence, relative to `http://localhost:8000/api/v1`, is:

| Action | Request | Identity | Expected |
| --- | --- | --- | --- |
| Teacher login | `POST /auth/tokens` | Public | 201; saves `teacher_token` |
| Student registration | `POST /auth/register` | Public | 201; role student |
| Student login | `POST /auth/tokens` | Public | 201; saves `student_token` |
| Check identity | `GET /user` | Student | 200 |
| Create course | `POST /courses` | Teacher | 201; saves `course_id` |
| Enroll by email | `POST /courses/{course}/enrollments` | Teacher | 201; saves `enrollment_id` |
| Create open assignment | `POST /courses/{course}/assignments` | Teacher | 201; saves `assignment_id` |
| View assignments | `GET /courses/{course}/assignments` | Student | 200 |
| Submit repository | `POST /courses/{course}/assignments/{assignment}/submissions` | Student | 201; saves `submission_id` |
| Poll grading | `GET /courses/{course}/assignments/{assignment}/submissions/{submission}` | Student | 200; queued → running → passed |
| Inspect attempts | `GET /courses/{course}/assignments/{assignment}/submissions` | Teacher or student | 200; role-filtered history |
| Resubmit with new UUID | Same submission POST | Student | 201; attempt two |

Every JSON request sends `Accept: application/json` and `Content-Type: application/json`. Protected requests use `Authorization: Bearer <teacher_token>` or `<student_token>`. Submission POSTs also need an `Idempotency-Key` UUID. The same UUID and URL return the original attempt with 200; a different URL with the same UUID returns 409. Use a fresh UUID after changing code and pushing another commit.

The prepared bodies use teacher `teacher@example.com` / `password`, student password `password123`, and a newly generated student email for each run. The assignment has `max_score: 100`, `opens_at: null`, and `due_at: null`, so it is immediately open. Successful grading returns three passed checks, a recorded commit SHA, bounded output, and `grade: null` until a teacher assigns an academic grade through the Phase 9 API.

The scenario leaves its course, enrollment, assignment, tokens, and results available for inspection. When finished, run the **02 - Optional cleanup** folder; it removes that enrollment, archives that assignment/course, and revokes the scenario's tokens. This dedicated scenario runs with the real worker enabled; the older API-contract collection uses demonstration repository URLs and should still be run with grading services stopped.

## Grades and gradebook API (Phase 9)

All routes use `/api/v1` and accept the existing bearer token or SPA session. Course/item/grade IDs in a nested route must belong together; mismatches return `404`. Authentication failures return `401`, denied access returns `403`, and validation failures return `422` with field errors.

| Route | Access and behavior |
| --- | --- |
| `GET /courses/{course}/grade-items` | Owner or enrolled student; lists manual and programming items, 15 per page. `status=active` (default), `archived`, or `all`. |
| `GET /courses/{course}/grade-items/{grade_item}` | Owner or enrolled student; includes archived items. `assignment_id` is null for manual items. |
| `POST /courses/{course}/grade-items` | Owner of an active course creates a manual item; requires `title` and `max_score`, accepts nullable `description`; returns `201`. |
| `PATCH /courses/{course}/grade-items/{grade_item}` | Owner updates an active manual item. Maximum is locked after its first grade; text stays editable. |
| `DELETE /courses/{course}/grade-items/{grade_item}` | Owner archives a manual item idempotently; returns `204` and preserves grades. |
| `POST /courses/{course}/grade-items/{grade_item}/grades` | Owner assigns a final grade; returns `201`. |
| `PATCH /courses/{course}/grade-items/{grade_item}/grades/{grade}` | Owner adjusts score, feedback, or selected submission; returns `200`. |
| `GET /courses/{course}/grade-items/{grade_item}/grades/{grade}` | Owner or graded student; own-grade access survives enrollment removal and archiving. |
| `GET /courses/{course}/gradebook` | Owner only; paginated enrolled students, ordered by name and ID. |
| `GET /courses/{course}/gradebook/{student}` | Owner only; one currently enrolled student. |
| `GET /courses/{course}/progress` | Currently enrolled student; own grades and semester progress, including for archived courses. |

Manual items use the same positive maximum-score and text limits as assignments. Edit/archive programming items through the assignment API; trying to change them through manual-item endpoints returns `422`.

To assign a programming grade, use the assignment response's `grade_item_id` and a finished submission ID:

```json
{
  "student_id": 7,
  "submission_id": 12,
  "score": "85.50",
  "feedback": "Good implementation; review edge cases."
}
```

For a manual item, omit `submission_id` (or use null). Scores range from `0` through the item's maximum, with at most two decimals. Feedback is optional, nullable, and limited to 10,000 characters. A programming submission must belong to this student and assignment and have a terminal status: `passed`, `failed`, `timed_out`, or `system_error`. Queued/running attempts cannot be graded. Technical checks never assign a numeric grade or apply an automatic penalty.

There is one final grade per student/item. A duplicate POST returns `422`; PATCH the existing grade to adjust it. Students must currently be enrolled for grading writes. Archived courses/items reject grading writes. Updates preserve omitted fields and allow clearing feedback with null. The server records the current `grader_id` and UTC `graded_at`; clients cannot supply audit fields or change a grade's student/item identity. The MVP stores the current grading decision rather than a separate revision log. Writes validate mutable state under database locks and commit atomically. A later submission preserves the final grade until the teacher selects another attempt or adjusts its score.

Gradebook/progress responses contain a `student` summary, `items`, and `progress`. Each item contains `grade_item`, nullable `grade`, `state`, nullable `latest_submission_id` and `technical_status`, and `is_late`. A final grade may reference an earlier attempt while the latest technical status describes a newer one. Archived items remain in the response for history but contribute to none of the progress totals.

| Progress field | Calculation over active items |
| --- | --- |
| `earned_score` | Sum of final grades; missing/ungraded work contributes no earned points. |
| `graded_max_score` | Sum of maxima for items with a final grade. |
| `total_max_score` | Sum of all item maxima, including future and ungraded work. |
| `graded_count`, `total_count` | Number of graded items and all active items. |
| `average_percent` | `earned_score / graded_max_score * 100`; null before the first grade. |
| `semester_percent` | `earned_score / total_max_score * 100`; zero when there are no active items. |

Scores/totals are decimal strings and are summed as integer cents. Percentages are numbers rounded to two decimals. Zero is a real grade and counts in the graded-work average. For example, grades of 80/100 and 22.50/30 give 102.50/130 and 78.85% for both percentages. Adding an ungraded item lowers semester progress but does not change the graded-work average.

States follow this precedence: `graded`; `archived` for archived ungraded items; `ungraded` for manual items without a grade; `grading` for queued/running attempts; `awaiting_review` for any finished attempt without a final grade; otherwise `upcoming`, `missing` after the deadline, `due_soon` within 48 hours, or `open`. `is_late` compares the latest attempt with the current deadline, without changing its score. New submissions after the deadline are still rejected; the flag also describes historical attempts after a teacher edits a deadline.

## Manual Phase 9 walkthrough

Start the API and real grading services:

```bash
docker compose --profile grading up --build -d
```

Import `postman/CourseCI.gradebook-scenario.postman_collection.json` and `postman/CourseCI.gradebook-scenario.local.postman_environment.json`. Select **CourseCI Phase 9 - Local Gradebook** and run **01 - Full scenario**. The default repository is the public `google/uuid` Go module; the worker performs actual cloning, build, vet, and test. The setup uses the seeded teacher, creates a fresh student/course, and saves tokens/IDs automatically. Polling repeats every two seconds, capped at six minutes per attempt.

The 32 prepared requests cover this sequence:

1. Log in, create a student and course, enroll the student, create a 100-point assignment, submit, and wait for the first finished attempt.
2. Assign 80/100 through the programming grade endpoint; create a 30-point manual midterm and assign 22.50/30. Student progress must show 102.50 points and 78.85%.
3. Inspect the owner's course/student gradebooks. Verify students cannot see the whole gradebook or assign grades; reject duplicate grades, excessive scores, excessive decimal precision, and changing a graded manual item's maximum.
4. Adjust the programming score to 90. Progress becomes 112.50/130 and 86.54%.
5. Submit and grade a second real attempt. The existing final grade remains 90 and references attempt one until the teacher explicitly selects attempt two and assigns 95.
6. Archive the manual item. Its 22.50 grade stays readable in history; active progress becomes 95/100 and 95%. Archived-item grading writes return `403`.

Use `Accept: application/json` and the appropriate teacher/student bearer token when sending requests individually. The scenario leaves its data and tokens available for inspection; run **02 - Optional cleanup** afterward to remove enrollment, archive the assignment/course, and revoke those tokens. Each full run creates fresh demo records.

Run automated Step 9 checks against the dedicated test database:

```bash
docker compose exec -e APP_ENV=testing -e DB_DATABASE=courseci_test backend php artisan test --compact tests/Feature/Api/V1/GradeControllerTest.php tests/Feature/Api/V1/GradeItemControllerTest.php tests/Feature/Api/V1/GradebookControllerTest.php tests/Feature/Policies/GradePolicyTest.php tests/Feature/Policies/GradeItemPolicyTest.php tests/Feature/Policies/CoursePolicyTest.php
```

The interactive OpenAPI page is `http://localhost:8000/docs/api`; the tracked contract is `backend/docs/openapi.json`, also served at `/docs/api.json`.

## Backend acceptance and operations (Phase 10)

The backend contract for Vue and Kotlin is `backend/docs/openapi.json` (API version 1.0.0), served at `/docs/api.json` with an interactive page at `/docs/api`. Responses use a `data` envelope, paginated lists include `links` and `meta`, decimal scores/totals are strings, percentages are numbers, and dates are UTC ISO timestamps. Use the same course/item/assignment IDs supplied by API responses; IDs for programming assignments and their journal grade items differ.

For Android, create a named mobile token with `POST /api/v1/auth/tokens`, store its `data.token`, send `Authorization: Bearer <token>`, and revoke it through `DELETE /api/v1/auth/tokens/current`. For Vue, use credentialed requests, first fetch `/sanctum/csrf-cookie`, then send the decoded `XSRF-TOKEN` value in `X-XSRF-TOKEN` for session login and subsequent state-changing requests. Configure the frontend origin in CORS and Sanctum stateful domains. Public registration creates students only; create teachers with `php artisan courseci:create-teacher --help` for the command's available options.

Submission POSTs are limited to **10 per minute and 60 per hour per authenticated student**, shared across assignments. Invalid requests and idempotent retries count too. A `429` response preserves `Retry-After`; clients must wait that many seconds and retry the same intended submission using its original UUID key. Poll submission detail about every two seconds while queued/running; stop at terminal status. Avoid blindly creating a new key when retrying a network failure. Technical checks and final grades are separate: a passed check is not an academic score, and later attempts do not erase a final grade.

API exception responses expose only `message` and, for validation errors, `errors`, even when local debug is enabled. A missing resource returns `Not Found`; unexpected failures return `Server Error` while server logs retain the diagnostic. Treat repository output and teacher/student text as untrusted text in client UIs; display it as text rather than HTML. Runner output replaces invalid UTF-8 and NUL bytes before storage, within the existing byte limits.

Important runtime settings:

| Setting | Purpose |
| --- | --- |
| Root `COURSECI_API_PORT`, `COURSECI_DB_HOST_PORT` | Host ports (8000 and 5433 by default). |
| Root `COURSECI_DB_DATABASE`, `COURSECI_DB_USERNAME`, `COURSECI_DB_PASSWORD` | Compose database settings; defaults are local demonstration values. |
| Root `COURSECI_DOCKER_SOCKET` | Docker socket mounted only into trusted grading services. |
| Backend `APP_KEY`, `APP_ENV`, `APP_DEBUG`, `APP_URL` | Application identity and URL; a persistent deployment must supply a stable shared application key, disable debug, and use its actual URL. The local entrypoint generates a key if absent. |
| Backend `DB_*`, `QUEUE_CONNECTION=database`, `CACHE_STORE=database`, `SESSION_DRIVER=database` | Shared PostgreSQL data, durable jobs, rate limits, sessions, and queue-restart signals. Keep `DB_QUEUE_CONNECTION` unset so queue writes share the submission transaction. |
| Backend `DB_QUEUE_RETRY_AFTER=180` | Reservation timeout; keep above the job's 150-second timeout. |
| Backend `GRADING_ENABLED`, `GRADING_IMAGE`, `GRADING_DOCKER_BINARY` | Execution is disabled in the web API and enabled only in the trusted worker/scheduler; runner image defaults to the pinned Go image. |
| Backend `FRONTEND_URL`, `SANCTUM_STATEFUL_DOMAINS`, `CORS_ALLOWED_ORIGINS`, `SESSION_DOMAIN`, `SESSION_SECURE_COOKIE` | SPA origin and cookie configuration. Use secure cookies with HTTPS outside local development. |

Docker Compose supplies its database and local URL settings to containers, overriding backend file values. Keep real environment files private. The Compose setup is for local acceptance; deployment still needs the isolated grading host and operational security review described in Phase 8. Vue/API sessions will be invalidated if the application key changes during a container rebuild.

Every container entrypoint runs additive `migrate --force`; existing database volumes are preserved. Inspect migrations or apply them explicitly:

```bash
docker compose exec backend php artisan migrate:status
docker compose exec backend php artisan migrate --force
```

Use backups before deployment migrations. Never run `migrate:fresh`, `db:wipe`, or remove the PostgreSQL volume against application data. The test commands below explicitly use `courseci_test`. Concurrency tests require a database name ending in `_test`, use committed fixtures, and exercise separate PHP/database processes against actual PostgreSQL row locks.

After application/image changes, rebuild and restart the API, worker, and scheduler so long-lived queue processes load the new code:

```bash
docker compose --profile grading up --build -d --wait
docker compose exec grading-worker php artisan queue:restart
docker compose --profile grading logs --tail=100 grading-worker grading-scheduler
```

`queue:restart` asks a worker to finish its current job and exit; Compose's restart policy starts a fresh worker. The 160-second shutdown grace period allows an ordinary 150-second job timeout to complete. A lost reservation before claiming a grading run now closes that queued run with `worker_failed` and dispatches the one permitted retry; running-job loss is covered by failure callbacks and scheduled stale recovery. Domain results and retry jobs commit atomically. Duplicate deliveries execute the runner once, and stale results cannot overwrite newer runs.

Inspect failed jobs with `queue:failed`. A failed queue message and the current submission status are different: the domain may already have queued its second run. Inspect the submission's grading history before considering `queue:retry <uuid>`. Replaying an old queue message cannot reset a terminal run or create a third run; a student's new intended attempt uses a new submission UUID. Do not blindly retry all failed jobs. If the second infrastructure attempt also fails, correct the infrastructure and submit a new intended attempt while the assignment is open. Manual recovery is `grading:recover` in the trusted worker; the scheduler normally runs it every minute.

Troubleshooting:

| Symptom | Check |
| --- | --- |
| Submission stays queued | Worker is running on database connection / `grading` queue; its DB settings match the API; inspect worker logs. |
| Submission stays running after a crash | Scheduler is running; recovery applies after 180 seconds and may need another minute. |
| `runner_unavailable` | Execution ran in a process with grading disabled; use the trusted worker profile. |
| `repository_unavailable` | Supported public repository exists, needs no credentials, and does not redirect; redirects/submodules are disabled. |
| Build/dependency errors | Root `go.mod`, standard-library or vendored dependencies, Linux-compatible Go code, and fixed `go build/vet/test ./...` checks. |
| `docker_unavailable` / `cleanup_failed` | Docker daemon/socket/image availability; inspect trusted-service logs and run recovery after restoring Docker. |
| `429` | Wait for `Retry-After`; reuse the original key for a network retry. |
| `401` after rebuild | Log in again; ensure stable `APP_KEY` and shared sessions in persistent environments. |
| SPA `419` or cookie errors | CSRF cookie/header, credentialed fetch, allowed origins, stateful domains, and cookie domain/HTTPS settings. |
| Test DB connection errors | PostgreSQL is healthy; use `DB_DATABASE=courseci_test` inside Compose; host PostgreSQL port is 5433. |

Run backend acceptance checks sequentially because they share the dedicated test database:

```bash
docker compose exec -e APP_ENV=testing -e DB_DATABASE=courseci_test backend php artisan test --compact
docker compose --profile grading run --rm --no-deps -e APP_ENV=testing -e DB_DATABASE=courseci_test -e GRADING_INTEGRATION=1 -e GRADING_NETWORK_INTEGRATION=1 grading-worker php artisan test --compact tests/Feature/Grading/DockerGradingIntegrationTest.php
docker compose exec backend php artisan scramble:analyze --no-interaction
docker compose exec backend composer audit --locked --no-interaction
```

The regular suite includes the full teacher-to-student HTTP workflow with a real database queue, list/gradebook query budgets, simultaneous idempotent/distinct submissions, simultaneous grade creation, duplicate job delivery, archive races, worker restart, failed reservations, and partial-failure rollback. The opt-in Docker suite executes controlled pass/compile-fail/test-fail/timeout/output-limit Go fixtures, validates isolation and cleanup, processes a serialized database job, and verifies real HTTPS cloning with a deliberately tiny source limit. No separate static-analysis tool is configured; Pint and the PHP test runner provide the configured code checks.

For manual MVP acceptance, run the **01 - Full scenario** folder of the Phase 9 Postman collection described above. It covers the requirements workflow using a real public repository and Docker worker. Confirm that teachers can inspect and adjust the final grade, students see only their own results/progress, second attempts preserve prior grading decisions, archived items retain history, and forbidden operations fail. Keep its optional cleanup folder until inspection is complete. Backend acceptance requires user confirmation; Vue and Android network integration remain separate phases.

## Vue frontend

The Vue 3 + TypeScript frontend now provides teacher and student workflows with Pinia, Vue Router, and Sanctum browser sessions. Start it with the grading services:

```bash
docker compose --profile grading up --build -d frontend grading-worker grading-scheduler
```

Open **http://localhost:5184**. Use the seeded teacher account above, or register a student and enroll them from the teacher’s course page. `COURSECI_WEB_PORT` changes the host port and configures matching session origins. CourseCI uses 5184 by default to avoid conflicts with other local development services.

See `frontend/README.md` for the full walkthrough, native development, production-build requirements, and automated browser acceptance tests. The frontend browser tests create and archive their own demonstration course and run real Go grading.

## Stop

```bash
docker compose --profile grading down
```
