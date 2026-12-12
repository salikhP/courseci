# CourseCI for Android

**Your programming coursework, submissions, and feedback in one place.**

CourseCI helps students follow their courses, submit Go projects, review automated checks, and track teacher feedback. A built-in study notebook keeps notes available offline, even without an account.

[Web application](https://courseci.pernebek.com) · [REST API](https://courseci.pernebek.com/api/v1) · [Project overview](../README.md)

## Features

| Guests | Students |
| --- | --- |
| Create, read, edit, and delete study notes | Register, sign in, and view their profile |
| Use the notebook offline | Browse enrolled courses and assignment instructions |
| Keep notes between app launches | Submit public Go repositories and review earlier attempts |
| | Inspect build, vet, and test results, checked commits, and execution output |
| | Read assignment grades, manual assessments, and teacher feedback |
| | Reopen previously loaded coursework offline |
| | Receive notifications when checks finish or grades change |

Teachers manage courses, enrollment, and grading through the web application. Automated checks provide feedback; teachers assign final grades.

## Screenshots

| Sign in | Registration | Courses |
| --- | --- | --- |
| ![Sign in](docs/screenshots/01-login.png) | ![Registration](docs/screenshots/07-register.png) | ![Courses](docs/screenshots/02-courses.png) |

| Course details | Checks running | Check results |
| --- | --- | --- |
| ![Course details](docs/screenshots/03-course-detail.png) | ![Checks running](docs/screenshots/04-grading.png) | ![Check results](docs/screenshots/05-feedback.png) |

| Grades | Study notes | Profile |
| --- | --- | --- |
| ![Grades](docs/screenshots/06-grades.png) | ![Study notes](docs/screenshots/08-notes.png) | ![Profile](docs/screenshots/09-profile.png) |

| Note editor | Offline coursework |
| --- | --- |
| ![Note editor](docs/screenshots/10-note-editor.png) | ![Offline coursework](docs/screenshots/11-offline-cache.png) |

## Run the app

Requires Android Studio, Android SDK 37, and an emulator or device running Android 8.0 (API 26) or newer. Use Android Studio's bundled JDK; Gradle provisions the configured Java 25 daemon toolchain.

1. Clone this repository and open the `android/` folder in Android Studio.
2. Allow Gradle to sync, select your device, and click **Run**.
3. Register a student account, or choose **Continue as guest** to use study notes.
4. Ask your teacher to enroll your registered email in a course, then tap **Refresh**.

The app connects to **`https://courseci.pernebek.com/api/v1/`** by default. You do not need to run a local backend.

To build an APK from the repository root:

```bash
cd android
./gradlew assembleDebug
```

The APK is generated at `app/build/outputs/apk/debug/app-debug.apk`. With a device connected, run `./gradlew installDebug` to install it.

## Submit a project

Open a course, choose an available assignment, paste a public GitHub, GitLab, or Bitbucket repository URL, and submit it. Open the attempt to follow its status and inspect the results.

The repository must contain `go.mod` at its root and use standard-library or vendored dependencies. The runner executes `go build ./...`, `go vet ./...`, and `go test ./...`. Links to folders inside repositories are not supported.

## Offline access and notifications

Study notes work entirely offline and stay on the device. Guest notes and each student's notes are kept separately. Previously loaded courses, assignments, submissions, and grades remain readable without a connection. Creating an account, signing in, refreshing coursework, and submitting projects require internet access.

Coursework refreshes when you visit screens, when you tap **Refresh**, and through background work. Enable notifications in **Profile → Enable notifications** to receive updates about completed checks and teacher grades. Background delivery timing depends on Android's scheduling.

## Development

### Use another backend

Override the API address when building. Include `/api/v1/` and the trailing slash:

```bash
./gradlew installDebug -PcourseciApiBaseUrl=https://your-server.example/api/v1/
```

For a local backend, follow the [repository setup guide](../README.md#run-locally), then use the emulator address:

```bash
./gradlew installDebug -PcourseciApiBaseUrl=http://10.0.2.2:8000/api/v1/
```

For a USB-connected physical device:

```bash
adb reverse tcp:8000 tcp:8000
./gradlew installDebug -PcourseciApiBaseUrl=http://127.0.0.1:8000/api/v1/
```

Sign out before switching servers. Debug builds permit local HTTP for these addresses; release builds require HTTPS. Android 17+ may request local-network access when using a LAN backend.

### Architecture

| Area | Technologies |
| --- | --- |
| Interface | Kotlin, Jetpack Compose, Material 3, Navigation Compose |
| State and application logic | MVVM, ViewModel, StateFlow, Coroutines, repository pattern |
| REST API | Retrofit, OkHttp, Kotlin serialization |
| Local storage | Room for coursework and notes; Android Keystore-backed session encryption |
| Background updates | WorkManager and Android notification channels |

Source code is organized into `ui/`, `domain/`, `data/`, and `background/`. Screens observe local data through Flow; repositories refresh it from the API. Room migrations preserve stored data when the schema changes.

### Checks

```bash
./gradlew assembleDebug testDebugUnitTest lintDebug
./gradlew connectedDebugAndroidTest
```

The second command requires a running emulator or connected device.
