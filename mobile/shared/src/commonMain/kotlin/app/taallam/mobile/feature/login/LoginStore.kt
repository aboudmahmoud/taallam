package app.taallam.mobile.feature.login

import app.taallam.mobile.api.ApiException
import app.taallam.mobile.api.TaallamApi
import app.taallam.mobile.api.TokenRequest
import app.taallam.mobile.auth.TokenStore
import app.taallam.mobile.util.Phone
import kotlinx.io.IOException
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch

enum class LoginStep { TENANT, PHONE, CODE, PASSWORD }

data class LoginState(
    val step: LoginStep = LoginStep.TENANT,
    val tenantCode: String = "",
    /** A branded build signs in to one institution only. */
    val tenantFixed: Boolean = false,
    val institutionName: String = "",
    val primaryColor: String? = null,
    val phone: String = "",
    val destination: String = "",
    val challengeId: String? = null,
    val code: String = "",
    val login: String = "",
    val password: String = "",
    val totpCode: String = "",
    val totpRequired: Boolean = false,
    val busy: Boolean = false,
    /** Problem code (e.g. "otp-invalid", "invalid-phone", "network"); the UI maps it to a localized string. */
    val error: String? = null,
)

sealed interface LoginIntent {
    data class TenantChanged(val value: String) : LoginIntent
    data object Continue : LoginIntent
    data class PhoneChanged(val value: String) : LoginIntent
    data object SendCode : LoginIntent
    data class CodeChanged(val value: String) : LoginIntent
    data object Verify : LoginIntent
    data object UsePassword : LoginIntent
    data object UsePhone : LoginIntent
    data class LoginChanged(val value: String) : LoginIntent
    data class PasswordChanged(val value: String) : LoginIntent
    data class TotpChanged(val value: String) : LoginIntent
    data object SignIn : LoginIntent
    data object ChangeTenant : LoginIntent
}

/** MVI store for sign-in. State is immutable; every intent goes through [dispatch]. */
class LoginStore(
    private val api: TaallamApi,
    private val tokens: TokenStore,
    private val scope: CoroutineScope,
    private val language: () -> String,
    private val deviceName: String,
    fixedTenant: String? = null,
) {
    private val _state = MutableStateFlow(LoginState(tenantCode = fixedTenant.orEmpty(), tenantFixed = fixedTenant != null))
    val state: StateFlow<LoginState> = _state

    init {
        // With no network the first step stays, and its button tries again.
        if (fixedTenant != null) dispatch(LoginIntent.Continue)
    }

    fun dispatch(intent: LoginIntent) {
        when (intent) {
            is LoginIntent.TenantChanged -> _state.update { it.copy(tenantCode = intent.value) }
            is LoginIntent.PhoneChanged -> _state.update { it.copy(phone = intent.value) }
            is LoginIntent.CodeChanged -> _state.update { it.copy(code = Phone.toLatinDigits(intent.value).filter(Char::isDigit).take(6)) }
            is LoginIntent.LoginChanged -> _state.update { it.copy(login = intent.value) }
            is LoginIntent.PasswordChanged -> _state.update { it.copy(password = intent.value) }
            is LoginIntent.TotpChanged -> _state.update { it.copy(totpCode = Phone.toLatinDigits(intent.value).filter(Char::isDigit).take(6)) }
            LoginIntent.UsePassword -> _state.update { it.copy(step = LoginStep.PASSWORD, error = null) }
            LoginIntent.UsePhone -> _state.update { it.copy(step = LoginStep.PHONE, error = null) }
            LoginIntent.ChangeTenant -> if (!_state.value.tenantFixed) _state.update { LoginState(tenantCode = it.tenantCode) }
            LoginIntent.Continue -> run {
                val code = _state.value.tenantCode.trim().lowercase()
                val branding = api.branding(code)
                _state.update { it.copy(tenantCode = code, institutionName = branding.name.resolve(language()), primaryColor = branding.primaryColor, step = LoginStep.PHONE) }
            }
            LoginIntent.SendCode -> run {
                val phone = Phone.normalize(_state.value.phone)
                if (phone == null) {
                    _state.update { it.copy(error = "invalid-phone") }
                    return@run
                }
                val challenge = api.requestOtp(_state.value.tenantCode, phone)
                _state.update { it.copy(step = LoginStep.CODE, destination = phone, challengeId = challenge.challengeId, code = "") }
            }
            LoginIntent.Verify -> run {
                val s = _state.value
                val pair = api.token(TokenRequest("otp", s.tenantCode, challengeId = s.challengeId, code = s.code, deviceName = deviceName))
                tokens.save(s.tenantCode, pair)
            }
            LoginIntent.SignIn -> run {
                val s = _state.value
                val login = Phone.normalize(s.login) ?: s.login.trim()
                try {
                    val pair = api.token(TokenRequest("password", s.tenantCode, login, s.password, s.totpCode.ifBlank { null }, deviceName = deviceName))
                    _state.update { it.copy(password = "") }
                    tokens.save(s.tenantCode, pair)
                } catch (e: ApiException) {
                    if (e.code == "mfa-required" || e.code == "mfa-invalid") _state.update { it.copy(totpRequired = true) }
                    throw e
                }
            }
        }
    }

    private fun run(block: suspend () -> Unit) {
        if (_state.value.busy) return
        _state.update { it.copy(busy = true, error = null) }
        scope.launch {
            val error = try {
                block()
                null
            } catch (e: ApiException) {
                e.code
            } catch (e: IOException) {
                "network"
            }
            _state.update { it.copy(busy = false, error = error ?: it.error) }
        }
    }
}
