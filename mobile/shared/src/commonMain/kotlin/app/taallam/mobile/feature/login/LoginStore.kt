package app.taallam.mobile.feature.login

import app.taallam.mobile.api.ApiException
import app.taallam.mobile.api.QuickAccount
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

enum class LoginStep { STAGE, TENANT, PHONE, CODE, ACCOUNT, PASSWORD }

/** Whose app this is. Every one starts from the phone: the server finds the institution (ADR-0025). */
enum class AppKind(val roleKeys: Set<String>) {
    ALL(emptySet()), STUDENT(setOf("student", "external-learner")), PARENT(setOf("parent"));

    fun serves(roleKey: String) = roleKeys.isEmpty() || roleKey in roleKeys
}

data class LoginState(
    val step: LoginStep = LoginStep.PHONE,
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
    /** The demonstration accounts of a stage server, and the institution whose accounts are shown. */
    val stage: List<QuickAccount> = emptyList(),
    val stageTenant: String? = null,
    val beta: Boolean = false,
    /** The proven phone's accounts, when there is more than one to choose from. */
    val accounts: List<QuickAccount> = emptyList(),
    /** In the student and parent apps: signing in with the institution's code and a password instead of a phone. */
    val byInstitution: Boolean = false,
    val busy: Boolean = false,
    /** Problem code (e.g. "otp-invalid", "invalid-phone", "network"); the UI maps it to a localized string. */
    val error: String? = null,
)

