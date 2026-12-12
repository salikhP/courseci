package com.courseci.background

import android.Manifest
import android.app.*
import android.content.Context
import android.content.Intent
import android.content.pm.PackageManager
import androidx.core.app.NotificationCompat
import androidx.core.app.NotificationManagerCompat
import androidx.core.content.ContextCompat
import androidx.work.*
import com.courseci.CourseCiApplication
import com.courseci.MainActivity
import com.courseci.R
import java.util.concurrent.TimeUnit

class CourseworkSyncWorker(context: Context, params: WorkerParameters) :
    CoroutineWorker(context, params) {
    override suspend fun doWork(): Result {
        val container = (applicationContext as CourseCiApplication).container
        if (container.sessionStore.session.value?.user?.id != inputData.getLong("student", -1))
            return Result.success()
        val success = container.courseRepository.refresh(force = true)
        if (container.sessionStore.session.value == null) return Result.success()
        if (
            !success ||
                (inputData.getBoolean("watch", false) && container.courseRepository.hasPending())
        ) {
            return if (runAttemptCount < 8) Result.retry() else Result.failure()
        }
        return Result.success()
    }
}

class StudentBackground(private val context: Context) {
    private val manager
        get() = WorkManager.getInstance(context)

    private val constraints =
        Constraints.Builder().setRequiredNetworkType(NetworkType.CONNECTED).build()

    fun schedule(student: Long) {
        manager.enqueueUniquePeriodicWork(
            "courseci-refresh",
            ExistingPeriodicWorkPolicy.UPDATE,
            PeriodicWorkRequestBuilder<CourseworkSyncWorker>(15, TimeUnit.MINUTES)
                .setConstraints(constraints)
                .setInputData(workDataOf("student" to student))
                .addTag("courseci-student")
                .build(),
        )
        watch(student)
    }

    fun watch(student: Long) {
        manager.enqueueUniqueWork(
            "courseci-watch",
            ExistingWorkPolicy.REPLACE,
            OneTimeWorkRequestBuilder<CourseworkSyncWorker>()
                .setConstraints(constraints)
                .setBackoffCriteria(BackoffPolicy.LINEAR, 10, TimeUnit.SECONDS)
                .setInputData(workDataOf("student" to student, "watch" to true))
                .addTag("courseci-student")
                .build(),
        )
    }

    fun cancel() {
        manager.cancelAllWorkByTag("courseci-student")
        NotificationManagerCompat.from(context).cancelAll()
    }
}

class StudentNotifications(private val context: Context) {
    init {
        context
            .getSystemService(NotificationManager::class.java)
            .createNotificationChannel(
                NotificationChannel(
                    "coursework",
                    "Coursework updates",
                    NotificationManager.IMPORTANCE_DEFAULT,
                )
            )
    }

    fun show(message: String) {
        if (
            android.os.Build.VERSION.SDK_INT >= 33 &&
                ContextCompat.checkSelfPermission(
                    context,
                    Manifest.permission.POST_NOTIFICATIONS,
                ) != PackageManager.PERMISSION_GRANTED
        )
            return
        if (!NotificationManagerCompat.from(context).areNotificationsEnabled()) return
        val intent =
            PendingIntent.getActivity(
                context,
                0,
                Intent(context, MainActivity::class.java),
                PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE,
            )
        val notification =
            NotificationCompat.Builder(context, "coursework")
                .setSmallIcon(R.drawable.ic_notification)
                .setContentTitle("CourseCI update")
                .setContentText(message)
                .setStyle(NotificationCompat.BigTextStyle().bigText(message))
                .setContentIntent(intent)
                .setAutoCancel(true)
                .setVisibility(NotificationCompat.VISIBILITY_PRIVATE)
                .build()
        NotificationManagerCompat.from(context).notify(1, notification)
    }
}
