package com.courseci.ui.notes

import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.*
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.outlined.*
import androidx.compose.material3.*
import androidx.compose.runtime.*
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.ui.Modifier
import androidx.compose.ui.unit.dp
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import androidx.lifecycle.viewmodel.compose.viewModel
import com.courseci.data.local.NoteEntity
import com.courseci.ui.components.LoadingContent

@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun NotesScreen(
    guest: Boolean,
    onSignIn: () -> Unit,
    viewModel: NotesViewModel = viewModel(factory = NotesViewModel.Factory),
) {
    val notes by viewModel.notes.collectAsStateWithLifecycle()
    val error by viewModel.error.collectAsStateWithLifecycle()
    val busy by viewModel.busy.collectAsStateWithLifecycle()
    val saved by viewModel.saved.collectAsStateWithLifecycle()
    var editing by rememberSaveable { mutableStateOf(false) }
    var id by rememberSaveable { mutableStateOf<Long?>(null) }
    var title by rememberSaveable { mutableStateOf("") }
    var body by rememberSaveable { mutableStateOf("") }
    var deleting by remember { mutableStateOf<NoteEntity?>(null) }
    var handledSave by rememberSaveable { mutableStateOf(saved) }
    LaunchedEffect(saved) {
        if (saved > handledSave) editing = false
        handledSave = saved
    }
    Scaffold(
        topBar = {
            TopAppBar(
                title = { Text("Study notes") },
                actions = { if (guest) TextButton(onClick = onSignIn) { Text("Sign in") } },
            )
        },
        floatingActionButton = {
            FloatingActionButton(
                onClick = {
                    id = null
                    title = ""
                    body = ""
                    viewModel.error.value = null
                    editing = true
                }
            ) {
                Icon(Icons.Outlined.Add, "Add note")
            }
        },
    ) { padding ->
        if (notes == null) LoadingContent(Modifier.padding(padding))
        else
            LazyColumn(
                Modifier.padding(padding),
                contentPadding = PaddingValues(16.dp, 16.dp, 16.dp, 96.dp),
                verticalArrangement = Arrangement.spacedBy(12.dp),
            ) {
                item {
                    Text(
                        if (guest)
                            "Plan your study offline. Guest notes stay on this device and are separate from student notes. Sign in for your courses, submissions and grades."
                        else
                            "Private notes saved on this device. Available offline; notes are not uploaded to the server.",
                        style = MaterialTheme.typography.bodyMedium,
                    )
                }
                if (notes!!.isEmpty())
                    item {
                        Text(
                            "No notes yet. Tap + to add your first study note.",
                            modifier = Modifier.padding(vertical = 24.dp),
                        )
                    }
                if (!editing && error != null)
                    item { Text(error!!, color = MaterialTheme.colorScheme.error) }
                items(notes!!, key = { it.id }) { note ->
                    Card(
                        Modifier.fillMaxWidth().clickable {
                            id = note.id
                            title = note.title
                            body = note.body
                            viewModel.error.value = null
                            editing = true
                        }
                    ) {
                        Row(Modifier.padding(16.dp)) {
                            Column(Modifier.weight(1f)) {
                                Text(note.title, style = MaterialTheme.typography.titleMedium)
                                Text(note.body, style = MaterialTheme.typography.bodyMedium)
                            }
                            IconButton(onClick = { deleting = note }) {
                                Icon(Icons.Outlined.Delete, "Delete ${note.title}")
                            }
                        }
                    }
                }
            }
    }
    if (editing)
        AlertDialog(
            onDismissRequest = { if (!busy) editing = false },
            title = { Text(if (id == null) "New note" else "Edit note") },
            text = {
                Column(
                    Modifier.verticalScroll(rememberScrollState()),
                    verticalArrangement = Arrangement.spacedBy(12.dp),
                ) {
                    OutlinedTextField(
                        title,
                        { title = it },
                        label = { Text("Title") },
                        enabled = !busy,
                        singleLine = true,
                    )
                    OutlinedTextField(
                        body,
                        { body = it },
                        label = { Text("Note") },
                        enabled = !busy,
                        minLines = 3,
                    )
                    error?.let { Text(it, color = MaterialTheme.colorScheme.error) }
                }
            },
            confirmButton = {
                TextButton(onClick = { viewModel.save(id, title, body) }, enabled = !busy) {
                    Text(if (busy) "Saving…" else "Save")
                }
            },
            dismissButton = {
                TextButton(onClick = { editing = false }, enabled = !busy) { Text("Cancel") }
            },
        )
    deleting?.let { note ->
        AlertDialog(
            onDismissRequest = { deleting = null },
            title = { Text("Delete note?") },
            text = { Text(note.title) },
            confirmButton = {
                TextButton(
                    onClick = {
                        viewModel.delete(note.id)
                        deleting = null
                    }
                ) {
                    Text("Delete")
                }
            },
            dismissButton = { TextButton(onClick = { deleting = null }) { Text("Cancel") } },
        )
    }
}
