package app.taallam.mobile.ui

import app.taallam.mobile.resources.Res
import app.taallam.mobile.resources.error_account_locked
import app.taallam.mobile.resources.error_invalid_amount
import app.taallam.mobile.resources.error_not_driver
import app.taallam.mobile.resources.error_trip_ended
import app.taallam.mobile.resources.error_top_up_part_paid
import app.taallam.mobile.resources.error_feature_disabled
import app.taallam.mobile.resources.error_gateway
import app.taallam.mobile.resources.error_invalid_credentials
import app.taallam.mobile.resources.error_invalid_phone
import app.taallam.mobile.resources.error_mfa_invalid
import app.taallam.mobile.resources.error_mfa_required
import app.taallam.mobile.resources.error_network
import app.taallam.mobile.resources.error_not_found
import app.taallam.mobile.resources.error_otp_invalid
import app.taallam.mobile.resources.error_rate_limited
import app.taallam.mobile.resources.error_unknown
import app.taallam.mobile.resources.error_submission_empty
import app.taallam.mobile.resources.error_submission_closed
import app.taallam.mobile.resources.error_already_submitted
import app.taallam.mobile.resources.error_resubmit_closed
import app.taallam.mobile.resources.error_already_graded
import app.taallam.mobile.resources.error_download_corrupt
import app.taallam.mobile.resources.error_file_too_large
import app.taallam.mobile.resources.error_too_many_files
import app.taallam.mobile.resources.error_taught_in_future
import app.taallam.mobile.resources.error_class_not_taught
import app.taallam.mobile.resources.error_forbidden
import app.taallam.mobile.resources.error_attempt_closed
import app.taallam.mobile.resources.error_attempt_elsewhere
import app.taallam.mobile.resources.error_appeal_window
import app.taallam.mobile.resources.error_appeal_exists
import app.taallam.mobile.resources.error_invalid_reason
import app.taallam.mobile.resources.role_accountant
import app.taallam.mobile.resources.role_branch_manager
import app.taallam.mobile.resources.role_external_learner
import app.taallam.mobile.resources.role_owner
import app.taallam.mobile.resources.role_parent
import app.taallam.mobile.resources.role_registrar
import app.taallam.mobile.resources.role_student
import app.taallam.mobile.resources.role_supervisor
import app.taallam.mobile.resources.role_teacher
import app.taallam.mobile.resources.error_body_required
import app.taallam.mobile.resources.error_chat_blocked
import app.taallam.mobile.resources.error_chat_direct
import app.taallam.mobile.resources.error_chat_disabled
import app.taallam.mobile.resources.error_chat_hours
import app.taallam.mobile.resources.error_chat_policy
import app.taallam.mobile.resources.error_chat_quiet
import app.taallam.mobile.resources.error_file_rejected
import app.taallam.mobile.resources.error_message_blocked
import app.taallam.mobile.resources.error_message_too_long
import app.taallam.mobile.resources.error_read_only
import app.taallam.mobile.resources.error_subject_required
import app.taallam.mobile.resources.error_ticket_closed
import app.taallam.mobile.resources.error_version_conflict
import app.taallam.mobile.resources.error_consent_required
import app.taallam.mobile.resources.error_already_booked
import app.taallam.mobile.resources.error_session_closed
import app.taallam.mobile.resources.error_too_late
import app.taallam.mobile.resources.error_learner_required
import app.taallam.mobile.resources.error_prerequisite
import app.taallam.mobile.resources.error_credit_limit
import app.taallam.mobile.resources.error_time_clash
import app.taallam.mobile.resources.error_registration_closed
import app.taallam.mobile.resources.error_drop_closed
import app.taallam.mobile.resources.error_suspended
import app.taallam.mobile.resources.error_already_registered
import app.taallam.mobile.resources.error_too_many_codes
import app.taallam.mobile.resources.error_no_account
import app.taallam.mobile.resources.error_no_parent_account
import app.taallam.mobile.resources.error_no_student_account
import app.taallam.mobile.resources.error_tenant_suspended
import org.jetbrains.compose.resources.StringResource

