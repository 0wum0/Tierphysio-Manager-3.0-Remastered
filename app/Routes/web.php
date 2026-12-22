<?php

declare(strict_types=1);

use App\Controllers\AuthController;
use App\Controllers\DashboardController;
use App\Controllers\PatientController;
use App\Controllers\OwnerController;
use App\Controllers\InvoiceController;
use App\Controllers\SettingsController;
use App\Controllers\ProfileController;
use App\Controllers\UiSettingsController;
use App\Controllers\NotificationController;
use App\Controllers\CronController;
use App\Controllers\CronAdminController;
use App\Controllers\CronPixelController;
use App\Controllers\HomeworkController;
use App\Controllers\ReminderDunningController;
use App\Controllers\MobileApiController;
use App\Controllers\BefundbogenController;
use App\Controllers\ExpenseController;
use App\Controllers\CourseController;
use App\Controllers\DogschoolDashboardController;
use App\Controllers\AttendanceController;
use App\Controllers\PackageController;
use App\Controllers\LeadController;
use App\Controllers\ConsentController;
use App\Controllers\DogschoolReportController;
use App\Controllers\TrainingPlanController;
use App\Controllers\CourseCategoryController;
use App\Controllers\TrainerController;
use App\Controllers\OnlineBookingController;
use App\Controllers\DogschoolInvoiceController;
use App\Controllers\DatevExportController;
use App\Controllers\EventController;
use App\Controllers\FeedbackController;
use App\Controllers\PainPoint3dController;

/** @var \App\Core\Router $router */

// ── Mobile REST API (Bearer Token) ───────────────────────────────────
$router->post('/api/mobile/login',  [MobileApiController::class, 'login']);
$router->post('/api/mobile/logout', [MobileApiController::class, 'logout']);
$router->get('/api/mobile/me',      [MobileApiController::class, 'me']);
$router->get('/api/mobile/dashboard', [MobileApiController::class, 'dashboard']);
// Support-Chat mit TheraPano (Praxis-App V2, Android + iOS) — spezifische Pfade vor {id}
$router->get('/api/mobile/support',                  [MobileApiController::class, 'supportList']);
$router->post('/api/mobile/support',                 [MobileApiController::class, 'supportCreate']);
$router->get('/api/mobile/support/file/{id}',        [MobileApiController::class, 'supportFile']);
$router->get('/api/mobile/support/{id}/attachment',  [MobileApiController::class, 'supportAttachment']);
$router->post('/api/mobile/support/{id}/reply',      [MobileApiController::class, 'supportReply']);
$router->post('/api/mobile/support/{id}/status',     [MobileApiController::class, 'supportStatus']);
$router->get('/api/mobile/support/{id}',             [MobileApiController::class, 'supportThread']);

$router->get('/api/mobile/patients',          [MobileApiController::class, 'patientsList']);
$router->post('/api/mobile/patients',         [MobileApiController::class, 'patientCreate']);
$router->get('/api/mobile/patients/{id}',     [MobileApiController::class, 'patientShow']);
$router->post('/api/mobile/patients/{id}',    [MobileApiController::class, 'patientUpdate']);
$router->get('/api/mobile/patients/{id}/timeline',          [MobileApiController::class, 'patientTimeline']);
$router->post('/api/mobile/patients/{id}/timeline',         [MobileApiController::class, 'patientTimelineCreate']);
$router->post('/api/mobile/patients/{id}/timeline/upload',  [MobileApiController::class, 'patientTimelineUpload']);
$router->post('/api/mobile/patients/{id}/timeline/{eid}/delete', [MobileApiController::class, 'patientTimelineDelete']);

// ── 3D Schmerzanalyse (Phase 4) ──────────────────────────────────────────
$router->get ('/api/mobile/patients/{id}/schmerzpunkte',                [MobileApiController::class, 'patientSchmerzpunkteList']);
$router->post('/api/mobile/patients/{id}/schmerzpunkte',                [MobileApiController::class, 'patientSchmerzpunkteSave']);
$router->post('/api/mobile/patients/{id}/schmerzpunkte/{pid}/loeschen', [MobileApiController::class, 'patientSchmerzpunkteDelete']);

$router->get('/api/mobile/owners',        [MobileApiController::class, 'ownersList']);
$router->post('/api/mobile/owners',       [MobileApiController::class, 'ownerCreate']);
$router->get('/api/mobile/owners/{id}',   [MobileApiController::class, 'ownerShow']);
$router->post('/api/mobile/owners/{id}',  [MobileApiController::class, 'ownerUpdate']);

$router->get('/api/mobile/invoices',             [MobileApiController::class, 'invoicesList']);
$router->post('/api/mobile/invoices',            [MobileApiController::class, 'invoiceCreate']);
$router->get('/api/mobile/invoices/stats',       [MobileApiController::class, 'invoiceStats']);
$router->get('/api/mobile/invoices/{id}',        [MobileApiController::class, 'invoiceShow']);
$router->post('/api/mobile/invoices/{id}/status',[MobileApiController::class, 'invoiceUpdateStatus']);
$router->post('/api/mobile/invoices/{id}/storno', [MobileApiController::class, 'invoiceStorno']);

$router->get('/api/mobile/appointments',      [MobileApiController::class, 'appointmentsList']);
$router->post('/api/mobile/appointments',     [MobileApiController::class, 'appointmentCreate']);
$router->post('/api/mobile/appointments/{id}',[MobileApiController::class, 'appointmentUpdate']);
$router->post('/api/mobile/appointments/{id}/loeschen', [MobileApiController::class, 'appointmentDelete']);

$router->get('/api/mobile/treatment-types', [MobileApiController::class, 'treatmentTypes']);
$router->get('/api/mobile/settings',        [MobileApiController::class, 'settingsGet']);

$router->get('/api/mobile/nachrichten',                          [MobileApiController::class, 'messageThreads']);
$router->post('/api/mobile/nachrichten',                         [MobileApiController::class, 'messageCreate']);
$router->get('/api/mobile/nachrichten/ungelesen',                [MobileApiController::class, 'messageUnread']);
$router->get('/api/mobile/nachrichten/{id}',                     [MobileApiController::class, 'messageThread']);
$router->post('/api/mobile/nachrichten/{id}/antworten',          [MobileApiController::class, 'messageReply']);
$router->post('/api/mobile/nachrichten/{id}/status',             [MobileApiController::class, 'messageSetStatus']);
$router->post('/api/mobile/nachrichten/{id}/loeschen',           [MobileApiController::class, 'messageDelete']);
$router->get('/api/mobile/patients/{id}/portal-threads',         [MobileApiController::class, 'portalThreadsByPatient']);

// ── Mobile API v2 — Extended endpoints ──────────────────────────────

// Util
$router->get('/api/mobile/ping',                              [MobileApiController::class, 'ping']);
$router->get('/api/mobile/notifications',                     [MobileApiController::class, 'notificationSummary']);
$router->get('/api/mobile/search',                            [MobileApiController::class, 'globalSearch']);

// Invoices — extended
$router->post('/api/mobile/invoices/{id}/update',             [MobileApiController::class, 'invoiceUpdate']);
$router->post('/api/mobile/invoices/{id}/loeschen',           [MobileApiController::class, 'invoiceDelete']);
$router->get('/api/mobile/invoices/{id}/pdf',                 [MobileApiController::class, 'invoicePdfUrl']);
$router->post('/api/mobile/invoices/{id}/senden',             [MobileApiController::class, 'invoiceSendEmail']);

// Reminders
$router->get('/api/mobile/erinnerungen',                      [MobileApiController::class, 'remindersList']);
$router->get('/api/mobile/invoices/{id}/erinnerungen',        [MobileApiController::class, 'remindersForInvoice']);
$router->post('/api/mobile/invoices/{id}/erinnerungen',       [MobileApiController::class, 'reminderCreate']);
$router->post('/api/mobile/invoices/{id}/erinnerungen/{rid}/loeschen', [MobileApiController::class, 'reminderDelete']);
$router->post('/api/mobile/invoices/{id}/erinnerungen/{rid}/senden',   [MobileApiController::class, 'reminderSendEmail']);
$router->get('/api/mobile/ueberfaellig',                      [MobileApiController::class, 'overdueAlerts']);

// Dunnings
$router->get('/api/mobile/mahnungen',                         [MobileApiController::class, 'dunningsList']);
$router->get('/api/mobile/invoices/{id}/mahnungen',           [MobileApiController::class, 'dunningsForInvoice']);
$router->post('/api/mobile/invoices/{id}/mahnungen',          [MobileApiController::class, 'dunningCreate']);
$router->post('/api/mobile/invoices/{id}/mahnungen/{did}/loeschen', [MobileApiController::class, 'dunningDelete']);
$router->post('/api/mobile/invoices/{id}/mahnungen/{did}/senden',   [MobileApiController::class, 'dunningSendEmail']);

// Google Calendar Sync
$router->get('/api/mobile/google-sync/status',                [MobileApiController::class, 'googleSyncStatus']);
$router->post('/api/mobile/google-sync/pull',                 [MobileApiController::class, 'googleSyncPull']);
$router->post('/api/mobile/google-sync/push',                 [MobileApiController::class, 'googleSyncPush']);

// Patients — extended
$router->post('/api/mobile/patients/{id}/loeschen',           [MobileApiController::class, 'patientDelete']);
$router->post('/api/mobile/patients/{id}/foto',               [MobileApiController::class, 'patientPhotoUpload']);
$router->get('/api/mobile/patients/{id}/foto/{file}',         [MobileApiController::class, 'mediaServePhoto']);
$router->get('/api/mobile/patients/{id}/media/{file}',        [MobileApiController::class, 'mediaServeFile']);
$router->post('/api/mobile/patients/{id}/timeline/{eid}/update', [MobileApiController::class, 'patientTimelineUpdate']);

