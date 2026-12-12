package com.courseci

import com.courseci.data.model.*
import com.courseci.data.remote.*
import com.courseci.domain.*
import com.courseci.ui.format.formatPercent
import com.courseci.ui.format.formatScore
import java.time.Instant
import kotlinx.coroutines.runBlocking
import okhttp3.MediaType.Companion.toMediaType
import okhttp3.mockwebserver.MockResponse
import okhttp3.mockwebserver.MockWebServer
import org.junit.Assert.*
import org.junit.Test
import retrofit2.Retrofit
import retrofit2.converter.kotlinx.serialization.asConverterFactory

class StudentContractsTest {
    @Test
    fun `grade display preserves the backend two decimal precision`() {
        assertEquals("90.55", 90.55.formatScore())
        assertEquals("0.01", 0.01.formatScore())
        assertEquals("93.6%", 93.6.formatPercent())
    }

    @Test
    fun `authentication serializes required default fields`() {
        val login = apiJson.encodeToString(LoginBody("student@example.test", "password123"))
        val registration =
            apiJson.encodeToString(RegisterBody("Student", "student@example.test", "password123"))
        assertTrue(login.contains("\"device_name\":\"CourseCI Android\""))
        assertTrue(registration.contains("\"password_confirmation\":\"password123\""))
    }

    @Test
    fun `graded work may be resubmitted while open but archives and pending checks block it`() {
        val now = Instant.parse("2026-12-10T10:00:00Z")
        val assignment = Assignment(1, 1, "Exercise", "", 100.0, null, now.plusSeconds(60))
        val grade = Grade(1, 1, 90.0, null, now)
        assertTrue(canSubmit(assignment, null, grade, now))
        assertFalse(canSubmit(assignment.copy(archived = true), null, null, now))
        assertFalse(canSubmit(assignment.copy(dueAt = now.minusSeconds(1)), null, null, now))
        assertFalse(canSubmit(assignment.copy(opensAt = now.plusSeconds(1)), null, null, now))
        val pending =
            Submission(1, 1, 1, "https://github.com/owner/repo", 1, GradingStatus.QUEUED, now)
        assertFalse(canSubmit(assignment, pending, null, now))
    }

    @Test
    fun `registration and repository validation accept ordinary input and reject unsafe URLs`() {
        assertNull(CredentialsValidator.validateEmail("student@example.test"))
        assertNotNull(CredentialsValidator.validateEmail("invalid"))
        assertNotNull(CredentialsValidator.validateNewPassword("short"))
        assertNotNull(CredentialsValidator.validateConfirmation("password", "different"))
        assertNull(RepositoryUrlValidator.validate("https://github.com/owner/repo"))
        listOf(
                "http://github.com/owner/repo",
                "https://github.com/owner/repo/tree/main/work",
                "https://token@github.com/owner/repo",
                "https://127.0.0.1/owner/repo",
            )
            .forEach { assertNotNull(it, RepositoryUrlValidator.validate(it)) }
    }

    @Test
    fun `submission sends backend path and idempotency header and parses a real result`() =
        runBlocking {
            val server = MockWebServer()
            server.enqueue(
                MockResponse()
                    .setHeader("Content-Type", "application/json")
                    .setBody(
                        """{"data":{"id":5,"assignment_id":3,"student":{"id":9,"name":"Student"},"repository_url":"https://github.com/owner/repo","attempt_number":1,"status":"passed","submitted_at":"2026-12-10T10:00:00Z","grading_result":{"checks":[{"name":"go test ./...","status":"passed"}],"stdout":"ok","stderr":null},"grade":null}}"""
                    )
            )
            server.start()
            try {
                val api =
                    Retrofit.Builder()
                        .baseUrl(server.url("/api/v1/"))
                        .addConverterFactory(
                            apiJson.asConverterFactory("application/json".toMediaType())
                        )
                        .build()
                        .create(CourseCiApi::class.java)
                val response =
                    api.submit(
                            2,
                            3,
                            "stable-request-key",
                            SubmitBody("https://github.com/owner/repo"),
                        )
                        .data
                assertEquals("passed", response.status)
                assertNull(response.grade)
                assertEquals("ok", response.grading_result?.stdout)
                val request = server.takeRequest()
                assertEquals("/api/v1/courses/2/assignments/3/submissions", request.path)
                assertEquals("stable-request-key", request.getHeader("Idempotency-Key"))
                assertEquals(
                    """{"repository_url":"https://github.com/owner/repo"}""",
                    request.body.readUtf8(),
                )
            } finally {
                server.shutdown()
            }
        }
}
