package com.courseci

import android.content.Context
import androidx.room.Room
import androidx.sqlite.db.SupportSQLiteOpenHelper
import androidx.sqlite.db.framework.FrameworkSQLiteOpenHelperFactory
import androidx.test.core.app.ApplicationProvider
import androidx.test.ext.junit.runners.AndroidJUnit4
import com.courseci.data.local.*
import com.courseci.data.remote.*
import kotlinx.coroutines.*
import kotlinx.coroutines.flow.*
import okhttp3.mockwebserver.MockResponse
import okhttp3.mockwebserver.MockWebServer
import org.junit.Assert.*
import org.junit.Test
import org.junit.runner.RunWith

@RunWith(AndroidJUnit4::class)
class StudentStorageTest {
    private val context = ApplicationProvider.getApplicationContext<Context>()

    @Test
    fun roomPersistsCourseAssignmentRelationshipsAndScopesNotesToTheirOwner() = runBlocking {
        val name = "storage-${System.nanoTime()}.db"
        var db = Room.databaseBuilder(context, CourseCiDatabase::class.java, name).build()
        try {
            val dao = db.coursework()
            dao.courses(listOf(CourseEntity("7:2", 2, 7, "cached course", "cached grades")))
            dao.assignments(listOf(AssignmentEntity("7:3", 3, 7, "7:2", "cached assignment")))
            val course = dao.observeCourses(7).first().single()
            assertEquals(3L, course.assignments.single().id)
            assertTrue(dao.observeCourses(8).first().isEmpty())
            val id =
                dao.addNote(
                    NoteEntity(
                        ownerId = 0,
                        title = "Study plan",
                        body = "Read the brief offline",
                        updatedAt = 1,
                    )
                )
            assertTrue(dao.notes(7).first().isEmpty())
            val updated = async {
                withTimeout(5000) {
                    dao.notes(0).first { it.firstOrNull()?.title == "Revised plan" }
                }
            }
            dao.editNote(id, 0, "Revised plan", "Cover edge cases", 2)
            assertEquals("Cover edge cases", updated.await().single().body)
            dao.deleteNote(id, 7)
            assertEquals(1, dao.notes(0).first().size)
            db.close()
            db = Room.databaseBuilder(context, CourseCiDatabase::class.java, name).build()
            assertEquals("Revised plan", db.coursework().notes(0).first().single().title)
            assertEquals(
                "cached assignment",
                db.coursework().observeCourses(7).first().single().assignments.single().payload,
            )
            db.coursework().deleteNote(id, 0)
            assertTrue(db.coursework().notes(0).first().isEmpty())
            db.coursework().removeMissingCourses(7, emptyList())
            assertTrue(db.coursework().assignments(7).isEmpty())
        } finally {
            db.close()
            context.deleteDatabase(name)
        }
    }

    @Test
    fun migrationAddsNotebookWithoutLosingCachedCoursework() = runBlocking {
        val name = "migration-${System.nanoTime()}.db"
        val helper =
            FrameworkSQLiteOpenHelperFactory()
                .create(
                    SupportSQLiteOpenHelper.Configuration.builder(context)
                        .name(name)
                        .callback(
                            object : SupportSQLiteOpenHelper.Callback(1) {
                                override fun onCreate(
                                    db: androidx.sqlite.db.SupportSQLiteDatabase
                                ) {
                                    db.execSQL(
                                        "CREATE TABLE courses (`key` TEXT NOT NULL PRIMARY KEY, id INTEGER NOT NULL, ownerId INTEGER NOT NULL, payload TEXT NOT NULL, gradebook TEXT NOT NULL)"
                                    )
                                    db.execSQL(
                                        "CREATE INDEX index_courses_ownerId ON courses (ownerId)"
                                    )
                                    db.execSQL(
                                        "CREATE TABLE assignments (`key` TEXT NOT NULL PRIMARY KEY, id INTEGER NOT NULL, ownerId INTEGER NOT NULL, courseKey TEXT NOT NULL, payload TEXT NOT NULL, FOREIGN KEY(courseKey) REFERENCES courses(`key`) ON DELETE CASCADE)"
                                    )
                                    db.execSQL(
                                        "CREATE INDEX index_assignments_courseKey ON assignments (courseKey)"
                                    )
                                    db.execSQL(
                                        "CREATE INDEX index_assignments_ownerId ON assignments (ownerId)"
                                    )
                                    db.execSQL(
                                        "INSERT INTO courses VALUES ('7:2', 2, 7, 'saved course', 'saved grades')"
                                    )
                                }

                                override fun onUpgrade(
                                    db: androidx.sqlite.db.SupportSQLiteDatabase,
                                    oldVersion: Int,
                                    newVersion: Int,
                                ) = Unit
                            }
                        )
                        .build()
                )
        helper.writableDatabase
        helper.close()
        val db =
            Room.databaseBuilder(context, CourseCiDatabase::class.java, name)
                .addMigrations(CourseCiDatabase.MIGRATION_1_2)
                .build()
        try {
            assertEquals(
                "saved course",
                db.coursework().observeCourses(7).first().single().course.payload,
            )
            db.coursework()
                .addNote(NoteEntity(ownerId = 7, title = "After upgrade", body = "", updatedAt = 1))
            assertEquals(1, db.coursework().notes(7).first().size)
        } finally {
            db.close()
            context.deleteDatabase(name)
        }
    }

    @Test
    fun sessionIsEncryptedRestoredAndInvalidatedOnUnauthorizedResponse() = runBlocking {
        val store = SessionStore(context)
        store.clear()
        val token = "test-token-${System.nanoTime()}"
        val server = MockWebServer()
        server.enqueue(
            MockResponse().setResponseCode(401).setBody("{\"message\":\"Unauthenticated.\"}")
        )
        server.start()
        try {
            store.save(Session(token, UserDto(7, "Student", "student@example.test")))
            val encrypted =
                context
                    .getSharedPreferences("session", Context.MODE_PRIVATE)
                    .getString("encrypted", "")!!
            assertFalse(encrypted.contains(token))
            val restored = SessionStore(context)
            assertEquals(token, restored.session.value?.token)
            assertTrue(
                apiResult { createApi(restored, server.url("/api/v1/").toString()).user() }
                    .isFailure
            )
            assertNull(restored.session.value)
            assertFalse(restored.updateUser(token, UserDto(7, "Stale response")))
            assertNull(SessionStore(context).session.value)
            assertEquals("Bearer $token", server.takeRequest().getHeader("Authorization"))
            restored.save(Session("new-$token", UserDto(8, "Another student")))
            restored.clear(token)
            assertEquals("new-$token", restored.session.value?.token)
            assertFalse(restored.updateUser(token, UserDto(7, "Stale response")))
            assertEquals(8L, restored.session.value?.user?.id)
        } finally {
            store.clear()
            server.shutdown()
        }
    }
}
