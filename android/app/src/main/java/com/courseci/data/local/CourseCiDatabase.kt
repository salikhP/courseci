package com.courseci.data.local

import androidx.room.*
import androidx.room.migration.Migration
import androidx.sqlite.db.SupportSQLiteDatabase
import kotlinx.coroutines.flow.Flow

@Entity(tableName = "courses", indices = [Index("ownerId")])
data class CourseEntity(
    @PrimaryKey val key: String,
    val id: Long,
    val ownerId: Long,
    val payload: String,
    val gradebook: String,
)

@Entity(
    tableName = "assignments",
    foreignKeys =
        [
            ForeignKey(
                entity = CourseEntity::class,
                parentColumns = ["key"],
                childColumns = ["courseKey"],
                onDelete = ForeignKey.CASCADE,
            )
        ],
    indices = [Index("courseKey"), Index("ownerId")],
)
data class AssignmentEntity(
    @PrimaryKey val key: String,
    val id: Long,
    val ownerId: Long,
    val courseKey: String,
    val payload: String,
)

data class CachedCourse(
    @Embedded val course: CourseEntity,
    @Relation(parentColumn = "key", entityColumn = "courseKey")
    val assignments: List<AssignmentEntity>,
)

@Entity(tableName = "notes", indices = [Index("ownerId")])
data class NoteEntity(
    @PrimaryKey(autoGenerate = true) val id: Long = 0,
    val ownerId: Long,
    val title: String,
    val body: String,
    val updatedAt: Long,
)

@Dao
interface CourseworkDao {
    @Transaction
    @Query("SELECT * FROM courses WHERE ownerId = :owner ORDER BY id")
    fun observeCourses(owner: Long): Flow<List<CachedCourse>>

    @Query("SELECT * FROM assignments WHERE ownerId = :owner")
    suspend fun assignments(owner: Long): List<AssignmentEntity>

    @Upsert suspend fun courses(rows: List<CourseEntity>)

    @Upsert suspend fun assignments(rows: List<AssignmentEntity>)

    @Query("DELETE FROM courses WHERE ownerId = :owner AND `key` NOT IN (:keys)")
    suspend fun removeMissingCourses(owner: Long, keys: List<String>)

    @Query("DELETE FROM assignments WHERE ownerId = :owner AND `key` NOT IN (:keys)")
    suspend fun removeMissingAssignments(owner: Long, keys: List<String>)

    @Query("SELECT * FROM notes WHERE ownerId = :owner ORDER BY updatedAt DESC, id DESC")
    fun notes(owner: Long): Flow<List<NoteEntity>>

    @Insert suspend fun addNote(note: NoteEntity): Long

    @Query(
        "UPDATE notes SET title = :title, body = :body, updatedAt = :updatedAt WHERE id = :id AND ownerId = :owner"
    )
    suspend fun editNote(id: Long, owner: Long, title: String, body: String, updatedAt: Long)

    @Query("DELETE FROM notes WHERE id = :id AND ownerId = :owner")
    suspend fun deleteNote(id: Long, owner: Long)
}

@Database(
    entities = [CourseEntity::class, AssignmentEntity::class, NoteEntity::class],
    version = 2,
    exportSchema = true,
)
abstract class CourseCiDatabase : RoomDatabase() {
    abstract fun coursework(): CourseworkDao

    companion object {
        /** Version 1 cached coursework; version 2 adds the offline study notebook. */
        val MIGRATION_1_2 =
            object : Migration(1, 2) {
                override fun migrate(db: SupportSQLiteDatabase) {
                    db.execSQL(
                        "CREATE TABLE IF NOT EXISTS notes (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, ownerId INTEGER NOT NULL, title TEXT NOT NULL, body TEXT NOT NULL, updatedAt INTEGER NOT NULL)"
                    )
                    db.execSQL("CREATE INDEX IF NOT EXISTS index_notes_ownerId ON notes (ownerId)")
                }
            }
    }
}
