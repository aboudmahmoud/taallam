/**
 * Technical platform shared by every business module (context, persistence, security, outbox, web). Declared OPEN so
 * all of its sub-packages may be used by modules; it must never depend on a business module.
 */
@ApplicationModule(type = ApplicationModule.Type.OPEN)
package app.taallam.platform;

import org.springframework.modulith.ApplicationModule;
