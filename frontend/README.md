# CourseCI web

A Vue 3 + TypeScript application with Vue Router, Pinia, and Vite. It connects to the Laravel API using Sanctum browser sessions. Teachers manage classrooms, assignments, enrollments, submissions, final grades, and manual assessments. Students submit repositories, follow Go check results, and see their feedback and semester progress.

## Run with Docker

From the repository root:

```bash
docker compose --profile grading up --build -d frontend grading-worker grading-scheduler
```

Open **http://localhost:5184**. Port 5184 keeps CourseCI separate from other local development services. Override the host port with `COURSECI_WEB_PORT` in the root environment; Compose also configures the corresponding backend session and CORS origins. The frontend is bound to loopback. The backend remains at http://localhost:8000.

Use the seeded teacher account, **teacher@example.com / password**, if demonstration data has already been seeded. Public registration creates student accounts. A teacher can enroll a registered student using their email. Real repository checks require the grading worker and scheduler.

The development container installs its own Linux dependencies; host `node_modules` is never copied into the image. Source, public assets, and the HTML entry are mounted read-only into the container for hot reload. Changes to package files or Vite configuration require rebuilding the frontend image.

## Run natively

Use Node 24.12+ (or Node 22.18+) and npm:

```bash
cd frontend
npm ci
npm run dev -- --port 5184
```

The development proxy forwards `/api` and `/sanctum` to `http://127.0.0.1:8000`. Override `VITE_API_PROXY_TARGET` in `.env.local` if needed. Use `localhost` consistently for browser sessions rather than switching between hostnames.

## Verify

```bash
# Type checking and production bundle
docker compose exec frontend npm run build

# Oxlint and ESLint
docker compose exec frontend npm run lint

# Real browser workflow; requires the grading services above
docker compose --profile testing run --build --rm --no-deps frontend-tests
```

The browser test uses isolated teacher/student browser contexts and the real application database. It creates uniquely named test records, submits the public `google/uuid` Go repository twice, waits for real Docker grading, assigns final and manual grades, checks progress, validates permissions and locked fields, exercises mobile navigation, and checks sign-out. Its test course is archived at the end, including on failure once its ID is known. Previously failed courses bearing the exact test prefix and description are also archived; ordinary application records are left alone. Test student accounts and their archived history remain available. Run this against a local development database, not a production deployment.

Browser screenshots are written to `frontend/test-results/` (gitignored). The browser runtime is installed only in the optional test image; it adds no application dependency.

With native Node, the corresponding checks are `npm run build` and `npm run lint`. Format source using `npm run format`.

## Manual walkthrough

1. Sign in as the teacher. Create a course and an open assignment with a maximum score of 100.
2. Register a student in another browser profile or private window. A newly registered student initially has no courses.
3. As the teacher, open the course’s **Students** tab and enroll that student by email.
4. As the student, open the course and assignment. Submit a public Go repository, such as `https://github.com/google/uuid`. The root must contain `go.mod`; dependencies must be standard-library or vendored.
5. Follow the attempt as it moves through queued/running to its result. Open the attempt to inspect checks, output, commit, and retry history.
6. As the teacher, open the attempt and select **Review & grade**. Assign a score and feedback. You can also grade from the course’s **Gradebook**.
7. Add a manual assessment to the gradebook and assign a grade. Check the student’s **My progress** tab: semester progress includes all active assessment maxima, while the graded average includes only graded work.
8. Submit a second student attempt. The existing final grade stays in place until the teacher adjusts it. Refresh the assignment to retrieve updated grades.
9. Try a narrow viewport: navigation collapses into a menu, cards stack, and wide gradebooks scroll within their panel. Dialogs support keyboard focus, Escape, and explicit cancellation.
10. Archive the test course. Its history remains visible through the archived-course filter, while new submissions and grading writes are disabled.

## Client behavior

- Session cookies stay in the browser; no bearer token or password is stored in local storage.
- The client initializes the CSRF cookie and sends `X-XSRF-TOKEN` on state-changing requests. An expired CSRF token is refreshed once; expired authentication returns to sign-in.
- Each intended repository submission gets a UUID. Network retries reuse the original key and URL. A successful submission releases that key for a future attempt.
- Pending results poll every two seconds, slowing while the tab is hidden. Polling stops on terminal status, repeated connection errors, or leaving the view. Refresh provides a recovery action.
- Validation messages stay with the active form. Submission throttling respects `Retry-After` and shows a countdown.
- Scores are displayed from backend values; the backend owns final grades, progress calculations, score limits, scheduling, and authorization.
- Output, descriptions, and feedback are rendered as text, never injected as HTML.
- Historical submissions remain accessible from an assignment bookmark after enrollment removal, when the API permits access to the student’s own history.

## Production build

`npm run build` writes `dist/`. Configure the web server to fall back to `index.html` for Vue routes and proxy `/api` and `/sanctum` to Laravel on the same origin. Alternatively, set `VITE_API_BASE_URL` at build time and configure the backend’s trusted SPA origins, cookies, and HTTPS accordingly. The Compose frontend service uses Vite for local development; it is not a production web-server configuration.

The palette, spacing, responsive behavior, and shared component styles live in `src/style.css`. Google Fonts supplies DM Sans and Manrope, with system-font fallbacks when unavailable. Views are lazy-loaded by route; shared typed API contracts are in `src/lib/types.ts`.
