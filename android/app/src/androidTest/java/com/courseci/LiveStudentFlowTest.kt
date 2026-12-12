package com.courseci

import android.Manifest
import android.app.NotificationManager
import android.graphics.Bitmap
import android.os.Build
import androidx.compose.ui.graphics.asAndroidBitmap
import androidx.compose.ui.test.*
import androidx.compose.ui.test.junit4.v2.createAndroidComposeRule
import androidx.test.ext.junit.runners.AndroidJUnit4
import androidx.test.platform.app.InstrumentationRegistry
import java.io.File
import org.junit.Assert.assertTrue
import org.junit.Assume.assumeTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith

/** Opt-in real-backend acceptance test. All account details are supplied at runtime. */
@RunWith(AndroidJUnit4::class)
class LiveStudentFlowTest {
    @get:Rule val compose = createAndroidComposeRule<MainActivity>()

    private fun screenshot(name: String) {
        val context = InstrumentationRegistry.getInstrumentation().targetContext
        val file = File(context.getExternalFilesDir(null), "$name.png")
        file.outputStream().use {
            compose
                .onRoot()
                .captureToImage()
                .asAndroidBitmap()
                .compress(Bitmap.CompressFormat.PNG, 100, it)
        }
    }

    private fun waitText(text: String, timeout: Long = 20000) {
        try {
            compose.waitUntil(timeout) {
                compose.onAllNodesWithText(text).fetchSemanticsNodes().isNotEmpty()
            }
        } catch (failure: Throwable) {
            screenshot("live-failure")
            throw failure
        }
    }

    @Test
    fun studentRegistersSubmitsSeesRealChecksAndGradeAndSignsOut() {
        val arguments = InstrumentationRegistry.getArguments()
        val email = arguments.getString("email").orEmpty()
        val password = arguments.getString("password").orEmpty()
        val course = arguments.getString("course").orEmpty()
        assumeTrue(
            "Provide a fresh email, password, and a teacher-created course to run the live test.",
            email.isNotBlank() && password.isNotBlank() && course.isNotBlank(),
        )
        val instrumentation = InstrumentationRegistry.getInstrumentation()
        if (Build.VERSION.SDK_INT >= 33)
            instrumentation.uiAutomation.grantRuntimePermission(
                "com.courseci",
                Manifest.permission.POST_NOTIFICATIONS,
            )
        if (Build.VERSION.SDK_INT >= 37)
            instrumentation.uiAutomation.grantRuntimePermission(
                "com.courseci",
                Manifest.permission.ACCESS_LOCAL_NETWORK,
            )
        compose.activityRule.scenario.recreate()
        waitText("Welcome back")
        screenshot("01-login")
        compose.onNodeWithText("New student? Create an account").performScrollTo().performClick()
        screenshot("07-register")
        compose.onNodeWithText("Full name").performTextInput("CourseCI Student")
        compose.onNodeWithText("Email").performTextInput(email)
        compose.onNodeWithText("Password").performTextInput(password)
        compose.onNodeWithText("Confirm password").performScrollTo().performTextInput(password)
        androidx.test.espresso.Espresso.closeSoftKeyboard()
        compose
            .onNode(hasText("Create account") and hasClickAction())
            .performScrollTo()
            .performClick()
        waitText("My courses")
        // The external test driver enrolls the newly registered account.
        val deadline = System.currentTimeMillis() + 30000
        while (
            compose.onAllNodesWithText(course).fetchSemanticsNodes().isEmpty() &&
                System.currentTimeMillis() < deadline
        ) {
            compose.onAllNodesWithText("Refresh").fetchSemanticsNodes().firstOrNull()?.let { node ->
                if (
                    !node.config.contains(
                        androidx.compose.ui.semantics.SemanticsProperties.Disabled
                    )
                )
                    compose.onNodeWithText("Refresh").performClick()
            }
            compose.waitForIdle()
            Thread.sleep(500)
        }
        waitText(course)
        screenshot("02-courses")
        compose.onNodeWithText(course).performClick()
        waitText("Go module exercise")
        screenshot("03-course-detail")
        compose.onNodeWithText("Go module exercise").performClick()
        waitText("Repository URL")
        compose
            .onNodeWithText("Repository URL")
            .performScrollTo()
            .performTextInput("https://github.com/google/uuid")
        androidx.test.espresso.Espresso.closeSoftKeyboard()
        compose.onNodeWithText("Submit", useUnmergedTree = true).performScrollTo().performClick()
        waitText("Latest attempt")
        compose.onNodeWithText("Latest attempt").performScrollTo()
        screenshot("04-grading")
        waitText("Passed", 180000)
        screenshot("05-feedback")
        // The driver assigns the academic grade only after checks have finished.
        compose.onNodeWithTag("assignment-content").performScrollToIndex(0)
        val gradeDeadline = System.currentTimeMillis() + 30000
        while (
            compose.onAllNodesWithText("Final grade").fetchSemanticsNodes().isEmpty() &&
                System.currentTimeMillis() < gradeDeadline
        ) {
            compose.onAllNodesWithText("Refresh").fetchSemanticsNodes().firstOrNull()?.let { node ->
                if (
                    !node.config.contains(
                        androidx.compose.ui.semantics.SemanticsProperties.Disabled
                    )
                )
                    compose.onNodeWithText("Refresh").performClick()
            }
            compose.waitForIdle()
            Thread.sleep(500)
        }
        waitText("Final grade")
        compose.onNodeWithText("Final grade").performScrollTo()
        compose.onNodeWithText("95 / 100").assertIsDisplayed()
        assertTrue(
            compose.activity
                .getSystemService(NotificationManager::class.java)
                .activeNotifications
                .isNotEmpty()
        )
        compose.onNodeWithContentDescription("Back").performClick()
        compose.onNodeWithContentDescription("Back").performClick()
        compose.onNodeWithText("Grades", useUnmergedTree = true).performClick()
        waitText("Semester average")
        screenshot("06-grades")
        compose.onNodeWithText("Notes", useUnmergedTree = true).performClick()
        waitText("Study notes")
        screenshot("08-notes")
        compose.onNodeWithText("Profile", useUnmergedTree = true).performClick()
        waitText(email)
        screenshot("09-profile")
        compose.onNodeWithText("Sign out", useUnmergedTree = true).performClick()
        waitText("Welcome back")
        compose.onNodeWithText("Email").performTextInput(email)
        compose.onNodeWithText("Password").performTextInput(password)
        androidx.test.espresso.Espresso.closeSoftKeyboard()
        compose.onNodeWithText("Sign in", useUnmergedTree = true).performClick()
        waitText("My courses")
    }
}
