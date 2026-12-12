package com.courseci.data.repository

import com.courseci.data.local.Session
import com.courseci.data.local.SessionStore
import com.courseci.data.model.Student
import com.courseci.data.remote.*
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.flow.*
import kotlinx.coroutines.launch

fun UserDto.student() = Student(id, name, email)

class NetworkAuthRepository(
    private val api: CourseCiApi,
    private val store: SessionStore,
    private val scope: CoroutineScope,
    private val onLogout: () -> Unit,
) : AuthRepository {
    override val currentStudent =
        store.session
            .map { it?.user?.student() }
            .stateIn(scope, SharingStarted.Eagerly, store.session.value?.user?.student())

    override suspend fun login(email: String, password: String): Result<Student> = apiResult {
        val result = api.login(LoginBody(email.trim(), password)).data
        if (result.user.role != "student") {
            apiResult { api.logout("Bearer ${result.token}") }
            error("This app is for students. Teachers should use the web application.")
        }
        store.save(Session(result.token, result.user))
        result.user.student()
    }

    override suspend fun register(name: String, email: String, password: String): Result<Student> =
        apiResult {
            api.register(RegisterBody(name.trim(), email.trim(), password))
            login(email, password).getOrElse {
                error("Account created. Please sign in to continue. ${it.message.orEmpty()}")
            }
        }

    override fun logout() {
        val token = store.session.value?.token
        store.clear()
        onLogout()
        if (token != null) scope.launch { apiResult { api.logout("Bearer $token") } }
    }
}