// Owners — extended
$router->post('/api/mobile/owners/{id}/loeschen',             [MobileApiController::class, 'ownerDelete']);
$router->get('/api/mobile/owners/{id}/rechnungen',            [MobileApiController::class, 'ownerInvoices']);
$router->get('/api/mobile/owners/{id}/patienten',             [MobileApiController::class, 'ownerPatients']);

// Appointments — extended
$router->get('/api/mobile/appointments/heute',                [MobileApiController::class, 'appointmentToday']);
$router->get('/api/mobile/appointments/{id}',                 [MobileApiController::class, 'appointmentShow']);
$router->post('/api/mobile/appointments/{id}/status',         [MobileApiController::class, 'appointmentStatusUpdate']);

// Waitlist
$router->get('/api/mobile/warteliste',                        [MobileApiController::class, 'waitlistList']);
$router->post('/api/mobile/warteliste',                       [MobileApiController::class, 'waitlistAdd']);
$router->post('/api/mobile/warteliste/{id}/loeschen',         [MobileApiController::class, 'waitlistDelete']);
$router->post('/api/mobile/warteliste/{id}/einplanen',        [MobileApiController::class, 'waitlistSchedule']);

// Treatment types — full CRUD
$router->get('/api/mobile/behandlungsarten/{id}',             [MobileApiController::class, 'treatmentTypeShow']);
$router->post('/api/mobile/behandlungsarten',                 [MobileApiController::class, 'treatmentTypeCreate']);
$router->post('/api/mobile/behandlungsarten/{id}/update',     [MobileApiController::class, 'treatmentTypeUpdate']);
$router->post('/api/mobile/behandlungsarten/{id}/loeschen',   [MobileApiController::class, 'treatmentTypeDelete']);

// App-Erweiterungen (Bearer auth)
$router->get('/api/mobile/features',                          [MobileApiController::class, 'features']);
$router->post('/api/mobile/diktat',                           [MobileApiController::class, 'dictation']);
$router->get('/api/mobile/touren',                            [MobileApiController::class, 'tours']);
$router->get('/api/mobile/connect',                           [MobileApiController::class, 'connectIndex']);
$router->get('/api/mobile/connect/faelle/{id}',               [MobileApiController::class, 'connectCase']);
$router->get('/api/mobile/connect/faelle/{id}/dokumente/{doc}', [MobileApiController::class, 'connectDownload']);
$router->post('/api/mobile/connect/faelle/{id}/dokumente',    [MobileApiController::class, 'connectUpload']);
$router->get('/api/mobile/tierarzt',                          [MobileApiController::class, 'vetIndex']);
$router->get('/api/mobile/tierarzt/patient/{id}',             [MobileApiController::class, 'vetPatient']);
$router->post('/api/mobile/tierarzt/patient/{id}/konsultation', [MobileApiController::class, 'vetStoreRecord']);
$router->post('/api/mobile/tierarzt/patient/{id}/impfung',    [MobileApiController::class, 'vetStoreVaccination']);
$router->get('/api/mobile/patients/{id}/unberechnete-termine', [MobileApiController::class, 'unbilledAppointments']);

// KI-Generierung (mobile — Bearer auth)
$router->post('/api/mobile/ai/generate',                      [MobileApiController::class, 'aiGenerate']);

// Users (admin only)
$router->get('/api/mobile/benutzer',                          [MobileApiController::class, 'usersList']);
$router->get('/api/mobile/benutzer/{id}',                     [MobileApiController::class, 'userShow']);
$router->post('/api/mobile/benutzer',                         [MobileApiController::class, 'userCreate']);
$router->post('/api/mobile/benutzer/{id}/update',             [MobileApiController::class, 'userUpdate']);
$router->post('/api/mobile/benutzer/{id}/deaktivieren',       [MobileApiController::class, 'userDeactivate']);
$router->get('/api/mobile/benutzer/{id}/tokens',              [MobileApiController::class, 'userApiTokens']);
$router->post('/api/mobile/benutzer/tokens/{tid}/widerrufen', [MobileApiController::class, 'userRevokeToken']);

// Settings — write (admin)
$router->post('/api/mobile/settings',                         [MobileApiController::class, 'settingsUpdate']);

// Analytics
$router->get('/api/mobile/analytics',                         [MobileApiController::class, 'analyticsOverview']);

// Homework (old simple list)
$router->get('/api/mobile/hausaufgaben',                      [MobileApiController::class, 'homeworkList']);
$router->get('/api/mobile/patients/{id}/hausaufgaben',        [MobileApiController::class, 'homeworkList']);
$router->get('/api/mobile/hausaufgaben/{id}',                 [MobileApiController::class, 'homeworkShow']);

// ── Owner Portal Admin API ───────────────────────────────────────────

// Portal user management
$router->get('/api/mobile/portal-admin/stats',                [MobileApiController::class, 'portalStats']);
$router->get('/api/mobile/portal-admin/benutzer',             [MobileApiController::class, 'portalUsersList']);
$router->get('/api/mobile/portal-admin/benutzer/{id}',        [MobileApiController::class, 'portalUserShow']);
$router->post('/api/mobile/portal-admin/einladen',            [MobileApiController::class, 'portalInvite']);
$router->post('/api/mobile/portal-admin/benutzer/{id}/neu-einladen',   [MobileApiController::class, 'portalResendInvite']);
$router->post('/api/mobile/portal-admin/benutzer/{id}/aktivieren',     [MobileApiController::class, 'portalActivate']);
$router->post('/api/mobile/portal-admin/benutzer/{id}/deaktivieren',   [MobileApiController::class, 'portalDeactivate']);
$router->post('/api/mobile/portal-admin/benutzer/{id}/loeschen',       [MobileApiController::class, 'portalUserDelete']);

// Portal owner overview (portal user + pets + exercises + homework plans)
$router->get('/api/mobile/portal-admin/besitzer/{id}/uebersicht', [MobileApiController::class, 'portalOwnerOverview']);

// Exercises (Übungen) per patient
$router->get('/api/mobile/portal-admin/patienten/{id}/uebungen',   [MobileApiController::class, 'exercisesList']);
$router->post('/api/mobile/portal-admin/patienten/{id}/uebungen',  [MobileApiController::class, 'exerciseCreate']);
$router->get('/api/mobile/portal-admin/uebungen/{id}',             [MobileApiController::class, 'exerciseShow']);
$router->post('/api/mobile/portal-admin/uebungen/{id}/update',     [MobileApiController::class, 'exerciseUpdate']);
$router->post('/api/mobile/portal-admin/uebungen/{id}/loeschen',   [MobileApiController::class, 'exerciseDelete']);

// Homework plans (Hausaufgabenpläne)
$router->get('/api/mobile/portal-admin/hausaufgabenplaene',                        [MobileApiController::class, 'homeworkPlanList']);
$router->post('/api/mobile/portal-admin/hausaufgabenplaene',                       [MobileApiController::class, 'homeworkPlanCreate']);
$router->get('/api/mobile/portal-admin/hausaufgabenplaene/{id}',                   [MobileApiController::class, 'homeworkPlanShow']);
$router->post('/api/mobile/portal-admin/hausaufgabenplaene/{id}/update',           [MobileApiController::class, 'homeworkPlanUpdate']);
$router->post('/api/mobile/portal-admin/hausaufgabenplaene/{id}/loeschen',         [MobileApiController::class, 'homeworkPlanDelete']);
$router->get('/api/mobile/portal-admin/hausaufgabenplaene/{id}/pdf',               [MobileApiController::class, 'homeworkPlanPdfUrl']);
$router->post('/api/mobile/portal-admin/hausaufgabenplaene/{id}/senden',           [MobileApiController::class, 'homeworkPlanSend']);

// Homework templates (read-only)
$router->get('/api/mobile/portal-admin/vorlagen',             [MobileApiController::class, 'homeworkTemplates']);

// Portal check-notifications (Besitzer hat Aufgabe/Übung abgehakt)
$router->get('/api/mobile/portal/feedback/neu',               [MobileApiController::class, 'portalFeedbackNew']);

// ── Profile ──────────────────────────────────────────────────────────
$router->get('/api/mobile/profil',                            [MobileApiController::class, 'profileGet']);
$router->post('/api/mobile/profil',                           [MobileApiController::class, 'profileUpdate']);
$router->post('/api/mobile/profil/passwort',                  [MobileApiController::class, 'profileChangePassword']);

// ── Therapy Care Pro (tcp) ───────────────────────────────────────────

// Progress tracking
$router->get('/api/mobile/tcp/fortschritt/kategorien',                   [MobileApiController::class, 'tcpProgressCategories']);
$router->get('/api/mobile/tcp/patienten/{id}/fortschritt',               [MobileApiController::class, 'tcpProgressList']);
$router->get('/api/mobile/tcp/{id}/progress',                            [MobileApiController::class, 'tcpProgress']);
$router->post('/api/mobile/tcp/{id}/save',                               [MobileApiController::class, 'tcpSave']);
$router->post('/api/mobile/tcp/patienten/{id}/fortschritt',              [MobileApiController::class, 'tcpProgressStore']);
$router->post('/api/mobile/tcp/fortschritt/{entry_id}/loeschen',         [MobileApiController::class, 'tcpProgressDelete']);

// Exercise feedback
$router->get('/api/mobile/tcp/patienten/{id}/feedback',                  [MobileApiController::class, 'tcpFeedbackList']);
$router->get('/api/mobile/tcp/feedback/problematisch',                   [MobileApiController::class, 'tcpFeedbackProblematic']);

// Therapy reports
$router->get('/api/mobile/tcp/patienten/{id}/berichte',                  [MobileApiController::class, 'tcpReportList']);
$router->post('/api/mobile/tcp/patienten/{id}/berichte',                 [MobileApiController::class, 'tcpReportCreate']);
$router->get('/api/mobile/tcp/berichte/{id}',                            [MobileApiController::class, 'tcpReportShow']);
$router->get('/api/mobile/tcp/berichte/{id}/pdf',                        [MobileApiController::class, 'tcpReportPdfUrl']);
$router->post('/api/mobile/tcp/berichte/{id}/loeschen',                  [MobileApiController::class, 'tcpReportDelete']);