sealed interface LoginIntent {
    /** Asks the server which sign-in it offers. */
    data object Start : LoginIntent
    data class StageTenant(val code: String) : LoginIntent
    data class Enter(val account: QuickAccount) : LoginIntent
    data object Ordinary : LoginIntent
    data object BackToStage : LoginIntent
    data class Choose(val account: QuickAccount) : LoginIntent
    data object UseInstitution : LoginIntent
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
    private val fixedTenant: String? = null,
    private val kind: AppKind = AppKind.ALL,
) {
    private fun first() = LoginState(
        step = LoginStep.PHONE, tenantCode = fixedTenant.orEmpty(), tenantFixed = fixedTenant != null,
    )

    private val _state = MutableStateFlow(first())
    val state: StateFlow<LoginState> = _state

    init {
        // With no network the first step stays, and its button tries again.
        if (fixedTenant != null) dispatch(LoginIntent.Continue)
    }

    fun dispatch(intent: LoginIntent) {
        when (intent) {
            LoginIntent.Start -> scope.launch {
                // A server that does not answer offers the ordinary sign-in.
                val mode = try { api.signInMode() } catch (_: ApiException) { return@launch } catch (_: IOException) { return@launch }
                val offered = mode.accounts.filter { kind.serves(it.roleKey) && (fixedTenant == null || it.tenantCode == fixedTenant) }
                _state.update {
                    val untouched = it.step in setOf(LoginStep.TENANT, LoginStep.PHONE) && it.phone.isEmpty() && (it.tenantFixed || it.tenantCode.isEmpty())
                    it.copy(
                        beta = mode.mode == "BETA", stage = offered, stageTenant = offered.firstOrNull()?.tenantCode,
                        step = if (offered.isNotEmpty() && untouched) LoginStep.STAGE else it.step,
                    )
                }
            }
            is LoginIntent.StageTenant -> _state.update { it.copy(stageTenant = intent.code) }
            is LoginIntent.Enter -> run {
                val a = intent.account
                tokens.save(a.tenantCode, api.token(TokenRequest("quick", a.tenantCode, deviceName = deviceName, userId = a.userId)))
            }
            LoginIntent.Ordinary -> _state.update { it.copy(step = first().step, error = null) }
            LoginIntent.BackToStage -> _state.update { first().copy(stage = it.stage, stageTenant = it.stageTenant, institutionName = it.institutionName, primaryColor = it.primaryColor, step = LoginStep.STAGE) }
            is LoginIntent.Choose -> run { open(intent.account) }
            LoginIntent.UseInstitution -> _state.update { it.copy(byInstitution = true, step = if (it.tenantFixed) LoginStep.PASSWORD else LoginStep.TENANT, error = null) }
            is LoginIntent.TenantChanged -> _state.update { it.copy(tenantCode = intent.value) }
            is LoginIntent.PhoneChanged -> _state.update { it.copy(phone = intent.value) }
            is LoginIntent.CodeChanged -> _state.update { it.copy(code = Phone.toLatinDigits(intent.value).filter(Char::isDigit).take(6)) }
            is LoginIntent.LoginChanged -> _state.update { it.copy(login = intent.value) }
            is LoginIntent.PasswordChanged -> _state.update { it.copy(password = intent.value) }
            is LoginIntent.TotpChanged -> _state.update { it.copy(totpCode = Phone.toLatinDigits(intent.value).filter(Char::isDigit).take(6)) }
            LoginIntent.UsePassword -> _state.update { it.copy(step = LoginStep.PASSWORD, error = null) }
            LoginIntent.UsePhone -> _state.update { it.copy(step = LoginStep.PHONE, byInstitution = false, error = null) }
            LoginIntent.ChangeTenant -> if (!_state.value.tenantFixed) _state.update { first().copy(tenantCode = it.tenantCode, stage = it.stage, stageTenant = it.stageTenant, beta = it.beta) }
            LoginIntent.Continue -> run {
                val code = _state.value.tenantCode.trim().lowercase()
                val branding = api.branding(code)
                _state.update { it.copy(tenantCode = code, institutionName = branding.name.resolve(language()), primaryColor = branding.primaryColor, step = when {
                    it.step == LoginStep.STAGE -> LoginStep.STAGE
                    it.byInstitution -> LoginStep.PASSWORD
                    else -> LoginStep.PHONE
                }) }
            }
            LoginIntent.SendCode -> run {
                val phone = Phone.normalize(_state.value.phone)
                if (phone == null) {
                    _state.update { it.copy(error = "invalid-phone") }
                    return@run
                }
                val challenge = api.requestPhoneCode(phone)
                _state.update { it.copy(step = LoginStep.CODE, destination = phone, challengeId = challenge.challengeId, code = challenge.code.orEmpty()) }
            }
            LoginIntent.Verify -> run {
                val s = _state.value
                val found = api.phoneAccounts(s.challengeId ?: return@run, s.code, audience).filter { fixedTenant == null || it.tenantCode == fixedTenant }
                when (found.size) {
                    0 -> _state.update {
                        it.copy(error = when (kind) {
                            AppKind.ALL -> "no-account"
                            AppKind.STUDENT -> "no-student-account"
                            AppKind.PARENT -> "no-parent-account"
                        })
                    }
                    1 -> open(found.single())
                    else -> _state.update { it.copy(step = LoginStep.ACCOUNT, accounts = found) }
                }
            }
            LoginIntent.SignIn -> run {
                val s = _state.value
                // Without an institution the phone tells it; a child's own login code needs one.
                val tenant = s.tenantCode.ifBlank { null }
                val login = Phone.normalize(s.login) ?: s.login.trim().takeIf { tenant != null }
                if (login == null) {
                    _state.update { it.copy(error = "invalid-phone") }
                    return@run
                }
                try {
                    val pair = api.token(TokenRequest("password", tenant, login, s.password, s.totpCode.ifBlank { null }, deviceName = deviceName))
                    _state.update { it.copy(password = "") }
                    tokens.save(pair.tenantCode ?: s.tenantCode, pair)
                } catch (e: ApiException) {
                    if (e.code == "mfa-required" || e.code == "mfa-invalid") _state.update { it.copy(totpRequired = true) }
                    throw e
                }
            }
        }
    }

    private val audience get() = kind.name.takeIf { kind != AppKind.ALL }

    private suspend fun open(account: QuickAccount) {
        val s = _state.value
        val request = TokenRequest("phone", account.tenantCode, challengeId = s.challengeId, code = s.code, deviceName = deviceName, userId = account.userId, audience = audience)
        tokens.save(account.tenantCode, api.token(request))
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
