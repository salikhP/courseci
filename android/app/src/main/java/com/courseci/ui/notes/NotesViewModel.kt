package com.courseci.ui.notes

import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import com.courseci.data.repository.NotesRepository
import com.courseci.ui.appViewModelFactory
import kotlinx.coroutines.flow.*
import kotlinx.coroutines.launch

class NotesViewModel(private val repository: NotesRepository) : ViewModel() {
    val notes = repository.notes.stateIn(viewModelScope, SharingStarted.WhileSubscribed(5000), null)
    val error = MutableStateFlow<String?>(null)
    val busy = MutableStateFlow(false)
    val saved = MutableStateFlow(0)

    fun save(id: Long?, title: String, body: String) {
        if (busy.value) return
        viewModelScope.launch {
            busy.value = true
            try {
                repository.save(id, title, body)
                error.value = null
                saved.value++
            } catch (cancelled: kotlinx.coroutines.CancellationException) {
                throw cancelled
            } catch (failure: Exception) {
                error.value = failure.message ?: "Could not save note."
            } finally {
                busy.value = false
            }
        }
    }

    fun delete(id: Long) {
        viewModelScope.launch {
            try {
                repository.delete(id)
            } catch (cancelled: kotlinx.coroutines.CancellationException) {
                throw cancelled
            } catch (failure: Exception) {
                error.value = "Could not delete note. Please try again."
            }
        }
    }

    companion object {
        val Factory = appViewModelFactory { c, _ -> NotesViewModel(c.notesRepository) }
    }
}