// Exercise library
$router->get('/api/mobile/tcp/bibliothek',                               [MobileApiController::class, 'tcpLibraryList']);
$router->post('/api/mobile/tcp/bibliothek',                              [MobileApiController::class, 'tcpLibraryCreate']);
$router->get('/api/mobile/tcp/bibliothek/{id}',                          [MobileApiController::class, 'tcpLibraryShow']);
$router->post('/api/mobile/tcp/bibliothek/{id}/update',                  [MobileApiController::class, 'tcpLibraryUpdate']);
$router->post('/api/mobile/tcp/bibliothek/{id}/loeschen',                [MobileApiController::class, 'tcpLibraryDelete']);

// Natural therapy
$router->get('/api/mobile/tcp/patienten/{id}/naturheilkunde',            [MobileApiController::class, 'tcpNaturalList']);
$router->get('/api/mobile/tcp/{id}/natural',                            [MobileApiController::class, 'tcpNatural']);
$router->post('/api/mobile/tcp/patienten/{id}/naturheilkunde',           [MobileApiController::class, 'tcpNaturalCreate']);
$router->post('/api/mobile/tcp/naturheilkunde/{id}/update',              [MobileApiController::class, 'tcpNaturalUpdate']);
$router->post('/api/mobile/tcp/naturheilkunde/{id}/loeschen',            [MobileApiController::class, 'tcpNaturalDelete']);

$router->get('/api/mobile/tcp/{id}/reports',                            [MobileApiController::class, 'tcpReports']);

// Reminder queue (TCP)
$router->get('/api/mobile/tcp/erinnerungen/vorlagen',                    [MobileApiController::class, 'tcpReminderTemplates']);
$router->get('/api/mobile/tcp/patienten/{id}/erinnerungen',              [MobileApiController::class, 'tcpReminderQueue']);
$router->post('/api/mobile/tcp/patienten/{id}/erinnerungen',             [MobileApiController::class, 'tcpReminderQueueStore']);

// ── Tax Export Pro (Steuerexport) ────────────────────────────────────
$router->get('/api/mobile/steuerexport',                                 [MobileApiController::class, 'taxExportList']);
$router->get('/api/mobile/steuerexport/export-url',                      [MobileApiController::class, 'taxExportUrls']);
$router->get('/api/mobile/steuerexport/audit-log',                       [MobileApiController::class, 'taxExportAuditLog']);
$router->post('/api/mobile/steuerexport/{id}/finalisieren',              [MobileApiController::class, 'taxExportFinalize']);
$router->post('/api/mobile/steuerexport/{id}/stornieren',                [MobileApiController::class, 'taxExportCancel']);

// ── Mailbox (IMAP/SMTP) ──────────────────────────────────────────────
$router->get('/api/mobile/mailbox/status',                               [MobileApiController::class, 'mailboxStatus']);
$router->get('/api/mobile/mailbox/nachrichten',                          [MobileApiController::class, 'mailboxList']);
$router->get('/api/mobile/mailbox/nachrichten/{uid}',                    [MobileApiController::class, 'mailboxShow']);
$router->post('/api/mobile/mailbox/senden',                              [MobileApiController::class, 'mailboxSend']);
$router->post('/api/mobile/mailbox/nachrichten/{uid}/loeschen',          [MobileApiController::class, 'mailboxDelete']);

// ── Google Calendar Sync ─────────────────────────────────────────────
$router->get('/api/mobile/google-kalender/status',                       [MobileApiController::class, 'googleCalendarStatus']);
$router->post('/api/mobile/google-kalender/sync',                        [MobileApiController::class, 'googleCalendarTriggerSync']);

// ── System / Cron ────────────────────────────────────────────────────
$router->get('/api/mobile/system/status',                                [MobileApiController::class, 'systemStatus']);
$router->get('/api/mobile/system/cronjobs',                              [MobileApiController::class, 'systemCronJobs']);

// ── Hundeschule / Hundetrainer-Modul (Phase 2) ───────────────────────
$router->get('/api/mobile/dogschool/dashboard',                          [MobileApiController::class, 'dogschoolDashboard']);

// Kurse
$router->get('/api/mobile/dogschool/courses',                            [MobileApiController::class, 'dogschoolCoursesList']);
$router->post('/api/mobile/dogschool/courses',                           [MobileApiController::class, 'dogschoolCourseCreate']);
$router->get('/api/mobile/dogschool/courses/{id}',                       [MobileApiController::class, 'dogschoolCourseShow']);
$router->post('/api/mobile/dogschool/courses/{id}',                      [MobileApiController::class, 'dogschoolCourseUpdate']);
$router->post('/api/mobile/dogschool/courses/{id}/enroll',              [MobileApiController::class, 'dogschoolCourseEnroll']);
$router->post('/api/mobile/dogschool/enrollments/{enrollment_id}/status',[MobileApiController::class, 'dogschoolEnrollmentStatus']);

// Anwesenheit
$router->get('/api/mobile/dogschool/sessions',                           [MobileApiController::class, 'dogschoolSessionsList']);
$router->get('/api/mobile/dogschool/attendance/{session_id}',           [MobileApiController::class, 'dogschoolAttendanceMatrix']);
$router->post('/api/mobile/dogschool/attendance/{session_id}',          [MobileApiController::class, 'dogschoolAttendanceSave']);

// Pakete / Mehrfachkarten
$router->get('/api/mobile/dogschool/packages',                           [MobileApiController::class, 'dogschoolPackagesList']);
$router->post('/api/mobile/dogschool/packages',                          [MobileApiController::class, 'dogschoolPackageCreate']);
$router->get('/api/mobile/dogschool/package-balances',                   [MobileApiController::class, 'dogschoolPackageBalances']);
$router->post('/api/mobile/dogschool/packages/sell',                     [MobileApiController::class, 'dogschoolPackageSell']);
$router->post('/api/mobile/dogschool/package-balances/{balance_id}/redeem', [MobileApiController::class, 'dogschoolPackageRedeem']);

// Interessenten / Leads
$router->get('/api/mobile/dogschool/leads',                              [MobileApiController::class, 'dogschoolLeadsList']);
$router->post('/api/mobile/dogschool/leads',                             [MobileApiController::class, 'dogschoolLeadCreate']);
$router->get('/api/mobile/dogschool/leads/{id}',                         [MobileApiController::class, 'dogschoolLeadShow']);
$router->post('/api/mobile/dogschool/leads/{id}',                        [MobileApiController::class, 'dogschoolLeadUpdate']);
$router->post('/api/mobile/dogschool/leads/{id}/convert',               [MobileApiController::class, 'dogschoolLeadConvert']);

// Trainingspläne / Übungen
$router->get('/api/mobile/dogschool/training-plans',                     [MobileApiController::class, 'dogschoolTrainingPlansList']);
$router->post('/api/mobile/dogschool/training-plans',                    [MobileApiController::class, 'dogschoolTrainingPlanCreate']);
$router->get('/api/mobile/dogschool/training-plans/{id}',               [MobileApiController::class, 'dogschoolTrainingPlanShow']);
$router->post('/api/mobile/dogschool/training-plans/{id}/assign',       [MobileApiController::class, 'dogschoolPlanAssign']);
$router->get('/api/mobile/dogschool/exercises',                         [MobileApiController::class, 'dogschoolExercisesList']);

// ── Owner Portal — Auth (Besitzerportal) ─────────────────────────────
$router->post('/api/mobile/portal/login',                                [MobileApiController::class, 'portalLogin']);
$router->post('/api/mobile/portal/logout',                               [MobileApiController::class, 'portalLogout']);
$router->post('/api/mobile/portal/passwort-setzen/{token}',              [MobileApiController::class, 'portalSetPassword']);

// ── Owner Portal — Dashboard ──────────────────────────────────────────
$router->get('/api/mobile/portal/dashboard',                             [MobileApiController::class, 'ownerPortalDashboard']);

// ── Owner Portal — Meine Tiere ────────────────────────────────────────
$router->get('/api/mobile/portal/tiere',                                 [MobileApiController::class, 'ownerPortalPetList']);
$router->get('/api/mobile/portal/tiere/{id}',                            [MobileApiController::class, 'ownerPortalPetDetail']);
$router->post('/api/mobile/portal/tiere/{id}/bearbeiten',                [MobileApiController::class, 'ownerPortalPetEdit']);

// ── Owner Portal — Rechnungen ─────────────────────────────────────────
$router->get('/api/mobile/portal/rechnungen',                            [MobileApiController::class, 'ownerPortalInvoices']);
$router->get('/api/mobile/portal/rechnungen/{id}/pdf-url',               [MobileApiController::class, 'ownerPortalInvoicePdfUrl']);

// ── Owner Portal — Termine ────────────────────────────────────────────
$router->get('/api/mobile/portal/termine',                               [MobileApiController::class, 'ownerPortalAppointments']);

// ── Owner Portal — Nachrichten ────────────────────────────────────────
$router->get('/api/mobile/portal/nachrichten/ungelesen',                 [MobileApiController::class, 'ownerPortalUnread']);
$router->get('/api/mobile/portal/nachrichten',                           [MobileApiController::class, 'ownerPortalThreadList']);
$router->post('/api/mobile/portal/nachrichten/neu',                      [MobileApiController::class, 'ownerPortalNewThread']);
$router->get('/api/mobile/portal/nachrichten/{id}',                      [MobileApiController::class, 'ownerPortalThreadShow']);
$router->post('/api/mobile/portal/nachrichten/{id}/antworten',           [MobileApiController::class, 'ownerPortalReply']);

// ── Owner Portal — Befundbögen ─────────────────────────────────────────
$router->get('/api/mobile/portal/befunde',                               [MobileApiController::class, 'ownerPortalBefunde']);
$router->get('/api/mobile/portal/befunde/{id}/pdf-url',                  [MobileApiController::class, 'ownerPortalBefundPdfUrl']);