/** Maps stable server problem codes to localized messages. */
fun errorText(code: String): StringResource = when (code) {
    "invalid-phone" -> Res.string.error_invalid_phone
    "gateway-error", "gateway-unavailable" -> Res.string.error_gateway
    "invalid-credentials" -> Res.string.error_invalid_credentials
    "account-locked" -> Res.string.error_account_locked
    "otp-invalid" -> Res.string.error_otp_invalid
    "mfa-required" -> Res.string.error_mfa_required
    "mfa-invalid" -> Res.string.error_mfa_invalid
    "rate-limited" -> Res.string.error_rate_limited
    "not-found" -> Res.string.error_not_found
    "network" -> Res.string.error_network
    "submission-empty" -> Res.string.error_submission_empty
    "submission-closed" -> Res.string.error_submission_closed
    "already-submitted" -> Res.string.error_already_submitted
    "resubmit-closed" -> Res.string.error_resubmit_closed
    "already-graded" -> Res.string.error_already_graded
    "download-corrupt" -> Res.string.error_download_corrupt
    "file-too-large" -> Res.string.error_file_too_large
    "too-many-files" -> Res.string.error_too_many_files
    "taught-in-future" -> Res.string.error_taught_in_future
    "class-not-taught" -> Res.string.error_class_not_taught
    "forbidden" -> Res.string.error_forbidden
    "attempt-closed" -> Res.string.error_attempt_closed
    "attempt-active-elsewhere", "session-superseded" -> Res.string.error_attempt_elsewhere
    "appeal-window-closed" -> Res.string.error_appeal_window
    "appeal-exists" -> Res.string.error_appeal_exists
    "invalid-reason" -> Res.string.error_invalid_reason
    "chat-policy-denied" -> Res.string.error_chat_policy
    "chat-direct-not-allowed" -> Res.string.error_chat_direct
    "chat-outside-hours" -> Res.string.error_chat_hours
    "chat-quiet-hours" -> Res.string.error_chat_quiet
    "chat-disabled" -> Res.string.error_chat_disabled
    "chat-blocked" -> Res.string.error_chat_blocked
    "message-blocked" -> Res.string.error_message_blocked
    "observer-read-only", "conversation-read-only", "staff-only" -> Res.string.error_read_only
    "message-too-long" -> Res.string.error_message_too_long
    "file-rejected", "not-an-image", "not-audio" -> Res.string.error_file_rejected
    "subject-required" -> Res.string.error_subject_required
    "body-required" -> Res.string.error_body_required
    "ticket-closed" -> Res.string.error_ticket_closed
    "stale-version" -> Res.string.error_version_conflict
    "guardian-consent-required" -> Res.string.error_consent_required
    "already-booked" -> Res.string.error_already_booked
    "session-closed" -> Res.string.error_session_closed
    "too-late" -> Res.string.error_too_late
    "learner-required" -> Res.string.error_learner_required
    "prerequisite-unmet" -> Res.string.error_prerequisite
    "credit-limit" -> Res.string.error_credit_limit
    "time-clash" -> Res.string.error_time_clash
    "registration-closed" -> Res.string.error_registration_closed
    "drop-closed" -> Res.string.error_drop_closed
    "suspended" -> Res.string.error_suspended
    "already-registered" -> Res.string.error_already_registered
    "too-many-codes" -> Res.string.error_too_many_codes
    "tenant-suspended" -> Res.string.error_tenant_suspended
    "invalid-amount" -> Res.string.error_invalid_amount
    "not-the-driver" -> Res.string.error_not_driver
    "trip-ended" -> Res.string.error_trip_ended
    "top-up-part-paid" -> Res.string.error_top_up_part_paid
    "feature-disabled" -> Res.string.error_feature_disabled
    "no-student-account" -> Res.string.error_no_student_account
    "no-account" -> Res.string.error_no_account
    "no-parent-account" -> Res.string.error_no_parent_account
    else -> Res.string.error_unknown
}

fun roleText(key: String): StringResource? = when (key) {
    "owner" -> Res.string.role_owner
    "branch-manager" -> Res.string.role_branch_manager
    "supervisor" -> Res.string.role_supervisor
    "teacher" -> Res.string.role_teacher
    "student" -> Res.string.role_student
    "parent" -> Res.string.role_parent
    "accountant" -> Res.string.role_accountant
    "registrar" -> Res.string.role_registrar
    "external-learner" -> Res.string.role_external_learner
    else -> null
}
