package com.courseci.data.local

import android.content.Context
import android.security.keystore.KeyGenParameterSpec
import android.security.keystore.KeyProperties
import android.util.Base64
import com.courseci.data.remote.UserDto
import java.security.KeyStore
import javax.crypto.Cipher
import javax.crypto.KeyGenerator
import javax.crypto.SecretKey
import javax.crypto.spec.GCMParameterSpec
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.serialization.Serializable
import kotlinx.serialization.json.Json

@Serializable data class Session(val token: String, val user: UserDto)

/** The bearer token is encrypted with an app-specific, non-exportable Android Keystore key. */
class SessionStore(context: Context) {
    private val preferences = context.getSharedPreferences("session", Context.MODE_PRIVATE)
    private val json = Json { ignoreUnknownKeys = true }
    private val state = MutableStateFlow(read())
    val session = state.asStateFlow()

    private fun key(): SecretKey {
        val store = KeyStore.getInstance("AndroidKeyStore").apply { load(null) }
        return (store.getKey("courseci.session", null) as? SecretKey)
            ?: KeyGenerator.getInstance(KeyProperties.KEY_ALGORITHM_AES, "AndroidKeyStore")
                .apply {
                    init(
                        KeyGenParameterSpec.Builder(
                                "courseci.session",
                                KeyProperties.PURPOSE_ENCRYPT or KeyProperties.PURPOSE_DECRYPT,
                            )
                            .setBlockModes(KeyProperties.BLOCK_MODE_GCM)
                            .setEncryptionPaddings(KeyProperties.ENCRYPTION_PADDING_NONE)
                            .build()
                    )
                }
                .generateKey()
    }

    private fun read(): Session? =
        runCatching {
                val record = preferences.getString("encrypted", null) ?: return null
                val parts = record.split(':')
                val cipher = Cipher.getInstance("AES/GCM/NoPadding")
                cipher.init(
                    Cipher.DECRYPT_MODE,
                    key(),
                    GCMParameterSpec(128, Base64.decode(parts[0], Base64.NO_WRAP)),
                )
                json.decodeFromString<Session>(
                    cipher.doFinal(Base64.decode(parts[1], Base64.NO_WRAP)).decodeToString()
                )
            }
            .getOrElse {
                preferences.edit().clear().commit()
                null
            }

    @Synchronized
    fun save(value: Session) {
        val cipher = Cipher.getInstance("AES/GCM/NoPadding")
        cipher.init(Cipher.ENCRYPT_MODE, key())
        val bytes = cipher.doFinal(json.encodeToString(value).toByteArray())
        val record =
            Base64.encodeToString(cipher.iv, Base64.NO_WRAP) +
                ":" +
                Base64.encodeToString(bytes, Base64.NO_WRAP)
        check(preferences.edit().putString("encrypted", record).commit()) {
            "Could not save your session. Please try again."
        }
        state.value = value
    }

    @Synchronized
    fun updateUser(expectedToken: String, user: UserDto): Boolean {
        val current = state.value ?: return false
        if (current.token != expectedToken) return false
        save(current.copy(user = user))
        return true
    }

    @Synchronized
    fun clear(expectedToken: String? = null) {
        if (expectedToken != null && state.value?.token != expectedToken) return
        preferences.edit().clear().commit()
        state.value = null
    }
}