// ── Owner Portal — Hausaufgaben / Trainingsaufgaben ───────────────────
$router->get('/api/mobile/portal/hausaufgaben',                          [MobileApiController::class, 'ownerPortalHomework']);
$router->get('/api/mobile/portal/hausaufgaben/{id}',                     [MobileApiController::class, 'ownerPortalHomeworkDetail']);

// ── Befundbögen (admin API) ────────────────────────────────────────────
$router->get('/api/mobile/befunde',                                      [MobileApiController::class, 'befundeList']);
$router->get('/api/mobile/befunde/patient/{id}',                         [MobileApiController::class, 'befundeByPatient']);
$router->get('/api/mobile/befunde/{id}/pdf-url',                         [MobileApiController::class, 'befundePdfUrl']);
$router->get('/api/mobile/befunde/{id}',                                 [MobileApiController::class, 'befundeShow']);

// ── Owner Portal — Profil ─────────────────────────────────────────────
$router->get('/api/mobile/portal/profil',                                [MobileApiController::class, 'ownerPortalProfile']);
$router->post('/api/mobile/portal/profil/passwort',                      [MobileApiController::class, 'ownerPortalChangePassword']);

// ── Patient Intake (Patientenanmeldung) ──────────────────────────────
$router->post('/api/mobile/anmeldung',                                   [MobileApiController::class, 'intakeSubmit']);
$router->get('/api/mobile/anmeldung/benachrichtigungen',                 [MobileApiController::class, 'intakeNotifications']);
$router->get('/api/mobile/anmeldung',                                    [MobileApiController::class, 'intakeInbox']);
$router->get('/api/mobile/anmeldung/{id}',                               [MobileApiController::class, 'intakeShow']);
$router->post('/api/mobile/anmeldung/{id}/annehmen',                     [MobileApiController::class, 'intakeAccept']);
$router->post('/api/mobile/anmeldung/{id}/ablehnen',                     [MobileApiController::class, 'intakeReject']);
// ── Patient Invite (Einladungslinks) ─────────────────────────────────
$router->get('/api/mobile/einladungen/benachrichtigungen',               [MobileApiController::class, 'inviteNotifications']);
$router->get('/api/mobile/einladungen',                                  [MobileApiController::class, 'inviteList']);
$router->post('/api/mobile/einladungen',                                 [MobileApiController::class, 'inviteSend']);
$router->post('/api/mobile/einladungen/{id}/widerrufen',                 [MobileApiController::class, 'inviteRevoke']);
$router->post('/api/mobile/einladungen/{id}/bearbeiten',                 [MobileApiController::class, 'inviteUpdate']);
$router->get('/api/mobile/einladungen/{id}/whatsapp',                    [MobileApiController::class, 'inviteWhatsapp']);

// Hausaufgaben Plan-Meta API
$router->get('/api/patients/{patient_id}/homework/plan-meta', [HomeworkController::class, 'getPlanMeta'], ['auth']);
$router->post('/api/patients/{patient_id}/homework/plan-meta', [HomeworkController::class, 'savePlanMeta'], ['auth']);

$router->get('/', [DashboardController::class, 'index'], ['auth']);
$router->get('/dashboard', [DashboardController::class, 'index'], ['auth']);
$router->get('/dashboard/chart-data', [DashboardController::class, 'chartData'], ['auth']);
$router->post('/api/dashboard/layout', [DashboardController::class, 'saveLayout'], ['auth']);
$router->get('/api/dashboard/layout', [DashboardController::class, 'loadLayout'], ['auth']);

/* Datenschutzerklärung — IMMER die der passenden Praxis (jede Praxis hat ihren eigenen Text).
 * app.therapano.de wird von allen Praxen geteilt: ohne Login/Kennung ist die Praxis unbekannt,
 * dann wird KEIN Praxis-Text gezeigt (sonst könnte eine fremde Praxis erscheinen), sondern ein Hinweis.
 *  - eingeloggt             → Weiterleitung auf /datenschutz/{kennung} der eigenen Praxis
 *  - ?praxis={kennung}      → Weiterleitung auf /datenschutz/{kennung}
 *  - sonst                  → neutraler Hinweis
 * Die Seite selbst: /datenschutz/{kennung} (plugins/patient-intake, IntakeController::privacy). */
