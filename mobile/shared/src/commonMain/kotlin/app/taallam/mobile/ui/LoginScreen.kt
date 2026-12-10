package app.taallam.mobile.ui

import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.Button
import androidx.compose.material3.Card
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.FilterChip
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.text.TextStyle
import androidx.compose.ui.text.input.KeyboardType
import androidx.compose.ui.text.input.PasswordVisualTransformation
import androidx.compose.ui.text.intl.Locale
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.text.style.TextDirection
import androidx.compose.ui.unit.dp
import app.taallam.mobile.api.QuickAccount
import app.taallam.mobile.feature.login.AppKind
import app.taallam.mobile.feature.login.LoginIntent
import app.taallam.mobile.feature.login.LoginState
import app.taallam.mobile.feature.login.LoginStep
import app.taallam.mobile.resources.*
import org.jetbrains.compose.resources.stringResource

/** Codes, phones and passwords are always left-to-right, even inside the Arabic (RTL) layout. */
private val LtrField = TextStyle(textDirection = TextDirection.Ltr)

/** What each app says about itself before anyone has signed in. */
@Composable
private fun Opening(state: LoginState, kind: AppKind) {
    val (icon, title, line) = when (kind) {
        AppKind.ALL -> Triple(IconPaths.GraduationCap, Res.string.app_name, Res.string.tagline)
        AppKind.STUDENT -> Triple(IconPaths.GraduationCap, Res.string.app_name_student, Res.string.tagline_student)
        AppKind.PARENT -> Triple(IconPaths.Users, Res.string.app_name_parent, Res.string.tagline_parent)
    }
    Column(
        Modifier.fillMaxWidth().padding(top = 24.dp, bottom = 8.dp),
        horizontalAlignment = Alignment.CenterHorizontally, verticalArrangement = Arrangement.spacedBy(8.dp),
    ) {
        Box(Modifier.size(72.dp).clip(RoundedCornerShape(22.dp)).background(MaterialTheme.colorScheme.primary), contentAlignment = Alignment.Center) {
            LineIcon(icon, null, size = 38.dp, tint = MaterialTheme.colorScheme.onPrimary)
        }
        Text(state.institutionName.ifEmpty { stringResource(title) }, style = MaterialTheme.typography.headlineMedium, textAlign = TextAlign.Center)
        Text(stringResource(line), color = MaterialTheme.colorScheme.onSurfaceVariant, textAlign = TextAlign.Center)
    }
}

