package com.courseci.ui.components

import androidx.compose.foundation.layout.*
import androidx.compose.material3.*
import androidx.compose.runtime.*
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.unit.dp
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import com.courseci.data.repository.SyncState
import kotlinx.coroutines.flow.StateFlow

@Composable
fun SyncStrip(stateFlow: StateFlow<SyncState>, onRefresh: () -> Unit) {
    val state by stateFlow.collectAsStateWithLifecycle()
    Surface(tonalElevation = 2.dp) {
        Column {
            LocalApiPermission(force = state.error?.startsWith("Local API access") == true)
            if (state.refreshing) LinearProgressIndicator(Modifier.fillMaxWidth())
            Row(
                Modifier.fillMaxWidth().padding(horizontal = 16.dp, vertical = 4.dp),
                verticalAlignment = Alignment.CenterVertically,
            ) {
                Text(
                    state.error
                        ?: if (state.refreshing) "Refreshing coursework…"
                        else if (state.lastUpdated != null) "Coursework saved for offline use"
                        else "Saved coursework",
                    style = MaterialTheme.typography.bodySmall,
                    modifier = Modifier.weight(1f),
                    color =
                        if (state.error != null) MaterialTheme.colorScheme.error
                        else MaterialTheme.colorScheme.onSurfaceVariant,
                )
                TextButton(onClick = onRefresh, enabled = !state.refreshing) {
                    Text(if (state.error != null) "Retry" else "Refresh")
                }
            }
        }
    }
}
