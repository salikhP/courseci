package com.courseci

import android.content.Context
import androidx.room.Room
import com.courseci.background.StudentBackground
import com.courseci.background.StudentNotifications
import com.courseci.data.local.CourseCiDatabase
import com.courseci.data.local.SessionStore
import com.courseci.data.repository.NetworkAuthRepository
import com.courseci.data.repository.NetworkCourseRepository
import com.courseci.domain.CourseworkInteractor
import java.time.Clock
import kotlinx.coroutines.*
import kotlinx.coroutines.flow.*

class AppContainer(context: Context) {
    val clock: Clock = Clock.systemDefaultZone()
    private val scope = CoroutineScope(SupervisorJob() + Dispatchers.IO)
    val sessionStore = SessionStore(context)
    val database =
        Room.databaseBuilder(context, CourseCiDatabase::class.java, "courseci.db")
            .addMigrations(CourseCiDatabase.MIGRATION_1_2)
            .build()
    private val api = com.courseci.data.remote.createApi(sessionStore)
    val background = StudentBackground(context)
    private val notifications = StudentNotifications(context)
    val authRepository = NetworkAuthRepository(api, sessionStore, scope, background::cancel)
    val courseRepository =
        NetworkCourseRepository(context, api, sessionStore, database, notifications::show) {
            sessionStore.session.value?.user?.id?.let(background::watch)
        }
    val notesRepository =
        com.courseci.data.repository.NotesRepository(database.coursework(), authRepository)
    val courseworkInteractor = CourseworkInteractor(courseRepository, clock)

    init {
        scope.launch {
            sessionStore.session
                .map { it?.user?.id }
                .distinctUntilChanged()
                .collect { owner ->
                    if (owner == null) background.cancel() else background.schedule(owner)
                }
        }
    }
}
