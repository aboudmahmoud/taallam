"""
MySQL types of the PostgreSQL `text` columns (P02-T02, 04 §2–§3). Kotlin validates few
lengths, so a size comes from, in order: an explicit limit in the Kotlin services or the
OpenAPI contract (quoted below), the values a CHECK allows, or the kind of value. Codes,
keys, hashes and identifiers that take part in unique indexes are compared byte for byte
(utf8mb4_bin) as PostgreSQL compares text; e-mail addresses are case-insensitive
(lower(email) unique in PostgreSQL). Every text column must be listed: an unknown name stops
the generator.
"""

BIN = 'utf8mb4_bin'
CI = 'utf8mb4_0900_ai_ci'

def s(n, collation=None): return ('string', n, collation)
def ch(n, collation=None): return ('char', n, collation)
TEXT = ('text', None, None)
MEDIUM = ('mediumText', None, None)

ENUM = s(64)          # upper-case enum values, also those without a CHECK
CODE = s(64, BIN)     # codes and keys people type or the system makes (Kotlin limits 20–60)
HASH = s(128, BIN)    # hex SHA-256 / HMAC (64) with room for another scheme
EXTERNAL = s(191, BIN)  # ids and references from gateways, devices and clients
NAME = s(200)         # names of people and things (Kotlin limits 120–200)
URL = s(2048)

TYPES = {
    # enum-like values
    **{n: ENUM for n in [
        'absent_policy', 'audience', 'batch_status', 'billing_cycle', 'bloom_level', 'borrower_type', 'category',
        'channel', 'deployment', 'direction', 'doc_type', 'entity', 'entity_type', 'excused_policy', 'from_status',
        'gateway', 'gender', 'holder_type', 'institution_type', 'kind', 'late_policy', 'learner_type', 'method', 'mode',
        'mood', 'op_type', 'owner_type', 'pay_at', 'pay_basis', 'period_kind', 'person_type', 'platform', 'pricing',
        'priority', 'provider', 'purpose', 'rank_method', 'rating', 'relation', 'role', 'rounding', 'scale_kind',
        'scope_type', 'severity', 'source', 'special', 'new_special', 'old_special', 'status', 'to_status', 'track',
        'type', 'value_type', 'verification', 'result', 'religion', 'blood_type', 'action',
    ]},
    'aggregate_type': s(100), 'event_type': s(150),
    'letter': s(16), 'final_letter': s(16),            # grade letters (university Rules: short labels)
    'lang': s(16), 'language': s(16), 'locale': s(16),
    'currency': ch(3),                                  # ISO 4217 (CurrencyCode)
    'period': s(32),                                     # payroll/settlement period, e.g. 2026-01
    'scope': s(191, BIN),                                # finance number sequence scope
    # codes and keys
    **{n: CODE for n in [
        'barcode', 'category_key', 'code', 'event_key', 'flag_key', 'key', 'plan_key', 'role_key', 'rule_key',
        'scope_key', 'source_key', 'stage_key', 'type_key', 'student_code', 'staff_code', 'login_code', 'number',
        'receipt_number', 'sku', 'idempotency_key', 'client_msg_id', 'client_op_id', 'instance_id', 'session_id',
        'request_id', 'label',
    ]},
    'prefix': s(16, BIN), 'isbn': s(32, BIN), 'national_id_last4': s(8, BIN), 'vehicle_plate': s(32),
    'app_version': s(32), 'policy_version': s(32), 'terms_version': s(32), 'color': s(32), 'model': s(100),
    'permission': s(191, BIN), 'consumer': s(255, BIN), 'dedup_key': s(191, BIN), 'direct_key': s(191, BIN),
    'device_key': s(200, BIN),                           # NotificationService: deviceId ≤ 200
    'device_id': s(200, BIN),
    'merchant_ref': EXTERNAL, 'gateway_txn_id': EXTERNAL, 'provider_ref': EXTERNAL, 'provider_msg_id': EXTERNAL,
    'reference': EXTERNAL,
    # hashes and secrets
    **{n: HASH for n in ['code_hash', 'national_id_hash', 'person_hash', 'phone_hash', 'request_hash', 'token_hash', 'sha256']},
    'password_hash': s(255, BIN), 'totp_secret': s(255, BIN),
    'push_token': TEXT,                                  # NotificationService: pushToken ≤ 4096; prefix index
    # people and contact
    'email': s(191, CI), 'phone': s(32), 'phone_e164': s(32, BIN), 'guardian_phone': s(32),
    'destination': s(191, BIN),                         # OTP destination: phone or e-mail
    'ip': s(45), 'user_agent': TEXT,
    **{n: NAME for n in [
        'display_name', 'full_name', 'holder_name', 'name', 'person_name', 'operator_name', 'device_name', 'job_title',
        'occupation', 'institution', 'previous_school', 'signatory', 'variant_label',
    ]},
    'nationality': s(100), 'file_name': s(255),          # contract: fileName ≤ 255
    'title': s(500),                                     # Library: title ≤ 300; content titles ≤ 200
    'subject': s(255), 'location': s(255), 'address': s(500), 'mime': s(255), 'content_type': s(255),
    'storage_key': s(1024, BIN),
    # links
    **{n: URL for n in ['checkout_url', 'host_url', 'join_url', 'online_url', 'video_url', 'deep_link']},
    # free text (Kotlin/contract limits 500–20 000 characters)
    **{n: TEXT for n in [
        'action_taken', 'alert_summary', 'body', 'cancel_reason', 'comment', 'content', 'decision_comment',
        'decision_reason', 'description', 'details', 'error', 'last_error', 'excuse_reason', 'feedback', 'justification',
        'note', 'notes', 'reason', 'reject_reason', 'response', 'response_body', 'review_comment', 'review_note',
        'receipt_footer', 'search_text', 'text', 'void_reason',
        # ciphertexts: base64(1 + 12 + n + 16) of free text
        'allergies_enc', 'applicant_enc', 'conditions_enc', 'emergency_contacts_enc', 'guardian_enc', 'medications_enc',
        'national_id_enc',
    ]},
    # documents: Templates allows html ≤ 1 000 000 and css ≤ 500 000 characters
    'css': MEDIUM, 'html': MEDIUM, 'template': TEXT,
}

def text_type(table, column):
    try:
        return TYPES[column]
    except KeyError:
        raise ValueError(f'no MySQL type for text column {table}.{column}: add it to column_types.py') from None
