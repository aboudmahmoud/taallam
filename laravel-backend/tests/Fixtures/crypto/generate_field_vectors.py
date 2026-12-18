"""
Compatibility vectors for App\\Platform\\Crypto\\FieldEncryptor (P01-T12).

No JVM is available where these were made, so they are built from the documented Kotlin
format (platform/crypto/FieldEncryptor.kt) with an independent implementation (Python
`cryptography`), not by running the Kotlin code:

  ciphertext = base64(0x01 | IV (12 bytes) | AES-256-GCM(key, IV, utf8(plain)) with 128-bit tag)
  derivedKey(label) = HMAC-SHA256(key, utf8(label))
  keyed hash (e.g. national-id) = hex(HMAC-SHA256(derivedKey(label), utf8(value)))

Re-run: python3 -I generate_field_vectors.py > field-encryptor-vectors.json
The key below is a test key only.
"""
import base64, hashlib, hmac, json
from cryptography.hazmat.primitives.ciphers.aead import AESGCM

KEY_B64 = "dGFhbGxhbS10ZXN0LWZpZWxkLWtleS0zMi1ieXRlcyE="  # "taallam-test-field-key-32-bytes!"
key = base64.b64decode(KEY_B64)
assert len(key) == 32

plains = [
    "",
    "29001011234567",
    "ملاحظة طبية: حساسية من البنسلين",
    "JBSWY3DPEHPK3PXP",
    "👩‍🏫 teacher",
    "x" * 1000,
]
vectors = []
for i, plain in enumerate(plains):
    iv = hashlib.sha256(f"iv-{i}".encode()).digest()[:12]
    ct = AESGCM(key).encrypt(iv, plain.encode("utf-8"), None)
    vectors.append({"plain": plain, "iv": iv.hex(), "ciphertext": base64.b64encode(b"\x01" + iv + ct).decode()})

def derived(label):
    return hmac.new(key, label.encode("utf-8"), hashlib.sha256).digest()

labels = ["files", "file-links", "national-id", "id-card", "nursery-pickup", "bubble-sheet", "form-participation", "tutoring-check-in"]
good = vectors[1]["ciphertext"]
raw = bytearray(base64.b64decode(good))
tampered = bytearray(raw); tampered[-1] ^= 0x01
wrong_version = bytearray(raw); wrong_version[0] = 2

print(json.dumps({
    "source": "built from the documented Kotlin format with Python cryptography (no JVM available)",
    "key": KEY_B64,
    "encrypt": vectors,
    "derivedKeys": {label: derived(label).hex() for label in labels},
    "keyedHashes": [
        {"label": "national-id", "value": "29001011234567",
         "hex": hmac.new(derived("national-id"), b"29001011234567", hashlib.sha256).hexdigest()},
    ],
    "invalid": {
        "tampered": base64.b64encode(bytes(tampered)).decode(),
        "wrongVersion": base64.b64encode(bytes(wrong_version)).decode(),
        "truncated": base64.b64encode(bytes(raw[:20])).decode(),
        "notBase64": "***",
    },
}, ensure_ascii=False, indent=2))
