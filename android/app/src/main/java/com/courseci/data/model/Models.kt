package com.courseci.data.model

import java.time.Instant

/** Student-facing domain models, independent from API DTOs and Room entities. */
data class Student(val id: Long, val name: String, val email: String)

data class Course(
    val id: Long,
    val title: String,
    val description: String,
    val teacherName: String,
)

data class Assignment(
    val id: Long,
    val courseId: Long,
    val title: String,
    val description: String,
    val maxScore: Double,
    val opensAt: Instant?,
    val dueAt: Instant?,
    val archived: Boolean = false,
)

/** Mirrors the backend `GradingStatus` enum */
enum class GradingStatus(val label: String) {
    QUEUED("Queued"),
    RUNNING("Running"),
    PASSED("Passed"),
    FAILED("Failed"),
    TIMED_OUT("Timed out"),
    SYSTEM_ERROR("System error");

    val isFinished: Boolean
        get() = this != QUEUED && this != RUNNING
}

/** One automated check of a grading run, e.g. `go build` or `go test` */
data class CheckResult(
    val name: String,
    val command: String,
    val passed: Boolean,
    val output: String,
)

data class Submission(
    val id: Long,
    val assignmentId: Long,
    val studentId: Long,
    val repositoryUrl: String,
    val attemptNumber: Int,
    val status: GradingStatus,
    val submittedAt: Instant,
    val checks: List<CheckResult> = emptyList(),
    val commitSha: String? = null,
    val output: String = "",
    val errorCode: String? = null,
)

/** Final grade assigned by the teacher after reviewing a submission */
data class Grade(
    val assignmentId: Long,
    val studentId: Long,
    val score: Double,
    val feedback: String?,
    val gradedAt: Instant,
)

data class ManualAssessment(val title: String, val maxScore: Double, val grade: Grade?)
