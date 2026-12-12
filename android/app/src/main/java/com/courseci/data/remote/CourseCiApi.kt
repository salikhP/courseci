package com.courseci.data.remote

import kotlinx.serialization.Serializable
import retrofit2.http.*

@Serializable data class Envelope<T>(val data: T)

@Serializable data class Page<T>(val data: List<T>, val meta: PageMeta)

@Serializable data class PageMeta(val last_page: Int)

@Serializable
data class UserDto(
    val id: Long,
    val name: String,
    val email: String = "",
    val role: String = "student",
)

@Serializable data class TokenDto(val token: String, val user: UserDto)

@Serializable
data class LoginBody(
    val email: String,
    val password: String,
    val device_name: String = "CourseCI Android",
)

@Serializable
data class RegisterBody(
    val name: String,
    val email: String,
    val password: String,
    val password_confirmation: String = password,
)

@Serializable
data class CourseDto(
    val id: Long,
    val title: String,
    val description: String? = null,
    val teacher: UserDto,
    val archived_at: String? = null,
)

@Serializable
data class AssignmentDto(
    val id: Long,
    val course_id: Long,
    val title: String,
    val description: String? = null,
    val max_score: String,
    val opens_at: String? = null,
    val due_at: String? = null,
    val archived_at: String? = null,
)

@Serializable
data class GradeDto(val score: String, val feedback: String? = null, val graded_at: String)

@Serializable data class CheckDto(val name: String, val status: String)

@Serializable
data class RunDto(
    val checks: List<CheckDto>? = null,
    val stdout: String? = null,
    val stderr: String? = null,
    val error_code: String? = null,
)

@Serializable
data class SubmissionDto(
    val id: Long,
    val assignment_id: Long,
    val student: UserDto,
    val repository_url: String,
    val attempt_number: Int,
    val status: String,
    val submitted_at: String,
    val commit_sha: String? = null,
    val grading_result: RunDto? = null,
    val grade: GradeDto? = null,
)

@Serializable data class SubmitBody(val repository_url: String)

@Serializable
data class GradeItemDto(
    val id: Long,
    val title: String,
    val max_score: String,
    val assignment_id: Long? = null,
    val archived_at: String? = null,
)

@Serializable data class GradeEntryDto(val grade_item: GradeItemDto, val grade: GradeDto? = null)

@Serializable
data class ProgressDto(
    val earned_score: String,
    val graded_max_score: String,
    val total_max_score: String,
    val graded_count: Int,
    val total_count: Int,
)

@Serializable
data class GradebookDto(
    val student: UserDto,
    val items: List<GradeEntryDto>,
    val progress: ProgressDto,
)

@Serializable
data class CachedAssignmentDto(val assignment: AssignmentDto, val submissions: List<SubmissionDto>)

interface CourseCiApi {
    @POST("auth/tokens") suspend fun login(@Body body: LoginBody): Envelope<TokenDto>

    @POST("auth/register") suspend fun register(@Body body: RegisterBody): Envelope<UserDto>

    @DELETE("auth/tokens/current")
    suspend fun logout(@Header("Authorization") authorization: String)

    @GET("user") suspend fun user(): Envelope<UserDto>

    @GET("courses") suspend fun courses(@Query("page") page: Int = 1): Page<CourseDto>

    @GET("courses/{course}/assignments")
    suspend fun assignments(
        @Path("course") course: Long,
        @Query("page") page: Int = 1,
    ): Page<AssignmentDto>

    @GET("courses/{course}/assignments/{assignment}/submissions")
    suspend fun submissions(
        @Path("course") course: Long,
        @Path("assignment") assignment: Long,
        @Query("page") page: Int = 1,
    ): Page<SubmissionDto>

    @GET("courses/{course}/progress")
    suspend fun progress(@Path("course") course: Long): Envelope<GradebookDto>

    @POST("courses/{course}/assignments/{assignment}/submissions")
    suspend fun submit(
        @Path("course") course: Long,
        @Path("assignment") assignment: Long,
        @Header("Idempotency-Key") key: String,
        @Body body: SubmitBody,
    ): Envelope<SubmissionDto>
}
