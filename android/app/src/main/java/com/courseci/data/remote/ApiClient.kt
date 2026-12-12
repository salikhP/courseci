package com.courseci.data.remote

import com.courseci.BuildConfig
import com.courseci.data.local.SessionStore
import java.io.IOException
import java.util.concurrent.TimeUnit
import kotlinx.coroutines.CancellationException
import kotlinx.serialization.json.*
import okhttp3.MediaType.Companion.toMediaType
import okhttp3.OkHttpClient
import retrofit2.HttpException
import retrofit2.Retrofit
import retrofit2.converter.kotlinx.serialization.asConverterFactory

val apiJson = Json {
    ignoreUnknownKeys = true
    coerceInputValues = true
    encodeDefaults = true
}

fun createApi(session: SessionStore, baseUrl: String = BuildConfig.API_BASE_URL): CourseCiApi {
    val client =
        OkHttpClient.Builder()
            .callTimeout(25, TimeUnit.SECONDS)
            .followRedirects(false)
            .followSslRedirects(false)
            .addInterceptor { chain ->
                val original = chain.request()
                val token = session.session.value?.token
                val public =
                    original.url.encodedPath.endsWith("/auth/tokens") ||
                        original.url.encodedPath.endsWith("/auth/register")
                val request =
                    original
                        .newBuilder()
                        .header("Accept", "application/json")
                        .apply {
                            if (
                                !public && token != null && original.header("Authorization") == null
                            )
                                header("Authorization", "Bearer $token")
                        }
                        .build()
                val response = chain.proceed(request)
                if (
                    response.code == 401 &&
                        token != null &&
                        request.header("Authorization") == "Bearer $token" &&
                        session.session.value?.token == token
                )
                    session.clear(token)
                response
            }
            .build()
    return Retrofit.Builder()
        .baseUrl(baseUrl)
        .client(client)
        .addConverterFactory(apiJson.asConverterFactory("application/json".toMediaType()))
        .build()
        .create(CourseCiApi::class.java)
}

fun Throwable.userMessage(): String =
    when (this) {
        is HttpException ->
            when (code()) {
                401 -> "Your session expired. Please sign in again."
                403 -> "You do not have access to this feature."
                404 -> "This item is no longer available. Refresh your coursework."
                429 -> "Too many requests. Please wait before trying again."
                in 500..599 -> "The server is unavailable. Please try again."
                else ->
                    runCatching {
                            val body =
                                apiJson
                                    .parseToJsonElement(response()?.errorBody()?.string().orEmpty())
                                    .jsonObject
                            body["errors"]
                                ?.jsonObject
                                ?.values
                                ?.firstOrNull()
                                ?.jsonArray
                                ?.firstOrNull()
                                ?.jsonPrimitive
                                ?.content ?: body["message"]?.jsonPrimitive?.content
                        }
                        .getOrNull()
                        ?: "The request could not be completed. Check your input and try again."
            }
        is kotlinx.serialization.SerializationException ->
            "The server returned an unexpected response. Please try again."
        is IOException ->
            if (
                message?.contains("EPERM", ignoreCase = true) == true ||
                    message?.contains("Permission denied", ignoreCase = true) == true ||
                    cause?.message?.contains("EPERM", ignoreCase = true) == true
            )
                "Local API access is blocked. Allow local network access and retry."
            else "Cannot reach the server. You can use saved coursework and study notes offline."
        else -> message ?: "Something went wrong. Please try again."
    }

suspend fun <T> apiResult(action: suspend () -> T): Result<T> =
    try {
        Result.success(action())
    } catch (cancelled: CancellationException) {
        throw cancelled
    } catch (error: Exception) {
        Result.failure(IllegalStateException(error.userMessage(), error))
    }

suspend fun <T> allPages(fetch: suspend (Int) -> Page<T>): List<T> {
    val result = mutableListOf<T>()
    var page = 1
    do {
        val response = fetch(page)
        result.addAll(response.data)
        page++
    } while (page <= response.meta.last_page)
    return result
}
