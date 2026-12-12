package com.courseci.data.repository

import android.content.Context
import androidx.room.withTransaction
import com.courseci.data.local.*
import com.courseci.data.model.*
import com.courseci.data.remote.*
import com.courseci.domain.CourseProgress
import com.courseci.domain.CourseSummary
import java.time.Instant
import java.util.UUID
import kotlinx.coroutines.*
import kotlinx.coroutines.flow.*
import kotlinx.coroutines.sync.Mutex
import kotlinx.coroutines.sync.withLock

private data class Snapshot(
    val course: CourseDto,
    val gradebook: GradebookDto,
    val assignments: List<CachedAssignmentDto>,
)

class NetworkCourseRepository(
    context: Context,
    private val api: CourseCiApi,
    private val store: SessionStore,
    private val db: CourseCiDatabase,
    private val onUpdate: (String) -> Unit,
    private val watchSubmission: () -> Unit,
) : CourseRepository {
    private val dao = db.coursework()
    private val mutex = Mutex()
    private val pending = context.getSharedPreferences("submission_requests", Context.MODE_PRIVATE)
    private val status = MutableStateFlow(SyncState())
    override val syncState = status.asStateFlow()
    private var lastRefresh = 0L
    private var lastOwner: Long? = null

    @OptIn(ExperimentalCoroutinesApi::class)
    private fun snapshots(owner: Long): Flow<List<Snapshot>> =
        store.session
            .flatMapLatest { session ->
                if (session?.user?.id != owner) flowOf(emptyList())
                else
                    dao.observeCourses(owner).map { rows ->
                        rows.map {
                            Snapshot(
                                apiJson.decodeFromString(it.course.payload),
                                apiJson.decodeFromString(it.course.gradebook),
                                it.assignments.map { row -> apiJson.decodeFromString(row.payload) },
                            )
                        }
                    }
            }
            .flowOn(Dispatchers.IO)

    private fun AssignmentDto.domain() =
        Assignment(
            id,
            course_id,
            title,
            description.orEmpty(),
            max_score.toDouble(),
            opens_at?.let(Instant::parse),
            due_at?.let(Instant::parse),
            archived_at != null,
        )

    private fun CourseDto.domain() = Course(id, title, description.orEmpty(), teacher.name)

    private fun GradeDto.domain(assignment: Long, owner: Long) =
        Grade(assignment, owner, score.toDouble(), feedback, Instant.parse(graded_at))

    private fun SubmissionDto.domain() =
        Submission(
            id,
            assignment_id,
            student.id,
            repository_url,
            attempt_number,
            GradingStatus.valueOf(status.uppercase()),
            Instant.parse(submitted_at),
            grading_result?.checks.orEmpty().map {
                CheckResult(it.name, it.name, it.status == "passed", "")
            },
            commit_sha,
            listOfNotNull(
                    grading_result?.stdout?.takeIf(String::isNotBlank),
                    grading_result?.stderr?.takeIf(String::isNotBlank),
                )
                .joinToString("\n"),
            grading_result?.error_code,
        )

    override fun observeCourses(studentId: Long) =
        snapshots(studentId).map { rows -> rows.map { it.course.domain() } }

    override fun observeCourse(courseId: Long) = ownerFlow { owner ->
        snapshots(owner).map { rows -> rows.find { it.course.id == courseId }?.course?.domain() }
    }

    override fun observeAssignments(courseId: Long) = ownerFlow { owner ->
        snapshots(owner).map { rows ->
            rows
                .find { it.course.id == courseId }
                ?.assignments
                .orEmpty()
                .map { it.assignment.domain() }
        }
    }

    override fun observeAssignment(assignmentId: Long) = ownerFlow { owner ->
        snapshots(owner).map { rows ->
            rows
                .flatMap { it.assignments }
                .find { it.assignment.id == assignmentId }
                ?.assignment
                ?.domain()
        }
    }

    override fun observeSubmissions(studentId: Long) =
        snapshots(studentId).map { rows ->
            rows.flatMap { row -> row.assignments.flatMap { it.submissions }.map { it.domain() } }
        }

    override fun observeGrades(studentId: Long) =
        snapshots(studentId).map { rows ->
            rows
                .flatMap { it.gradebook.items }
                .mapNotNull { item ->
                    item.grade?.let { grade ->
                        item.grade_item.assignment_id?.let { grade.domain(it, studentId) }
                    }
                }
        }

    override fun observeSummaries(studentId: Long) =
        snapshots(studentId).map { rows ->
            rows.associate { row ->
                val p = row.gradebook.progress
                row.course.id to
                    CourseSummary(
                        CourseProgress(
                            p.earned_score.toDouble(),
                            p.graded_max_score.toDouble(),
                            p.total_max_score.toDouble(),
                            p.graded_count,
                            p.total_count,
                        ),
                        row.gradebook.items
                            .filter { it.grade_item.assignment_id == null }
                            .map {
                                ManualAssessment(
                                    it.grade_item.title,
                                    it.grade_item.max_score.toDouble(),
                                    it.grade?.domain(-it.grade_item.id, studentId),
                                )
                            },
                    )
            }
        }

    @OptIn(ExperimentalCoroutinesApi::class)
    private fun <T> ownerFlow(observe: (Long) -> Flow<T>): Flow<T> =
        store.session.filterNotNull().flatMapLatest { observe(it.user.id) }

    override suspend fun refresh(force: Boolean): Boolean =
        mutex.withLock {
            val session = store.session.value ?: return@withLock true
            val now = System.currentTimeMillis()
            if (!force && lastOwner == session.user.id && now - lastRefresh < 15_000)
                return@withLock true
            status.value = status.value.copy(refreshing = true, error = null)
            try {
                val user = api.user().data
                check(user.role == "student") { "This app is for students." }
                val courses = allPages { api.courses(it) }.filter { it.archived_at == null }
                val fresh =
                    courses.map { course ->
                        val assignments =
                            allPages { api.assignments(course.id, it) }
                                .filter { it.archived_at == null }
                        val progress = api.progress(course.id).data
                        Snapshot(
                            course,
                            progress,
                            assignments.map { assignment ->
                                CachedAssignmentDto(
                                    assignment,
                                    allPages { api.submissions(course.id, assignment.id, it) },
                                )
                            },
                        )
                    }
                if (store.session.value?.token != session.token) return@withLock true
                val before = snapshots(session.user.id).first()
                db.withTransaction {
                    val courseRows =
                        fresh.map {
                            CourseEntity(
                                "${user.id}:${it.course.id}",
                                it.course.id,
                                user.id,
                                apiJson.encodeToString(it.course),
                                apiJson.encodeToString(it.gradebook),
                            )
                        }
                    val assignmentRows =
                        fresh.flatMap { row ->
                            row.assignments.map {
                                AssignmentEntity(
                                    "${user.id}:${it.assignment.id}",
                                    it.assignment.id,
                                    user.id,
                                    "${user.id}:${row.course.id}",
                                    apiJson.encodeToString(it),
                                )
                            }
                        }
                    dao.courses(courseRows)
                    dao.assignments(assignmentRows)
                    dao.removeMissingAssignments(user.id, assignmentRows.map { it.key })
                    dao.removeMissingCourses(user.id, courseRows.map { it.key })
                }
                if (!store.updateUser(session.token, user)) return@withLock true
                lastRefresh = now
                lastOwner = user.id
                status.value = SyncState(lastUpdated = Instant.now())
                if (before.isNotEmpty()) {
                    val oldAttempts =
                        before
                            .flatMap { it.assignments }
                            .flatMap { it.submissions }
                            .associateBy { it.id }
                    val finished =
                        fresh
                            .flatMap { it.assignments }
                            .flatMap { it.submissions }
                            .any { next ->
                                oldAttempts[next.id]?.let {
                                    it.status in listOf("queued", "running") &&
                                        next.status !in listOf("queued", "running")
                                } == true
                            }
                    val oldGrades =
                        before
                            .flatMap { it.gradebook.items }
                            .associate { it.grade_item.id to it.grade }
                    val graded =
                        fresh
                            .flatMap { it.gradebook.items }
                            .any { it.grade != null && oldGrades[it.grade_item.id] != it.grade }
                    if (store.session.value?.token == session.token && (finished || graded))
                        onUpdate(
                            if (graded)
                                "Your teacher updated your grades. Open CourseCI to review the feedback."
                            else
                                "Your repository checks have finished. Open CourseCI to review the results."
                        )
                }
                true
            } catch (cancelled: CancellationException) {
                status.value = status.value.copy(refreshing = false)
                throw cancelled
            } catch (error: Exception) {
                status.value = status.value.copy(refreshing = false, error = error.userMessage())
                false
            }
        }

    override suspend fun hasPending(): Boolean {
        val owner = store.session.value?.user?.id ?: return false
        return dao.assignments(owner).any { row ->
            apiJson.decodeFromString<CachedAssignmentDto>(row.payload).submissions.any {
                it.status == "queued" || it.status == "running"
            }
        }
    }

    override suspend fun submit(
        studentId: Long,
        assignmentId: Long,
        repositoryUrl: String,
    ): Submission =
        withContext(Dispatchers.IO) {
            mutex.withLock {
                val session = store.session.value ?: error("Sign in to submit your repository.")
                check(session.user.id == studentId)
                val row =
                    dao.assignments(studentId).firstOrNull { it.id == assignmentId }
                        ?: error("Refresh your assignments before submitting.")
                val cached = apiJson.decodeFromString<CachedAssignmentDto>(row.payload)
                val slot = "$studentId:$assignmentId"
                val saved = pending.getString(slot, null)?.split('\n', limit = 2)
                val key =
                    if (saved?.getOrNull(1) == repositoryUrl) saved[0]
                    else
                        UUID.randomUUID().toString().also {
                            check(pending.edit().putString(slot, "$it\n$repositoryUrl").commit())
                        }
                val response =
                    api.submit(
                            cached.assignment.course_id,
                            assignmentId,
                            key,
                            SubmitBody(repositoryUrl),
                        )
                        .data
                check(store.session.value?.token == session.token) {
                    "Your session changed. Please sign in again."
                }
                dao.assignments(
                    listOf(
                        row.copy(
                            payload =
                                apiJson.encodeToString(
                                    cached.copy(
                                        submissions =
                                            (listOf(response) + cached.submissions).distinctBy {
                                                it.id
                                            }
                                    )
                                )
                        )
                    )
                )
                pending.edit().remove(slot).commit()
                watchSubmission()
                response.domain()
            }
        }
}
