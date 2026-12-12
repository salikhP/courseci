package com.courseci.ui.profile

import androidx.lifecycle.ViewModel
import com.courseci.data.repository.AuthRepository
import com.courseci.ui.appViewModelFactory

class ProfileViewModel(authRepository: AuthRepository) : ViewModel() {
    val student = authRepository.currentStudent

    companion object {
        val Factory = appViewModelFactory { container, _ ->
            ProfileViewModel(container.authRepository)
        }
    }
}
