package com.courseci.ui

import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import com.courseci.data.model.Student
import com.courseci.data.repository.AuthRepository
import com.courseci.data.repository.CourseRepository
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.launch

/** App-level session state: drives auth gating in the nav graph and logout */
class SessionViewModel(
    private val authRepository: AuthRepository,
    private val courseRepository: CourseRepository,
) : ViewModel() {

    val currentStudent: StateFlow<Student?> = authRepository.currentStudent

    val guest = kotlinx.coroutines.flow.MutableStateFlow(false)

    fun continueAsGuest() {
        guest.value = true
    }

    fun leaveGuest() {
        guest.value = false
    }

    val syncState = courseRepository.syncState

    fun refresh(force: Boolean = true) {
        viewModelScope.launch { courseRepository.refresh(force) }
    }

    suspend fun refreshPending() {
        if (courseRepository.hasPending()) courseRepository.refresh(force = true)
    }

    fun logout() = authRepository.logout()

    companion object {
        val Factory = appViewModelFactory { container, _ ->
            SessionViewModel(container.authRepository, container.courseRepository)
        }
    }
}
