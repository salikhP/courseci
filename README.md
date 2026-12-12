# CourseCI

**A classroom workspace for programming courses, repository submissions, and feedback.**

CourseCI brings course management and code checks into one place. Teachers organize assignments, enroll students, review submissions, and record grades. Students submit a public Git repository, follow automated Go checks, and track their progress through the course.

[Web application](https://courseci.pernebek.com) · [Frontend guide](frontend/README.md) · [Deployment guide](deploy/README.md) · [Android](android/README.md)

![Teacher dashboard showing courses, assignment counts, and student enrollments](docs/screenshots/teacher-dashboard.png)

## What you can do

| Teachers | Students |
| --- | --- |
| Create courses and enroll registered students by email | Access enrolled courses and assignment briefs |
| Publish assignments with opening dates, deadlines, and maximum scores | Submit public Go repositories and make additional attempts |
| Inspect check results, execution output, and submission history | Follow submission status and inspect build and test feedback |
| Assign and adjust final grades with written feedback | Read teacher feedback, grades, and course progress |
| Maintain a gradebook with assignments and manual assessments | Revisit earlier attempts and their results |
| Archive courses and assignments while preserving history | Use the responsive interface on desktop and phone |

Automated checks provide technical feedback. **Teachers decide the final grade**; passing a check does not assign points automatically.

## From repository to feedback

1. A student submits a public GitHub, GitLab, or Bitbucket repository URL.
2. The API records the attempt and queues a grading job in PostgreSQL.
3. A trusted worker clones the repository into a private workspace and runs `go build ./...`, `go vet ./...`, and `go test ./...` in temporary Docker containers.
4. The student and teacher can inspect the result, checked commit, output, and attempt history.
5. The teacher reviews the work and records a score and feedback in the gradebook.

Submitted projects need a `go.mod` at the repository root. Dependencies must be standard-library or vendored: code execution has no network access. Containers run as a non-root user with resource limits, a read-only root filesystem, and dropped capabilities. The worker cleans up temporary containers and workspaces after each run; the web API has no Docker socket access.

## Inside the application

### Repository submissions

Assignment instructions, submission controls, check requirements, and attempt history share one view.

![Student assignment with a repository submission and passing check result](docs/screenshots/student-submission.png)

### Course gradebook

Teachers review assignment scores and manual assessments together, with course progress visible alongside each student.

![Teacher gradebook showing assignment scores, manual assessments, and student progress](docs/screenshots/teacher-gradebook.png)

## Stack and repository

| Part | Technology | Location |
| --- | --- | --- |
| Web frontend | Vue 3, TypeScript, Pinia, Vue Router, Vite | [`frontend/`](frontend/) |
| API | Laravel 13, PHP 8.5, Sanctum | [`backend/`](backend/) |
| Persistence and queues | PostgreSQL; database-backed jobs, sessions, and cache | [`docker-compose.yaml`](docker-compose.yaml) |
| Go checks | Docker runner controlled by a separate worker | [`docker/grading/`](docker/grading/) |
| Android application | Kotlin, Jetpack Compose, Room, Retrofit, WorkManager | [`android/`](android/) |
| Production deployment | Kubernetes, Kustomize, Flux, NGINX, Docker Compose | [`deploy/`](deploy/) |
| API examples | Postman collections and local environments | [`postman/`](postman/) |

The versioned REST API supports browser sessions and bearer tokens for mobile clients. Authorization separates teacher and student access to courses, submissions, and grades.

## Run locally

Install Docker with Docker Compose v2, then run from the repository root:

```bash
docker compose --profile grading up --build -d

# Optional: populate a new local database with demonstration data.
docker compose exec backend php artisan db:seed --force
```

This starts the frontend, API, PostgreSQL, grading worker, and scheduler, and builds the Go runner image. Local defaults work without a separate environment archive; use [`.env.example`](.env.example) to customize ports and database settings. Seed demonstration data only on a local development database.

| Resource | Local address |
| --- | --- |
| Web application | [localhost:5184](http://localhost:5184) |
| REST API | [localhost:8000/api/v1](http://localhost:8000/api/v1) |
| API documentation | [localhost:8000/docs/api](http://localhost:8000/docs/api) |
| OpenAPI specification | [localhost:8000/docs/api.json](http://localhost:8000/docs/api.json) |

With demonstration data seeded, sign in as `teacher@example.com` with password `password`. Register a student in a separate browser session, then enroll that student from the teacher's course page.

See the [frontend guide](frontend/README.md) for native development, browser tests, and a complete interface walkthrough. For backend tests against the dedicated local test database:

```bash
docker compose exec -e APP_ENV=testing -e DB_DATABASE=courseci_test \
  backend php artisan test --compact
```

Stop the local services with `docker compose --profile grading down`.

## Deployment

The repository includes production images and manifests for a Kubernetes deployment managed by Flux. The API and frontend run as separate services behind a shared Gateway API route. PostgreSQL uses a persistent volume, and a migration Job completes before the application rollout.

Grading runs outside Kubernetes through Docker Compose on the homelab host. Only the trusted grading services control Docker; the API queues work through PostgreSQL.

The homelab setup uses a reverse SSH tunnel to a public VPS, where NGINX terminates HTTPS. The frontend and API share a domain, with the API available under `/api/v1` for web and mobile clients.

The [deployment guide](deploy/README.md) covers image releases, Kubernetes storage, secrets, database TLS, grading services, VPS routing, certificates, and backups. Production configuration is separate from the local Compose environment.

## Android

The native Android app gives students access to courses, repository submissions, check results, grades, and feedback. Guests and students can keep study notes offline, and previously loaded coursework remains available without a connection.

The app connects to the deployed API by default. Open `android/` in Android Studio and run it on an emulator or device. See the [Android guide](android/README.md) for setup and configuration.

| Courses | Check results | Grades |
| --- | --- | --- |
| ![Android courses](android/docs/screenshots/02-courses.png) | ![Android check results](android/docs/screenshots/05-feedback.png) | ![Android grades](android/docs/screenshots/06-grades.png) |
