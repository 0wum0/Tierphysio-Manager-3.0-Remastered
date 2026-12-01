# TheraPano Admin (Android, nativ)

Jetpack-Compose-App für den SaaS-Admin. Details/Architektur: `claude-obsidian/06-saas/saas-admin-android-app.md`.

Build: `ANDROID_HOME=/opt/android-sdk gradle :app:assembleRelease` (Signatur über gitignorierte `keystore.properties`).
Fertige APK: `releases/TheraPano-Admin-v2.0.0.apk`. Backend: `/api/admin/v1/*` (Token-Login) muss deployt sein.
