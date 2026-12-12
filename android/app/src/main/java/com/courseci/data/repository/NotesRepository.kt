package com.courseci.data.repository

import com.courseci.data.local.CourseworkDao
import com.courseci.data.local.NoteEntity
import kotlinx.coroutines.ExperimentalCoroutinesApi
import kotlinx.coroutines.flow.flatMapLatest

class NotesRepository(private val dao: CourseworkDao, private val auth: AuthRepository) {
    @OptIn(ExperimentalCoroutinesApi::class)
    val notes = auth.currentStudent.flatMapLatest { dao.notes(it?.id ?: 0) }

    suspend fun save(id: Long?, title: String, body: String) {
        require(title.isNotBlank()) { "Enter a note title." }
        require(title.length <= 150 && body.length <= 10000) {
            "Use at most 150 characters for the title and 10,000 for the note."
        }
        val owner = auth.currentStudent.value?.id ?: 0
        if (id == null)
            dao.addNote(
                NoteEntity(
                    ownerId = owner,
                    title = title.trim(),
                    body = body.trim(),
                    updatedAt = System.currentTimeMillis(),
                )
            )
        else dao.editNote(id, owner, title.trim(), body.trim(), System.currentTimeMillis())
    }

    suspend fun delete(id: Long) = dao.deleteNote(id, auth.currentStudent.value?.id ?: 0)
}
