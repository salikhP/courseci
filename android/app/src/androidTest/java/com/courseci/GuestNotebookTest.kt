package com.courseci

import android.graphics.Bitmap
import androidx.compose.ui.graphics.asAndroidBitmap
import androidx.compose.ui.test.*
import androidx.compose.ui.test.junit4.v2.createAndroidComposeRule
import androidx.test.ext.junit.runners.AndroidJUnit4
import androidx.test.platform.app.InstrumentationRegistry
import java.io.File
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith

@RunWith(AndroidJUnit4::class)
class GuestNotebookTest {
    @get:Rule val compose = createAndroidComposeRule<MainActivity>()

    private fun screenshot(name: String) {
        val context = InstrumentationRegistry.getInstrumentation().targetContext
        File(context.getExternalFilesDir(null), "$name.png").outputStream().use {
            compose
                .onRoot()
                .captureToImage()
                .asAndroidBitmap()
                .compress(Bitmap.CompressFormat.PNG, 100, it)
        }
    }

    @Test
    fun guestCreatesEditsAndDeletesAnOfflineStudyNote() {
        (compose.activity.application as CourseCiApplication).container.authRepository.logout()
        compose.waitUntil(5000) {
            compose.onAllNodesWithText("Continue as guest").fetchSemanticsNodes().isNotEmpty()
        }
        compose.onNodeWithText("Continue as guest").performScrollTo().performClick()
        compose.onNodeWithText("Study notes").assertIsDisplayed()
        compose.onNodeWithContentDescription("Add note").performClick()
        compose.onNodeWithText("Title").performTextInput("Read assignment brief")
        compose.onNodeWithText("Note").performTextInput("Plan edge cases before coding")
        screenshot("10-note-editor")
        compose.onNodeWithText("Save", useUnmergedTree = true).performClick()
        compose.waitUntil(5000) {
            compose.onAllNodesWithText("Read assignment brief").fetchSemanticsNodes().isNotEmpty()
        }
        screenshot("08-notes")
        compose.onNodeWithText("Read assignment brief").performClick()
        compose.onNodeWithText("Title").performTextReplacement("Review Go tests")
        compose.onNodeWithText("Save", useUnmergedTree = true).performClick()
        compose.waitUntil(5000) {
            compose.onAllNodesWithText("Review Go tests").fetchSemanticsNodes().isNotEmpty()
        }
        compose.onNodeWithContentDescription("Delete Review Go tests").performClick()
        compose.onNodeWithText("Delete", useUnmergedTree = true).performClick()
        compose.waitUntil(5000) {
            compose.onAllNodesWithText("Review Go tests").fetchSemanticsNodes().isEmpty()
        }
        compose.onNodeWithText("Sign in", useUnmergedTree = true).performClick()
        compose.onNodeWithText("Welcome back").assertIsDisplayed()
    }
}
