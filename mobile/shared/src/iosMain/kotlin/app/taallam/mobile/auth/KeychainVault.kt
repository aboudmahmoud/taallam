@file:OptIn(ExperimentalForeignApi::class, BetaInteropApi::class)

package app.taallam.mobile.auth

import kotlinx.cinterop.BetaInteropApi
import kotlinx.cinterop.ExperimentalForeignApi
import kotlinx.cinterop.alloc
import kotlinx.cinterop.memScoped
import kotlinx.cinterop.ptr
import kotlinx.cinterop.value
import platform.CoreFoundation.CFDictionaryCreateMutable
import platform.CoreFoundation.CFDictionarySetValue
import platform.CoreFoundation.CFMutableDictionaryRef
import platform.CoreFoundation.CFRelease
import platform.CoreFoundation.CFTypeRefVar
import platform.CoreFoundation.kCFBooleanTrue
import platform.CoreFoundation.kCFTypeDictionaryKeyCallBacks
import platform.CoreFoundation.kCFTypeDictionaryValueCallBacks
import platform.Foundation.CFBridgingRelease
import platform.Foundation.CFBridgingRetain
import platform.Foundation.NSData
import platform.Foundation.NSString
import platform.Foundation.NSUTF8StringEncoding
import platform.Foundation.create
import platform.Foundation.dataUsingEncoding
import platform.Security.SecItemAdd
import platform.Security.SecItemCopyMatching
import platform.Security.SecItemDelete
import platform.Security.errSecSuccess
import platform.Security.kSecAttrAccessible
import platform.Security.kSecAttrAccessibleAfterFirstUnlockThisDeviceOnly
import platform.Security.kSecAttrAccount
import platform.Security.kSecClass
import platform.Security.kSecClassGenericPassword
import platform.Security.kSecReturnData
import platform.Security.kSecValueData

/** The session in the iOS Keychain, for this device only: it is in no backup and on no other phone. */
class KeychainVault : SessionVault {
    private val account = "taallam.session"

    private fun <T> query(block: (CFMutableDictionaryRef?) -> T): T {
        val name = CFBridgingRetain(account)
        val dictionary = CFDictionaryCreateMutable(null, 0, kCFTypeDictionaryKeyCallBacks.ptr, kCFTypeDictionaryValueCallBacks.ptr)
        try {
            CFDictionarySetValue(dictionary, kSecClass, kSecClassGenericPassword)
            CFDictionarySetValue(dictionary, kSecAttrAccount, name)
            return block(dictionary)
        } finally {
            CFRelease(dictionary)
            CFRelease(name)
        }
    }

    override fun load(): String? = query { q ->
        CFDictionarySetValue(q, kSecReturnData, kCFBooleanTrue)
        memScoped {
            val found = alloc<CFTypeRefVar>()
            if (SecItemCopyMatching(q, found.ptr) != errSecSuccess) return@memScoped null
            (CFBridgingRelease(found.value) as? NSData)?.let { NSString.create(it, NSUTF8StringEncoding) as String? }
        }
    }

    override fun save(value: String?) {
        query { SecItemDelete(it) }
        val data = value?.let { NSString.create(string = it).dataUsingEncoding(NSUTF8StringEncoding) } ?: return
        val kept = CFBridgingRetain(data)
        query { q ->
            CFDictionarySetValue(q, kSecValueData, kept)
            CFDictionarySetValue(q, kSecAttrAccessible, kSecAttrAccessibleAfterFirstUnlockThisDeviceOnly)
            SecItemAdd(q, null)
        }
        CFRelease(kept)
    }
}