$router->get('/datenschutz', function () {
    $app     = \App\Core\Application::getInstance();
    $session = $app->getContainer()->get(\App\Core\Session::class);

    $slug = strtolower(trim((string)($_GET['praxis'] ?? '')));
    if ($slug === '' && $session->isLoggedIn()) {
        $slug = \App\Services\PrivacyLink::currentSlug();
    }
    if ($slug !== '' && preg_match('/^[0-9a-f]{4,16}$/', $slug)) {
        header('Location: /datenschutz/' . $slug, true, 302);
        exit;
    }

    header('Content-Type: text/html; charset=utf-8');
    header('X-Robots-Tag: noindex');
    echo '<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex">
    <title>Datenschutzerklärung</title>
    <style>
        body { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; line-height: 1.65; color: #1f2937; background: #f6f7fb; margin: 0; padding: 2rem 1rem; }
        .wrap { max-width: 720px; margin: 0 auto; background: #fff; border-radius: 16px; padding: 2rem 2.2rem; box-shadow: 0 6px 24px rgba(0,0,0,.06); }
        h1 { font-size: 1.5rem; margin: 0 0 1rem; }
        .muted { color: #6b7280; font-size: .92rem; }
        a { color: #4f46e5; }
    </style>
</head>
<body>
<div class="wrap">
    <h1>Datenschutzerklärung</h1>
    <p>Jede Praxis und jede Hundeschule hat ihre <strong>eigene Datenschutzerklärung</strong>.
       Diese Seite weiß nicht, welche Praxis du meinst.</p>
    <p>Bitte nutze den Datenschutz-Link deiner Praxis – du findest ihn im Anmeldeformular, auf der
       Homepage deiner Praxis oder du erhältst ihn direkt von der Praxis.</p>
    <p class="muted">Du arbeitest selbst in einer Praxis? <a href="/login">Melde dich an</a> –
       dann wirst du direkt zur Datenschutzerklärung deiner Praxis weitergeleitet.</p>
</div>
</body>
</html>';
    exit;
}, []);

$router->get('/login', [AuthController::class, 'showLogin'], ['guest']);
$router->post('/login', [AuthController::class, 'login'], ['guest']);
$router->post('/logout', [AuthController::class, 'logout'], ['auth']);
$router->get('/forgot-password', [AuthController::class, 'showForgotPassword'], ['guest']);
$router->post('/forgot-password', [AuthController::class, 'forgotPasswordSubmit'], ['guest']);
$router->get('/reset-password/{token}', [AuthController::class, 'showResetPassword'], ['guest']);
$router->post('/reset-password/{token}', [AuthController::class, 'resetPasswordSubmit'], ['guest']);


$router->get('/profil', [ProfileController::class, 'show'], ['auth']);
$router->post('/profil', [ProfileController::class, 'update'], ['auth']);
$router->post('/profil/password', [ProfileController::class, 'updatePassword'], ['auth']);

$router->post('/api/onboarding/complete', function () {
    $app       = \App\Core\Application::getInstance();
    $session   = $app->getContainer()->get(\App\Core\Session::class);
    $db        = $app->getContainer()->get(\App\Core\Database::class);
    $userId    = (int)($session->get('user_id') ?? 0);
    if ($userId && $db) {
        try {
            $repo = new \App\Repositories\UserPreferencesRepository($db);
            $repo->set($userId, 'onboarding_tour_completed', '1');
        } catch (\Throwable) { /* ignorieren */ }
    }
    header('Content-Type: application/json');
    echo json_encode(['ok' => true]);
    exit;
}, ['auth']);

$router->get('/patienten', [PatientController::class, 'index'], ['auth']);
$router->get('/patienten/neu', [PatientController::class, 'wizard'], ['auth']);
$router->post('/patienten/wizard', [PatientController::class, 'wizardStore'], ['auth']);
$router->get('/api/tierhalter/suche', [PatientController::class, 'ownerSearch'], ['auth']);
$router->get('/api/global-search', [PatientController::class, 'globalSearch'], ['auth']);
$router->post('/patienten', [PatientController::class, 'store'], ['auth']);
$router->get('/patienten/{id}', [PatientController::class, 'show'], ['auth']);
$router->get('/patienten/{id}/json', [PatientController::class, 'showJson'], ['auth']);
$router->get('/patienten/{id}/hundeschule-panel', [PatientController::class, 'dogschoolPanel'], ['auth']);
$router->get('/api/patienten/{id}/portal-checks', [PatientController::class, 'portalChecksJson'], ['auth']);
$router->post('/patienten/{id}', [PatientController::class, 'update'], ['auth']);
$router->post('/patienten/{id}/loeschen', [PatientController::class, 'delete'], ['auth']);
$router->post('/patienten/{id}/foto', [PatientController::class, 'uploadPhoto'], ['auth']);
$router->post('/patienten/{id}/timeline', [PatientController::class, 'addTimelineEntry'], ['auth']);
$router->post('/patienten/{id}/timeline-json', [PatientController::class, 'addTimelineEntryJson'], ['auth']);
$router->post('/patienten/{id}/attachment-upload', [PatientController::class, 'uploadAttachment'], ['auth']);
$router->post('/patienten/{id}/timeline/{entryId}/loeschen', [PatientController::class, 'deleteTimelineEntry'], ['auth']);
$router->get('/patienten/{id}/timeline/{entryId}/entry-json', [PatientController::class, 'getTimelineEntryJson'], ['auth']);
$router->post('/patienten/{id}/timeline/{entryId}/update-json', [PatientController::class, 'updateTimelineEntryJson'], ['auth']);
$router->post('/patienten/{id}/timeline/{entryId}/delete-json', [PatientController::class, 'deleteTimelineEntryJson'], ['auth']);
$router->post('/patienten/{id}/timeline/ki-zusammenfassung', [PatientController::class, 'timelineAiInsight'], ['auth']);
$router->get('/patienten/{id}/pdf', [PatientController::class, 'downloadPatientPdf'], ['auth']);
$router->get('/patienten/{id}/hausaufgaben/pdf', [PatientController::class, 'downloadHomeworkPdf'], ['auth']);
$router->post('/patienten/{id}/hausaufgaben/email', [PatientController::class, 'sendHomeworkEmail'], ['auth']);
$router->get('/patienten/{id}/dokumente/{file}', [PatientController::class, 'downloadDocument'], ['auth']);
$router->get('/patienten/{id}/foto/{file}', [PatientController::class, 'servePhoto'], ['auth']);
$router->post('/patienten/{id}/dokumente', [PatientController::class, 'uploadDocument'], ['auth']);

// ── Befundbögen — Textbausteine & Vorlagen & KI (Erweiterung) ────────
$router->get ('/api/befund/textbausteine',       [BefundbogenController::class, 'apiTextbausteine'],      ['auth']);
$router->post('/api/befund/textbausteine',       [BefundbogenController::class, 'apiTextbausteineStore'], ['auth']);
$router->get ('/api/befund/vorlagen',            [BefundbogenController::class, 'apiVorlagen'],           ['auth']);
$router->get ('/api/befund/vorlagen/{id}',       [BefundbogenController::class, 'apiVorlagenShow'],       ['auth']);
$router->post('/api/befund/ki/strukturieren',    [BefundbogenController::class, 'apiKiStrukturieren'],    ['auth']);

// KI-Generierung (web — session auth, alle Formulartypen)
$router->post('/api/ki/generieren',              [BefundbogenController::class, 'apiKiGenerieren'],       ['auth']);

// ── Befundbögen — per Patient ─────────────────────────────────────────
$router->get('/api/patienten/{patient_id}/befunde',                        [BefundbogenController::class, 'apiByPatient'], ['auth']);
$router->get('/patienten/{patient_id}/befunde',                            [BefundbogenController::class, 'index'],  ['auth']);
$router->get('/patienten/{patient_id}/befunde/neu',                        [BefundbogenController::class, 'create'], ['auth']);
$router->post('/patienten/{patient_id}/befunde/speichern',                 [BefundbogenController::class, 'store'],  ['auth']);
$router->get('/patienten/{patient_id}/befunde/{id}',                       [BefundbogenController::class, 'show'],   ['auth']);
$router->get('/patienten/{patient_id}/befunde/{id}/bearbeiten',            [BefundbogenController::class, 'edit'],   ['auth']);
$router->post('/patienten/{patient_id}/befunde/{id}/aktualisieren',        [BefundbogenController::class, 'update'], ['auth']);
$router->get('/patienten/{patient_id}/befunde/{id}/pdf',                   [BefundbogenController::class, 'pdf'],    ['auth']);
$router->post('/patienten/{patient_id}/befunde/{id}/senden',               [BefundbogenController::class, 'senden'], ['auth']);
$router->post('/patienten/{patient_id}/befunde/{id}/loeschen',             [BefundbogenController::class, 'delete'], ['auth']);

// ── 3D Schmerzanalyse ────────────────────────────────────────────────
$router->get ('/api/patienten/{patient_id}/schmerzpunkte',               [PainPoint3dController::class, 'index'],  ['auth']);
$router->post('/api/patienten/{patient_id}/schmerzpunkte',               [PainPoint3dController::class, 'store'],  ['auth']);
$router->post('/api/patienten/{patient_id}/schmerzpunkte/{id}/loeschen', [PainPoint3dController::class, 'delete'], ['auth']);

// ── Befundbögen — Portal Admin ────────────────────────────────────────
$router->get('/portal-admin/befunde',                                      [BefundbogenController::class, 'adminIndex'],  ['auth']);
$router->get('/portal-admin/befunde/{id}',                                 [BefundbogenController::class, 'adminShow'],   ['auth']);
$router->post('/portal-admin/befunde/{id}/senden',                         [BefundbogenController::class, 'adminSenden'], ['auth']);

// ── Befundbögen — Owner Portal ────────────────────────────────────────
$router->get('/portal/befunde',                                            [BefundbogenController::class, 'portalIndex'], []);
$router->get('/portal/befunde/{id}',                                       [BefundbogenController::class, 'portalShow'],  []);
$router->get('/portal/befunde/{id}/pdf',                                   [BefundbogenController::class, 'portalPdf'],   []);

$router->get('/tierhalter', [OwnerController::class, 'index'], ['auth']);
$router->post('/tierhalter', [OwnerController::class, 'store'], ['auth']);
$router->get('/tierhalter/datenschutz', [OwnerController::class, 'gdprMissing'], ['auth']);
$router->post('/tierhalter/datenschutz', [OwnerController::class, 'gdprConfirm'], ['auth']);
$router->get('/tierhalter/{id}', [OwnerController::class, 'show'], ['auth']);
$router->post('/tierhalter/{id}', [OwnerController::class, 'update'], ['auth']);
$router->post('/tierhalter/{id}/loeschen', [OwnerController::class, 'delete'], ['auth']);

$router->get('/rechnungen', [InvoiceController::class, 'index'], ['auth']);
$router->get('/rechnungen/erstellen', [InvoiceController::class, 'create'], ['auth']);
$router->get('/rechnungen/analyse',   [InvoiceController::class, 'analytics'], ['auth']);
$router->post('/rechnungen', [InvoiceController::class, 'store'], ['auth']);
$router->get('/rechnungen/{id}', [InvoiceController::class, 'show'], ['auth']);
$router->get('/rechnungen/{id}/bearbeiten', [InvoiceController::class, 'edit'], ['auth']);
$router->post('/rechnungen/{id}', [InvoiceController::class, 'update'], ['auth']);
$router->post('/rechnungen/{id}/loeschen', [InvoiceController::class, 'delete'], ['auth']);
$router->post('/rechnungen/{id}/status', [InvoiceController::class, 'updateStatus'], ['auth']);
$router->get('/rechnungen/{id}/pdf', [InvoiceController::class, 'downloadPdf'], ['auth']);
$router->get('/rechnungen/{id}/vorschau', [InvoiceController::class, 'preview'], ['auth']);
$router->get('/rechnungen/{id}/positionen-json', [InvoiceController::class, 'positionsJson'], ['auth']);
$router->post('/rechnungen/{id}/senden', [InvoiceController::class, 'sendEmail'], ['auth']);
$router->get('/rechnungen/{id}/quittung', [InvoiceController::class, 'downloadReceipt'], ['auth']);
$router->post('/rechnungen/{id}/quittung-senden', [InvoiceController::class, 'sendReceiptEmail'], ['auth']);
$router->post('/rechnungen/{id}/status-inline', [InvoiceController::class, 'updateStatusInline'], ['auth']);
$router->post('/rechnungen/{id}/stornieren',    [InvoiceController::class, 'cancel'],             ['auth']);
$router->get('/rechnungen/{id}/storno-pdf',     [InvoiceController::class, 'downloadCancellationPdf'], ['auth']);
$router->get('/api/rechnungen/analytics',        [InvoiceController::class, 'analyticsJson'],      ['auth']);

// ── Ausgaben (Expenses) ───────────────────────────────────────────────
/* WICHTIG: Literale Routen (`/beleg-preview`) müssen VOR der Wildcard-
 * Route `/ausgaben/{id}` stehen — sonst fängt der {id}-Platzhalter den
 * literalen Pfad ab und PHP ruft update() mit $id='beleg-preview' auf. */
/* TheraPano Connect (Masterplan Phase 4) – Feature `connect` via FeatureRouteMap('/connect') */
$router->get('/connect',                              [\App\Controllers\ConnectController::class, 'index'],        ['auth']);
$router->post('/connect/einladung',                   [\App\Controllers\ConnectController::class, 'createInvite'], ['auth']);
$router->post('/connect/verbinden',                   [\App\Controllers\ConnectController::class, 'acceptInvite'], ['auth']);
$router->post('/connect/verbindung/{id}/beenden',     [\App\Controllers\ConnectController::class, 'endLink'],      ['auth']);
$router->get('/connect/fall/neu',                     [\App\Controllers\ConnectController::class, 'newCase'],      ['auth']);
$router->post('/connect/fall',                        [\App\Controllers\ConnectController::class, 'storeCase'],    ['auth']);
$router->get('/connect/fall/{id}',                    [\App\Controllers\ConnectController::class, 'showCase'],     ['auth']);
$router->post('/connect/fall/{id}/upload',            [\App\Controllers\ConnectController::class, 'upload'],       ['auth']);
$router->get('/connect/fall/{id}/dokument/{doc}',     [\App\Controllers\ConnectController::class, 'download'],     ['auth']);
$router->post('/connect/fall/{id}/neuer-link',        [\App\Controllers\ConnectController::class, 'reissue'],      ['auth']);
$router->post('/connect/fall/{id}/abschliessen',      [\App\Controllers\ConnectController::class, 'close'],        ['auth']);
/* Öffentlich (Tierhalter, ohne Anmeldung) – Zugriff nur über den geheimen Link */
$router->get('/connect-freigabe/{token}',             [\App\Controllers\ConnectController::class, 'ownerShow']);
$router->post('/connect-freigabe/{token}',            [\App\Controllers\ConnectController::class, 'ownerDecide']);

/* ── Tierarzt-Bereich (Masterplan Phase 5) – Gate '/tierarzt' → tierarzt_records (FeatureRouteMap), Teilmodule zusätzlich im Controller ── */
$router->get('/tierarzt',                                          [\App\Controllers\VetController::class, 'index'],            ['auth']);
$router->get('/tierarzt/patient/{id}',                             [\App\Controllers\VetController::class, 'patient'],          ['auth']);
$router->post('/tierarzt/patient/{id}/konsultation',               [\App\Controllers\VetController::class, 'storeRecord'],      ['auth']);
$router->post('/tierarzt/patient/{id}/impfung',                    [\App\Controllers\VetController::class, 'storeVaccination'], ['auth']);
$router->post('/tierarzt/patient/{id}/op',                         [\App\Controllers\VetController::class, 'storeSurgery'],     ['auth']);
$router->post('/tierarzt/patient/{id}/labor',                      [\App\Controllers\VetController::class, 'storeLab'],         ['auth']);
$router->post('/tierarzt/patient/{id}/arzneimittel',               [\App\Controllers\VetController::class, 'storeUsage'],       ['auth']);
$router->get('/tierarzt/medikamente',                              [\App\Controllers\VetController::class, 'drugs'],            ['auth']);
$router->post('/tierarzt/medikamente',                             [\App\Controllers\VetController::class, 'storeDrug'],        ['auth']);
$router->post('/tierarzt/medikamente/{id}/charge',                 [\App\Controllers\VetController::class, 'storeBatch'],       ['auth']);
$router->get('/tierarzt/got/suche',                                [\App\Controllers\VetController::class, 'gotSearch'],        ['auth']);
$router->post('/tierarzt/konsultation/{id}/got',                   [\App\Controllers\VetController::class, 'addGot'],           ['auth']);
$router->post('/tierarzt/konsultation/{id}/got/{pos}/loeschen',    [\App\Controllers\VetController::class, 'deleteGot'],        ['auth']);
$router->post('/tierarzt/konsultation/{id}/notdienstgebuehr',      [\App\Controllers\VetController::class, 'emergencyFee'],     ['auth']);
$router->post('/tierarzt/konsultation/{id}/rechnung',              [\App\Controllers\VetController::class, 'invoice'],          ['auth']);

$router->get('/ausgaben',                 [ExpenseController::class, 'index'],          ['auth']);
$router->get('/ausgaben/neu',             [ExpenseController::class, 'create'],         ['auth']);
$router->post('/ausgaben',                [ExpenseController::class, 'store'],          ['auth']);
$router->post('/ausgaben/beleg-preview',  [ExpenseController::class, 'previewReceipt'], ['auth']);
$router->get('/ausgaben/{id}/bearbeiten', [ExpenseController::class, 'edit'],           ['auth']);
$router->get('/ausgaben/{id}/pdf',        [ExpenseController::class, 'pdf'],            ['auth']);
$router->get('/ausgaben/{id}/beleg',      [ExpenseController::class, 'serveReceipt'],   ['auth']);
$router->post('/ausgaben/{id}/loeschen',  [ExpenseController::class, 'delete'],         ['auth']);
$router->post('/ausgaben/{id}',           [ExpenseController::class, 'update'],         ['auth']);
/* Ältere, noch geöffnete Bearbeiten-Seiten schicken _method=PUT → ebenfalls annehmen (Support #35) */
$router->put('/ausgaben/{id}',            [ExpenseController::class, 'update'],         ['auth']);

// ── Mahnwesen: Erinnerungen ──────────────────────────────────────────
$router->get('/mahnwesen/erinnerungen', [ReminderDunningController::class, 'reminderIndex'], ['auth']);
$router->post('/rechnungen/{id}/erinnerung', [ReminderDunningController::class, 'reminderStore'], ['auth']);
$router->post('/mahnwesen/erinnerungen/{id}/senden', [ReminderDunningController::class, 'reminderSend'], ['auth']);
$router->get('/mahnwesen/erinnerungen/{id}/pdf', [ReminderDunningController::class, 'reminderPdf'], ['auth']);
$router->post('/mahnwesen/erinnerungen/{id}/loeschen', [ReminderDunningController::class, 'reminderDelete'], ['auth']);

// ── Mahnwesen: Mahnungen ─────────────────────────────────────────────
$router->get('/mahnwesen/mahnungen', [ReminderDunningController::class, 'dunningIndex'], ['auth']);
$router->post('/rechnungen/{id}/mahnung', [ReminderDunningController::class, 'dunningStore'], ['auth']);
$router->post('/mahnwesen/mahnungen/{id}/senden', [ReminderDunningController::class, 'dunningSend'], ['auth']);
$router->get('/mahnwesen/mahnungen/{id}/pdf', [ReminderDunningController::class, 'dunningPdf'], ['auth']);
$router->post('/mahnwesen/mahnungen/{id}/loeschen', [ReminderDunningController::class, 'dunningDelete'], ['auth']);

// ── Mahnwesen: API ───────────────────────────────────────────────────
$router->get('/api/rechnungen/{id}/mahnwesen', [ReminderDunningController::class, 'apiInvoiceHistory'], ['auth']);
$router->get('/api/mahnwesen/alert', [ReminderDunningController::class, 'alertJson'], ['auth']);

$router->get('/einstellungen', [SettingsController::class, 'index'], ['admin']);
$router->get('/einstellungen/pdf-vorschau', [SettingsController::class, 'pdfPreview'], ['admin']);
$router->post('/einstellungen', [SettingsController::class, 'update'], ['admin']);
$router->post('/einstellungen/logo', [SettingsController::class, 'uploadLogo'], ['admin']);
$router->post('/einstellungen/pdf-rechnung-bild', [SettingsController::class, 'uploadPdfRechnungBild'], ['admin']);
$router->post('/einstellungen/pdf-vielen-dank-bild', [SettingsController::class, 'uploadPdfVielenDankBild'], ['admin']);
$router->post('/einstellungen/pdf-quittung-bild', [SettingsController::class, 'uploadPdfQuittungBild'], ['admin']);
$router->post('/einstellungen/pdf-barzahlung-bild', [SettingsController::class, 'uploadPdfBarzahlungBild'], ['admin']);
$router->post('/einstellungen/pdf-erinnerung-bild', [SettingsController::class, 'uploadPdfErinnerungBild'], ['admin']);
$router->post('/einstellungen/pdf-mahnung-bild',    [SettingsController::class, 'uploadPdfMahnungBild'],    ['admin']);
$router->get('/einstellungen/plugins', [SettingsController::class, 'plugins'], ['admin']);
$router->post('/einstellungen/plugins/{name}/aktivieren', [SettingsController::class, 'enablePlugin'], ['admin']);
$router->post('/einstellungen/plugins/{name}/deaktivieren', [SettingsController::class, 'disablePlugin'], ['admin']);
$router->get('/einstellungen/updater', [SettingsController::class, 'updater'], ['admin']);
$router->post('/einstellungen/updater/run', [SettingsController::class, 'runMigrations'], ['admin']);
$router->post('/einstellungen/migrationen', [SettingsController::class, 'runMigrations'], ['admin']);
$router->post('/einstellungen/smtp/test', [SettingsController::class, 'testSmtp'], ['admin']);
$router->get('/einstellungen/benutzer', [SettingsController::class, 'users'], ['admin']);
$router->post('/einstellungen/benutzer', [SettingsController::class, 'createUser'], ['admin']);
$router->post('/einstellungen/benutzer/{id}', [SettingsController::class, 'updateUser'], ['admin']);
$router->post('/einstellungen/benutzer/{id}/loeschen', [SettingsController::class, 'deleteUser'], ['admin']);

$router->post('/einstellungen/behandlungsarten', [SettingsController::class, 'createTreatmentType'], ['admin']);
$router->post('/einstellungen/behandlungsarten/{id}', [SettingsController::class, 'updateTreatmentType'], ['admin']);
$router->post('/einstellungen/behandlungsarten/{id}/loeschen', [SettingsController::class, 'deleteTreatmentType'], ['admin']);

// Hausaufgaben-Templates (Admin)
$router->post('/einstellungen/hausaufgaben-templates', [SettingsController::class, 'createHomeworkTemplate'], ['admin']);
$router->post('/einstellungen/hausaufgaben-templates/{id}', [SettingsController::class, 'updateHomeworkTemplate'], ['admin']);
$router->post('/einstellungen/hausaufgaben-templates/{id}/loeschen', [SettingsController::class, 'deleteHomeworkTemplate'], ['admin']);
$router->get('/api/behandlungsarten', [SettingsController::class, 'treatmentTypesJson'], ['auth']);

$router->post('/api/ui-settings', [UiSettingsController::class, 'save'], ['auth']);
$router->get('/api/ui-settings', [UiSettingsController::class, 'load'], ['auth']);

// Hausaufgaben-Routes
$router->get('/api/homework/templates', [HomeworkController::class, 'getTemplates'], ['auth']);
$router->get('/api/patients/{patient_id}/homework', [HomeworkController::class, 'getPatientHomework'], ['auth']);
$router->post('/api/patients/{patient_id}/homework', [HomeworkController::class, 'createPatientHomework'], ['auth']);
$router->delete('/api/patients/{patient_id}/homework/{homework_id}', [HomeworkController::class, 'deletePatientHomework'], ['auth']);

// Hausaufgaben-Pläne API (portal_homework_plans)
$router->get('/api/patients/{patient_id}/plans', [HomeworkController::class, 'getPatientPlans'], ['auth']);
$router->post('/api/patients/{patient_id}/plans', [HomeworkController::class, 'createPatientPlan'], ['auth']);
$router->delete('/api/patients/{patient_id}/plans/{plan_id}', [HomeworkController::class, 'deletePatientPlan'], ['auth']);

$router->get('/api/notifications', [NotificationController::class, 'index'], ['auth']);
$router->get('/api/invoice-form-data', [InvoiceController::class, 'formData'], ['auth']);
$router->get('/touren', [\App\Controllers\TourController::class, 'index'], ['auth']);
$router->get('/api/touren', [\App\Controllers\TourController::class, 'plan'], ['auth']);
$router->post('/api/diktat', [\App\Controllers\DictationController::class, 'transcribe'], ['auth']);
$router->get('/api/patienten/{id}/unberechnete-termine', [InvoiceController::class, 'unbilledAppointments'], ['auth']);

$router->get('/cron/geburtstag', [CronController::class, 'birthday']);
$router->get('/cron/dispatcher', [CronController::class, 'dispatcher']);
$router->get('/cron/pixel.gif',  [CronPixelController::class, 'pixel']);

// ── Cron Admin Panel entfernt - wird in SaaS-Platform verwaltet ─────────

// Serve storage files via index.php — storage/ is outside DocumentRoot when public/ is the root
function serveStorageFile(string $dir, string $file): void {
    $base = realpath(tenant_storage_path($dir));
    if ($base === false || $file === '') { http_response_code(403); exit; }
    $path = realpath($base . '/' . $file);
    if ($path === false || !str_starts_with($path, $base . DIRECTORY_SEPARATOR)) {
        http_response_code(403); exit;
    }
    if (!is_file($path)) { http_response_code(404); exit; }
    $ext  = strtolower(pathinfo($path, PATHINFO_EXTENSION));
    $mime = match($ext) {
        'jpg', 'jpeg' => 'image/jpeg',
        'png'         => 'image/png',
        'gif'         => 'image/gif',
        'webp'        => 'image/webp',
        'svg'         => 'image/svg+xml',
        'pdf'         => 'application/pdf',
        default       => 'application/octet-stream',
    };
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . filesize($path));
    header('Cache-Control: public, max-age=86400');
    readfile($path);
    exit;
}
$router->get('/uploads/exercises/{file}', function(array $p) {
    serveStorageFile('uploads/exercises', $p['file'] ?? '');
});
$router->get('/uploads/{file}', function(array $p) {
    serveStorageFile('uploads', $p['file'] ?? '');
});
$router->get('/patients/{file}', function(array $p) {
    serveStorageFile('patients', $p['file'] ?? '');
});
$router->get('/patient-photos/{id}/{file}', function(array $p) {
    serveStorageFile('patients/' . (int)($p['id'] ?? 0), $p['file'] ?? '');
});
$router->get('/patient-timeline/{id}/{file}', function(array $p) {
    serveStorageFile('patients/' . (int)($p['id'] ?? 0) . '/timeline', $p['file'] ?? '');
}, ['auth']);
$router->get('/storage/feedback/{file}', function(array $p) {
    $file = basename($p['file'] ?? '');
    if ($file === '') { http_response_code(403); exit; }
    $base = defined('STORAGE_PATH') ? STORAGE_PATH : (dirname(__DIR__) . '/storage');
    $path = realpath($base . '/feedback/' . $file);
    if ($path === false || !str_starts_with($path, $base . DIRECTORY_SEPARATOR . 'feedback' . DIRECTORY_SEPARATOR)) {
        http_response_code(404); exit;
    }
    $mime = mime_content_type($path) ?: 'application/octet-stream';
    \App\Controllers\FeedbackController::sendFeedbackFile($path, $mime, $file, true);
}, ['auth']);

// ══════════════════════════════════════════════════════════════════════
//  HUNDESCHUL-/HUNDETRAINER-MODUL
//  Zusätzlich durch FeatureRouteMap + FeatureGateService (Tenant-Typ-Gate)
//  abgesichert. `feature:dogschool_*` wird vom Router automatisch
//  gesetzt — die explizite Angabe hier dient nur der Lesbarkeit.
// ══════════════════════════════════════════════════════════════════════

// Dashboard (Hundeschul-Startseite)
$router->get('/hundeschule',                          [DogschoolDashboardController::class, 'index'], ['auth', 'feature:dogschool_dashboard']);

// Kurse
$router->get('/kurse',                                [CourseController::class, 'index'],      ['auth', 'feature:dogschool_courses']);
$router->get('/hundeschule/kalender-feed',            [CourseController::class, 'calendarFeed'], ['auth', 'feature:dogschool_courses']);
$router->get('/kurse/neu',                            [CourseController::class, 'create'],     ['auth', 'feature:dogschool_courses']);
$router->post('/kurse',                               [CourseController::class, 'store'],      ['auth', 'feature:dogschool_courses']);
$router->get('/kurse/{id}',                           [CourseController::class, 'show'],       ['auth', 'feature:dogschool_courses']);
$router->get('/kurse/{id}/bearbeiten',                [CourseController::class, 'edit'],       ['auth', 'feature:dogschool_courses']);
$router->post('/kurse/{id}',                          [CourseController::class, 'update'],     ['auth', 'feature:dogschool_courses']);
$router->post('/kurse/{id}/loeschen',                 [CourseController::class, 'delete'],     ['auth', 'feature:dogschool_courses']);

// Teilnehmer (Enrollments)
$router->post('/kurse/{id}/einschreiben',             [CourseController::class, 'enroll'],           ['auth', 'feature:dogschool_courses']);
$router->post('/kurse/{id}/teilnehmer/{enrollment_id}/status',   [CourseController::class, 'setEnrollmentStatus'], ['auth', 'feature:dogschool_courses']);
$router->post('/kurse/{id}/teilnehmer/{enrollment_id}/entfernen',[CourseController::class, 'unenroll'],             ['auth', 'feature:dogschool_courses']);

// Warteliste (pro Kurs)
$router->post('/kurse/{id}/warteliste',               [CourseController::class, 'waitlistAdd'],    ['auth', 'feature:dogschool_waitlist']);
$router->post('/kurse/{id}/warteliste/{wait_id}/entfernen', [CourseController::class, 'waitlistRemove'], ['auth', 'feature:dogschool_waitlist']);
$router->post('/kurse/{id}/warteliste/{wait_id}/status', [CourseController::class, 'waitlistStatus'], ['auth', 'feature:dogschool_waitlist']);
$router->post('/kurse/{id}/warteliste/{wait_id}/nachruecken', [CourseController::class, 'waitlistPromote'], ['auth', 'feature:dogschool_waitlist']);
$router->post('/kurse/{id}/termine',                    [CourseController::class, 'sessionAdd'],       ['auth', 'feature:dogschool_courses']);
$router->post('/kurse/{id}/termine/generieren',         [CourseController::class, 'sessionsGenerate'], ['auth', 'feature:dogschool_courses']);
$router->post('/kurse/{id}/termine/{session_id}',       [CourseController::class, 'sessionUpdate'],    ['auth', 'feature:dogschool_courses']);
$router->post('/kurse/{id}/termine/{session_id}/loeschen', [CourseController::class, 'sessionDelete'], ['auth', 'feature:dogschool_courses']);

// Warteliste (globale Übersicht)
$router->get('/warteliste',                           [CourseController::class, 'waitlistIndex'], ['auth', 'feature:dogschool_waitlist']);

/* 24h-Kurs-Erinnerungs-Cron — öffentlich, Token-gesichert über settings.course_reminder_token
 * Aufruf z.B. stündlich:
 *   GET /kurse/cron/erinnerungen?token=XYZ
 */
$router->get('/kurse/cron/erinnerungen',              [CourseController::class, 'cronSendReminders'],     []);
$router->get('/kalender/cron/push-erinnerungen',      [CronController::class,   'appointmentReminders'],  []);

// Anwesenheit
$router->get('/anwesenheit',                          [AttendanceController::class, 'index'],     ['auth', 'feature:dogschool_attendance']);
$router->get('/anwesenheit/session/{session_id}',     [AttendanceController::class, 'sessionMatrix'], ['auth', 'feature:dogschool_attendance']);
$router->post('/anwesenheit/session/{session_id}',    [AttendanceController::class, 'saveMatrix'],    ['auth', 'feature:dogschool_attendance']);

// Pakete / Mehrfachkarten
$router->get('/pakete',                               [PackageController::class, 'index'],   ['auth', 'feature:dogschool_packages']);
$router->get('/pakete/neu',                           [PackageController::class, 'create'],  ['auth', 'feature:dogschool_packages']);
$router->post('/pakete',                              [PackageController::class, 'store'],   ['auth', 'feature:dogschool_packages']);
$router->get('/pakete/{id}/bearbeiten',               [PackageController::class, 'edit'],    ['auth', 'feature:dogschool_packages']);
$router->post('/pakete/verkaufen',                    [PackageController::class, 'sell'],    ['auth', 'feature:dogschool_packages']);
$router->post('/pakete/{id}',                         [PackageController::class, 'update'],  ['auth', 'feature:dogschool_packages']);
$router->post('/pakete/{id}/loeschen',                [PackageController::class, 'delete'],  ['auth', 'feature:dogschool_packages']);
$router->get('/pakete/balance/{balance_id}',          [PackageController::class, 'showBalance'], ['auth', 'feature:dogschool_packages']);
$router->post('/pakete/balance/{balance_id}/einloesen', [PackageController::class, 'redeem'], ['auth', 'feature:dogschool_packages']);

// Interessenten / Leads
$router->get('/interessenten',                        [LeadController::class, 'index'],      ['auth', 'feature:dogschool_leads']);
$router->get('/interessenten/neu',                    [LeadController::class, 'create'],     ['auth', 'feature:dogschool_leads']);
$router->post('/interessenten',                       [LeadController::class, 'store'],      ['auth', 'feature:dogschool_leads']);
$router->get('/interessenten/{id}',                   [LeadController::class, 'show'],       ['auth', 'feature:dogschool_leads']);
$router->post('/interessenten/{id}',                  [LeadController::class, 'update'],     ['auth', 'feature:dogschool_leads']);
$router->post('/interessenten/{id}/status',           [LeadController::class, 'quickStatus'], ['auth', 'feature:dogschool_leads']);
$router->post('/interessenten/{id}/konvertieren',     [LeadController::class, 'convert'],    ['auth', 'feature:dogschool_leads']);
$router->post('/interessenten/{id}/loeschen',         [LeadController::class, 'delete'],     ['auth', 'feature:dogschool_leads']);

// Einwilligungen
$router->get('/einwilligungen',                       [ConsentController::class, 'index'],   ['auth', 'feature:dogschool_consents']);
$router->get('/einwilligungen/neu',                   [ConsentController::class, 'create'],  ['auth', 'feature:dogschool_consents']);
$router->post('/einwilligungen',                      [ConsentController::class, 'store'],   ['auth', 'feature:dogschool_consents']);
$router->get('/einwilligungen/{id}',                  [ConsentController::class, 'show'],    ['auth', 'feature:dogschool_consents']);
$router->post('/einwilligungen/{id}',                  [ConsentController::class, 'store'],   ['auth', 'feature:dogschool_consents']);
$router->post('/einwilligungen/{id}/signaturen/{sig_id}/widerrufen', [ConsentController::class, 'revokeSignature'], ['auth', 'feature:dogschool_consents']);
$router->post('/einwilligungen/{id}/signieren',       [ConsentController::class, 'sign'],    ['auth', 'feature:dogschool_consents']);
$router->post('/einwilligungen/{id}/loeschen',        [ConsentController::class, 'delete'],  ['auth', 'feature:dogschool_consents']);
$router->post('/api/consents/{id}/signature-row',     [ConsentController::class, 'apiCreateSignatureRow'], ['auth', 'feature:dogschool_consents']);

// Auswertungen / Reports
$router->get('/auswertungen',                         [DogschoolReportController::class, 'index'], ['auth', 'feature:dogschool_reports']);
$router->get('/berichte',                             [DogschoolReportController::class, 'index'], ['auth', 'feature:dogschool_reports']);

// ═══════════════════════════════════════════════════════════════
//  TCP — Trainingspläne / Übungen / Fortschritt / Hausaufgaben
// ═══════════════════════════════════════════════════════════════
$router->get('/trainingsplaene',                                     [TrainingPlanController::class, 'index'],       ['auth', 'feature:dogschool_training_plans']);
$router->get('/trainingsplaene/neu',                                 [TrainingPlanController::class, 'create'],      ['auth', 'feature:dogschool_training_plans']);
$router->post('/trainingsplaene',                                    [TrainingPlanController::class, 'store'],       ['auth', 'feature:dogschool_training_plans']);
$router->get('/trainingsplaene/{id}',                                [TrainingPlanController::class, 'show'],        ['auth', 'feature:dogschool_training_plans']);
$router->get('/trainingsplaene/{id}/bearbeiten',                     [TrainingPlanController::class, 'edit'],        ['auth', 'feature:dogschool_training_plans']);
$router->post('/trainingsplaene/{id}',                               [TrainingPlanController::class, 'update'],      ['auth', 'feature:dogschool_training_plans']);
$router->post('/trainingsplaene/{id}/loeschen',                      [TrainingPlanController::class, 'delete'],      ['auth', 'feature:dogschool_training_plans']);
$router->post('/trainingsplaene/{id}/uebungen',                      [TrainingPlanController::class, 'addExercise'], ['auth', 'feature:dogschool_training_plans']);
$router->post('/trainingsplaene/{id}/uebungen/{plan_exercise_id}/entfernen', [TrainingPlanController::class, 'removeExercise'], ['auth', 'feature:dogschool_training_plans']);
$router->post('/trainingsplaene/{id}/kopieren',                      [TrainingPlanController::class, 'copy'],        ['auth', 'feature:dogschool_training_plans']);
$router->post('/trainingsplaene/{id}/zuweisen',                      [TrainingPlanController::class, 'assignToPatient'], ['auth', 'feature:dogschool_training_plans']);

// Plan-Zuweisungen (individuelle Hunde)
$router->get('/trainingsplaene/zuweisung/{id}',                      [TrainingPlanController::class, 'assignmentShow'],   ['auth', 'feature:dogschool_training_plans']);
$router->post('/trainingsplaene/zuweisung/{id}/status',              [TrainingPlanController::class, 'assignmentStatus'], ['auth', 'feature:dogschool_training_plans']);
$router->post('/trainingsplaene/zuweisung/{id}/ki-empfehlung',       [TrainingPlanController::class, 'aiRecommendations'], ['auth', 'feature:dogschool_training_plans']);
$router->post('/trainingsplaene/zuweisung/{id}/fortschritt',         [TrainingPlanController::class, 'recordProgress'],   ['auth', 'feature:dogschool_training_plans']);
$router->post('/trainingsplaene/zuweisung/{id}/hausaufgabe',         [TrainingPlanController::class, 'createHomework'],   ['auth', 'feature:dogschool_training_plans']);
$router->post('/trainingsplaene/zuweisung/{id}/hausaufgabe/{homework_id}', [TrainingPlanController::class, 'updateHomework'], ['auth', 'feature:dogschool_training_plans']);

// Übungs-Katalog
$router->get('/uebungen',                                            [TrainingPlanController::class, 'exercisesIndex'], ['auth', 'feature:dogschool_exercises']);
$router->post('/uebungen',                                           [TrainingPlanController::class, 'exerciseCreate'], ['auth', 'feature:dogschool_exercises']);
$router->get('/uebungen/{id}',                                       [TrainingPlanController::class, 'exerciseShow'],   ['auth', 'feature:dogschool_exercises']);

// Kursarten-Editor
$router->get('/kursarten',                                           [CourseCategoryController::class, 'index'],  ['auth', 'feature:dogschool_courses']);
$router->post('/kursarten',                                          [CourseCategoryController::class, 'store'],  ['auth', 'feature:dogschool_courses']);
$router->post('/kursarten/{id}',                                     [CourseCategoryController::class, 'update'], ['auth', 'feature:dogschool_courses']);
$router->post('/kursarten/{id}/loeschen',                            [CourseCategoryController::class, 'delete'], ['auth', 'feature:dogschool_courses']);

// Trainer-Team
$router->get('/trainer',                                             [TrainerController::class, 'index'],  ['auth', 'feature:dogschool_trainers']);
$router->get('/trainer/{id}',                                        [TrainerController::class, 'show'],   ['auth', 'feature:dogschool_trainers']);
$router->post('/trainer/{id}',                                       [TrainerController::class, 'update'], ['auth', 'feature:dogschool_trainers']);
$router->post('/trainer/{id}/verfuegbarkeit',                        [TrainerController::class, 'addAvailability'],    ['auth', 'feature:dogschool_trainers']);
$router->post('/trainer/{id}/verfuegbarkeit/{avail_id}/loeschen',    [TrainerController::class, 'removeAvailability'], ['auth', 'feature:dogschool_trainers']);

// Hundeschul-Rechnungen — vollwertiges Rechnungsmodul mit Trainer-Terminologie
// Wichtig: /erstellen und /speichern VOR /{id}-Pattern, sonst werden sie als ID interpretiert.
$router->get('/hundeschule/rechnungen',                              [DogschoolInvoiceController::class, 'index'],        ['auth', 'feature:dogschool_invoicing']);
$router->get('/hundeschule/rechnungen/erstellen',                    [DogschoolInvoiceController::class, 'create'],       ['auth', 'feature:dogschool_invoicing']);
$router->post('/hundeschule/rechnungen/speichern',                   [DogschoolInvoiceController::class, 'store'],        ['auth', 'feature:dogschool_invoicing']);
$router->post('/hundeschule/rechnungen/sammel',                      [DogschoolInvoiceController::class, 'createBulk'],   ['auth', 'feature:dogschool_invoicing']);
$router->post('/hundeschule/rechnungen/kurs/{enrollment_id}',        [DogschoolInvoiceController::class, 'createForEnrollment'], ['auth', 'feature:dogschool_invoicing']);
$router->post('/hundeschule/rechnungen/paket/{balance_id}',          [DogschoolInvoiceController::class, 'createForPackage'],    ['auth', 'feature:dogschool_invoicing']);

// DATEV-Export (Hundeschule) — eigene URL, kein Konflikt mit /steuerexport (tax-export-pro Plugin)
$router->get('/hundeschule/steuerexport',                            [DatevExportController::class, 'index'],     ['auth', 'feature:dogschool_datev_export']);
$router->post('/hundeschule/steuerexport/download',                  [DatevExportController::class, 'download'],  ['auth', 'feature:dogschool_datev_export']);

// Online-Buchung — ÖFFENTLICH (kein auth!) + interne Verwaltung
$router->get('/anfragen',                                            [OnlineBookingController::class, 'adminIndex'],  ['auth', 'feature:dogschool_online_booking']);
$router->post('/anfragen/{id}/status',                               [OnlineBookingController::class, 'adminUpdate'], ['auth', 'feature:dogschool_online_booking']);
$router->get('/buchung',                                             [OnlineBookingController::class, 'publicForm']);
$router->post('/buchung',                                            [OnlineBookingController::class, 'publicSubmit']);
$router->get('/buchung/danke',                                       [OnlineBookingController::class, 'publicThanks']);
/* Fester Link je Hundeschule (Kennung wie im Anmeldelink); /buchung/danke muss davor stehen */
$router->get('/buchung/{slug}/danke',                               [OnlineBookingController::class, 'publicThanks']);
$router->get('/buchung/{slug}',                                     [OnlineBookingController::class, 'publicForm']);
$router->post('/buchung/{slug}',                                    [OnlineBookingController::class, 'publicSubmit']);

// Events / Workshops / Social Walks (Filter auf courses.type)
$router->get('/events',                                              [EventController::class, 'index'], ['auth', 'feature:dogschool_events']);

// ── Feedback & Support (Praxis-App → SaaS-Feedback-Tabelle) ──────────────────
$router->post('/feedback/submit',                                    [FeedbackController::class, 'submit'],             ['auth']);
$router->get('/feedback/history',                                    [FeedbackController::class, 'history'],            ['auth']);
$router->get('/feedback/replies',                                    [FeedbackController::class, 'replies'],            ['auth']);
$router->post('/feedback/replies/read',                              [FeedbackController::class, 'markRepliesRead'],    ['auth']);
$router->post('/feedback/{id}/reply',                                [FeedbackController::class, 'replyFromPractice'],  ['auth']);
$router->post('/feedback/{id}/status',                               [FeedbackController::class, 'setStatus'],          ['auth']);
$router->get('/feedback/reply-file/{id}',                            [FeedbackController::class, 'replyFile'],          ['auth']);
$router->get('/feedback/{id}/thread',                                [FeedbackController::class, 'thread'],             ['auth']);