@Composable
fun LoginScreen(state: LoginState, kind: AppKind = AppKind.ALL, dispatch: (LoginIntent) -> Unit) {
    val language = Locale.current.language
    val wide = Modifier.fillMaxWidth()
    val tall = wide.heightIn(min = 52.dp)
    Column(
        Modifier.widthIn(max = 480.dp).fillMaxWidth().verticalScroll(rememberScrollState()).padding(24.dp),
        verticalArrangement = Arrangement.spacedBy(12.dp),
    ) {
        Opening(state, kind)
        when (state.step) {
            LoginStep.STAGE -> {
                val places = state.stage.distinctBy { it.tenantCode }
                val here = state.stage.filter { it.tenantCode == state.stageTenant }
                here.firstOrNull()?.let { first ->
                    Button(onClick = { dispatch(LoginIntent.Enter(first)) }, enabled = !state.busy, modifier = tall) { Text(stringResource(Res.string.sign_in)) }
                }
                Text(
                    stringResource(Res.string.stage_note), wide, style = MaterialTheme.typography.bodySmall,
                    color = MaterialTheme.colorScheme.onSurfaceVariant, textAlign = TextAlign.Center,
                )
                if (places.size > 1) {
                    FlowRow(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                        places.forEach { p ->
                            FilterChip(
                                selected = p.tenantCode == state.stageTenant, onClick = { dispatch(LoginIntent.StageTenant(p.tenantCode)) },
                                label = { Text(p.tenantName.resolve(language)) },
                            )
                        }
                    }
                }
                here.forEach { AccountCard(it, it.roleName.resolve(language), !state.busy) { dispatch(LoginIntent.Enter(it)) } }
                TextButton(onClick = { dispatch(LoginIntent.Ordinary) }, modifier = wide) { Text(stringResource(Res.string.stage_ordinary)) }
            }
            LoginStep.TENANT -> {
                if (!state.tenantFixed) OutlinedTextField(
                    value = state.tenantCode, onValueChange = { dispatch(LoginIntent.TenantChanged(it)) }, singleLine = true,
                    label = { Text(stringResource(Res.string.tenant_code)) }, supportingText = { Text(stringResource(Res.string.tenant_hint)) },
                    textStyle = LtrField, modifier = wide,
                )
                Button(onClick = { dispatch(LoginIntent.Continue) }, enabled = !state.busy && state.tenantCode.isNotBlank(), modifier = tall) {
                    Text(stringResource(Res.string.continue_))
                }
                if (kind != AppKind.ALL) TextButton(onClick = { dispatch(LoginIntent.UsePhone) }, modifier = wide) { Text(stringResource(Res.string.method_otp)) }
            }
            LoginStep.PHONE -> {
                if (kind != AppKind.ALL) Text(stringResource(Res.string.phone_only_hint), wide, textAlign = TextAlign.Center)
                OutlinedTextField(
                    value = state.phone, onValueChange = { dispatch(LoginIntent.PhoneChanged(it)) }, singleLine = true,
                    label = { Text(stringResource(Res.string.phone)) }, placeholder = { Text("01xxxxxxxxx") }, textStyle = LtrField,
                    keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Phone), modifier = wide,
                )
                Button(onClick = { dispatch(LoginIntent.SendCode) }, enabled = !state.busy, modifier = tall) { Text(stringResource(Res.string.send_code)) }
                if (kind == AppKind.ALL) TextButton(onClick = { dispatch(LoginIntent.UsePassword) }, modifier = wide) { Text(stringResource(Res.string.method_password)) }
                else TextButton(onClick = { dispatch(LoginIntent.UseInstitution) }, modifier = wide) { Text(stringResource(Res.string.method_institution)) }
            }
            LoginStep.CODE -> {
                Text(stringResource(Res.string.code_sent_to, "\u2066${state.destination}\u2069"))
                if (state.beta) Text(stringResource(Res.string.beta_code_note), style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant)
                OutlinedTextField(
                    value = state.code, onValueChange = { dispatch(LoginIntent.CodeChanged(it)) }, singleLine = true,
                    label = { Text(stringResource(Res.string.code)) }, textStyle = LtrField,
                    keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.NumberPassword), modifier = wide,
                )
                Button(onClick = { dispatch(LoginIntent.Verify) }, enabled = !state.busy && state.code.length == 6, modifier = tall) { Text(stringResource(Res.string.verify)) }
                TextButton(onClick = { dispatch(LoginIntent.SendCode) }, enabled = !state.busy, modifier = wide) { Text(stringResource(Res.string.resend)) }
                if (kind != AppKind.ALL) TextButton(onClick = { dispatch(LoginIntent.UsePhone) }, modifier = wide) { Text(stringResource(Res.string.change_phone)) }
            }
            LoginStep.ACCOUNT -> {
                Text(stringResource(if (kind == AppKind.PARENT) Res.string.choose_place_parent else Res.string.choose_place), style = MaterialTheme.typography.titleMedium)
                state.accounts.forEach { AccountCard(it, it.tenantName.resolve(language), !state.busy) { dispatch(LoginIntent.Choose(it)) } }
            }
            LoginStep.PASSWORD -> {
                OutlinedTextField(
                    value = state.login, onValueChange = { dispatch(LoginIntent.LoginChanged(it)) }, singleLine = true,
                    label = { Text(stringResource(Res.string.login)) }, textStyle = LtrField, modifier = wide,
                )
                OutlinedTextField(
                    value = state.password, onValueChange = { dispatch(LoginIntent.PasswordChanged(it)) }, singleLine = true,
                    label = { Text(stringResource(Res.string.password)) }, textStyle = LtrField, visualTransformation = PasswordVisualTransformation(),
                    keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Password), modifier = wide,
                )
                if (state.totpRequired) {
                    OutlinedTextField(
                        value = state.totpCode, onValueChange = { dispatch(LoginIntent.TotpChanged(it)) }, singleLine = true,
                        label = { Text(stringResource(Res.string.totp)) }, textStyle = LtrField,
                        keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.NumberPassword), modifier = wide,
                    )
                }
                Button(onClick = { dispatch(LoginIntent.SignIn) }, enabled = !state.busy, modifier = tall) { Text(stringResource(Res.string.sign_in)) }
                TextButton(onClick = { dispatch(LoginIntent.UsePhone) }, modifier = wide) { Text(stringResource(Res.string.method_otp)) }
            }
        }

        state.error?.let { Text(stringResource(errorText(it)), wide, color = MaterialTheme.colorScheme.error, textAlign = TextAlign.Center) }
        if (state.busy) CircularProgressIndicator(Modifier.align(Alignment.CenterHorizontally))
        val named = state.step in setOf(LoginStep.PHONE, LoginStep.CODE, LoginStep.PASSWORD) && state.institutionName.isNotEmpty()
        if (named && !state.tenantFixed) TextButton(onClick = { dispatch(LoginIntent.ChangeTenant) }, modifier = wide) { Text(stringResource(Res.string.change_tenant)) }
        if (state.stage.isNotEmpty() && state.step != LoginStep.STAGE) {
            TextButton(onClick = { dispatch(LoginIntent.BackToStage) }, modifier = wide) { Text(stringResource(Res.string.stage_back)) }
        }
    }
}

@Composable
private fun AccountCard(account: QuickAccount, detail: String, enabled: Boolean, onClick: () -> Unit) {
    Card(Modifier.fillMaxWidth().clickable(enabled = enabled, role = Role.Button, onClick = onClick)) {
        Row(Modifier.padding(14.dp), verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(12.dp)) {
            Avatar(account.displayName)
            Column(Modifier.weight(1f)) {
                Text(account.displayName, style = MaterialTheme.typography.titleSmall)
                Text(detail, style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant)
            }
            LineIcon(IconPaths.ChevronRight, null, size = 20.dp, tint = MaterialTheme.colorScheme.onSurfaceVariant, mirrored = true)
        }
    }
}

/** A person's first letter on the app's colour. */
@Composable
internal fun Avatar(name: String) {
    Box(Modifier.size(44.dp).clip(RoundedCornerShape(50)).background(MaterialTheme.colorScheme.primaryContainer), contentAlignment = Alignment.Center) {
        Text(name.trim().take(1), style = MaterialTheme.typography.titleMedium, color = MaterialTheme.colorScheme.onPrimaryContainer)
    }
}
